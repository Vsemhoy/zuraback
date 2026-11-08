<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['scope_id', 'project_id', 'created_by', 'number', 'title', 'description', 'visibility', 'revision', 'status', 'next_item_number', 'composition'])]
class Specification extends DomainModel
{
    use SoftDeletes;

    protected $attributes = ['revision' => 1, 'status' => 'draft', 'visibility' => 'private', 'next_item_number' => 1];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(SpecificationItem::class);
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(SpecificationRevision::class);
    }

    protected function casts(): array
    {
        return ['number' => 'integer', 'revision' => 'integer', 'next_item_number' => 'integer', 'composition' => 'array'];
    }
}
