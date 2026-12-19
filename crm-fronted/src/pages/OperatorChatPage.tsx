import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { AlertTriangle, Bell, Menu, Plus, Search } from 'lucide-react';
import AdminSidebar, {
  SIDEBAR_WIDTH_COMPACT,
  SIDEBAR_WIDTH_EXPANDED,
} from '../components/AdminSidebar';
import { ConversationList, MessageList } from '../components/chat/ConversationList';
import { ChatHeader } from '../components/chat/ChatHeader';
import { ChatComposer } from '../components/chat/ChatComposer';
import { AgentDraftPanel } from '../components/chat/AgentDraftPanel';
import { AttachmentsPopover } from '../components/chat/AttachmentsPopover';
import { ClientPanel } from '../components/chat/ClientPanel';
import { MobileLayout } from '../components/chat/MobileLayout';
import { OfficeIntakeDialog } from '../components/chat/OfficeIntakeDialog';
import { useConversations } from '../hooks/useConversations';
import { useMessages } from '../hooks/useMessages';
import { useTheme } from '../hooks/useTheme';
import { useVoiceRecorder } from '../hooks/useVoiceRecorder';
import { api } from '../services/api';
import { isNativeOperatorApp, notifyOperator, requestNotificationPermission, unlockOperatorAudio } from '../lib/notifyOperator';
import { androidPushActive, androidPushPreferred, disableAndroidPush, enableAndroidPush, isAndroidApp } from '../lib/androidPush';
import { WhatsAppTemplates } from '../components/chat/WhatsAppTemplates';
import { readStored, writeStored } from '../lib/storage';
import { conversationChannel, isManualConversation, requiresAttention } from '../lib/format';
import { useAuth } from '../context/AuthContext';
import {
  conversationActivityTime,
  initialInvoice,
  type ChatFilter,
  type ChannelFilter,
  type Conversation,
  type MobileView,
} from '../lib/constants';

type AttachmentAction = 'menu' | 'broadcast' | 'invoice' | 'quick' | 'photo' | 'qr';

interface CompanyLocation {
  latitude: string;
  longitude: string;
  name: string;
  address: string;
}

const OperatorChatPage: React.FC = () => {
  /* ------------------------------------------------------------------ */
  /* Tema                                                                */
  /* ------------------------------------------------------------------ */
  useTheme();
  const { enabled: authEnabled, user: signedInUser } = useAuth();

  /* ------------------------------------------------------------------ */
  /* Layout                                                              */
  /* ------------------------------------------------------------------ */
  const [isMobile, setIsMobile] = useState(() => window.innerWidth < 1024);
  const [sidebarCollapsed, setSidebarCollapsed] = useState(
    () => localStorage.getItem('water-crm-sidebar') === 'collapsed'
  );
  const [mobileSidebarOpen, setMobileSidebarOpen] = useState(false);
  const [showClientPanel, setShowClientPanel] = useState(
    () => window.innerWidth >= 1280
  );

  useEffect(() => {
    const onResize = () => {
      setIsMobile(window.innerWidth < 1024);
      setShowClientPanel(window.innerWidth >= 1280);
    };
    window.addEventListener('resize', onResize);
    return () => window.removeEventListener('resize', onResize);
  }, []);

  const toggleSidebar = () => {
    setSidebarCollapsed((current) => {
      const next = !current;
      localStorage.setItem('water-crm-sidebar', next ? 'collapsed' : 'expanded');
      return next;
    });
  };

  /* ------------------------------------------------------------------ */
  /* Notificaciones                                                      */
  /* ------------------------------------------------------------------ */
  const [soundEnabled, setSoundEnabled] = useState(
    () => localStorage.getItem('water-crm-sound') !== 'off'
  );

  const toggleSound = async () => {
    if (isAndroidApp() && soundEnabled && androidPushPreferred()) {
      try { await disableAndroidPush(); }
      catch { setNotice('No se pudieron desactivar los avisos remotos. Inténtalo nuevamente.'); return; }
    }
    setSoundEnabled((current) => {
      const next = !current;
      localStorage.setItem('water-crm-sound', next ? 'on' : 'off');
      return next;
    });
  };

  const enableNotifications = async () => {
    unlockOperatorAudio();
    setSoundEnabled(true);
    localStorage.setItem('water-crm-sound', 'on');
    const permission = await requestNotificationPermission().catch(() => 'denied' as const);
    if (permission === 'granted' && isAndroidApp()) {
      try {
        await enableAndroidPush(true);
        setNotice('Avisos remotos activados. Recibirás una alerta de prueba.');
      } catch {
        setNotice('No se pudo activar Firebase. Comprueba los permisos y vuelve a intentarlo.');
      }
      return;
    }
    if (permission === 'granted' && !isNativeOperatorApp() && 'serviceWorker' in navigator && /Android/i.test(navigator.userAgent)) {
      try {
        const { enableOperatorPush } = await import('../lib/operatorPush');
        await enableOperatorPush();
        setNotice('Avisos push registrados para esta sesión. Enviando una alerta de prueba.');
      } catch {
        setNotice('No se pudo registrar este teléfono para avisos push. Comprueba la sesión y vuelve a activar las notificaciones.');
      }
      return;
    }
    if (permission === 'granted' || permission === 'unsupported') {
      notifyOperator(
        'Notificaciones activadas',
        'El CRM avisará cuando llegue un mensaje nuevo.',
        { enabled: true }
      );
      setNotice('Notificaciones activadas para nuevos mensajes.');
    } else {
      setNotice('El navegador bloqueó las notificaciones. Revisa los permisos del sitio.');
    }
  };

  useEffect(() => {
    window.addEventListener('pointerdown', unlockOperatorAudio, { once: true });
    window.addEventListener('keydown', unlockOperatorAudio, { once: true });
    return () => {
      window.removeEventListener('pointerdown', unlockOperatorAudio);
      window.removeEventListener('keydown', unlockOperatorAudio);
    };
  }, []);

  /* ------------------------------------------------------------------ */
  /* Datos: conversaciones y mensajes                                    */
  /* ------------------------------------------------------------------ */
  const {
    conversations,
    setConversations,
    active,
    setActive,
    counts,
    reload: reloadConversations,
  } = useConversations({
    onNewMessage: (conversation) => {
      const title = conversation.status === 'transferred' ? 'Se necesita un operador' : 'Nuevo mensaje recibido';
      setNotice(title + ' · ' + (conversation.client?.name || 'Cliente'));
      if (isAndroidApp() && androidPushActive()) return;
      notifyOperator(
        title,
        `${conversation.client?.name || 'Cliente'}: ${
          conversation.last_message?.text?.slice(0, 80) || ''
        }`,
        { enabled: soundEnabled, tag: `conv-${conversation.id}` }
      );
    },
  });

  const contactRenamed = (name: string) => {
    if (!active?.client_id) return;
    const update = (conversation: Conversation) => conversation.client_id === active.client_id ? { ...conversation, client: { ...conversation.client, name } } : conversation;
    setConversations(current => current.map(update));
    setActive(update(active));
    setNotice('Nombre actualizado correctamente.');
    void reloadConversations();
  };

  const {
    messages,
    append: appendMessage,
    syncError,
    reload: reloadMessages,
  } = useMessages(active?.id);

  /* ------------------------------------------------------------------ */
  /* Estado de UI                                                        */
  /* ------------------------------------------------------------------ */
  const [mobileView, setMobileView] = useState<MobileView>('chats');
  const [filter, setFilter] = useState<ChatFilter>('all');
  const [channelFilter, setChannelFilter] = useState<ChannelFilter>('all');
  const [intakeOpen, setIntakeOpen] = useState(false);
  const [query, setQuery] = useState('');
  const [text, setText] = useState('');
  const [chatSearch, setChatSearch] = useState('');
  const [searchOpen, setSearchOpen] = useState(false);
  const [attachmentsOpen, setAttachmentsOpen] = useState(false);
  const [attachmentAction, setAttachmentAction] = useState<AttachmentAction>('menu');
  const [invoice, setInvoice] = useState(initialInvoice);
  const [notice, setNotice] = useState('');
  const [quota, setQuota] = useState<any>(null);
  const [team, setTeam] = useState<Array<{ id: number; name: string }>>([]);

  useEffect(() => {
    if (authEnabled) void api.getTeam().then(setTeam).catch(() => setTeam([]));
  }, [authEnabled]);

  const [location] = useState<CompanyLocation>(() =>
    readStored('water-crm-company-location', {
      latitude: '-17.3895',
      longitude: '-66.1568',
      name: 'EPSA El Portillo',
      address: 'Oficina central de atencion',
    })
  );

  useEffect(() => {
    writeStored('water-crm-company-location', location);
  }, [location]);

  useEffect(() => {
    let active = true;
    const loadQuota = async () => {
      try {
        const next = await api.getWhatsAppQuota();
        if (active) setQuota(next);
      } catch {
        if (active) setQuota(null);
      }
    };
    loadQuota();
    const timer = window.setInterval(loadQuota, 60000);
    return () => {
      active = false;
      window.clearInterval(timer);
    };
  }, []);

  /* ------------------------------------------------------------------ */
  /* Efectos sobre la conversación activa                                */
  /* ------------------------------------------------------------------ */
  useEffect(() => {
    if (!active) return;
    setInvoice((current) => ({
      ...current,
      user_name: active.client?.name || current.user_name,
    }));
  }, [active?.id]);

  /* ------------------------------------------------------------------ */
  /* Filtrado de conversaciones                                          */
  /* ------------------------------------------------------------------ */
  const filteredConversations = useMemo(() => {
    const normalized = query.trim().toLowerCase();
    return conversations
      .filter((conversation) => {
        const haystack = `${conversation.client?.name || ''} ${
          conversation.client?.whatsapp_number || ''
        } ${conversation.client?.phone || ''} ${conversation.metadata?.group_name || ''} ${conversation.metadata?.ticket_number || ''} ${conversation.metadata?.service_code || ''}`.toLowerCase();
        const matchesQuery = !normalized || haystack.includes(normalized);
        const matchesFilter =
          filter === 'all' ||
          (filter === 'pending' && ['pending', 'transferred'].includes(conversation.status)) ||
          (filter === 'attention' && requiresAttention(conversation)) ||
          (filter === 'active' && conversation.status === 'active') ||
          (filter === 'closed' &&
            ['closed', 'finished'].includes(conversation.status));
        const matchesChannel = channelFilter === 'all' || conversationChannel(conversation) === channelFilter;
        return matchesQuery && matchesFilter && matchesChannel;
      })
      .sort(
        (left, right) =>
          (filter === 'attention' ? Number(right.priority === 'urgent') - Number(left.priority === 'urgent') : 0)
          || conversationActivityTime(right) - conversationActivityTime(left)
      );
  }, [conversations, filter, channelFilter, query]);

  /* ------------------------------------------------------------------ */
  /* Acciones                                                            */
  /* ------------------------------------------------------------------ */
  const handleSelect = (conversation: Conversation) => {
    setActive(conversation);
    setMobileView('chat');
  };

  const [sendingChats, setSendingChats] = useState<number[]>([]);
  const currentChatId = useRef(active?.id);
  currentChatId.current = active?.id;
  const sendingText = active ? sendingChats.includes(active.id) : false;
  const textRequest = useRef(new Map<number, { id: string; text: string; sending: boolean }>());
  const sendText = async (content = text) => {
    if (!active || !content.trim() || isManualConversation(active)) return;
    const id = active.id;
    const body = content.trim();
    const pending = textRequest.current.get(id);
    if (pending?.sending) return;
    const request = { id: pending?.text === body ? pending.id : crypto.randomUUID(), text: body, sending: true };
    textRequest.current.set(id, request);
    setSendingChats((ids) => [...ids, id]);
    setNotice('');
    try {
      const message = await api.sendOperatorMessage({
        text: body,
        conversation_id: id,
        request_id: request.id,
      });
      textRequest.current.delete(id);
      if (currentChatId.current === id) setText((current) => current === content ? '' : current);
      appendMessage(id, message);
    } catch (error: any) {
      request.sending = false;
      if (currentChatId.current === id) {
        setNotice(error?.response?.data?.message || 'No se confirmó la recepción en el CRM. Vuelve a pulsar enviar para comprobar el mismo intento.');
      }
    } finally {
      setSendingChats((ids) => ids.filter((item) => item !== id));
    }
  };

  const sendAttachment = async (file: File) => {
    if (!active) return;
    if (isManualConversation(active)) return;
    if (file.size > 8 * 1024 * 1024) {
      setNotice('El archivo debe pesar menos de 8 MB.');
      return;
    }
    if (!['image/jpeg', 'image/png', 'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'].includes(file.type)) {
      setNotice('Selecciona una foto JPG/PNG o un documento PDF/Word.');
      return;
    }
    try {
      setNotice('Enviando archivo...');
      await api.sendAttachment(active.id, active.client?.whatsapp_number || '', file);
      setNotice('Archivo enviado correctamente.');
      await reloadMessages();
    } catch (error: any) {
      setNotice(error?.response?.data?.message || error?.response?.data?.error || error?.message || 'No se pudo enviar el archivo.');
    }
  };

  const sendInvoice = async () => {
    if (!active || !invoice.bill_number) return;
    if (isManualConversation(active)) return;
    const calculatedAmount = [
      invoice.basic_rate,
      invoice.tier_11_15,
      invoice.tier_16_20,
      invoice.tier_20_30,
    ]
      .map((value) => Number(value) || 0)
      .reduce((total, value) => total + value, 0);
    const amount =
      invoice.amount || (calculatedAmount ? calculatedAmount.toFixed(2) : '');
    if (!amount) return;
    try {
      await api.sendInvoice(active.id, {
        to: active.client?.whatsapp_number || '',
        ...invoice,
        amount,
      });
      setNotice('Factura PDF enviada correctamente.');
      await reloadMessages();
    } catch (error: any) {
      setNotice(error?.response?.data?.error || error?.message || 'No se pudo enviar la factura.');
    }
  };

  const { recording, start: startRecording, stop: stopRecording } = useVoiceRecorder(
    async (audio) => {
      if (!active) return;
      try {
        await api.sendVoice(active.id, active.client?.whatsapp_number || '', audio);
        await reloadMessages();
      } catch (error: any) {
        setNotice(error?.response?.data?.error || error?.message || 'No se pudo enviar el audio.');
      }
    },
    (message) => setNotice(message)
  );

  const requestClose = async () => {
    if (!active) return;
    if (isManualConversation(active)) return;
    try {
      await api.requestConversationClose(active.id);
      setActive((current) =>
        current
          ? {
              ...current,
              status: 'active',
              context: { ...current.context, closure_state: 'awaiting_confirmation' },
            }
          : current
      );
      setNotice('Se pidió confirmación de cierre al cliente.');
      await reloadMessages();
      await reloadConversations();
    } catch (error: any) {
      setNotice(error?.response?.data?.error || error?.message || 'No se pudo solicitar el cierre.');
    }
  };

  const changeStatus = async (status: 'active' | 'transferred' | 'finished') => {
    if (!active) return;
    try {
      await api.updateConversationStatus(String(active.id), status);
      setActive((current) => (current ? { ...current, status } : current));
      await reloadConversations();
    } catch (error: any) {
      setNotice(error?.response?.data?.error || error?.message || 'No se pudo cambiar el estado.');
    }
  };

  const assignConversation = async (userId: number | null) => {
    if (!active) return;
    try {
      const updated = await api.assignConversation(active.id, userId);
      setActive((current) => current ? { ...current, assigned_to: updated.assigned_to, assigned_user: updated.assigned_user } : current);
      await reloadConversations();
      setNotice(userId ? 'Responsable actualizado.' : 'Conversación sin asignar.');
    } catch (error: any) {
      setNotice(error?.response?.data?.error || 'No se pudo asignar la conversación.');
    }
  };

  const saveInternalNote = async (note: string) => {
    if (!active || !note.trim()) return;
    try {
      await api.addInternalNote(active.id, note);
      setText('');
      await reloadMessages();
    } catch (error: any) {
      setNotice(error?.response?.data?.error || error?.message || 'No se pudo guardar la nota.');
    }
  };

  /* ------------------------------------------------------------------ */
  /* Render                                                              */
  /* ------------------------------------------------------------------ */
  const desktopPadding = isMobile
    ? undefined
    : sidebarCollapsed
    ? SIDEBAR_WIDTH_COMPACT
    : SIDEBAR_WIDTH_EXPANDED;

  return (
    <div className="crm-workspace min-h-screen bg-[var(--color-background)] text-[var(--color-text)]">
      <AdminSidebar
        onOpenIntake={() => setIntakeOpen(true)}
        chatResponsive
        collapsed={sidebarCollapsed}
        onToggle={toggleSidebar}
        mobileOpen={mobileSidebarOpen}
        onCloseMobile={() => setMobileSidebarOpen(false)}
        soundEnabled={soundEnabled}
        onToggleSound={toggleSound}
        counts={counts}
        operator={{ name: signedInUser?.name || 'Equipo EPSA', role: signedInUser?.role === 'admin' ? 'Administración' : signedInUser ? 'Secretaría' : 'Operación', status: 'online' }}
      />

      {isMobile ? (
        <MobileLayout
          mobileView={mobileView}
          setMobileView={setMobileView}
          active={active}
          filteredConversations={filteredConversations}
          onSelect={handleSelect}
          messages={messages}
          syncError={syncError}
          onDraftSent={() => void reloadMessages()}
          text={text}
          setText={setText}
          onSend={() => sendText()}
          sendingText={sendingText}
          onAttachment={sendAttachment}
          query={query}
          setQuery={setQuery}
          filter={filter}
          setFilter={setFilter}
          channelFilter={channelFilter}
          setChannelFilter={setChannelFilter}
          onOpenIntake={() => setIntakeOpen(true)}
          counts={counts}
          chatSearch={chatSearch}
          setChatSearch={setChatSearch}
          searchOpen={searchOpen}
          setSearchOpen={setSearchOpen}
          onEnableNotifications={enableNotifications}
          onRequestClose={requestClose}
          onChangeStatus={changeStatus}
          onInternalNote={saveInternalNote}
          onAssign={assignConversation}
          team={team}
          onOpenMenu={() => setMobileSidebarOpen(true)}
          notice={notice}
          onDismissNotice={() => setNotice('')}
          onContactRenamed={contactRenamed}
        />
      ) : (
        <main
          className="h-[100dvh] min-h-0 overflow-hidden bg-[var(--color-background)] px-3 py-3 transition-all duration-200 md:px-4"
          style={{ paddingLeft: desktopPadding }}
        >
          <div className="mx-auto flex h-full max-w-[1540px] min-h-0 flex-col">
            <header className="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-4 py-3 shadow-[var(--shadow-sm)]">
              <div className="flex items-center gap-3">
                <button
                  type="button"
                  className="flex h-9 w-9 items-center justify-center rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-primary)] md:hidden"
                  onClick={() => setMobileSidebarOpen(true)}
                  aria-label="Abrir menú"
                >
                  <Menu className="h-4 w-4" />
                </button>
                <div className="relative hidden w-[min(32vw,520px)] min-w-0 lg:block">
                  <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--color-text-muted)]" />
                  <input
                    value={query}
                    onChange={(event) => setQuery(event.target.value)}
                    placeholder="Buscar por nombre, teléfono o mensaje..."
                    className="w-full rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] py-2.5 pl-10 pr-3 text-sm text-[var(--color-text)] outline-none placeholder:text-[var(--color-text-muted)] focus:border-[var(--color-primary)]"
                  />
                </div>
              </div>
              <div className="flex items-center gap-2">
                <button type="button" onClick={() => setIntakeOpen(true)} className="flex items-center gap-2 rounded-lg bg-[var(--color-primary)] px-4 py-2.5 text-sm font-bold text-white shadow-[0_12px_24px_rgba(22,199,102,0.25)]">
                  <Plus className="h-4 w-4" />
                  Registrar atención
                </button>
                <button
                  title="Activar notificaciones"
                  onClick={enableNotifications}
                  className="relative flex h-10 w-10 items-center justify-center rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] text-[var(--color-text-muted)] hover:text-[var(--color-primary)]"
                >
                  <Bell className="h-4 w-4" />
                  <span className="absolute right-2 top-2 h-2 w-2 rounded-full bg-danger" />
                </button>
                <div className="flex items-center gap-3 rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-left">
                  <span className="flex h-8 w-8 items-center justify-center rounded-full bg-[var(--color-primary-soft)] text-xs font-black text-[var(--color-primary)]">{(signedInUser?.name || 'EPSA').split(' ').map((part) => part[0]).slice(0, 2).join('').toUpperCase()}</span>
                  <span className="hidden leading-tight md:block">
                    <span className="block text-sm font-bold text-[var(--color-text)]">{signedInUser?.name || 'Equipo EPSA'}</span>
                    <span className="block text-xs text-[var(--color-text-muted)]">{authEnabled ? signedInUser?.role === 'admin' ? 'Administración' : 'Secretaría' : 'Operación'}</span>
                  </span>
                </div>
              </div>
            </header>

            {notice && (
              <div className="mb-4 flex items-start justify-between gap-3 rounded-lg border border-[var(--color-primary-border)] bg-[var(--color-primary-soft)] px-4 py-3 text-sm text-[var(--color-text)]">
                <span>{notice}</span>
                <button
                  type="button"
                  onClick={() => setNotice('')}
                  className="text-xs font-semibold text-[var(--color-primary)]"
                >
                  Cerrar
                </button>
              </div>
            )}

            {quota && quota.status !== 'ok' && (
              <div className={`mb-4 rounded-lg border px-4 py-3 text-sm ${
                quota.status === 'exceeded'
                  ? 'border-[var(--color-danger)] bg-[var(--color-danger)]/10 text-[var(--color-text)]'
                  : quota.status === 'critical'
                    ? 'border-[var(--color-warning)] bg-[var(--color-warning)]/10 text-[var(--color-text)]'
                    : 'border-[var(--color-primary-border)] bg-[var(--color-primary-soft)] text-[var(--color-text)]'
              }`}>
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div className="flex gap-3">
                    <AlertTriangle className={`mt-0.5 h-5 w-5 ${quota.status === 'exceeded' ? 'text-[var(--color-danger)]' : 'text-[var(--color-warning)]'}`} />
                    <div>
                      <p className="font-black">
                        {quota.status === 'exceeded'
                          ? 'Cuota mensual de WhatsApp superada'
                          : quota.status === 'critical'
                            ? 'Cuota de WhatsApp en nivel critico'
                            : 'Cuota de WhatsApp cerca del limite'}
                      </p>
                      <p className="mt-1 text-[var(--color-text-muted)]">
                        Uso estimado: {quota.used} de {quota.limit} mensajes salientes este mes ({quota.percent}%).
                        {quota.status === 'exceeded' ? ' Se bloquearan respuestas automaticas para evitar cargos no planificados.' : ` Restantes: ${quota.remaining}.`}
                      </p>
                    </div>
                  </div>
                  <span className="rounded-full bg-[var(--color-background)] px-3 py-1 text-xs font-black text-[var(--color-text)]">
                    Reinicia {quota.period_end}
                  </span>
                </div>
              </div>
            )}

            <div className="min-h-0 flex-1 overflow-hidden rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-[var(--shadow-md)]">
              <div
                className={`grid h-full min-h-0 grid-rows-[minmax(0,1fr)] ${
                  showClientPanel
                    ? 'grid-cols-[minmax(0,28%)_minmax(0,1fr)_minmax(0,28%)]'
                    : 'grid-cols-[minmax(0,35%)_minmax(0,1fr)]'
                }`}
              >
                <ConversationList
                  conversations={filteredConversations}
                  activeId={active?.id}
                  onSelect={handleSelect}
                  query={query}
                  setQuery={setQuery}
                  filter={filter}
                  setFilter={setFilter}
                  channelFilter={channelFilter}
                  setChannelFilter={setChannelFilter}
                  counts={counts}
                />

                <section className="flex min-h-0 min-w-0 flex-col overflow-hidden bg-[var(--color-chat)]">
                  {active ? (
                    <>
                      <ChatHeader
                        conversation={active}
                        onToggleClientPanel={() => setShowClientPanel((current) => !current)}
                        onToggleSearch={() => setSearchOpen((current) => !current)}
                        onRequestClose={requestClose}
                        onAssignMe={signedInUser ? () => void assignConversation(signedInUser.id) : undefined}
                      />
                      <div className="flex justify-between gap-2 border-b border-[var(--color-border)] bg-[var(--color-surface)] px-4 py-1.5 text-xs">
                        <Link className="font-semibold text-[var(--color-primary)] underline" to={`/admin/tickets?conversation_id=${active.id}&channel=${conversationChannel(active)}`}>Expedientes de esta conversación</Link>
                        {!isManualConversation(active) && <WhatsAppTemplates key={active.id} conversationId={active.id} onSent={() => void reloadMessages()} />}
                        {syncError && <span role="status">Actualización interrumpida. Reintentando…</span>}
                      </div>

                      {searchOpen && (
                        <div className="border-b border-[var(--color-border)] bg-[var(--color-surface)] px-4 py-2">
                          <input
                            autoFocus
                            value={chatSearch}
                            onChange={(event) => setChatSearch(event.target.value)}
                            placeholder="Buscar en el chat"
                            className="w-full rounded-[var(--radius-button)] border border-[var(--color-border)] px-3 py-2 text-sm outline-none focus:border-sky-500"
                          />
                        </div>
                      )}

                      <MessageList
                        messages={messages}
                        conversationId={active.id}
                        searchQuery={chatSearch}
                      />
                      {!isManualConversation(active) && <AgentDraftPanel
                        key={active.id} conversationId={active.id} onSent={() => void reloadMessages()}
                      />}

                      <div className="relative">
                        {isManualConversation(active) ? (
                          <div className="border-t border-[var(--color-border)] bg-[var(--color-surface)] p-3">
                            <div className="flex gap-2">
                              <input value={text} onChange={(event) => setText(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter') void saveInternalNote(text); }} placeholder="Nota interna sobre esta atención" className="min-w-0 flex-1 rounded-md border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]" />
                              <button type="button" disabled={!text.trim()} onClick={() => void saveInternalNote(text)} className="rounded-md bg-[var(--color-primary)] px-3 py-2 text-sm font-semibold text-white disabled:opacity-50">Guardar nota</button>
                            </div>
                            <p className="mt-2 text-xs text-[var(--color-text-muted)]">Nota interna del expediente: no se envía al usuario.</p>
                          </div>
                        ) : <ChatComposer
                          text={text}
                          setText={setText}
                          onSend={() => sendText()}
                          sendingText={sendingText}
                          onAttachment={sendAttachment}
                          onToggleAttachments={() => {
                            setAttachmentAction('menu');
                            setAttachmentsOpen((current) => !current);
                          }}
                          onOpenInvoice={quota?.collections_enabled ? () => {
                            setAttachmentAction('invoice');
                            setAttachmentsOpen(true);
                          } : undefined}
                          onStartRecording={startRecording}
                          onStopRecording={stopRecording}
                          recording={recording}
                        />}

                        {!isManualConversation(active) && attachmentsOpen && (
                          <AttachmentsPopover
                            collectionsEnabled={quota?.collections_enabled === true}
                            action={attachmentAction}
                            setAction={setAttachmentAction}
                            onClose={() => setAttachmentsOpen(false)}
                            active={active}
                            invoice={invoice}
                            setInvoice={setInvoice}
                            onSendInvoice={sendInvoice}
                            onNotice={setNotice}
                          />
                        )}
                      </div>
                    </>
                  ) : (
                    <div className="flex h-full items-center justify-center text-[var(--color-text-muted)]">
                      Selecciona un chat para ver el historial.
                    </div>
                  )}
                </section>

                {showClientPanel && active && (
                  <ClientPanel
                    conversation={active}
                    onClose={() => setShowClientPanel(false)}
                    onRequestClose={requestClose}
                    onAssign={assignConversation}
                    onContactRenamed={contactRenamed}
                  />
                )}
              </div>
            </div>
          </div>
        </main>
      )}
      {intakeOpen && <OfficeIntakeDialog onClose={() => setIntakeOpen(false)} onCreated={async (conversation, ticketNumber) => {
        setIntakeOpen(false);
        setChannelFilter('all');
        setFilter('all');
        setActive(conversation);
        setMobileView('chat');
        setNotice(`Atención registrada. Folio ${ticketNumber}.`);
        await reloadConversations();
      }} />}
    </div>
  );
};

export default OperatorChatPage;
