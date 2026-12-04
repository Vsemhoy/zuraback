<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['chat_message_id', 'user_message_id', 'request_key', 'method', 'url', 'status', 'result'])]
class ChatToolRun extends Model
{
    protected $hidden = ['request_key'];

    protected function casts(): array
    {
        return ['result' => 'array'];
    }
}
