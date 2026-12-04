import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import axios from 'axios';
import AdminSidebar from '../components/AdminSidebar';
import { OfficeIntakeDialog } from '../components/chat/OfficeIntakeDialog';
import { api } from '../services/api';
import {
  attentionActions, boliviaInput, boliviaTime, caseTypes, deadlineRules, contactChannels, ticketStatuses, toBoliviaIso,
  type AttentionAction, type AttentionEvidence, type AttentionTicket, type CaseType,
} from '../lib/attention';

const panel = 'rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)]';
const field = 'mt-1 w-full rounded-md border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm';
const button = 'inline-flex items-center rounded-md border border-[var(--color-border)] px-3 py-2 text-sm font-semibold disabled:opacity-50';
const primary = 'inline-flex items-center rounded-md bg-[var(--color-primary)] px-3 py-2 text-sm font-semibold text-white disabled:opacity-50';
const muted = 'text-[var(--color-text-muted)]';
const outcomes: Record<string, string> = { procede: 'Procedente', parcial: 'Procedente en parte', improcedente: 'Improcedente', informativo: 'Respuesta informativa' };

function messageFor(error: unknown, fallback: string) {
  const payload = axios.isAxiosError(error) ? error.response?.data : null;
  const detail = payload?.errors ? Object.values(payload.errors).flat()[0] : null;
  return String(detail || payload?.message || fallback);
}

function folio(ticket: AttentionTicket) {
  return ticket.ticket_number || `Ticket #${ticket.id}`;
}

function isComplaint(type?: CaseType) {
  return type === 'reclamo' || type === 'emergencia';
}

function Workspace({ children }: { children: ReactNode }) {
  return <div className="min-h-screen bg-[var(--color-background)] text-[var(--color-text)]">
    <AdminSidebar />
    <main className="mx-auto px-4 py-6 md:ml-[248px] md:px-7">
      <div className="mx-auto max-w-[1320px]">{children}</div>
    </main>
  </div>;
}

function Deadline({ ticket }: { ticket: AttentionTicket }) {
  const date = ticket.attention_due_at;
  const communication = ticket.metadata?.attention?.communication;
  if (!date) return <span className={muted}>Sin plazo registrado</span>;
  if (communication) return <span>Comunicado el {boliviaTime(communication.at)}</span>;
  const hours = (Date.parse(date) - Date.now()) / 3_600_000;
  const active = !['closed', 'cancelled'].includes(ticket.status);
  return <span>
    <span>{boliviaTime(date)}</span>
    {active && hours <= 6 && <span className={`ml-2 rounded px-2 py-0.5 font-semibold ${hours <= 0 ? 'bg-danger-soft text-danger' : 'bg-pending-soft text-pending'}`}>
      {hours <= 0 ? 'Vencido' : 'Próximo a vencer'}
    </span>}
  </span>;
}

type TicketPage = Awaited<ReturnType<typeof api.getAttentionTickets>>;
const emptyPage: TicketPage = { data: [], last_page: 1, current_page: 1, total: 0 };

export function ServiceDeskPage() {
  const [params, setParams] = useSearchParams();
  const navigate = useNavigate();
  const [data, setData] = useState<TicketPage>(emptyPage);
  const [busy, setBusy] = useState(true);
  const [error, setError] = useState('');
  const [intake, setIntake] = useState(false);
  const [chatForm, setChatForm] = useState(false);
  const [retry, setRetry] = useState(0);
  const fromChat = Number(params.get('conversation_id'));
  const channel = params.get('channel');
  const fromWhatsApp = fromChat > 0 && (!channel || channel === 'whatsapp');
  const type = params.get('case_type') || '';
  const deadline = params.get('deadline') || '';
  const page = Math.max(1, Number(params.get('page')) || 1);
  const q = params.get('q') || '';

  useEffect(() => {
    let current = true;
    setBusy(true);
    setError('');
    api.getAttentionTickets({
      page, per_page: 20,
      ...(type && { case_type: type }),
      ...(deadline && { deadline }),
      ...(fromWhatsApp ? { contact_conversation_id: fromChat } : fromChat > 0 ? { conversation_id: fromChat } : {}),
      ...(q && { q }),
    }).then((result) => {
      if (current) setData(result);
    }).catch((failure: unknown) => {
      if (current) setError(messageFor(failure, 'No se pudieron cargar los expedientes.'));
    }).finally(() => { if (current) setBusy(false); });
    return () => { current = false; };
  }, [page, type, deadline, fromChat, fromWhatsApp, q, retry]);

  function change(key: string, value: string) {
    const next = new URLSearchParams(params);
    if (key !== 'page') next.delete('page');
    if (value) next.set(key, value);
    else next.delete(key);
    setParams(next);
  }

  return <Workspace>
    <header className="mb-5 flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 className="text-3xl font-bold">Expedientes de atención</h1>
        <p className={`mt-1 text-sm ${muted}`}>{fromWhatsApp ? 'Abre un expediente del contacto para continuar la atención' : fromChat > 0 ? 'Expedientes de la conversación seleccionada' : 'Consultas, solicitudes, reclamos directos y emergencias'}</p>
      </div>
      <div className="flex flex-wrap gap-2">
        {fromChat > 0 && <Link to="/admin/tickets" className={button}>Ver todos</Link>}
        {fromWhatsApp
          ? <button className={primary} onClick={() => setChatForm((open) => !open)}>Registrar desde el chat</button>
          : <button className={primary} onClick={() => setIntake(true)}>Nueva atención</button>}
      </div>
    </header>

    {chatForm && fromChat > 0 && <ChatIntake key={fromChat} id={fromChat}
      onCreated={(ticket) => navigate(`/admin/tickets/${ticket.id}`)} onCancel={() => setChatForm(false)} />}
    <section className={`mb-4 p-3 ${panel}`} aria-label="Filtros de expedientes">
      <div className="mb-3 flex flex-wrap gap-2">
        {[['', 'Todos'], ['reclamo', 'Reclamos directos'], ['emergencia', 'Emergencias'], ['consulta', 'Consultas'], ['solicitud', 'Solicitudes'], ['unclassified', 'Por validar']].map(([value, label]) =>
          <button key={value} type="button" className={type === value ? primary : button}
            aria-pressed={type === value} onClick={() => change('case_type', value)}>{label}</button>
        )}
      </div>
      <div className="grid gap-3 sm:grid-cols-[1fr_minmax(160px,240px)]">
        <form className="flex items-end gap-2" key={q} onSubmit={(event) => {
          event.preventDefault();
          change('q', String(new FormData(event.currentTarget).get('search') || '').trim());
        }}>
          <label className="min-w-0 flex-1 text-sm font-medium">Buscar expediente
            <input name="search" defaultValue={q} maxLength={120} className={field} placeholder="Folio, asunto o reclamante" />
          </label>
          <button className={button}>Buscar</button>
        </form>
        <label className="text-sm font-medium">Plazo
          <select className={field} value={deadline} onChange={(event) => change('deadline', event.target.value)}>
            <option value="">Todos los plazos</option>
            <option value="overdue">Vencidos</option>
            <option value="due_soon">Vencen en las próximas 6 horas</option>
          </select>
        </label>
      </div>
    </section>

    {error && <div role="alert" className={`mb-4 flex items-center justify-between gap-2 p-3 text-sm ${panel}`}>
      {error} <button className={button} onClick={() => setRetry((count) => count + 1)}>Reintentar</button>
    </div>}
    <section className={panel} aria-busy={busy}>
      <div className={`flex justify-between border-b border-[var(--color-border)] px-4 py-3 text-sm ${muted}`}>
        <span>{busy ? 'Cargando expedientes…' : `${data.total} expedientes`}</span>
        <span>Hora de Bolivia</span>
      </div>
      {data.data.length === 0 && !busy && !error && <p className={`p-8 text-center text-sm ${muted}`}>No hay expedientes para esta búsqueda.</p>}
      {data.data.length > 0 && <div className="divide-y divide-[var(--color-border)]">
        {data.data.map((ticket) => {
          const record = ticket.metadata;
          const source = record?.source || ticket.conversation?.channel;
          return <Link key={ticket.id} to={`/admin/tickets/${ticket.id}${fromWhatsApp ? `?from_chat=${fromChat}` : ''}`}
            className="grid gap-2 px-4 py-3 text-sm hover:bg-[var(--color-background)] sm:grid-cols-[minmax(0,1fr)_minmax(140px,0.65fr)_minmax(160px,0.75fr)]">
            <div className="min-w-0">
              <p className="break-words font-semibold">{ticket.subject}</p>
              <p className={`mt-1 break-words text-xs ${muted}`}>{folio(ticket)} · {ticket.client?.name || 'Contacto sin nombre'}</p>
              {record?.claim_number && <p className={`mt-1 text-xs ${muted}`}>ODECO {record.claim_number}</p>}
            </div>
            <div><p>{record?.case_type ? caseTypes[record.case_type] : 'Por validar'}</p>
              <p className={`mt-1 text-xs ${muted}`}>{[source && contactChannels[source], ticketStatuses[ticket.status]].filter(Boolean).join(' · ')}</p>
            </div>
            <div className="self-center text-xs"><Deadline ticket={ticket} /></div>
          </Link>;
        })}
      </div>}
      {(page > 1 || data.last_page > 1) && <nav className="flex items-center justify-between border-t border-[var(--color-border)] px-4 py-3" aria-label="Páginas de expedientes">
        <button className={button} disabled={busy || page <= 1} onClick={() => change('page', String(page - 1))}>Anterior</button>
        <span className={`text-xs ${muted}`}>Página {page} de {data.last_page}</span>
        <button className={button} disabled={busy || page >= data.last_page} onClick={() => change('page', String(page + 1))}>Siguiente</button>
      </nav>}
    </section>
    {intake && <OfficeIntakeDialog onClose={() => setIntake(false)} onCreated={(conversation) => {
      setIntake(false);
      setParams({ conversation_id: String(conversation.id), channel: conversation.channel || 'office' });
    }} />}
  </Workspace>;
}

function ChatIntake({ id, onCreated, onCancel }: { id: number; onCreated: (ticket: AttentionTicket) => void; onCancel: () => void }) {
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    setSaving(true);
    setError('');
    try {
      onCreated(await api.createTicketFromChat(id, {
        subject: String(form.get('subject')),
        description: String(form.get('description')),
        received_at: toBoliviaIso(String(form.get('received_at') || '')),
      }));
    } catch (failure) {
      setError(messageFor(failure, 'No se pudo registrar el expediente.'));
    } finally {
      setSaving(false);
    }
  }

  return <form onSubmit={submit} className={`mb-4 grid gap-3 p-4 ${panel}`}>
    <h2 className="font-semibold">Registrar atención de WhatsApp</h2>
    <label className="text-sm font-medium">Asunto<input className={field} name="subject" required maxLength={255} /></label>
    <label className="text-sm font-medium">Detalle recibido<textarea className={field} name="description" required rows={3} maxLength={4000} /></label>
    <label className="text-sm font-medium">Recepción original (hora de Bolivia)
      <input className={field} type="datetime-local" name="received_at" />
      <span className={`mt-1 block text-xs ${muted}`}>Si el campo queda vacío, se toma la fecha del último mensaje recibido en este chat.</span>
    </label>
    {error && <p role="alert" className="text-sm text-danger">{error}</p>}
    <div className="flex gap-2">
      <button className={primary} disabled={saving}>Guardar y abrir</button>
      <button className={button} type="button" disabled={saving} onClick={onCancel}>Cancelar</button>
    </div>
  </form>;
}

export function AttentionTicketPage() {
  const { id } = useParams<{ id: string }>();
  const [params] = useSearchParams();
  const chatId = Number(params.get('from_chat'));
  const [ticket, setTicket] = useState<AttentionTicket | null>(null);
  const [step, setStep] = useState<AttentionAction | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  useEffect(() => {
    let current = true;
    setTicket(null);
    setStep(null);
    setError('');
    setNotice('');
    api.getAttentionTicket(Number(id)).then((result) => {
      if (current) setTicket(result);
    }).catch((failure: unknown) => {
      if (current) setError(messageFor(failure, 'No se pudo abrir el expediente.'));
    });
    return () => { current = false; };
  }, [id]);

  if (!ticket) return <Workspace>
    <Link className={button} to="/admin/tickets">Volver a expedientes</Link>
    <p className="mt-4" role={error ? 'alert' : 'status'}>{error || 'Cargando expediente…'}</p>
  </Workspace>;

  const record = ticket.metadata;
  const attention = record?.attention;
  const actions: AttentionAction[] = [];
  const resolved = ticket.status === 'resolved';
  const closed = ['closed', 'cancelled'].includes(ticket.status);
  if (!closed && !resolved) actions.push('review');
  if (!closed) actions.push('continue');
  if (!closed && attention?.reviewed_at) {
    if (isComplaint(record?.case_type) && !attention.acknowledgment) actions.push('acknowledge');
    if (record?.case_type === 'emergencia' && !attention.dispatch) actions.push('dispatch');
    if (!resolved) actions.push('resolve');
    if (resolved && attention.resolution) actions.push('communicate');
    if (resolved && attention.communication && (!isComplaint(record?.case_type) || attention.acknowledgment)
      && (record?.case_type !== 'emergencia' || attention.dispatch)) actions.push('close');
  }
  if (closed || resolved) actions.push('reopen');
  const source = record?.source || ticket.conversation?.channel;

  const chatUrl = chatId > 0 ? `/admin/tickets?conversation_id=${chatId}&channel=whatsapp` : '/admin/tickets';
  const conversationId = record?.continued_whatsapp_id || ticket.conversation_id;
  return <Workspace>
    <div className="flex flex-wrap gap-2">
      <Link className={button} to={chatUrl}>Volver a expedientes</Link>
      {conversationId && <Link className={button} to={`/admin/conversations/${conversationId}`}>{record?.continued_whatsapp_id || source === 'whatsapp' || source === 'whatsapp_agent' ? 'Ver conversación de WhatsApp' : 'Ver conversación de origen'}</Link>}
    </div>
    <header className="my-4">
      <p className={`text-sm ${muted}`}>{folio(ticket)}{record?.claim_number && ` · ODECO ${record.claim_number}`}</p>
      <h1 className="mt-1 break-words text-2xl font-bold">{ticket.subject}</h1>
      <p className={`mt-1 text-sm ${muted}`}>{record?.case_type ? caseTypes[record.case_type] : 'Clasificación por validar'} · {ticketStatuses[ticket.status]}</p>
    </header>
    <div className={`mb-4 p-4 ${panel}`}>
      <dl className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        <Datum label="Contacto">{ticket.client?.name || 'Sin nombre'}</Datum>
        <Datum label="Recepción original">{boliviaTime(record?.received_at || ticket.created_at)}</Datum>
        <Datum label="Canal">{source ? contactChannels[source] || source : '—'}</Datum>
        <Datum label="Encargado">{ticket.assignee?.name || 'Sin asignar'}</Datum>
        <Datum label={attention?.communication_due_at ? "Plazo para comunicar la resolución" : "Plazo de seguimiento"}><Deadline ticket={ticket} /></Datum>
        {attention?.resolution_due_at && <Datum label="Plazo original de respuesta">{boliviaTime(attention.resolution_due_at)}</Datum>}
        {record?.deadline_rule && <Datum label="Plazo aplicado">{deadlineRules[record.deadline_rule]}</Datum>}
        <Datum label="Código de cuenta">{record?.service_code || '—'}</Datum>
        <Datum label="Dirección">{record?.address || ticket.client?.address || '—'}</Datum>
        <Datum label="Canal previsto para responder">{contactChannels[record?.contact_method || ''] || '—'}</Datum>
        {record?.source_reference && <Datum label="Referencia de origen">{record.source_reference}</Datum>}
      </dl>
      {ticket.description && <p className="mt-4 whitespace-pre-wrap break-words border-t border-[var(--color-border)] pt-3 text-sm">{ticket.description}</p>}
      {attention?.billing_dispute && <p className="mt-3 rounded-md bg-pending-soft p-2 text-sm text-pending">
        Reclamo por factura elevada. Coordina con facturación la revisión y registra la medida adoptada.
      </p>}
    </div>
    <section className={`mb-4 p-4 ${panel}`}>
      <h2 className="font-semibold">Actuaciones</h2>
      <div className="mt-3 flex flex-wrap gap-2">
        {actions.map((action) => <button key={action} type="button" className={step === action ? primary : button}
          aria-pressed={step === action} onClick={() => { setStep(action); setNotice(''); }}>{attentionActions[action]}</button>)}
      </div>
      {notice && <p role="status" className="mt-3 text-sm">{notice}</p>}
      {step && <AttentionForm key={`${ticket.id}-${step}`} step={step} ticket={ticket} chatId={chatId}
        onCancel={() => setStep(null)} onSave={(result) => { setTicket(result); setStep(null); setNotice('Actuación registrada.'); }} />}
    </section>
    <dl className={`mb-4 grid gap-4 p-4 ${panel}`}>
      <Evidence label="Constancia de recepción" evidence={attention?.acknowledgment} />
      {record?.case_type === 'emergencia' && <Datum label="Derivación técnica">
        {attention?.dispatch ? <>{attention.dispatch.area} · {boliviaTime(attention.dispatch.at)}
          <p className="mt-1 whitespace-pre-wrap">{attention.dispatch.reference}</p></> : 'Pendiente'}
      </Datum>}
      <Datum label="Resolución">
        {attention?.resolution ? <>
          <p className="font-medium">{outcomes[attention.resolution.outcome]} · {boliviaTime(attention.resolution.at)}</p>
          <p className="mt-1 whitespace-pre-wrap">{attention.resolution.findings}</p>
          <p className="mt-1 whitespace-pre-wrap">{attention.resolution.basis}</p>
          <p className="mt-1 whitespace-pre-wrap">{attention.resolution.next_steps}</p>
        </> : 'Pendiente'}
      </Datum>
      <Evidence label="Comunicación del resultado" evidence={attention?.communication} />
      {ticket.closed_at && <Datum label="Fecha de cierre">{boliviaTime(ticket.closed_at)}</Datum>}
    </dl>
    <section className={`p-4 ${panel}`}>
      <h2 className="mb-3 font-semibold">Historial</h2>
      {!ticket.history?.length && <p className={`text-sm ${muted}`}>Sin actuaciones registradas.</p>}
      <ol className="divide-y divide-[var(--color-border)]">
        {[...(ticket.history || [])].sort((a, b) => b.id - a.id).map((entry) => <li key={entry.id} className="py-2 text-sm">
          <p>{attentionActions[entry.action as AttentionAction] || ({
            created: 'Recepción registrada', assigned: 'Cambio de responsable', status_changed: 'Cambio de estado',
            dispatch_alert: 'Derivación técnica pendiente',
            attention_alert: entry.changes?.phase === 'overdue' ? 'Alerta de vencimiento' : 'Alerta de plazo próximo',
            commented: 'Comentario registrado',
          } as Record<string, string>)[entry.action] || entry.action}</p>
          <p className={`text-xs ${muted}`}>{boliviaTime(entry.created_at)} · {entry.user?.name || 'Registro del sistema'}</p>
          {entry.action === 'continue' && entry.changes?.channel && <div className="mt-1 text-xs">
            <p>{contactChannels[entry.changes.channel]} · {boliviaTime(entry.changes.at)}</p>
            {entry.changes.reference && <p className="whitespace-pre-wrap break-words">{entry.changes.reference}</p>}
            {entry.changes.conversation_id && <Link className="underline" to={`/admin/conversations/${entry.changes.conversation_id}`}>Ver conversación vinculada</Link>}
          </div>}
          {entry.changes?.reason && <p className="mt-1 break-words text-xs">{entry.changes.reason}</p>}
        </li>)}
      </ol>
    </section>
  </Workspace>;
}

function Datum({ label, children }: { label: string; children: ReactNode }) {
  return <div className="min-w-0 break-words text-sm">
    <dt className={`text-xs font-semibold ${muted}`}>{label}</dt>
    <dd className="mt-1">{children}</dd>
  </div>;
}

function Evidence({ label, evidence }: { label: string; evidence?: AttentionEvidence }) {
  return <Datum label={label}>{evidence
    ? <>{boliviaTime(evidence.at)} · {contactChannels[evidence.channel]}<p className="mt-1 whitespace-pre-wrap">{evidence.reference}</p></>
    : 'Pendiente'}</Datum>;
}

function AttentionForm({ step, ticket, chatId, onSave, onCancel }: {
  step: AttentionAction; ticket: AttentionTicket; chatId: number; onSave: (ticket: AttentionTicket) => void; onCancel: () => void;
}) {
  const meta = ticket.metadata;
  const [type, setType] = useState<CaseType>(meta?.case_type || meta?.suggested_case_type || 'consulta');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const contact = step === 'acknowledge' || step === 'communicate' || step === 'continue';
  const [contactChannel, setContactChannel] = useState(step === 'continue' ? (chatId > 0 ? 'whatsapp' : 'office') : meta?.contact_method || 'office');

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const values: Record<string, string | boolean | null> = Object.fromEntries(
      [...new FormData(event.currentTarget).entries()].map(([key, value]) => [key, String(value).trim()])
    );
    for (const key of ['response_due_at', 'occurred_at']) {
      if (key in values) values[key] = toBoliviaIso(String(values[key] || ''));
    }
    if (step === 'continue' && chatId > 0 && contactChannel === 'whatsapp') {
      values.conversation_id = String(chatId);
    }
    if (step === 'review') values.billing_dispute = values.billing_dispute === 'on';
    setBusy(true);
    setError('');
    try {
      onSave(await api.updateTicketAttention(ticket.id, step, values));
    } catch (failure) {
      setError(messageFor(failure, 'No se pudo guardar la actuación.'));
    } finally {
      setBusy(false);
    }
  }

  return <form className="mt-4 grid gap-3 border-t border-[var(--color-border)] pt-4" onSubmit={submit}>
    <h3 className="font-medium">{attentionActions[step]}</h3>
    {step === 'review' && <>
      <label className="text-sm font-medium">Clase de atención
        <select name="case_type" value={type} onChange={(event) => setType(event.target.value as CaseType)} className={field}>
          {Object.entries(caseTypes).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
        </select>
      </label>
      {isComplaint(type) && <>
        <label className="text-sm font-medium">Número ODECO previamente asignado
          <input name="claim_number" defaultValue={meta?.claim_number} className={field} maxLength={120} />
        </label>
        {type === 'reclamo' && <label className="text-sm font-medium">Plazo aplicable
          <select name="deadline_rule" required className={field} defaultValue={meta?.deadline_rule || ''}>
            <option value="" disabled>Selecciona según el hecho reclamado</option>
            {Object.entries(deadlineRules).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
          </select>
        </label>}
        <label className="text-sm font-medium">Fecha tentativa de respuesta (hora de Bolivia)
          <input type="datetime-local" name="response_due_at"
            defaultValue={boliviaInput(meta?.response_due_at)} className={field} />
          <span className={`mt-1 block text-xs ${muted}`}>{type === 'emergencia'
            ? 'El seguimiento usa las 24 horas desde la recepción original o la fecha anterior que indiques.'
            : 'Si dejas el campo vacío, se calcula desde la recepción con los días hábiles y feriados configurados. Puedes anticipar el seguimiento.'}</span>
        </label>
      </>}
      <div className="grid gap-3 sm:grid-cols-2">
        <label className="text-sm font-medium">Código de cuenta<input name="service_code" defaultValue={meta?.service_code} className={field} maxLength={80} /></label>
        <label className="text-sm font-medium">Dirección<input name="address" defaultValue={meta?.address || ticket.client?.address} className={field} maxLength={500} /></label>
      </div>
      {type === 'reclamo' && <label className="flex items-center gap-2 text-sm">
        <input type="checkbox" name="billing_dispute" defaultChecked={meta?.attention?.billing_dispute} /> Reclamo por factura elevada
      </label>}
    </>}
    {contact && <>
      <label className="text-sm font-medium">Medio
        <select name="channel" className={field} value={contactChannel} onChange={(event) => setContactChannel(event.target.value)}>
          {['office', 'paper', 'phone', 'sms', 'whatsapp', 'email'].map((key) => <option key={key} value={key}>{contactChannels[key]}</option>)}
        </select>
      </label>
      <label className="text-sm font-medium">{step === 'acknowledge' ? 'Referencia de la constancia entregada' : step === 'continue' ? 'Detalle del seguimiento por este canal' : 'Evidencia de la comunicación efectuada'}
        <textarea name="reference" required rows={3} maxLength={1000} className={field} />
      </label>
      {step === 'continue' && contactChannel === 'whatsapp' && chatId > 0 && <p className={`text-xs ${muted}`}>Se vinculará el chat del contacto con este folio.</p>}
      {step === 'communicate' && isComplaint(meta?.case_type) && <div className={`text-sm ${muted}`}>
        <p>Si corresponde informar sobre la segunda instancia, comparte el número del expediente y la línea gratuita de la AAPS 800-10-3600.</p>
        <a className="text-[var(--color-primary)] underline" href="https://www.aaps.gob.bo/wordpress/index.php/preguntas-frecuentes-odeco/" target="_blank" rel="noreferrer">Orientación de la AAPS sobre la segunda instancia</a>
      </div>}
    </>}
    {step === 'resolve' && <>
      <label className="text-sm font-medium">Resultado
        <select name="outcome" className={field} defaultValue={isComplaint(meta?.case_type) ? 'procede' : 'informativo'}>
          {Object.entries(outcomes).filter(([key]) => meta?.case_type !== 'reclamo' || key !== 'informativo').map(([key, label]) => <option key={key} value={key}>{label}</option>)}
        </select>
      </label>
      {([['findings', 'Antecedentes y resultado', 2500], ['basis', 'Fundamento técnico y normativo aplicable', 2500], ['next_steps', 'Acciones y fecha estimada', 2000]] as const)
        .map(([name, label, maxLength]) => <label key={name} className="text-sm font-medium">
          {label}<textarea name={name} required rows={2} maxLength={maxLength} className={field} />
        </label>)}
    </>}
    {step === 'dispatch' && <>
      <label className="text-sm font-medium">Área responsable<input className={field} name="area" required maxLength={180} /></label>
      <label className="text-sm font-medium">Referencia de la derivación efectuada
        <textarea className={field} name="reference" required maxLength={1000} rows={2} />
      </label>
    </>}
    {(contact || step === 'resolve' || step === 'dispatch') && <label className="text-sm font-medium">Fecha y hora de la actuación (Bolivia)
      <input type="datetime-local" name="occurred_at" className={field} />
      <span className={`mt-1 block text-xs ${muted}`}>Si el campo queda vacío, se registra la hora actual.</span>
    </label>}
    {(step === 'close' || step === 'reopen') && <label className="text-sm font-medium">Motivo
      <textarea name="reason" required maxLength={1500} rows={3} className={field} />
    </label>}
    {error && <p role="alert" className="text-sm text-danger">{error}</p>}
    <div className="flex gap-2">
      <button className={primary} disabled={busy}>Guardar actuación</button>
      <button className={button} type="button" onClick={onCancel} disabled={busy}>Cancelar</button>
    </div>
  </form>;
}
