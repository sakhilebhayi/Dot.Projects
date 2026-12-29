<?php

/*
 * For the MariaDB rehearsal: puts made-up rows in every empty table of the PostgreSQL database the application is set to use, so that copying is tried
 * on every table and column. Usage: DB_CONNECTION=pgsql ... php tests/fixtures/fill-empty-tables.php. Never for a real database.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
restore_exception_handler(); // so that a fault ends the script with an error, not with success
app()->isProduction() && exit('never in production');

$tables = Schema::getTableListing(schemaQualified: false);
$empty = array_filter($tables, fn (string $t): bool => ! DB::table($t)->exists());
$text = fn (int $n): string => json_encode(['n' => $n, 'text' => "It's \"quoted\" \\ and\nZoë 名前 😀", 'empty' => new stdClass], JSON_UNESCAPED_UNICODE);
$filled = 0;

for ($round = 0; $empty !== [] && $round < 20; $round++) {
    foreach ($empty as $k => $table) {
        $parents = $own = [];
        foreach (Schema::getForeignKeys($table) as $key) {
            if ($key['foreign_table'] === $table) {
                $own[] = $key['columns'][0];
            } else {
                $parents[$key['columns'][0]] = DB::table($key['foreign_table'])->limit(3)->pluck($key['foreign_columns'][0])->all();
            }
        }
        if (in_array([], $parents, true)) {
            continue; // a table it points at has no rows yet
        }
        for ($n = 1; $n <= 3; $n++) {
            $row = [];
            foreach (Schema::getColumns($table) as $c) {
                $name = $c['name'];
                if ($c['auto_increment']) {
                    continue; // PostgreSQL gives the number, so its counter moves with it
                }
                $row[$name] = match (true) {
                    "{$table}.{$name}" === 'integration_deliveries.payload' => Crypt::encryptString($text($n)), // the restore check reads it
                    in_array($name, $own, true) => null,
                    isset($parents[$name]) => $parents[$name][($n - 1) % count($parents[$name])],
                    $n === 3 && $c['nullable'] => null,
                    $c['type_name'] === 'bool' => $n % 2 === 1,
                    str_starts_with($c['type_name'], 'int') => $n,
                    $c['type_name'] === 'date' => "2026-03-2{$n}",
                    $c['type_name'] === 'timestamp' => "2026-03-29 01:3{$n}:59",
                    $c['type_name'] === 'uuid' => sprintf('0198c5a0-0000-7000-8000-%012d', $n),
                    in_array($c['type_name'], ['varchar', 'bpchar'], true) => "é{$n}😀",
                    default => $text($n),
                };
            }
            $filled += DB::table($table)->insertOrIgnore($row);
        }
        if (DB::table($table)->exists()) {
            unset($empty[$k]); // a table that takes one row for each company keeps the first
        }
    }
}
echo count($tables)." tables, {$filled} rows added, ".count($empty).' still empty'.($empty ? ': '.implode(', ', $empty) : '')."\n";
exit($empty === [] ? 0 : 1);
