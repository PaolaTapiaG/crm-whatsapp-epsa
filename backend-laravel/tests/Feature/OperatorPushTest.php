<?php

namespace Tests\Feature;

use App\Jobs\NotifyOperators;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\CrmAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use App\Services\FirebaseOperatorPush;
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

    public function test_native_device_is_registered_encrypted_and_only_targeted_test_is_queued(): void
    {
        config(['crm.auth_enabled' => true, 'services.firebase.project_id' => 'epsa-test', 'services.firebase.credentials' => 'configured']);
        Queue::fake();
        $this->postJson('/api/v1/operator/push/android', ['token' => 'device:test'])->assertUnauthorized();
        $token = app(CrmAuth::class)->issueToken(User::factory()->create(['active' => true]));
        $this->withToken($token)->postJson('/api/v1/operator/push/android', ['token' => 'device:test', 'test' => true])->assertNoContent();
        $device = DB::table('operator_push_devices')->first();
        $this->assertSame('android', $device->transport);
        $this->assertSame('device:test', Crypt::decryptString($device->subscription));
        Queue::assertPushed(NotifyOperators::class, fn ($job) => $job->kind === 'test' && $job->deviceId === $device->id);
        $this->postJson('/api/v1/operator/push/android', ['token' => 'device:test'])->assertNoContent();
        Queue::assertPushed(NotifyOperators::class, 1);
        $another = app(CrmAuth::class)->issueToken(User::factory()->create(['active' => true]));
        $this->withToken($another)->deleteJson('/api/v1/operator/push/android', ['token' => 'device:test'])->assertNoContent();
        $this->assertDatabaseCount('operator_push_devices', 1);
        $this->withToken($token)->deleteJson('/api/v1/operator/push/android', ['token' => 'device:test'])->assertNoContent();
        $this->assertDatabaseCount('operator_push_devices', 0);
    }

    public function test_firebase_sends_high_priority_audible_alert_without_customer_data(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $privateKey);
        config(['services.firebase.project_id' => 'epsa-test', 'services.firebase.credentials' => base64_encode(json_encode([
            'project_id' => 'epsa-test', 'client_email' => 'test@example.invalid', 'private_key' => $privateKey,
        ]))]);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'test-access']),
            'https://fcm.googleapis.com/v1/projects/epsa-test/messages:send' => Http::response(['name' => 'test-message']),
        ]);
        $this->assertTrue(app(FirebaseOperatorPush::class)->send('device:test', 'transfer', 'transfer-7'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'messages:send')
            && $request->hasHeader('Authorization', 'Bearer test-access')
            && $request['message']['android']['priority'] === 'HIGH'
            && $request['message']['android']['notification']['sound'] === 'default'
            && $request['message']['android']['notification']['channel_id'] === 'epsa-operator-push'
            && $request['message']['notification']['title'] === 'Se necesita un operador');
    }
}
