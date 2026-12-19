<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Exceptions\WhatsAppQuotaExceededException;
use App\Events\ConversationStatusChanged;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\WhatsAppAPIService;
use App\Services\WhatsAppQueue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OperatorController extends Controller
{
    public function __construct(private WhatsAppAPIService $whatsApp)
    {
    }

    public function pending(Request $request)
    {
        $latestWhatsAppIds = Conversation::query()
            ->selectRaw('MAX(id) as id')
            ->where('channel', 'whatsapp')
            ->whereIn('status', ['active', 'pending', 'transferred', 'finished', 'closed'])
            ->groupBy('client_id');

        $conversations = Conversation::with(['client', 'lastMessage'])
            ->withCount(['tickets as open_tickets_count' => fn ($query) => $query->whereIn('status', ['open', 'assigned', 'in_progress'])])
            ->withMax(['messages as latest_inbound_id' => fn ($query) => $query->where('sender', 'user')], 'id')
            ->where(fn ($query) => $query->whereIn('id', $latestWhatsAppIds)->orWhere('channel', '!=', 'whatsapp'))
            ->latest('updated_at')
            ->when(Schema::hasColumn('conversations', 'assigned_to'), fn ($query) => $query->with('assignedUser:id,name'))
            ->get();

        return $this->privateJson($request, ['success' => true, 'data' => $conversations]);
    }

    public function messages(Request $request, string $conversationId)
    {
        $conversation = Conversation::with('client')->findOrFail($conversationId);
        $conversationIds = $conversation->channel === 'whatsapp'
            ? Conversation::where('client_id', $conversation->client_id)->where('channel', 'whatsapp')->pluck('id')
            : collect([$conversation->id]);

        $messages = Message::whereIn('conversation_id', $conversationIds)
            ->latest('id')
            ->limit(200)
            ->get()
            ->reverse()
            ->values();

        return $this->privateJson($request, [
            'success' => true,
            'conversation' => $conversation,
            'data' => $messages,
        ]);
    }

    private function privateJson(Request $request, array $data)
    {
        $response = response()->json($data, 200, ['Cache-Control' => 'private, no-store']);
        $response->setEtag(hash('sha256', $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }

    public function assign(Request $request, string $conversationId)
    {
        if (!Schema::hasColumn('conversations', 'assigned_to')) {
            return response()->json(['error' => 'La asignación se habilitará después de actualizar la base de datos.'], 503);
        }
        $data = $request->validate(['user_id' => 'nullable|exists:users,id']);
        if (!empty($data['user_id']) && !\App\Models\User::whereKey($data['user_id'])->where('active', true)->exists()) {
            return response()->json(['error' => 'El usuario no está activo.'], 422);
        }
        $conversation = Conversation::findOrFail($conversationId);
        $conversation->update(['assigned_to' => $data['user_id'] ?? null]);
        return response()->json(['success' => true, 'data' => $conversation->load('assignedUser:id,name')]);
    }

    public function sendMessage(Request $request)
    {
        $data = $request->validate([
            'to' => 'nullable|string|max:30',
            'text' => 'required|string|max:4096',
            'conversation_id' => 'required|exists:conversations,id',
            'request_id' => 'sometimes|required|uuid',
        ]);

        $conversation = Conversation::with('client')->findOrFail($data['conversation_id']);
        abort_unless($conversation->channel === 'whatsapp', 422, 'Esta atención no utiliza WhatsApp.');
        $recipient = preg_replace('/\D/', '', (string) $conversation->client?->whatsapp_number);
        abort_unless($recipient && (!isset($data['to']) || preg_replace('/\D/', '', $data['to']) === $recipient),
            422, 'El destino debe corresponder al contacto de esta conversación.');
        $this->ensureServiceWindow($conversation);

        $sender = $request->user()?->id;
        $connection = WhatsAppQueue::connection(outbound: true);
        $atomic = WhatsAppQueue::sharesTransaction($connection);
        $message = DB::transaction(function () use ($connection, $atomic, $conversation, $data, $recipient, $sender): Message {
            $message = Message::withTrashed()->firstOrCreate(['outbound_request_id' => $data['request_id'] ?? (string) Str::uuid()], [
                'conversation_id' => $conversation->id,
                'sender' => 'human',
                'sender_id' => $sender,
                'text' => $data['text'],
                'metadata' => ['channel' => 'whatsapp', 'recipient' => $recipient, 'delivery_status' => 'queued'],
            ]);
            abort_unless(!$message->trashed() && $message->conversation_id === $conversation->id
                && $message->text === $data['text'] && $message->sender_id === $sender,
                409, 'Este identificador pertenece a otro envío.');
            if (($message->wasRecentlyCreated || !$atomic) && data_get($message->metadata, 'delivery_status') === 'queued') {
                $job = SendWhatsAppMessage::dispatch($message->id)->onConnection($connection);
                $atomic ? $job->beforeCommit() : $job->afterCommit();
            }

            return $message;
        });

        return response()->json(['success' => true, 'data' => $message->refresh()], 202)
            ->header('Cache-Control', 'private, no-store');
    }

    public function storeNote(Request $request, string $conversationId)
    {
        $data = $request->validate([
            'text' => 'required|string|max:4096',
            'sender_id' => 'nullable|integer|exists:users,id',
        ]);

        $message = Message::create([
            'conversation_id' => $conversationId,
            'sender' => 'human',
            'sender_type' => 'operator',
            'sender_id' => $request->user()?->id ?? $data['sender_id'] ?? null,
            'text' => $data['text'],
            'content' => $data['text'],
            'message_type' => 'text',
            'internal' => true,
            'ai_generated' => false,
            'metadata' => ['kind' => 'internal_note'],
        ]);

        return response()->json(['success' => true, 'data' => $message->fresh()]);
    }

    public function sendQr(Request $request, string $conversationId)
    {
        abort_unless(config('crm.collections_enabled'), 403, 'El CRM atiende consultas y reclamos de facturación. Los cobros se gestionan en caja.');
        $this->ensureWhatsAppChannel($conversationId);
        $data = $request->validate(['to' => 'required|string', 'qr' => 'required|file|image|max:5120']);
        $storedPath = $request->file('qr')->store('payment-qr', 'public');
        $result = $this->whatsApp->sendImage($data['to'], $data['qr']);
        Message::create([
            'conversation_id' => $conversationId,
            'sender' => 'human',
            'text' => 'Código QR de pago',
            'metadata' => [
                'kind' => 'payment_qr',
                'media_url' => rtrim(config('app.url'), '/') . '/media/' . ltrim($storedPath, '/'),
                'delivery' => $result['data'] ?? null,
            ],
        ]);

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function sendVoice(Request $request, string $conversationId)
    {
        $this->ensureWhatsAppChannel($conversationId);
        $data = $request->validate(['to' => 'required|string', 'audio' => 'required|file|mimes:ogg,oga,mp3,wav,webm,mp4,m4a|max:10240']);
        $result = $this->whatsApp->sendAudio($data['to'], $data['audio']);
        Message::create([
            'conversation_id' => $conversationId,
            'sender' => 'human',
            'text' => 'Mensaje de voz enviado',
            'metadata' => ['kind' => 'audio', 'delivery' => $result['data'] ?? null],
        ]);
        return response()->json(['success' => true, 'data' => $result]);
    }

    public function sendAttachment(Request $request, string $conversationId)
    {
        $this->ensureWhatsAppChannel($conversationId);
        $data = $request->validate(['to' => 'required|string', 'file' => 'required|file|mimes:jpg,jpeg,png,pdf,doc,docx|max:8192']);
        $conversation = Conversation::with('client')->findOrFail($conversationId);
        abort_unless(preg_replace('/\D/', '', $data['to']) === preg_replace('/\D/', '', (string) $conversation->client->whatsapp_number), 422, 'El destino no corresponde al contacto.');
        $this->ensureServiceWindow($conversation);
        $result = $this->whatsApp->sendFile($data['to'], $data['file']);
        $messageData = ['conversation_id' => $conversationId, 'sender' => 'human', 'text' => 'Archivo enviado: ' . $data['file']->getClientOriginalName(), 'metadata' => ['kind' => 'attachment', 'filename' => $data['file']->getClientOriginalName(), 'media_id' => $result['media_id'] ?? null, 'media_type' => str_starts_with($data['file']->getMimeType() ?: '', 'image/') ? 'image' : 'document', 'delivery' => $result['data'] ?? null]];
        if ($request->user() && Schema::hasColumn('messages', 'sender_id')) {
            $messageData['sender_id'] = $request->user()->id;
        }
        $messageData['whatsapp_message_id'] = data_get($result, 'data.messages.0.id');
        $messageData['metadata']['delivery_status'] = $messageData['whatsapp_message_id'] ? 'accepted' : 'uncertain';
        Message::create($messageData);
        return response()->json(['success' => true, 'data' => $result]);
    }

    private function ensureServiceWindow(Conversation $conversation): void
    {
        $last = Message::whereIn('conversation_id', Conversation::where('client_id', $conversation->client_id)->where('channel', 'whatsapp')->select('id'))->where('sender', 'user')->where('internal', false)->latest('id')->first();
        if ($last) {
            $timestamp = (int) (data_get($last->metadata, 'received_timestamp') ?: $last->created_at->timestamp);
            abort_if(now()->timestamp - $timestamp >= 86400, 422, 'La ventana de WhatsApp de 24 horas terminó. Envía una plantilla aprobada o espera una respuesta del cliente.');
        }
    }

    public function templates()
    {
        return response()->json(['data' => $this->whatsApp->approvedTemplates()]);
    }

    public function configurePaymentQr(Request $request)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        $request->validate(['qr' => 'required|file|mimes:png|max:2048']);
        $bytes = file_get_contents($request->file('qr')->getRealPath());
        DB::table('settings')->updateOrInsert(['key' => \App\Services\PaymentQrService::KEY], ['value' => \Illuminate\Support\Facades\Crypt::encryptString($bytes), 'type' => 'encrypted', 'description' => 'QR de pago autorizado', 'updated_at' => now()]);
        return response()->json(['configured' => true, 'sha256' => hash('sha256', $bytes)]);
    }

    public function sendTemplate(Request $request, Conversation $conversation)
    {
        $this->ensureWhatsAppChannel($conversation->id);
        $data = $request->validate(['name' => 'required|string|max:512', 'language' => 'required|string|max:20', 'image' => 'nullable|file|mimes:jpg,jpeg,png|max:5120']);
        $template = collect($this->whatsApp->approvedTemplates())->first(fn ($item) => $item['name'] === $data['name'] && $item['language'] === $data['language']);
        abort_unless($template, 422, 'Plantilla aprobada no disponible.');
        $result = $this->whatsApp->sendApprovedTemplate($conversation->client->whatsapp_number, $template, $request->file('image'));
        $wamid = data_get($result, 'data.messages.0.id');
        Message::create(['conversation_id' => $conversation->id, 'sender' => 'human', 'sender_id' => $request->user()?->id,
            'text' => collect($template['components'])->firstWhere('type', 'BODY')['text'] ?? $template['name'], 'whatsapp_message_id' => $wamid,
            'metadata' => ['kind' => 'template', 'media_id' => $result['media_id'], 'media_type' => $result['media_id'] ? 'image' : null, 'delivery_status' => $wamid ? 'accepted' : 'uncertain']]);
        return response()->json(['success' => true]);
    }

    public function media(string $mediaId)
    {
        abort_unless(ctype_digit($mediaId), 404);
        abort_unless(Message::where('metadata->media_id', $mediaId)->exists(), 404);
        $media = $this->whatsApp->getMedia($mediaId);
        return response($media['body'], 200)
            ->header('Content-Type', $media['mime'])
            ->header('Content-Disposition', 'inline')
            ->header('Cache-Control', 'private, max-age=300');
    }

    public function sendContact(Request $request, string $conversationId)
    {
        $this->ensureWhatsAppChannel($conversationId);
        $data = $request->validate(['to' => 'required|string', 'contact_name' => 'required|string|max:120', 'contact_phone' => 'required|string|max:30']);
        $result = $this->whatsApp->sendContact($data['to'], $data['contact_name'], $data['contact_phone']);
        Message::create(['conversation_id' => $conversationId, 'sender' => 'human', 'text' => 'Contacto enviado: ' . $data['contact_name'], 'metadata' => ['kind' => 'contact', 'delivery' => $result['data'] ?? null]]);
        return response()->json(['success' => true, 'data' => $result]);
    }

    public function forwardMessage(Request $request)
    {
        $data = $request->validate(['to' => 'required|string', 'text' => 'required|string|max:4096']);
        return response()->json(['success' => true, 'data' => $this->whatsApp->sendTextMessage($data['to'], $data['text'])]);
    }

    public function reviewPayment(Request $request, string $messageId)
    {
        abort_unless(config('crm.collections_enabled'), 403, 'El CRM atiende consultas y reclamos de facturación. Los cobros se gestionan en caja.');
        $data = $request->validate(['status' => 'required|in:approved,rejected']);
        $message = Message::with('conversation.client')->findOrFail($messageId);
        $metadata = $message->metadata ?? [];
        $metadata['payment_status'] = $data['status'];
        $message->update(['metadata' => $metadata]);

        $clientNumber = $message->conversation?->client?->whatsapp_number;
        if ($clientNumber && $message->conversation?->channel === 'whatsapp') {
            $reply = $data['status'] === 'approved'
                ? 'Pago confirmado correctamente. En unos momentos el operador le enviara su factura en PDF.'
                : 'El comprobante no pudo ser confirmado. Por favor envie una imagen clara o comuniquese con el operador.';
            $this->whatsApp->sendTextMessage($clientNumber, $reply);
            Message::create([
                'conversation_id' => $message->conversation_id,
                'sender' => 'human',
                'text' => $reply,
                'metadata' => ['kind' => 'payment_review', 'payment_status' => $data['status']],
            ]);
        }

        return response()->json(['success' => true, 'data' => $message->fresh()]);
    }

    public function sendInvoice(Request $request, string $conversationId)
    {
        abort_unless(config('crm.collections_enabled'), 403, 'El CRM atiende consultas y reclamos de facturación. Los cobros se gestionan en caja.');
        $this->ensureWhatsAppChannel($conversationId);
        $data = $request->validate([
            'to' => 'required|string',
            'bill_number' => 'required|string|max:80',
            'amount' => 'nullable|numeric|min:0',
            'user_name' => 'nullable|string|max:160',
            'previous_reading' => 'nullable|string|max:40',
            'current_reading' => 'nullable|string|max:40',
            'consumption' => 'nullable|string|max:40',
            'basic_rate' => 'nullable|string|max:40',
            'tier_11_15' => 'nullable|string|max:40',
            'tier_16_20' => 'nullable|string|max:40',
            'tier_20_30' => 'nullable|string|max:40',
            'amount_literal' => 'nullable|string|max:240',
            'day' => 'nullable|string|max:20',
            'month' => 'nullable|string|max:40',
            'year' => 'nullable|string|max:10',
        ]);

        $data['basic_rate'] = $data['basic_rate'] ?? '0';
        $data['tier_11_15'] = $data['tier_11_15'] ?? '0';
        $data['tier_16_20'] = $data['tier_16_20'] ?? '0';
        $data['tier_20_30'] = $data['tier_20_30'] ?? '0';
        if ((float) $data['amount'] === 0.0) {
            $data['amount'] = (string) array_sum(array_map('floatval', [
                $data['basic_rate'], $data['tier_11_15'], $data['tier_16_20'], $data['tier_20_30'],
            ]));
        }
        $pdf = $this->invoicePdf($data);
        $path = 'invoices/' . $data['bill_number'] . '.pdf';
        Storage::disk('public')->put($path, $pdf);
        $result = $this->whatsApp->sendDocument($data['to'], Storage::disk('public')->path($path), 'Factura ' . $data['bill_number'] . '.pdf');
        Message::create([
            'conversation_id' => $conversationId,
            'sender' => 'human',
            'text' => 'Factura enviada: ' . $data['bill_number'],
            'metadata' => [
                'kind' => 'invoice',
                'path' => $path,
                'media_url' => rtrim(config('app.url'), '/') . '/media/' . ltrim($path, '/'),
                'delivery' => $result['data'] ?? null,
            ],
        ]);

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function sendLocation(Request $request, string $conversationId)
    {
        $this->ensureWhatsAppChannel($conversationId);
        $data = $request->validate([
            'to' => 'required|string',
            'latitude' => 'required|numeric',
            'longitude' => 'required|numeric',
            'name' => 'required|string|max:120',
            'address' => 'required|string|max:240',
        ]);

        $mapsLink = 'https://www.openstreetmap.org/?mlat=' . $data['latitude'] . '&mlon=' . $data['longitude'] . '#map=18/' . $data['latitude'] . '/' . $data['longitude'];
        $message = "Ubicacion de {$data['name']}\n{$data['address']}\n{$mapsLink}";
        $result = $this->whatsApp->sendTextMessage($data['to'], $message);

        Message::create([
            'conversation_id' => $conversationId,
            'sender' => 'human',
            'text' => $message,
            'metadata' => ['kind' => 'location_link', 'latitude' => $data['latitude'], 'longitude' => $data['longitude'], 'url' => $mapsLink],
        ]);

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function broadcast(Request $request)
    {
        $data = $request->validate([
            'recipients' => 'required|array|min:1',
            'recipients.*' => 'required|string',
            'text' => 'required|string|max:4096',
            'image' => 'nullable|file|image|max:5120',
        ]);

        $sent = [];
        foreach ($data['recipients'] as $recipient) {
            $sent[] = $request->hasFile('image')
                ? $this->whatsApp->sendImage($recipient, $request->file('image'))
                : $this->whatsApp->sendTextMessage($recipient, $data['text']);
        }

        return response()->json(['success' => true, 'data' => ['sent' => count($sent)]]);
    }

    public function transfer(string $conversationId)
    {
        $this->ensureWhatsAppChannel($conversationId);
        $conversation = Conversation::with('client')->findOrFail($conversationId);
        $conversation->update(['status' => 'transferred', 'priority' => 'high']);
        ConversationStatusChanged::dispatch($conversation->fresh());
        $this->whatsApp->sendTextMessage($conversation->client->whatsapp_number, 'Te conectaré con un operador humano.');

        return response()->json(['success' => true]);
    }

    public function close(string $conversationId)
    {
        $conversation = Conversation::findOrFail($conversationId);
        $conversation->update(['status' => 'finished', 'ended_at' => now()]);
        ConversationStatusChanged::dispatch($conversation->fresh());

        return response()->json(['success' => true]);
    }

    public function requestClose(string $conversationId)
    {
        $this->ensureWhatsAppChannel($conversationId);
        $conversation = Conversation::with('client')->findOrFail($conversationId);
        $context = $conversation->context ?? [];

        if (($context['closure_state'] ?? null) === 'awaiting_confirmation') {
            return response()->json(['success' => true, 'data' => $conversation]);
        }

        $context = array_merge($context, [
            'closure_state' => 'awaiting_confirmation',
            'waiting_for' => 'closure_confirmation',
            'waiting_since' => now()->toIso8601String(),
        ]);
        $conversation->update(['status' => 'active', 'context' => $context, 'ended_at' => null]);

        $text = "¿Necesitas ayuda con algo más?\n\n1. Sí, necesito ayuda\n2. No, terminar conversación";
        $this->whatsApp->sendTextMessage($conversation->client->whatsapp_number, $text);
        Message::create([
            'conversation_id' => $conversation->id,
            'sender' => 'bot',
            'text' => $text,
            'metadata' => ['kind' => 'closure_confirmation'],
        ]);
        ConversationStatusChanged::dispatch($conversation->fresh());

        return response()->json(['success' => true, 'data' => $conversation->fresh()]);
    }

    private function ensureWhatsAppChannel(int|string $conversationId): void
    {
        $conversation = Conversation::findOrFail($conversationId);
        abort_unless($conversation->channel === 'whatsapp', 422, 'Esta atención no utiliza WhatsApp. Registra una nota interna o continúa el ticket.');
    }

    private function invoicePdf(array $data): string
    {
        $amount = number_format((float) $data['amount'], 2);
        $lines = [
            ['EPSA "EL PORTILLO"', 42, 735, 16, true],
            ['Entidad Prestadora de Servicio de Agua Potable y Saneamiento', 42, 715, 10, false],
            ['RECIBO DE COBRO', 360, 732, 14, true],
            ['DE SERVICIO DE AGUA POTABLE', 318, 714, 11, true],
            ['Nro ' . ($data['bill_number'] ?? ''), 390, 700, 20, true],
            ['NOMBRE DEL USUARIO: ' . ($data['user_name'] ?? ''), 42, 660, 11, true],
            ['LECTURACION', 42, 635, 11, true],
            ['LECT. ANT. M3: ' . ($data['previous_reading'] ?? ''), 62, 605, 10, true],
            ['LECT. ACTUAL. M3: ' . ($data['current_reading'] ?? ''), 245, 605, 10, true],
            ['CONSUMO M3: ' . ($data['consumption'] ?? ''), 430, 605, 10, true],
            ['CONSUMO EN BOLIVIANOS', 42, 555, 11, true],
            ['Tarifa basica 10 m3: ' . ($data['basic_rate'] ?? ''), 55, 528, 9, true],
            ['11 a 15 m3: ' . ($data['tier_11_15'] ?? ''), 180, 528, 9, true],
            ['16 a 20 m3: ' . ($data['tier_16_20'] ?? ''), 295, 528, 9, true],
            ['20 a 30 m3: ' . ($data['tier_20_30'] ?? ''), 410, 528, 9, true],
            ['Total Bs. ' . $amount, 505, 528, 9, true],
            ['Son: ' . ($data['amount_literal'] ?? '') . ' 00/100 Bolivianos', 42, 480, 10, false],
            ['EL PORTILLO, ' . ($data['day'] ?? '') . ' DE ' . ($data['month'] ?? '') . ' DE ' . ($data['year'] ?? date('Y')), 220, 442, 10, true],
            ['ENTREGUE CONFORME', 62, 395, 10, true],
            ['NOTA: Estimado usuario evitese el corte de servicio; por tres meses en mora el servicio sera cortado.', 42, 348, 9, true],
            ['El agua es vida, cuidala', 245, 330, 10, true],
        ];

        $stream = "q 0.95 0.98 1 rg 35 318 542 445 re f Q\n";
        $stream .= "q 0.04 0.25 0.55 RG 1.2 w 38 322 536 438 re S ";
        $stream .= "42 585 500 42 re S 42 510 500 32 re S 220 585 m 220 627 l S 390 585 m 390 627 l S 160 510 m 160 542 l S 275 510 m 275 542 l S 390 510 m 390 542 l S 500 510 m 500 542 l S Q\n";
        $stream .= "BT\n";
        foreach ($lines as [$text, $x, $y, $size, $bold]) {
            $font = $bold ? 'F2' : 'F1';
            $stream .= "/{$font} {$size} Tf 1 0 0 1 {$x} {$y} Tm (" . addcslashes((string) $text, '()\\') . ") Tj\n";
        }
        $stream .= 'ET';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> /Contents 4 0 R >>',
            '<< /Length ' . strlen($stream) . " >>\nstream\n{$stream}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) $pdf .= sprintf("%010d 00000 n \n", $offset);
        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }
}
