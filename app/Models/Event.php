<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Event extends Model
{
    protected $fillable = ['title', 'type', 'description', 'starts_at', 'ends_at', 'location', 'project_id', 'created_by'];
    protected function casts(): array { return ['starts_at' => 'datetime', 'ends_at' => 'datetime']; }
    public function attendees() { return $this->belongsToMany(User::class)->withPivot('rsvp'); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
    public function project() { return $this->belongsTo(Project::class); }
}
