import axios from 'axios';
import { API_BASE_URL } from '../config/api';

export async function enableOperatorPush() {
  await navigator.serviceWorker.register('/operator-push.js');
  const registration = await navigator.serviceWorker.ready;
  const { data } = await axios.get(API_BASE_URL + '/operator/push/key');
  const key = Uint8Array.from(atob(data.key.replace(/-/g, '+').replace(/_/g, '/')), c => c.charCodeAt(0));
  const subscription = await registration.pushManager.getSubscription() ||
    await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
  await axios.post(API_BASE_URL + '/operator/push', subscription.toJSON());
}
