<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable(['specification_id', 'created_by', 'version', 'snapshot', 'content_hash'])]
class SpecificationRevision extends DomainModel
{
    public const UPDATED_AT = null;

    public function specification(): BelongsTo
    {
        return $this->belongsTo(Specification::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'version' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Approved specification snapshots are immutable.');
        });
    }
}
