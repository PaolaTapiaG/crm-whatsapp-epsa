<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Services\AgentService;
use App\Services\WhatsAppAPIService;
use App\Services\WhatsAppQuotaService;
use App\Services\WhatsAppService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WhatsAppController extends Controller
{
    protected $whatsAppService;
    protected $whatsAppAPIService;

    public function __construct(WhatsAppService $whatsAppService, WhatsAppAPIService $whatsAppAPIService)
    {
        $this->whatsAppService = $whatsAppService;
        $this->whatsAppAPIService = $whatsAppAPIService;
    }

    /**
     * Verificar webhook (GET)
     */
    public function verifyWebhook(Request $request)
    {
        $mode = $request->query('hub.mode', $request->query('hub_mode'));
        $token = trim((string) $request->query('hub.verify_token', $request->query('hub_verify_token')));
        $challenge = $request->query('hub.challenge', $request->query('hub_challenge'));

        if ($mode === 'subscribe' && hash_equals(trim((string) config('whatsapp.verify_token')), $token) && filled($challenge)) {
            return response($challenge, 200)->header('Content-Type', 'text/plain');
        }

        return response('Unauthorized', 403);
    }

    /**
     * Recibir mensajes de WhatsApp (POST)
     * ESTE MÉTODO PROCESA Y RESPONDE AUTOMÁTICAMENTE
     */
    public function webhook(Request $request)
    {
        try {
            $started = microtime(true);
            $payload = $request->all();
            $directTest = isset($payload['from'], $payload['text']);
            if ($directTest && !config('whatsapp.development_mode')) {
                return response()->json(['success' => false], 403);
            }
            $results = [];
            
            Log::info('Webhook recibido', [
                'entries' => count($payload['entry'] ?? []),
                'direct_test' => $directTest,
            ]);

            // Extraer mensajes
            $messages = $this->extractMessages($payload);
            foreach ($payload['entry'] ?? [] as $entry) {
                foreach ($entry['changes'] ?? [] as $change) {
                    if (ctype_digit((string) ($entry['id'] ?? '')) && (string) data_get($change, 'value.metadata.phone_number_id') === (string) config('whatsapp.phone_number_id')) {
                        \Illuminate\Support\Facades\Cache::forever('whatsapp.business_account_id', (string) $entry['id']);
                    }
                }
            }
            foreach (data_get($payload, 'entry.*.changes.*.value', []) as $value) {
                $phone = data_get($value, 'metadata.phone_number_id');
                if (!$phone || (string) $phone === (string) config('whatsapp.phone_number_id')) {
                    $this->processStatuses($value['statuses'] ?? []);
                }
            }

            if (empty($messages)) {
                $value = data_get($payload, 'entry.0.changes.0.value', []);
                Log::info('Webhook sin mensajes entrantes', [
                    'field' => data_get($payload, 'entry.0.changes.0.field'),
                    'has_statuses' => !empty($value['statuses']),
                    'statuses_count' => count($value['statuses'] ?? []),
                    'messages_count' => count($value['messages'] ?? []),
                ]);
                return response()->json(['success' => true]);
            }

            foreach ($messages as $message) {
                Log::info('📱 Procesando mensaje', [
                    'from' => $message['from'],
                    'message_type' => $message['type'],
                    'has_media' => filled($message['media_id'] ?? null),
                ]);

                $incomingData = [
                    'from' => $message['from'],
                    'text' => $message['text'],
                    'name' => $message['name'],
                    'message_type' => $message['type'],
                    'message_id' => $message['message_id'],
                    'session_id' => 'wa-' . $message['from'],
                    'media_id' => $message['media_id'] ?? null,
                    'media_extension' => $message['media_extension'] ?? 'bin',
                    'caption' => $message['caption'] ?? '',
                    'received_timestamp' => $message['timestamp'] ?? null,
                ];

                if (!$directTest) {
                    $receipt = $this->whatsAppService->queueIncomingMessage($incomingData);
                    Log::channel('whatsapp')->info('Mensaje recibido en el CRM', [
                        'message_id' => $receipt['message_id'],
                        'queued' => $receipt['queued'],
                        'webhook_ms' => (int) round((microtime(true) - $started) * 1000),
                        'meta_event_age_seconds' => isset($message['timestamp'])
                            ? max(0, now()->timestamp - $message['timestamp']) : null,
                    ]);
                    $results[] = [
                        'success' => true, 'queued' => $receipt['queued'],
                        'duplicate' => $receipt['duplicate'], 'message_id' => $receipt['message_id'],
                    ];
                    continue;
                }

                $mode = \App\Models\AgentProfile::mode();
                if ($mode !== 'legacy') {
                    $ingested = $this->whatsAppService->ingestIncomingMessage($incomingData);
                    $stored = Message::find($ingested['message_id']);
                    $draft = $stored && in_array($mode, ['supervised', 'semi_autonomous', 'autonomous'], true)
                        ? app(AgentService::class)->process($stored, 'supervised')
                        : null;
                    $results[] = ['success' => true, 'response' => $draft?->body, 'draft_id' => $draft?->id];
                    continue;
                }

                $result = $this->whatsAppService->processIncomingMessage($incomingData);
                Log::info('🤖 Respuesta generada', [
                    'intent' => $result['analysis']['intent'] ?? 'desconocido',
                    'response' => $result['response'] ?? 'sin respuesta',
                ]);

                // Enviar respuesta automática
                if ($result['success'] && !empty($result['response'])) {
                    try {
                        $this->whatsAppAPIService->sendTextMessage(
                            $message['from'],
                            $result['response']
                        );
                        Log::info('✅ Respuesta de texto enviada');
                    } catch (\Throwable $sendError) {
                        Log::error('No se pudo enviar la respuesta por WhatsApp, pero el webhook queda confirmado', [
                            'from' => $message['from'],
                            'error' => $sendError->getMessage(),
                        ]);
                    }
                }

                $results[] = $result;
            }

            return response()->json([
                'success' => true,
                'data' => $directTest ? ($results[0] ?? null) : $results,
            ]);

        } catch (\Exception $e) {
            Log::error('❌ Error en webhook: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Extraer mensajes del payload
     */
    private function extractMessages(array $payload)
    {
        $messages = [];

        try {
            if (isset($payload['from'], $payload['text'])) {
                return [[
                    'from' => $payload['from'],
                    'message_id' => $payload['message_id'] ?? null,
                    'text' => $payload['text'],
                    'type' => $payload['message_type'] ?? 'text',
                    'name' => $payload['name'] ?? null,
                    'media_id' => null,
                    'media_extension' => 'bin',
                    'caption' => '',
                ]];
            }

            if (!isset($payload['entry'])) {
                return $messages;
            }

            foreach ($payload['entry'] as $entry) {
                if (!isset($entry['changes'])) {
                    continue;
                }

                foreach ($entry['changes'] as $change) {
                    $value = $change['value'] ?? [];
                    $phoneId = (string) config('whatsapp.phone_number_id');
                    if ($phoneId !== '' && isset($value['metadata']['phone_number_id'])
                        && (string) $value['metadata']['phone_number_id'] !== $phoneId) {
                        continue;
                    }
                    
                    // Obtener mensajes
                    $messageList = $value['messages'] ?? [];
                    $contacts = $value['contacts'] ?? [];

                    foreach ($messageList as $message) {
                        $from = $message['from'] ?? null;
                        $messageId = $message['id'] ?? null;
                        $type = $message['type'] ?? 'text';
                        $text = '';

                        // Extraer texto según tipo
                        switch ($type) {
                            case 'text':
                                $text = $message['text']['body'] ?? '';
                                break;
                            case 'interactive':
                                $interactive = $message['interactive'] ?? [];
                                if (isset($interactive['button_reply'])) {
                                    $text = $interactive['button_reply']['id'] ?? $interactive['button_reply']['title'] ?? '';
                                } elseif (isset($interactive['list_reply'])) {
                                    $text = $interactive['list_reply']['id'] ?? $interactive['list_reply']['title'] ?? '';
                                }
                                break;
                            case 'button':
                                $text = $message['button']['text'] ?? '';
                                break;
                        }

                        $media = $message[$type] ?? [];
                        $mediaId = in_array($type, ['image', 'document', 'audio'], true) ? ($media['id'] ?? null) : null;
                        if ($type === 'audio' && \App\Models\AgentProfile::mode() === 'legacy' && config('crm.collections_enabled')) {
                            continue;
                        }
                        if ($mediaId && $text === '') {
                            $text = $media['caption'] ?? match ($type) {
                                'audio' => 'Nota de voz recibida',
                                'image' => 'Imagen recibida',
                                default => 'Documento recibido',
                            };
                        }

                        // Obtener nombre del contacto
                        $name = null;
                        foreach ($contacts as $contact) {
                            if ($contact['wa_id'] === $from) {
                                $name = $contact['profile']['name'] ?? null;
                                break;
                            }
                        }

                        if ($from && $messageId && ($text !== '' || $mediaId)) {
                            $messages[] = [
                                'from' => $from,
                                'message_id' => $messageId,
                                'text' => $text,
                                'type' => $type,
                                'name' => $name,
                                'media_id' => $mediaId,
                                'media_extension' => isset($message['image']) ? 'jpg' : (isset($message['document']) ? 'pdf' : 'bin'),
                                'caption' => $media['caption'] ?? '',
                                'timestamp' => isset($message['timestamp']) && ctype_digit((string) $message['timestamp'])
                                    ? min((int) $message['timestamp'], now()->timestamp) : now()->timestamp,
                            ];
                        }
                    }
                }
            }
        } catch (\Exception $e) {
            Log::error('Error extrayendo mensajes: ' . $e->getMessage());
        }

        return $messages;
    }

    private function processStatuses(array $statuses): void
    {
        $progress = ['queued' => 0, 'sending' => 0, 'uncertain' => 0, 'accepted' => 0,
            'sent' => 1, 'failed' => 2, 'delivered' => 3, 'read' => 4, 'played' => 5];
        foreach ($statuses as $status) {
            $messageId = $status['id'] ?? null;
            $state = $status['status'] ?? null;
            if (!$messageId || !in_array($state, ['sent', 'failed', 'delivered', 'read', 'played'], true)) {
                continue;
            }

            DB::transaction(function () use ($status, $messageId, $state, $progress): void {
                $message = Message::where('whatsapp_message_id', $messageId)->lockForUpdate()->first();
                $reference = $status['biz_opaque_callback_data'] ?? null;
                if (!$message && is_string($reference) && Str::isUuid($reference)) {
                    $message = Message::where('outbound_request_id', $reference)->whereNull('whatsapp_message_id')
                        ->lockForUpdate()->first();
                }
                if (!$message) {
                    return;
                }
                $metadata = $message->metadata ?? [];
                if ($progress[$state] < ($progress[$metadata['delivery_status'] ?? ''] ?? 0)) {
                    return;
                }
                $message->update([
                    'whatsapp_message_id' => $messageId,
                    'metadata' => array_replace($metadata, [
                        'delivery_status' => $state,
                        'delivery_timestamp' => $status['timestamp'] ?? null,
                        'delivery_errors' => $status['errors'] ?? null,
                    ]),
                ]);
            });
        }
    }

    /**
     * Enviar mensaje manual
     */
    public function sendMessage(Request $request)
    {
        $validated = $request->validate([
            'to' => 'required|string',
            'text' => 'nullable|string',
            'type' => 'nullable|string|in:text,menu,payment_menu,problems_menu',
        ]);

        $type = $validated['type'] ?? 'text';
        abort_if($type === 'payment_menu' && !config('crm.collections_enabled'), 403);
        try {
            $result = null;

            switch ($type) {
                case 'text':
                    $result = $this->whatsAppAPIService->sendTextMessage(
                        $validated['to'],
                        $validated['text'] ?? ''
                    );
                    break;
                case 'menu':
                    $result = $this->whatsAppAPIService->sendMainMenu($validated['to']);
                    break;
                case 'payment_menu':
                    $result = $this->whatsAppAPIService->sendPaymentMenu($validated['to']);
                    break;
                case 'problems_menu':
                    $result = $this->whatsAppAPIService->sendProblemsMenu($validated['to']);
                    break;
            }

            return response()->json([
                'success' => $result['success'] ?? false,
                'data' => $result,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Estado de la API
     */
    public function status()
    {
        $agentMode = \App\Models\AgentProfile::mode();
        $usingAgent = in_array($agentMode, ['supervised', 'semi_autonomous', 'autonomous'], true);
        $legacyProvider = env('AI_PROVIDER', 'groq');
        return response()->json([
            'success' => true,
            'data' => [
                'mode' => config('whatsapp.development_mode') ? 'development' : 'production',
                'api_url' => config('whatsapp.api_url'),
                'phone_number_id' => config('whatsapp.phone_number_id') ? 'configured' : 'not_configured',
                'access_token' => config('whatsapp.access_token') ? 'configured' : 'not_configured',
                'webhook_configured' => config('whatsapp.verify_token') ? true : false,
                'agent_mode' => $agentMode,
                'ia_enabled' => $agentMode === 'legacy'
                    ? filter_var(env('IA_ENABLED', false), FILTER_VALIDATE_BOOL)
                    : $usingAgent && AgentService::inferenceConfigured(),
                'ia_provider' => $usingAgent ? (filled(config('agent.inference_url')) ? 'fastapi' : 'groq') : $legacyProvider,
                'ia_model' => $usingAgent ? config('agent.text_model') : (
                    $legacyProvider === 'groq' ? env('GROQ_MODEL', 'llama-3.1-8b-instant') : env('OLLAMA_MODEL', 'qwen3:8b')
                ),
            ]
        ]);
    }

    public function quota(WhatsAppQuotaService $quota)
    {
        return response()->json([
            'success' => true,
            'data' => $quota->usage() + [
                'collections_enabled' => (bool) config('crm.collections_enabled'),
                'emergency_plan' => [
                    'block_auto_responses' => true,
                    'transfer_to_human' => true,
                    'recommended_actions' => [
                        'Responder manualmente solo casos urgentes desde WhatsApp Business App.',
                        'Pausar campañas, envios masivos y respuestas automaticas no criticas.',
                        'Priorizar llamadas telefonicas o atencion presencial hasta el reinicio mensual.',
                        'Revisar facturacion de Meta y aumentar presupuesto si se decide continuar por API.',
                    ],
                ],
            ],
        ]);
    }

    public function updateBusinessProfile(Request $request)
    {
        try {
            if ($request->file('photo') && !$request->file('photo')->isValid()) {
                return response()->json(['success' => false, 'error' => 'No se recibió la foto completa. Intenta con una imagen JPG o PNG menor a 5 MB.'], 422);
            }
            $data = $request->validate([
                'about' => 'nullable|string|max:139',
                'address' => 'nullable|string|max:256',
                'description' => 'nullable|string|max:512',
                'email' => 'nullable|email|max:128',
                'vertical' => 'nullable|string|in:UNDEFINED,OTHER,AUTO,BEAUTY,APPAREL,EDU,ENTERTAIN,EVENT_PLAN,FINANCE,GROCERY,GOVT,HOTEL,HEALTH,NONPROFIT,PROF_SERVICES,RETAIL,TRAVEL,RESTAURANT,NOT_A_BIZ',
                'website' => 'nullable|url|max:256',
                'photo' => 'nullable|file|image|mimes:jpg,jpeg,png|max:5120',
            ]);

            return response()->json($this->whatsAppAPIService->updateBusinessProfile($data, $request->file('photo')));
        } catch (\Throwable $exception) {
            Log::channel('whatsapp')->error('Business profile update failed', [
                'message' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'error' => $exception->getMessage(),
            ], 422);
        }
    }

    public function businessProfile()
    {
        try {
            return response()->json($this->whatsAppAPIService->getBusinessProfile());
        } catch (\Throwable $exception) {
            return response()->json([
                'success' => false,
                'error' => $exception->getMessage(),
            ], 502);
        }
    }
}
