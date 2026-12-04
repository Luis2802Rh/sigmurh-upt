/* eslint-disable no-undef */
/**
 * ============================================================================
 * SERVICE WORKER DE NOTIFICACIONES PUSH (FCM) — SIGMURH
 * Ubicación: frontend/firebase-messaging-sw.js
 * ============================================================================
 * Si deseas habilitar notificaciones push en segundo plano en el navegador,
 * rellena `firebaseConfig` abajo con los mismos datos públicos de tu App Web
 * que pusiste en `frontend/assets/js/firebase/firebase-config.js`.
 * Si lo dejas vacío, el Service Worker permanece inactivo sin lanzar errores.
 * ============================================================================
 */
importScripts('https://www.gstatic.com/firebasejs/12.13.0/firebase-app-compat.js');
importScripts('https://www.gstatic.com/firebasejs/12.13.0/firebase-messaging-compat.js');

const firebaseConfig = {
  apiKey: '',            // <-- COLOCA AQUÍ TU apiKey DE FIREBASE WEB
  authDomain: '',        // <-- COLOCA AQUÍ TU authDomain (ej. 'tu-proyecto.firebaseapp.com')
  projectId: '',         // <-- COLOCA AQUÍ TU projectId (ej. 'tu-proyecto')
  storageBucket: '',     // <-- COLOCA AQUÍ TU storageBucket
  messagingSenderId: '', // <-- COLOCA AQUÍ TU messagingSenderId
  appId: '',             // <-- COLOCA AQUÍ TU appId
};

if (firebaseConfig.apiKey && firebaseConfig.projectId && firebaseConfig.appId) {
  firebase.initializeApp(firebaseConfig);
  const messaging = firebase.messaging();

  messaging.onBackgroundMessage((payload) => {
    const title = payload.notification?.title || payload.data?.title || 'SIGMURH';
    const body =
      payload.notification?.body || payload.data?.body || 'Tienes una nueva alerta operativa.';

    const options = {
      body,
      icon: 'assets/img/logo.png',
      badge: 'assets/img/logo.png',
      tag: payload.data?.event || payload.data?.tipo || 'sigmurh-alert',
      data: {
        url: payload.data?.url || payload.fcmOptions?.link || 'notificaciones.html',
        ...(payload.data || {}),
      },
    };

    return self.registration.showNotification(title, options);
  });
}

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const target = event.notification.data?.url || 'notificaciones.html';
  const baseScope = (self.registration && self.registration.scope) ? self.registration.scope : self.location.origin;
  const url = new URL(target, baseScope).href;

  event.waitUntil(
    clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientList) => {
      for (const client of clientList) {
        if (client.url.includes(self.location.pathname.replace(/firebase-messaging-sw\.js.*/, ''))) {
          client.focus();
          if ('navigate' in client) {
            return client.navigate(url);
          }
          return undefined;
        }
      }
      return clients.openWindow(url);
    })
  );
});
