<?php
namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Minishlink\WebPush\VAPID;

class OperatorPush
{
    public static function keys(): array
    {
        $table = DB::table('operator_push_keys');
        if (!$table->where('id', 1)->exists()) {
            $table->insertOrIgnore(['id' => 1, 'keys' => Crypt::encryptString(json_encode(VAPID::createVapidKeys(), JSON_THROW_ON_ERROR))]);
        }
        return json_decode(Crypt::decryptString($table->where('id', 1)->value('keys')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function register(Request $request)
    {
        abort_unless($request->user(), 403);
        $sub = $request->validate([
            'endpoint' => ['required','string','max:2048','regex:~^https://fcm\.googleapis\.com/(?:fcm/send|wp)/[A-Za-z0-9_:\-]+$~D'],
            'keys.p256dh' => ['required','regex:/^[A-Za-z0-9_-]{87}$/D'],
            'keys.auth' => ['required','regex:/^[A-Za-z0-9_-]{22}$/D'],
        ]);
        $token = DB::table('crm_access_tokens')->where('token_hash', hash('sha256', $request->bearerToken()))->firstOrFail();
        DB::table('operator_push_devices')->updateOrInsert(['id' => hash('sha256', $sub['endpoint'])], [
            'token_id' => $token->id, 'transport' => 'web', 'subscription' => Crypt::encryptString(json_encode($sub + ['contentEncoding' => 'aes128gcm'], JSON_THROW_ON_ERROR)),
        ]);
        \App\Jobs\NotifyOperators::dispatch('test', 'test-'.\Illuminate\Support\Str::uuid(), hash('sha256', $sub['endpoint']))
            ->onConnection(WhatsAppQueue::connection(true))->onQueue(config('whatsapp.outbound_queue'))->afterCommit();
        return response()->noContent();
    }

    public function registerAndroid(Request $request)
    {
        abort_unless($request->user(), 403);
        abort_unless(FirebaseOperatorPush::configured(), 503, 'Firebase no está configurado.');
        $data = $request->validate(['token' => ['required', 'string', 'max:4096', 'regex:/^[A-Za-z0-9_:\-.]+$/D'], 'test' => 'sometimes|boolean']);
        $session = DB::table('crm_access_tokens')->where('token_hash', hash('sha256', $request->bearerToken()))->firstOrFail();
        $deviceId = hash('sha256', 'android:'.$data['token']);
        DB::table('operator_push_devices')->updateOrInsert(['id' => $deviceId], [
            'token_id' => $session->id, 'transport' => 'android', 'subscription' => Crypt::encryptString($data['token']),
        ]);
        if ($data['test'] ?? false) {
            \App\Jobs\NotifyOperators::dispatch('test', 'test-'.\Illuminate\Support\Str::uuid(), $deviceId)
                ->onConnection(WhatsAppQueue::connection(true))->onQueue(config('whatsapp.outbound_queue'))->afterCommit();
        }
        return response()->noContent();
    }

    public function unregisterAndroid(Request $request)
    {
        abort_unless($request->user(), 403);
        $session = DB::table('crm_access_tokens')->where('token_hash', hash('sha256', $request->bearerToken()))->firstOrFail();
        $data = $request->validate(['token' => 'required|string|max:4096']);
        DB::table('operator_push_devices')->where('token_id', $session->id)->where('id', hash('sha256', 'android:'.$data['token']))->delete();
        return response()->noContent();
    }
}
