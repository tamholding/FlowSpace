<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A comment HR leaves for one person about their attendance. The person is notified. */
class AttendanceNote extends Model
{
    protected $fillable = ['user_id', 'author_id', 'work_date', 'body', 'read_at'];

    protected function casts(): array
    {
        return ['work_date' => 'date:Y-m-d', 'read_at' => 'datetime'];
    }

    public function user() { return $this->belongsTo(User::class); }
    public function author() { return $this->belongsTo(User::class, 'author_id'); }
}
