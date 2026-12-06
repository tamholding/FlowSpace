<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceRecord extends Model
{
    protected $fillable = ['user_id', 'work_date', 'check_in_at', 'check_out_at', 'is_late', 'late_minutes', 'worked_minutes', 'check_in_ip', 'check_out_ip', 'note', 'late_notified_at', 'end_of_day_notified_at'];

    protected function casts(): array
    {
        return [
            'work_date' => 'date:Y-m-d', 'check_in_at' => 'datetime', 'check_out_at' => 'datetime',
            'is_late' => 'boolean', 'late_notified_at' => 'datetime', 'end_of_day_notified_at' => 'datetime',
        ];
    }

    public function user() { return $this->belongsTo(User::class); }
}
