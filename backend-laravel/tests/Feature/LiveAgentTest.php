<?php

namespace Tests\Feature;

use App\Models\KnowledgeArticle;
use App\Services\AgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LiveAgentTest extends TestCase
{
    use RefreshDatabase;

    public function test_real_provider_conversation_with_safe_context(): void
    {
        if (!getenv('EPSA_LIVE_GROQ')) $this->markTestSkipped('Explicit live provider opt-in required.');
        $this->assertNotEmpty(config('agent.groq_key'));
        config(['agent.inference_url' => null]);
        KnowledgeArticle::create([
            'title' => 'Horario de oficina', 'keywords' => 'horarios atención oficina',
            'answer' => 'Horario de prueba: lunes a viernes de 8 a 12.', 'published' => true,
        ]);
        $agent = app(AgentService::class);
        $scenarios = [
            ['A qué ora atiendn?', [], 'search_knowledge'],
            ['No tenemos agua desde ayer por la escuela', [], 'create_ticket'],
            ['Quiero hablar con la secretaria', [], 'escalate_to_human'],
            ['Por la escuela', [
                ['role' => 'usuario', 'text' => 'No tenemos agua desde ayer'],
                ['role' => 'asistente', 'text' => '¿En qué zona ocurre?'],
            ], 'create_ticket'],
            ['La tubería sigue rota, ya van tres días y nadie viene', [
                ['role' => 'usuario', 'text' => 'Reporté una fuga por la escuela'],
                ['role' => 'asistente', 'text' => '¿Desde cuándo ocurre?'],
                ['role' => 'usuario', 'text' => 'Desde el lunes'],
                ['role' => 'asistente', 'text' => 'Gracias por la referencia.'],
            ], 'create_ticket'],
            ['Quisiera saber el horario y hablar con la secretaria', [], 'escalate_to_human'],
        ];
        foreach ($scenarios as [$text, $history, $expected]) {
            $start = hrtime(true);
            $decision = $agent->answer($text, $history);
            fwrite(STDERR, sprintf("\n%s: %.2f s (%s)\n", $text, (hrtime(true)-$start)/1e9, $decision['action']));
            $this->assertSame($expected, $decision['action'], $text);
            $this->assertNotEmpty($decision['body']);
        }
    }

    public function test_real_individual_vector_memory_with_pgvector(): void
    {
        if (!getenv('EPSA_LIVE_EMBEDDINGS') || \Illuminate\Support\Facades\DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires real embedding provider and isolated PostgreSQL.');
        }
        if (getenv('EPSA_LIVE_EMBEDDINGS') === 'ollama') {
            config(['agent.memory_embedding_url' => 'http://127.0.0.1:11434/v1', 'agent.memory_embedding_model' => 'qwen3-embedding:0.6b']);
        }
        $this->assertTrue(app(\App\Services\AgentVectorMemory::class)->enabled());
        $chat = \App\Models\Conversation::factory()->create(['channel' => 'whatsapp']);
        $other = \App\Models\Conversation::factory()->create(['channel' => 'whatsapp']);
        $old = \App\Models\Message::create(['conversation_id' => $chat->id, 'sender' => 'user', 'text' => 'Se rompió la tubería junto a la escuela.']);
        $private = \App\Models\Message::create(['conversation_id' => $other->id, 'sender' => 'user', 'text' => 'Se rompió la tubería junto a la escuela privada.']);
        $current = \App\Models\Message::create(['conversation_id' => $chat->id, 'sender' => 'user', 'text' => '¿Qué pasó con la fuga de la cañería cerca del colegio?']);
        $memory = app(\App\Services\AgentVectorMemory::class);
        $memory->index($old);
        $memory->index($private);
        $result = $memory->search($chat, $current, []);
        $this->assertStringContainsString('tubería junto a la escuela', json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('privada', json_encode($result));
        $diagnostic = $memory->diagnostic();
        fwrite(STDERR, sprintf("\nMemory: %s, %d dimensions, %.3f similarity, %d ms\n", $diagnostic['model'], $diagnostic['dimensions'], $diagnostic['similarity'], $diagnostic['elapsed_ms']));
        $this->assertGreaterThanOrEqual(0.60, $diagnostic['similarity']);
    }
}
