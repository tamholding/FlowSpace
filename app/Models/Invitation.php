<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Invitation extends Model
{
    protected $fillable = ['email', 'role', 'department_id', 'token', 'invited_by', 'expires_at', 'accepted_at'];
    protected $hidden = ['token'];
    protected function casts(): array { return ['expires_at' => 'datetime', 'accepted_at' => 'datetime']; }
    public function inviter() { return $this->belongsTo(User::class, 'invited_by'); }
    public function department() { return $this->belongsTo(Department::class); }
    public function isExpired(): bool { return $this->expires_at->isPast(); }
}
