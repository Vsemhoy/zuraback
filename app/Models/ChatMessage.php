<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['chat_topic_id', 'client_id', 'role', 'status', 'content', 'error', 'usage', 'reply_to', 'heartbeat_at'])]
class ChatMessage extends Model
{
    public const ACTIVE = ['queued', 'running', 'compacting'];

    protected $attributes = ['status' => 'completed'];

    protected function casts(): array
    {
        return ['usage' => 'array', 'heartbeat_at' => 'datetime'];
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(ChatTopic::class, 'chat_topic_id');
    }

    public function toolRuns(): HasMany
    {
        return $this->hasMany(ChatToolRun::class)->orderBy('id');
    }
}
