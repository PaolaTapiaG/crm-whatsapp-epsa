export const caseTypes = {
  consulta: 'Consulta',
  solicitud: 'Solicitud',
  reclamo: 'Reclamo directo',
  emergencia: 'Emergencia',
} as const;

export const deadlineRules = {
  interruption: 'Interrupción del servicio o alteración grave · 3 días hábiles',
  ordinary: 'Otro reclamo directo · 15 días hábiles',
} as const;

export const ticketStatuses: Record<string, string> = {
  open: 'Abierto',
  assigned: 'Asignado',
  in_progress: 'En atención',
  resolved: 'Resuelto',
  closed: 'Cerrado',
  cancelled: 'Cancelado',
};

export const contactChannels: Record<string, string> = {
  office: 'Oficina',
  paper: 'Formulario escrito',
  phone: 'Llamada',
  sms: 'SMS',
  whatsapp: 'WhatsApp',
  whatsapp_agent: 'WhatsApp',
  whatsapp_voice: 'Llamada de WhatsApp',
  email: 'Correo electrónico',
};

export const attentionActions = {
  review: 'Validar clasificación',
  continue: 'Registrar seguimiento',
  acknowledge: 'Registrar constancia',
  dispatch: 'Registrar derivación técnica',
  resolve: 'Registrar resolución',
  communicate: 'Registrar comunicación',
  close: 'Cerrar expediente',
  reopen: 'Reabrir expediente',
} as const;

export type CaseType = keyof typeof caseTypes;
export type AttentionAction = keyof typeof attentionActions;
export type AttentionEvidence = { at: string; channel: string; reference: string };

export interface AttentionTicket {
  id: number;
  conversation_id: number | null;
  ticket_number: string | null;
  subject: string;
  description: string | null;
  priority: string;
  status: string;
  category: string | null;
  created_at: string;
  resolved_at: string | null;
  closed_at: string | null;
  attention_due_at: string | null;
  client?: { name: string | null; address?: string; phone?: string; whatsapp_number?: string };
  conversation?: { channel: string };
  assignee?: { name: string | null };
  metadata?: {
    source?: string;
    received_at?: string;
    case_type?: CaseType;
    suggested_case_type?: CaseType;
    claim_number?: string;
    service_code?: string;
    address?: string;
    contact_method?: string;
    source_reference?: string;
    response_due_at?: string;
    continued_whatsapp_id?: number;
    deadline_rule?: keyof typeof deadlineRules;
    attention?: {
      reviewed_at?: string;
      communication_due_at?: string;
      resolution_due_at?: string;
      billing_dispute?: boolean;
      acknowledgment?: AttentionEvidence;
      dispatch?: { at: string; area: string; reference: string };
      resolution?: { at: string; outcome: string; findings: string; basis: string; next_steps: string };
      communication?: AttentionEvidence;
    };
  };
  history?: Array<{
    id: number;
    action: string;
    created_at: string;
    user?: { name: string };
    changes?: { phase?: string; reason?: string; at?: string; channel?: string; reference?: string; conversation_id?: number };
  }>;
}

export function boliviaTime(value?: string | null): string {
  if (!value) return '—';
  return new Intl.DateTimeFormat('es-BO', {
    dateStyle: 'medium', timeStyle: 'short', timeZone: 'America/La_Paz',
  }).format(new Date(value));
}

export function boliviaInput(value?: string | null): string {
  if (!value) return '';
  return new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'America/La_Paz',
    year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit',
  }).format(new Date(value)).replace(' ', 'T');
}

export function toBoliviaIso(value: string): string | null {
  return value ? new Date(`${value}-04:00`).toISOString() : null;
}
