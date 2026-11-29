<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['income_type_id', 'transit_group_id', 'payroll_snapshot', 'scope_id', 'account_id', 'target_account_id', 'category_id', 'allocation_project_id', 'exploitation_entry_id', 'cost_type', 'created_by', 'updated_by', 'creator_name', 'kind', 'amount_minor', 'currency', 'occurred_on', 'status', 'title', 'note_md', 'is_pinned', 'idempotency_key', 'request_hash', 'revision'])]
class LedgerTransaction extends DomainModel
{
    use SoftDeletes;

    public const COST_TYPES = ['labor', 'parts', 'consumables', 'delivery', 'service', 'other', 'combined'];

    public const KINDS = ['income', 'expense', 'transfer', 'adjustment_in', 'adjustment_out'];

    public const ADJUSTMENTS = ['adjustment_in', 'adjustment_out'];

    protected $attributes = ['status' => 'posted', 'is_pinned' => false, 'revision' => 1];

    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class);
    }

    public function targetAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'target_account_id');
    }

    public function allocationProject(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'allocation_project_id')->withTrashed();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(LedgerCategory::class);
    }

    public function exploitationEntry(): BelongsTo
    {
        return $this->belongsTo(ExploitationEntry::class)->withTrashed();
    }

    protected function casts(): array
    {
        return ['payroll_snapshot' => 'array', 'amount_minor' => 'string', 'occurred_on' => 'date:Y-m-d', 'is_pinned' => 'boolean', 'revision' => 'integer'];
    }
}
