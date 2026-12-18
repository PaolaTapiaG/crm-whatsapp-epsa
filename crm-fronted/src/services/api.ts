
import axios from 'axios';
import { ApiResponse, DashboardIaStatus, DashboardIntent, DashboardMessage, DashboardStats, HealthStatus } from '../types';
import { API_BASE_URL } from '../config/api';
import type { CrmUser } from '../types/auth';
import type { Conversation, Message } from '../lib/constants';
import type { AttentionAction, AttentionTicket } from '../lib/attention';
import { currentOperatorToken, forgetOperatorToken, rememberOperatorToken, restoreOperatorToken } from '../lib/operatorSession';

const V1_URL = API_BASE_URL;
axios.defaults.timeout = 30000;
const storedToken = currentOperatorToken();
if (storedToken) axios.defaults.headers.common.Authorization = `Bearer ${storedToken}`;

const wait = (milliseconds: number) => new Promise((resolve) => setTimeout(resolve, milliseconds));

async function requestWithRetry<T>(request: () => Promise<T>, attempts = 3): Promise<T> {
  let lastError: unknown;
  for (let attempt = 0; attempt < attempts; attempt += 1) {
    try {
      return await request();
    } catch (error) {
      lastError = error;
      if (attempt < attempts - 1) await wait(1500 * (attempt + 1));
    }
  }
  throw lastError;
}

async function privateGet<T>(path: string, etag?: string, signal?: AbortSignal) {
  const response = await axios.get(`${V1_URL}/${path}`, {
    timeout: 8000,
    signal,
    headers: etag ? { 'If-None-Match': etag } : undefined,
    validateStatus: (status) => status === 200 || status === 304,
  });
  if (response.status === 304) return null;

  return {
    etag: typeof response.headers.etag === 'string' ? response.headers.etag : undefined,
    data: Array.isArray(response.data?.data) ? response.data.data as T[] : [],
  };
}

export interface AgentDraft {
  id: number;
  body: string;
  status: 'pending' | 'sending' | 'sent' | 'discarded' | 'uncertain';
  reason: string | null;
  updated_at: string;
}

export const api = {
  async updateClientName(id: number, name: string) {
    return (await axios.patch(`${V1_URL}/clients/${id}`, { name })).data.data;
  },
  async getAttentionTickets(params: Record<string, number | string>): Promise<{ data: AttentionTicket[]; current_page: number; last_page: number; total: number }> {
    return (await axios.get(`${V1_URL}/tickets`, { params })).data.data;
  },

  async getAttentionTicket(id: number): Promise<AttentionTicket> {
    return (await axios.get(`${V1_URL}/tickets/${id}`)).data.data;
  },

  async updateTicketAttention(id: number, action: AttentionAction, fields: Record<string, string | boolean | null>): Promise<AttentionTicket> {
    return (await axios.patch(`${V1_URL}/tickets/${id}/attention/${action}`, fields)).data.data;
  },

  async createTicketFromChat(id: number, fields: { subject: string; description: string; received_at: string | null }): Promise<AttentionTicket> {
    return (await axios.post(`${V1_URL}/operator/conversation/${id}/ticket`, fields)).data.data;
  },

  async getAgentDrafts(conversationId: number): Promise<AgentDraft[]> {
    const response = await axios.get(`${V1_URL}/drafts`, { params: { conversation_id: conversationId } });
    return response.data.data;
  },

  async resolveAgentDraft(id: number, approve: boolean, text?: string) {
    return axios.post(`${V1_URL}/drafts/${id}/${approve ? 'approve' : 'discard'}`, text === undefined ? {} : { text });
  },
  async createOfficeIntake(input: {
    client_id?: number;
    name?: string;
    phone?: string;
    source: 'office' | 'paper' | 'phone' | 'sms';
    paper_reference?: string;
    source_reference?: string;
    claim_number?: string;
    received_at?: string;
    service_code?: string;
    address?: string;
    case_type: 'consulta' | 'solicitud' | 'reclamo' | 'emergencia';
    deadline_rule?: 'interruption' | 'ordinary';
    response_due_at?: string;
    contact_method: 'office' | 'phone' | 'sms' | 'whatsapp';
    subject: string;
    description: string;
    category: string;
    priority: 'low' | 'normal' | 'high' | 'urgent';
  }): Promise<{ conversation: Conversation; ticket: { id: number; ticket_number: string } }> {
    const response = await axios.post(`${V1_URL}/operator/intake`, input);
    return response.data.data;
  },
  async getAuthSession(): Promise<{ enabled: boolean; user: CrmUser | null }> {
    const token = await restoreOperatorToken();
    if (token) axios.defaults.headers.common.Authorization = `Bearer ${token}`;
    let response;
    try { response = await axios.get(`${V1_URL}/auth/session`, { timeout: 12000 }); }
    catch (error) {
      if (axios.isAxiosError(error) && error.response?.status === 401) {
        await forgetOperatorToken();
        delete axios.defaults.headers.common.Authorization;
      }
      throw error;
    }
    if (typeof response.data?.enabled !== 'boolean') {
      throw new Error('Respuesta de sesión inválida');
    }
    return response.data;
  },

  async login(email: string, password: string): Promise<CrmUser> {
    const response = await axios.post(`${V1_URL}/auth/login`, { email, password });
    const token = response.data.token as string;
    await rememberOperatorToken(token);
    axios.defaults.headers.common.Authorization = `Bearer ${token}`;
    return response.data.user as CrmUser;
  },

  async logout(): Promise<void> {
    try {
      await axios.post(`${V1_URL}/auth/logout`);
    } finally {
      await forgetOperatorToken();
      delete axios.defaults.headers.common.Authorization;
    }
  },

  async getUsers(): Promise<CrmUser[]> {
    const response = await axios.get(`${V1_URL}/auth/users`);
    return response.data.data;
  },

  async getTeam(): Promise<Array<{ id: number; name: string; role: string }>> {
    const response = await axios.get(`${V1_URL}/auth/team`);
    return response.data.data;
  },

  async assignConversation(conversationId: number, userId: number | null) {
    const response = await axios.post(`${V1_URL}/operator/conversation/${conversationId}/assign`, { user_id: userId });
    return response.data.data;
  },

  async createUser(input: { name: string; email: string; password: string; role: 'admin' | 'secretary' }): Promise<CrmUser> {
    const response = await axios.post(`${V1_URL}/auth/users`, input);
    return response.data.data;
  },

  async getAudit(): Promise<Array<{ id: number; action: string; created_at: string; user?: { name: string }; details?: { status?: number } }>> {
    const response = await axios.get(`${V1_URL}/auth/audit`);
    return response.data.data;
  },
  async sendMessage(phoneNumber: string, message: string, sessionId?: string): Promise<ApiResponse> {
    try {
      const response = await axios.post(`${V1_URL}/whatsapp/webhook`, {
        from: phoneNumber,
        text: message,
        session_id: sessionId || `wa-${phoneNumber}`
      });
      return { success: true, data: response.data.data ?? response.data };
    } catch (error: any) {
      console.error('Error sending message:', error);
      return {
        success: false,
        error: error.message || 'Error sending message'
      };
    }
  },

  async checkHealth(): Promise<HealthStatus> {
    try {
      const response = await requestWithRetry(() => axios.get(`${V1_URL}/whatsapp/status`));
      return { success: Boolean(response.data?.success), backend: 'connected', data: response.data };
    } catch (error: any) {
      return {
        success: false,
        backend: 'disconnected',
        data: { error: error.message }
      };
    }
  },

  async getWhatsAppQuota() {
    const response = await requestWithRetry(() => axios.get(`${V1_URL}/whatsapp/quota`));
    return response.data.data;
  },

  async updateWhatsAppProfile(profile: { about: string; address: string; description: string; website?: string; email?: string; vertical?: string }, photo?: File) {
    const form = new FormData();
    form.append('about', profile.about);
    form.append('address', profile.address);
    form.append('description', profile.description);
    if (profile.website) form.append('website', profile.website);
    if (profile.email) form.append('email', profile.email);
    if (profile.vertical) form.append('vertical', profile.vertical);
    if (photo) form.append('photo', photo);
    const response = await axios.post(`${V1_URL}/whatsapp/business-profile`, form, { timeout: 60000 });
    return response.data;
  },

  async getWhatsAppProfile() {
    const response = await axios.get(`${V1_URL}/whatsapp/business-profile`);
    return response.data?.data ?? response.data;
  },

  async getDashboardStats(): Promise<DashboardStats> {
    const response = await requestWithRetry(() => axios.get(`${V1_URL}/dashboard/stats`));
    return response.data.data;
  },

  async getRecentDashboardMessages(limit = 12): Promise<DashboardMessage[]> {
    const response = await requestWithRetry(() => axios.get(`${V1_URL}/dashboard/recent-messages`, { params: { limit } }));
    return response.data.data;
  },

  async getTopIntents(): Promise<DashboardIntent[]> {
    const response = await requestWithRetry(() => axios.get(`${V1_URL}/dashboard/top-intents`));
    return response.data.data;
  },

  async getIaStatus(): Promise<DashboardIaStatus> {
    const response = await requestWithRetry(() => axios.get(`${V1_URL}/dashboard/ia-status`));
    return response.data.data;
  },

  async getAdminResource(resource: 'clients' | 'conversations' | 'tickets', params: Record<string, string | number> = {}) {
    const response = await requestWithRetry(() => axios.get(`${V1_URL}/${resource}`, { params }));
    return response.data.data;
  },

  async getAdminIntents() {
    const response = await requestWithRetry(() => axios.get(`${V1_URL}/intents`, { params: { per_page: 100 } }));
    return response.data.data;
  },

  async getConversationMessages(id: string) {
    const response = await requestWithRetry(() => axios.get(`${V1_URL}/conversations/${id}/messages`));
    return response.data.data;
  },

  async updateConversationStatus(id: string, status: 'active' | 'transferred' | 'finished') {
    const response = await axios.patch(`${V1_URL}/conversations/${id}/status`, { status });
    return response.data;
  },

  async deleteConversation(id: string) {
    const response = await axios.delete(`${V1_URL}/conversations/${id}`);
    return response.data;
  },

  async getOperatorConversations(etag?: string) {
    return privateGet<Conversation>('operator/pending', etag);
  },

  async getOperatorMessages(id: number, etag?: string, signal?: AbortSignal) {
    return privateGet<Message>(`operator/conversation/${id}/messages`, etag, signal);
  },

  async sendOperatorMessage(payload: { text: string; conversation_id: number; request_id: string }): Promise<Message> {
    const response = await axios.post(`${V1_URL}/operator/send-message`, payload, { timeout: 12000 });
    return response.data.data;
  },

  async addInternalNote(conversationId: number, text: string) {
    const response = await axios.post(`${V1_URL}/operator/conversation/${conversationId}/note`, { text });
    return response.data;
  },

  async requestConversationClose(conversationId: number) {
    const response = await axios.post(`${V1_URL}/operator/conversation/${conversationId}/request-close`);
    return response.data;
  },

  async sendQr(conversationId: number, to: string, file: File) {
    const form = new FormData();
    form.append('to', to); form.append('qr', file);
    const response = await axios.post(`${V1_URL}/operator/conversation/${conversationId}/qr`, form);
    return response.data;
  },

  async sendVoice(conversationId: number, to: string, file: File) {
    const form = new FormData();
    form.append('to', to);
    form.append('audio', file);
    const response = await axios.post(`${V1_URL}/operator/conversation/${conversationId}/voice`, form);
    return response.data;
  },

  async sendAttachment(conversationId: number, to: string, file: File) {
    const form = new FormData(); form.append('to', to); form.append('file', file);
    const response = await axios.post(`${V1_URL}/operator/conversation/${conversationId}/attachment`, form);
    return response.data;
  },

  async getMedia(mediaId: string): Promise<Blob> {
    const response = await axios.get(`${V1_URL}/operator/media/${encodeURIComponent(mediaId)}`, { responseType: 'blob' });
    return response.data;
  },

  async sendContact(conversationId: number, payload: { to: string; contact_name: string; contact_phone: string }) {
    const response = await axios.post(`${V1_URL}/operator/conversation/${conversationId}/contact`, payload);
    return response.data;
  },

  async forwardMessage(payload: { to: string; text: string }) {
    const response = await axios.post(`${V1_URL}/operator/forward-message`, payload);
    return response.data;
  },

  async deleteMessage(id: number) {
    const response = await axios.delete(`${V1_URL}/messages/${id}`);
    return response.data;
  },

  async reviewPayment(messageId: number, status: 'approved' | 'rejected') {
    const response = await axios.patch(`${V1_URL}/operator/payment/${messageId}`, { status });
    return response.data;
  },

  async sendInvoice(conversationId: number, payload: Record<string, string>) {
    const response = await axios.post(`${V1_URL}/operator/conversation/${conversationId}/invoice`, payload);
    return response.data;
  },

  async sendLocation(conversationId: number, payload: { to: string; latitude: string; longitude: string; name: string; address: string }) {
    const response = await axios.post(`${V1_URL}/operator/conversation/${conversationId}/location`, payload);
    return response.data;
  },

  async sendBroadcast(payload: { recipients: string[]; text: string; image?: File | null }) {
    const form = new FormData();
    payload.recipients.forEach((recipient) => form.append('recipients[]', recipient));
    form.append('text', payload.text);
    if (payload.image) form.append('image', payload.image);
    const response = await axios.post(`${V1_URL}/operator/broadcast`, form);
    return response.data;
  }
};
