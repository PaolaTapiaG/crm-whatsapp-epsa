<?php

namespace App\Console\Commands;

use App\Services\WhatsAppQueue;
use Illuminate\Console\Command;

class WorkWhatsAppQueue extends Command
{
    protected $signature = 'whatsapp:work {direction : inbound o outbound}';
    protected $description = 'Atiende la cola persistente usada por el webhook o la bandeja de operadores';

    public function handle(): int
    {
        $direction = $this->argument('direction');
        if (!in_array($direction, ['inbound', 'outbound'], true)) {
            $this->error('Indica inbound u outbound.');
            return self::INVALID;
        }
        $outbound = $direction === 'outbound';

        return $this->call('queue:work', [
            'connection' => WhatsAppQueue::connection($outbound),
            '--queue' => $outbound ? config('whatsapp.outbound_queue').',agent-memory' : 'whatsapp',
            '--sleep' => 1,
            '--timeout' => 90,
            '--tries' => 3,
        ]);
    }
}
