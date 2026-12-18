import { Capacitor } from '@capacitor/core';
import { LocalNotifications } from '@capacitor/local-notifications';
import { PushNotifications } from '@capacitor/push-notifications';
import axios from 'axios';
import { API_BASE_URL } from '../config/api';
import { currentOperatorToken } from './operatorSession';

const endpoint = `${API_BASE_URL}/operator/push/android`;
const channelId = 'epsa-operator-push';
const preference = 'epsa-android-push';
let registeredToken: string | null = null;
let currentSession: string | null = null;
let registration: Promise<void> | null = null;
let notificationsActive = false;
let nextId = 10000;
let listenersReady: Promise<void> | null = null;
let receiveToken: ((token: string) => void) | null = null;
let registrationError: ((error: Error) => void) | null = null;

export const isAndroidApp = () => Capacitor.getPlatform() === 'android';
export const androidPushActive = () => notificationsActive;
export const androidPushPreferred = () => localStorage.getItem(preference) === 'on';

function setupListeners(): Promise<void> {
  if (!listenersReady) listenersReady = (async () => {
    await PushNotifications.addListener('registrationError', () => registrationError?.(new Error('Error al registrar el dispositivo en Firebase.')));
    await PushNotifications.addListener('registration', async ({ value }) => {
      const previous = registeredToken;
      registeredToken = value;
      receiveToken?.(value);
      if (notificationsActive && currentSession && previous !== value) {
        const headers = { Authorization: `Bearer ${currentSession}` };
        try {
          await axios.post(endpoint, { token: value }, { headers });
          if (previous) await axios.delete(endpoint, { data: { token: previous }, headers });
        } catch { notificationsActive = false; }
      }
    });
    await PushNotifications.addListener('pushNotificationReceived', notification => {
      if (!notificationsActive) return;
      void LocalNotifications.schedule({ notifications: [{
        id: nextId++, title: notification.title || 'EPSA CRM', body: notification.body || 'Tienes una alerta nueva.', channelId,
      }] }).catch(() => {});
    });
  })();
  return listenersReady;
}

export async function enableAndroidPush(test = false): Promise<void> {
  if (!isAndroidApp()) return;
  const session = currentOperatorToken();
  if (!session) throw new Error('Inicia sesión para recibir avisos.');
  if (registration) return registration;
  currentSession = session;
  registration = (async () => {
    if ((await PushNotifications.requestPermissions()).receive !== 'granted') throw new Error('Permiso de notificaciones bloqueado.');
    await PushNotifications.createChannel({ id: channelId, name: 'Mensajes y derivaciones EPSA', importance: 5, vibration: true, visibility: 1 });
    await setupListeners();
    if (!registeredToken) {
      await new Promise<void>((resolve, reject) => {
        const finish = (error?: Error) => {
          clearTimeout(timeout);
          receiveToken = null;
          registrationError = null;
          if (error) reject(error); else resolve();
        };
        const timeout = window.setTimeout(() => finish(new Error('Firebase no devolvió el registro.')), 20000);
        receiveToken = () => finish();
        registrationError = finish;
        void PushNotifications.register().catch(finish);
      });
    }
    if (currentSession !== session) throw new Error('La sesión cambió.');
    notificationsActive = true;
    try { await axios.post(endpoint, { token: registeredToken, test }, { headers: { Authorization: `Bearer ${session}` } }); }
    catch (error) { notificationsActive = false; throw error; }
    if (currentSession !== session) throw new Error('La sesión cambió.');
    notificationsActive = true;
    localStorage.setItem(preference, 'on');
  })();
  try { await registration; }
  finally { registration = null; }
}

export async function disableAndroidPush(): Promise<void> {
  if (registration) await registration;
  const session = currentSession || currentOperatorToken();
  const token = registeredToken;
  if (session && token) await axios.delete(endpoint, { data: { token }, headers: { Authorization: `Bearer ${session}` } });
  await PushNotifications.unregister();
  registeredToken = null;
  notificationsActive = false;
  currentSession = null;
  localStorage.setItem(preference, 'off');
}

export function clearAndroidPushSession() {
  notificationsActive = false;
  currentSession = null;
}
