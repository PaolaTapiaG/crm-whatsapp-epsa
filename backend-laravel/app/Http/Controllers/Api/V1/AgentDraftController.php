<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AgentDraft;
use App\Services\AgentDraftDelivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AgentDraftController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user(), 403);
        $filters = $request->validate(['conversation_id' => 'sometimes|integer|min:1']);
        $drafts = AgentDraft::query()
            ->when(isset($filters['conversation_id']), fn ($query) => $query->where('conversation_id', $filters['conversation_id']))
            ->whereIn('status', ['pending', 'sending', 'uncertain'])
            ->latest('id')->limit(25)->get();

        return response()->json(['data' => $drafts]);
    }

    public function approve(Request $request, int $draft, AgentDraftDelivery $delivery): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 403);
        $data = $request->validate(['text' => 'sometimes|required|string|max:4096']);
        $result = $delivery->deliver(AgentDraft::findOrFail($draft), $user->id, $data['text'] ?? null);

        return response()->json(['data' => $result], $result->status === 'sent' ? 200 : 409);
    }

    public function discard(Request $request, int $draft, AgentDraftDelivery $delivery): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 403);

        return response()->json(['data' => $delivery->discard(AgentDraft::findOrFail($draft), $user->id)]);
    }
}
