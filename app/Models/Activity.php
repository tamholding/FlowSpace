<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Activity extends Model
{
    protected $fillable = ['subject_type', 'subject_id', 'project_id', 'user_id', 'action', 'description', 'properties'];
    protected function casts(): array { return ['properties' => 'array']; }
    public function user() { return $this->belongsTo(User::class); }
    public function subject() { return $this->morphTo(); }
    public function project() { return $this->belongsTo(Project::class); }

    public static function log(?User $user, string $action, string $description, $subject = null, ?int $projectId = null, array $props = []): self
    {
        return static::create([
            'user_id' => $user?->id,
            'action' => $action,
            'description' => $description,
            'subject_type' => $subject ? $subject->getMorphClass() : null,
            'subject_id' => $subject?->getKey(),
            'project_id' => $projectId,
            'properties' => $props ?: null,
        ]);
    }
}
