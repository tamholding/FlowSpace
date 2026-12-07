<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\NotificationPreference;
use App\Models\Project;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\WorkspaceSetting;
use App\Services\Attendance;
use App\Services\Realtime;
use App\Support\Present;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class MeController extends Controller
{
    public function me(Request $request)
    {
        return Present::user($request->user());
    }

    /** Everything the app shell needs on load. */
    public function bootstrap(Request $request)
    {
        $me = $request->user();
        $projects = Project::with(['members', 'channel'])->when(! $me->isAdmin(), fn ($q) => $q->whereHas('members', fn ($m) => $m->whereKey($me->id))->orWhere('manager_id', $me->id))->orderBy('name')->get();
        $convs = $me->conversations()->with('members')->get();
        $perms = collect(RolePermission::PERMISSIONS)->keys()->mapWithKeys(fn ($p) => [$p => $me->can_($p)]);
        return [
            'me' => Present::user($me),
            'permissions' => $perms,
            'users' => User::where('is_active', true)->orderBy('name')->get()->map(fn ($u) => Present::user($u)),
            'departments' => Department::orderBy('name')->get(),
            'projects' => $projects->map(fn ($p) => Present::project($p, $me)),
            'conversations' => $convs->map(fn ($c) => Present::conversation($c, $me))->sortByDesc('last_message_at')->values(),
            'unread_notifications' => $me->unreadNotifications()->count(),
            'workspace' => ['name' => WorkspaceSetting::get('workspace.name', config('app.name')), 'attendance' => ($me->can_('manage_attendance') ? Attendance::settings() : Attendance::publicSettings())],
            'attendance_today' => Attendance::today($me),
            'attendance_holiday' => Attendance::holidayOn(),
            'attendance_unread_notes' => \App\Models\AttendanceNote::where('user_id', $me->id)->whereNull('read_at')->count(),
        ];
    }

    public function rooms(Request $request)
    {
        $me = $request->user();
        return [
            'user_id' => $me->id,
            'conversation_ids' => $me->conversations()->pluck('conversations.id'),
            'project_ids' => $me->projects()->pluck('projects.id'),
        ];
    }

    public function update(Request $request)
    {
        $me = $request->user();
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:120',
            'email' => 'sometimes|required|email|unique:users,email,'.$me->id,
            'title' => 'nullable|string|max:120', 'bio' => 'nullable|string|max:1000', 'phone' => 'nullable|string|max:32',
            'timezone' => 'sometimes|timezone', 'department_id' => 'nullable|exists:departments,id',
            'avatar_color' => 'sometimes|string|max:16', 'avatar' => 'nullable|image|max:4096',
        ]);
        if ($request->hasFile('avatar')) {
            $old = $me->avatar_path;
            $data['avatar_path'] = $request->file('avatar')->store('avatars', 'public');
            if ($old && $old !== $data['avatar_path']) \Storage::disk('public')->delete($old);
        }
        unset($data['avatar']);
        $me->update($data);
        Realtime::emit('workspace', 'user.updated', Present::user($me));
        return Present::user($me);
    }

    public function status(Request $request)
    {
        $data = $request->validate(['status' => 'required|in:online,away,busy,offline']);
        $request->user()->update(['status' => $data['status'], 'last_seen_at' => now()]);
        Realtime::emit('workspace', 'presence', ['user_id' => $request->user()->id, 'status' => $data['status']]);
        return Present::user($request->user());
    }

    public function password(Request $request)
    {
        $data = $request->validate(['current_password' => 'required', 'password' => ['required', 'confirmed', Password::min(12)->mixedCase()->numbers()]]);
        $me = $request->user();
        if (! Hash::check($data['current_password'], $me->password)) {
            throw ValidationException::withMessages(['current_password' => 'Your current password is not correct.']);
        }
        $me->update(['password' => $data['password']]);
        $me->tokens()->where('id', '!=', $me->currentAccessToken()->id)->delete();
        return ['message' => 'Password updated. Other sessions were signed out.'];
    }

    public function sessions(Request $request)
    {
        $current = $request->user()->currentAccessToken()->id;
        return $request->user()->tokens()->latest('last_used_at')->get()->map(fn ($t) => [
            'id' => $t->id, 'name' => $t->name, 'last_used_at' => $t->last_used_at, 'created_at' => $t->created_at, 'current' => $t->id === $current,
        ]);
    }

    public function revokeSession(Request $request, int $id)
    {
        $request->user()->tokens()->where('id', $id)->where('id', '!=', $request->user()->currentAccessToken()->id)->delete();
        return response()->noContent();
    }

    public function revokeOtherSessions(Request $request)
    {
        $request->user()->tokens()->where('id', '!=', $request->user()->currentAccessToken()->id)->delete();
        return response()->noContent();
    }

    public function preferences(Request $request)
    {
        $prefs = $request->user()->notificationPreferences->keyBy('event');
        return collect(NotificationPreference::EVENTS)->map(fn ($label, $event) => [
            'event' => $event, 'label' => $label,
            'in_app' => $prefs[$event]->in_app ?? true, 'email' => $prefs[$event]->email ?? false, 'push' => $prefs[$event]->push ?? true,
        ])->values();
    }

    public function updatePreferences(Request $request)
    {
        $data = $request->validate(['preferences' => 'required|array', 'preferences.*.event' => 'required|in:'.implode(',', array_keys(NotificationPreference::EVENTS)), 'preferences.*.in_app' => 'boolean', 'preferences.*.email' => 'boolean', 'preferences.*.push' => 'boolean']);
        foreach ($data['preferences'] as $p) {
            NotificationPreference::updateOrCreate(['user_id' => $request->user()->id, 'event' => $p['event']], collect($p)->only(['in_app', 'email', 'push'])->all());
        }
        $request->user()->unsetRelation('notificationPreferences');
        return $this->preferences($request);
    }

    public function favorite(Request $request, Project $project)
    {
        $me = $request->user();
        $row = $project->members()->whereKey($me->id)->first();
        if (! $row) {
            $project->members()->attach($me->id, ['is_favorite' => true]);
            return ['is_favorite' => true];
        }
        $project->members()->updateExistingPivot($me->id, ['is_favorite' => ! $row->pivot->is_favorite]);
        return ['is_favorite' => ! $row->pivot->is_favorite];
    }
}
