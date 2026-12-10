<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BalanceReport extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['services' => 'array'];
    }
}
