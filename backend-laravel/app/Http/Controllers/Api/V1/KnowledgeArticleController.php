<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\KnowledgeArticle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KnowledgeArticleController extends Controller
{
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
        ];
    }
}
