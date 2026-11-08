<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['specification_item_id', 'task_id', 'created_by', 'idempotency_key', 'payload_hash'])]
class SpecificationTaskLink extends DomainModel
{
    public function item(): BelongsTo
    {
        return $this->belongsTo(SpecificationItem::class, 'specification_item_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
