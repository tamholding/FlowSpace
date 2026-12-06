<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Task extends Model
{
    public const STATUSES = ['todo', 'in_progress', 'review', 'done'];
    public const PRIORITIES = ['low', 'medium', 'high', 'urgent'];

    protected $fillable = ['project_id', 'number', 'title', 'description', 'status', 'priority', 'assignee_id', 'start_date', 'due_date', 'category', 'tags', 'estimate_hours', 'position', 'completed_at', 'created_by'];

    protected $appends = ['key'];

    protected function casts(): array
    {
        return ['start_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'tags' => 'array', 'completed_at' => 'datetime', 'estimate_hours' => 'float'];
    }

    public function getKeyAttribute(): string
    {
        $key = $this->relationLoaded('project') ? $this->project->key : Project::whereKey($this->project_id)->value('key');
        return $key.'-'.$this->number;
    }

    public function project() { return $this->belongsTo(Project::class); }
    public function assignee() { return $this->belongsTo(User::class, 'assignee_id'); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
    public function collaborators() { return $this->belongsToMany(User::class); }
    public function subtasks() { return $this->hasMany(Subtask::class)->orderBy('position'); }
    public function comments() { return $this->hasMany(TaskComment::class)->oldest(); }
    public function attachments() { return $this->morphMany(Attachment::class, 'attachable'); }
    public function timeEntries() { return $this->hasMany(TimeEntry::class); }
    public function activities() { return $this->morphMany(Activity::class, 'subject')->latest(); }

    public function loggedMinutes(): int
    {
        return (int) $this->timeEntries()->whereNotNull('ended_at')->sum('minutes');
    }

    public function watchers()
    {
        return collect([$this->assignee_id, $this->created_by])->merge($this->collaborators()->pluck('users.id'))->filter()->unique()->values();
    }
}
