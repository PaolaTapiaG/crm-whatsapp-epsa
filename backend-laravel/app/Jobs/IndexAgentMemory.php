<?php

namespace App\Jobs;

use App\Models\Message;
use App\Services\AgentVectorMemory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class IndexAgentMemory implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;
    public int $timeout = 20;

    public function backoff(): array
    {
        return [60, 180];
    }

    public function __construct(public int $messageId) {}

    public function handle(AgentVectorMemory $memory): void
    {
        $message = Message::find($this->messageId);
        if ($message) $memory->index($message);
    }
}
