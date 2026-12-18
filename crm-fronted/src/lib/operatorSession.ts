import { Capacitor, registerPlugin } from '@capacitor/core';

const key = 'water-crm-session';
const OperatorSession = registerPlugin<{ get(): Promise<{ token?: string }>; set(options: { token: string }): Promise<void>; clear(): Promise<void> }>('OperatorSession');

export const currentOperatorToken = () => sessionStorage.getItem(key) || localStorage.getItem(key);

export async function restoreOperatorToken(): Promise<string | null> {
  if (Capacitor.getPlatform() === 'android') {
    const native = await OperatorSession.get();
    if (native.token) { sessionStorage.setItem(key, native.token); return native.token; }
  }
  return currentOperatorToken();
}

export async function rememberOperatorToken(token: string): Promise<void> {
  sessionStorage.setItem(key, token);
  if (Capacitor.getPlatform() === 'android') await OperatorSession.set({ token });
  else localStorage.setItem(key, token);
}

export async function forgetOperatorToken(): Promise<void> {
  sessionStorage.removeItem(key);
  localStorage.removeItem(key);
  if (Capacitor.getPlatform() === 'android') await OperatorSession.clear();
}
