<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\Notifier;
use Illuminate\Http\Request;

class CalendarController extends Controller
{
    public function index(Request $request)
    {
        $me = $request->user();
        $from = $request->input('from', now()->startOfMonth()->subWeek()->toDateString());
        $to = $request->input('to', now()->endOfMonth()->addWeek()->toDateString());
        $events = Event::with('attendees:id')->where('starts_at', '<=', $to.' 23:59:59')->where('ends_at', '>=', $from)
            ->when(! $me->isAdmin(), fn ($q) => $q->where(fn ($w) => $w->where('type', 'team')->orWhere('created_by', $me->id)->orWhereHas('attendees', fn ($a) => $a->whereKey($me->id))))
            ->orderBy('starts_at')->get();
        $projectIds = $me->isAdmin() ? Project::pluck('id') : $me->projects()->pluck('projects.id');
        return [
            'events' => $events->map(fn ($e) => $this->event($e, $me)),
            'tasks' => Task::with('project:id,key,color')->whereIn('project_id', $projectIds)->whereBetween('due_date', [$from, $to])
                ->where(fn ($q) => $q->where('assignee_id', $me->id)->orWhereHas('collaborators', fn ($c) => $c->whereKey($me->id))->orWhere('created_by', $me->id))
                ->get(['id', 'project_id', 'number', 'title', 'status', 'due_date', 'assignee_id'])->map(fn ($t) => ['id' => $t->id, 'key' => $t->key, 'title' => $t->title, 'status' => $t->status, 'due_date' => $t->due_date->toDateString(), 'project_id' => $t->project_id, 'color' => $t->project->color]),
            'projects' => Project::whereIn('id', $projectIds)->whereBetween('deadline', [$from, $to])->get(['id', 'name', 'color', 'deadline']),
        ];
    }

    private function event(Event $e, User $me): array
    {
        return $e->only(['id', 'title', 'type', 'description', 'location', 'project_id', 'created_by']) + [
            'starts_at' => $e->starts_at->format('Y-m-d\TH:i:s'), 'ends_at' => $e->ends_at->format('Y-m-d\TH:i:s'),
            'attendees' => $e->attendees->map(fn ($a) => ['id' => $a->id, 'rsvp' => $a->pivot->rsvp])->values(),
            'my_rsvp' => optional($e->attendees->firstWhere('id', $me->id))->pivot?->rsvp,
        ];
    }

    public function store(Request $request)
    {
        $me = $request->user();
        $data = $this->validated($request);
        $event = Event::create(collect($data)->except('attendee_ids')->all() + ['created_by' => $me->id]);
        $ids = collect($data['attendee_ids'] ?? [])->push($me->id)->unique();
        $event->attendees()->sync($ids->mapWithKeys(fn ($id) => [$id => ['rsvp' => $id === $me->id ? 'yes' : 'pending']])->all());
        Notifier::send(User::whereIn('id', $ids)->get(), 'project', "{$me->name} invited you to {$event->title}", $event->starts_at->format('D, M j · H:i'), '/calendar', $me);
        return $this->event($event->load('attendees'), $me);
    }

    public function update(Request $request, Event $event)
    {
        abort_unless($event->created_by === $request->user()->id || $request->user()->isAdmin(), 403, 'Only the organizer can edit this event.');
        $data = $this->validated($request);
        $event->update(collect($data)->except('attendee_ids')->all());
        if (isset($data['attendee_ids'])) {
            $event->attendees()->syncWithoutDetaching(collect($data['attendee_ids'])->push($event->created_by)->unique()->all());
        }
        return $this->event($event->load('attendees'), $request->user());
    }

    public function destroy(Request $request, Event $event)
    {
        abort_unless($event->created_by === $request->user()->id || $request->user()->isAdmin(), 403, 'Only the organizer can delete this event.');
        Notifier::send($event->attendees, 'project', "{$event->title} was cancelled", $event->starts_at->format('D, M j · H:i'), '/calendar', $request->user());
        $event->delete();
        return response()->noContent();
    }

    public function rsvp(Request $request, Event $event)
    {
        $data = $request->validate(['rsvp' => 'required|in:yes,maybe,no']);
        $event->attendees()->syncWithoutDetaching([$request->user()->id => ['rsvp' => $data['rsvp']]]);
        return $this->event($event->load('attendees'), $request->user());
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'title' => 'required|string|max:160', 'type' => 'required|in:meeting,team', 'description' => 'nullable|string|max:2000',
            'starts_at' => 'required|date', 'ends_at' => 'required|date|after:starts_at', 'location' => 'nullable|string|max:200',
            'project_id' => 'nullable|exists:projects,id', 'attendee_ids' => 'nullable|array', 'attendee_ids.*' => 'exists:users,id',
        ], ['ends_at.after' => 'The event must end after it starts.']);
    }
}
