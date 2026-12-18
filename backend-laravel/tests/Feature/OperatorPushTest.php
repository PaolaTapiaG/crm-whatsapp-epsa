<?php

namespace Tests\Feature;

use App\Jobs\NotifyOperators;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\CrmAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OperatorPushTest extends TestCase
{
    use RefreshDatabase;

    public function test_device_receives_message_and_transfer_jobs_until_logout(): void
    {
        config(['crm.auth_enabled' => true]);
        Queue::fake();
        $token = app(CrmAuth::class)->issueToken(User::factory()->create(['active' => true]));
        $this->withToken($token);
        $key = $this->getJson('/api/v1/operator/push/key')->assertOk()->json('key');
        $this->assertSame(87, strlen($key));
        $this->postJson('/api/v1/operator/push', [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/test-device',
            'keys' => ['auth' => str_repeat('A', 22), 'p256dh' => $key],
        ])->assertNoContent();
        Queue::assertPushed(NotifyOperators::class, fn ($job) =>
            $job->kind === 'test' && $job->deviceId === hash('sha256', 'https://fcm.googleapis.com/fcm/send/test-device'));
        $chat = Conversation::factory()->create(['status' => 'active', 'channel' => 'whatsapp']);
        Message::create(['conversation_id' => $chat->id, 'sender' => 'user', 'text' => 'Hola']);
        $chat->update(['status' => 'transferred']);
        Queue::assertPushed(NotifyOperators::class, fn ($job) => $job->kind === 'message');
        Queue::assertPushed(NotifyOperators::class, fn ($job) => $job->kind === 'transfer');
        app(CrmAuth::class)->revokeToken($token);
        $this->assertDatabaseCount('operator_push_devices', 0);
    }
}
