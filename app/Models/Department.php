<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Department extends Model
{
    protected $fillable = ['name', 'description', 'lead_id'];

    public function lead() { return $this->belongsTo(User::class, 'lead_id'); }
    public function members() { return $this->hasMany(User::class); }
    public function channel() { return $this->hasOne(Conversation::class); }
}
