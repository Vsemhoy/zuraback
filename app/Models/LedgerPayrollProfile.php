<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;

#[Fillable(['scope_id', 'project_id', 'title', 'is_archived', 'revision', 'versions'])]
class LedgerPayrollProfile extends DomainModel
{
    protected $attributes = ['is_archived' => false, 'revision' => 1];

    protected function casts(): array
    {
        return ['is_archived' => 'boolean', 'revision' => 'integer', 'versions' => 'array'];
    }
}
