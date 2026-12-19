<?php

namespace App\Services;

use App\Jobs\NotifyOperators;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PaymentQrService
{
    public const KEY = 'operator.payment_qr';

    public function handle(Message $source, WhatsAppAPIService $whatsapp): bool
    {
        $text = Str::lower(Str::ascii(trim($source->text ?? '')));
        if ($text === '3' && str_contains((string) $source->conversation?->messages()->where('id', '<', $source->id)->where('sender', 'bot')->latest('id')->value('text'), '3. Pagar por QR')) {
            $text = 'pagar por qr';
        }
        if ($source->sender !== 'user' || !in_array($source->message_type, ['text', 'interactive', 'button'], true)
            || !preg_match('/\bq[\s.\-]*r\b/i', $text)
            || (!preg_match('/\b(pag\w*|manda\w*|envia\w*|pas\w*|quiero|necesito|codigo|compart\w*)\b/i', $text) && !preg_match('/^q[\s.\-]*r[\s!?.,]*$/i', $text))
            || preg_match('/\b(no quiero|no me|no puedo|no funciona|ya pague|ya he pagado|comprobante|voucher|problema|error|no abre|no sirve|no se puede|no deseo)\b/i', $text)) return false;

        $stored = DB::table('settings')->where('key', self::KEY)->value('value');
        if (!$stored || now('America/La_Paz')->toDateString() > '2027-11-10') return false;
        $chat = $source->conversation()->with('client')->first();
        if (!$chat || $chat->channel !== 'whatsapp' || !$chat->client?->whatsapp_number) return false;
        $timestamp = (int) (data_get($source->metadata, 'received_timestamp') ?: $source->created_at->timestamp);
        if (now()->timestamp - $timestamp >= 86400) return false;

        $outgoing = DB::transaction(function () use ($source, $chat) {
            $locked = Message::whereKey($source->id)->lockForUpdate()->firstOrFail();
            if (data_get($locked->metadata, 'payment_qr_handled')) return null;
            $locked->update(['metadata' => array_replace($locked->metadata ?? [], ['payment_qr_handled' => true])]);
            $chat = Conversation::lockForUpdate()->findOrFail($chat->id);
            $wasTransferred = $chat->status === 'transferred';
            $ticket = app(AgentService::class)->registerCase($chat, $locked, ['action' => 'escalate_to_human', 'reason' => 'pago', 'category' => 'otro'], 'Solicitud de QR de pago. Confirmar y proporcionar el saldo al cliente.');
            Message::create(['conversation_id' => $chat->id, 'sender' => 'system', 'internal' => true, 'text' => 'El cliente solicitó el QR de pago. Operador: verifica y comunica el saldo pendiente.', 'metadata' => ['kind' => 'payment_qr_request', 'ticket_id' => $ticket]]);
            if ($wasTransferred) NotifyOperators::dispatch('transfer', 'qr-'.$source->id)->onConnection(WhatsAppQueue::connection(true))->onQueue(config('whatsapp.outbound_queue'))->afterCommit();
            return Message::create(['conversation_id' => $chat->id, 'sender' => 'bot', 'message_type' => 'image', 'text' => 'Código QR de pago', 'intent' => 'payment_qr', 'outbound_request_id' => (string) Str::uuid(), 'metadata' => ['kind' => 'payment_qr', 'media_type' => 'image', 'ticket_id' => $ticket, 'delivery_status' => 'sending']]);
        });
        if (!$outgoing) return true;

        $path = tempnam(sys_get_temp_dir(), 'epsa-qr-');
        try {
            file_put_contents($path, Crypt::decryptString($stored));
            $result = $whatsapp->sendImage($chat->client->whatsapp_number, new UploadedFile($path, 'qr-pago.png', 'image/png', null, true), retry: false, reference: $outgoing->outbound_request_id);
            $wamid = data_get($result, 'data.messages.0.id');
            $outgoing->refresh();
            $metadata = array_replace($outgoing->metadata, ['media_id' => $result['media_id'] ?? null]);
            if ($metadata['delivery_status'] === 'sending') $metadata['delivery_status'] = $wamid ? 'accepted' : 'uncertain';
            $outgoing->update(['whatsapp_message_id' => $wamid ?: $outgoing->whatsapp_message_id, 'metadata' => $metadata]);
        } catch (\Throwable $error) {
            $outgoing->refresh();
            if (data_get($outgoing->metadata, 'delivery_status') === 'sending') $outgoing->update(['metadata' => array_replace($outgoing->metadata, ['delivery_status' => $error->getCode() >= 400 && $error->getCode() < 500 ? 'failed' : 'uncertain'])]);
            \Illuminate\Support\Facades\Log::warning('No se confirmó el envío del QR automático', ['message_id' => $outgoing->id]);
        } finally {
            if ($path && is_file($path)) unlink($path);
        }
        return true;
    }
}
