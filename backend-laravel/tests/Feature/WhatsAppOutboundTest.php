<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\CrmAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class WhatsAppOutboundTest extends TestCase
{
    use RefreshDatabase;

    private const SEND = '/api/v1/operator/send-message';
    private const GRAPH = 'https://graph.facebook.com/v27.0/987/messages';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'crm.auth_enabled' => true,
            'whatsapp.outbound_connection' => 'database',
            'whatsapp.outbound_queue' => 'whatsapp-outbound',
            'whatsapp.api_url' => 'https://graph.facebook.com/v27.0',
            'whatsapp.access_token' => 'mock-whatsapp',
            'whatsapp.phone_number_id' => '987',
            'whatsapp.app_secret' => 'mock-webhook',
            'whatsapp.quota.emergency_mode' => 'monitor',
        ]);
        Http::preventStrayRequests();
        $user = User::factory()->create(['role' => 'secretary', 'active' => true]);
        $this->withToken(app(CrmAuth::class)->issueToken($user));
    }

    public function test_operator_gets_a_queue_receipt_before_meta_and_retries_use_the_same_message(): void
    {
        Http::fake([self::GRAPH => Http::response(['messages' => [['id' => 'wamid-async']]])]);
        $chat = Conversation::factory()->create(['channel' => 'whatsapp']);
        $id = (string) Str::uuid();
        $payload = ['conversation_id' => $chat->id, 'text' => 'Respuesta de prueba', 'request_id' => $id];
        $row = $this->postJson(self::SEND, $payload)->assertAccepted()
            ->assertJsonPath('data.metadata.delivery_status', 'queued')->json('data.id');
        $this->postJson(self::SEND, $payload)->assertAccepted()->assertJsonPath('data.id', $row);
        $this->postJson(self::SEND, array_replace($payload, ['to' => '59122222222']))->assertUnprocessable();
        $this->assertDatabaseCount('jobs', 1);
        Http::assertNothingSent();

        $this->runWorker();
        $this->runWorker();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['biz_opaque_callback_data'] === $id);
        $message = Message::findOrFail($row);
        $this->assertSame('accepted', $message->metadata['delivery_status']);
        $this->assertSame('wamid-async', $message->whatsapp_message_id);
        $this->assertDatabaseCount('jobs', 0);

        $url = "/api/v1/operator/conversation/{$chat->id}/messages";
        $etag = $this->getJson($url)->assertOk()->headers->get('etag');
        $this->getJson($url, ['If-None-Match' => $etag])->assertStatus(304);
        $this->statusWebhook('read', $id);
        $this->statusWebhook('sent', $id);
        $this->getJson($url, ['If-None-Match' => $etag])->assertOk()->assertJsonPath('data.0.metadata.delivery_status', 'read');
    }

    public function test_ambiguous_provider_response_is_not_resent_by_clicking_again(): void
    {
        Http::fake([self::GRAPH => Http::response([], 503)]);
        $chat = Conversation::factory()->create(['channel' => 'whatsapp']);
        $payload = ['conversation_id' => $chat->id, 'text' => 'Respuesta sin confirmar', 'request_id' => (string) Str::uuid()];
        $this->postJson(self::SEND, $payload)->assertAccepted();
        $this->runWorker();
        $this->postJson(self::SEND, $payload)->assertAccepted()->assertJsonPath('data.metadata.delivery_status', 'uncertain');
        $this->assertDatabaseCount('jobs', 0);
        Http::assertSentCount(1);
    }

    public function test_pilot_keeps_collection_actions_outside_the_crm(): void
    {
        $chat = Conversation::factory()->create(['channel' => 'whatsapp']);
        foreach (['qr', 'invoice'] as $action) {
            $this->postJson("/api/v1/operator/conversation/{$chat->id}/$action")->assertForbidden();
        }
        $this->getJson('/api/v1/whatsapp/quota')->assertOk()->assertJsonPath('data.collections_enabled', false);
        Http::assertNothingSent();
    }

    private function runWorker(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'whatsapp-outbound', '--once' => true, '--sleep' => 0])
            ->assertSuccessful();
    }

    private function statusWebhook(string $state, string $reference): void
    {
        $status = ['id' => 'wamid-async', 'status' => $state, 'biz_opaque_callback_data' => $reference,
            'timestamp' => (string) now()->timestamp];
        $body = json_encode(['entry' => [['changes' => [
            ['value' => ['metadata' => ['phone_number_id' => '654'], 'statuses' => [array_replace($status, ['status' => 'failed'])]]],
            ['value' => ['metadata' => ['phone_number_id' => '987'], 'statuses' => [$status]]],
        ]]]], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 'mock-webhook'),
        ], $body)->assertOk();
    }
}
