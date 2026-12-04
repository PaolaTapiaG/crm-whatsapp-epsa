<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\TicketHistory;
use App\Services\TicketAttention;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TicketController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $filters = $request->validate([
            'case_type' => 'sometimes|in:consulta,solicitud,reclamo,emergencia,unclassified',
            'deadline' => 'sometimes|in:due_soon,overdue',
            'conversation_id' => 'sometimes|integer|min:1',
            'contact_conversation_id' => 'sometimes|integer|min:1',
            'q' => 'sometimes|nullable|string|max:120',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);
        $query = Ticket::with(['client', 'conversation', 'assignee'])->withCount('comments');
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }
        if ($request->filled('priority')) {
            $query->where('priority', $request->string('priority'));
        }
        if ($request->filled('category')) {
            $query->where('category', $request->string('category'));
        }
        if ($request->filled('assigned_to')) {
            $query->where('assigned_to', $request->input('assigned_to'));
        }
        if (isset($filters['case_type'])) {
            $filters['case_type'] === 'unclassified'
                ? $query->whereNull('metadata->case_type')
                : $query->where('metadata->case_type', $filters['case_type']);
        }
        if (isset($filters['deadline'])) {
            $now = now();
            $query->whereNotIn('status', ['closed', 'cancelled'])
                ->whereNull('metadata->attention->communication->at');
            $filters['deadline'] === 'overdue'
                ? $query->where('attention_due_at', '<=', $now)
                : $query->where('attention_due_at', '>', $now)->where('attention_due_at', '<=', $now->copy()->addHours(6));
            $query->orderBy('attention_due_at');
        }
        if (isset($filters['conversation_id'])) {
            $query->where('conversation_id', $filters['conversation_id']);
        }
        if (isset($filters['contact_conversation_id'])) {
            $contact = Conversation::findOrFail($filters['contact_conversation_id']);
            $query->where('client_id', $contact->client_id);
        }
        if (filled($filters['q'] ?? null)) {
            $search = '%' . mb_strtolower($filters['q']) . '%';
            $query->where(fn ($match) => $match->whereRaw('LOWER(subject) LIKE ?', [$search])
                ->orWhereRaw('LOWER(ticket_number) LIKE ?', [$search])
                ->orWhere('metadata->claim_number', $filters['q'])
                ->orWhereHas('client', fn ($client) => $client->whereRaw('LOWER(name) LIKE ?', [$search])));
        }

        return response()->json(['success' => true, 'data' => $query->latest('id')->paginate($filters['per_page'] ?? 20)])
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'client_id' => 'required|exists:clients,id',
            'conversation_id' => 'nullable|exists:conversations,id',
            'meter_id' => 'nullable|exists:meters,id', 'zone_id' => 'nullable|exists:zones,id',
            'subject' => 'required|string|max:255',
            'description' => 'nullable|string',
            'category' => 'required|in:rotura_caneria,fuga_casa,falta_agua,facturacion,medidor,servicio,queja,reclamo,consulta,otro',
            'priority' => 'required|in:low,normal,high,urgent',
            'assigned_to' => 'nullable|exists:users,id',
            'created_by' => 'nullable|exists:users,id',
            'metadata' => 'nullable|array',
        ]);

        $ticket = DB::transaction(function () use ($validated, $request) {
            $ticket = Ticket::create($validated + [
                'status' => isset($validated['assigned_to']) ? 'assigned' : 'open',
                'sla_hours' => $validated['priority'] === 'urgent' ? 4 : 24,
                'created_by' => $validated['created_by'] ?? $request->user()?->id,
            ]);
            $ticket->update(['ticket_number' => $this->ticketNumber($ticket)]);
            $this->recordHistory($ticket, 'created', null, $ticket->status);

            return $ticket;
        });

        return response()->json(['success' => true, 'data' => $ticket->fresh(['client', 'conversation', 'assignee'])], 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        return response()->json(['success' => true, 'data' => Ticket::with(['client', 'conversation', 'assignee:id,name', 'comments.user', 'history.user:id,name'])->findOrFail($id)])
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $data = $request->validate([
            'subject' => 'sometimes|string|max:255', 'description' => 'nullable|string',
            'category' => 'sometimes|in:rotura_caneria,fuga_casa,falta_agua,facturacion,medidor,servicio,queja,reclamo,consulta,otro', 'priority' => 'sometimes|in:low,normal,high,urgent',
            'assigned_to' => 'nullable|exists:users,id',
            'metadata' => 'nullable|array',
        ]);
        return DB::transaction(function () use ($data, $id) {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($id);
            if (array_key_exists('metadata', $data)) {
                $metadata = $data['metadata'] ?? [];
                foreach (['attention', 'continued_whatsapp_id', 'case_type', 'deadline_rule', 'claim_number', 'received_at', 'response_due_at', 'attention_due_at'] as $key) {
                    unset($metadata[$key]);
                }
                $data['metadata'] = array_replace($ticket->metadata ?? [], $metadata);
            }
            $ticket->update($data);
            return response()->json(['success' => true, 'data' => $ticket->fresh(['client', 'assignee'])]);
        });
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        DB::transaction(function () use ($id): void {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($id);
            abort_if(TicketAttention::managed($ticket), 422, 'Conserva el historial del expediente de atención.');
            $ticket->delete();
        });
        return response()->json(['success' => true]);
    }

    public function updateStatus(Request $request, string $id)
    {
        $validated = $request->validate(['status' => 'required|in:open,assigned,in_progress,resolved,closed,cancelled', 'comment' => 'nullable|string']);
        return DB::transaction(function () use ($id, $request, $validated) {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($id);
            $oldStatus = $ticket->status;
            $newStatus = $validated['status'];
            $controlled = ['resolved', 'closed', 'cancelled'];
            abort_if(
                TicketAttention::managed($ticket) && (in_array($oldStatus, $controlled, true) || in_array($newStatus, $controlled, true)),
                422,
                'Actúa desde el expediente para registrar el seguimiento y su respaldo.'
            );
            $ticket->update([
                'status' => $newStatus,
                'resolved_at' => in_array($newStatus, ['resolved', 'closed'], true) ? ($ticket->resolved_at ?? now()) : null,
                'closed_at' => $newStatus === 'closed' ? ($ticket->closed_at ?? now()) : null,
            ]);
            $this->recordHistory($ticket, 'status_changed', $oldStatus, $newStatus);
            if (!empty($validated['comment'])) {
                $this->createComment($ticket, ['comment' => $validated['comment'], 'metadata' => ['status_change' => "{$oldStatus} -> {$newStatus}"]], $request);
            }

            return response()->json(['success' => true, 'data' => $ticket->fresh()]);
        });
    }

    public function assign(Request $request, string $id)
    {
        $data = $request->validate(['assigned_to' => 'required|exists:users,id']);
        return DB::transaction(function () use ($data, $id) {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($id);
            $oldAssignee = $ticket->assigned_to;
            $oldStatus = $ticket->status;
            $ticket->update($data + ['status' => $oldStatus === 'open' ? 'assigned' : $oldStatus]);
            $this->recordHistory($ticket, 'assigned', $oldStatus, $ticket->status, [
                'from_assignee' => $oldAssignee, 'to_assignee' => $ticket->assigned_to,
            ]);

            return response()->json(['success' => true, 'data' => $ticket->fresh(['assignee'])]);
        });
    }

    public function addComment(Request $request, string $id)
    {
        $ticket = Ticket::findOrFail($id);
        $comment = $this->createComment($ticket, $request->validate(['comment' => 'required|string', 'is_internal' => 'sometimes|boolean', 'attachments' => 'sometimes|array']), $request);
        $this->recordHistory($ticket, 'commented', $ticket->status, $ticket->status);
        return response()->json(['success' => true, 'data' => $comment], 201);
    }

    private function ticketNumber(Ticket $ticket): string
    {
        return sprintf('TKT-%s-%04d', now()->year, $ticket->id);
    }

    private function createComment(Ticket $ticket, array|string $attributes, Request $request): TicketComment
    {
        if (is_string($attributes)) {
            $attributes = ['comment' => $attributes];
        }

        $attributes['user_id'] = $request->user()?->id;

        return $ticket->comments()->create($attributes);
    }

    private function recordHistory(Ticket $ticket, string $action, ?string $fromStatus, ?string $toStatus, array $changes = []): void
    {
        TicketHistory::create([
            'ticket_id' => $ticket->id,
            'user_id' => request()->user()?->id,
            'action' => $action,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'changes' => $changes,
        ]);
    }
}
