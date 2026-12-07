<?php

namespace App\Support;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;

/** Shapes models into the JSON the React app expects. */
class Present
{
    /** Public URL for a file on the public disk, without doubled slashes. */
    public static function fileUrl(string $path): string
    {
        $base = rtrim((string) config('filesystems.disks.public.url'), '/');
        return $base.'/'.ltrim(str_replace('\\', '/', $path), '/');
    }

    public static function user(?User $u): ?array
    {
        if (! $u) return null;
        return [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'title' => $u->title, 'role' => $u->role,
            'department_id' => $u->department_id, 'status' => $u->status, 'timezone' => $u->timezone,
            'avatar_color' => $u->avatar_color, 'avatar_url' => $u->avatar_path ? self::fileUrl($u->avatar_path).'?v='.optional($u->updated_at)->timestamp : null,
            'initials' => $u->initials, 'bio' => $u->bio, 'phone' => $u->phone, 'weekly_capacity' => $u->weekly_capacity,
            'is_active' => $u->is_active, 'last_seen_at' => $u->last_seen_at,
        ];
    }

    public static function project(Project $p, ?User $viewer = null): array
    {
        $counts = $p->tasks()->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status');
        $total = (int) $counts->sum();
        return [
            'id' => $p->id, 'name' => $p->name, 'key' => $p->key, 'color' => $p->color, 'description' => $p->description,
            'manager_id' => $p->manager_id, 'priority' => $p->priority, 'health' => $p->health,
            'start_date' => $p->start_date?->toDateString(), 'deadline' => $p->deadline?->toDateString(),
            'member_ids' => $p->members->pluck('id')->values(),
            'is_favorite' => $viewer ? (bool) optional($p->members->firstWhere('id', $viewer->id))->pivot?->is_favorite : false,
            'task_counts' => ['total' => $total] + collect(Task::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])->all(),
            'overdue_count' => $p->tasks()->where('status', '!=', 'done')->whereDate('due_date', '<', now()->toDateString())->count(),
            'progress' => $p->health === 'completed' ? 100 : ($total ? (int) round(($counts['done'] ?? 0) / $total * 100) : 0),
            'channel_id' => $p->channel?->id,
            'created_at' => $p->created_at,
        ];
    }

    public static function task(Task $t): array
    {
        return [
            'id' => $t->id, 'key' => $t->key, 'number' => $t->number, 'project_id' => $t->project_id,
            'title' => $t->title, 'status' => $t->status, 'priority' => $t->priority,
            'assignee_id' => $t->assignee_id, 'collaborator_ids' => $t->collaborators->pluck('id')->values(),
            'start_date' => $t->start_date?->toDateString(), 'due_date' => $t->due_date?->toDateString(),
            'tags' => $t->tags ?? [], 'category' => $t->category, 'estimate_hours' => $t->estimate_hours,
            'position' => $t->position,
            'subtasks_total' => $t->subtasks_count ?? $t->subtasks->count(),
            'subtasks_done' => $t->subtasks_done_count ?? $t->subtasks->where('is_done', true)->count(),
            'comments_count' => $t->comments_count ?? 0,
            'attachments_count' => $t->attachments_count ?? 0,
            'logged_minutes' => (int) ($t->logged_minutes ?? 0),
            'completed_at' => $t->completed_at,
        ];
    }

    public static function taskFull(Task $t, User $viewer): array
    {
        $t->load(['project', 'collaborators', 'subtasks', 'comments.user', 'comments.attachments', 'attachments', 'activities.user', 'timeEntries']);
        $running = $t->timeEntries->first(fn ($e) => $e->user_id === $viewer->id && ! $e->ended_at);
        return static::task($t) + [
            'description' => $t->description,
            'created_by' => $t->created_by, 'created_at' => $t->created_at,
            'subtasks' => $t->subtasks->map(fn ($s) => ['id' => $s->id, 'title' => $s->title, 'is_done' => $s->is_done])->values(),
            'attachments' => $t->attachments->values(),
            'comments' => $t->comments->map(fn ($c) => ['id' => $c->id, 'user_id' => $c->user_id, 'body' => $c->body, 'created_at' => $c->created_at, 'attachments' => $c->attachments])->values(),
            'activity' => $t->activities->take(50)->map(fn ($a) => ['id' => $a->id, 'user_id' => $a->user_id, 'description' => $a->description, 'created_at' => $a->created_at])->values(),
            'logged_minutes' => (int) $t->timeEntries->whereNotNull('ended_at')->sum('minutes'),
            'running_timer' => $running ? ['id' => $running->id, 'started_at' => $running->started_at] : null,
            'time_entries' => $t->timeEntries->whereNotNull('ended_at')->sortByDesc('id')->take(20)->map(fn ($e) => ['id' => $e->id, 'user_id' => $e->user_id, 'minutes' => $e->minutes, 'note' => $e->note, 'ended_at' => $e->ended_at])->values(),
        ];
    }

    public static function message(Message $m, ?int $viewerId = null): array
    {
        if ($m->trashed()) {
            return ['id' => $m->id, 'conversation_id' => $m->conversation_id, 'user_id' => $m->user_id, 'parent_id' => $m->parent_id, 'deleted' => true, 'created_at' => $m->created_at, 'reply_count' => $m->reply_count, 'reactions' => []];
        }
        $m->loadMissing(['reactions', 'attachments', 'quote']);
        return [
            'id' => $m->id, 'conversation_id' => $m->conversation_id, 'user_id' => $m->user_id,
            'parent_id' => $m->parent_id, 'type' => $m->type, 'body' => $m->body,
            'voice_seconds' => $m->voice_seconds, 'reply_count' => $m->reply_count,
            'reply_user_ids' => $m->reply_count ? $m->replies()->distinct()->pluck('user_id')->take(4)->values() : [],
            'last_reply_at' => $m->reply_count ? $m->replies()->max('created_at') : null,
            'quote' => $m->quote ? ['id' => $m->quote->id, 'user_id' => $m->quote->user_id, 'body' => $m->quote->trashed() ? null : mb_substr((string) $m->quote->body, 0, 160)] : null,
            'edited_at' => $m->edited_at, 'pinned_at' => $m->pinned_at, 'pinned_by' => $m->pinned_by,
            'attachments' => $m->attachments->values(),
            'reactions' => $m->reactions->groupBy('emoji')->map(fn ($g, $e) => ['emoji' => $e, 'user_ids' => $g->pluck('user_id')->values()])->values(),
            'created_at' => $m->created_at,
            'deleted' => false,
        ];
    }

    public static function conversation(Conversation $c, User $viewer): array
    {
        $member = $c->members->firstWhere('id', $viewer->id);
        $lastRead = $member?->pivot?->last_read_message_id ?? 0;
        $last = $c->messages()->whereNull('parent_id')->latest('id')->first();
        $others = $c->members->where('id', '!=', $viewer->id)->values();
        // highest message id each other member has read (for read receipts in DMs/groups)
        return [
            'id' => $c->id, 'type' => $c->type, 'name' => $c->name, 'topic' => $c->topic,
            'channel_type' => $c->channel_type, 'is_private' => $c->is_private,
            'project_id' => $c->project_id, 'department_id' => $c->department_id,
            'member_ids' => $c->members->pluck('id')->values(),
            'is_member' => (bool) $member,
            'is_muted' => (bool) $member?->pivot?->is_muted,
            'notify' => $member?->pivot?->notify ?? 'mentions',
            'unread' => $member ? $c->messages()->whereNull('parent_id')->where('id', '>', $lastRead)->where('user_id', '!=', $viewer->id)->count() : 0,
            'last_read_message_id' => $lastRead,
            'read_by' => $others->mapWithKeys(fn ($u) => [$u->id => (int) $u->pivot->last_read_message_id]),
            'last_message' => $last ? ['id' => $last->id, 'user_id' => $last->user_id, 'type' => $last->type, 'body' => $last->trashed() ? null : mb_substr((string) $last->body, 0, 120), 'created_at' => $last->created_at] : null,
            'last_message_at' => $c->last_message_at,
            'created_at' => $c->created_at,
        ];
    }
}
