<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class FirebaseOperatorPush
{
    public static function configured(): bool
    {
        return filled(config('services.firebase.project_id')) && filled(config('services.firebase.credentials'));
    }

    public function send(string $token, string $kind, string $eventId): bool
    {
        $title = match ($kind) {
            'transfer' => 'Se necesita un operador',
            'test' => 'Prueba de notificaciones EPSA',
            default => 'Nuevo mensaje en EPSA CRM',
        };
        $body = match ($kind) {
            'transfer' => 'La IA ha derivado una conversación. Abre el CRM para atenderla.',
            'test' => 'Las alertas de EPSA CRM están activadas.',
            default => 'Abre el CRM para leer el mensaje.',
        };
        $response = Http::withToken($this->accessToken())->connectTimeout(3)->timeout(8)
            ->post('https://fcm.googleapis.com/v1/projects/'.config('services.firebase.project_id').'/messages:send', [
                'message' => [
                    'token' => $token,
                    'notification' => ['title' => $title, 'body' => $body],
                    'data' => ['kind' => $kind, 'event_id' => $eventId],
                    'android' => [
                        'priority' => 'HIGH', 'ttl' => '300s', 'restricted_package_name' => 'bo.epsa.operador',
                        'notification' => ['channel_id' => 'epsa-operator-push', 'sound' => 'default', 'tag' => $eventId, 'visibility' => 'PUBLIC'],
                    ],
                ],
            ]);
        if ($response->status() === 404 && collect($response->json('error.details', []))->contains(fn ($detail) => ($detail['errorCode'] ?? null) === 'UNREGISTERED')) {
            return false;
        }
        $response->throw();
        return true;
    }

    private function accessToken(): string
    {
        $credentials = json_decode(base64_decode((string) config('services.firebase.credentials'), true) ?: '', true, flags: JSON_THROW_ON_ERROR);
        if (($credentials['project_id'] ?? null) !== config('services.firebase.project_id')) {
            throw new \RuntimeException('Firebase project mismatch.');
        }
        return Cache::remember('epsa-fcm-oauth:'.hash('sha256', $credentials['client_email']), 3200, function () use ($credentials) {
            $encode = static fn (string $value) => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
            $header = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
            $now = time();
            $claims = $encode(json_encode([
                'iss' => $credentials['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
            ], JSON_THROW_ON_ERROR));
            if (!openssl_sign($header.'.'.$claims, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new \RuntimeException('Could not sign Firebase credentials.');
            }
            $response = Http::asForm()->connectTimeout(3)->timeout(8)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $header.'.'.$claims.'.'.$encode($signature),
            ])->throw();
            $token = $response->json('access_token');
            if (!is_string($token) || $token === '') throw new \RuntimeException('Missing Firebase access token.');
            return $token;
        });
    }
}
