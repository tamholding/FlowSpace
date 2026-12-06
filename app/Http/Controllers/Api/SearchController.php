<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Support\Present;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    public function __invoke(Request $request)
    {
        $me = $request->user();
        $q = trim((string) $request->input('q'));
        $limit = $request->input('type', 'all') === 'all' ? 6 : 50;
        if (mb_strlen($q) < 1) return ['projects' => [], 'tasks' => [], 'people' => [], 'messages' => [], 'files' => [], 'channels' => []];
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
        $projectIds = $me->isAdmin() ? Project::pluck('id') : $me->projects()->pluck('projects.id');
        $convIds = $me->conversations()->pluck('conversations.id');
        $taskQ = Task::with(['project:id,key', 'collaborators:id'])->whereIn('project_id', $projectIds)->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('description', 'like', $like)->orWhere('tags', 'like', $like));
        if (preg_match('/^([A-Za-z]+)-(\d+)$/', $q, $m)) {
            $taskQ->orWhere(fn ($w) => $w->whereIn('project_id', Project::where('key', strtoupper($m[1]))->whereIn('id', $projectIds)->pluck('id'))->where('number', $m[2]));
        }
        $msgType = (new Message)->getMorphClass();
        return [
            'projects' => Project::with(['members', 'channel'])->whereIn('id', $projectIds)->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('description', 'like', $like)->orWhere('key', $q))->limit($limit)->get()->map(fn ($p) => Present::project($p, $me)),
            'tasks' => $taskQ->limit($limit)->get()->map(fn ($t) => Present::task($t)),
            'people' => User::where('is_active', true)->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('title', 'like', $like)->orWhere('email', 'like', $like))->limit($limit)->get()->map(fn ($u) => Present::user($u)),
            'messages' => Message::whereIn('conversation_id', $convIds)->where('body', 'like', $like)->where('type', '!=', 'system')->latest('id')->limit($limit)->get()->map(fn ($m) => Present::message($m)),
            'files' => Attachment::where('name', 'like', $like)->where(fn ($w) => $w
                ->where(fn ($a) => $a->where('attachable_type', (new Project)->getMorphClass())->whereIn('attachable_id', $projectIds))
                ->orWhere(fn ($a) => $a->where('attachable_type', (new Task)->getMorphClass())->whereIn('attachable_id', Task::whereIn('project_id', $projectIds)->select('id')))
                ->orWhere(fn ($a) => $a->where('attachable_type', $msgType)->whereIn('attachable_id', Message::whereIn('conversation_id', $convIds)->select('id'))))
                ->latest()->limit($limit)->get()->map(fn ($a) => $a->toArray() + ['source_type' => class_basename($a->attachable_type), 'source_id' => $a->attachable_id, 'conversation_id' => $a->attachable_type === $msgType ? Message::withTrashed()->find($a->attachable_id)?->conversation_id : null]),
            'channels' => Conversation::with('members')->where('type', 'channel')->where(fn ($w) => $w->where('is_private', false)->orWhereIn('id', $convIds))->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('topic', 'like', $like))->limit($limit)->get()->map(fn ($c) => Present::conversation($c, $me)),
        ];
    }
}
