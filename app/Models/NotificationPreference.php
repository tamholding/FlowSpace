<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationPreference extends Model
{
    public $timestamps = false;
    protected $fillable = ['user_id', 'event', 'in_app', 'email', 'push'];
    protected function casts(): array { return ['in_app' => 'boolean', 'email' => 'boolean', 'push' => 'boolean']; }

    public const EVENTS = [
        'task_assigned' => 'New task assignments',
        'task_status' => 'Task status changes',
        'message' => 'New direct messages',
        'mention' => 'Mentions',
        'deadline' => 'Upcoming deadlines',
        'project' => 'Project updates',
        'invitation' => 'Team invitations',
        'attendance' => 'Attendance reminders',
    ];
}
