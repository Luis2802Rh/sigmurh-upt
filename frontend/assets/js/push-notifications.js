/**
 * Push notifications FCM — complemento del centro de alertas SIGMURH
 */
import app, { isFirebaseWebEnabled } from './firebase/firebase-config.js';
import { VAPID_KEY } from './firebase/firebase-messaging.js';
import {
  getMessaging,
  getToken,
  onMessage,
  isSupported,
} from 'https://www.gstatic.com/firebasejs/12.13.0/firebase-messaging.js';

const SW_FILE = 'firebase-messaging-sw.js';
const STORAGE_TOKEN_KEY = 'fcm_token_registrado';

const PushNotifications = {
  status: 'unknown',
  messaging: null,
  swRegistration: null,

  async init() {
    if (!localStorage.getItem('token')) {
      return;
    }

    if (!isFirebaseWebEnabled || !app || (window.APP_CONFIG && window.APP_CONFIG.fcmWebEnabled === false)) {
      PushNotifications.status = 'staging_disabled';
      PushNotifications.renderStatusUI();
      return;
    }

    const supported = await PushNotifications.checkSupport();
    if (!supported) {
      PushNotifications.status = 'unsupported';
      PushNotifications.renderStatusUI();
      return;
    }

    try {
      await PushNotifications.registerServiceWorker();
      PushNotifications.messaging = getMessaging(app);
      PushNotifications.bindForegroundHandler();
      await PushNotifications.syncRegistration();
      PushNotifications.renderStatusUI();
    } catch (err) {
      console.warn('Push SIGMURH:', err);
      PushNotifications.status = 'error';
      PushNotifications.renderStatusUI();
    }
  },

  async checkSupport() {
    if (!('Notification' in window) || !('serviceWorker' in navigator)) {
      return false;
    }
    try {
      return await isSupported();
    } catch {
      return false;
    }
  },

  async registerServiceWorker() {
    const swUrl = new URL(SW_FILE, window.location.href).href;
    PushNotifications.swRegistration = await navigator.serviceWorker.register(swUrl, {
      scope: './',
    });
    await navigator.serviceWorker.ready;
    return PushNotifications.swRegistration;
  },

  bindForegroundHandler() {
    if (!PushNotifications.messaging) return;
    onMessage(PushNotifications.messaging, (payload) => {
      const title = payload.notification?.title || payload.data?.title || 'SIGMURH';
      const body =
        payload.notification?.body || payload.data?.body || 'Nueva alerta en el sistema.';

      if (typeof UI !== 'undefined' && UI.showToast) {
        UI.showToast(`${title}: ${body}`, 'info');
      }

      if (typeof Notifications !== 'undefined' && Notifications.fetch) {
        Notifications.fetch();
      }
    });
  },

  getPermissionStatus() {
    if (!('Notification' in window)) return 'unsupported';
    return Notification.permission;
  },

  async syncRegistration() {
    const permission = PushNotifications.getPermissionStatus();
    if (permission === 'denied') {
      PushNotifications.status = 'denied';
      return;
    }
    if (permission === 'default') {
      PushNotifications.status = 'pending';
      await PushNotifications.requestPermissionAndRegister(false);
      return;
    }
    PushNotifications.status = 'granted';
    await PushNotifications.registerTokenIfNeeded();
  },

  async requestPermissionAndRegister(showDeniedToast = true) {
    if (!PushNotifications.messaging || !PushNotifications.swRegistration) {
      await PushNotifications.init();
    }
    if (PushNotifications.status === 'unsupported') {
      if (showDeniedToast && typeof UI !== 'undefined') {
        UI.showToast('Este navegador no admite notificaciones push.', 'info');
      }
      return false;
    }

    let permission = PushNotifications.getPermissionStatus();
    if (permission === 'default') {
      permission = await Notification.requestPermission();
    }

    if (permission !== 'granted') {
      PushNotifications.status = permission === 'denied' ? 'denied' : 'pending';
      PushNotifications.renderStatusUI();
      if (showDeniedToast && permission === 'denied' && typeof UI !== 'undefined') {
        UI.showToast(
          'Las notificaciones push están desactivadas. Puedes activarlas en la configuración del navegador.',
          'info'
        );
      }
      return false;
    }

    PushNotifications.status = 'granted';
    const ok = await PushNotifications.registerTokenIfNeeded();
    PushNotifications.renderStatusUI();
    if (ok && showDeniedToast && typeof UI !== 'undefined') {
      UI.showToast('Notificaciones push activadas en este dispositivo.', 'success');
    }
    return ok;
  },

  async registerTokenIfNeeded() {
    if (!PushNotifications.messaging || !PushNotifications.swRegistration || !VAPID_KEY) {
      return false;
    }
    try {
      const token = await getToken(PushNotifications.messaging, {
        vapidKey: VAPID_KEY,
        serviceWorkerRegistration: PushNotifications.swRegistration,
      });
      if (!token) {
        return false;
      }

      const prev = localStorage.getItem(STORAGE_TOKEN_KEY);
      if (prev === token) {
        await PushNotifications.saveTokenToBackend(token, false);
        return true;
      }

      await PushNotifications.saveTokenToBackend(token, true);
      localStorage.setItem(STORAGE_TOKEN_KEY, token);
      return true;
    } catch (err) {
      console.warn('No se pudo obtener token FCM:', err);
      return false;
    }
  },

  async saveTokenToBackend(token, showToastOnError = true) {
    const payload = {
      token,
      plataforma: 'web',
      dispositivo: PushNotifications.detectDeviceLabel(),
      user_agent: navigator.userAgent.slice(0, 255),
      activo: true,
    };
    try {
      await API.post('/notificaciones/registrar_token.php', payload);
      return true;
    } catch (err) {
      if (showToastOnError && typeof UI !== 'undefined') {
        UI.showToast('No se pudo vincular este dispositivo para alertas push.', 'warning');
      }
      return false;
    }
  },

  async deactivateCurrentToken() {
    const token = localStorage.getItem(STORAGE_TOKEN_KEY);
    if (!token) return;
    try {
      await API.post('/notificaciones/registrar_token.php', { token, activo: false });
    } catch {
      /* silencioso al cerrar sesión */
    }
    localStorage.removeItem(STORAGE_TOKEN_KEY);
  },

  detectDeviceLabel() {
    const ua = navigator.userAgent || '';
    if (/Android/i.test(ua)) return 'Android';
    if (/iPhone|iPad|iPod/i.test(ua)) return 'iOS';
    if (/Windows/i.test(ua)) return 'Windows';
    if (/Mac/i.test(ua)) return 'macOS';
    return 'Navegador';
  },

  statusMessage() {
    switch (PushNotifications.status) {
      case 'granted':
        return 'Las alertas push están activas en este dispositivo.';
      case 'denied':
        return 'Las notificaciones push están desactivadas en el navegador.';
      case 'pending':
        return 'Puedes activar alertas push para recibir avisos fuera de la aplicación.';
      case 'unsupported':
        return 'Este navegador no admite notificaciones push.';
      default:
        return 'Configuración de alertas push.';
    }
  },

  statusIcon() {
    switch (PushNotifications.status) {
      case 'granted':
        return 'bi-bell-fill text-success';
      case 'denied':
        return 'bi-bell-slash text-warning';
      case 'unsupported':
        return 'bi-bell-slash text-muted';
      default:
        return 'bi-bell text-primary';
    }
  },

  renderStatusUI() {
    const host = document.getElementById('pushNotifStatus');
    if (!host) return;

    const btnHtml =
      PushNotifications.status === 'granted'
        ? '<span class="badge bg-success align-self-center">Activo</span>'
        : PushNotifications.status !== 'unsupported'
          ? '<button type="button" class="btn btn-sm btn-primary rounded-pill align-self-center" id="btnEnablePush">Activar</button>'
          : '';

    host.innerHTML =
      '<motion class="d-flex align-items-start gap-3 p-3 bg-light rounded-3 border">'.replace('motion', 'div') +
      '<i class="bi ' +
      PushNotifications.statusIcon() +
      ' fs-4"></i>' +
      '<div class="flex-grow-1">' +
      '<div class="fw-semibold text-dark mb-1">Alertas push</div>' +
      '<p class="small text-muted mb-0">' +
      PushNotifications.statusMessage() +
      '</p></div>' +
      btnHtml +
      '</motion>';

    host.innerHTML = host.innerHTML.replace(/<\/?motion>/g, (m) =>
      m.startsWith('</') ? '</div>' : '<div'
    );

    const btn = document.getElementById('btnEnablePush');
    if (btn) {
      btn.addEventListener('click', () => PushNotifications.requestPermissionAndRegister(true));
    }

    const testContainer = document.getElementById('testPushContainer');
    const testBtn = document.getElementById('btnTestPush');
    if (testContainer && testBtn) {
      if (PushNotifications.status === 'granted') {
        testContainer.classList.remove('d-none');
        // Usamos un flag para evitar múltiples listeners
        if (!testBtn.dataset.bound) {
          testBtn.dataset.bound = 'true';
          testBtn.addEventListener('click', async () => {
            const originalHtml = testBtn.innerHTML;
            testBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Enviando...';
            testBtn.disabled = true;
            try {
              const res = await (typeof API !== 'undefined' ? API.post('/notificaciones/test_push.php') : window.API.post('/notificaciones/test_push.php'));
              if (res && res.success) {
                if (typeof UI !== 'undefined') UI.showToast(res.message, 'success');
              }
            } catch (err) {
              if (typeof UI !== 'undefined') UI.showToast(err.message || 'Error al enviar la notificación', 'error');
            } finally {
              testBtn.innerHTML = originalHtml;
              testBtn.disabled = false;
            }
          });
        }
      } else {
        testContainer.classList.add('d-none');
      }
    }
  },

  showNavHintOnce() {
    if (PushNotifications.status === 'granted' || PushNotifications.status === 'unsupported') {
      return;
    }
    if (sessionStorage.getItem('push_hint_shown')) return;
    sessionStorage.setItem('push_hint_shown', '1');
    if (typeof UI !== 'undefined') {
      UI.showToast('Activa las alertas push desde tu perfil o cuando el navegador lo solicite.', 'info');
    }
  },
};

export default PushNotifications;

window.PushNotifications = PushNotifications;
