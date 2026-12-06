<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Project extends Model
{
    public const HEALTH = ['on_track', 'at_risk', 'off_track', 'on_hold', 'completed'];

    protected $fillable = ['name', 'key', 'color', 'description', 'manager_id', 'priority', 'health', 'start_date', 'deadline', 'created_by'];

    protected function casts(): array
    {
        return ['start_date' => 'date:Y-m-d', 'deadline' => 'date:Y-m-d'];
    }

    public function manager() { return $this->belongsTo(User::class, 'manager_id'); }
    public function members() { return $this->belongsToMany(User::class)->withPivot('is_favorite')->withTimestamps(); }
    public function tasks() { return $this->hasMany(Task::class); }
    public function attachments() { return $this->morphMany(Attachment::class, 'attachable'); }
    public function channel() { return $this->hasOne(Conversation::class); }
    public function activities() { return $this->hasMany(Activity::class); }

    public function hasMember(User $user): bool
    {
        return $user->isAdmin() || $this->manager_id === $user->id || $this->members()->whereKey($user->id)->exists();
    }

    public function progress(): int
    {
        if ($this->health === 'completed') return 100;
        $total = $this->tasks()->count();
        return $total ? (int) round($this->tasks()->where('status', 'done')->count() / $total * 100) : 0;
    }
}
