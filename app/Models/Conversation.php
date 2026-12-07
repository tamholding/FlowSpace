<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Conversation extends Model
{
    protected $fillable = ['type', 'name', 'topic', 'channel_type', 'is_private', 'project_id', 'department_id', 'created_by', 'last_message_at'];
    protected function casts(): array { return ['is_private' => 'boolean', 'last_message_at' => 'datetime']; }

    public function members() { return $this->belongsToMany(User::class)->withPivot(['last_read_message_id', 'is_muted', 'notify'])->withTimestamps(); }
    public function messages() { return $this->hasMany(Message::class); }
    public function project() { return $this->belongsTo(Project::class); }
    public function department() { return $this->belongsTo(Department::class); }

    public function hasMember(User $user): bool
    {
        return $this->members()->whereKey($user->id)->exists();
    }

    public function canView(User $user): bool
    {
        return $this->hasMember($user) || ($this->type === 'channel' && ! $this->is_private && $user->role !== 'guest');
    }
}
