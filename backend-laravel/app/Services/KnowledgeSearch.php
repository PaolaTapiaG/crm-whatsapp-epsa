<?php

namespace App\Services;

use App\Models\KnowledgeArticle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class KnowledgeSearch
{
    public function embed(string $text): array
    {
        $url = config('agent.embedding_url');
        $model = config('agent.embedding_model');
        if (!$url || !$model) {
            throw new \RuntimeException('Proveedor de embeddings no configurado.');
        }
        $client = Http::connectTimeout(2)->timeout(8);
        if (config('agent.embedding_token')) $client->withToken(config('agent.embedding_token'));
        $vector = $client->post(rtrim($url, '/').'/embeddings', ['model' => $model, 'input' => $text])
            ->throw()->json('data.0.embedding');
        if (!is_array($vector) || count($vector) < 2 || count($vector) > 4000 ||
            array_filter($vector, fn ($v) => !is_numeric($v) || !is_finite((float) $v))) {
            throw new \RuntimeException('Embedding inválido.');
        }
        return array_map('floatval', $vector);
    }

    public function fingerprint(KnowledgeArticle $article): string
    {
        return hash('sha256', $article->title."\n".$article->keywords."\n".$article->answer);
    }

    public function index(KnowledgeArticle $article): void
    {
        $vector = $this->embed($article->title."\n".$article->keywords."\n".$article->answer);
        $data = ['fingerprint' => $this->fingerprint($article), 'model' => config('agent.embedding_model'), 'embedding' => json_encode($vector)];
        if (DB::getDriverName() === 'pgsql') {
            $data['semantic_vector'] = '['.implode(',', $vector).']';
        }
        DB::table('knowledge_embeddings')->updateOrInsert(['knowledge_article_id' => $article->id], $data);
    }

    public function search(string $query): ?KnowledgeArticle
    {
        if (!config('agent.embedding_url')) return null;
        $vector = $this->embed(Str::limit($query, 250, ''));
        $rows = DB::table('knowledge_embeddings')->where('model', config('agent.embedding_model'));
        if (DB::getDriverName() === 'pgsql') {
            $rows->whereRaw('vector_dims(semantic_vector) = ?', [count($vector)])
                ->orderByRaw('semantic_vector <=> CAST(? AS vector)', ['['.implode(',', $vector).']'])->limit(30);
        }
        $scores = [];
        foreach ($rows->get() as $row) {
            $article = KnowledgeArticle::available()->find($row->knowledge_article_id);
            if (!$article || $this->fingerprint($article) !== $row->fingerprint) continue;
            $stored = json_decode($row->embedding, true);
            if (count($stored) !== count($vector)) continue;
            $dot = $a = $b = 0.0;
            foreach ($vector as $i => $value) {
                $dot += $value * $stored[$i];
                $a += $value * $value;
                $b += $stored[$i] * $stored[$i];
            }
            $score = $a && $b ? $dot / sqrt($a * $b) : 0;
            if ($score >= 0.78) $scores[$article->id] = [$score, $article];
        }
        usort($scores, fn ($a, $b) => $b[0] <=> $a[0]);
        if (!$scores || (isset($scores[1]) && $scores[0][0] - $scores[1][0] < 0.04)) return null;
        return $scores[0][1];
    }
}
