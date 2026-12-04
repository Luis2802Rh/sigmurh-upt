/**
 * Configuración Global Multi-Entorno del Frontend Web (SIGMURH)
 *
 * Detecta automáticamente el dominio y la subcarpeta donde esté alojado el proyecto
 * (por ejemplo `http://localhost/sigmurh` o en la raíz `https://tudominio.com`),
 * sin necesidad de escribir URLs fijas en el código.
 */

(function() {
    const hostname = (window.location.hostname || '').toLowerCase();
    const isLocal = hostname === 'localhost'
        || hostname === '127.0.0.1'
        || hostname === '::1'
        || hostname.startsWith('192.168.')
        || hostname.startsWith('10.');

    const isStaging = !isLocal && window.SIGMURH_FORCE_ENV === 'staging';
    const isProduction = !isLocal && !isStaging;
    const environment = isLocal ? 'development' : (isStaging ? 'staging' : 'production');

    // Detección dinámica de carpeta base ('' en raíz del servidor o '/carpeta' en local)
    let APP_FOLDER = '';
    const path = window.location.pathname || '';
    const frontendIndex = path.indexOf('/frontend');
    if (frontendIndex !== -1) {
        APP_FOLDER = path.substring(0, frontendIndex);
    }

    const APP_URL = window.location.origin + APP_FOLDER;
    const API_BASE_URL = APP_URL + '/api/services';
    const UPLOADS_BASE_URL = APP_URL + '/uploads';
    const API_UPLOADS_BASE_URL = APP_URL + '/api/uploads';

    const fcmWebDisabledExplicitly = window.SIGMURH_DISABLE_FCM_WEB === true;

    window.APP_CONFIG = {
        environment: environment,
        envProfile: isLocal ? 'local_dev' : (isStaging ? 'staging_env' : 'production_env'),
        isLocal: isLocal,
        isStaging: isStaging,
        isProduction: isProduction,
        debugMode: isLocal || isStaging,
        fcmWebEnabled: !fcmWebDisabledExplicitly,
        appFolder: APP_FOLDER,
        appUrl: APP_URL,
        apiBaseUrl: API_BASE_URL,
        uploadsBaseUrl: UPLOADS_BASE_URL,
        apiUploadsBaseUrl: API_UPLOADS_BASE_URL,
        getImageUrl: function(imgPath) {
            if (!imgPath) return '';
            const raw = String(imgPath).trim();
            if (raw.startsWith('http://') || raw.startsWith('https://') || /^data:image\/(png|jpeg|jpg|webp|gif);base64,/i.test(raw)) {
                return raw;
            }
            const cleanPath = raw.startsWith('/') ? raw.substring(1) : raw;
            return `${APP_URL}/${cleanPath}`;
        }
    };
    window.getImageUrl = window.APP_CONFIG.getImageUrl;
})();
