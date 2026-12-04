<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Ticket;
use App\Models\User;
use App\Services\CrmAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServiceDeskTest extends TestCase
{
    use RefreshDatabase;

    private const REMINDERS = '/api/v1/automations/odeco/reminders';

    protected function setUp(): void
    {
        parent::setUp();
        config(['crm.auth_enabled' => true, 'crm.odeco_automation_token' => 'test-n8n-only']);
    }

    public function test_direct_complaint_requires_audited_receipt_resolution_and_communication(): void
    {
        $user = $this->authorizeOperator();
        $received = now()->subHours(2)->startOfSecond();
        $chat = Conversation::factory()->create(['channel' => 'whatsapp']);
        $message = $chat->messages()->create([
            'sender' => 'user', 'text' => 'Quiero reclamar por mi factura',
            'metadata' => ['received_timestamp' => $received->timestamp],
        ]);
        $intake = $this->postJson("/api/v1/operator/conversation/{$chat->id}/ticket", [
            'subject' => 'Revisión de factura',
            'description' => 'Reclamo recibido por WhatsApp.',
        ])->assertCreated()->assertJsonPath('data.metadata.source_message_id', $message->id)
            ->assertJsonPath('data.metadata.received_at', $received->toIso8601String());
        $ticket = $intake->json('data.id');
        $this->postJson("/api/v1/operator/conversation/{$chat->id}/ticket", [
            'subject' => 'Revisión de factura',
            'description' => 'Reclamo recibido por WhatsApp.',
        ])->assertOk()->assertJsonPath('data.id', $ticket);
        $this->assertDatabaseCount('tickets', 1);

        $this->assertSame('transferred', $chat->fresh()->status);

        $this->step($ticket, 'review', ['case_type' => 'reclamo'])->assertUnprocessable();
        $this->step($ticket, 'review', [
            'case_type' => 'reclamo',
            'response_due_at' => now()->addDays(3)->toIso8601String(),
            'claim_number' => 'ODE-25',
            'billing_dispute' => true,
            'service_code' => 'A-004',
        ])->assertOk()->assertJsonPath('data.metadata.attention.billing_dispute', true)
            ->assertJsonPath('data.assigned_to', $user->id);
        $this->getJson('/api/v1/tickets?case_type=reclamo&conversation_id=' . $chat->id)
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/api/v1/tickets?case_type=emergencia')->assertOk()->assertJsonPath('data.total', 0);
        $this->patchJson("/api/v1/tickets/{$ticket}/status", ['status' => 'closed'])->assertUnprocessable();
        $this->deleteJson("/api/v1/conversations/{$chat->id}")->assertUnprocessable();

        $contact = ['channel' => 'office', 'reference' => 'Copia del formulario entregada en ventanilla'];
        $this->step($ticket, 'acknowledge', $contact + ['occurred_at' => $received->copy()->subMinute()->toIso8601String()])
            ->assertUnprocessable()->assertJsonValidationErrors('occurred_at');
        $this->step($ticket, 'acknowledge', $contact + ['occurred_at' => $received->toIso8601String()])
            ->assertOk()->assertJsonPath('data.metadata.attention.acknowledgment.by', $user->id);
        $this->step($ticket, 'communicate', $contact)->assertUnprocessable();
        $this->step($ticket, 'resolve', [
            'outcome' => 'parcial', 'findings' => 'Se revisó el expediente de facturación.',
            'basis' => 'Informe técnico de prueba', 'next_steps' => 'Programar verificación de lectura.',
        ])->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->step($ticket, 'close', ['reason' => 'Revisión terminada'])->assertUnprocessable();
        $this->step($ticket, 'communicate', $contact)->assertOk()
            ->assertJsonPath('data.metadata.attention.communication.channel', 'office');
        $this->step($ticket, 'close', ['reason' => 'Resultado comunicado'])
            ->assertOk()->assertJsonPath('data.status', 'closed');
        $this->step($ticket, 'reopen', ['reason' => 'El socio aportó otro documento'])
            ->assertOk()->assertJsonPath('data.status', 'in_progress');
        $record = Ticket::findOrFail($ticket);
        $this->assertNull($record->resolved_at);
        $this->assertArrayNotHasKey('communication', $record->metadata['attention']);
        $this->assertSame('parcial', data_get($record->history()->latest('id')->first()->changes, 'previous_resolution.outcome'));
        $this->assertSame($user->id, $record->history()->latest('id')->first()->user_id);
    }

    public function test_reminders_are_private_idempotent_and_follow_the_original_emergency_deadline(): void
    {
        $this->authorizeOperator();
        $this->freezeTime();
        $received = now()->subHours(20);
        $response = $this->postJson('/api/v1/operator/intake', [
            'name' => 'Persona de prueba', 'source' => 'phone', 'phone' => '70000000',
            'subject' => 'Rotura en la red', 'description' => 'Caso ficticio',
            'case_type' => 'emergencia', 'contact_method' => 'phone', 'category' => 'rotura_caneria',
            'priority' => 'urgent', 'received_at' => $received->toIso8601String(),
        ])->assertCreated();
        $ticket = Ticket::findOrFail($response->json('data.ticket.id'));
        $this->assertSame($received->copy()->addHours(24)->timestamp, $ticket->attention_due_at->timestamp);
        $this->postJson(self::REMINDERS)->assertUnauthorized();
        $this->withToken('test-n8n-only')->postJson(self::REMINDERS)->assertOk()
            ->assertExactJson(['data' => ['due_soon' => 1, 'overdue' => 0, 'pending_dispatch' => 1]]);
        $this->postJson(self::REMINDERS)->assertOk()->assertExactJson(['data' => ['due_soon' => 0, 'overdue' => 0, 'pending_dispatch' => 0]]);

        $this->travel(5)->hours();
        $this->postJson(self::REMINDERS)->assertOk()->assertExactJson(['data' => ['due_soon' => 0, 'overdue' => 1, 'pending_dispatch' => 0]]);
        $this->postJson(self::REMINDERS)->assertOk()->assertExactJson(['data' => ['due_soon' => 0, 'overdue' => 0, 'pending_dispatch' => 0]]);
        $this->assertSame(2, $ticket->history()->where('action', 'attention_alert')->count());
        $this->assertSame(3, Message::where('conversation_id', $ticket->conversation_id)->internal()->count());
    }

    public function test_emergency_closure_records_the_technical_dispatch(): void
    {
        $user = $this->authorizeOperator();
        $chat = Conversation::factory()->create(['channel' => 'whatsapp']);
        $received = now()->subHours(2)->startOfSecond();
        $ticket = $chat->tickets()->create([
            'client_id' => $chat->client_id, 'subject' => 'Fuga en la red',
            'description' => 'Datos de prueba.', 'category' => 'rotura_caneria',
            'metadata' => ['received_at' => $received->toIso8601String()],
        ]);
        $this->step($ticket->id, 'review', ['case_type' => 'emergencia'])->assertOk();
        $this->assertSame('urgent', $chat->fresh()->priority);
        $contact = ['channel' => 'phone', 'reference' => 'Registro de comunicación de prueba.'];
        $this->step($ticket->id, 'acknowledge', $contact)->assertOk();
        $this->step($ticket->id, 'resolve', [
            'outcome' => 'procede', 'findings' => 'Fuga localizada.',
            'basis' => 'Inspección de prueba', 'next_steps' => 'Verificar el sector.',
        ])->assertOk();
        $this->step($ticket->id, 'communicate', $contact)->assertOk();
        $this->step($ticket->id, 'close', ['reason' => 'Atención completa'])->assertUnprocessable();
        $this->step($ticket->id, 'dispatch', [
            'area' => 'Operación y mantenimiento', 'reference' => 'Orden de prueba OP-003',
            'occurred_at' => $received->copy()->addMinutes(5)->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.metadata.attention.dispatch.by', $user->id);
        $this->step($ticket->id, 'close', ['reason' => 'Atención completa'])->assertOk()->assertJsonPath('data.status', 'closed');
    }

    public function test_deadlines_use_the_original_local_date_holidays_and_the_current_stage(): void
    {
        $this->authorizeOperator();
        $this->travelTo(\Carbon\Carbon::parse('2026-03-02 16:00:00', 'America/La_Paz'));
        config(['crm.odeco_holidays' => ['2026-03-03']]); // Synthetic local holiday.
        $payload = [
            'name' => 'Socio de prueba', 'source' => 'office', 'contact_method' => 'office',
            'subject' => 'Interrupción', 'description' => 'Corte de servicio en el barrio',
            'case_type' => 'reclamo', 'category' => 'falta_agua', 'priority' => 'high',
            'received_at' => '2026-02-27T21:00:00-04:00', 'deadline_rule' => 'interruption',
        ];
        $record = $this->postJson('/api/v1/operator/intake', $payload)->assertCreated();
        $id = $record->json('data.ticket.id');
        $this->assertSame('2026-03-06T01:00:00+00:00', $record->json('data.ticket.metadata.response_due_at'));
        $this->step($id, 'review', ['case_type' => 'reclamo', 'deadline_rule' => 'ordinary'])
            ->assertOk()->assertJsonPath('data.metadata.response_due_at', '2026-03-24T01:00:00+00:00');
        $resolution = ['outcome' => 'informativo', 'findings' => 'Antecedentes', 'basis' => 'Informe y norma', 'next_steps' => 'Acciones acordadas'];
        $this->step($id, 'resolve', $resolution)->assertUnprocessable();
        $resolution['outcome'] = 'procede';
        $this->step($id, 'resolve', $resolution)->assertOk()->assertJsonPath('data.metadata.attention.communication_due_at', '2026-03-10T20:00:00+00:00');
        $this->step($id, 'reopen', ['reason' => 'Nueva inspección'])->assertOk();
        $this->assertSame('2026-03-24T01:00:00+00:00', Ticket::findOrFail($id)->attention_due_at->toIso8601String());
    }

    public function test_follow_up_links_office_and_whatsapp_under_the_same_folio(): void
    {
        $user = $this->authorizeOperator();
        $chat = Conversation::factory()->create(['channel' => 'whatsapp']);
        $other = Conversation::factory()->create(['channel' => 'whatsapp']);
        $payload = [
            'client_id' => $chat->client_id, 'source' => 'office', 'contact_method' => 'office',
            'subject' => 'Solicitud de revisión', 'description' => 'Primera visita',
            'case_type' => 'solicitud', 'category' => 'medidor', 'priority' => 'normal',
        ];
        $intake = $this->postJson('/api/v1/operator/intake', $payload)->assertCreated();
        $ticket = $intake->json('data.ticket');
        $url = '/api/v1/tickets?contact_conversation_id=';
        $this->getJson($url . $other->id)->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson($url . $chat->id)->assertOk()->assertJsonPath('data.data.0.id', $ticket['id']);
        $evidence = ['channel' => 'whatsapp', 'reference' => 'Seguimiento informado por el contacto'];
        $this->step($ticket['id'], 'continue', $evidence + ['conversation_id' => $other->id])->assertUnprocessable();
        $this->step($ticket['id'], 'continue', $evidence + ['conversation_id' => $chat->id])
            ->assertOk()->assertJsonPath('data.ticket_number', $ticket['ticket_number'])
            ->assertJsonPath('data.conversation_id', $ticket['conversation_id'])
            ->assertJsonPath('data.metadata.continued_whatsapp_id', $chat->id)
            ->assertJsonPath('data.metadata.received_at', $ticket['metadata']['received_at']);
        $this->step($ticket['id'], 'continue', ['channel' => 'office', 'reference' => 'El socio presentó un respaldo'])
            ->assertOk()->assertJsonPath('data.metadata.continued_whatsapp_id', $chat->id);
        $record = Ticket::sole();
        $this->assertSame(2, $record->history()->where('action', 'continue')->where('user_id', $user->id)->count());
    }

    private function authorizeOperator(): User
    {
        $user = User::factory()->create(['role' => 'admin', 'active' => true]);
        $this->withToken(app(CrmAuth::class)->issueToken($user));

        return $user;
    }

    private function step(int $ticket, string $step, array $data)
    {
        return $this->patchJson("/api/v1/tickets/{$ticket}/attention/{$step}", $data);
    }
}
