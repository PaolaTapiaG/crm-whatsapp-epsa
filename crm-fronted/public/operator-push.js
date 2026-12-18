self.addEventListener('push', event => {
  const data = event.data?.json() || {};
  event.waitUntil(self.registration.showNotification('EPSA CRM', {
    body: data.kind === 'test' ? 'Aviso de prueba. Las notificaciones de EPSA están activas.' :
      data.kind === 'transfer' ? 'La IA ha transferido una atención al operador.' : 'Hay un nuevo mensaje en la bandeja.',
    tag: data.tag, vibrate: [200, 80, 200], silent: false
  }));
});
self.addEventListener('notificationclick', event => {
  event.notification.close();
  event.waitUntil(clients.openWindow('/admin/operator'));
});
