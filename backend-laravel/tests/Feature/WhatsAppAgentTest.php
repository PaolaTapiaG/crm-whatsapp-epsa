<?php

namespace Tests\Feature;

use App\Models\AgentDraft;
use App\Models\Conversation;
use App\Models\KnowledgeArticle;
use App\Models\Message;
use App\Models\Ticket;
use App\Models\User;
use App\Services\CrmAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WhatsAppAgentTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK = '/api/v1/whatsapp/webhook';
    private const VOICE = '/api/v1/whatsapp/voice';
    private const BASE = 'https://crm.example.test';
    private const GRAPH = 'https://graph.facebook.com/v27.0';
    private const GROQ = 'https://api.groq.com/openai/v1';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'agent.mode' => 'supervised',
            'agent.groq_key' => 'mock-groq',
            'crm.auth_enabled' => true,
            'whatsapp.api_url' => self::GRAPH,
            'whatsapp.app_secret' => 'mock-meta',
            'whatsapp.phone_number_id' => '123',
            'whatsapp.access_token' => 'mock-graph-token',
            'whatsapp.development_mode' => false,
            'whatsapp.quota.emergency_mode' => 'monitor',
            'agent.voice' => [
                'url' => self::BASE . self::VOICE,
                'account_sid' => 'AC' . str_repeat('f', 32),
                'auth_token' => 'mock-twilio',
                'number' => '+59170000000',
            ],
        ]);
        Http::preventStrayRequests();
    }

    public function test_signed_text_is_drafted_then_approved_by_a_crm_operator(): void
    {
        KnowledgeArticle::create(['title' => 'Horario de oficina', 'answer' => 'Texto de atención aprobado.', 'published' => true]);
        Http::fake([
            self::GROQ . '/chat/completions' => $this->analysis(['action' => 'search_knowledge', 'query' => 'horarios oficina']),
            self::GRAPH . '/123/messages' => Http::response(['messages' => [['id' => 'wamid-approved']]]),
        ]);

        $this->incoming('incoming-1', ['text' => ['body' => 'a q ora atiendn?']])->assertOk();
        $this->incoming('incoming-1', ['text' => ['body' => 'a q ora atiendn?']])->assertOk();
        $draft = AgentDraft::sole();
        $this->assertSame('Texto de atención aprobado.', $draft->body);
        $this->assertSame('pending', $draft->status);
        Http::assertSentCount(1);

        $this->getJson('/api/v1/drafts')->assertUnauthorized();
        $user = User::factory()->create(['role' => 'secretary', 'active' => true]);
        $this->withToken(app(CrmAuth::class)->issueToken($user));
        $this->getJson('/api/v1/drafts?conversation_id=' . $draft->conversation_id)
            ->assertOk()->assertJsonPath('data.0.id', $draft->id);
        $this->postJson("/api/v1/drafts/{$draft->id}/approve", ['text' => 'Texto revisado.'])->assertOk();
        $this->postJson("/api/v1/drafts/{$draft->id}/approve", ['text' => 'Texto revisado.'])->assertOk();
        Http::assertSentCount(2);
        $this->assertDatabaseHas('messages', ['whatsapp_message_id' => 'wamid-approved', 'text' => 'Texto revisado.', 'sender_id' => $user->id]);
    }

    public function test_autonomous_handoff_uses_only_published_knowledge_and_creates_one_ticket(): void
    {
        config(['agent.mode' => 'autonomous']);
        KnowledgeArticle::create(['title' => 'Horario de oficina', 'answer' => 'Solo borrador.', 'published' => false]);
        Http::fake([
            self::GROQ . '/chat/completions' => $this->analysis(['action' => 'search_knowledge', 'query' => 'horarios oficina']),
            self::GRAPH . '/123/messages' => Http::response(['messages' => [['id' => 'wamid-automatic']]]),
        ]);

        $this->incoming('incoming-1', ['text' => ['body' => 'Cuándo atienden']])->assertOk();
        $this->incoming('incoming-1', ['text' => ['body' => 'Cuándo atienden']])->assertOk();
        $this->incoming('incoming-2', ['text' => ['body' => 'Hola de nuevo']])->assertOk();

        $this->assertSame('escalate_to_human', AgentDraft::sole()->action);
        $this->assertSame('sent', AgentDraft::sole()->status);
        $this->assertSame('transferred', Conversation::sole()->status);
        $this->assertSame('open', Ticket::sole()->status);
        Http::assertSentCount(2);
    }

    public function test_audio_and_image_are_ingested_and_analyzed_as_distinct_messages(): void
    {
        Http::fake([
            self::GRAPH . '/501?phone_number_id=123' => Http::response(['url' => 'https://lookaside.fbsbx.com/audio', 'mime_type' => 'audio/ogg; codecs=opus']),
            self::GRAPH . '/502?phone_number_id=123' => Http::response(['url' => 'https://lookaside.fbsbx.com/photo', 'mime_type' => 'image/jpeg']),
            'https://lookaside.fbsbx.com/*' => Http::response('fake-media'),
            self::GROQ . '/audio/transcriptions' => Http::response(['text' => 'Quería saber la tarifa']),
            self::GROQ . '/chat/completions' => Http::sequence()
                ->push($this->completion(['action' => 'clarify']))
                ->push($this->completion(['action' => 'create_ticket', 'category' => 'fuga', 'image_description' => 'Agua alrededor de la tubería.'])),
        ]);
        $this->incoming('audio-1', ['type' => 'audio', 'audio' => ['id' => '501']])->assertOk();
        $this->incoming('photo-1', ['type' => 'image', 'image' => ['id' => '502']], '59170000002')->assertOk();

        $audio = Message::where('whatsapp_message_id', 'audio-1')->firstOrFail();
        $photo = Message::where('whatsapp_message_id', 'photo-1')->firstOrFail();
        $this->assertSame('Quería saber la tarifa', $audio->metadata['transcript']);
        $this->assertSame('image', $photo->metadata['media_type']);
        $this->assertSame('Agua alrededor de la tubería.', $photo->metadata['image_description']);
        $this->assertSame('fuga', Ticket::sole()->category);
        Http::assertSent(fn ($request) => data_get($request->data(), 'messages.1.content.1.image_url.url') === 'data:image/jpeg;base64,' . base64_encode('fake-media'));
    }

    public function test_delayed_and_ambiguous_deliveries_do_not_send_again(): void
    {
        config(['agent.mode' => 'autonomous']);
        Http::fake([
            self::GROQ . '/chat/completions' => $this->analysis(['action' => 'greet']),
            self::GRAPH . '/123/messages' => Http::response([], 503),
        ]);
        $this->incoming('old', ['text' => ['body' => 'Buenas'], 'timestamp' => (string) now()->subHours(25)->timestamp])->assertOk();
        $this->incoming('new', ['text' => ['body' => 'Buenas']])->assertOk();
        $this->incoming('new', ['text' => ['body' => 'Buenas']])->assertOk();
        $this->assertSame(['discarded', 'uncertain'], AgentDraft::orderBy('id')->pluck('status')->all());
        Http::assertSentCount(3);
    }

    public function test_configured_fastapi_receives_only_the_prepared_inference_request(): void
    {
        config(['agent.inference_url' => 'https://ia.example.test', 'agent.inference_token' => 'internal-test']);
        Http::fake(['https://ia.example.test/chat/completions' => $this->analysis(['action' => 'greet'])]);
        $this->incoming('fastapi-1', ['text' => ['body' => 'Buenas, mi contacto es 59170000001']])->assertOk();
        $this->assertDatabaseCount('agent_drafts', 1);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer internal-test')
            && str_contains($request['messages'][1]['content'], '[dato omitido]')
            && !str_contains($request['messages'][1]['content'], '59170000001'));
    }

    public function test_invalid_signature_and_disabled_mode_never_call_a_provider(): void
    {
        $this->call('POST', self::WEBHOOK, [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertForbidden();
        config(['agent.mode' => 'off']);
        $this->incoming('off-1', ['text' => ['body' => 'Buenas']])->assertOk();
        $this->assertSame('Buenas', Message::sole()->text);
        $this->assertDatabaseCount('agent_drafts', 0);
        Http::assertNothingSent();
    }

    public function test_twilio_call_collects_a_report_once_and_rejects_unsigned_requests(): void
    {
        $this->call('POST', self::VOICE, [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'CallSid=invalid')->assertForbidden();
        $this->voice()->assertOk()->assertSee('<Gather', false);
        $this->voice(1, 'Hay una fuga por mi calle')->assertOk()->assertSee('<Hangup', false);
        $this->voice(1, 'Hay una fuga por mi calle')->assertOk()->assertSee('<Hangup', false);
        $this->assertSame('phone', Conversation::sole()->channel);
        $this->assertSame('Hay una fuga por mi calle', Ticket::sole()->description);
        $this->assertSame('whatsapp_voice', Ticket::sole()->metadata['source']);
        Http::assertNothingSent();
    }

    public function test_autonomous_voice_reads_the_approved_answer_and_accepts_a_follow_up(): void
    {
        config(['agent.mode' => 'autonomous']);
        KnowledgeArticle::create(['title' => 'Horario de oficina', 'answer' => 'Dato oficial de prueba.', 'published' => true]);
        Http::fake([
            self::GROQ . '/chat/completions' => $this->analysis(['action' => 'search_knowledge', 'query' => 'horarios oficina']),
        ]);

        $this->voice()->assertOk();
        $this->voice(1, '¿A qué hora atienden?')->assertOk()->assertSee('Dato oficial de prueba.', false);
        $this->voice(2, '¿Y cuál es el horario?')->assertOk()->assertSee(self::BASE . self::VOICE . '/3', false);
        $this->voice(3)->assertOk()->assertSee('<Hangup', false);

        $this->assertSame('finished', Conversation::sole()->status);
        $this->assertDatabaseCount('tickets', 0);
        Http::assertSentCount(2);
    }

    private function incoming(string $id, array $message, string $from = '59170000001'): TestResponse
    {
        $body = json_encode(['entry' => [['changes' => [['field' => 'messages', 'value' => [
            'metadata' => ['phone_number_id' => '123'],
            'messages' => [$message + ['id' => $id, 'from' => $from, 'type' => 'text', 'timestamp' => (string) now()->timestamp]],
        ]]]]]], JSON_THROW_ON_ERROR);

        $receipt = $this->call('POST', self::WEBHOOK, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 'mock-meta'),
        ], $body);
        if ($receipt->json('data.0.queued')) {
            $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'whatsapp', '--once' => true, '--sleep' => 0])->assertSuccessful();
        }
        return $receipt;
    }

    private function voice(int $turn = 0, ?string $speech = null): TestResponse
    {
        $path = self::VOICE . ($turn ? '/' . $turn : '');
        $form = [
            'AccountSid' => 'AC' . str_repeat('f', 32),
            'CallSid' => 'CA' . str_repeat('a', 32),
            'From' => 'whatsapp:+59170000001',
            'To' => 'whatsapp:+59170000000',
        ];
        if ($speech !== null) {
            $form['SpeechResult'] = $speech;
        }
        ksort($form, SORT_STRING);
        $signature = self::BASE . $path;
        foreach ($form as $key => $value) {
            $signature .= $key . $value;
        }

        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_X_TWILIO_SIGNATURE' => base64_encode(hash_hmac('sha1', $signature, 'mock-twilio', true)),
        ], http_build_query($form));
    }

    private function completion(array $analysis): array
    {
        return ['choices' => [['message' => ['content' => json_encode($analysis, JSON_THROW_ON_ERROR)]]]];
    }

    private function analysis(array $analysis): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response($this->completion($analysis));
    }
}
