<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Ticket;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TicketAttention
{
    public static function managed(Ticket $ticket): bool
    {
        return in_array(data_get($ticket->metadata, 'case_type'), ['reclamo', 'emergencia'], true)
            || filled(data_get($ticket->metadata, 'attention.reviewed_at'))
            || filled(data_get($ticket->metadata, 'attention.continued_at'));
    }

    public function apply(int $id, string $step, array $input, int $actor): Ticket
    {
        return DB::transaction(function () use ($id, $step, $input, $actor): Ticket {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($id);
            $metadata = $ticket->metadata ?? [];
            $attention = $metadata['attention'] ?? [];
            $previous = $ticket->status;
            $originalDate = $metadata['received_at'] ?? null;
            $received = is_string($originalDate) && strtotime($originalDate) !== false
                ? CarbonImmutable::parse($originalDate)->utc()
                : $ticket->created_at->toImmutable()->utc();
            $now = CarbonImmutable::now('UTC');
            $occurred = isset($input['occurred_at']) ? CarbonImmutable::parse($input['occurred_at'])->utc() : $now;

            if (!in_array($step, ['reopen', 'review', 'continue'], true) && empty($attention['reviewed_at'])) {
                $this->reject('step', 'Revisa la clasificación del expediente antes de avanzar.');
            }
            if ($step !== 'reopen' && in_array($previous, ['closed', 'cancelled'], true)) {
                $this->reject('step', 'El expediente está cerrado. Registra una reapertura antes de modificarlo.');
            }
            if ($occurred->lt($received)) {
                $this->reject('occurred_at', 'La actuación no puede anteceder a la recepción.');
            }

            $changes = match ($step) {
                'review' => $this->review($ticket, $metadata, $attention, $input, $received, $now, $actor),
                'acknowledge' => $this->acknowledge($attention, $input, $occurred, $actor),
                'continue' => $this->continueCase($ticket, $metadata, $attention, $input, $occurred, $actor),
                'dispatch' => $this->recordDispatch($ticket, $metadata, $attention, $input, $occurred, $actor),
                'resolve' => $this->resolve($ticket, $attention, $input, $occurred, $actor),
                'communicate' => $this->communicate($ticket, $attention, $input, $occurred, $actor),
                'close' => $this->close($ticket, $metadata, $attention, $input['reason'], $now),
                'reopen' => $this->reopen($ticket, $attention, $input['reason']),
            };
            $ticket->metadata = array_replace($metadata, ['attention' => $attention]);
            $ticket->save();
            $ticket->history()->create([
                'user_id' => $actor,
                'action' => $step,
                'from_status' => $previous,
                'to_status' => $ticket->status,
                'changes' => $changes,
            ]);

            return $ticket->load(['client', 'conversation', 'assignee', 'history.user:id,name']);
        });
    }

    public function recordReminders(): array
    {
        $now = CarbonImmutable::now('UTC');
        $counts = ['due_soon' => 0, 'overdue' => 0];
        Ticket::query()
            ->whereNotIn('status', ['closed', 'cancelled'])
            ->whereNull('metadata->attention->communication->at')
            ->whereNotNull('attention_due_at')
            ->where('attention_due_at', '<=', $now->addHours(6))
            ->select('id')
            ->chunkById(100, function ($tickets) use (&$counts, $now): void {
                foreach ($tickets as $candidate) {
                    $phase = $this->recordReminder($candidate->id, $now);
                    if ($phase) {
                        $counts[$phase]++;
                    }
                }
            });

        $counts['pending_dispatch'] = 0;
        Ticket::query()
            ->where('metadata->case_type', 'emergencia')
            ->whereNotIn('status', ['closed', 'cancelled'])
            ->whereNull('metadata->attention->dispatch->at')
            ->whereNull('metadata->attention->dispatch_alerted_at')
            ->select('id')->chunkById(100, function ($tickets) use (&$counts, $now): void {
                foreach ($tickets as $candidate) {
                    if ($this->alertPendingDispatch($candidate->id, $now)) {
                        $counts['pending_dispatch']++;
                    }
                }
            });

        return $counts;
    }

    private function review(Ticket $ticket, array &$metadata, array &$attention, array $data, CarbonImmutable $received, CarbonImmutable $now, int $actor): array
    {
        if ($ticket->status === 'resolved') {
            $this->reject('step', 'Reabre el expediente para modificar su clasificación.');
        }
        $emergency = $data['case_type'] === 'emergencia';
        $target = isset($data['response_due_at']) ? CarbonImmutable::parse($data['response_due_at'])->utc() : null;
        if ($target?->lte($received)) {
            $this->reject('response_due_at', 'La fecha de respuesta debe ser posterior a la recepción.');
        }
        $rule = $data['case_type'] === 'reclamo' ? ($data['deadline_rule'] ?? $metadata['deadline_rule'] ?? null) : null;
        $benchmark = $emergency ? $received->addHours(24) : OdecoCalendar::responseTarget($received, $rule);
        if ($data['case_type'] === 'reclamo' && !$target && !$benchmark) {
            $this->reject('response_due_at', 'Selecciona el plazo aplicable o registra una fecha verificada.');
        }
        $deadline = $benchmark && (!$target || $target->gt($benchmark)) ? $benchmark : $target;
        $metadata = array_replace($metadata, [
            'case_type' => $data['case_type'],
            'received_at' => $received->toIso8601String(),
            'deadline_rule' => $rule,
            'response_due_at' => $deadline?->toIso8601String(),
            'attention_due_at' => $benchmark?->toIso8601String(),
            'claim_number' => $data['claim_number'] ?? $metadata['claim_number'] ?? null,
            'service_code' => $data['service_code'] ?? $metadata['service_code'] ?? null,
            'address' => $data['address'] ?? $metadata['address'] ?? null,
        ]);
        if (!$emergency) {
            unset($attention['dispatch_alerted_at']);
        }
        $attention['reviewed_at'] ??= $now->toIso8601String();
        $attention['reviewed_by'] ??= $actor;
        $attention['billing_dispute'] = $data['case_type'] === 'reclamo' && ($data['billing_dispute'] ?? false);
        $ticket->attention_due_at = $deadline;
        $ticket->assigned_to ??= $actor;
        $ticket->status = $ticket->status === 'in_progress' ? 'in_progress' : 'assigned';
        if ($emergency) {
            $ticket->priority = 'urgent';
            $ticket->conversation?->update(['priority' => 'urgent']);
        }

        return ['case_type' => $data['case_type'], 'deadline' => $deadline?->toIso8601String(),
            'claim_number' => $metadata['claim_number'], 'billing_dispute' => $attention['billing_dispute']];
    }

    private function acknowledge(array &$attention, array $input, CarbonImmutable $occurred, int $actor): array
    {
        return $attention['acknowledgment'] = $this->contactEvidence($input, $occurred, $actor);
    }

    private function resolve(Ticket $ticket, array &$attention, array $input, CarbonImmutable $occurred, int $actor): array
    {
        if ($ticket->status === 'resolved') {
            $this->reject('step', 'Reabre el expediente para registrar una nueva resolución.');
        }
        if (!empty($attention['dispatch']['at']) && $occurred->lt(CarbonImmutable::parse($attention['dispatch']['at']))) {
            $this->reject('occurred_at', 'La resolución no puede anteceder a la derivación técnica.');
        }
        if (data_get($ticket->metadata, 'case_type') === 'reclamo') {
            if ($input['outcome'] === 'informativo') {
                $this->reject('outcome', 'Indica si el reclamo es procedente, parcial o improcedente.');
            }
            $attention['resolution_due_at'] = $ticket->attention_due_at?->toIso8601String();
            $ticket->attention_due_at = OdecoCalendar::afterWorkingDays($occurred, 5);
            $attention['communication_due_at'] = $ticket->attention_due_at->toIso8601String();
        }
        $ticket->resolved_at = $occurred;
        $ticket->status = 'resolved';

        return $attention['resolution'] = [
            'at' => $occurred->toIso8601String(), 'by' => $actor, 'outcome' => $input['outcome'],
            'findings' => $input['findings'], 'basis' => $input['basis'], 'next_steps' => $input['next_steps'],
        ];
    }

    private function recordDispatch(Ticket $ticket, array $metadata, array &$attention, array $input, CarbonImmutable $occurred, int $actor): array
    {
        if (($metadata['case_type'] ?? null) !== 'emergencia') {
            $this->reject('step', 'Esta actuación corresponde a una emergencia.');
        }
        if ($ticket->status === 'resolved' && $occurred->gt($ticket->resolved_at)) {
            $this->reject('occurred_at', 'La derivación debe ser anterior o simultánea a la resolución.');
        }
        if ($ticket->status !== 'resolved') {
            $ticket->status = 'in_progress';
        }

        return $attention['dispatch'] = [
            'at' => $occurred->toIso8601String(), 'by' => $actor,
            'area' => $input['area'], 'reference' => $input['reference'],
        ];
    }

    private function communicate(Ticket $ticket, array &$attention, array $input, CarbonImmutable $occurred, int $actor): array
    {
        if ($ticket->status !== 'resolved' || empty($attention['resolution'])) {
            $this->reject('step', 'Registra la resolución antes de comunicar el resultado.');
        }
        if ($occurred->lt($ticket->resolved_at)) {
            $this->reject('occurred_at', 'La comunicación no puede anteceder a la resolución.');
        }

        return $attention['communication'] = $this->contactEvidence($input, $occurred, $actor);
    }

    private function close(Ticket $ticket, array $metadata, array $attention, string $reason, CarbonImmutable $now): array
    {
        if ($ticket->status !== 'resolved' || empty($attention['communication'])) {
            $this->reject('step', 'Registra la resolución y su comunicación antes de cerrar.');
        }
        if (in_array($metadata['case_type'] ?? null, ['reclamo', 'emergencia'], true) && empty($attention['acknowledgment'])) {
            $this->reject('step', 'Registra la constancia de recepción entregada antes de cerrar este reclamo.');
        }
        if (($metadata['case_type'] ?? null) === 'emergencia' && empty($attention['dispatch'])) {
            $this->reject('step', 'Registra la derivación técnica de la emergencia antes de cerrarla.');
        }
        $ticket->status = 'closed';
        $ticket->closed_at = $now;

        return ['reason' => $reason];
    }

    private function reopen(Ticket $ticket, array &$attention, string $reason): array
    {
        if (!in_array($ticket->status, ['resolved', 'closed', 'cancelled'], true)) {
            $this->reject('step', 'Solo se puede reabrir un expediente resuelto, cerrado o cancelado.');
        }
        $ticket->status = 'in_progress';
        $ticket->resolved_at = null;
        $ticket->closed_at = null;
        $changes = ['reason' => $reason, 'previous_resolution' => $attention['resolution'] ?? null,
            'previous_communication' => $attention['communication'] ?? null];
        if (array_key_exists('resolution_due_at', $attention)) {
            $ticket->attention_due_at = $attention['resolution_due_at'];
            unset($attention['resolution_due_at'], $attention['communication_due_at']);
        }
        unset($attention['resolution'], $attention['communication'], $attention['last_alert']);

        return $changes;
    }

    private function continueCase(Ticket $ticket, array &$metadata, array &$attention, array $input, CarbonImmutable $occurred, int $actor): array
    {
        $act = $this->contactEvidence($input, $occurred, $actor);
        if (isset($input['conversation_id'])) {
            $chat = Conversation::query()->lockForUpdate()->find($input['conversation_id']);
            if (!$chat || $input['channel'] !== 'whatsapp' || $chat->channel !== 'whatsapp' || $chat->client_id !== $ticket->client_id) {
                $this->reject('conversation_id', 'Selecciona un chat de WhatsApp del mismo contacto.');
            }
            $metadata['continued_whatsapp_id'] = $chat->id;
            $act['conversation_id'] = $chat->id;
        }
        $attention['continued_at'] = $occurred->toIso8601String();

        return $act;
    }

    private function contactEvidence(array $input, CarbonImmutable $occurred, int $actor): array
    {
        return ['at' => $occurred->toIso8601String(), 'by' => $actor,
            'channel' => $input['channel'], 'reference' => $input['reference']];
    }

    private function alertPendingDispatch(int $id, CarbonImmutable $now): bool
    {
        return DB::transaction(function () use ($id, $now): bool {
            $ticket = Ticket::query()->lockForUpdate()->find($id);
            $metadata = $ticket?->metadata ?? [];
            $attention = $metadata['attention'] ?? [];
            if (!$ticket || ($metadata['case_type'] ?? null) !== 'emergencia'
                || in_array($ticket->status, ['closed', 'cancelled'], true)
                || isset($attention['dispatch']['at']) || isset($attention['dispatch_alerted_at'])) {
                return false;
            }

            $attention['dispatch_alerted_at'] = $now->toIso8601String();
            $metadata['attention'] = $attention;
            $ticket->update(['metadata' => $metadata]);
            $ticket->history()->create(['action' => 'dispatch_alert', 'from_status' => $ticket->status, 'to_status' => $ticket->status]);
            $ticket->conversation?->messages()->create([
                'sender' => 'system', 'internal' => true,
                'text' => "Emergencia {$ticket->ticket_number}. Coordina la atención técnica y registra la derivación.",
                'metadata' => ['kind' => 'dispatch_alert', 'ticket_id' => $id],
            ]);
            return true;
        });
    }

    private function recordReminder(int $id, CarbonImmutable $now): ?string
    {
        return DB::transaction(function () use ($id, $now): ?string {
            $ticket = Ticket::query()->lockForUpdate()->find($id);
            $deadline = $ticket?->attention_due_at;
            if (!$deadline || $deadline->gt($now->addHours(6)) || in_array($ticket->status, ['closed', 'cancelled'], true)) {
                return null;
            }
            $metadata = $ticket->metadata ?? [];
            $attention = $metadata['attention'] ?? [];
            if (!empty($attention['communication'])) {
                return null;
            }
            $phase = $deadline->lte($now) ? 'overdue' : 'due_soon';
            $key = $deadline->utc()->toIso8601String();
            $alert = ['phase' => $phase, 'deadline' => $key, 'step' => $ticket->status === 'resolved' ? 'communicate' : 'respond'];
            if (($attention['last_alert'] ?? null) == $alert) {
                return null;
            }
            $attention['last_alert'] = $alert;
            $ticket->update(['metadata' => array_replace($metadata, ['attention' => $attention])]);
            $ticket->history()->create([
                'action' => 'attention_alert',
                'from_status' => $ticket->status,
                'to_status' => $ticket->status,
                'changes' => $alert,
            ]);

            $label = $phase === 'overdue' ? 'Plazo vencido' : 'Plazo próximo a vencer';
            $todo = $ticket->status === 'resolved' ? 'Registra la comunicación del resultado.' : 'Revisa el expediente y la atención pendiente.';
            $folio = $ticket->ticket_number ?? 'Ticket #' . $ticket->id;
            $ticket->conversation?->messages()->create([
                'text' => "{$label} · {$folio}. {$todo}",
                'sender' => 'system',
                'internal' => true,
                'metadata' => ['kind' => 'attention_alert', 'ticket_id' => $ticket->id] + $alert,
            ]);

            return $phase;
        });
    }

    private function reject(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
