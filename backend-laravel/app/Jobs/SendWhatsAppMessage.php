<?php

namespace App\Jobs;

use App\Exceptions\WhatsAppQuotaExceededException;
use App\Models\Message;
use App\Services\WhatsAppAPIService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SendWhatsAppMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;
    public int $timeout = 20;

    public function __construct(public int $messageId)
    {
        $this->onQueue(config('whatsapp.outbound_queue'));
    }

    public function handle(WhatsAppAPIService $whatsapp): void
    {
        // A retry after the worker stopped in flight cannot safely repeat the provider request.
        if ($this->attempts() > 1) {
            $this->finish('uncertain', reason: 'worker_interrupted');
        }
        $message = DB::transaction(function (): ?Message {
            $message = Message::with('conversation.client')->lockForUpdate()->find($this->messageId);
            if (!$message?->outbound_request_id || data_get($message->metadata, 'delivery_status') !== 'queued') {
                return null;
            }
            $message->update(['metadata' => array_replace($message->metadata, ['delivery_status' => 'sending'])]);

            return $message;
        });

        if (!$message) {
            return;
        }

        $metadata = $message->metadata;
        $number = data_get($metadata, 'recipient');
        $currentNumber = preg_replace('/\D/', '', (string) $message->conversation?->client?->whatsapp_number);
        if ($message->conversation?->channel !== 'whatsapp' || !$number || $number !== $currentNumber) {
            $this->finish('failed', reason: 'recipient_changed');
            return;
        }

        $started = microtime(true);
        $timing = ['message_id' => $message->id, 'queue_ms' => max(0, (int) round(($started - $message->created_at->getTimestamp()) * 1000))];
        try {
            $result = $whatsapp->sendTextMessage($number, $message->text, retry: false, reference: $message->outbound_request_id);
        } catch (WhatsAppQuotaExceededException) {
            $this->finish('failed', reason: 'quota_blocked');
            return;
        } catch (\Throwable $exception) {
            $http = (int) $exception->getCode();
            $rejected = $http >= 400 && $http < 500 && $http !== 408;
            Log::channel('whatsapp')->warning('Resultado del envío manual', $timing + [
                'provider_ms' => (int) round((microtime(true) - $started) * 1000),
                'http_status' => $http,
                'rejected' => $rejected,
            ]);
            $this->finish($rejected ? 'failed' : 'uncertain', reason: $rejected ? 'provider_rejected' : 'provider_uncertain');
            return;
        }

        $wamid = data_get($result, 'data.messages.0.id');
        $this->finish($wamid ? 'accepted' : 'uncertain', $wamid);
        Log::channel('whatsapp')->info('Envío manual procesado', $timing + [
            'provider_ms' => (int) round((microtime(true) - $started) * 1000),
            'accepted' => filled($wamid),
        ]);
    }

    private function finish(string $status, ?string $wamid = null, ?string $reason = null): void
    {
        DB::transaction(function () use ($status, $wamid, $reason): void {
            $message = Message::query()->lockForUpdate()->find($this->messageId);
            if (!$message || data_get($message->metadata, 'delivery_status') !== 'sending') {
                return;
            }
            $message->update([
                'whatsapp_message_id' => $wamid,
                'metadata' => array_replace($message->metadata, ['delivery_status' => $status, 'delivery_reason' => $reason]),
            ]);
        });
    }
}
