<?php

namespace App\Services;

use App\Models\Baseline;
use App\Models\BaselineItem;
use App\Models\ChecklistItem;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\ProjectComment;
use App\Models\ProjectLabel;
use App\Models\ProjectTask;
use App\Models\SavedView;
use App\Models\User;
use App\Notifications\GovernanceNotification;
use App\Notifications\TaskAssignedNotification;
use App\Support\ProjectNumbers;
use App\Support\TakeTurns;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every change people make to a project's work, in one place: tasks, checklists, milestones,
 * project details, archive and restore, duplicate. Callers authorise first; this keeps the data
 * consistent (milestone status follows its tasks, completion is stamped) and writes the activity
 * log with enumerated values only.
 */
final class ProjectWork
{
    public const STATUSES = ['backlog', 'todo', 'in_progress', 'review', 'done'];

    public const PRIORITIES = ['low', 'medium', 'high', 'urgent'];

    /** @param array<string, mixed> $data validated task fields */
    public function updateTask(ProjectTask $task, array $data, User $by): ProjectTask
    {
        $project = $task->project;
        if (isset($data['milestone_id']) && ! Milestone::query()->where('project_id', $project->id)->whereKey($data['milestone_id'])->exists()) {
            throw ValidationException::withMessages(['milestone_id' => 'Choose a milestone of this project.']);
        }
        if (isset($data['assignee_id'])) {
            $assignee = User::query()->find($data['assignee_id']);
            if (! $assignee || ! $project->canBeSeenBy($assignee)) {
                throw ValidationException::withMessages(['assignee_id' => 'Choose someone in this business.']);
            }
        }

        if (isset($data['status'])) {
            // A status key: one of the project's statuses, or a category (R-34 P13c). The category is stored in
            // status, which every rule reads; status_id says which of the project's statuses it is.
            $resolved = app(ProjectStatuses::class)->resolve($project, (string) $data['status']);
            if ($resolved === null) {
                throw ValidationException::withMessages(['status' => 'Choose one of this project\'s statuses.']);
            }
            $data['status'] = $resolved['category'];
            $data['status_id'] = $resolved['id'];
        }
        if (isset($data['status']) && $data['status'] !== $task->status) {
            $this->assertCanStart($task, $data['status']);
        }

        return TakeTurns::on($project, function () use ($task, $data, $by, $project) {
            $before = $task->only(['status', 'status_id', 'priority', 'assignee_id', 'milestone_id', 'start_date', 'due_date', 'estimate_minutes']);
            $oldMilestone = $task->milestone_id;
            $task->fill($data);
            if ($task->isDirty('status')) {
                $task->completed_at = $task->status === 'done' ? Carbon::now() : null;
            }
            $dirty = array_keys($task->getDirty());
            $task->save();

            if ($dirty !== []) {
                $changes = [];
                foreach (array_intersect($dirty, ['status', 'status_id', 'priority', 'assignee_id', 'milestone_id']) as $field) {
                    $changes[$field] = ['from' => $before[$field] ?? null, 'to' => $task->{$field}];
                }
                // Text fields (title, description) and dates are named, never copied into the log.
                foreach (array_intersect($dirty, ['title', 'description', 'start_date', 'due_date', 'estimate_minutes']) as $field) {
                    $changes[$field] = 'changed';
                }
                Activity::record('task.updated', $task, $changes, $project);
            }

            $completed = false;
            foreach (array_unique(array_filter([$oldMilestone, $task->milestone_id])) as $mid) {
                $m = Milestone::query()->find($mid);
                $completed = ($m?->syncStatusFromTasks() && $m->status === 'completed') || $completed;
            }
            // Finishing the last milestone proposes closing the project from every path, not only the board (EA-4, F-01).
            if ($completed) {
                $project->refresh()->closeIfAllMilestonesCompleted();
            }
            if (in_array('assignee_id', $dirty, true) && $task->assignee_id && $task->assignee_id !== $by->id) {
                $project->tell($task->assignee, new TaskAssignedNotification($task));
            }

            return $task;
        }, $task);
    }

    public function deleteTask(ProjectTask $task): void
    {
        TakeTurns::on($task->project, function () use ($task) {
            $project = $task->project;
            $milestone = $task->milestone_id;
            Activity::record('task.deleted', $task, [], $project);
            ProjectComment::query()->where('commentable_type', $task->getMorphClass())->where('commentable_id', $task->id)->delete();
            $task->delete();
            if ($milestone && ($m = Milestone::query()->find($milestone)) !== null && $m->syncStatusFromTasks() && $m->status === 'completed') {
                $project->refresh()->closeIfAllMilestonesCompleted();
            }
        }, $task);
    }

    public function addChecklistItem(ProjectTask $task, string $body): ChecklistItem
    {
        $item = ChecklistItem::create([
            'project_task_id' => $task->id,
            'body' => trim($body),
            'position' => (int) $task->checklist()->max('position') + 1,
        ]);
        Activity::record('checklist.added', $task, [], $task->project);

        return $item;
    }

    public function toggleChecklistItem(ChecklistItem $item, User $by): void
    {
        $item->forceFill($item->done_at ? ['done_at' => null, 'done_by' => null] : ['done_at' => Carbon::now(), 'done_by' => $by->id])->save();
        Activity::record($item->done_at ? 'checklist.ticked' : 'checklist.unticked', $item->task, [], $item->task->project);
    }

    public function removeChecklistItem(ChecklistItem $item): void
    {
        Activity::record('checklist.removed', $item->task, [], $item->task->project);
        $item->delete();
    }

    /** @param array{title: string, due_date: string|null} $data */
    public function updateMilestone(Milestone $milestone, array $data): void
    {
        $milestone->fill(['title' => trim($data['title']), 'due_date' => $data['due_date'] ?: null]);
        $dirty = array_keys($milestone->getDirty());
        $milestone->save();
        if ($dirty !== []) {
            Activity::record('milestone.updated', $milestone, array_fill_keys($dirty, 'changed'), $milestone->project);
        }
    }

    public function moveMilestone(Milestone $milestone, string $direction): void
    {
        TakeTurns::on($milestone->project, function () use ($milestone, $direction) {
            $siblings = Milestone::query()->where('project_id', $milestone->project_id)->orderBy('sort_order')->orderBy('id')->get()->values();
            $i = $siblings->search(fn (Milestone $m) => $m->id === $milestone->id);
            $j = $direction === 'up' ? $i - 1 : $i + 1;
            if ($i === false || ! isset($siblings[$j])) {
                return;
            }
            $order = $siblings->all();
            [$order[$i], $order[$j]] = [$order[$j], $order[$i]];
            foreach ($order as $position => $m) {
                $m->forceFill(['sort_order' => $position])->save();
            }
        });
    }

    /** Deleting a milestone keeps its tasks; they simply have no milestone afterwards. */
    public function deleteMilestone(Milestone $milestone): void
    {
        TakeTurns::on($milestone->project, function () use ($milestone) {
            Activity::record('milestone.deleted', $milestone, [], $milestone->project);
            ProjectTask::query()->where('milestone_id', $milestone->id)->update(['milestone_id' => null]);
            $project = $milestone->project;
            $milestone->delete();
            // Removing the last incomplete milestone leaves every remaining one complete: propose closing.
            $project->refresh()->closeIfAllMilestonesCompleted();
        }, $milestone);
    }

    /** @param array<string, mixed> $data validated project fields */
    public function updateProject(Project $project, array $data): void
    {
        $project->fill($data);
        $dirty = array_keys($project->getDirty());
        $project->save();
        if ($dirty !== []) {
            $changes = array_fill_keys(array_diff($dirty, ['status']), 'changed');
            if (in_array('status', $dirty, true)) {
                $changes['status'] = ['from' => $project->getOriginal('status'), 'to' => $project->status];
            }
            Activity::record('project.updated', $project, $changes);
        }
    }

    public function archive(Project $project, User $by): void
    {
        $project->forceFill(['archived_at' => Carbon::now(), 'archived_by' => $by->id])->save();
        Activity::record('project.archived', $project);
    }

    public function restore(Project $project): void
    {
        $project->forceFill(['archived_at' => null, 'archived_by' => null])->save();
        Activity::record('project.restored', $project);
    }

    /** A new task at the end of the backlog, from the board or the command palette. */
    public function addTask(Project $project, string $title, ?int $milestoneId = null, ?string $due = null): ProjectTask
    {
        return TakeTurns::on($project, function () use ($project, $title, $milestoneId, $due) {
            $task = ProjectTask::create(app(ProjectStatuses::class)->initial($project) + [
                'project_id' => $project->id,
                'milestone_id' => $milestoneId,
                'title' => trim($title),
                'priority' => 'medium',
                'due_date' => $due,
                'sort_order' => (int) $project->tasks()->where('status', 'backlog')->max('sort_order') + 1,
            ]);
            Activity::record('task.created', $task, [], $project);
            // A milestone that was complete is no longer complete with new work on it.
            $task->milestone?->syncStatusFromTasks();

            return $task;
        });
    }

    /**
     * A new project with the same milestones, tasks, subtasks, checklists, labels and dependencies,
     * all reset to not started. Dates, people, priorities and estimates are kept; comments,
     * activity and history are not.
     */
    public function duplicate(Project $source, User $by, string $name): Project
    {
        return ProjectFacts::suspended(fn () => TakeTurns::again(function () use ($source, $by, $name) {
            $copy = Project::create([
                'team_id' => $source->team_id, 'owner_id' => $by->id, 'name' => $name,
                'description' => $source->description, 'status' => 'planning',
                'start_date' => $source->start_date, 'due_date' => $source->due_date,
            ]);
            // The workflow comes too: the project's own statuses, in order (R-34 P13c).
            foreach ($source->statuses()->get() as $s) {
                $copy->statuses()->create(['name' => $s->name, 'category' => $s->category, 'sort_order' => $s->sort_order]);
            }
            $initial = app(ProjectStatuses::class)->initial($copy);
            $milestoneMap = [];
            foreach ($source->milestones()->get() as $m) {
                $milestoneMap[$m->id] = Milestone::create([
                    'project_id' => $copy->id, 'title' => $m->title, 'description' => $m->description,
                    'due_date' => $m->due_date, 'status' => 'pending', 'sort_order' => $m->sort_order,
                ])->id;
            }
            $taskMap = [];
            $sourceTasks = $source->tasks()->with(['checklist', 'labels'])->get();
            $labelMap = [];
            foreach ($source->labels()->get() as $label) {
                $labelMap[$label->id] = ProjectLabel::create(['project_id' => $copy->id, 'name' => $label->name])->id;
            }
            foreach ($sourceTasks as $t) {
                $task = ProjectTask::create($initial + [
                    'project_id' => $copy->id, 'milestone_id' => $t->milestone_id ? ($milestoneMap[$t->milestone_id] ?? null) : null,
                    'assignee_id' => $t->assignee_id, 'title' => $t->title, 'description' => $t->description,
                    'priority' => $t->priority, 'start_date' => $t->start_date, 'due_date' => $t->due_date,
                    'estimate_minutes' => $t->estimate_minutes, 'sort_order' => $t->sort_order,
                ]);
                foreach ($t->checklist as $item) {
                    ChecklistItem::create(['project_task_id' => $task->id, 'body' => $item->body, 'position' => $item->position]);
                }
                $task->labels()->sync($t->labels->map(fn ($l) => $labelMap[$l->id] ?? null)->filter()->all());
                $taskMap[$t->id] = $task->id;
            }
            // Second pass, once every copy exists: subtask parents and dependencies point at copies.
            foreach ($sourceTasks->whereNotNull('parent_id') as $t) {
                ProjectTask::query()->whereKey($taskMap[$t->id])->update(['parent_id' => $taskMap[$t->parent_id] ?? null]);
            }
            $edges = DB::table('task_dependencies')->whereIn('successor_id', array_keys($taskMap))->get(['predecessor_id', 'successor_id', 'type']);
            foreach ($edges as $e) {
                if (isset($taskMap[$e->predecessor_id], $taskMap[$e->successor_id])) {
                    DB::table('task_dependencies')->insert(['predecessor_id' => $taskMap[$e->predecessor_id], 'successor_id' => $taskMap[$e->successor_id], 'type' => $e->type, 'created_by' => $by->id, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            Activity::record('project.created', $copy, ['duplicated_from' => $source->id]);
            Activity::record('project.duplicated', $source, ['copy' => $copy->id]);

            return $copy;
        }));
    }

    /** Statuses that mean work has started; a blocked task cannot move into them. */
    public const STARTED = ['in_progress', 'review', 'done'];

    /** Refuses moving a task that still waits on unfinished work into a started status. */
    public function assertCanStart(ProjectTask $task, string $status): void
    {
        if (! in_array($status, self::STARTED, true)) {
            return;
        }
        $viewer = Auth::user();
        /** @var Collection<int, ProjectTask> $open */
        $open = $task->predecessors()->where('status', '!=', 'done')->get(['project_tasks.id', 'project_id', 'title']);
        $waiting = $open->map(fn (ProjectTask $p) => $p->nameFor($viewer instanceof User ? $viewer : null, (int) $task->project_id));
        if ($waiting->isNotEmpty()) {
            throw ValidationException::withMessages(['status' => 'Waiting on '.$waiting->map(fn ($t) => '“'.$t.'”')->join(', ', ' and ').'. Finish '.($waiting->count() === 1 ? 'it' : 'them').' first, or remove the dependency.']);
        }
    }

    /**
     * $successor waits until $predecessor is done. The predecessor may sit in another project of
     * the same business, one the person can see and that is not archived; never a loop, checked
     * across every project in the business. The other project's owner and managers are told.
     */
    public function addDependency(ProjectTask $successor, ProjectTask $predecessor, User $by): void
    {
        $here = $successor->project;
        $there = (int) $predecessor->project_id === (int) $successor->project_id ? $here : $predecessor->projectSeenBy($by);
        if ($there === null || $there->team_id !== $here->team_id) {
            throw ValidationException::withMessages(['dependency' => 'Choose a task in a project of this business that you can see.']);
        }
        if ($there->isArchived()) {
            throw ValidationException::withMessages(['dependency' => '“'.$there->name.'” is archived. Restore it before its work holds anything up.']);
        }
        if ($predecessor->id === $successor->id) {
            throw ValidationException::withMessages(['dependency' => 'A task cannot wait for itself.']);
        }
        // One at a time in the business: two dependencies added at once could each be fine alone and a loop together.
        TakeTurns::on($here->team, function () use ($successor, $predecessor, $by, $here, $there) {
            if ($successor->predecessors()->whereKey($predecessor->id)->exists()) {
                throw ValidationException::withMessages(['dependency' => 'It already waits for that task.']);
            }
            if ($this->reaches((int) $here->team_id, $successor->id, $predecessor->id)) {
                throw ValidationException::withMessages(['dependency' => '“'.$predecessor->nameFor($by, (int) $here->id).'” already waits, directly or through other tasks, for this one. That would be a loop.']);
            }

            $successor->predecessors()->attach($predecessor->id, ['type' => 'finish_to_start', 'created_by' => $by->id]);
            ProjectFacts::bump((int) $here->id, (int) $there->id);
            Activity::record('dependency.added', $successor, ['predecessor_id' => $predecessor->id], $here);
            if ($there->id !== $here->id) {
                Activity::record('dependency.external', $predecessor, ['successor_id' => $successor->id, 'project_id' => $here->id], $there);
            }
        });

        if ($there->id !== $here->id) {
            $this->tellHolders($there, $predecessor, $successor, $by);
        }
    }

    /**
     * Tells the predecessor project's owner and managers that work elsewhere now waits on one of
     * their tasks. The waiting project is named only to those who may see it.
     */
    private function tellHolders(Project $there, ProjectTask $predecessor, ProjectTask $successor, User $by): void
    {
        $managerIds = DB::table('project_members')->where('project_id', $there->id)->where('role', 'manager')->pluck('user_id')->map(fn ($id) => (int) $id);
        $people = User::query()->whereIn('id', $managerIds->push((int) $there->owner_id)->unique()->all())->get()
            ->reject(fn (User $u) => $u->id === $by->id);
        foreach ($people as $person) {
            $where = $successor->projectSeenBy($person) === null ? 'another project' : '“'.$successor->project->name.'”';
            $there->tell($person, new GovernanceNotification('dependency_external', 'Other work now waits on yours', $by->name.' made a task in '.$where.' wait for “'.$predecessor->title.'” on “'.$there->name.'”. A delay there now holds it up.', $there->id, route('projects.tasks.show', [$there->id, $predecessor->id])));
        }
    }

    public function removeDependency(ProjectTask $successor, int $predecessorId): void
    {
        if ($successor->predecessors()->detach($predecessorId) > 0) {
            ProjectFacts::bump((int) $successor->project_id, (int) DB::table('project_tasks')->where('id', $predecessorId)->value('project_id'));
            Activity::record('dependency.removed', $successor, ['predecessor_id' => $predecessorId], $successor->project);
        }
    }

    /**
     * Whether $to can be reached from $from by following "is waited for by" edges anywhere in the
     * business, so a loop through another project (even one the person cannot see) is refused.
     */
    private function reaches(int $teamId, int $from, int $to): bool
    {
        $edges = DB::table('task_dependencies')
            ->join('project_tasks', 'project_tasks.id', '=', 'task_dependencies.predecessor_id')
            ->join('projects', 'projects.id', '=', 'project_tasks.project_id')
            ->where('projects.team_id', $teamId)
            ->get(['predecessor_id', 'successor_id'])
            ->groupBy('predecessor_id');
        $seen = [$from => true];
        $queue = [$from];
        while ($queue !== []) {
            $current = array_shift($queue);
            foreach ($edges->get($current, collect()) as $edge) {
                $next = (int) $edge->successor_id;
                if ($next === $to) {
                    return true;
                }
                if (! isset($seen[$next])) {
                    $seen[$next] = true;
                    $queue[] = $next;
                }
            }
        }

        return false;
    }

    /** A subtask sits one level under its parent and shares its milestone. */
    public function addSubtask(ProjectTask $parent, string $title): ProjectTask
    {
        if ($parent->parent_id !== null) {
            throw ValidationException::withMessages(['subtask' => 'A subtask cannot have its own subtasks. Add it to “'.$parent->parent?->title.'” instead.']);
        }

        return TakeTurns::on($parent->project, function () use ($parent, $title) {
            $sub = ProjectTask::create(app(ProjectStatuses::class)->initial($parent->project) + [
                'project_id' => $parent->project_id, 'milestone_id' => $parent->milestone_id, 'parent_id' => $parent->id,
                'title' => trim($title), 'priority' => 'medium',
                'sort_order' => (int) $parent->subtasks()->max('sort_order') + 1,
            ]);
            Activity::record('subtask.added', $sub, ['parent_id' => $parent->id], $parent->project);
            $sub->milestone?->syncStatusFromTasks();

            return $sub;
        });
    }

    /** Adds a label by name, reusing the project's label of the same name in any letter case. */
    public function addLabel(ProjectTask $task, string $name): void
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 40) {
            throw ValidationException::withMessages(['label' => 'A label is 1 to 40 characters.']);
        }
        TakeTurns::on($task->project, function () use ($task, $name) {
            $label = ProjectLabel::query()->where('project_id', $task->project_id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first()
                ?? ProjectLabel::create(['project_id' => $task->project_id, 'name' => $name]);
            $task->labels()->syncWithoutDetaching([$label->id]);
            Activity::record('label.added', $task, ['label_id' => $label->id], $task->project);
        });
    }

    public function removeLabel(ProjectTask $task, int $labelId): void
    {
        if ($task->labels()->detach($labelId) > 0) {
            Activity::record('label.removed', $task, ['label_id' => $labelId], $task->project);
        }
    }

    /** @param array<string, mixed> $filters */
    public function saveView(User $user, Project $project, string $name, array $filters): SavedView
    {
        $clean = array_filter(array_intersect_key($filters, array_flip(['status', 'who', 'late', 'q', 'label'])), fn ($v) => $v !== '' && $v !== null && $v !== false);

        return SavedView::create(['user_id' => $user->id, 'project_id' => $project->id, 'name' => trim($name), 'filters' => $clean]);
    }

    /**
     * Move a task on the schedule (dragged or resized on the timeline). The due date may not be
     * before the start; conflicts with dependencies are shown on the schedule, not refused, because
     * people often move one task and then the next.
     */
    public function reschedule(ProjectTask $task, ?string $start, string $due): void
    {
        $startDate = $start ? Carbon::parse($start)->startOfDay() : null;
        $dueDate = Carbon::parse($due)->startOfDay();
        if ($startDate && $dueDate->lt($startDate)) {
            throw ValidationException::withMessages(['schedule' => 'A task cannot be due before it starts.']);
        }
        $from = [$task->start_date?->toDateString(), $task->due_date?->toDateString()];
        $task->forceFill(['start_date' => $startDate, 'due_date' => $dueDate])->save();
        Activity::record('task.rescheduled', $task, [
            'start_date' => ['from' => $from[0], 'to' => $startDate?->toDateString()],
            'due_date' => ['from' => $from[1], 'to' => $dueDate->toDateString()],
        ], $task->project);
    }

    /** Takes the next numbered baseline: every task's start and due date, milestone and project due dates. */
    public function setBaseline(Project $project, User $by, ?string $note): Baseline
    {
        return TakeTurns::on($project, function () use ($project, $by, $note) {
            $baseline = Baseline::create([
                'project_id' => $project->id,
                'number' => ProjectNumbers::next(Baseline::class, (int) $project->id),
                'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                'created_by' => $by->id,
            ]);
            $rows = [['project_baseline_id' => $baseline->id, 'item_type' => 'project', 'item_id' => $project->id, 'start_date' => $project->start_date?->toDateString(), 'due_date' => $project->due_date?->toDateString()]];
            foreach ($project->milestones()->get() as $m) {
                $rows[] = ['project_baseline_id' => $baseline->id, 'item_type' => 'milestone', 'item_id' => $m->id, 'start_date' => null, 'due_date' => $m->due_date?->toDateString()];
            }
            foreach ($project->tasks()->get(['id', 'start_date', 'due_date']) as $t) {
                $rows[] = ['project_baseline_id' => $baseline->id, 'item_type' => 'task', 'item_id' => $t->id, 'start_date' => $t->start_date?->toDateString(), 'due_date' => $t->due_date?->toDateString()];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                BaselineItem::query()->insert($chunk);
            }
            Activity::record('baseline.set', $project, ['number' => $baseline->number]);

            return $baseline;
        });
    }
}
