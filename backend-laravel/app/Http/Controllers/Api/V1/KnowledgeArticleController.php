<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\KnowledgeArticle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KnowledgeArticleController extends Controller
{
    public function import(Request $request)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        $data = $request->validate(['document' => 'required|file|mimes:pdf,docx,txt|max:4882', 'title' => 'required|string|max:150']);
        abort_unless(config('agent.inference_url') && config('agent.inference_token'), 503, 'Configura el microservicio de documentos.');
        $file = $data['document'];
        $result = \Illuminate\Support\Facades\Http::withToken(config('agent.inference_token'))
            ->connectTimeout(3)->timeout(30)->attach('file', file_get_contents($file->getRealPath()), $file->getClientOriginalName())
            ->post(rtrim(config('agent.inference_url'), '/').'/documents/extract');
        abort_unless($result->successful(), 422, 'No se pudo extraer el documento.');
        $text = $result->json('text');
        abort_unless(is_string($text) && mb_strlen($text) <= 200000, 422);
        $chunks = mb_str_split($text, 1800);
        \Illuminate\Support\Facades\DB::transaction(function () use ($chunks, $data, $file) {
            foreach ($chunks as $i => $chunk) {
                KnowledgeArticle::create([
                    'title' => $data['title'].' · '.($i + 1),
                    'answer' => $chunk, 'source' => $file->getClientOriginalName(), 'published' => false,
                ]);
            }
        });
        return response()->json(['drafts' => count($chunks)], 201);
    }
    public function indexEmbedding(Request $request, KnowledgeArticle $article)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        abort_unless($article->published, 422, 'Publica el artículo antes de indexarlo.');
        app(\App\Services\KnowledgeSearch::class)->index($article);
        return response()->json(['indexed' => true]);
    }
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()?->role === 'admin', 403);
        return response()->json(['data' => KnowledgeArticle::orderBy('title')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()?->role === 'admin', 403);
        $data = $request->validate($this->rules());

        return response()->json(['data' => KnowledgeArticle::create($data)->refresh()], 201);
    }

    public function update(Request $request, int $article): JsonResponse
    {
        abort_unless($request->user()?->role === 'admin', 403);
        $record = KnowledgeArticle::findOrFail($article);
        $record->update($request->validate($this->rules('sometimes|')));

        return response()->json(['data' => $record]);
    }

    private function rules(string $prefix = ''): array
    {
        return [
            'title' => $prefix . 'required|string|max:180',
            'answer' => $prefix . 'required|string|max:2000',
            'keywords' => 'nullable|string|max:600',
            'published' => 'sometimes|boolean',
            'valid_from' => 'nullable|date',
            'valid_until' => 'nullable|date|after:valid_from',
            'source' => 'nullable|string|max:1000',
        ];
    }
}
