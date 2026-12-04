import type { Conversation } from './constants';

export const initials = (name?: string | null): string =>
  (name || 'C')
    .split(' ')
    .filter(Boolean)
    .map((p) => p[0])
    .slice(0, 2)
    .join('')
    .toUpperCase();

export const timeHHMM = (value?: string): string => {
  if (!value) return '';
  return new Date(value).toLocaleTimeString('es-BO', {
    hour: '2-digit',
    minute: '2-digit',
  });
};

export const truncate = (value: string, max = 28): string =>
  value.length > max ? value.slice(0, max) + '…' : value;

export const phoneHref = (value?: string | null): string | undefined => {
  const digits = (value || '').replace(/\D/g, '');
  if (!digits) return undefined;
  const international = (value || '').trim().startsWith('+') || digits.startsWith('591');
  return `tel:${international ? '+' : ''}${digits}`;
};

export const conversationChannel = (conversation: Conversation): string =>
  conversation.channel === 'office' && conversation.metadata?.source === 'paper'
    ? 'paper'
    : conversation.channel || 'whatsapp';

export const isManualConversation = (conversation: Conversation): boolean =>
  conversationChannel(conversation) !== 'whatsapp';

export const requiresAttention = (conversation: Conversation): boolean =>
  ['high', 'urgent'].includes(conversation.priority) &&
  ['active', 'pending', 'transferred'].includes(conversation.status);

export const channelLabel = (conversation: Conversation): string => ({
  whatsapp: 'WhatsApp', office: 'Oficina', paper: 'Formulario escrito',
  phone: 'Llamada', sms: 'SMS',
}[conversationChannel(conversation)] || 'Otro canal');
