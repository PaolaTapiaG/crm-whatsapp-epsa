<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Services\WhatsAppQuotaService;

class WhatsAppAPIService
{
    private string $apiUrl;
    private string $phoneNumberId;
    private string $appId;
    private string $accessToken;

    public function __construct()
    {
        $this->apiUrl = rtrim((string) config('whatsapp.api_url'), '/');
        $this->phoneNumberId = (string) config('whatsapp.phone_number_id');
        $this->appId = (string) config('whatsapp.app_id');
        $this->accessToken = (string) config('whatsapp.access_token');
    }

    public function sendTextMessage(string $to, string $text, bool $retry = true, ?string $reference = null): array
    {
        return $this->send($to, [
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => $text],
        ] + ($reference === null ? [] : ['biz_opaque_callback_data' => $reference]), retry: $retry);
    }

    public function approvedTemplates(): array
    {
        $account = (string) config('whatsapp.business_account_id');
        if (!ctype_digit($account)) $account = (string) \Illuminate\Support\Facades\Cache::get('whatsapp.business_account_id');
        abort_unless(ctype_digit($account), 503, 'Configura el ID de WhatsApp Business para consultar plantillas aprobadas.');
        $response = Http::withToken($this->accessToken)->connectTimeout(3)->timeout(10)->get("{$this->apiUrl}/{$account}/message_templates", ['fields' => 'name,status,language,category,components', 'limit' => 100]);
        abort_unless($response->successful(), 502, 'Meta no permitió consultar las plantillas.');
        return collect($response->json('data', []))->filter(fn ($t) => ($t['status'] ?? '') === 'APPROVED' && collect($t['components'] ?? [])->every(fn ($c) => !str_contains((string) ($c['text'] ?? ''), '{{') && ($c['type'] !== 'HEADER' || in_array($c['format'] ?? '', ['TEXT', 'IMAGE'], true)) && ($c['type'] !== 'BUTTONS' || collect($c['buttons'] ?? [])->every(fn ($b) => !str_contains((string) ($b['url'] ?? ''), '{{')))))->values()->all();
    }

    public function sendApprovedTemplate(string $to, array $template, ?UploadedFile $image): array
    {
        $header = collect($template['components'])->firstWhere('type', 'HEADER');
        abort_unless((($header['format'] ?? '') === 'IMAGE') === ($image !== null), 422, 'Selecciona la imagen requerida por esta plantilla.');
        $payload = ['name' => $template['name'], 'language' => ['code' => $template['language']]];
        $mediaId = null;
        if ($image) {
            $mediaId = $this->uploadMedia($image->getRealPath(), $image->getMimeType());
            $payload['components'] = [['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['id' => $mediaId]]]]];
        }
        return $this->send($to, ['type' => 'template', 'template' => $payload], retry: false) + ['media_id' => $mediaId];
    }

    public function sendImage(string $to, UploadedFile $file, bool $retry = true, ?string $reference = null): array
    {
        $mediaId = $this->uploadMedia($file->getRealPath(), $file->getMimeType() ?: 'image/jpeg');
        return $this->send($to, ['type' => 'image', 'image' => ['id' => $mediaId]] + ($reference ? ['biz_opaque_callback_data' => $reference] : []), retry: $retry) + ['media_id' => $mediaId];
    }

    public function sendAudio(string $to, UploadedFile $file): array
    {
        $mediaId = $this->uploadMedia($file->getRealPath(), $file->getMimeType() ?: 'audio/ogg');
        return $this->send($to, ['type' => 'audio', 'audio' => ['id' => $mediaId]]);
    }

    public function sendFile(string $to, UploadedFile $file): array
    {
        $mime = $file->getMimeType() ?: 'application/octet-stream';
        $mediaId = $this->uploadMedia($file->getRealPath(), $mime);
        $type = str_starts_with($mime, 'image/') ? 'image' : 'document';
        $content = [$type => ['id' => $mediaId]];
        if ($type === 'document') $content[$type]['filename'] = $file->getClientOriginalName();
        return $this->send($to, ['type' => $type] + $content) + ['media_id' => $mediaId];
    }

    public function getMedia(string $mediaId): array
    {
        if (!ctype_digit($mediaId)) {
            throw new \InvalidArgumentException('Identificador de archivo de WhatsApp inválido.');
        }
        $media = Http::connectTimeout(2)->timeout(10)->withToken($this->accessToken)
            ->get("{$this->apiUrl}/{$mediaId}", ['phone_number_id' => $this->phoneNumberId]);
        if ($media->failed() || !$media->json('url')) {
            throw new \RuntimeException('No se pudo consultar el archivo de WhatsApp.');
        }
        $url = $media->json('url');
        $host = parse_url($url, PHP_URL_HOST);
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || !is_string($host)
            || !preg_match('/(^|\.)(facebook\.com|fbsbx\.com|fbcdn\.net|whatsapp\.net)$/i', $host)) {
            throw new \RuntimeException('El enlace de descarga de WhatsApp es inválido.');
        }
        $binary = Http::connectTimeout(2)->timeout(20)->withoutRedirecting()->withToken($this->accessToken)->get($url);
        if (!$binary->successful()) {
            throw new \RuntimeException('No se pudo descargar el archivo de WhatsApp.');
        }
        return ['body' => $binary->body(), 'mime' => $media->json('mime_type') ?: 'application/octet-stream'];
    }

    public function sendContact(string $to, string $name, string $phone): array
    {
        return $this->send($to, [
            'type' => 'contacts',
            'contacts' => [[
                'name' => ['formatted_name' => $name, 'first_name' => $name],
                'phones' => [['phone' => $phone, 'type' => 'CELL', 'wa_id' => preg_replace('/[^0-9]/', '', $phone)]],
            ]],
        ]);
    }

    public function sendDocument(string $to, string $path, string $filename): array
    {
        $mediaId = $this->uploadMedia($path, 'application/pdf');
        return $this->send($to, ['type' => 'document', 'document' => ['id' => $mediaId, 'filename' => $filename]]);
    }

    public function sendLocation(string $to, float $latitude, float $longitude, string $name, string $address): array
    {
        return $this->send($to, [
            'type' => 'location',
            'location' => [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'name' => $name,
                'address' => $address,
            ],
        ]);
    }

    public function updateBusinessProfile(array $profile, ?UploadedFile $photo = null): array
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'about' => $profile['about'] ?? '',
            'address' => $profile['address'] ?? '',
            'description' => $profile['description'] ?? '',
            'email' => $profile['email'] ?? '',
            'vertical' => $profile['vertical'] ?? 'PROF_SERVICES',
            'websites' => array_values(array_filter([
                $profile['website'] ?? null,
            ])),
        ];

        if ($photo) {
            $payload['profile_picture_handle'] = $this->uploadProfilePicture($photo);
        }

        $response = Http::connectTimeout(2)->timeout(10)
            ->withToken($this->accessToken)
            ->acceptJson()
            ->post("{$this->apiUrl}/{$this->phoneNumberId}/whatsapp_business_profile", $payload);

        if ($response->failed()) {
            Log::channel('whatsapp')->error('WhatsApp Business Profile API error', [
                'status' => $response->status(),
                'response' => $response->json(),
            ]);
            throw new \RuntimeException($response->json('error.message') ?? 'WhatsApp rechazó la actualización del perfil.');
        }

        return ['success' => true, 'data' => $response->json()];
    }

    private function uploadProfilePicture(UploadedFile $photo): string
    {
        if ($this->appId === '') {
            throw new \RuntimeException('Falta WHATSAPP_APP_ID en Render. Meta requiere el App ID para publicar la foto de perfil.');
        }

        $mime = $photo->getMimeType() ?: 'image/jpeg';
        $contents = file_get_contents($photo->getRealPath());
        if ($contents === false) {
            throw new \RuntimeException('No se pudo leer la imagen seleccionada.');
        }

        $session = Http::connectTimeout(2)->timeout(10)
            ->withToken($this->accessToken)
            ->post("{$this->apiUrl}/{$this->appId}/uploads", [
                'file_name' => $photo->getClientOriginalName(),
                'file_length' => strlen($contents),
                'file_type' => $mime,
            ]);

        if ($session->failed() || !$session->json('id')) {
            throw new \RuntimeException($session->json('error.message') ?? 'Meta no pudo iniciar la carga de la foto.');
        }

        $upload = Http::connectTimeout(2)->timeout(20)
            ->withHeaders([
                'Authorization' => 'OAuth ' . $this->accessToken,
                'Content-Type' => $mime,
                'file_offset' => '0',
            ])
            ->withBody($contents, $mime)
            ->post("{$this->apiUrl}/{$session->json('id')}");

        if ($upload->failed() || !$upload->json('h')) {
            $message = $upload->json('error.message')
                ?? $upload->json('error.error_user_msg')
                ?? 'Meta no pudo completar la carga de la foto. Usa una imagen JPG o PNG cuadrada, menor a 5 MB.';
            throw new \RuntimeException($message);
        }

        return (string) $upload->json('h');
    }

    public function getBusinessProfile(): array
    {
        $response = Http::connectTimeout(2)->timeout(10)
            ->withToken($this->accessToken)
            ->acceptJson()
            ->get("{$this->apiUrl}/{$this->phoneNumberId}/whatsapp_business_profile", [
                'fields' => 'about,address,description,email,vertical,websites,profile_picture_url',
            ]);

        if ($response->failed()) {
            Log::channel('whatsapp')->error('WhatsApp Business Profile fetch error', [
                'status' => $response->status(),
                'response' => $response->json(),
            ]);
            throw new \RuntimeException($response->json('error.message') ?? 'WhatsApp rechazó la consulta del perfil.');
        }

        $profile = $response->json('data.0', $response->json());
        $phoneResponse = Http::connectTimeout(2)->timeout(10)
            ->withToken($this->accessToken)
            ->acceptJson()
            ->get("{$this->apiUrl}/{$this->phoneNumberId}", ['fields' => 'verified_name']);

        if ($phoneResponse->successful() && $phoneResponse->json('verified_name')) {
            $profile['name'] = $phoneResponse->json('verified_name');
        }

        return ['success' => true, 'data' => $profile];
    }

    public function downloadIncomingMedia(string $mediaId, string $extension = 'bin'): ?string
    {
        $media = $this->requestWithRetry(fn () => Http::withToken($this->accessToken)->get("{$this->apiUrl}/{$mediaId}"));
        if ($media->failed() || !$media->json('url')) return null;
        $binary = $this->requestWithRetry(fn () => Http::withToken($this->accessToken)->get($media->json('url')));
        if ($binary->failed()) return null;
        $path = 'proofs/' . $mediaId . '.' . $extension;
        return Storage::disk('public')->put($path, $binary->body())
            ? rtrim(config('app.url'), '/') . '/media/' . $path
            : null;
    }

    public function sendInteractiveMenu(string $to, string $body, array $buttons): array
    {
        if (count($buttons) > 3) {
            throw new \InvalidArgumentException('WhatsApp permite un máximo de 3 botones por mensaje.');
        }

        return $this->send($to, [
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button',
                'body' => ['text' => $body],
                'action' => ['buttons' => $buttons],
            ],
        ]);
    }

    public function sendMainMenu(string $to, string $clientName = ''): array
    {
        $greeting = $clientName !== '' ? "Hola {$clientName}" : 'Hola';

        return $this->sendInteractiveMenu($to, "{$greeting}. Bienvenido al servicio de agua. ¿En qué puedo ayudarte?", [
            $this->button('menu_saldo', 'Consultar saldo'),
            config('crm.collections_enabled') ? $this->button('menu_pagar', 'Pagar deuda') : $this->button('problema_agua', 'Reportar problema'),
            $this->button('menu_horarios', 'Horarios'),
        ]);
    }

    public function sendProblemsMenu(string $to): array
    {
        return $this->sendInteractiveMenu($to, 'Selecciona el tipo de problema:', [
            $this->button('problema_rotura', 'Rotura de caneria'),
            $this->button('problema_fuga', 'Fuga en casa'),
            $this->button('problema_agua', 'No tengo agua'),
        ]);
    }

    public function sendPaymentMenu(string $to): array
    {
        return $this->sendInteractiveMenu($to, 'Selecciona el metodo de pago:', [
            $this->button('pago_qr', 'QR Simple'),
            $this->button('pago_transferencia', 'Transferencia'),
            $this->button('pago_oficina', 'En oficina'),
        ]);
    }

    public function processWebhook(array $payload): array
    {
        if (isset($payload['from'], $payload['text'])) {
            return [$payload + ['message_id' => null, 'type' => 'text', 'name' => null]];
        }

        $value = data_get($payload, 'entry.0.changes.0.value', []);
        $contacts = collect(data_get($value, 'contacts', []))->keyBy('wa_id');

        return collect(data_get($value, 'messages', []))->map(function (array $message) use ($contacts): array {
            $type = $message['type'] ?? 'text';
            $text = match ($type) {
                'text' => data_get($message, 'text.body', ''),
                'button' => data_get($message, 'button.text', ''),
                'interactive' => $this->interactiveText($message),
                default => '',
            };

            return [
                'from' => $message['from'] ?? null,
                'message_id' => $message['id'] ?? null,
                'text' => $text,
                'type' => $type,
                'timestamp' => $message['timestamp'] ?? null,
                'name' => data_get($contacts->get($message['from'] ?? ''), 'profile.name'),
            ];
        })->filter(fn (array $message) => filled($message['from']) && filled($message['text']))->values()->all();
    }

    public function markAsRead(string $messageId, bool $retry = true): array
    {
        return $this->send('', [
            'status' => 'read',
            'message_id' => $messageId,
        ], false, $retry);
    }

    private function send(string $to, array $payload, bool $includeRecipient = true, bool $retry = true): array
    {
        if ($this->phoneNumberId === '' || $this->accessToken === '') {
            if ((bool) config('whatsapp.development_mode')) {
                Log::channel('whatsapp')->info('WhatsApp Cloud API simulada en modo desarrollo', [
                    'to' => $to,
                    'payload' => $payload,
                ]);

                return [
                    'success' => true,
                    'simulated' => true,
                    'data' => [
                        'messages' => [[
                            'id' => 'dev-' . uniqid(),
                        ]],
                    ],
                ];
            }

            throw new \RuntimeException('WhatsApp Cloud API no está configurada correctamente.');
        }

        if ($includeRecipient) {
            app(WhatsAppQuotaService::class)->ensureCanSend();
            $payload = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => preg_replace('/[^0-9]/', '', $to)] + $payload;
        } else {
            $payload = ['messaging_product' => 'whatsapp'] + $payload;
        }

        $request = fn () => Http::connectTimeout(2)
            ->timeout(4)
            ->withToken($this->accessToken)
            ->acceptJson()
            ->post("{$this->apiUrl}/{$this->phoneNumberId}/messages", $payload);
        $response = $retry ? $this->requestWithRetry($request) : $request();

        if ($response->failed()) {
            Log::channel('whatsapp')->error('WhatsApp Cloud API error', [
                'status' => $response->status(),
                'response' => $response->json(),
            ]);
            throw new \RuntimeException($response->json('error.message') ?? 'WhatsApp Cloud API rechazó la solicitud.', $response->status());
        }

        return ['success' => true, 'data' => $response->json()];
    }

    private function uploadMedia(string $path, string $mime): string
    {
        if (($this->phoneNumberId === '' || $this->accessToken === '') && (bool) config('whatsapp.development_mode')) {
            return 'dev-media-' . uniqid();
        }

        $response = $this->requestWithRetry(fn () => Http::connectTimeout(2)
            ->timeout(4)
            ->withToken($this->accessToken)
            ->attach('file', fopen($path, 'rb'), basename($path), [
                'Content-Type' => $mime,
            ])
            ->post("{$this->apiUrl}/{$this->phoneNumberId}/media", [
                'messaging_product' => 'whatsapp',
                'type' => $mime,
            ]));

        if ($response->failed() || !$response->json('id')) {
            throw new \RuntimeException($response->json('error.message') ?? 'No se pudo subir el archivo a WhatsApp.', $response->status());
        }

        return $response->json('id');
    }

    private function button(string $id, string $title): array
    {
        return ['type' => 'reply', 'reply' => ['id' => $id, 'title' => $title]];
    }

    private function interactiveText(array $message): string
    {
        $interactive = $message['interactive'] ?? [];
        $id = data_get($interactive, 'button_reply.id') ?? data_get($interactive, 'list_reply.id');
        $title = data_get($interactive, 'button_reply.title') ?? data_get($interactive, 'list_reply.title');

        return [
            'menu_saldo' => 'consultar_saldo',
            'menu_pagar' => 'pagar_deuda',
            'menu_horarios' => 'horarios',
            'problema_rotura' => 'rotura_caneria',
            'problema_fuga' => 'fuga_casa',
            'problema_agua' => 'falta_agua',
            'pago_qr' => 'pagar_qr',
            'pago_transferencia' => 'pagar_transferencia',
            'pago_oficina' => 'pagar_oficina',
        ][$id] ?? $title ?? '';
    }

    private function requestWithRetry(callable $request): Response
    {
        $lastException = null;

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $response = $request();
                if (!$this->retryableStatus($response->status()) || $attempt === 3) {
                    return $response;
                }
            } catch (ConnectionException $exception) {
                $lastException = $exception;
                if ($attempt === 3) {
                    throw $exception;
                }
            }

            usleep($attempt * 300000);
        }

        throw $lastException ?? new \RuntimeException('No se obtuvo respuesta de WhatsApp Cloud API.');
    }

    private function retryableStatus(int $status): bool
    {
        return in_array($status, [408, 429, 500, 502, 503, 504], true);
    }
}
