<?php

namespace App\Jobs;

use App\Events\ConversationStatusChanged;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\WhatsAppQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ResumeUnansweredTransfer implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $transferId) {}

    public function handle(): void
    {
        DB::transaction(function () {
            $transfer = Message::find($this->transferId);
            if (!$transfer) return;
            $chat = Conversation::with('client')->lockForUpdate()->find($transfer->conversation_id);
            if (!$chat || $chat->channel !== 'whatsapp' || $chat->status !== 'transferred' || $chat->assigned_to !== null) return;
            if (in_array(\App\Models\AgentProfile::mode(), ['off', 'supervised'], true)) return;
            $lastInbound = $chat->messages()->fromUser()->latest('id')->first();
            if (!$lastInbound || $lastInbound->created_at->lt(now()->subHours(24))) return;
            $later = $chat->messages()->where('id', '>', $transfer->id);
            if ((clone $later)->where('sender', 'human')->where('internal', false)->exists()
                || (clone $later)->where('metadata->type', 'transfer')->exists()) return;

            $recipient = preg_replace('/\D/', '', (string) $chat->client?->whatsapp_number);
            if (!$recipient) return;
            $chat->update(['status' => 'active', 'context' => array_merge($chat->context ?? [], [
                'operator_required' => false, 'waiting_for' => null,
            ])]);
            $billing = in_array($transfer->metadata['reason'] ?? '', ['pago', 'consulta_facturacion'], true);
            $message = Message::create([
                'conversation_id' => $chat->id, 'sender' => 'bot',
                'text' => 'Soy el asistente de IA. El operador aún no ha respondido. ' .
                    ($billing ? 'Tu consulta de pago sigue pendiente de revisión. Mientras esperas, ¿quieres consultar tu saldo?' : 'Mientras esperas, ¿en qué puedo ayudarte?'),
                'outbound_request_id' => (string) Str::uuid(),
                'metadata' => ['recipient' => $recipient, 'delivery_status' => 'queued'],
            ]);
            $connection = WhatsAppQueue::connection(true);
            $job = SendWhatsAppMessage::dispatch($message->id)->onConnection($connection);
            if (!WhatsAppQueue::sharesTransaction($connection)) $job->afterCommit();
            DB::afterCommit(fn () => ConversationStatusChanged::dispatch($chat));
        });
    }
}
