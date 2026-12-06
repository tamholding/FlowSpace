<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageReaction;
use App\Models\User;
use App\Services\Notifier;
use App\Services\Realtime;
use App\Support\Present;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ChatController extends Controller
{
    private function member(Request $r, Conversation $c): void
    {
        abort_unless($c->hasMember($r->user()), 403, 'Join this conversation to see and send messages.');
    }

    private function room(Conversation $c): string { return "conversation:{$c->id}"; }

    public function index(Request $request)
    {
        $me = $request->user();
        return $me->conversations()->with('members')->get()->map(fn ($c) => Present::conversation($c, $me))->sortByDesc('last_message_at')->values();
    }

    public function browse(Request $request)
    {
        $me = $request->user();
        return Conversation::with('members')->where('type', 'channel')
            ->where(fn ($q) => $q->where('is_private', false)->orWhereHas('members', fn ($m) => $m->whereKey($me->id)))
            ->orderBy('name')->get()->map(fn ($c) => Present::conversation($c, $me));
    }

    public function show(Request $request, Conversation $conversation)
    {
        abort_unless($conversation->canView($request->user()), 403);
        return Present::conversation($conversation->load('members'), $request->user());
    }

    public function store(Request $request)
    {
        $me = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9][a-z0-9-_]*$/'],
            'topic' => 'nullable|string|max:250',
            'channel_type' => 'required|in:project,department,company',
            'is_private' => 'boolean',
            'project_id' => 'nullable|exists:projects,id',
            'department_id' => 'nullable|exists:departments,id',
            'member_ids' => 'nullable|array', 'member_ids.*' => 'exists:users,id',
        ], ['name.regex' => 'Use lowercase letters, numbers and hyphens only, with no spaces.']);
        abort_unless($me->can_(($data['is_private'] ?? false) ? 'create_private_channels' : 'create_public_channels'), 403, 'Your role can’t create this kind of channel.');
        if (Conversation::where('type', 'channel')->where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages(['name' => "#{$data['name']} already exists. Pick another name or join it from Browse channels."]);
        }
        $c = Conversation::create(collect($data)->except('member_ids')->all() + ['type' => 'channel', 'created_by' => $me->id, 'last_message_at' => now()]);
        $ids = collect($data['member_ids'] ?? [])->push($me->id)->unique();
        $c->members()->sync($ids->all());
        $this->system($c, "{$me->name} created #{$c->name}");
        Realtime::toUsers($ids, 'conversation.created', ['id' => $c->id]);
        return Present::conversation($c->load('members'), $me);
    }

    /** Find or create a DM (1 person) or group (2+ people). */
    public function direct(Request $request)
    {
        $me = $request->user();
        $data = $request->validate(['user_ids' => 'required|array|min:1', 'user_ids.*' => 'exists:users,id', 'name' => 'nullable|string|max:80']);
        $ids = collect($data['user_ids'])->map(fn ($v) => (int) $v)->push($me->id)->unique()->sort()->values();
        $type = $ids->count() === 2 ? 'dm' : 'group';
        $existing = Conversation::where('type', $type)->with('members')->whereHas('members', fn ($q) => $q->whereKey($me->id))->get()
            ->first(fn ($c) => $c->members->pluck('id')->sort()->values()->all() === $ids->all());
        if ($existing) {
            return Present::conversation($existing, $me);
        }
        $name = $type === 'group' ? ($data['name'] ?? User::whereIn('id', $ids->reject(fn ($i) => $i === $me->id))->pluck('name')->map(fn ($n) => explode(' ', $n)[0])->implode(', ')) : null;
        $c = Conversation::create(['type' => $type, 'name' => $name, 'created_by' => $me->id, 'last_message_at' => now()]);
        $c->members()->sync($ids->all());
        Realtime::toUsers($ids, 'conversation.created', ['id' => $c->id]);
        return Present::conversation($c->load('members'), $me);
    }

    public function update(Request $request, Conversation $conversation)
    {
        $this->member($request, $conversation);
        $me = $request->user();
        $data = $request->validate(['topic' => 'sometimes|nullable|string|max:250', 'name' => 'sometimes|string|max:60', 'is_muted' => 'sometimes|boolean', 'notify' => 'sometimes|in:all,mentions,none']);
        $pivot = collect($data)->only(['is_muted', 'notify'])->all();
        if ($pivot) $conversation->members()->updateExistingPivot($me->id, $pivot);
        $shared = collect($data)->only(['topic', 'name'])->all();
        if ($shared) {
            $conversation->update($shared);
            if (isset($shared['topic'])) $this->system($conversation, "{$me->name} set the topic: {$shared['topic']}");
            Realtime::emit($this->room($conversation), 'conversation.updated', ['id' => $conversation->id]);
        }
        return Present::conversation($conversation->fresh('members'), $me);
    }

    public function join(Request $request, Conversation $conversation)
    {
        $me = $request->user();
        abort_unless($conversation->type === 'channel' && ! $conversation->is_private && $me->role !== 'guest', 403, 'This channel is private. Ask a member to invite you.');
        $conversation->members()->syncWithoutDetaching([$me->id => ['last_read_message_id' => $conversation->messages()->max('id')]]);
        $this->system($conversation, "{$me->name} joined #{$conversation->name}");
        return Present::conversation($conversation->fresh('members'), $me);
    }

    public function leave(Request $request, Conversation $conversation)
    {
        $me = $request->user();
        $this->member($request, $conversation);
        abort_if($conversation->type === 'dm', 422, 'You can’t leave a direct message.');
        $conversation->members()->detach($me->id);
        $this->system($conversation, "{$me->name} left");
        Realtime::emit($this->room($conversation), 'conversation.updated', ['id' => $conversation->id]);
        return response()->noContent();
    }

    public function addMembers(Request $request, Conversation $conversation)
    {
        $this->member($request, $conversation);
        $data = $request->validate(['user_ids' => 'required|array', 'user_ids.*' => 'exists:users,id']);
        $conversation->members()->syncWithoutDetaching($data['user_ids']);
        $names = User::whereIn('id', $data['user_ids'])->pluck('name')->implode(', ');
        $this->system($conversation, "{$request->user()->name} added {$names}");
        Realtime::toUsers($data['user_ids'], 'conversation.created', ['id' => $conversation->id]);
        Realtime::emit($this->room($conversation), 'conversation.updated', ['id' => $conversation->id]);
        return Present::conversation($conversation->fresh('members'), $request->user());
    }

    public function messages(Request $request, Conversation $conversation)
    {
        abort_unless($conversation->canView($request->user()), 403);
        $q = $conversation->messages()->withTrashed()->whereNull('parent_id')->with(['reactions', 'attachments', 'quote'])->latest('id');
        if ($request->filled('before')) $q->where('id', '<', $request->integer('before'));
        $items = $q->limit(50)->get()->reverse()->values();
        return ['messages' => $items->map(fn ($m) => Present::message($m)), 'has_more' => $items->count() === 50];
    }

    public function thread(Request $request, Message $message)
    {
        abort_unless($message->conversation->canView($request->user()), 403);
        return [
            'parent' => Present::message($message),
            'replies' => $message->replies()->withTrashed()->with(['reactions', 'attachments'])->oldest('id')->get()->map(fn ($m) => Present::message($m)),
        ];
    }

    public function send(Request $request, Conversation $conversation)
    {
        $this->member($request, $conversation);
        $me = $request->user();
        $data = $request->validate([
            'body' => 'nullable|string|max:10000',
            'parent_id' => 'nullable|exists:messages,id',
            'quote_id' => 'nullable|exists:messages,id',
            'also_send' => 'boolean',
            'files' => 'nullable|array|max:10', 'files.*' => 'file|max:51200',
            'voice' => 'nullable|file|max:20480', 'voice_seconds' => 'nullable|integer|min:1|max:900',
        ]);
        $files = (array) $request->file('files', []);
        abort_if(trim((string) ($data['body'] ?? '')) === '' && ! $files && ! $request->hasFile('voice'), 422, 'Write a message or attach a file.');
        $type = $request->hasFile('voice') ? 'voice' : ($files ? (collect($files)->every(fn ($f) => str_starts_with((string) $f->getMimeType(), 'image/')) ? 'image' : 'file') : 'text');
        $msg = $conversation->messages()->create([
            'user_id' => $me->id, 'body' => $data['body'] ?? null, 'parent_id' => $data['parent_id'] ?? null,
            'quote_id' => $data['quote_id'] ?? null, 'type' => $type, 'voice_seconds' => $data['voice_seconds'] ?? null,
        ]);
        foreach (array_merge($files, $request->hasFile('voice') ? [$request->file('voice')] : []) as $f) {
            $msg->attachments()->create(['user_id' => $me->id, 'name' => $f->getClientOriginalName() ?: 'voice-message.webm', 'path' => $f->store('chat', 'public'), 'mime' => $f->getMimeType(), 'size' => $f->getSize()]);
        }
        $conversation->update(['last_message_at' => now()]);
        if ($msg->parent_id) {
            Message::whereKey($msg->parent_id)->increment('reply_count');
            Realtime::emit($this->room($conversation), 'message.updated', Present::message($msg->parent()->first()));
            if ($request->boolean('also_send')) {
                $echo = $conversation->messages()->create(['user_id' => $me->id, 'body' => $msg->body, 'type' => 'text']);
                Realtime::emit($this->room($conversation), 'message.created', Present::message($echo));
            }
        } else {
            $conversation->members()->updateExistingPivot($me->id, ['last_read_message_id' => $msg->id]);
        }
        $payload = Present::message($msg->fresh());
        Realtime::emit($this->room($conversation), 'message.created', $payload);
        $this->notifyMembers($conversation, $msg, $me);
        return $payload;
    }

    private function notifyMembers(Conversation $c, Message $msg, User $me): void
    {
        $c->loadMissing('members');
        $label = $c->type === 'channel' ? '#'.$c->name : ($c->type === 'group' ? $c->name : 'a direct message');
        $link = "/chat/{$c->id}";
        $body = mb_substr((string) ($msg->body ?: ($msg->type === 'voice' ? 'Voice message' : 'Shared a file')), 0, 200);
        $everyone = (bool) preg_match('/@(channel|here)\b/', (string) $msg->body);
        $mentioned = TaskController::mentions((string) $msg->body, $c->members);
        foreach ($c->members as $u) {
            if ($u->id === $me->id || $u->pivot->notify === 'none') continue;
            if ($everyone || $mentioned->contains('id', $u->id)) {
                Notifier::send($u, 'mention', "{$me->name} mentioned you in {$label}", $body, $link, $me, ['conversation_id' => $c->id]);
            } elseif ($c->type !== 'channel' && ! $u->pivot->is_muted) {
                Notifier::send($u, 'message', "{$me->name} sent you a message", $body, $link, $me, ['conversation_id' => $c->id]);
            } elseif ($c->type === 'channel' && $u->pivot->notify === 'all' && ! $u->pivot->is_muted) {
                Notifier::send($u, 'message', "{$me->name} in {$label}", $body, $link, $me, ['conversation_id' => $c->id]);
            }
        }
    }

    public function edit(Request $request, Message $message)
    {
        abort_unless($message->user_id === $request->user()->id, 403, 'You can only edit your own messages.');
        $data = $request->validate(['body' => 'required|string|max:10000']);
        $message->update(['body' => $data['body'], 'edited_at' => now()]);
        $payload = Present::message($message->fresh());
        Realtime::emit("conversation:{$message->conversation_id}", 'message.updated', $payload);
        return $payload;
    }

    public function destroy(Request $request, Message $message)
    {
        abort_unless($message->user_id === $request->user()->id || $request->user()->isAdmin(), 403, 'You can only delete your own messages.');
        $message->delete();
        $payload = Present::message($message);
        Realtime::emit("conversation:{$message->conversation_id}", 'message.updated', $payload);
        return $payload;
    }

    public function react(Request $request, Message $message)
    {
        $this->member($request, $message->conversation);
        $data = $request->validate(['emoji' => 'required|string|max:32']);
        $existing = MessageReaction::where(['message_id' => $message->id, 'user_id' => $request->user()->id, 'emoji' => $data['emoji']])->first();
        $existing ? $existing->delete() : MessageReaction::create(['message_id' => $message->id, 'user_id' => $request->user()->id, 'emoji' => $data['emoji']]);
        $payload = Present::message($message->fresh());
        Realtime::emit("conversation:{$message->conversation_id}", 'message.updated', $payload);
        return $payload;
    }

    public function pin(Request $request, Message $message)
    {
        $this->member($request, $message->conversation);
        $message->update($message->pinned_at ? ['pinned_at' => null, 'pinned_by' => null] : ['pinned_at' => now(), 'pinned_by' => $request->user()->id]);
        $payload = Present::message($message->fresh());
        Realtime::emit("conversation:{$message->conversation_id}", 'message.updated', $payload);
        return $payload;
    }

    public function pins(Request $request, Conversation $conversation)
    {
        abort_unless($conversation->canView($request->user()), 403);
        return $conversation->messages()->whereNotNull('pinned_at')->latest('pinned_at')->get()->map(fn ($m) => Present::message($m));
    }

    public function files(Request $request, Conversation $conversation)
    {
        abort_unless($conversation->canView($request->user()), 403);
        return \App\Models\Attachment::where('attachable_type', (new Message)->getMorphClass())
            ->whereIn('attachable_id', $conversation->messages()->select('id'))->latest()->take(50)->get();
    }

    public function read(Request $request, Conversation $conversation)
    {
        $this->member($request, $conversation);
        $id = $request->integer('message_id') ?: (int) $conversation->messages()->max('id');
        $me = $request->user();
        $current = (int) $conversation->members()->whereKey($me->id)->first()->pivot->last_read_message_id;
        if ($id > $current) {
            $conversation->members()->updateExistingPivot($me->id, ['last_read_message_id' => $id]);
            Realtime::emit($this->room($conversation), 'conversation.read', ['conversation_id' => $conversation->id, 'user_id' => $me->id, 'message_id' => $id]);
        }
        return ['last_read_message_id' => max($id, $current)];
    }

    public function search(Request $request, Conversation $conversation)
    {
        abort_unless($conversation->canView($request->user()), 403);
        $q = trim((string) $request->input('q'));
        if ($q === '') return [];
        return $conversation->messages()->where('body', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%')->latest('id')->limit(50)->get()->map(fn ($m) => Present::message($m));
    }

    private function system(Conversation $c, string $text): void
    {
        $m = $c->messages()->create(['user_id' => null, 'type' => 'system', 'body' => $text]);
        $c->update(['last_message_at' => now()]);
        Realtime::emit($this->room($c), 'message.created', Present::message($m));
    }
}
