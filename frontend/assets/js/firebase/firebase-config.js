import { initializeApp } from "https://www.gstatic.com/firebasejs/12.13.0/firebase-app.js";

/**
 * ============================================================================
 * CONFIGURACIÓN OPCIONAL DE FIREBASE WEB (FCM PUSH) — SIGMURH
 * Ubicación: frontend/assets/js/firebase/firebase-config.js
 * ============================================================================
 * NOTA: Si dejas estos campos vacíos, la plataforma Web funcionará sin errores
 * usando su sistema interno de alertas y notificaciones en tiempo real.
 *
 * ¿Dónde obtener estos datos si deseas activar Push Web en el navegador?
 *   Firebase Console > Configuración del proyecto > Tus apps > App Web (</>)
 *   (Recuerda colocar los mismos datos en `frontend/firebase-messaging-sw.js`
 *   y tu clave pública VAPID en `frontend/assets/js/firebase/firebase-messaging.js`).
 * ============================================================================
 */
const fcmDisabled = typeof window !== "undefined" && window.SIGMURH_DISABLE_FCM_WEB === true;

const defaultFirebaseConfig = {
  apiKey: "",            // <-- COLOCA AQUÍ TU apiKey DE FIREBASE WEB
  authDomain: "",        // <-- COLOCA AQUÍ TU authDomain (ej. "tu-proyecto.firebaseapp.com")
  projectId: "",         // <-- COLOCA AQUÍ TU projectId (ej. "tu-proyecto")
  storageBucket: "",     // <-- COLOCA AQUÍ TU storageBucket (ej. "tu-proyecto.firebasestorage.app")
  messagingSenderId: "", // <-- COLOCA AQUÍ TU messagingSenderId (ej. "123456789012")
  appId: ""              // <-- COLOCA AQUÍ TU appId (ej. "1:123456789012:web:abcdef123456")
};

const customConfig = (typeof window !== "undefined" && window.SIGMURH_FIREBASE_CONFIG && window.SIGMURH_FIREBASE_CONFIG.projectId)
  ? window.SIGMURH_FIREBASE_CONFIG
  : null;

const candidateConfig = customConfig || defaultFirebaseConfig;
const hasValidConfig = Boolean(
  candidateConfig &&
  candidateConfig.apiKey &&
  candidateConfig.projectId &&
  candidateConfig.appId
);

const activeConfig = (!fcmDisabled && hasValidConfig) ? candidateConfig : null;
const app = activeConfig ? initializeApp(activeConfig) : null;

export const isFirebaseWebEnabled = Boolean(app);
export default app;
