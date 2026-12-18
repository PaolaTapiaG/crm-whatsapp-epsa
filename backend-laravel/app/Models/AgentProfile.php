<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgentProfile extends Model
{
    protected $fillable = ['configuration', 'created_by'];
    protected $casts = ['configuration' => 'array'];

    public static function current(): array
    {
        return array_replace([
            'mode' => config('agent.mode'),
            'name' => 'Asistente EPSA',
            'personality' => 'Habla en español boliviano con calidez, claridad y respeto.',
            'tone' => 'amable y profesional',
            'formality' => 'neutral',
            'institutional_rules' => '',
            'handoff_rules' => '',
            'after_hours_message' => '',
            'history_limit' => 12,
            'temperature' => 0,
            'max_tokens' => 800,
        ], self::latest('id')->first()?->configuration ?? []);
    }

    public static function mode(): string
    {
        return self::current()['mode'];
    }
}
