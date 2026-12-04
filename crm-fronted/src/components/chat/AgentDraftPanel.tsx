import { useEffect, useState } from 'react';
import axios from 'axios';
import { api, type AgentDraft } from '../../services/api';

const notices: Record<string, string> = {
  quota_blocked: 'La cuota de WhatsApp bloqueó el envío.',
  delivery_rejected: 'WhatsApp rechazó el envío. Puedes volver a intentarlo.',
  delivery_uncertain: 'Comprueba la conversación antes de intentar enviar este mensaje de nuevo.',
  expired_or_superseded: 'El borrador caducó o hay un mensaje posterior. Responde desde el chat.',
  article_changed: 'El artículo original cambió. Revisa la información antes de responder.',
};

export function AgentDraftPanel({ conversationId, onSent }: { conversationId: number; onSent?: () => void }) {
  const [drafts, setDrafts] = useState<AgentDraft[]>([]);
  const [edits, setEdits] = useState<Record<number, string>>({});
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState('');
  const draft = drafts[0];

  useEffect(() => {
    let active = true;
    let loading = false;
    const refresh = async () => {
      if (document.hidden || loading) return;
      loading = true;
      try {
        const data = await api.getAgentDrafts(conversationId);
        if (active) setDrafts(data);
      } catch {
        // Keep the last draft during a temporary polling error.
      } finally {
        loading = false;
      }
    };
    void refresh();
    const timer = window.setInterval(refresh, 5000);
    document.addEventListener('visibilitychange', refresh);
    return () => {
      active = false;
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange', refresh);
    };
  }, [conversationId]);

  async function resolve(current: AgentDraft, approve: boolean) {
    setBusy(true);
    setNotice('');
    const body = edits[current.id]?.trim();
    try {
      await api.resolveAgentDraft(current.id, approve, body === current.body ? undefined : body);
      if (approve) onSent?.();
      setDrafts((previous) => previous.filter((item) => item.id !== current.id));
    } catch (error) {
      const updated = axios.isAxiosError(error) ? error.response?.data?.data as AgentDraft | undefined : undefined;
      setNotice((updated?.reason && notices[updated.reason]) || 'No se pudo resolver el borrador.');
      if (updated) {
        setDrafts((previous) => previous.flatMap((item) => {
          if (item.id !== updated.id) return [item];
          return ['pending', 'uncertain', 'sending'].includes(updated.status) ? [updated] : [];
        }));
      }
    } finally {
      setBusy(false);
    }
  }

  if (!draft && !notice) return null;

  const editable = draft?.status === 'pending';
  const waiting = draft?.status === 'sending' && Date.now() - Date.parse(draft.updated_at) < 120_000;
  const text = draft ? edits[draft.id] ?? draft.body : '';

  return (
    <section className="border-t border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2 text-sm">
      {draft && <>
        <label htmlFor={`agent-draft-${draft.id}`} className="block font-semibold">Borrador del asistente</label>
        <textarea
          id={`agent-draft-${draft.id}`}
          rows={2}
          maxLength={4096}
          value={text}
          readOnly={!editable || busy}
          onChange={(event) => setEdits((previous) => ({ ...previous, [draft.id]: event.target.value }))}
          className="mt-1 w-full resize-y rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] px-2 py-1"
        />
        <div className="mt-1 flex flex-wrap items-center gap-2">
          {editable && <button
            type="button" disabled={busy || !text.trim()} onClick={() => void resolve(draft, true)}
            className="rounded-md bg-[var(--color-primary)] px-3 py-1.5 font-semibold text-white disabled:opacity-50"
          >Aprobar y enviar</button>}
          <button
            type="button" disabled={busy || waiting} onClick={() => void resolve(draft, false)}
            className="rounded-md border border-[var(--color-border)] px-3 py-1.5 disabled:opacity-50"
          >Descartar</button>
          {drafts.length > 1 && <span>{drafts.length} por revisar</span>}
        </div>
        {waiting && <p className="mt-1">Enviando a WhatsApp…</p>}
        {draft.status === 'sending' && !waiting && <p className="mt-1">{notices.delivery_uncertain}</p>}
        {!notice && draft.reason && notices[draft.reason] && <p className="mt-1">{notices[draft.reason]}</p>}
      </>}
      {notice && <p role="status" className="mt-1">{notice}</p>}
    </section>
  );
}
