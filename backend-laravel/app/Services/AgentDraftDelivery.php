<?php

namespace App\Services;

use App\Exceptions\WhatsAppQuotaExceededException;
use App\Models\AgentDraft;
use App\Models\Conversation;
use App\Models\KnowledgeArticle;
use App\Models\Message;
use Illuminate\Support\Facades\DB;

class AgentDraftDelivery
{
    public function __construct(private WhatsAppAPIService $whatsapp, private AgentService $agent)
    {
    }

    public function deliver(AgentDraft $draft, ?int $reviewer = null, ?string $edited = null): AgentDraft
    {
        $recipient = DB::transaction(function () use (&$draft, $reviewer, $edited): ?string {
            $conversation = Conversation::with('client')->lockForUpdate()->findOrFail($draft->conversation_id);
            $draft = AgentDraft::query()->lockForUpdate()->findOrFail($draft->id);
            if ($draft->status !== 'pending') {
                return null;
            }
            $mode = \App\Models\AgentProfile::mode();
            if (!in_array($mode, ['supervised', 'semi_autonomous', 'autonomous'], true) || ($reviewer === null && !$this->agent->mayAutoDeliver($draft, $mode))) {
                return null;
            }
            if ($reviewer === null && in_array($draft->reason, ['delivery_rejected', 'quota_blocked'], true)) {
                return null;
            }

            $source = Message::find($draft->message_id);
            $timestamp = (int) data_get($source?->metadata, 'received_timestamp', $source?->created_at?->timestamp);
            $newerMessage = $conversation->messages()->external()->where('id', '>', $draft->message_id)
                ->whereIn('sender', ['user', 'human', 'bot'])->exists();
            $closed = in_array($conversation->status, ['closed', 'finished'], true);
            if (!$source || !$timestamp || now()->timestamp - $timestamp >= 86400 || $closed || $newerMessage) {
                $draft->update(['status' => 'discarded', 'reason' => 'expired_or_superseded']);
                return null;
            }
            if ($reviewer === null && (
                $conversation->assigned_to !== null || ($this->agent->isHumanOwned($conversation) && !$draft->ticket_id && !($this->agent->canAssistPending($conversation) && in_array($draft->action, ['greet', 'clarify', 'search_knowledge'], true)))
            )) {
                return null;
            }
            if ($draft->knowledge_article_id && $edited === null && !KnowledgeArticle::available()->whereKey($draft->knowledge_article_id)
                ->where('answer', $draft->body)->exists()) {
                $draft->update(['status' => 'discarded', 'reason' => 'article_changed']);
                return null;
            }

            $number = $conversation->client->whatsapp_number;
            if ($conversation->channel !== 'whatsapp' || !filled($number)) {
                $draft->update(['status' => 'discarded', 'reason' => 'invalid_recipient']);
                return null;
            }
            $draft->update([
                'status' => 'sending',
                'body' => $edited ?? $draft->body,
                'reviewed_by' => $reviewer,
            ]);

            return $number;
        });

        if (!$recipient) {
            return $draft;
        }

        try {
            $result = $this->whatsapp->sendTextMessage($recipient, $draft->body, retry: false);
        } catch (WhatsAppQuotaExceededException) {
            $draft->update(['status' => 'pending', 'reason' => 'quota_blocked']);
            return $draft;
        } catch (\Throwable $error) {
            $code = (int) $error->getCode();
            $confirmedRejection = $code >= 400 && $code < 500 && $code !== 408;
            $draft->update([
                'status' => $confirmedRejection ? 'pending' : 'uncertain',
                'reason' => $confirmedRejection ? 'delivery_rejected' : 'delivery_uncertain',
            ]);
            return $draft;
        }

        return DB::transaction(function () use ($draft, $result, $reviewer): AgentDraft {
            $wamid = data_get($result, 'data.messages.0.id');
            if (!is_string($wamid) || $wamid === '') {
                $draft->update(['status' => 'uncertain', 'reason' => 'delivery_uncertain']);
                return $draft;
            }
            Message::create([
                'conversation_id' => $draft->conversation_id,
                'sender' => $reviewer ? 'human' : 'bot',
                'sender_id' => $reviewer,
                'text' => $draft->body,
                'intent' => $draft->action,
                'whatsapp_message_id' => $wamid,
                'metadata' => ['agent_draft_id' => $draft->id, 'knowledge_article_id' => $draft->knowledge_article_id],
            ]);
            $draft->update(['status' => 'sent', 'reason' => null]);

            return $draft;
        });
    }

    public function discard(AgentDraft $draft, int $reviewer): AgentDraft
    {
        return DB::transaction(function () use ($draft, $reviewer): AgentDraft {
            $draft = AgentDraft::query()->lockForUpdate()->findOrFail($draft->id);
            abort_unless(
                in_array($draft->status, ['pending', 'uncertain'], true)
                    || ($draft->status === 'sending' && $draft->updated_at->lte(now()->subMinutes(2))),
                409,
                'El borrador está en envío o ya fue resuelto.'
            );
            $draft->update(['status' => 'discarded', 'reason' => 'discarded_by_operator', 'reviewed_by' => $reviewer]);

            return $draft;
        });
    }
}
