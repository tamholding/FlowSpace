<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Project;
use App\Models\RolePermission;
use App\Models\Task;
use App\Models\User;
use App\Services\Notifier;
use App\Services\Realtime;
use App\Support\Present;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

class TeamController extends Controller
{
    public static function workload(User $u): array
    {
        $open = Task::where('assignee_id', $u->id)->where('status', '!=', 'done')->withSum(['timeEntries as logged' => fn ($q) => $q->whereNotNull('ended_at')], 'minutes')->get();
        $by = fn ($s) => round($open->where('status', $s)->sum(fn ($t) => max(1, (float) $t->estimate_hours - ($t->logged ?? 0) / 60)), 1);
        $parts = ['todo' => $by('todo'), 'in_progress' => $by('in_progress'), 'review' => $by('review')];
        return ['open_tasks' => $open->count(), 'hours' => round(array_sum($parts), 1), 'by_status' => $parts, 'capacity' => $u->weekly_capacity];
    }

    public function users(Request $request)
    {
        $me = $request->user();
        $all = $me->can_('view_workload');
        return User::orderBy('name')->get()->map(fn ($u) => Present::user($u) + (($all || $u->id === $me->id) ? ['workload' => self::workload($u)] : []));
    }

    public function profile(Request $request, User $user)
    {
        $me = $request->user();
        // members only see what happens in projects they belong to
        $visible = $me->isAdmin() || $me->id === $user->id ? null : $me->projects()->pluck('projects.id')->merge(Project::where('manager_id', $me->id)->pluck('id'));
        $scope = fn ($q) => $visible === null ? $q : $q->whereIn('project_id', $visible);
        $tasks = $scope(Task::with(['project:id,key', 'collaborators:id'])->withCount(['comments', 'attachments', 'subtasks'])->where('assignee_id', $user->id))->orderBy('due_date')->get();
        return [
            'user' => Present::user($user),
            'workload' => ($me->id === $user->id || $me->can_('view_workload')) ? self::workload($user) : null,
            'stats' => [
                'open_tasks' => $tasks->where('status', '!=', 'done')->count(),
                'completed_this_month' => $tasks->where('status', 'done')->where('completed_at', '>=', now()->startOfMonth())->count(),
                'projects' => $visible === null ? $user->projects()->count() : $user->projects()->whereIn('projects.id', $visible)->count(),
            ],
            'tasks' => $tasks->map(fn ($t) => Present::task($t)),
            'project_ids' => $visible === null ? $user->projects()->pluck('projects.id') : $user->projects()->whereIn('projects.id', $visible)->pluck('projects.id'),
            'activity' => $scope(Activity::where('user_id', $user->id))->latest()->take(25)->get()->map(fn ($a) => ['id' => $a->id, 'description' => $a->description, 'subject_type' => class_basename((string) $a->subject_type), 'subject_id' => $a->subject_id, 'project_id' => $a->project_id, 'created_at' => $a->created_at]),
            'heatmap' => $scope(Activity::where('user_id', $user->id))->where('created_at', '>=', now()->subWeeks(16))->selectRaw('date(created_at) d, count(*) c')->groupBy('d')->pluck('c', 'd'),
        ];
    }

    public function setRole(Request $request, User $user)
    {
        abort_unless($request->user()->can_('change_roles'), 403, 'Only admins can change roles.');
        abort_if($user->role === 'owner', 422, 'The owner’s role can’t be changed.');
        $data = $request->validate(['role' => 'required|in:admin,hr,project_manager,team_leader,member,guest', 'department_id' => 'sometimes|nullable|exists:departments,id', 'weekly_capacity' => 'sometimes|integer|min:0|max:80']);
        $user->update($data);
        Realtime::emit('workspace', 'user.updated', Present::user($user));
        return Present::user($user);
    }

    public function deactivate(Request $request, User $user)
    {
        abort_unless($request->user()->can_('invite_members'), 403);
        abort_if($user->role === 'owner' || $user->id === $request->user()->id, 422, 'You can’t remove the owner or yourself.');
        $user->update(['is_active' => false, 'status' => 'offline']);
        $user->tokens()->delete();
        Task::where('assignee_id', $user->id)->where('status', '!=', 'done')->update(['assignee_id' => null]);
        Realtime::emit('workspace', 'user.updated', Present::user($user));
        return response()->noContent();
    }

    // ---- departments
    public function departments()
    {
        return Department::withCount('members')->orderBy('name')->get();
    }

    public function saveDepartment(Request $request, ?Department $department = null)
    {
        abort_unless($request->user()->can_('manage_workspace'), 403);
        $data = $request->validate(['name' => 'required|string|max:80', 'description' => 'nullable|string|max:500', 'lead_id' => 'nullable|exists:users,id']);
        $department && $department->exists ? $department->update($data) : $department = Department::create($data);
        return $department;
    }

    public function deleteDepartment(Request $request, Department $department)
    {
        abort_unless($request->user()->can_('manage_workspace'), 403);
        User::where('department_id', $department->id)->update(['department_id' => null]);
        $department->delete();
        return response()->noContent();
    }

    // ---- add a member directly (no invitation email, no notification)
    public function store(Request $request)
    {
        abort_unless($request->user()->can_('invite_members'), 403, 'Your role can’t add people.');
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:190|unique:users,email',
            'password' => ['required', Password::min(8)],
            'role' => 'required|in:admin,hr,project_manager,team_leader,member,guest',
            'title' => 'nullable|string|max:120',
            'department_id' => 'nullable|exists:departments,id',
            'project_ids' => 'array',
            'project_ids.*' => 'integer|exists:projects,id',
        ]);
        abort_if($data['role'] === 'admin' && ! $request->user()->can_('change_roles'), 403, 'Only admins can add another admin.');
        $colors = ['#0E7469', '#3F5BD9', '#C2410C', '#9D3FB8', '#0369A1', '#B4235A', '#4D7C0F', '#7C4A1E'];
        $user = User::create([
            'name' => $data['name'], 'email' => strtolower($data['email']), 'password' => $data['password'],
            'role' => $data['role'], 'title' => $data['title'] ?? null, 'department_id' => $data['department_id'] ?? null,
            'avatar_color' => $colors[array_rand($colors)], 'status' => 'offline',
        ]);
        // company-wide public channels, plus any projects picked (and their channels) — silently
        Conversation::where('type', 'channel')->where('channel_type', 'company')->where('is_private', false)->get()
            ->each(fn ($c) => $c->members()->syncWithoutDetaching([$user->id]));
        foreach (Project::with('channel')->whereIn('id', $data['project_ids'] ?? [])->get() as $p) {
            $p->members()->syncWithoutDetaching([$user->id]);
            $p->channel?->members()->syncWithoutDetaching([$user->id]);
        }
        Realtime::emit('workspace', 'user.updated', Present::user($user));
        return response()->json(Present::user($user) + ['workload' => self::workload($user)], 201);
    }

    // ---- roles & permissions
    public function permissions(Request $request)
    {
        abort_unless($request->user()->can_('change_roles'), 403, 'Only admins can see role permissions.');
        $rows = RolePermission::all()->groupBy('permission');
        return collect(RolePermission::PERMISSIONS)->map(fn ($label, $key) => [
            'key' => $key, 'label' => $label,
            'roles' => collect(User::ROLES)->mapWithKeys(fn ($role) => [$role => $role === 'owner' ? true : (bool) optional($rows[$key] ?? collect())->firstWhere('role', $role)?->allowed]),
        ])->values();
    }

    public function updatePermission(Request $request)
    {
        abort_unless($request->user()->can_('change_roles'), 403);
        $data = $request->validate(['permission' => 'required|in:'.implode(',', array_keys(RolePermission::PERMISSIONS)), 'role' => 'required|in:admin,hr,project_manager,team_leader,member,guest', 'allowed' => 'required|boolean']);
        RolePermission::updateOrCreate(['role' => $data['role'], 'permission' => $data['permission']], ['allowed' => $data['allowed']]);
        return $this->permissions($request);
    }
}
