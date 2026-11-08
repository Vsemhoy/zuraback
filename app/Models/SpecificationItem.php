<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['specification_id', 'parent_id', 'number', 'sort_order', 'kind', 'title', 'content', 'blocks', 'acceptance_criteria', 'responsible_id', 'agreement_status', 'implementation_status', 'acceptance_status', 'acceptance_note', 'content_revision', 'accepted_revision', 'accepted_by', 'accepted_at'])]
class SpecificationItem extends DomainModel
{
    use SoftDeletes;

    protected $attributes = ['sort_order' => 0, 'kind' => 'requirement', 'agreement_status' => 'draft', 'implementation_status' => 'todo', 'acceptance_status' => 'unchecked', 'content_revision' => 1];

    public function specification(): BelongsTo
    {
        return $this->belongsTo(Specification::class);
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id')->withTrashed();
    }

    public function taskLinks(): HasMany
    {
        return $this->hasMany(SpecificationTaskLink::class);
    }

    protected function casts(): array
    {
        return ['blocks' => 'array', 'acceptance_criteria' => 'array', 'number' => 'integer', 'sort_order' => 'integer', 'content_revision' => 'integer', 'accepted_revision' => 'integer', 'accepted_at' => 'datetime'];
    }
}
