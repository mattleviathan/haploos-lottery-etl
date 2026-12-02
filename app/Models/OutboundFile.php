<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OutboundFile extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'sent_at' => 'datetime',
        ];
    }
}
