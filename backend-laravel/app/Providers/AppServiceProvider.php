<?php

namespace App\Providers;

use App\Services\WhatsAppService;
use App\Services\MessageProcessor;
use App\Services\IntentAnalyzer;
use App\Services\ResponseGenerator;
use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Registrar servicios
        $this->app->singleton(MessageProcessor::class, function ($app) {
            return new MessageProcessor();
        });

        $this->app->singleton(IntentAnalyzer::class, function ($app) {
            return new IntentAnalyzer();
        });

        $this->app->singleton(ResponseGenerator::class, function ($app) {
            return new ResponseGenerator();
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $notify = static function (string $kind, string $tag): void {
            if (!\Illuminate\Support\Facades\DB::table('operator_push_devices')->exists()) return;
            \App\Jobs\NotifyOperators::dispatch($kind, $tag)
                ->onConnection(\App\Services\WhatsAppQueue::connection(true))
                ->onQueue(config('whatsapp.outbound_queue'))->afterCommit();
        };
        \App\Models\Message::created(static function ($message) use ($notify) {
            if ($message->sender === 'user' && !$message->internal && $message->conversation()->where('channel', 'whatsapp')->exists()) {
                $notify('message', 'message-'.$message->id);
            }
        });
        \App\Models\Conversation::updated(static function ($chat) use ($notify) {
            if ($chat->channel === 'whatsapp' && $chat->wasChanged('status') && $chat->status === 'transferred') {
                $notify('transfer', 'transfer-'.$chat->id);
            }
        });
        RateLimiter::for('crm-api', function (Request $request) {
            return Limit::perMinute((int) env('CRM_RATE_LIMIT_PER_MINUTE', 120))
                ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('whatsapp-webhook', function (Request $request) {
            return Limit::perMinute((int) env('WHATSAPP_WEBHOOK_RATE_LIMIT', 600))
                ->by((string) ($request->ip() ?: 'whatsapp'));
        });
    }
}
