<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BalanceReportLine extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['reported_at' => 'datetime', 'amount' => 'integer'];
    }
}
