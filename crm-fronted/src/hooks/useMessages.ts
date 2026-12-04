import { useCallback, useEffect, useRef, useState } from 'react';
import { api } from '../services/api';
import { mockMessages, type Message } from '../lib/constants';

const demoDataEnabled = String(import.meta.env.VITE_USE_DEMO_DATA || '').toLowerCase() === 'true';
const fallbackMessages = demoDataEnabled ? mockMessages : {};

export const useMessages = (conversationId?: number, pollMs = 2000) => {
  const [messages, setMessages] = useState<Message[]>(() =>
    conversationId ? fallbackMessages[conversationId] ?? [] : []
  );
  const [syncError, setSyncError] = useState(false);
  const requestRef = useRef<AbortController | null>(null);
  const etagRef = useRef<string>();
  const activeId = useRef(conversationId);
  activeId.current = conversationId;

  const load = useCallback(async (id?: number, refresh = false) => {
    if (!id || activeId.current !== id || (requestRef.current && !refresh)) return;
    requestRef.current?.abort();
    const request = new AbortController();
    requestRef.current = request;
    try {
      const result = await api.getOperatorMessages(id, refresh ? undefined : etagRef.current, request.signal);
      if (request.signal.aborted || activeId.current !== id) return;
      setSyncError(false);
      if (result) {
        etagRef.current = result.etag;
        setMessages(result.data.length ? result.data : fallbackMessages[id] ?? []);
      }
    } catch {
      if (!request.signal.aborted && activeId.current === id) setSyncError(true);
    } finally {
      if (requestRef.current === request) requestRef.current = null;
    }
  }, []);

  useEffect(() => {
    etagRef.current = undefined;
    setMessages(conversationId ? fallbackMessages[conversationId] ?? [] : []);
    setSyncError(false);
    if (!conversationId) return;
    const sync = () => { if (!document.hidden) void load(conversationId); };
    sync();
    const timer = window.setInterval(sync, pollMs);
    document.addEventListener('visibilitychange', sync);
    return () => {
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange', sync);
      requestRef.current?.abort();
      requestRef.current = null;
    };
  }, [conversationId, load, pollMs]);

  function append(id: number, message: Message) {
    if (activeId.current !== id) return;
    setMessages((current) => current.some((item) => item.id === message.id) ? current : [...current, message]);
    void load(id, true);
  }

  return { messages, setMessages, syncError, append, reload: () => load(conversationId, true) };
};
