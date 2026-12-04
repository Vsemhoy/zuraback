<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['chat_topic_id', 'through_message_id', 'content', 'model'])]
class ChatSummary extends Model {}
