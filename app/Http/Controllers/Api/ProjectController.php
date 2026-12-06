<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Attachment;
use App\Models\Conversation;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\Notifier;
use App\Services\Realtime;
use App\Support\Present;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ProjectController extends Controller
{
    private function visible(User $me)
    {
        return Project::with(['members', 'channel'])->when(! $me->isAdmin(), fn ($q) => $q->where(fn ($w) => $w->whereHas('members', fn ($m) => $m->whereKey($me->id))->orWhere('manager_id', $me->id)));
    }

    private function authorizeView(Request $r, Project $p): void
    {
        abort_unless($p->hasMember($r->user()), 403, 'You don’t have access to this project. Ask its manager to add you.');
    }

    private function authorizeManage(Request $r, Project $p): void
    {
        $me = $r->user();
        abort_unless($me->isAdmin() || $p->manager_id === $me->id || $me->can_('manage_projects'), 403, 'Only the project manager or an admin can change this project.');
    }

    public function index(Request $request)
    {
        $me = $request->user();
        return $this->visible($me)->get()->map(fn ($p) => Present::project($p, $me));
    }

    public function store(Request $request)
    {
        $me = $request->user();
        abort_unless($me->can_('create_projects'), 403, 'Your role can’t create projects. Ask an admin or project manager.');
        $data = $this->validated($request);
        $data['key'] = $this->uniqueKey($data['key'] ?? null, $data['name']);
        $data['created_by'] = $me->id;
        $data['manager_id'] ??= $me->id;
        $project = Project::create($data);
        $members = collect($request->input('member_ids', []))->push($me->id, $project->manager_id)->unique();
        $project->members()->sync($members->mapWithKeys(fn ($id) => [$id => ['is_favorite' => $id === $me->id]])->all());
        $this->storeFiles($request, $project);
        // every project gets its own channel
        $channel = Conversation::create(['type' => 'channel', 'name' => 'proj-'.Str::slug(Str::limit($project->name, 30, '')), 'topic' => $project->name, 'channel_type' => 'project', 'project_id' => $project->id, 'created_by' => $me->id]);
        $channel->members()->sync($members->all());
        Activity::log($me, 'project.created', "created the project {$project->name}", $project, $project->id);
        Notifier::send(User::whereIn('id', $members)->get(), 'project', "{$me->name} added you to {$project->name}", '', "/projects/{$project->id}", $me);
        Realtime::toUsers($members, 'project.updated', ['id' => $project->id]);
        return Present::project($project->fresh(['members', 'channel']), $me);
    }

    public function show(Request $request, Project $project)
    {
        $this->authorizeView($request, $project);
        $project->load(['members', 'channel', 'attachments.user']);
        return Present::project($project, $request->user()) + [
            'attachments' => $project->attachments->sortByDesc('id')->values(),
            'activity' => Activity::with('user')->where('project_id', $project->id)->latest()->take(15)->get()->map(fn ($a) => ['id' => $a->id, 'user_id' => $a->user_id, 'description' => $a->description, 'subject_type' => class_basename((string) $a->subject_type), 'subject_id' => $a->subject_id, 'created_at' => $a->created_at]),
            'logged_minutes' => (int) \App\Models\TimeEntry::whereIn('task_id', $project->tasks()->pluck('id'))->sum('minutes'),
            'estimate_hours' => (float) $project->tasks()->sum('estimate_hours'),
        ];
    }

    public function update(Request $request, Project $project)
    {
        $this->authorizeManage($request, $project);
        $before = $project->health;
        $project->update($this->validated($request, true));
        if ($request->has('member_ids')) {
            $ids = collect($request->input('member_ids'))->push($project->manager_id)->unique();
            $existing = $project->members()->pluck('users.id');
            $project->members()->syncWithPivotValues($ids->all(), [], true);
            $project->channel?->members()->sync($ids->all());
            $added = $ids->diff($existing);
            if ($added->isNotEmpty()) {
                Notifier::send(User::whereIn('id', $added)->get(), 'project', "{$request->user()->name} added you to {$project->name}", '', "/projects/{$project->id}", $request->user());
            }
        }
        $this->storeFiles($request, $project);
        if ($before !== $project->health) {
            Activity::log($request->user(), 'project.health', 'changed health to '.str_replace('_', ' ', $project->health), $project, $project->id);
            Notifier::send($project->members, 'project', "{$project->name} is now ".str_replace('_', ' ', $project->health), '', "/projects/{$project->id}", $request->user());
        }
        Realtime::emit("project:{$project->id}", 'project.updated', ['id' => $project->id]);
        return Present::project($project->fresh(['members', 'channel']), $request->user());
    }

    public function destroy(Request $request, Project $project)
    {
        $this->authorizeManage($request, $project);
        $ids = $project->members()->pluck('users.id');
        $project->channel?->delete();
        $project->delete();
        Realtime::toUsers($ids, 'project.deleted', ['id' => $project->id]);
        return response()->noContent();
    }

    public function upload(Request $request, Project $project)
    {
        $this->authorizeView($request, $project);
        $request->validate(['files' => 'required|array', 'files.*' => 'file|max:51200']);
        $created = $this->storeFiles($request, $project);
        Activity::log($request->user(), 'project.files', 'uploaded '.count($created).' file(s)', $project, $project->id);
        return $created;
    }

    public function deleteFile(Request $request, Project $project, Attachment $attachment)
    {
        $this->authorizeView($request, $project);
        abort_unless($attachment->attachable_id === $project->id && $attachment->attachable_type === $project->getMorphClass(), 404);
        abort_unless($attachment->user_id === $request->user()->id || $request->user()->isAdmin() || $project->manager_id === $request->user()->id, 403);
        \Storage::disk('public')->delete($attachment->path);
        $attachment->delete();
        return response()->noContent();
    }

    private function storeFiles(Request $request, $model): array
    {
        $out = [];
        foreach ((array) $request->file('files', []) as $file) {
            $out[] = $model->attachments()->create([
                'user_id' => $request->user()->id, 'name' => $file->getClientOriginalName(),
                'path' => $file->store('attachments', 'public'), 'mime' => $file->getMimeType(), 'size' => $file->getSize(),
            ]);
        }
        return $out;
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|required' : 'required';
        return $request->validate([
            'name' => "$req|string|max:120",
            'key' => 'nullable|string|max:6|alpha',
            'description' => 'nullable|string|max:5000',
            'color' => 'nullable|string|max:16',
            'manager_id' => 'nullable|exists:users,id',
            'priority' => 'sometimes|in:low,medium,high,urgent',
            'health' => 'sometimes|in:'.implode(',', Project::HEALTH),
            'start_date' => 'nullable|date',
            'deadline' => 'nullable|date|after_or_equal:start_date',
        ], ['deadline.after_or_equal' => 'The deadline must be on or after the start date.']);
    }

    private function uniqueKey(?string $key, string $name): string
    {
        $base = $key ? strtoupper($key) : strtoupper(substr(preg_replace('/[^A-Za-z]/', '', collect(explode(' ', $name))->map(fn ($w) => $w[0] ?? '')->implode('')).'XXX', 0, 3));
        $key = $base;
        $i = 1;
        while (Project::where('key', $key)->exists()) {
            $key = substr($base, 0, 5).(++$i);
        }
        return $key;
    }
}
