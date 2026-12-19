// src/components/chat/MobileLayout.tsx
import React, { useEffect, useRef } from 'react';
import { Link } from 'react-router-dom';
import { Bell, Menu, Paperclip, Phone, Plus, Search, Send } from 'lucide-react';
import type {
  ChatFilter,
  ChannelFilter,
  Conversation,
  Message,
  MobileView,
  SidebarCounts,
} from '../../lib/constants';
import { ConversationItem } from './ConversationItem';
import { MessageBubble } from './MessageBubble';
import { AgentDraftPanel } from './AgentDraftPanel';
import { channelLabel, conversationChannel, isManualConversation, phoneHref } from '../../lib/format';
import { ContactNameEditor } from '../ContactNameEditor';
import { WhatsAppTemplates } from './WhatsAppTemplates';

interface Props {
  mobileView: MobileView;
  setMobileView: (v: MobileView) => void;
  active: Conversation | null;
  filteredConversations: Conversation[];
  onSelect: (c: Conversation) => void;
  messages: Message[];
  syncError: boolean;
  onDraftSent?: () => void;
  text: string;
  setText: (v: string) => void;
  onSend: () => void;
  sendingText: boolean;
  onAttachment: (file: File) => void;
  query: string;
  setQuery: (v: string) => void;
  filter: ChatFilter;
  setFilter: (f: ChatFilter) => void;
  counts: SidebarCounts;
  channelFilter: ChannelFilter;
  setChannelFilter: (value: ChannelFilter) => void;
  onOpenIntake: () => void;
  chatSearch: string;
  setChatSearch: (v: string) => void;
  searchOpen: boolean;
  setSearchOpen: (v: boolean) => void;
  onEnableNotifications: () => void;
  onOpenMenu: () => void;
  onRequestClose: () => void;
  onChangeStatus: (status: 'transferred') => void;
  onInternalNote: (note: string) => void;
  onAssign: (userId: number | null) => void;
  team: Array<{ id: number; name: string }>;
  notice: string;
  onDismissNotice: () => void;
  onContactRenamed: (name: string) => void;
}

const initials = (name?: string) =>
  (name || 'C')
    .split(' ')
    .map((p) => p[0])
    .slice(0, 2)
    .join('')
    .toUpperCase();

export const MobileLayout: React.FC<Props> = (props) => {
  const {
    mobileView,
    setMobileView,
    active,
    filteredConversations,
    onSelect,
    messages,
    text,
    setText,
    onSend,
    sendingText,
    onAttachment,
    query,
    setQuery,
    filter,
    setFilter,
    counts,
    channelFilter,
    setChannelFilter,
    onOpenIntake,
    chatSearch,
    setChatSearch,
    searchOpen,
    setSearchOpen,
    onEnableNotifications,
    onOpenMenu,
    onRequestClose,
    onChangeStatus,
    onInternalNote,
    onAssign,
    team,
    notice,
    onDismissNotice,
  } = props;

  const visibleMessages = chatSearch.trim()
    ? messages.filter((m) =>
        (m.content || m.text).toLowerCase().includes(chatSearch.trim().toLowerCase())
      )
    : messages;

  const messagesPanelRef = useRef<HTMLDivElement>(null);
  const previousChatRef = useRef<number | undefined>();
  const previousMessageRef = useRef<number | undefined>();
  const atBottomRef = useRef(true);
  useEffect(() => {
    const viewport = window.visualViewport;
    const update = () => document.documentElement.style.setProperty('--crm-viewport-height', `${viewport?.height ?? window.innerHeight}px`);
    update();
    viewport?.addEventListener('resize', update);
    window.addEventListener('resize', update);
    return () => {
      viewport?.removeEventListener('resize', update);
      window.removeEventListener('resize', update);
      document.documentElement.style.removeProperty('--crm-viewport-height');
    };
  }, []);
  useEffect(() => {
    const panel = messagesPanelRef.current;
    if (!panel || mobileView !== 'chat') return;
    const lastId = visibleMessages[visibleMessages.length - 1]?.id;
    const changedChat = previousChatRef.current !== active?.id;
    if (changedChat || (previousMessageRef.current !== lastId && atBottomRef.current)) {
      panel.scrollTop = panel.scrollHeight;
    }
    previousChatRef.current = active?.id;
    previousMessageRef.current = lastId;
  }, [active?.id, messages, mobileView, chatSearch]);

  return (
    <div className="crm-mobile-shell relative h-[100dvh] w-full max-w-full overflow-hidden bg-[var(--color-background)] text-[var(--color-text)] lg:hidden">
      {notice && <div role="status" className="absolute left-3 right-3 top-[calc(8px+env(safe-area-inset-top))] z-50 flex items-start justify-between gap-3 rounded-md border border-[var(--color-primary-border)] bg-[var(--color-surface)] p-3 text-sm shadow-lg"><span>{notice}</span><button type="button" onClick={onDismissNotice} className="text-[var(--color-primary)]">Cerrar</button></div>}
      {/* ---------------------------- CHAT LIST ---------------------------- */}
      {mobileView === 'chats' && (
        <div className="flex h-full flex-col bg-[var(--color-surface)]">
          <header className="border-b border-[var(--color-border)] bg-[var(--color-surface)] px-4 pb-3 pt-[calc(16px+env(safe-area-inset-top))] shadow-[var(--shadow-sm)]">
            <div className="flex items-center justify-between">
              <div className="flex min-w-0 items-center gap-3">
                <button
                  type="button"
                  onClick={onOpenMenu}
                  className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] text-[var(--color-text)]"
                  aria-label="Abrir menu"
                >
                  <Menu className="h-5 w-5" />
                </button>
                <div className="min-w-0">
                  <p className="truncate text-base font-black tracking-wide text-[var(--color-text)]">EPSA CRM</p>
                  <p className="truncate text-xs text-[var(--color-text-muted)]">Atención omnicanal</p>
                </div>
              </div>
              <button
                type="button"
                onClick={onEnableNotifications}
                className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] text-[var(--color-primary)] shadow-sm"
                aria-label="Activar notificaciones"
              >
                <Bell className="h-5 w-5" />
              </button>
            </div>
            <button type="button" onClick={onOpenIntake} className="mt-3 flex w-full items-center justify-center gap-2 rounded-md bg-[var(--color-primary)] px-3 py-2 text-sm font-semibold text-white"><Plus className="h-4 w-4" />Registrar atención</button>
            <div className="mt-3 flex gap-1 overflow-x-auto rounded-md border border-[var(--color-border)] bg-[var(--color-background)] p-1" aria-label="Canal de atención">
              {([['all', 'Todos'], ['whatsapp', 'WhatsApp'], ['office', 'Oficina'], ['paper', 'Papel'], ['phone', 'Llamadas'], ['sms', 'SMS']] as Array<[ChannelFilter, string]>).map(([value, label]) => <button key={value} type="button" aria-pressed={channelFilter === value} onClick={() => setChannelFilter(value)} className={`shrink-0 rounded px-2 py-1.5 text-xs font-semibold ${channelFilter === value ? 'bg-[var(--color-surface)] text-[var(--color-primary)] shadow-sm' : 'text-[var(--color-text-muted)]'}`}>{label}</button>)}
            </div>
            <div className="relative mt-4">
              <Search className="pointer-events-none absolute left-3 top-3 h-4 w-4 text-[var(--color-text-muted)]" />
              <input
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder="Buscar conversaciones, clientes..."
                className="w-full rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2.5 pl-9 text-sm text-[var(--color-text)] outline-none placeholder:text-[var(--color-text-muted)] focus:border-[var(--color-primary)]"
              />
            </div>
            <div className="mt-3 flex gap-2 overflow-x-auto">
              {(
                [
                  ['all', 'Todas', counts.all],
                  ['pending', 'Pendientes', counts.pending],
                  ['attention', 'En atención', counts.attention],
                ] as Array<[ChatFilter, string, number]>
              ).map(([value, label, count]) => (
                <button
                  key={value}
                  onClick={() => setFilter(value)}
                  className={`shrink-0 rounded-full px-3 py-1.5 text-xs font-semibold ${
                    filter === value
                      ? 'bg-[var(--color-primary)] text-white'
                      : 'border border-[var(--color-border)] bg-[var(--color-background)] text-[var(--color-text-muted)]'
                  }`}
                >
                  {label} {count}
                </button>
              ))}
            </div>
          </header>
          <div className="min-h-0 flex-1 overflow-y-auto pb-[env(safe-area-inset-bottom)]">
            {filteredConversations.map((conversation) => (
              <ConversationItem
                key={conversation.id}
                conversation={conversation}
                selected={active?.id === conversation.id}
                onSelect={onSelect}
              />
            ))}
            {filteredConversations.length === 0 && (
              <p className="p-10 text-center text-sm text-[var(--color-text-muted)]">
                No hay conversaciones con este filtro.
              </p>
            )}
          </div>
        </div>
      )}

      {/* ------------------------------- CHAT ------------------------------ */}
      {mobileView === 'chat' && active && (
        <div className="flex h-full min-h-0 flex-col bg-[var(--color-chat)]">
          <header className="flex shrink-0 items-center gap-1 border-b border-[var(--color-border)] bg-[var(--color-surface)] px-2 py-2 sm:gap-3 sm:px-3">
            <button
              type="button"
              onClick={() => setMobileView('chats')}
              aria-label="Volver a conversaciones"
              className="flex h-10 w-10 items-center justify-center rounded-[var(--radius-button)] text-2xl leading-none text-[var(--color-primary)] hover:bg-[var(--color-primary-soft)]"
            >
              ‹
            </button>
            <button
              type="button"
              onClick={() => setMobileView('tools')}
              className="flex min-w-0 flex-1 items-center gap-3 text-left"
            >
              <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-[var(--color-primary-soft)] text-xs font-bold text-[var(--color-primary)] ring-1 ring-[var(--color-primary-border)]">
                {initials(active.client?.name)}
              </div>
              <div className="min-w-0">
                <p className="truncate text-sm font-semibold text-[var(--color-text)]">
                  {active.client?.name || 'Cliente sin nombre'}
                </p>
                <p className="text-xs text-[var(--color-text-muted)]">{channelLabel(active)}</p>
              </div>
            </button>
            <button
              type="button"
              onClick={() => setSearchOpen(!searchOpen)}
              aria-label="Buscar mensajes"
              className="flex h-10 w-10 items-center justify-center rounded-[var(--radius-button)] text-[var(--color-primary)] hover:bg-[var(--color-primary-soft)]"
            >
              <Search className="h-5 w-5" />
            </button>
            <a href={phoneHref(active.client?.phone || active.client?.whatsapp_number)} aria-label="Llamar por teléfono" aria-disabled={!active.client?.phone && !active.client?.whatsapp_number} className="flex h-10 w-10 items-center justify-center rounded-lg text-[var(--color-primary)] aria-disabled:pointer-events-none aria-disabled:opacity-40"><Phone className="h-5 w-5" /></a>
            <button type="button" onClick={onOpenMenu} aria-label="Abrir menú" className="flex h-10 w-10 items-center justify-center rounded-lg text-[var(--color-primary)]"><Menu className="h-5 w-5" /></button>
          </header>

          {searchOpen && (
            <div className="border-b border-[var(--color-border)] bg-[var(--color-surface)] p-3">
              <input
                autoFocus
                value={chatSearch}
                onChange={(e) => setChatSearch(e.target.value)}
                placeholder="Buscar en el chat"
                className="w-full rounded-[var(--radius-button)] border border-[var(--color-border)] px-3 py-2 text-sm outline-none focus:border-sky-500"
              />
            </div>
          )}

          <div
            ref={messagesPanelRef}
            onScroll={(event) => {
              const panel = event.currentTarget;
              atBottomRef.current = panel.scrollHeight - panel.scrollTop - panel.clientHeight < 120;
            }}
            className="min-h-0 flex-1 overflow-y-auto bg-[var(--color-chat)] px-3 py-4"
            style={{
              backgroundImage:
                'radial-gradient(circle at 1px 1px, rgba(148,163,184,0.18) 1px, transparent 0)',
              backgroundSize: '22px 22px',
            }}
          >
            {props.syncError && <p className="mb-2 text-xs" role="status">Actualización interrumpida. Reintentando…</p>}
            {visibleMessages.map((message) => (
              <div key={message.id} className="mb-3">
                <MessageBubble message={message} />
              </div>
            ))}
            {visibleMessages.length === 0 && (
              <p className="py-12 text-center text-sm text-[var(--color-text-muted)]">
                No hay mensajes todavía.
              </p>
            )}
          </div>

          {!isManualConversation(active) && <AgentDraftPanel
            key={active.id} conversationId={active.id} onSent={props.onDraftSent}
          />}
          <div className="border-t border-[var(--color-border)] bg-[var(--color-surface)] p-3 pb-[calc(12px+env(safe-area-inset-bottom))]">
            <Link className="mb-2 inline-block text-xs font-semibold text-[var(--color-primary)] underline"
              to={`/admin/tickets?conversation_id=${active.id}&channel=${conversationChannel(active)}`}>Expedientes de esta conversación</Link>
            {!isManualConversation(active) && <div className="mb-2"><WhatsAppTemplates key={active.id} conversationId={active.id} onSent={() => props.onDraftSent?.()} /></div>}
            <div className="flex items-end gap-2">
              {!isManualConversation(active) && (
              <label className="flex h-11 w-11 shrink-0 cursor-pointer items-center justify-center rounded-full text-[var(--color-primary)] hover:bg-[var(--color-primary-soft)]">
                <Paperclip className="h-5 w-5" />
                <input
                  className="hidden"
                  type="file"
                  accept="image/jpeg,image/png,application/pdf,.doc,.docx"
                  onChange={(e) => {
                    const f = e.target.files?.[0];
                    if (f) onAttachment(f);
                    e.target.value = '';
                  }}
                />
              </label>
              )}
              <textarea
                value={text}
                onChange={(e) => setText(e.target.value)}
                onKeyDown={(e) => {
                  if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault();
                    if (isManualConversation(active)) onInternalNote(text); else if (!sendingText) onSend();
                  }
                }}
                rows={1}
                placeholder={isManualConversation(active) ? 'Nota interna del equipo' : 'Escribe un mensaje'}
                className="max-h-28 min-h-11 min-w-0 flex-1 resize-none rounded-2xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-3 text-base text-[var(--color-text)] outline-none placeholder:text-[var(--color-text-muted)] focus:border-[var(--color-primary)]"
              />
              <button
                type="button"
                onClick={isManualConversation(active) ? () => onInternalNote(text) : onSend}
                disabled={!text.trim() || (!isManualConversation(active) && sendingText)}
                aria-label={isManualConversation(active) ? 'Guardar nota' : sendingText ? 'Registrando mensaje' : 'Enviar mensaje'}
                className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-[var(--color-primary)] text-white"
              >
                <Send className="h-5 w-5" />
              </button>
            </div>
            {isManualConversation(active) && <p className="mt-2 text-xs text-[var(--color-text-muted)]">Nota interna: no se envía al usuario.</p>}
          </div>
        </div>
      )}

      {/* ------------------------------ TOOLS ----------------------------- */}
      {mobileView === 'tools' && active && (
        <div className="flex h-full flex-col bg-[var(--color-surface)]">
          <header className="flex items-center gap-3 border-b border-[var(--color-border)] px-4 py-3">
            <button
              type="button"
              onClick={() => setMobileView('chat')}
              className="text-sm font-semibold text-[var(--color-primary)]"
            >
              Volver
            </button>
            <h2 className="text-sm font-semibold text-[var(--color-text)]">Información y acciones</h2>
            <button type="button" onClick={onOpenMenu} aria-label="Abrir menú" className="ml-auto flex h-10 w-10 items-center justify-center rounded-lg text-[var(--color-primary)]"><Menu className="h-5 w-5" /></button>
          </header>
          <div className="min-h-0 flex-1 overflow-y-auto p-4 pb-[calc(16px+env(safe-area-inset-bottom))]">
            <p className="text-lg font-semibold text-[var(--color-text)]">
              {active.client?.name || 'Cliente sin nombre'}
            </p>
            <p className="mt-1 text-sm text-[var(--color-text-muted)]">
              {active.client?.phone || active.client?.whatsapp_number || 'Sin teléfono registrado'}
            </p>
            <ContactNameEditor key={active.client_id} id={active.client_id} name={active.client?.name} onSaved={props.onContactRenamed} />

            {team.length > 0 && <label className="mt-5 block text-sm font-semibold text-[var(--color-text)]">Responsable<select value={active.assigned_to ?? ''} onChange={(event) => onAssign(event.target.value ? Number(event.target.value) : null)} className="mt-2 w-full rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-3 text-[var(--color-text)]"><option value="">Sin asignar</option>{team.map((member) => <option key={member.id} value={member.id}>{member.name}</option>)}</select></label>}

            <div className="mt-5 grid grid-cols-2 gap-3">
              {!isManualConversation(active) && <button
                onClick={onRequestClose}
                className="rounded-[var(--radius-button)] border border-primary-border bg-[var(--color-primary-soft)] p-3 text-sm font-semibold text-[var(--color-primary)]"
              >
                Solicitar cierre
              </button>}
              {!isManualConversation(active) && <button
                onClick={() => onChangeStatus('transferred')}
                className="rounded-[var(--radius-button)] border border-pending bg-[color:var(--color-warning)]/10 p-3 text-sm font-semibold text-[var(--color-warning)]"
              >
                Transferir
              </button>}
            </div>

            <div className="mt-5">
              <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-muted)]">
                Nota interna
              </label>
              <textarea
                value={text}
                onChange={(e) => setText(e.target.value)}
                placeholder="Escribe una nota para el equipo"
                className="mt-2 min-h-28 w-full rounded-[var(--radius-button)] border border-[var(--color-border)] bg-[var(--color-background)] p-3 text-sm text-[var(--color-text)] outline-none placeholder:text-[var(--color-text-muted)] focus:border-[var(--color-primary)]"
              />
              <button
                onClick={() => {
                  if (!text.trim()) return;
                  onInternalNote(text);
                  setText('');
                }}
                className="mt-2 rounded-[var(--radius-button)] bg-[var(--color-primary)] px-4 py-2 text-sm font-semibold text-white"
              >
                Guardar nota
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};
