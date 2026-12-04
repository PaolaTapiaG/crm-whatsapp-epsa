<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgentDraft extends Model
{
    protected $fillable = [
        'message_id', 'conversation_id', 'ticket_id', 'knowledge_article_id',
        'reviewed_by', 'action', 'body', 'status', 'reason',
    ];
}
