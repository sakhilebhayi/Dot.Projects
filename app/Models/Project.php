<?php

namespace App\Models;

use App\Events\ProjectClosed;
use App\Models\Concerns\BumpsProjectFacts;
use App\Models\Concerns\HasTeamScope;
use App\Models\Concerns\TeamScopeBypass;
use App\Services\Activity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $team_id
 * @property int $owner_id
 * @property string $name
 * @property string|null $description
 * @property string $status
 * @property Carbon|null $start_date
 * @property Carbon|null $due_date
 * @property Carbon|null $archived_at
 * @property int|null $labour_line_id the budget line approved time is charged to
 * @property string $visibility team (everyone in the business) or private (its members only)
 * @property array<string, mixed>|null $risk_matrix
 * @property int|null $archived_by
 * @property-read Team $team
 * @property-read User $owner
 */
class Project extends Model
{
    use BumpsProjectFacts;
    use HasTeamScope;

    protected $fillable = [
        'team_id', 'owner_id', 'name', 'description', 'status', 'start_date', 'due_date', 'visibility', 'methodology',
        'closure_reviewed_by', 'closure_reviewed_at', 'closure_rejected_reason',
    ];

    protected $casts = [
        'start_date' => 'date',
        'due_date' => 'date',
        'archived_at' => 'datetime',
        'risk_matrix' => 'array',
    ];

    /** Roles a person can hold on a project. Managers run it; members change its work; viewers read. */
    public const ROLES = ['manager' => 'Manager', 'member' => 'Member', 'viewer' => 'Viewer'];

    protected static function booted(): void
    {
        // A project made for an InfoDot process step: InfoDot hears when it is finished, opened again, archived or deleted.
        static::saved(function (self $project): void {
            if ($project->wasChanged(['status', 'archived_at'])) {
                ProjectsInfoDotWork::reportFor($project->id);
            }
        });
        static::deleting(fn (self $project) => ProjectsInfoDotWork::reportFor($project->id));

        // Private projects are invisible to everyone outside them, in every query, by default.
        // Policies read with withoutTeamScope() and check canBeSeenBy() themselves.
        static::addGlobalScope('private', function (Builder $builder): void {
            if (TeamScopeBypass::active()) {
                return;
            }
            $user = Auth::user();
            if ($user === null) {
                return; // the team scope already returns nothing
            }
            $table = $builder->getModel()->getTable();
            $builder->where(fn (Builder $q) => $q->where($table.'.visibility', 'team')
                ->orWhere($table.'.owner_id', $user->getAuthIdentifier())
                ->orWhereIn($table.'.team_id', fn ($t) => $t->select('id')->from('teams')->where('user_id', $user->getAuthIdentifier()))
                ->orWhereExists(fn ($m) => $m->selectRaw('1')->from('project_members')->whereColumn('project_members.project_id', $table.'.id')->where('project_members.user_id', $user->getAuthIdentifier())));
        });
    }

    public function isPrivate(): bool
    {
        return $this->visibility === 'private';
    }

    /** The person's role on this project, if they were added to it. */
    public function roleOf(User $user): ?string
    {
        $role = DB::table('project_members')->where('project_id', $this->id)->where('user_id', $user->id)->value('role');

        return $role === null ? null : (string) $role;
    }

    /**
     * Who may see the project: anyone in its business for a team project; for a private one, its
     * members, its owner and the owner of the business (who answers for everything in it).
     */
    public function canBeSeenBy(User $user): bool
    {
        if (! $user->belongsToTeam($this->team)) {
            return false;
        }

        return ! $this->isPrivate() || $user->id === $this->owner_id || $user->ownsTeam($this->team) || $this->roleOf($user) !== null;
    }

    /**
     * Who may change its work: someone who can see it and holds the business's "update"
     * permission, while it is not archived; on a private project, not a project viewer.
     */
    public function canBeChangedBy(User $user): bool
    {
        if ($this->isArchived() || ! $user->hasTeamPermission($this->team, 'update') || ! $this->canBeSeenBy($user)) {
            return false;
        }

        return ! $this->isPrivate() || $user->id === $this->owner_id || $user->ownsTeam($this->team) || in_array($this->roleOf($user), ['manager', 'member'], true);
    }

    /** Who may add people, change their roles and (with the owner) the project's visibility. */
    public function canBeManagedBy(User $user): bool
    {
        return $this->canBeChangedBy($user) && ($user->id === $this->owner_id || $user->ownsTeam($this->team) || $this->roleOf($user) === 'manager');
    }

    /** Everyone in the business who can see this project, by name: the people work can go to. @return Collection<int, User> */
    public function people(): Collection
    {
        // Three queries whatever the size of the business (EA-5, P-02): everyone in it can see a team project; a private
        // one is seen by its owner, the business owner and its members (the rule in canBeSeenBy()).
        $team = $this->team;
        $everyone = $team->allUsers();
        if ($this->isPrivate()) {
            $members = DB::table('project_members')->where('project_id', $this->id)->pluck('user_id')->map(fn ($id) => (int) $id)->flip();
            $everyone = $everyone->filter(fn (User $u) => (int) $u->id === (int) $this->owner_id || (int) $u->id === (int) $team->user_id || $members->has((int) $u->id));
        }

        return $everyone->unique('id')->sortBy('name')->values();
    }

    /** Whether $user may see the project $projectId, read without the scopes (policies use it). */
    public static function visibleTo(User $user, ?int $projectId): bool
    {
        $project = $projectId === null ? null : static::withoutTeamScope(fn () => static::query()->with('team')->find($projectId));

        return $project !== null && $project->canBeSeenBy($user);
    }

    /**
     * The team a project belongs to, read without the team scope. Policies use it: they are the
     * access check themselves, so they must not depend on who happens to be signed in.
     */
    public static function owningTeam(?int $projectId): ?Team
    {
        if ($projectId === null) {
            return null;
        }

        return static::withoutTeamScope(fn () => static::query()->with('team')->find($projectId)?->team);
    }

    /**
     * Whether $user may change work inside the project $projectId: a member with the team's
     * "update" permission, and the project not archived. Read without the team scope, like
     * owningTeam(), because policies are the access check themselves.
     */
    public static function writableBy(User $user, ?int $projectId): bool
    {
        if ($projectId === null) {
            return false;
        }
        $project = static::withoutTeamScope(fn () => static::query()->with('team')->find($projectId));

        return $project !== null && $project->canBeChangedBy($user);
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return BelongsToMany<User, $this> */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'project_members')
            ->withPivot('role')
            ->withTimestamps();
    }

    /** @return HasMany<Milestone, $this> */
    public function milestones(): HasMany
    {
        return $this->hasMany(Milestone::class)->orderBy('sort_order');
    }

    /** @return HasMany<ProjectTask, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(ProjectTask::class);
    }

    /** @return MorphMany<ProjectComment, $this> */
    public function comments(): MorphMany
    {
        return $this->morphMany(ProjectComment::class, 'commentable');
    }

    /** @return HasMany<ProjectLabel, $this> */
    public function labels(): HasMany
    {
        return $this->hasMany(ProjectLabel::class)->orderBy('name');
    }

    /** @return HasMany<Baseline, $this> */
    public function baselines(): HasMany
    {
        return $this->hasMany(Baseline::class)->orderByDesc('number');
    }

    /** @return HasMany<AiPlanLog, $this> */
    public function aiPlanLogs(): HasMany
    {
        return $this->hasMany(AiPlanLog::class);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function completionPercentage(): int
    {
        $total = $this->tasks()->count();
        if ($total === 0) {
            return 0;
        }
        $done = $this->tasks()->where('status', 'done')->count();

        return (int) round(($done / $total) * 100);
    }

    /**
     * Propose closing this project (status -> "pending_closure_approval")
     * once it has at least one milestone and every milestone is
     * "completed". A no-op if the project has no milestones yet, is
     * already completed, is "on_hold" (an on-hold project isn't
     * auto-reopened or auto-closed by task activity -- that status change
     * stays a deliberate, manual one), or already has a closure pending.
     *
     * Does NOT dispatch ProjectClosed -- that now only happens from
     * confirmClosure(), once the project's owner has actually confirmed.
     *
     * Called from ProjectBoard::moveTask() after Milestone::syncStatusFromTasks()
     * so a task move that finishes the last milestone can also propose
     * closing the project in the same request.
     */
    /**
     * Moves the project to $to only if it is still in one of $from, in one statement, so concurrent requests cannot
     * both make the same move. Returns whether this request made it, and refreshes the model.
     *
     * @param  list<string>  $from  the statuses it must be in (or, with $except, must not be in)
     * @param  array<string, mixed>  $extra
     */
    private function transitionStatus(array $from, string $to, array $extra = [], bool $except = false): bool
    {
        $moved = self::withoutTeamScope(fn () => self::query()->whereKey($this->id)->{$except ? 'whereNotIn' : 'whereIn'}('status', $from)
            ->update(['status' => $to, 'updated_at' => now()] + $extra)) === 1;
        if ($moved) {
            $this->refresh();
            // A one-statement update fires no model events, so a process step behind this project is told here.
            ProjectsInfoDotWork::reportFor($this->id);
        }

        return $moved;
    }

    /**
     * Whether nothing is left to do (EA-8d, N-F1/N-F2): no open task anywhere in the project, including a task that
     * belongs to no milestone, every milestone that has work is complete, and at least one milestone was completed. A
     * milestone with no tasks neither blocks closure nor counts as completed work.
     */
    public function readyToClose(): bool
    {
        if ($this->tasks()->where('status', '!=', 'done')->exists()) {
            return false;
        }

        $milestones = $this->milestones()->withCount('tasks')->get(['id', 'status']);

        if ($milestones->contains(fn ($m) => $m->status !== 'completed' && $m->tasks_count > 0)) {
            return false;
        }

        return $milestones->contains(fn ($m) => $m->status === 'completed');
    }

    public function closeIfAllMilestonesCompleted(): bool
    {
        if (in_array($this->status, ['completed', 'on_hold', 'pending_closure_approval'], true)) {
            return false;
        }

        if (! $this->readyToClose()) {
            return false;
        }

        // Conditional update: two requests finishing the last task at once propose closure once (EA-4, F-03).
        if (! $this->transitionStatus(['completed', 'on_hold', 'pending_closure_approval'], 'pending_closure_approval', [], true)) {
            return false;
        }
        Activity::record('project.closure_proposed', $this, ['status' => 'pending_closure_approval']);

        return true;
    }

    /**
     * The project owner confirms a pending closure. This is the only
     * place ProjectClosed is dispatched. A no-op (returns false) unless
     * the project is actually pending_closure_approval -- callers are
     * responsible for authorizing the caller as the owner before calling
     * this (see ProjectPolicy::closeProject(), checked in
     * ProjectBoard::confirmProjectClosure()).
     */
    public function confirmClosure(): bool
    {
        if ($this->status !== 'pending_closure_approval') {
            return false;
        }

        // Work may have been reopened or added since closure was proposed: confirm only while nothing is left to do.
        if (! $this->readyToClose()) {
            $this->revertPendingClosure();

            return false;
        }

        // Only the request whose update lands closes the project and fires ProjectClosed (EA-4, F-03).
        if (! $this->transitionStatus(['pending_closure_approval'], 'completed', ['closure_reviewed_by' => $this->owner_id, 'closure_reviewed_at' => now()])) {
            return false;
        }

        Activity::record('project.closed', $this, ['status' => 'completed']);
        ProjectClosed::dispatch($this);

        return true;
    }

    /** Work was reopened while closure waited for the owner: the proposal no longer stands, the project is active again. */
    public function revertPendingClosure(): bool
    {
        if (! $this->transitionStatus(['pending_closure_approval'], 'active')) {
            return false;
        }
        Activity::record('project.closure_withdrawn', $this, ['status' => 'active']);

        return true;
    }

    /** Sends a notice to $user only while they can still see this project (not removed, not out of the business). */
    public function tell(User $user, Notification $notification): bool
    {
        if (! $this->canBeSeenBy($user)) {
            return false;
        }
        $user->notify($notification);

        return true;
    }

    /**
     * The project owner rejects a pending closure. Not a terminal state --
     * the project returns to "active" so work can continue, and
     * closeIfAllMilestonesCompleted() can propose closure again later.
     * A no-op (returns false) unless the project is actually
     * pending_closure_approval.
     */
    public function rejectClosure(string $reason): bool
    {
        if ($this->status !== 'pending_closure_approval') {
            return false;
        }

        if (! $this->transitionStatus(['pending_closure_approval'], 'active', ['closure_rejected_reason' => $reason, 'closure_reviewed_by' => $this->owner_id, 'closure_reviewed_at' => now()])) {
            return false;
        }
        Activity::record('project.closure_rejected', $this, ['status' => 'active']); // the reason is text, so it stays on the project only

        return true;
    }

    /** @return HasMany<ProjectRisk, $this> */
    public function risks(): HasMany
    {
        return $this->hasMany(ProjectRisk::class);
    }

    /** @return HasMany<ProjectIssue, $this> */
    public function issues(): HasMany
    {
        return $this->hasMany(ProjectIssue::class);
    }

    /** @return HasMany<ProjectChange, $this> */
    public function changes(): HasMany
    {
        return $this->hasMany(ProjectChange::class);
    }

    /**
     * The project's own task statuses (R-34 P13c); none means the standard five.
     *
     * @return HasMany<ProjectStatus, $this>
     */
    public function statuses(): HasMany
    {
        return $this->hasMany(ProjectStatus::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<ProjectDecision, $this> */
    public function decisions(): HasMany
    {
        return $this->hasMany(ProjectDecision::class);
    }

    /** @return HasMany<ProjectGate, $this> */
    public function gates(): HasMany
    {
        return $this->hasMany(ProjectGate::class)->orderBy('number');
    }

    /** @return HasMany<ProjectMeeting, $this> */
    public function meetings(): HasMany
    {
        return $this->hasMany(ProjectMeeting::class);
    }

    /** @return HasMany<ProjectAction, $this> */
    public function actions(): HasMany
    {
        return $this->hasMany(ProjectAction::class);
    }

    /** @return HasMany<ProjectReport, $this> */
    public function reports(): HasMany
    {
        return $this->hasMany(ProjectReport::class);
    }

    /** @return HasMany<BudgetLine, $this> */
    public function budgetLines(): HasMany
    {
        return $this->hasMany(BudgetLine::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<CostItem, $this> */
    public function costItems(): HasMany
    {
        return $this->hasMany(CostItem::class);
    }

    /** Documents filed in Dot.Files for this project (R-34 P11b). @return HasMany<ProjectDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(ProjectDocument::class);
    }

    /**
     * Who may see the project's money: its owner and managers, and the business owner and admins.
     * Everyone else working on the project sees no amounts.
     */
    public function moneyVisibleTo(User $user): bool
    {
        return $this->canBeSeenBy($user) && ($user->id === $this->owner_id || $this->roleOf($user) === 'manager' || $user->ownsTeam($this->team) || $user->hasTeamPermission($this->team, 'delete'));
    }

    /** Who may change the budget and record costs: those who see the money and can change the project. */
    public function moneyEditableBy(User $user): bool
    {
        return $this->moneyVisibleTo($user) && $this->canBeChangedBy($user);
    }

    /** @return list<int> */
    public function factsProjectIds(): array
    {
        return [(int) $this->id];
    }
}
