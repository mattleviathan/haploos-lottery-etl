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
     * Files still waiting to be loaded, oldest first. The files are deltas,
     * so they must be applied in the order Ericsson produced them.
     */
    public function scopePending(Builder $query): void
    {
        $query->whereIn('status', [InboundFileStatus::Discovered, InboundFileStatus::Failed])
            ->orderBy('file_modified_at')
            ->orderBy('id');
    }
}
