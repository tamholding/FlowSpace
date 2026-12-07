<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Payslip extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'base_salary' => 'float', 'late_deduction' => 'float', 'early_deduction' => 'float', 'absence_deduction' => 'float', 'net_salary' => 'float',
            'paid_at' => 'datetime', 'emailed_at' => 'datetime',
        ];
    }

    public function user() { return $this->belongsTo(User::class); }
}
