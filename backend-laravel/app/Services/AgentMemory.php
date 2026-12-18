<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Str;

class AgentMemory
{
    public function recover(Conversation $conversation, Message $message, int $limit): array
    {
        $history = Message::query()->whereHas('conversation', fn ($query) => $query
            ->where('client_id', $conversation->client_id)->where('channel', $conversation->channel))
            ->external()->whereIn('sender', ['user', 'bot', 'human'])->where('id', '<', $message->id);
        $recent = (clone $history)->latest('id')->limit($limit)->get()->reverse()->values();
        $previous = (clone $history)->where('sender', 'user')->whereNotNull('metadata')
            ->latest('id')->limit(60)->get()->filter(fn ($turn) => is_array(data_get($turn->metadata, 'agent_memory')));
        $summary = $previous->take(8)->map(fn ($turn) => [
            'date' => $turn->created_at->toDateString(),
            'intentions' => data_get($turn->metadata, 'agent_memory.intentions', []),
            'topic' => data_get($turn->metadata, 'agent_memory.topic'),
            'question' => data_get($turn->metadata, 'agent_memory.question'),
        ])->values()->all();
        // Retrieve relevant older turns without sending the whole customer archive to the model.
        $terms = $this->terms($message->text);
        $relevant = (clone $history)->where('sender', 'user')
            ->whereNotIn('id', $recent->pluck('id'))->latest('id')->limit(200)->get()
            ->map(fn ($turn) => ['turn' => $turn, 'score' => count(array_intersect($terms, $this->terms($turn->text)))])
            ->filter(fn ($entry) => $entry['score'] > 0)->sortByDesc('score')->take(3)
            ->map(fn ($entry) => ['date' => $entry['turn']->created_at->toDateString(), 'text' => Str::limit($entry['turn']->text, 350, '')])->values()->all();
        try {
            $semantic = app(AgentVectorMemory::class)->search($conversation, $message, $recent->pluck('id')->all());
            $relevant = array_slice(array_values(array_unique(array_merge($semantic, $relevant), SORT_REGULAR)), 0, 5);
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::warning('Memoria vectorial no disponible; se conserva el historial del CRM.');
        }

        return [
            'history' => $recent->map(fn ($turn) => [
                'role' => $turn->sender === 'user' ? 'usuario' : 'asistente',
                'text' => data_get($turn->metadata, 'transcript', $turn->text).' '.data_get($turn->metadata, 'image_description', ''),
            ])->all(),
            'summary' => $summary,
            'relevant' => $relevant,
            'cases' => $conversation->client->tickets()->whereHas('conversation', fn ($query) => $query->where('channel', $conversation->channel))->latest('id')->limit(8)->get(['category', 'status', 'created_at'])
                ->map(fn ($ticket) => ['category' => $ticket->category, 'status' => $ticket->status, 'date' => $ticket->created_at->toDateString()])->all(),
        ];
    }

    private function terms(string $text): array
    {
        $terms = preg_split('/[^a-z]+/', Str::lower(Str::ascii($text)), -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_unique(array_filter($terms, fn ($word) => strlen($word) >= 4
            && !in_array($word, ['quiero', 'necesito', 'tengo', 'puede', 'saber', 'como', 'para', 'hola'], true))));
    }

    public function extract(array $analysis): array
    {
        $allowed = ['search_knowledge', 'create_ticket', 'escalate_to_human', 'clarify', 'greet', 'follow_up'];
        $intentions = array_values(array_intersect($allowed, array_filter((array) ($analysis['intentions'] ?? []), 'is_string')));
        if (!$intentions && in_array($analysis['action'] ?? null, $allowed, true)) $intentions = [$analysis['action']];
        $tone = in_array($analysis['tone'] ?? '', ['neutral', 'concerned', 'frustrated', 'grateful'], true) ? $analysis['tone'] : 'neutral';
        $topic = is_string($analysis['category'] ?? null) ? Str::limit($analysis['category'], 40, '') : null;
        $question = in_array($analysis['question'] ?? '', ['location', 'account_owner', 'details', 'previous_case'], true) ? $analysis['question'] : null;
        return ['intentions' => $intentions, 'tone' => $tone, 'topic' => $topic, 'question' => $question];
    }
}
