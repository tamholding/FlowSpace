<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Attachment extends Model
{
    protected $fillable = ['attachable_type', 'attachable_id', 'user_id', 'name', 'path', 'mime', 'size'];
    protected $appends = ['url', 'is_image'];
    protected $hidden = ['path', 'attachable_type'];

    public function attachable() { return $this->morphTo(); }
    public function user() { return $this->belongsTo(User::class); }
    public function getUrlAttribute(): string { return \App\Support\Present::fileUrl($this->path); }
    public function getIsImageAttribute(): bool { return str_starts_with((string) $this->mime, 'image/'); }
}
