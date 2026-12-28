<?php

namespace App\Livewire\Projects;

use App\Models\Milestone;
use App\Models\Project;
use App\Models\ProjectsInfoDotWork;
use App\Models\ProjectTask;
use App\Models\User;
use App\Notifications\TaskAssignedNotification;
use App\Services\Activity;
use App\Services\ProjectStatuses;
use App\Services\ProjectWork;
use App\Support\TakeTurns;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * @property-read Collection<int, Milestone> $milestones
 * @property-read \Illuminate\Support\Collection<int, array<string, mixed>> $columns
 */
class ProjectBoard extends Component
{
    #[Locked]
    public Project $project;

    public string $activeStatus = 'all';

    public ?int $movingTaskId = null;

    /** Said to screen readers after a move (EA-8, A-01). */
    public string $announcement = '';

    public bool $rejectingClosure = false;

    public string $closureRejectReason = '';

    // Quick add (R-34 P2): a task straight into Backlog, and a milestone.
    public string $newTaskTitle = '';

    public string $newTaskMilestone = '';

    public string $newTaskDue = '';

    public string $newMilestoneTitle = '';

    public string $newMilestoneDue = '';

    public function mount(Project $project): void
    {
        $this->authorize('view', $project);

        $this->project = $project;
    }

    #[Computed]
    public function assignableUsers()
    {
        // The people who can see the project (everyone in the business, or a private project's
        // own people), matching the check enforced server-side in assignTask().
        return $this->project->people();
    }

    /** @return \Illuminate\Support\Collection<int, array<string, mixed>> the board's columns: the project's statuses */
    #[Computed]
    public function columns()
    {
        return app(ProjectStatuses::class)->for($this->project);
    }

    #[Computed]
    public function tasksByStatus(): array
    {
        $statuses = $this->columns;
        $service = app(ProjectStatuses::class);
        $tasks = $this->project->tasks()
            ->with(['assignee', 'milestone', 'predecessors:id,project_id,title,status', 'labels'])
            ->orderBy('sort_order')
            ->get()
            ->groupBy(fn (ProjectTask $t) => $service->keyOf($t, $statuses));

        $columns = [];
        foreach ($statuses as $s) {
            $columns[$s['key']] = $tasks->get($s['key'], collect());
        }

        return $columns;
    }

    public function moveTask(int|string $taskId, string $newStatus): void
    {
        $this->authorize('update', $this->project);
        // A drop of something that is not a card (text, a link) carries no task id (EA-4, F-04).
        abort_unless(is_int($taskId) || ctype_digit($taskId), 422, 'Drop a task card on a column.');
        $taskId = (int) $taskId;
        // Only the board's own columns: anything else from a tampered request is refused
        // before it reaches the database constraint.
        $to = app(ProjectStatuses::class)->resolve($this->project, $newStatus);
        abort_if($to === null || ! $this->columns->contains('key', $newStatus), 422, 'That is not a column on this board.');

        // Looked up inside this project: a task of another business is a plain 404.
        $task = $this->project->tasks()->findOrFail($taskId);
        app(ProjectWork::class)->assertCanStart($task, $to['category']);

        // One transaction for the move, its log line, the milestone and a closure proposal (EA-4, F-03).
        TakeTurns::on($this->project, function () use ($task, $to) {
            $from = ['status' => $task->status, 'status_id' => $task->status_id];
            $task->update(['status' => $to['category'], 'status_id' => $to['id'], 'completed_at' => $to['category'] === 'done' ? ($from['status'] !== $to['category'] ? now() : $task->completed_at) : null]);
            if ($from['status'] !== $to['category'] || $from['status_id'] !== $to['id']) {
                Activity::record('task.moved', $task, ['status' => ['from' => $from['status'], 'to' => $to['category']], 'status_id' => ['from' => $from['status_id'], 'to' => $to['id']]], $this->project);
            }

            $milestone = $task->milestone_id ? $task->milestone : null;
            if ($milestone && $milestone->syncStatusFromTasks() && $milestone->status === 'completed') {
                $this->project->refresh()->closeIfAllMilestonesCompleted();
            }
        }, $task);

        unset($this->tasksByStatus);
        $this->announcement = 'Moved '.$task->title.' to '.($this->columns->firstWhere('key', $newStatus)['name'] ?? $newStatus);
        $this->dispatch('pg-focus', id: 'move-'.$task->id);
    }

    public function confirmProjectClosure(): void
    {
        $this->authorize('closeProject', $this->project);

        $this->project->confirmClosure();
        $this->project->refresh();
    }

    public function promptRejectClosure(): void
    {
        $this->authorize('closeProject', $this->project);

        $this->rejectingClosure = true;
        $this->closureRejectReason = '';
    }

    public function cancelRejectClosure(): void
    {
        $this->rejectingClosure = false;
        $this->closureRejectReason = '';
    }

    public function confirmRejectClosure(): void
    {
        $this->authorize('closeProject', $this->project);

        if (trim($this->closureRejectReason) === '') {
            return;
        }

        $this->project->rejectClosure($this->closureRejectReason);
        $this->project->refresh();
        $this->rejectingClosure = false;
        $this->closureRejectReason = '';
    }

    public function assignTask(int $taskId, ?int $userId): void
    {
        $this->authorize('update', $this->project);

        // Looked up inside this project: a task of another business is a plain 404.
        $task = $this->project->tasks()->findOrFail($taskId);

        $assignee = null;

        if ($userId) {
            // Only allow assigning to someone who actually belongs to the project's team,
            // regardless of what a tampered client sends.
            $assignee = User::find($userId);
            abort_unless($assignee && $this->project->canBeSeenBy($assignee), 403);
        }

        $from = $task->assignee_id;
        $task->update(['assignee_id' => $assignee?->id]);
        if ($from !== $assignee?->id) {
            Activity::record('task.assigned', $task, ['assignee_id' => ['from' => $from, 'to' => $assignee?->id]], $this->project);
        }

        // Nobody is told about a task they gave themselves (as in ProjectWork; EA-4, Q-03).
        if ($assignee && $assignee->id !== auth()->id() && $from !== $assignee->id) {
            $this->project->tell($assignee, new TaskAssignedNotification($task));
        }

        unset($this->tasksByStatus);
    }

    #[Computed]
    public function milestones()
    {
        return $this->project->milestones()->get(['id', 'title', 'status', 'due_date']);
    }

    public function addTask(): void
    {
        $this->authorize('update', $this->project);
        $data = $this->validate([
            'newTaskTitle' => ['required', 'string', 'max:255'],
            'newTaskMilestone' => ['nullable', Rule::in($this->milestones->pluck('id')->map(fn ($id) => (string) $id)->all())],
            'newTaskDue' => ['nullable', 'date'],
        ], [], ['newTaskTitle' => 'task', 'newTaskMilestone' => 'milestone', 'newTaskDue' => 'due date']);

        $task = app(ProjectWork::class)->addTask($this->project, $data['newTaskTitle'], $data['newTaskMilestone'] ? (int) $data['newTaskMilestone'] : null, $data['newTaskDue'] ?: null);

        $this->reset('newTaskTitle', 'newTaskDue');
        unset($this->tasksByStatus);
        $this->dispatch('task-added', id: $task->id);
    }

    public function addMilestone(): void
    {
        $this->authorize('update', $this->project);
        $data = $this->validate([
            'newMilestoneTitle' => ['required', 'string', 'max:255'],
            'newMilestoneDue' => ['nullable', 'date'],
        ], [], ['newMilestoneTitle' => 'milestone', 'newMilestoneDue' => 'due date']);

        $milestone = Milestone::create([
            'project_id' => $this->project->id,
            'title' => trim($data['newMilestoneTitle']),
            'due_date' => $data['newMilestoneDue'] ?: null,
            'status' => 'pending',
            'sort_order' => (int) $this->project->milestones()->max('sort_order') + 1,
        ]);
        Activity::record('milestone.created', $milestone, [], $this->project);

        $this->reset('newMilestoneTitle', 'newMilestoneDue');
        unset($this->milestones);
    }

    public function render(): View
    {
        $processStep = ProjectsInfoDotWork::where('project_id', $this->project->id)->latest('id')->first(['source', 'context', 'link']);
        $link = (string) $processStep?->link;

        return view('livewire.projects.project-board', [
            'processStep' => $processStep,
            // Only a web address is linked; anything else InfoDot sent stays text.
            'processStepLink' => preg_match('#^https?://#i', $link) === 1 ? $link : null,
        ]);
    }
}
