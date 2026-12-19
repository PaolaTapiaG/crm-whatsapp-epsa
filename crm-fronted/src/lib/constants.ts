export type ChatFilter = 'all' | 'pending' | 'attention' | 'active' | 'closed';
export type ChannelFilter = 'all' | 'whatsapp' | 'office' | 'paper' | 'phone' | 'sms';
export type MobileView = 'chats' | 'chat' | 'tools';
export type ConversationStatus = 'active' | 'pending' | 'transferred' | 'finished' | 'closed';

export interface Conversation {
  id: number;
  client_id?: number;
  status: ConversationStatus;
  priority: string;
  channel?: string;
  ai_mode?: 'AI_AUTO' | 'AI_ASSIST' | 'HUMAN_TAKEOVER' | 'WAITING_USER' | 'WAITING_INTERNAL';
  assigned_to?: number | string | null;
  assigned_user?: { id: number; name: string } | null;
  open_tickets_count?: number;
  unread_count?: number;
  latest_inbound_id?: number | null;
  tags?: string[];
  updated_at?: string;
  metadata?: { group_name?: string; is_group?: boolean; source?: 'office' | 'paper' | 'phone' | 'sms'; paper_reference?: string; source_reference?: string; claim_number?: string; ticket_number?: string; received_at?: string; service_code?: string; address?: string; case_type?: string; response_due_at?: string; attention_due_at?: string; contact_method?: string };
  context?: {
    closure_state?: 'none' | 'awaiting_confirmation' | 'closed';
    close_reason?: string;
    waiting_since?: string;
  };
  client?: {
    name?: string;
    whatsapp_number?: string | null;
    phone?: string | null;
    address?: string;
    email?: string;
    segment?: string;
    zone?: string;
    verified?: string;
    metadata?: Record<string, string>;
  };
  last_message?: { id?: number; sender?: string; text: string; created_at?: string };
}

export interface Message {
  id: number;
  sender: string;
  sender_type?: 'customer' | 'ai' | 'operator' | 'system';
  text: string;
  content?: string;
  internal?: boolean;
  metadata?: {
    kind?: string;
    media_url?: string;
    media_id?: string;
    media_type?: 'image' | 'document' | 'audio';
    filename?: string;
    payment_status?: string;
    path?: string;
    transcript?: string;
    image_description?: string;
    voice_reply?: string;
    delivery_status?: string;
    delivery_reason?: string;
    delivery_errors?: Array<{ code?: number }>;
  };
  created_at: string;
  updated_at?: string;
}

export interface SidebarCounts {
  all: number;
  pending: number;
  attention: number;
  active: number;
  closed: number;
}

export const quickReplies = [
  'Su pago esta en revision por el operador, espere unos minutos antes de recibir su factura.',
  'Gracias por contactarnos. Un operador revisara su solicitud.',
  'Por favor envie una foto clara del comprobante de pago por QR.',
  'Necesitamos su nombre completo para continuar con el menu de atencion.',
];

export const emojis = ['😀', '👍', '🙏', '💧', '✅', '📄', '💳', '⚠️'];
export const stickers = ['💧', '🚰', '🙏', '✅'];

export const templates = [
  {
    name: 'Corte programado',
    text: 'Aviso EPSA El Portillo: manana se realizara un corte programado por mantenimiento de canerias. Restableceremos el servicio lo antes posible.',
  },
  {
    name: 'Problema de canerias',
    text: 'Aviso EPSA El Portillo: existe un problema con las canerias en su zona. Nuestro equipo tecnico ya esta atendiendo el caso.',
  },
  {
    name: 'Pago recibido',
    text: 'Recibimos su comprobante. Su pago esta en revision por el operador, espere unos minutos antes de recibir su factura.',
  },
];

export const initialInvoice = {
  bill_number: '',
  user_name: '',
  previous_reading: '',
  current_reading: '',
  consumption: '',
  basic_rate: '',
  tier_11_15: '',
  tier_16_20: '',
  tier_20_30: '',
  amount: '',
  amount_literal: '',
  day: '',
  month: '',
  year: '2026',
};

export const invoiceLabels: Record<keyof typeof initialInvoice, string> = {
  bill_number: 'Numero de recibo',
  user_name: 'Nombre del usuario',
  previous_reading: 'Lectura anterior m3',
  current_reading: 'Lectura actual m3',
  consumption: 'Consumo m3',
  basic_rate: 'Tarifa basica 10 m3',
  tier_11_15: '11 a 15 m3',
  tier_16_20: '16 a 20 m3',
  tier_20_30: '20 a 30 m3',
  amount: 'Total Bs.',
  amount_literal: 'Monto literal',
  day: 'Dia',
  month: 'Mes',
  year: 'Ano',
};

export const conversationActivityTime = (conversation: Conversation): number => {
  const activity = conversation.last_message?.created_at || conversation.updated_at;
  const timestamp = activity ? Date.parse(activity) : 0;
  return Number.isNaN(timestamp) ? 0 : timestamp;
};

export const messageDay = (value: string) =>
  new Date(value).toLocaleDateString('es-BO', {
    year: 'numeric',
    month: 'long',
    day: 'numeric',
  });

export const mockConversations: Conversation[] = [
  {
    id: -101,
    status: 'active',
    priority: 'high',
    channel: 'WhatsApp',
    ai_mode: 'AI_ASSIST',
    assigned_to: 'María',
    unread_count: 2,
    tags: ['Fuga', 'P1'],
    updated_at: new Date().toISOString(),
    client: {
      name: 'Contacto de demostración A',
      segment: 'Cliente activo',
    },
    last_message: {
      id: 501,
      sender: 'user',
      text: '¿Cuándo se restablecerá el servicio?',
      created_at: new Date().toISOString(),
    },
  },
  {
    id: -102,
    status: 'transferred',
    priority: 'normal',
    channel: 'WhatsApp',
    ai_mode: 'HUMAN_TAKEOVER',
    assigned_to: 'Luis',
    unread_count: 1,
    tags: ['Saldo', 'Secretaría'],
    updated_at: new Date(Date.now() - 42 * 60 * 1000).toISOString(),
    client: {
      name: 'Contacto de demostración B',
      segment: 'Prospecto',
    },
    last_message: {
      id: 502,
      sender: 'user',
      text: 'Quisiera conocer el horario de atención.',
      created_at: new Date(Date.now() - 42 * 60 * 1000).toISOString(),
    },
  },
  {
    id: -103,
    status: 'active',
    priority: 'normal',
    channel: 'WhatsApp',
    ai_mode: 'AI_AUTO',
    assigned_to: 'Carolina',
    unread_count: 3,
    tags: ['Medidor'],
    updated_at: new Date(Date.now() - 75 * 60 * 1000).toISOString(),
    client: {
      name: 'Contacto de demostración C',
      segment: 'Empresa',
    },
    last_message: {
      id: 503,
      sender: 'user',
      text: 'Quiero registrar una fuga.',
      created_at: new Date(Date.now() - 75 * 60 * 1000).toISOString(),
    },
  },
  {
    id: -104,
    status: 'finished',
    priority: 'low',
    channel: 'WhatsApp',
    ai_mode: 'WAITING_USER',
    assigned_to: 'María',
    tags: ['Pago'],
    updated_at: new Date(Date.now() - 22 * 60 * 60 * 1000).toISOString(),
    client: {
      name: 'Contacto de demostración D',
      segment: 'Soporte',
    },
    last_message: {
      id: 504,
      sender: 'bot',
      text: 'La solicitud ya fue atendida.',
      created_at: new Date(Date.now() - 22 * 60 * 60 * 1000).toISOString(),
    },
  },
];

export const mockMessages: Record<number, Message[]> = {
  [-101]: [
    {
      id: 1,
      sender: 'user',
      sender_type: 'customer',
      text: 'Buenos días. Cuándo vuelve el suministro?',
      created_at: new Date(Date.now() - 8 * 60 * 1000).toISOString(),
    },
    {
      id: 2,
      sender: 'bot',
      sender_type: 'ai',
      text: 'Gracias por comunicarte con la EPSA.',
      created_at: new Date(Date.now() - 7 * 60 * 1000).toISOString(),
    },
    {
      id: 3,
      sender: 'user',
      sender_type: 'customer',
      text: '¿Puedes indicar el sector para registrar tu aviso?',
      created_at: new Date(Date.now() - 4 * 60 * 1000).toISOString(),
    },
    {
      id: 4,
      sender: 'human',
      sender_type: 'operator',
      text: 'Es el sector de demostración.',
      created_at: new Date(Date.now() - 2 * 60 * 1000).toISOString(),
    },
  ],
};
