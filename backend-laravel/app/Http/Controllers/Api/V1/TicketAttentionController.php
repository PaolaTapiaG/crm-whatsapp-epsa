<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Models\Conversation;
use App\Services\TicketAttention;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TicketAttentionController extends Controller
{
    public function fromChat(Request $request, int $conversation): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor, 403);
        $data = $request->validate([
            'subject' => 'required|string|max:255',
            'description' => 'required|string|max:4000',
            'received_at' => 'nullable|date|before_or_equal:now',
        ]);
        $ticket = DB::transaction(function () use ($conversation, $data, $actor): Ticket {
            $chat = Conversation::query()->lockForUpdate()->findOrFail($conversation);
            abort_unless($chat->channel === 'whatsapp', 422, 'Usa el registro de atención para este canal.');
            $incoming = $chat->messages()->fromUser()->external()->latest('id')->first();
            if ($incoming && empty($data['received_at'])) {
                $registered = Ticket::where('client_id', $chat->client_id)
                    ->where('metadata->source_message_id', $incoming->id)->latest('id')->first();
                if ($registered) {
                    return $registered;
                }
            }
            $timestamp = (int) data_get($incoming?->metadata, 'received_timestamp');
            $received = isset($data['received_at']) ? CarbonImmutable::parse($data['received_at'])
                : ($timestamp ? CarbonImmutable::createFromTimestamp($timestamp, 'UTC') : ($incoming?->created_at ?? now()));
            $ticket = $chat->tickets()->create([
                'client_id' => $chat->client_id,
                'subject' => $data['subject'],
                'description' => $data['description'],
                'status' => 'assigned',
                'category' => 'otro',
                'assigned_to' => $actor->id,
                'created_by' => $actor->id,
                'metadata' => [
                    'source' => 'whatsapp', 'received_at' => $received->toIso8601String(),
                    'source_message_id' => isset($data['received_at']) ? null : $incoming?->id,
                    'contact_method' => 'whatsapp',
                ],
            ]);
            $ticket->update(['ticket_number' => sprintf('TKT-%s-%04d', now()->year, $ticket->id)]);
            $ticket->history()->create(['user_id' => $actor->id, 'action' => 'created', 'to_status' => 'assigned']);
            $chat->update([
                'assigned_to' => $chat->assigned_to ?? $actor->id,
                'status' => 'transferred',
                'ended_at' => null,
                'context' => array_replace($chat->context ?? [], ['operator_required' => true]),
            ]);

            return $ticket;
        });

        return response()->json(['data' => $ticket], $ticket->wasRecentlyCreated ? 201 : 200);
    }

    public function update(Request $request, int $ticket, string $step, TicketAttention $service): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor, 403, 'Inicia sesión con tu cuenta individual para actuar en el expediente.');
        $channel = 'required|string|in:office,paper,phone,sms,whatsapp,email';
        $date = 'nullable|date|before_or_equal:now';
        $data = $request->validate(match ($step) {
            'review' => [
                'case_type' => 'required|in:consulta,solicitud,reclamo,emergencia',
                'deadline_rule' => 'nullable|in:interruption,ordinary',
                'response_due_at' => 'nullable|date',
                'claim_number' => 'nullable|string|max:120',
                'service_code' => 'nullable|string|max:80',
                'address' => 'nullable|string|max:500',
                'billing_dispute' => 'sometimes|boolean',
            ],
            'acknowledge', 'communicate' => [
                'channel' => $channel,
                'reference' => 'required|string|max:1000',
                'occurred_at' => $date,
            ],
            'dispatch' => [
                'area' => 'required|string|max:180',
                'reference' => 'required|string|max:1000',
                'occurred_at' => $date,
            ],
            'resolve' => [
                'outcome' => 'required|in:procede,parcial,improcedente,informativo',
                'findings' => 'required|string|max:2500',
                'basis' => 'required|string|max:2500',
                'next_steps' => 'required|string|max:2000',
                'occurred_at' => $date,
            ],
            'continue' => [
                'channel' => $channel,
                'reference' => 'required|string|max:1000',
                'conversation_id' => 'nullable|integer|min:1',
                'occurred_at' => $date,
            ],
            'close', 'reopen' => ['reason' => 'required|string|max:1500'],
            default => abort(404),
        });

        return response()->json(['data' => $service->apply($ticket, $step, $data, $actor->id)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function reminders(Request $request, TicketAttention $service): JsonResponse
    {
        $token = (string) config('crm.odeco_automation_token');
        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 401);

        return response()->json(['data' => $service->recordReminders()])
            ->header('Cache-Control', 'private, no-store');
    }
}
