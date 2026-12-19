<?php

$cloudflareAccount = env('CLOUDFLARE_ACCOUNT_ID');
$cloudflareToken = env('CLOUDFLARE_AI_TOKEN');
$cloudflareEndpoint = is_string($cloudflareAccount) && preg_match('/^[a-f0-9]{32}$/iD', $cloudflareAccount) && filled($cloudflareToken)
    ? 'https://api.cloudflare.com/client/v4/accounts/'.$cloudflareAccount.'/ai/v1'
    : null;
$cloudflareModel = $cloudflareEndpoint ? '@cf/qwen/qwen3-embedding-0.6b' : null;

return [
    'mode' => env('WHATSAPP_AGENT_MODE', 'legacy'),
    'natural_replies' => (bool) env('AGENT_NATURAL_REPLIES', false),
    'group_seconds' => (int) env('AGENT_GROUP_SECONDS', 3),
    'embedding_url' => env('AGENT_EMBEDDING_URL') ?: $cloudflareEndpoint,
    'embedding_token' => env('AGENT_EMBEDDING_URL') ? env('AGENT_EMBEDDING_TOKEN') : $cloudflareToken,
    'embedding_model' => env('AGENT_EMBEDDING_MODEL') ?: $cloudflareModel,
    'memory_embedding_url' => env('AGENT_MEMORY_EMBEDDING_URL') ?: $cloudflareEndpoint,
    'memory_embedding_token' => env('AGENT_MEMORY_EMBEDDING_URL') ? env('AGENT_MEMORY_EMBEDDING_TOKEN') : $cloudflareToken,
    'memory_embedding_model' => env('AGENT_MEMORY_EMBEDDING_MODEL') ?: $cloudflareModel,
    'memory_retention_days' => (int) env('AGENT_MEMORY_RETENTION_DAYS', 90),
    'inference_url' => env('AGENT_AI_URL'),
    'inference_token' => env('AGENT_AI_TOKEN'),
    'groq_key' => env('GROQ_API_KEY'),
    'text_model' => env('GROQ_AGENT_MODEL', 'openai/gpt-oss-20b'),
    'vision_model' => env('GROQ_VISION_MODEL', 'qwen/qwen3.8-27b'),
    'audio_model' => env('GROQ_AUDIO_MODEL', 'whisper-large-v3-turbo'),
    'voice' => [
        'url' => env('TWILIO_WHATSAPP_VOICE_URL'),
        'account_sid' => env('TWILIO_ACCOUNT_SID'),
        'auth_token' => env('TWILIO_AUTH_TOKEN'),
        'number' => env('TWILIO_WHATSAPP_VOICE_NUMBER'),
    ],
];
