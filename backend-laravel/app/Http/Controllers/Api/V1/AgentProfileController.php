<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AgentProfile;
use App\Services\AgentService;
use Illuminate\Http\Request;

class AgentProfileController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        $drafts = \App\Models\AgentDraft::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        return response()->json([
            'configuration' => AgentProfile::current(),
            'versions' => AgentProfile::latest('id')->limit(30)->get(),
            'metrics' => ['drafts' => $drafts],
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        $data = $request->validate([
            'mode' => 'required|in:off,legacy,supervised,semi_autonomous,autonomous',
            'name' => 'required|string|max:100',
            'personality' => 'required|string|max:3000',
            'tone' => 'sometimes|required|string|max:150',
            'formality' => 'sometimes|required|in:neutral,formal,informal',
            'institutional_rules' => 'nullable|string|max:3000',
            'handoff_rules' => 'nullable|string|max:1500',
            'after_hours_message' => 'nullable|string|max:500',
            'history_limit' => 'required|integer|min:5|max:30',
            'temperature' => 'required|numeric|min:0|max:1',
            'max_tokens' => 'required|integer|min:128|max:800',
        ]);
        return response()->json(AgentProfile::create(['configuration' => $data, 'created_by' => $request->user()->id]), 201);
    }

    public function restore(Request $request, AgentProfile $profile)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        return response()->json(AgentProfile::create(['configuration' => $profile->configuration, 'created_by' => $request->user()->id]), 201);
    }

    public function preview(Request $request, AgentService $agent)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        $data = $request->validate(['text' => 'required|string|max:1600']);
        return response()->json($agent->answer($data['text']));
    }

    public function memoryDiagnostic(Request $request, \App\Services\AgentVectorMemory $memory)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        try {
            return response()->json($memory->diagnostic());
        } catch (\Throwable $exception) {
            return response()->json(['error' => 'El proveedor de embeddings o pgvector no está disponible.'], 503);
        }
    }

    public function runtimeDiagnostic(Request $request)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        abort_unless(config('agent.inference_url') && config('agent.inference_token'), 503, 'FastAPI no está configurado.');
        try {
            $result = \Illuminate\Support\Facades\Http::baseUrl(config('agent.inference_url'))
                ->withToken(config('agent.inference_token'))->connectTimeout(3)->timeout(25)
                ->post('diagnostics')->throw()->json();
            return response()->json($result, ($result['groq'] && $result['redis'] && $result['checkpoints'] && $result['isolated']) ? 200 : 503);
        } catch (\Throwable $exception) {
            return response()->json(['error' => 'El diagnóstico de FastAPI no está disponible.'], 503);
        }
    }

    public function indexMemory(Request $request, \App\Services\AgentVectorMemory $memory)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        abort_unless($memory->enabled(), 503, 'Configura el proveedor de memoria.');
        $data = $request->validate(['limit' => 'sometimes|integer|min:1|max:50']);
        $days = max(1, min(365, config('agent.memory_retention_days')));
        $messages = \App\Models\Message::query()->where('sender', 'user')->where('internal', false)
            ->where('message_type', 'text')->where('created_at', '>=', now()->subDays($days))
            ->whereRaw('length(text) >= 15')
            ->whereHas('conversation', fn ($query) => $query->where('channel', 'whatsapp'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('agent_memory_vectors')
                ->whereColumn('agent_memory_vectors.message_id', 'messages.id')
                ->where('model', config('agent.memory_embedding_model'))->where('expires_at', '>', now()))
            ->latest('id')->limit($data['limit'] ?? 25)->pluck('id');
        foreach ($messages as $id) {
            \App\Jobs\IndexAgentMemory::dispatch($id)->onConnection(\App\Services\WhatsAppQueue::connection(true))
                ->onQueue('agent-memory');
        }
        return response()->json(['queued' => $messages->count()]);
    }
}
