<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    public const ROLES = ['owner', 'admin', 'hr', 'project_manager', 'team_leader', 'member', 'guest'];

    protected $fillable = [
        'name', 'email', 'password', 'title', 'role', 'department_id', 'status', 'timezone',
        'avatar_color', 'avatar_path', 'bio', 'phone', 'weekly_capacity', 'is_active', 'last_seen_at',
    ];

    protected $hidden = ['password', 'remember_token', 'salary'];

    protected $appends = ['initials'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public function getInitialsAttribute(): string
    {
        $parts = preg_split('/\s+/', trim($this->name));
        return mb_strtoupper(mb_substr($parts[0] ?? '', 0, 1).mb_substr($parts[1] ?? '', 0, 1));
    }

    public function department() { return $this->belongsTo(Department::class); }
    public function projects() { return $this->belongsToMany(Project::class)->withPivot('is_favorite')->withTimestamps(); }
    public function assignedTasks() { return $this->hasMany(Task::class, 'assignee_id'); }
    public function conversations() { return $this->belongsToMany(Conversation::class)->withPivot(['last_read_message_id', 'is_muted', 'notify'])->withTimestamps(); }
    public function attendance() { return $this->hasMany(AttendanceRecord::class); }
    public function notificationPreferences() { return $this->hasMany(NotificationPreference::class); }

    public function isAdmin(): bool { return in_array($this->role, ['owner', 'admin'], true); }

    public function can_($permission): bool
    {
        if ($this->role === 'owner') return true;
        return (bool) RolePermission::where('role', $this->role)->where('permission', $permission)->value('allowed');
    }

    public function wantsNotification(string $event, string $channel = 'in_app'): bool
    {
        $pref = $this->notificationPreferences->firstWhere('event', $event);
        return $pref ? (bool) $pref->{$channel} : $channel !== 'email';
    }
}
