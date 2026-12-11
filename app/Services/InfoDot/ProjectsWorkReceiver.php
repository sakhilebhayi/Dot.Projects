<?php

namespace App\Services\InfoDot;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Exceptions\ClaimRequired;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\ProjectsInfoDotWork;
use App\Models\Team;
use App\Models\User;
use App\Services\Activity;
use App\Services\ProjectTemplates;
use App\Services\ProjectWork;
use App\Support\StarterTemplates;
use Dot\Connect\Contracts\WorkReceiver;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Work\WorkOrder;
use Dot\Connect\Work\WorkReceipt;
use Dot\Connect\Work\WorkRefused;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Work contract 0.4.2 in Dot.Projects (actionable workflows W2): a process step in InfoDot becomes a project here.
 *
 * The kind says what the project starts from: `project` (or none) is a project holding the step's instructions as its
 * description and its checklist as tasks; any other kind is a starter template named by its key (`marketing-campaign`),
 * the same names the template links use, laid out from today. The project is made in the business the order names and
 * owned by the person the step is given to (or, with nobody named, the person who started the run). Both must be allowed
 * to create projects in that business here; InfoDot shows a refusal on the step.
 *
 * The step is finished when the project is completed (its owner confirms closure), started once any task has moved
 * past not started, and cancelled when the project is archived unfinished. Restoring it opens the step again.
 *
 * Projects are team-scoped to the signed-in person; this runs for nobody signed in, so every project query here goes
 * round that scope (the receiver filters by business itself).
 */
class ProjectsWorkReceiver implements WorkReceiver
{
    /** The kind for a project made from the step. */
    public const BLANK = 'project';

    /** Task states that mean someone has begun the work. */
    private const UNDER_WAY = ['in_progress', 'review', 'done'];

    public function __construct(
        private PersonContext $context,
        private ProvisionUserFromInfoDot $provision,
        private FollowInfoDotContext $follow,
        private ProjectTemplates $templates,
        private ProjectWork $work,
    ) {}

    public function create(WorkOrder $order, Pass $pass): WorkReceipt
    {
        $existing = ProjectsInfoDotWork::where('source', $order->source)->first();

        if ($existing !== null) {
            return self::receipt($existing);
        }

        $kind = $order->kind ?? self::BLANK;

        if ($kind !== self::BLANK && ! isset(StarterTemplates::all()[$kind])) {
            throw new WorkRefused(WorkRefused::KIND_UNKNOWN);
        }

        $team = Team::where('infodot_team_uuid', $order->companyUuid)->first();

        if ($team === null) {
            throw new WorkRefused(WorkRefused::COMPANY_NOT_HERE);
        }

        $requester = $this->person($order->requestedBy);

        if ($requester === null || ! self::mayCreate($requester, $team)) {
            throw new WorkRefused(WorkRefused::NOT_ALLOWED);
        }

        $owner = $requester;

        if ($order->assigneeUuid !== null) {
            $owner = $this->person($order->assigneeUuid);

            if ($owner === null || ! $owner->belongsToTeam($team)) {
                throw new WorkRefused(WorkRefused::ASSIGNEE_NOT_IN_COMPANY);
            }

            if (! self::mayCreate($owner, $team)) {
                throw new WorkRefused(WorkRefused::ASSIGNEE_NOT_ALLOWED);
            }
        }

        try {
            $work = Project::withoutTeamScope(fn () => DB::transaction(function () use ($order, $team, $owner, $kind) {
                $project = $kind === self::BLANK ? $this->fromStep($order, $team, $owner) : $this->templates->create($team, $owner, 'starter:'.$kind, [
                    'name' => Str::limit($order->title, 255, ''),
                    'start' => Carbon::today(),
                    'due' => $order->dueOn !== null ? Carbon::parse($order->dueOn) : null,
                ]);

                return ProjectsInfoDotWork::create([
                    'team_id' => $team->id,
                    'source' => $order->source,
                    'project_id' => $project->id,
                    'link' => $order->link !== null ? Str::limit($order->link, 500, '') : null,
                    'context' => $order->context !== null ? Str::limit($order->context, 255, '') : null,
                ]);
            }));
        } catch (UniqueConstraintViolationException) {
            // The same step arrived twice at once: the other request made the project. This one's is rolled back.
            $work = ProjectsInfoDotWork::where('source', $order->source)->firstOrFail();
        }

        return self::receipt($work);
    }

    public function status(string $companyUuid, array $sources): array
    {
        $team = Team::where('infodot_team_uuid', $companyUuid)->first();

        if ($team === null) {
            return [];
        }

        $found = [];

        ProjectsInfoDotWork::where('team_id', $team->id)->whereIn('source', $sources)->get()
            ->each(function (ProjectsInfoDotWork $work) use (&$found) {
                $found[$work->source] = self::receipt($work);
            });

        return $found;
    }

    /** Where the project behind a step stands, in the contract's words. */
    public static function receipt(ProjectsInfoDotWork $work): WorkReceipt
    {
        $project = Project::withoutTeamScope(fn () => Project::query()->find($work->project_id));

        if (! $project instanceof Project) {
            return new WorkReceipt(ref: 'gone-'.$work->id, status: WorkReceipt::CANCELLED);
        }

        $completed = $project->status === 'completed';

        $status = match (true) {
            $completed => WorkReceipt::DONE,
            $project->archived_at !== null => WorkReceipt::CANCELLED,
            $project->tasks()->whereIn('status', self::UNDER_WAY)->exists(), $project->status === 'pending_closure_approval' => WorkReceipt::STARTED,
            default => WorkReceipt::OPEN,
        };

        $closedBy = $completed && $project->closure_reviewed_by !== null
            ? User::whereKey($project->closure_reviewed_by)->value('infodot_user_uuid')
            : null;
        $closedAt = $completed && $project->closure_reviewed_at !== null ? Carbon::parse((string) $project->closure_reviewed_at) : null;

        return new WorkReceipt(
            ref: (string) $project->id,
            status: $status,
            url: route('projects.show', $project),
            doneByUuid: is_string($closedBy) && $closedBy !== '' ? $closedBy : null,
            doneAt: $closedAt?->toIso8601String(),
        );
    }

    /** Whether a person may create projects in this business (the project policy's rule, for this business). */
    private static function mayCreate(User $user, Team $team): bool
    {
        return $user->belongsToTeam($team) && $user->hasTeamPermission($team, 'create');
    }

    /** A project made from the step: its instructions as the description and its checklist as tasks, from today. */
    private function fromStep(WorkOrder $order, Team $team, User $owner): Project
    {
        $instructions = trim((string) $order->instructions);

        $project = Project::create([
            'team_id' => $team->id,
            'owner_id' => $owner->id,
            'name' => Str::limit($order->title, 255, ''),
            'description' => $instructions !== '' ? Str::limit($instructions, 5000, '') : null,
            'status' => 'planning',
            'visibility' => 'team',
            'start_date' => Carbon::today(),
            'due_date' => $order->dueOn,
        ]);
        Activity::record('project.created', $project, ['status' => 'planning']);

        // A project closes once a milestone is complete, so the work sits under one milestone, and there is always
        // at least one task (the step itself when it has no checklist): finishing the work leads to the usual close.
        $milestone = Milestone::create([
            'project_id' => $project->id, 'title' => Str::limit($order->title, 255, ''), 'due_date' => $order->dueOn,
            'status' => 'pending', 'sort_order' => 1,
        ]);
        $items = array_values(array_filter(array_map('trim', $order->checklist), fn (string $item) => $item !== ''));

        foreach ($items === [] ? [$order->title] : $items as $item) {
            $this->work->addTask($project, Str::limit($item, 255, ''), $milestone->id);
        }

        return $project;
    }

    /**
     * The local account for an InfoDot person, made from InfoDot's answer when this platform has not met them, and
     * joined to the businesses InfoDot lists for them.
     */
    private function person(string $uuid): ?User
    {
        $user = User::where('infodot_user_uuid', $uuid)->first();

        try {
            if ($user === null) {
                $person = $this->context->for($uuid)['person'] ?? null;

                if (! is_array($person) || ($person['status'] ?? null) !== 'active') {
                    return null;
                }

                $user = ($this->provision)(['user' => [
                    'uuid' => $uuid,
                    'email' => $person['email'] ?? null,
                    'email_verified' => ($person['email_verified'] ?? false) === true,
                    'name' => $person['name'] ?? null,
                ]]);
            }

            if ($user !== null && ($this->follow)($user) === FollowInfoDotContext::ENDED) {
                return null;
            }
        } catch (ClaimRequired) {
            // A local account with that address is waiting for its owner to prove it: nothing is linked on their behalf.
            return null;
        } catch (ConnectUnavailable) {
            // InfoDot could not be asked: go on with what is known here, and refuse if that is not enough.
        }

        return $user;
    }
}
