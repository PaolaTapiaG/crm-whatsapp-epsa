<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AgentVectorMemory
{
    public function enabled(): bool
    {
        return filled(config('agent.memory_embedding_url')) && filled(config('agent.memory_embedding_model'));
    }

    private function text(string $text): string
    {
        $text = preg_replace('/\b[^\s@]+@[^\s@]+\.[^\s@]+\b/u', '[correo omitido]', $text);
        $text = preg_replace('/\b\d(?:[\d .-]*\d){5,}\b/u', '[dato omitido]', $text);
        return Str::limit(trim($text), 700, '');
    }

    private function embed(string $text): array
    {
        $http = Http::connectTimeout(2)->timeout(12);
        if (config('agent.memory_embedding_token')) $http->withToken(config('agent.memory_embedding_token'));
        $vector = $http->post(rtrim(config('agent.memory_embedding_url'), '/').'/embeddings', [
            'model' => config('agent.memory_embedding_model'), 'input' => $text,
        ])->throw()->json('data.0.embedding');
        if (!is_array($vector) || !array_is_list($vector) || count($vector) < 2 || count($vector) > 4000 ||
            array_filter($vector, fn ($value) => !is_numeric($value) || !is_finite((float) $value))) {
            throw new \RuntimeException('Embedding de memoria inválido.');
        }
        return array_map('floatval', $vector);
    }

    public function diagnostic(): array
    {
        if (!$this->enabled()) throw new \RuntimeException('Proveedor de memoria no configurado.');
        if (DB::getDriverName() !== 'pgsql') throw new \RuntimeException('Se requiere PostgreSQL con pgvector.');
        $started = hrtime(true);
        // Synthetic content only, without any customer data.
        $first = $this->embed('Se rompió la tubería junto a una escuela.');
        $second = $this->embed('Hay una fuga en la cañería cerca del colegio.');
        if (count($first) !== count($second)) throw new \RuntimeException('Dimensiones incompatibles.');
        $comparison = DB::selectOne('SELECT 1 - (CAST(? AS vector) <=> CAST(? AS vector)) AS similarity', [
            '['.implode(',', $first).']', '['.implode(',', $second).']',
        ]);
        return [
            'model' => config('agent.memory_embedding_model'),
            'dimensions' => count($first),
            'similarity' => round((float) $comparison->similarity, 4),
            'elapsed_ms' => (int) ((hrtime(true) - $started) / 1e6),
        ];
    }

    public function index(Message $message): void
    {
        if (!$this->enabled() || $message->sender !== 'user' || $message->internal || $message->trashed()
            || $message->message_type !== 'text') return;
        if (!$message->conversation || $message->conversation->channel !== 'whatsapp') return;
        $expires = $message->created_at->copy()->addDays(max(1, min(365, config('agent.memory_retention_days'))));
        if ($expires->isPast()) return;
        $text = $this->text($message->text);
        if (mb_strlen($text) < 15) return;
        $fingerprint = hash('sha256', $text);
        $model = config('agent.memory_embedding_model');
        if (DB::table('agent_memory_vectors')->where('message_id', $message->id)->where('model', $model)
            ->where('fingerprint', $fingerprint)->where('expires_at', '>', now())->exists()) return;
        $vector = $this->embed($text);
        $data = ['model' => $model, 'fingerprint' => $fingerprint, 'embedding' => json_encode($vector),
            'expires_at' => $expires];
        if (DB::getDriverName() === 'pgsql') $data['semantic_vector'] = '['.implode(',', $vector).']';
        DB::table('agent_memory_vectors')->updateOrInsert(['message_id' => $message->id], $data);
    }

    public function search(Conversation $conversation, Message $message, array $exclude): array
    {
        if (!$this->enabled() || DB::getDriverName() !== 'pgsql') return [];
        $rows = DB::table('agent_memory_vectors as v')->join('messages as m', 'm.id', '=', 'v.message_id')
            ->join('conversations as c', 'c.id', '=', 'm.conversation_id')
            ->where('c.client_id', $conversation->client_id)->where('c.channel', $conversation->channel)
            ->where('m.id', '<', $message->id)->where('m.sender', 'user')->where('m.internal', false)
            ->whereNull('m.deleted_at')->whereNotIn('m.id', $exclude)
            ->where('v.model', config('agent.memory_embedding_model'))->where('v.expires_at', '>', now());
        if (!(clone $rows)->exists()) return [];
        $query = $this->embed($this->text($message->text));
        $literal = '['.implode(',', $query).']';
        return $rows->whereRaw('vector_dims(v.semantic_vector) = ?', [count($query)])
            ->select('m.id', 'm.text', 'm.created_at', 'v.fingerprint')
            ->selectRaw('1 - (v.semantic_vector <=> CAST(? AS vector)) as similarity', [$literal])
            ->orderByDesc('similarity')->limit(8)->get()
            ->filter(fn ($row) => $row->similarity >= 0.60 && hash_equals($row->fingerprint, hash('sha256', $this->text($row->text))))
            ->take(3)->map(fn ($row) => ['date' => substr($row->created_at, 0, 10), 'text' => $this->text($row->text)])->values()->all();
    }
}
