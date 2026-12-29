<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Nightly dump of the production PostgreSQL database, the counterpart of the
 * SQLite backup the other Dot apps run. pg_dump writes a compressed custom
 * format archive (restorable with pg_restore, selectively if need be) to
 * storage/backups, outside the web root. The newest N dated copies are kept.
 *
 * On MariaDB the copy is a compressed .sql.gz made and checked by scripts/deploy/mariadb-copy.php, with the same names, labels and rules.
 *
 * It is a no-op on any other driver, but unlike a silent skip it FAILS
 * (non-zero, message in the scheduler log) when pg_dump is missing or the dump
 * is bad, because a backup that quietly does nothing is worse than none. The
 * password travels in PGPASSWORD, never on the command line, and is scrubbed
 * from any error text. Called with --label (the deploy does: --label=deploy) the file is projects-YYYY-MM-DD-HHMMSS-label.dump,
 * so two deploys on one day keep both copies (EA-8, O-3); the nightly copy keeps the plain dated name. The copy sits beside the live database server on the
 * same host: it covers a bad migration or deletion, not a lost host.
 */
class BackupPostgresDatabase extends Command
{
    protected $signature = 'projects:backup-database
        {--keep=14 : How many copies to keep, newest first, labelled and nightly together}
        {--label= : A short word (for example "deploy") that puts the time in the file name, so a second copy the same day never replaces the first}
        {--pg-dump=pg_dump : The pg_dump binary to run}';

    protected $description = 'Dump the database (PostgreSQL or MariaDB) to storage/backups, keeping the newest N copies.';

    public function handle(): int
    {
        $default = (string) config('database.default');
        $mariadb = in_array(config("database.connections.{$default}.driver"), ['mysql', 'mariadb'], true);

        if ($default !== 'pgsql' && ! $mariadb) {
            $this->warn('Database connection is not pgsql or MariaDB; nothing to back up.');

            return self::SUCCESS;
        }

        $connection = (array) config("database.connections.{$default}");
        $database = (string) ($connection['database'] ?? '');
        $username = (string) ($connection['username'] ?? '');
        $password = (string) ($connection['password'] ?? '');

        if ($database === '' || $username === '') {
            $this->error('The database or username is not configured.');

            return self::FAILURE;
        }

        $directory = storage_path('backups');

        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            $this->error("Cannot create {$directory}.");

            return self::FAILURE;
        }

        $label = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $this->option('label'))), '-');
        $target = $directory.'/projects-'.now()->format($label === '' ? 'Y-m-d' : 'Y-m-d-His').($label === '' ? '' : '-'.$label).($mariadb ? '.sql.gz' : '.dump');
        $partial = $target.'.partial';
        @unlink($partial);

        if ($mariadb) {
            return $this->mariadb($connection, $directory, $partial, $target, $password);
        }

        $binary = (string) $this->option('pg-dump');
        $process = new Process([
            $binary,
            '--host='.(string) ($connection['host'] ?? '127.0.0.1'),
            '--port='.(string) ($connection['port'] ?? '5432'),
            '--username='.$username,
            '--format=custom',
            '--compress=9',
            '--no-owner',
            '--no-privileges',
            '--file='.$partial,
            $database,
        ], base_path(), $password === '' ? null : ['PGPASSWORD' => $password]);
        $process->setTimeout(600);

        try {
            $process->run();
        } catch (Throwable $e) {
            return $this->failBackup($partial, 'Could not run '.$binary.': '.$e->getMessage(), $password);
        }

        if (! $process->isSuccessful()) {
            return $this->failBackup($partial, "{$binary} exited {$process->getExitCode()}: ".trim($process->getErrorOutput() ?: $process->getOutput() ?: 'no output'), $password);
        }

        if (! is_file($partial) || filesize($partial) === 0) {
            return $this->failBackup($partial, "{$binary} reported success but wrote no data.", $password);
        }

        // A dump that cannot be listed cannot be restored. If pg_restore itself is
        // absent (shell exit 126/127) the dump stays, flagged as unverified.
        $restore = new Process([str_contains($binary, '/') ? dirname($binary).'/pg_restore' : 'pg_restore', '--list', $partial]);
        $restore->setTimeout(120);

        try {
            $restore->run();
            $code = $restore->getExitCode();
        } catch (Throwable) {
            $code = 127;
        }

        if (in_array($code, [126, 127], true)) {
            $this->warn('pg_restore not found; the dump was written but not verified.');
        } elseif ($code !== 0) {
            return $this->failBackup($partial, 'The dump failed pg_restore --list: '.trim($restore->getErrorOutput()), $password);
        }

        return $this->keep($directory, $partial, $target, $password);
    }

    /**
     * The password goes in the environment and from there into a file only this user can read, never on the command line.
     *
     * @param  array<string, mixed>  $connection
     */
    private function mariadb(array $connection, string $directory, string $partial, string $target, string $password): int
    {
        $settings = ['OUT' => $partial, 'DEPLOY_PATH' => false, 'DB_CONNECTION' => 'mysql'];
        foreach (['database', 'username', 'password', 'host', 'port'] as $name) {
            $settings['DB_'.strtoupper($name)] = (string) ($connection[$name] ?? '');
        }
        $settings['DB_SOCKET'] = (string) ($connection['unix_socket'] ?? '');
        $process = new Process([PHP_BINARY, base_path('scripts/deploy/mariadb-copy.php')], base_path(), $settings);
        $process->setTimeout(600);

        try {
            $process->run();
        } catch (Throwable $e) {
            return $this->failBackup($partial, 'Could not make the copy: '.$e->getMessage(), $password);
        }

        if (! $process->isSuccessful() || ! is_file($partial) || filesize($partial) === 0) {
            return $this->failBackup($partial, trim($process->getErrorOutput() ?: $process->getOutput() ?: 'The copy was not written.'), $password);
        }

        return $this->keep($directory, $partial, $target, $password);
    }

    private function keep(string $directory, string $partial, string $target, string $password): int
    {
        if (! rename($partial, $target)) {
            return $this->failBackup($partial, "Could not move the dump to {$target}.", $password);
        }

        chmod($target, 0640);
        $this->prune($directory, max(1, (int) $this->option('keep')));

        $this->info('Backup written to '.$target.' ('.number_format((float) filesize($target)).' bytes)');

        return self::SUCCESS;
    }

    private function failBackup(string $partial, string $message, string $password): int
    {
        @unlink($partial);
        $this->error($password === '' ? $message : str_replace($password, '***', $message));

        return self::FAILURE;
    }

    private function prune(string $directory, int $keep): void
    {
        // Copies from before and after the move to MariaDB count together.
        $files = [...(glob($directory.'/projects-*.dump') ?: []), ...(glob($directory.'/projects-*.sql.gz') ?: [])];
        // Newest first by the date and time in the name; a plain dated (nightly) name counts as the start of its day.
        usort($files, fn (string $a, string $b) => strcmp($this->sortKey($b), $this->sortKey($a)));

        foreach (array_slice($files, $keep) as $old) {
            @unlink($old);
        }
    }

    private function sortKey(string $file): string
    {
        return preg_match('/projects-(\d{4}-\d{2}-\d{2})(?:-(\d{6}))?/', basename($file), $m) ? $m[1].($m[2] ?? '000000') : '0';
    }
}
