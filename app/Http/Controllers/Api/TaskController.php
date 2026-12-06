<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Project;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\Notifier;
use App\Services\Realtime;
use App\Support\Present;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TaskController extends Controller
{
    public const LABEL = ['todo' => 'To Do', 'in_progress' => 'In Progress', 'review' => 'Review', 'done' => 'Done'];

    private function baseQuery()
    {
        return Task::with(['project:id,key', 'collaborators:id'])
            ->withCount(['comments', 'attachments', 'subtasks', 'subtasks as subtasks_done_count' => fn ($q) => $q->where('is_done', true)])
            ->withSum(['timeEntries as logged_minutes' => fn ($q) => $q->whereNotNull('ended_at')], 'minutes');
    }

    private function guard(Request $r, Task $t): void
    {
        abort_unless($t->project->hasMember($r->user()), 403, 'You don’t have access to this task’s project.');
    }

    private function broadcast(Task $task, string $event = 'task.updated'): void
    {
        Realtime::emit("project:{$task->project_id}", $event, ['id' => $task->id, 'project_id' => $task->project_id]);
    }

    public function index(Request $request)
    {
        $me = $request->user();
        $q = $this->baseQuery();
        if ($request->filled('project_id')) {
            $project = Project::findOrFail($request->integer('project_id'));
            abort_unless($project->hasMember($me), 403);
            $q->where('project_id', $project->id);
        } elseif (! $me->isAdmin()) {
            $q->whereHas('project', fn ($p) => $p->whereHas('members', fn ($m) => $m->whereKey($me->id))->orWhere('manager_id', $me->id));
        }
        if ($request->boolean('mine')) {
            $q->where(fn ($w) => $w->where('assignee_id', $me->id)->orWhereHas('collaborators', fn ($c) => $c->whereKey($me->id)));
        }
        foreach (['status', 'priority', 'assignee_id'] as $f) {
            if ($request->filled($f)) $q->where($f, $request->input($f));
        }
        if ($request->filled('from')) $q->whereDate('due_date', '>=', $request->input('from'));
        if ($request->filled('to')) $q->whereDate('due_date', '<=', $request->input('to'));
        return $q->orderBy('position')->orderBy('id')->limit(1000)->get()->map(fn ($t) => Present::task($t));
    }

    public function store(Request $request)
    {
        $me = $request->user();
        abort_unless($me->can_('manage_tasks'), 403, 'Guests can’t create tasks.');
        $data = $this->validated($request);
        $this->checkDates($data);
        $project = Project::findOrFail($data['project_id']);
        abort_unless($project->hasMember($me), 403);
        $task = DB::transaction(function () use ($data, $project, $me) {
            $project->increment('task_counter');
            $data['number'] = $project->fresh()->task_counter;
            $data['created_by'] = $me->id;
            $data['assignee_id'] ??= $me->id;
            $data['position'] = (int) Task::where('project_id', $project->id)->where('status', $data['status'] ?? 'todo')->max('position') + 1;
            if (($data['status'] ?? 'todo') === 'done') $data['completed_at'] = now();
            return Task::create(collect($data)->except('collaborator_ids')->all());
        });
        $task->collaborators()->sync($request->input('collaborator_ids', []));
        foreach ((array) $request->input('subtasks', []) as $i => $title) {
            if (trim((string) $title) !== '') $task->subtasks()->create(['title' => $title, 'position' => $i]);
        }
        Activity::log($me, 'task.created', 'created this task', $task, $project->id);
        if ($task->assignee_id && $task->assignee_id !== $me->id) {
            Notifier::send(User::find($task->assignee_id), 'task_assigned', "{$me->name} assigned you {$task->key} {$task->title}", '', "/tasks/{$task->id}", $me);
        }
        $this->broadcast($task, 'task.created');
        return Present::task($this->baseQuery()->find($task->id));
    }

    public function show(Request $request, Task $task)
    {
        $this->guard($request, $task);
        return Present::taskFull($task, $request->user());
    }

    public function update(Request $request, Task $task)
    {
        $this->guard($request, $task);
        $me = $request->user();
        abort_unless($me->can_('manage_tasks') || $task->assignee_id === $me->id, 403, 'Your role can’t edit tasks.');
        $data = $this->validated($request, true);
        $this->checkDates($data, $task);
        $before = $task->only(['status', 'priority', 'assignee_id', 'due_date', 'start_date', 'title', 'description']);
        if (isset($data['status']) && $data['status'] !== $task->status) {
            $data['completed_at'] = $data['status'] === 'done' ? now() : null;
            if (! isset($data['position'])) {
                $data['position'] = (int) Task::where('project_id', $task->project_id)->where('status', $data['status'])->max('position') + 1;
            }
        }
        $task->update(collect($data)->except(['collaborator_ids', 'project_id'])->all());
        if ($request->has('collaborator_ids')) {
            $prev = $task->collaborators()->pluck('users.id');
            $task->collaborators()->sync($data['collaborator_ids'] ?? []);
            foreach (collect($data['collaborator_ids'] ?? [])->diff($prev) as $uid) {
                Activity::log($me, 'task.collaborator', 'added '.User::find($uid)?->name.' as a collaborator', $task, $task->project_id);
                Notifier::send(User::find($uid), 'task_assigned', "{$me->name} added you to {$task->key} {$task->title}", '', "/tasks/{$task->id}", $me);
            }
        }
        $this->logChanges($me, $task, $before);
        $this->broadcast($task);
        return Present::taskFull($task->fresh(), $me);
    }

    private function logChanges(User $me, Task $task, array $before): void
    {
        $watchers = User::whereIn('id', $task->watchers())->get();
        if ($before['status'] !== $task->status) {
            Activity::log($me, 'task.status', 'moved this task from '.self::LABEL[$before['status']].' to '.self::LABEL[$task->status], $task, $task->project_id);
            Notifier::send($watchers, 'task_status', "{$me->name} moved {$task->key} to ".self::LABEL[$task->status], $task->title, "/tasks/{$task->id}", $me);
        }
        if ($before['assignee_id'] !== $task->assignee_id && $task->assignee_id) {
            Activity::log($me, 'task.assign', 'assigned this task to '.$task->assignee?->name, $task, $task->project_id);
            Notifier::send($task->assignee, 'task_assigned', "{$me->name} assigned you {$task->key} {$task->title}", '', "/tasks/{$task->id}", $me);
        }
        if ($before['priority'] !== $task->priority) Activity::log($me, 'task.priority', 'set priority to '.$task->priority, $task, $task->project_id);
        if ((string) $before['due_date'] !== (string) $task->due_date) Activity::log($me, 'task.due', 'changed the due date to '.($task->due_date?->format('M j') ?? 'none'), $task, $task->project_id);
        if ($before['title'] !== $task->title) Activity::log($me, 'task.title', 'renamed the task', $task, $task->project_id);
        if ($before['description'] !== $task->description) Activity::log($me, 'task.description', 'updated the description', $task, $task->project_id);
    }

    /** Kanban drop: set status and the full order of the target column. */
    public function move(Request $request)
    {
        $data = $request->validate(['task_id' => 'required|exists:tasks,id', 'status' => 'required|in:'.implode(',', Task::STATUSES), 'ordered_ids' => 'required|array', 'ordered_ids.*' => 'integer']);
        $task = Task::findOrFail($data['task_id']);
        $this->guard($request, $task);
        $before = $task->only(['status', 'priority', 'assignee_id', 'due_date', 'start_date', 'title', 'description']);
        DB::transaction(function () use ($data, $task) {
            $task->update(['status' => $data['status'], 'completed_at' => $data['status'] === 'done' ? ($task->completed_at ?? now()) : null]);
            foreach ($data['ordered_ids'] as $i => $id) {
                Task::whereKey($id)->where("project_id", $task->project_id)->update(["position" => $i]);
            }
        });
        $this->logChanges($request->user(), $task->fresh(), $before);
        $this->broadcast($task);
        return Present::task($this->baseQuery()->find($task->id));
    }

    public function destroy(Request $request, Task $task)
    {
        $this->guard($request, $task);
        $me = $request->user();
        abort_unless($me->isAdmin() || $me->can_('manage_projects') || $task->project->manager_id === $me->id || $task->created_by === $me->id, 403, 'Only the task’s creator or the project manager can delete it.');
        $task->delete();
        $this->broadcast($task, 'task.deleted');
        return response()->noContent();
    }

    public function duplicate(Request $request, Task $task)
    {
        $this->guard($request, $task);
        $project = $task->project;
        $project->increment('task_counter');
        $copy = $task->replicate(['completed_at']);
        $copy->fill(['number' => $project->fresh()->task_counter, 'title' => $task->title.' (copy)', 'status' => 'todo', 'created_by' => $request->user()->id])->save();
        $copy->collaborators()->sync($task->collaborators()->pluck('users.id'));
        foreach ($task->subtasks as $s) $copy->subtasks()->create(['title' => $s->title, 'position' => $s->position]);
        Activity::log($request->user(), 'task.created', 'created this task from '.$task->key, $copy, $project->id);
        $this->broadcast($copy, 'task.created');
        return Present::taskFull($copy, $request->user());
    }

    // ---- subtasks
    public function addSubtask(Request $request, Task $task)
    {
        $this->guard($request, $task);
        $data = $request->validate(['title' => 'required|string|max:255']);
        $task->subtasks()->create(['title' => $data['title'], 'position' => (int) $task->subtasks()->max('position') + 1]);
        $this->broadcast($task);
        return Present::taskFull($task, $request->user());
    }

    public function updateSubtask(Request $request, Task $task, Subtask $subtask)
    {
        $this->guard($request, $task);
        abort_unless($subtask->task_id === $task->id, 404);
        $subtask->update($request->validate(['title' => 'sometimes|string|max:255', 'is_done' => 'sometimes|boolean']));
        if ($request->boolean('is_done')) Activity::log($request->user(), 'subtask.done', "completed subtask {$subtask->title}", $task, $task->project_id);
        $this->broadcast($task);
        return Present::taskFull($task, $request->user());
    }

    public function deleteSubtask(Request $request, Task $task, Subtask $subtask)
    {
        $this->guard($request, $task);
        abort_unless($subtask->task_id === $task->id, 404);
        $subtask->delete();
        $this->broadcast($task);
        return Present::taskFull($task, $request->user());
    }

    // ---- discussion
    public function comment(Request $request, Task $task)
    {
        $this->guard($request, $task);
        $me = $request->user();
        $data = $request->validate(['body' => 'required_without:files|nullable|string|max:5000', 'files' => 'nullable|array', 'files.*' => 'file|max:51200']);
        $comment = $task->comments()->create(['user_id' => $me->id, 'body' => (string) ($data['body'] ?? '')]);
        foreach ((array) $request->file('files', []) as $f) {
            $comment->attachments()->create(['user_id' => $me->id, 'name' => $f->getClientOriginalName(), 'path' => $f->store('attachments', 'public'), 'mime' => $f->getMimeType(), 'size' => $f->getSize()]);
        }
        Activity::log($me, 'task.comment', 'commented', $task, $task->project_id);
        $mentioned = $this->mentions((string) $comment->body, $task->project->members);
        Notifier::send($mentioned, 'mention', "{$me->name} mentioned you on {$task->key}", mb_substr($comment->body, 0, 200), "/tasks/{$task->id}", $me);
        Notifier::send(User::whereIn('id', $task->watchers())->whereNotIn('id', $mentioned->pluck('id'))->get(), 'task_status', "{$me->name} commented on {$task->key}", mb_substr($comment->body, 0, 200), "/tasks/{$task->id}", $me);
        Realtime::emit("project:{$task->project_id}", 'task.comment', ['task_id' => $task->id, 'comment' => ['id' => $comment->id, 'user_id' => $me->id, 'body' => $comment->body, 'created_at' => $comment->created_at, 'attachments' => $comment->attachments]]);
        return Present::taskFull($task, $me);
    }

    public function deleteComment(Request $request, Task $task, TaskComment $comment)
    {
        abort_unless($comment->task_id === $task->id && ($comment->user_id === $request->user()->id || $request->user()->isAdmin()), 403);
        $comment->delete();
        $this->broadcast($task);
        return Present::taskFull($task, $request->user());
    }

    public static function mentions(string $text, $pool)
    {
        return collect($pool)->filter(function ($u) use ($text) {
            $first = explode(' ', $u->name)[0];
            return preg_match('/@'.preg_quote($first, '/').'\b/ui', $text) || preg_match('/@'.preg_quote($u->name, '/').'\b/ui', $text);
        })->values();
    }

    public function upload(Request $request, Task $task)
    {
        $this->guard($request, $task);
        $request->validate(['files' => 'required|array', 'files.*' => 'file|max:51200']);
        foreach ($request->file('files') as $f) {
            $task->attachments()->create(['user_id' => $request->user()->id, 'name' => $f->getClientOriginalName(), 'path' => $f->store('attachments', 'public'), 'mime' => $f->getMimeType(), 'size' => $f->getSize()]);
        }
        Activity::log($request->user(), 'task.files', 'attached '.count($request->file('files')).' file(s)', $task, $task->project_id);
        $this->broadcast($task);
        return Present::taskFull($task, $request->user());
    }

    // ---- time tracking
    public function startTimer(Request $request, Task $task)
    {
        $this->guard($request, $task);
        $me = $request->user();
        // stop any other running timer first
        TimeEntry::where('user_id', $me->id)->whereNull('ended_at')->get()->each(fn ($e) => $e->update(['ended_at' => now(), 'minutes' => max(1, (int) $e->started_at->diffInMinutes(now()))]));
        TimeEntry::create(['task_id' => $task->id, 'user_id' => $me->id, 'started_at' => now()]);
        return Present::taskFull($task, $me);
    }

    public function stopTimer(Request $request, Task $task)
    {
        $this->guard($request, $task);
        $me = $request->user();
        $entry = TimeEntry::where('task_id', $task->id)->where('user_id', $me->id)->whereNull('ended_at')->first();
        abort_unless($entry, 422, 'There is no running timer on this task.');
        $mins = max(1, (int) $entry->started_at->diffInMinutes(now()));
        $entry->update(['ended_at' => now(), 'minutes' => $mins]);
        Activity::log($me, 'task.time', 'logged '.intdiv($mins, 60).'h '.($mins % 60).'m', $task, $task->project_id);
        $this->broadcast($task);
        return Present::taskFull($task, $me);
    }

    public function logTime(Request $request, Task $task)
    {
        $this->guard($request, $task);
        $data = $request->validate(['minutes' => 'required|integer|min:1|max:1440', 'note' => 'nullable|string|max:255']);
        TimeEntry::create(['task_id' => $task->id, 'user_id' => $request->user()->id, 'started_at' => now()->subMinutes($data['minutes']), 'ended_at' => now(), 'minutes' => $data['minutes'], 'note' => $data['note'] ?? null]);
        Activity::log($request->user(), 'task.time', 'logged '.intdiv($data['minutes'], 60).'h '.($data['minutes'] % 60).'m', $task, $task->project_id);
        $this->broadcast($task);
        return Present::taskFull($task, $request->user());
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|required' : 'required';
        return $request->validate([
            'project_id' => "$req|exists:projects,id",
            'title' => "$req|string|max:255",
            'description' => 'nullable|string|max:20000',
            'status' => 'sometimes|in:'.implode(',', Task::STATUSES),
            'priority' => 'sometimes|in:'.implode(',', Task::PRIORITIES),
            'assignee_id' => 'nullable|exists:users,id',
            'collaborator_ids' => 'sometimes|array', 'collaborator_ids.*' => 'exists:users,id',
            'start_date' => 'nullable|date',
            'due_date' => 'nullable|date',
            'category' => 'nullable|string|max:60',
            'tags' => 'nullable|array', 'tags.*' => 'string|max:40',
            'estimate_hours' => 'nullable|numeric|min:0|max:9999',
            'position' => 'sometimes|integer|min:0',
        ]);
    }

    private function checkDates(array $data, ?Task $task = null): void
    {
        $start = array_key_exists('start_date', $data) ? $data['start_date'] : $task?->start_date?->toDateString();
        $due = array_key_exists('due_date', $data) ? $data['due_date'] : $task?->due_date?->toDateString();
        if ($start && $due && strtotime($due) < strtotime($start)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['due_date' => 'The due date can’t be before the start date.']);
        }
    }
}
