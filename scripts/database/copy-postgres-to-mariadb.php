<?php

/*
 * Copies every row of a PostgreSQL database into an empty MariaDB database whose tables were already made by `php artisan migrate`, then compares the
 * two. PostgreSQL is read in one read-only transaction and is never changed.
 *
 *   SOURCE_HOST=127.0.0.1 SOURCE_PORT=5432 SOURCE_DATABASE=name SOURCE_USERNAME=user SOURCE_PASSWORD=... \
 *   DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=name DB_USERNAME=user DB_PASSWORD=... \
 *       php scripts/database/copy-postgres-to-mariadb.php [--verify]
 *
 * --verify compares only. The exit code is 0 only when every table has the same rows with the same values and no reference points nowhere. Table
 * names and counts are printed, never a value: the rows can be personal.
 *
 * Left behind on purpose: the cache and its locks. The target must be empty: a table with rows stops the copy before anything is written, and a row
 * that does not fit undoes all of it. New rows go on numbering where PostgreSQL would have, so the number of a deleted record is not given out again.
 */

const LEFT_BEHIND = ['cache', 'cache_locks'];
const BATCH = 200;

function stop(string $message): never
{
    fwrite(STDERR, "STOPPED: {$message}\n");
    exit(1);
}

function quoted(string $name): string
{
    return '`'.str_replace('`', '``', $name).'`';
}

/** The same for PostgreSQL. */
function named(string $name): string
{
    return '"'.str_replace('"', '""', $name).'"';
}

/** One value written the same way whichever database it came from. */
function normal(mixed $value, string $type): ?string
{
    if ($value === null) {
        return null;
    }
    if (preg_match('/^(decimal|float|double)/', $type)) {
        return rtrim(rtrim(sprintf('%.10F', (float) $value), '0'), '.');
    }
    if (preg_match('/^(datetime|timestamp)/', $type)) {
        return (new DateTimeImmutable((string) $value, new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
    if (str_starts_with($type, 'char')) {
        return rtrim((string) $value, ' '); // PostgreSQL fills a column of fixed length with spaces, MariaDB leaves them out
    }

    return is_bool($value) ? (string) (int) $value : (string) $value;
}

$source = (string) getenv('SOURCE_DATABASE');
$source !== '' || stop('SOURCE_DATABASE is not named');
$pg = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', getenv('SOURCE_HOST') ?: '127.0.0.1', getenv('SOURCE_PORT') ?: '5432', $source),
    (string) getenv('SOURCE_USERNAME'), (string) getenv('SOURCE_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$name = (string) getenv('DB_DATABASE');
$name !== '' || stop('DB_DATABASE is not named');
$maria = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_PORT') ?: '3306', $name),
    (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
// Strict, so that a value that does not fit stops the copy instead of being cut. UTC, as the application writes it.
$maria->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_VALUE_ON_ZERO', time_zone = '+00:00'");
$pg->exec('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');

$inSource = $pg->query("select tablename from pg_tables where schemaname = 'public' order by tablename")->fetchAll(PDO::FETCH_COLUMN);
$columns = [];
$listed = $maria->prepare('select table_name t, column_name c, column_type y, extra e from information_schema.columns where table_schema = ? order by table_name, ordinal_position');
$listed->execute([$name]);
foreach ($listed as $row) {
    $columns[$row['t']][$row['c']] = ['type' => strtolower($row['y']), 'made' => str_contains(strtolower($row['e']), 'generated')];
}
$tables = array_values(array_diff($inSource, LEFT_BEHIND));
($missing = array_diff($tables, array_keys($columns))) === [] || stop('not in the target: '.implode(', ', $missing));

$shared = [];
foreach ($tables as $table) {
    $kept = $pg->query("select column_name from information_schema.columns where table_schema = 'public' and is_generated = 'NEVER' and table_name = ".$pg->quote($table).' order by ordinal_position')->fetchAll(PDO::FETCH_COLUMN);
    ($lost = array_diff($kept, array_keys($columns[$table]))) === [] || stop("{$table}: columns not in the target: ".implode(', ', $lost));
    $shared[$table] = array_values(array_filter($kept, fn (string $column) => ! $columns[$table][$column]['made']));
}

if (! in_array('--verify', $argv, true)) {
    foreach ($tables as $table) {
        if ($table !== 'migrations' && (int) $maria->query('select count(*) from '.quoted($table))->fetchColumn() > 0) {
            stop("{$table} in the target already has rows");
        }
    }
    // The order of the tables does not matter while the checks are off. References are checked for every row afterwards.
    $maria->exec('SET SESSION foreign_key_checks = 0');
    $maria->beginTransaction();
    $maria->exec('delete from migrations');
    foreach ($tables as $table) {
        $names = $shared[$table];
        $rows = $pg->query('select '.implode(', ', array_map('named', $names)).' from '.named($table));
        $rows->setFetchMode(PDO::FETCH_NUM);
        $into = 'insert into '.quoted($table).' ('.implode(', ', array_map('quoted', $names)).') values ';
        $one = '('.implode(', ', array_fill(0, count($names), '?')).')';
        // One statement holds at most 65,535 values.
        $size = max(1, min(BATCH, intdiv(60000, count($names))));
        $batch = [];
        $write = function () use (&$batch, $maria, $into, $one, $table): void {
            if ($batch === []) {
                return;
            }
            try {
                $maria->prepare($into.implode(', ', array_fill(0, count($batch), $one)))->execute(array_merge(...$batch));
            } catch (PDOException $e) {
                // The database's own message can quote a value.
                stop("{$table}: the target refused a row (".($e->errorInfo[1] ?? 'unknown').', '.preg_replace("/'[^']*'/", "'...'", (string) ($e->errorInfo[2] ?? '')).')');
            }
            $batch = [];
        };
        foreach ($rows as $row) {
            $batch[] = array_map(fn ($value) => is_bool($value) ? (int) $value : $value, $row);
            if (count($batch) >= $size) {
                $write();
            }
        }
        $write();
    }
    $maria->commit();
    $maria->exec('SET SESSION foreign_key_checks = 1');
    $counters = $pg->query("select t.relname, s.last_value from pg_sequences s
        join pg_class c on c.relname = s.sequencename and c.relkind = 'S' and c.relnamespace = 'public'::regnamespace
        join pg_depend d on d.objid = c.oid and d.deptype in ('a', 'i') and d.refobjsubid > 0
        join pg_class t on t.oid = d.refobjid
        where s.schemaname = 'public' and s.last_value is not null")->fetchAll(PDO::FETCH_NUM);
    foreach ($counters as [$table, $last]) {
        if (in_array($table, $tables, true)) {
            $maria->exec('alter table '.quoted($table).' auto_increment = '.((int) $last + 1));
        }
    }
    echo count($counters)." counters carried over\n";
}

$wrong = [];
$total = 0;
foreach ($tables as $table) {
    $digest = function (PDO $db, string $as) use ($table, $shared, $columns): array {
        $rows = $db->query('select '.implode(', ', array_map($as, $shared[$table])).' from '.$as($table));
        $rows->setFetchMode(PDO::FETCH_NUM);
        $marks = [];
        foreach ($rows as $row) {
            foreach ($row as $i => $value) {
                $row[$i] = normal($value, $columns[$table][$shared[$table][$i]]['type']);
            }
            $marks[] = hash('sha256', serialize($row), true);
        }
        // Rows in any order: sort their marks.
        sort($marks, SORT_STRING);

        return [count($marks), hash('sha256', implode('', $marks))];
    };
    [$there, $a] = $digest($pg, 'named');
    [$here, $b] = $digest($maria, 'quoted');
    $total += $here;
    if ($there !== $here || $a !== $b) {
        $wrong[] = $table;
        echo "DIFFERENT {$table}: {$there} rows in PostgreSQL, {$here} in the target\n";
    } elseif ($here > 0) {
        echo "same      {$table}: {$here}\n";
    }
}

$keys = $maria->prepare('select constraint_name k, table_name t, column_name c, referenced_table_name rt, referenced_column_name rc from information_schema.key_column_usage where table_schema = ? and referenced_table_name is not null order by table_name, constraint_name, ordinal_position');
$keys->execute([$name]);
$references = [];
foreach ($keys as $key) {
    $references[$key['t'].'.'.$key['k']][] = $key;
}
foreach ($references as $label => $parts) {
    $on = implode(' and ', array_map(fn (array $p) => 'p.'.quoted($p['rc']).' = c.'.quoted($p['c']), $parts));
    $set = implode(' and ', array_map(fn (array $p) => 'c.'.quoted($p['c']).' is not null', $parts));
    $lost = (int) $maria->query('select count(*) from '.quoted($parts[0]['t']).' c where '.$set.' and not exists (select 1 from '.quoted($parts[0]['rt']).' p where '.$on.')')->fetchColumn();
    if ($lost > 0) {
        $wrong[] = $label;
        echo "LOST      {$label}: {$lost} rows point nowhere\n";
    }
}

echo count($tables).' tables, '.$total.' rows, '.count($references)." references checked\n";
$wrong === [] || stop(count($wrong).' differences');
echo "THE SAME\n";
