<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\AgentService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WhatsAppVoiceController extends Controller
{
    private const GREETING = 'Hola, soy el asistente de la E P S A El Portillo. Tu consulta se transcribirá para poder atenderla. ¿En qué puedo ayudarte?';
    private const GOODBYE = 'Gracias por comunicarte con la E P S A El Portillo.';

    public function __invoke(Request $request, AgentService $agent, int $turn = 0): Response
    {
        $config = config('agent.voice');
        $url = rtrim((string) $config['url'], '/');
        $mode = \App\Models\AgentProfile::mode();
        abort_unless(in_array($mode, ['supervised', 'semi_autonomous', 'autonomous'], true)
            && str_starts_with($url, 'https://') && filled($config['account_sid'])
            && filled($config['auth_token']) && filled($config['number']), 404);
        $form = $this->verifiedForm($request, $url . ($turn ? '/' . $turn : ''), $config['auth_token']);
        $callSid = $form['CallSid'] ?? '';
        $from = $this->number($form['From'] ?? '');
        $businessNumber = $this->number($config['number']);
        abort_unless(hash_equals($config['account_sid'], $form['AccountSid'] ?? '')
            && preg_match('/^CA[a-f0-9]{32}$/i', $callSid)
            && $from !== null && $businessNumber !== null && $this->number($form['To'] ?? '') === $businessNumber, 403);

        if ($turn === 0) {
            $client = Client::firstOrCreate(['whatsapp_number' => $from], ['status' => 'active', 'language' => 'es']);
            Conversation::firstOrCreate(['session_id' => 'wa-voice-' . $callSid], [
                'client_id' => $client->id,
                'status' => 'active',
                'channel' => 'phone',
                'priority' => 'normal',
                'metadata' => ['source' => 'phone', 'source_reference' => $callSid, 'contact_method' => 'phone', 'provider' => 'twilio_whatsapp'],
                'started_at' => now(),
            ]);

            return $this->twiml(self::GREETING, $url . '/1');
        }

        $conversation = Conversation::where('session_id', 'wa-voice-' . $callSid)
            ->whereHas('client', fn ($query) => $query->where('whatsapp_number', $from))->firstOrFail();
        $turnId = 'voice-' . $callSid . '-' . $turn;
        $stored = $this->storedTurn($conversation, $turnId);
        if ($stored) {
            return $this->turnResponse($stored, $url, $turn);
        }
        if ($turn > 1) {
            $last = $this->storedTurn($conversation, 'voice-' . $callSid . '-' . ($turn - 1));
            abort_unless($last && data_get($last->metadata, 'voice_continue'), 409);
        }

        $speech = Str::limit(trim($form['SpeechResult'] ?? ''), 1200, '');
        $decision = ['action' => 'clarify', 'body' => 'No pude escuchar tu consulta. Por favor, repítela.'];
        if ($speech !== '') {
            if ($mode !== 'autonomous' || $agent->isHumanOwned($conversation)) {
                $decision = $agent->handoff('voice_human_review');
            } else {
                try {
                    $history = $conversation->messages()->oldest('id')->get()->flatMap(fn (Message $message) => [
                        ['role' => 'usuario', 'text' => $message->text],
                        ['role' => 'asistente', 'text' => data_get($message->metadata, 'voice_reply', '')],
                    ])->all();
                    $decision = $agent->answer($speech, $history, timeout: 5);
                } catch (\Throwable) {
                    $decision = $agent->handoff('provider_unavailable');
                }
            }
        }

        $message = DB::transaction(function () use ($agent, $conversation, $turn, $turnId, $speech, $decision): Message {
            $locked = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $stored = $this->storedTurn($locked, $turnId);
            if ($stored) {
                return $stored;
            }
            $keepListening = $turn < 3 && !in_array($decision['action'], ['create_ticket', 'escalate_to_human'], true);
            $reply = $turn === 3 && $speech === ''
                ? 'No pude escuchar tu consulta. Puedes escribirnos por WhatsApp.'
                : $decision['body'];
            $message = $locked->messages()->create([
                'sender' => 'user',
                'whatsapp_message_id' => $turnId,
                'text' => $speech ?: 'Turno sin voz reconocida',
                'metadata' => ['kind' => 'whatsapp_call', 'voice_reply' => $reply, 'voice_continue' => $keepListening],
            ]);
            $agent->registerCase($locked, $message, $decision, $speech);
            if (!$keepListening) {
                $locked->update(['ended_at' => now()] + ($locked->status === 'transferred' ? [] : ['status' => 'finished']));
            }

            return $message;
        });

        return $this->turnResponse($message, $url, $turn);
    }

    private function verifiedForm(Request $request, string $url, string $token): array
    {
        abort_unless($request->getContentTypeFormat() === 'form' && !$request->getQueryString()
            && strlen($request->getContent()) <= 16384, 403);
        $form = [];
        foreach (explode('&', $request->getContent()) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $key = urldecode($key);
            abort_unless(ctype_alnum($key) && !array_key_exists($key, $form), 403);
            $form[$key] = urldecode($value);
        }
        ksort($form, SORT_STRING);
        $signed = $url;
        foreach ($form as $key => $value) {
            $signed .= $key . $value;
        }
        $expected = base64_encode(hash_hmac('sha1', $signed, $token, true));
        abort_unless(hash_equals($expected, (string) $request->header('X-Twilio-Signature')), 403);

        return $form;
    }

    private function number(string $value): ?string
    {
        return preg_match('/^(?:whatsapp:)?\+?(\d{7,15})$/i', $value, $match) ? $match[1] : null;
    }

    private function storedTurn(Conversation $conversation, string $turnId): ?Message
    {
        return $conversation->messages()->withTrashed()->where('whatsapp_message_id', $turnId)->first();
    }

    private function turnResponse(Message $message, string $url, int $turn): Response
    {
        return $this->twiml(
            $message->metadata['voice_reply'],
            $message->metadata['voice_continue'] ? $url . '/' . ($turn + 1) : null,
        );
    }

    private function twiml(string $text, ?string $next = null): Response
    {
        $xml = new \DOMDocument('1.0', 'UTF-8');
        $response = $xml->appendChild($xml->createElement('Response'));
        if ($next) {
            $gather = $response->appendChild($xml->createElement('Gather'));
            foreach (['action' => $next, 'method' => 'POST', 'input' => 'speech', 'language' => 'es-US',
                'timeout' => '6', 'speechTimeout' => 'auto', 'actionOnEmptyResult' => 'true'] as $key => $value) {
                $gather->setAttribute($key, $value);
            }
            $this->say($xml, $gather, $text);
        } else {
            $this->say($xml, $response, $text . ' ' . self::GOODBYE);
            $response->appendChild($xml->createElement('Hangup'));
        }

        return response($xml->saveXML(), 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    private function say(\DOMDocument $xml, \DOMElement $parent, string $text): void
    {
        $say = $parent->appendChild($xml->createElement('Say'));
        $say->setAttribute('language', 'es-US');
        $say->appendChild($xml->createTextNode($text));
    }
}
