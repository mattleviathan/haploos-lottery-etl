<?php

namespace App\Models;

use App\Enums\InboundFileStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class InboundFile extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => InboundFileStatus::class,
            'encrypted' => 'boolean',
            'file_modified_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * Files still waiting to be loaded, oldest first. Parsers do not rely on
     * this order; it just keeps runs predictable.
     */
    public function scopePending(Builder $query): void
    {
        $query->whereIn('status', [InboundFileStatus::Discovered, InboundFileStatus::Failed])
            ->orderBy('file_modified_at')
            ->orderBy('id');
    }
}
