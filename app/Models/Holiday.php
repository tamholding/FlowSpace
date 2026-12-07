<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Holiday extends Model
{
    protected $fillable = ['date', 'name', 'created_by'];

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d'];
    }
}
