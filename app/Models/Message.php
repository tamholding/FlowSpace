<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Message extends Model
{
    use SoftDeletes;

    protected $fillable = ['conversation_id', 'user_id', 'parent_id', 'quote_id', 'type', 'body', 'voice_seconds', 'reply_count', 'edited_at', 'pinned_at', 'pinned_by'];
    protected function casts(): array { return ['edited_at' => 'datetime', 'pinned_at' => 'datetime']; }

    public function conversation() { return $this->belongsTo(Conversation::class); }
    public function user() { return $this->belongsTo(User::class); }
    public function parent() { return $this->belongsTo(Message::class, 'parent_id'); }
    public function replies() { return $this->hasMany(Message::class, 'parent_id'); }
    public function quote() { return $this->belongsTo(Message::class, 'quote_id')->withTrashed(); }
    public function reactions() { return $this->hasMany(MessageReaction::class); }
    public function attachments() { return $this->morphMany(Attachment::class, 'attachable'); }
}
