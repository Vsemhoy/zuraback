<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['scope_id', 'user_id', 'project_id', 'title', 'instructions', 'sources', 'revision', 'is_inbox', 'http_rules', 'web_enabled', 'bo_enabled'])]
class ChatGroup extends DomainModel
{
    protected $attributes = ['revision' => 1, 'web_enabled' => false, 'bo_enabled' => true];

    protected function casts(): array
    {
        return ['sources' => 'array', 'http_rules' => 'array', 'web_enabled' => 'boolean', 'bo_enabled' => 'boolean', 'revision' => 'integer', 'is_inbox' => 'boolean'];
    }

    public function scope(): BelongsTo
    {
        return $this->belongsTo(Scope::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function topics(): HasMany
    {
        return $this->hasMany(ChatTopic::class);
    }
}
