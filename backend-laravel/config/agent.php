<?php

return [
    'mode' => env('WHATSAPP_AGENT_MODE', 'legacy'),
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
