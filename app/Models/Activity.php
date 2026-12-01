<?php

namespace App\Models;

use App\Models\Concerns\HasTeamScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One line of the activity log: an action on a record, by whom, with the enumerated values that
 * changed. Written only through App\Services\Activity; never updated.
 *
 * @property int $id
 * @property int $team_id
 * @property int|null $project_id
 * @property int|null $user_id
 * @property int|null $triggered_by
 * @property string $action
 * @property string $subject_type
 * @property int|null $subject_id
 * @property array<string, mixed>|null $changes
 * @property Carbon $created_at
 * @property-read User|null $user
 */
class Activity extends Model
{
    use HasTeamScope;

    public const UPDATED_AT = null;

    /**
     * The log is append-only (EA-3, A-02): a line can be neither changed nor deleted through the model. Retention removes
     * old lines with a direct query, on the business's own choice, and that run is itself logged.
     */
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Activity lines are never changed.'));
        static::deleting(fn () => throw new LogicException('Activity lines are not deleted one by one; retention removes old ones.'));
    }

    protected function casts(): array
    {
        return ['changes' => 'array', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
