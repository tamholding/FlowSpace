<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Event;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\Attendance;
use App\Support\Present;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request)
    {
        $me = $request->user();
        $projectIds = $me->isAdmin() ? Project::pluck('id') : $me->projects()->pluck('projects.id');
        $tasks = Task::whereIn('project_id', $projectIds);
        $today = now()->toDateString();
        $weeks = collect(range(11, 0))->map(function ($w) use ($projectIds) {
            $start = now()->startOfWeek()->subWeeks($w);
            $end = $start->copy()->endOfWeek();
            return [
                'week' => $start->format('M j'),
                'completed' => Task::whereIn('project_id', $projectIds)->whereBetween('completed_at', [$start, $end])->count(),
                'created' => Task::whereIn('project_id', $projectIds)->whereBetween('created_at', [$start, $end])->count(),
            ];
        });
        $mineQ = fn () => Task::with(['project:id,key', 'collaborators:id'])->withCount(['comments', 'attachments', 'subtasks'])
            ->where(fn ($w) => $w->where('assignee_id', $me->id)->orWhereHas('collaborators', fn ($c) => $c->whereKey($me->id)))->where('status', '!=', 'done');
        $done = Task::whereIn('project_id', $projectIds)->whereNotNull('completed_at')->where('completed_at', '>=', now()->subDays(30))->get(['created_at', 'completed_at', 'due_date']);
        return [
            'stats' => [
                'projects' => Project::whereIn('id', $projectIds)->count(),
                'projects_new' => Project::whereIn('id', $projectIds)->where('created_at', '>=', now()->startOfMonth())->count(),
                'active_tasks' => (clone $tasks)->where('status', '!=', 'done')->count(),
                'completed_tasks' => (clone $tasks)->where('status', 'done')->count(),
                'completed_this_month' => (clone $tasks)->where('completed_at', '>=', now()->startOfMonth())->count(),
                'overdue_tasks' => (clone $tasks)->where('status', '!=', 'done')->whereDate('due_date', '<', $today)->count(),
                'by_status' => (clone $tasks)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status'),
            ],
            'productivity' => [
                'weeks' => $weeks,
                'avg_cycle_days' => $done->count() ? round($done->avg(fn ($t) => $t->created_at->diffInHours($t->completed_at)) / 24, 1) : null,
                'on_time_rate' => $done->whereNotNull('due_date')->count() ? (int) round($done->whereNotNull('due_date')->filter(fn ($t) => $t->completed_at->toDateString() <= $t->due_date->toDateString())->count() / $done->whereNotNull('due_date')->count() * 100) : null,
            ],
            'my_tasks' => [
                'due_soon' => $mineQ()->whereBetween('due_date', [$today, now()->addDays(2)->toDateString()])->orderBy('due_date')->limit(8)->get()->map(fn ($t) => Present::task($t)),
                'upcoming' => $mineQ()->where(fn ($w) => $w->whereDate('due_date', '>', now()->addDays(2)->toDateString())->orWhereNull('due_date'))->orderBy('due_date')->limit(8)->get()->map(fn ($t) => Present::task($t)),
                'overdue' => $mineQ()->whereDate('due_date', '<', $today)->orderBy('due_date')->limit(8)->get()->map(fn ($t) => Present::task($t)),
            ],
            'deadlines' => collect()
                ->merge(Task::with('project:id,key,name')->whereIn('project_id', $projectIds)->where('status', '!=', 'done')->whereBetween('due_date', [$today, now()->addDays(14)->toDateString()])->orderBy('due_date')->limit(8)->get()->map(fn ($t) => ['kind' => 'task', 'id' => $t->id, 'title' => $t->title, 'key' => $t->key, 'date' => $t->due_date->toDateString(), 'project' => $t->project->name, 'user_id' => $t->assignee_id]))
                ->merge(Project::whereIn('id', $projectIds)->where('health', '!=', 'completed')->whereBetween('deadline', [$today, now()->addDays(60)->toDateString()])->get()->map(fn ($p) => ['kind' => 'project', 'id' => $p->id, 'title' => $p->name, 'date' => $p->deadline->toDateString(), 'color' => $p->color]))
                ->sortBy('date')->take(8)->values(),
            'activity' => Activity::whereIn('project_id', $projectIds)->latest()->take(10)->get()->map(fn ($a) => ['id' => $a->id, 'user_id' => $a->user_id, 'description' => $a->description, 'project_id' => $a->project_id, 'subject_type' => class_basename((string) $a->subject_type), 'subject_id' => $a->subject_id, 'created_at' => $a->created_at]),
            'events_today' => Event::whereDate('starts_at', $today)->whereHas('attendees', fn ($a) => $a->whereKey($me->id))->orderBy('starts_at')->get(['id', 'title', 'starts_at', 'ends_at', 'location']),
            'attendance' => ['record' => Attendance::today($me), 'settings' => ($me->can_('manage_attendance') ? Attendance::settings() : Attendance::publicSettings()), 'is_workday' => Attendance::isWorkday()],
        ];
    }
}
