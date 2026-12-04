<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['chat_group_id', 'title', 'model', 'is_archived', 'context_start_id'])]
class ChatTopic extends DomainModel
{
    protected $attributes = ['is_archived' => false, 'context_start_id' => 0];

    protected function casts(): array
    {
        return ['is_archived' => 'boolean'];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ChatGroup::class, 'chat_group_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    public function summaries(): HasMany
    {
        return $this->hasMany(ChatSummary::class);
    }
}
