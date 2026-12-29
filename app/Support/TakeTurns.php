<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Changes to the same thing, one after the other. PostgreSQL and MariaDB let two people change one project at the same moment, so whoever reads,
 * decides and then writes has to hold the project (or dashboard, or person) first. ProjectNumbers takes the same turn.
 *
 * When two changes block each other the database undoes one of them, and that one starts again. A changed model still holds the values of the try
 * that was undone and would save nothing the second time: name it, and it is read again.
 */
final class TakeTurns
{
    public const TRIES = 5;

    /**
     * @template T
     *
     * @param  Closure(): T  $change  may run more than once, so nothing that cannot be undone belongs in it
     * @param  Model  ...$changed  the models $change saves
     * @return T
     */
    public static function on(Model $row, Closure $change, Model ...$changed): mixed
    {
        return self::again(function () use ($row, $change) {
            DB::table($row->getTable())->where('id', $row->getKey())->lockForUpdate()->value('id');

            return $change();
        }, ...$changed);
    }

    /**
     * The same without a turn, for changes that need none.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public static function again(Closure $change, Model ...$changed): mixed
    {
        $try = 0;

        return DB::transaction(function () use ($change, $changed, &$try) {
            if (++$try > 1) {
                foreach ($changed as $model) {
                    $model->exists = true;
                    $model->refresh();
                }
            }

            return $change();
        }, self::TRIES);
    }
}
