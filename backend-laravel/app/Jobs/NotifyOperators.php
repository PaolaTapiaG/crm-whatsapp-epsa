<?php
namespace App\Jobs;

use App\Services\OperatorPush;
use App\Services\FirebaseOperatorPush;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class NotifyOperators implements ShouldQueue
{
    use Queueable;
    public function __construct(public string $kind, public string $eventId, public ?string $deviceId = null) {}
    public function handle(): void
    {
        $devices = DB::table('operator_push_devices as d')->join('crm_access_tokens as t','t.id','=','d.token_id')
            ->join('users as u','u.id','=','t.user_id')->where('u.active',true)->where('t.expires_at','>',now())
            ->when($this->deviceId, fn ($query) => $query->where('d.id', $this->deviceId))
            ->select('d.*')->get();
        if ($devices->isEmpty()) return;
        $client = null;
        foreach ($devices as $device) {
            try {
                if ($device->transport === 'android') {
                    if (FirebaseOperatorPush::configured() && !app(FirebaseOperatorPush::class)->send(Crypt::decryptString($device->subscription), $this->kind, $this->eventId)) {
                        DB::table('operator_push_devices')->where('id', $device->id)->where('token_id', $device->token_id)->delete();
                    }
                    continue;
                }
                $client ??= new WebPush(['VAPID' => OperatorPush::keys() + ['subject' => config('app.url')]], [], 8);
                $sub = Subscription::create(json_decode(Crypt::decryptString($device->subscription), true));
                $result = $client->sendOneNotification($sub, json_encode(['kind' => $this->kind,'tag' => $this->eventId]), ['TTL' => 300,'urgency' => 'high']);
                if ($result->isSubscriptionExpired()) {
                    DB::table('operator_push_devices')->where('id', $device->id)->delete();
                } elseif (!$result->isSuccess()) {
                    \Illuminate\Support\Facades\Log::warning('El proveedor push no aceptó un aviso de EPSA.');
                }
            } catch (\Throwable $exception) {
                \Illuminate\Support\Facades\Log::warning('No se pudo enviar un aviso push de EPSA.', ['error_type' => get_class($exception)]);
            }
        }
    }
}
