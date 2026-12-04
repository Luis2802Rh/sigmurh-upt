/**
 * API communication utility (SIGMURH)
 * Maneja autenticación Bearer, renovación segura con bloqueo intra/inter-pestaña
 * y diferenciación estricta entre 401, 403, errores de servidor y fallos de red.
 */

const API_BASE_URL = window.APP_CONFIG ? window.APP_CONFIG.apiBaseUrl : (window.location.origin + '/api/services');

const API = {
  // Dictionary to store AbortControllers
  controllers: {},
  _isRefreshing: false,
  _refreshSubscribers: [],
  _REFRESH_LOCK_KEY: 'sigmurh_refresh_lock',
  _LAST_REFRESH_KEY: 'sigmurh_last_refresh_at',
  _EXPIRES_AT_KEY: 'session_expires_at',
  _REFRESH_LOCK_TTL_MS: 10000,

  _isDevEnv() {
    const host = window.location.hostname;
    return (
      host === 'localhost' ||
      host === '127.0.0.1' ||
      host === '::1' ||
      (window.APP_CONFIG && window.APP_CONFIG.debugMode)
    );
  },

  _logAuth(message) {
    if (this._isDevEnv()) {
      console.log(`[AUTH] ${message}`);
    }
  },

  _getValidStoredToken() {
    const t = localStorage.getItem('token');
    if (!t || t === 'null' || t === 'undefined') return null;
    const trimmed = t.trim();
    return trimmed.length > 0 ? trimmed : null;
  },

  _isLoginPage() {
    const p = (window.location.pathname || '').toLowerCase();
    return p.endsWith('/login.html') || p.endsWith('login.html');
  },

  _clearAuthAndRedirect(expectedToken = null, reason = 'session_expired') {
    // Protección multi-pestaña: si otra pestaña ya renovó y guardó un token distinto,
    // NO borrar la sesión válida recién renovada.
    const currentToken = API._getValidStoredToken();
    if (expectedToken && currentToken && currentToken !== expectedToken) {
      API._logAuth('Cierre omitido: otra pestaña ya renovó la sesión');
      return false;
    }

    if (typeof Auth !== 'undefined' && typeof Auth.clearLocalSession === 'function') {
      Auth.clearLocalSession();
    } else {
      localStorage.removeItem('fcm_token_registrado');
      localStorage.removeItem('token');
      localStorage.removeItem('refresh_token');
      localStorage.removeItem('usuario');
      localStorage.removeItem(API._EXPIRES_AT_KEY);
      localStorage.removeItem(API._LAST_REFRESH_KEY);
    }

    if (!API._isLoginPage()) {
      const target = reason ? `login.html?reason=${encodeURIComponent(reason)}` : 'login.html';
      window.location.replace(target);
    }
    return true;
  },

  _onRefreshed(result) {
    const subscribers = this._refreshSubscribers.slice();
    this._refreshSubscribers = [];
    subscribers.forEach((cb) => {
      try {
        cb(result);
      } catch (e) {
        console.error('[API] Error en suscriptor de refresh:', e);
      }
    });
  },

  _subscribeTokenRefresh(cb) {
    this._refreshSubscribers.push(cb);
  },

  _sleep(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
  },

  /**
   * Intenta esperar brevemente si otra pestaña está ejecutando refresh.php.
   * Devuelve el nuevo token si otra pestaña lo actualizó, o null si no cambió.
   */
  async _waitForCrossTabRefresh(previousToken) {
    const rawLock = localStorage.getItem(API._REFRESH_LOCK_KEY);
    if (!rawLock) return null;

    const lockTs = Number(rawLock);
    if (!Number.isFinite(lockTs) || Date.now() - lockTs > API._REFRESH_LOCK_TTL_MS) {
      localStorage.removeItem(API._REFRESH_LOCK_KEY);
      return null;
    }

    // Esperar hasta 3.5s verificando si el token cambió o el lock se liberó
    for (let i = 0; i < 14; i++) {
      await API._sleep(250);
      const current = API._getValidStoredToken();
      if (current && current !== previousToken) {
        return current;
      }
      if (!localStorage.getItem(API._REFRESH_LOCK_KEY)) {
        const afterUnlock = API._getValidStoredToken();
        return (afterUnlock && afterUnlock !== previousToken) ? afterUnlock : null;
      }
    }
    return null;
  },

  /**
   * Renueva el token contra /auth/refresh.php devolviendo un resultado estructurado:
   * { ok: boolean, token: string|null, transient: boolean, status: number }
   * - transient: true  -> fallo de red o 5xx (NO cerrar sesión)
   * - transient: false -> 401/403 real o sin refresh_token (sesión inválida/expirada)
   */
  refreshToken: async (previousToken = null) => {
    const baseToken = previousToken || API._getValidStoredToken();

    // Si otra pestaña está renovando en este momento, esperar su resultado
    const crossTabToken = await API._waitForCrossTabRefresh(baseToken);
    if (crossTabToken) {
      API._logAuth('Token actualizado por otra pestaña');
      return { ok: true, token: crossTabToken, transient: false, status: 200 };
    }

    const refreshToken = localStorage.getItem('refresh_token');
    if (!refreshToken || refreshToken === 'null' || refreshToken === 'undefined') {
      return { ok: false, token: null, transient: false, status: 401 };
    }

    API._logAuth('Refresh iniciado');
    localStorage.setItem(API._REFRESH_LOCK_KEY, String(Date.now()));

    try {
      const response = await fetch(`${API_BASE_URL}/auth/refresh.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ refresh_token: refreshToken }),
        cache: 'no-store',
      });

      if (!response.ok) {
        // 5xx o 429 son fallos transitorios: no destruir una sesión potencialmente válida
        const isTransient = response.status >= 500 || response.status === 429 || response.status === 408;
        API._logAuth(`Refresh fallido (HTTP ${response.status}${isTransient ? ' transitorio' : ''})`);
        return { ok: false, token: null, transient: isTransient, status: response.status };
      }

      const data = await response.json();
      if (data && data.success && data.data && data.data.token) {
        localStorage.setItem('token', data.data.token);
        if (data.data.refresh_token) {
          localStorage.setItem('refresh_token', data.data.refresh_token);
        }
        if (data.data.expira_en) {
          localStorage.setItem(API._EXPIRES_AT_KEY, data.data.expira_en);
        }
        localStorage.setItem(API._LAST_REFRESH_KEY, String(Date.now()));

        // Mantener el respaldo visual del contexto sincronizado con la sesión renovada
        if (data.data.usuario && typeof Auth !== 'undefined') {
          const stored = Auth.getUser() || {};
          localStorage.setItem('usuario', JSON.stringify({ ...stored, ...data.data.usuario }));
        }
        API._logAuth('Refresh exitoso - Sesión renovada');
        return { ok: true, token: data.data.token, transient: false, status: 200 };
      }

      API._logAuth('Refresh fallido (respuesta sin token)');
      return { ok: false, token: null, transient: false, status: 401 };
    } catch (e) {
      // Fallo de red / sin conexión (TypeError: Failed to fetch, ERR_INTERNET_DISCONNECTED)
      // NUNCA tratar un error de red como sesión expirada.
      API._logAuth('Refresh interrumpido por error de red (sesión preservada)');
      console.warn('[API] Refresh token network error:', e);
      return { ok: false, token: null, transient: true, status: 0 };
    } finally {
      localStorage.removeItem(API._REFRESH_LOCK_KEY);
    }
  },

  _parseExpirationMs(expStr) {
    if (!expStr) return null;
    // Formato MySQL "YYYY-MM-DD HH:MM:SS" en hora local
    const normalized = String(expStr).replace(' ', 'T');
    const ms = Date.parse(normalized);
    return Number.isFinite(ms) ? ms : null;
  },

  /**
   * Keep-alive prudente: solo renueva cuando la sesión está próxima a expirar
   * (<= 60 minutos restantes) y coordinado entre pestañas para evitar rotaciones
   * redundantes o condiciones de carrera.
   */
  initKeepAlive() {
    if (window._sigmurhKeepAliveTimer) return;
    if (API._isLoginPage()) return;

    const CHECK_INTERVAL_MS = 5 * 60 * 1000; // Revisar cada 5 min
    const RENEW_WINDOW_MS = 60 * 60 * 1000;  // Renovar si faltan <= 60 min
    const MIN_GAP_BETWEEN_REFRESH_MS = 10 * 60 * 1000; // Mínimo 10 min entre renovaciones preventivas

    window._sigmurhKeepAliveTimer = setInterval(async () => {
      if (API._isLoginPage() || API._isRefreshing) return;
      if (typeof navigator !== 'undefined' && navigator.onLine === false) return;

      const token = API._getValidStoredToken();
      const refreshToken = localStorage.getItem('refresh_token');
      if (!token || !refreshToken) return;

      const lastRefreshAt = Number(localStorage.getItem(API._LAST_REFRESH_KEY) || '0');
      if (lastRefreshAt > 0 && Date.now() - lastRefreshAt < MIN_GAP_BETWEEN_REFRESH_MS) {
        return;
      }

      const expMs = API._parseExpirationMs(localStorage.getItem(API._EXPIRES_AT_KEY));
      const now = Date.now();

      // Si conocemos la expiración y falta más de 60 minutos, no rotar innecesariamente
      if (expMs !== null) {
        const remainingMs = expMs - now;
        if (remainingMs > RENEW_WINDOW_MS) {
          return;
        }
        // Si ya expiró localmente, dejar que la próxima petición real reciba 401 del backend
        if (remainingMs <= 0) {
          return;
        }
      } else if (lastRefreshAt > 0 && now - lastRefreshAt < 4 * 60 * 60 * 1000) {
        // Sin fecha explícita, renovar solo cada 4 horas máximo
        return;
      }

      API._isRefreshing = true;
      try {
        const res = await API.refreshToken(token);
        API._onRefreshed(res);
      } finally {
        API._isRefreshing = false;
      }
    }, CHECK_INTERVAL_MS);
  },

  /**
   * Helper to perform a fetch request and handle common responses/errors
   * @param {string} endpoint - The API endpoint to call
   * @param {object} options - Fetch options (method, body, headers, etc.)
   * @param {boolean} isProtected - Whether this request requires an auth token
   * @returns {Promise<any>} - The JSON response
   */
  fetch: async (endpoint, options = {}, isProtected = true) => {
    // Handle request cancellation
    const reqId = options.requestId;
    if (reqId) {
      if (API.controllers[reqId]) {
        API.controllers[reqId].abort();
      }
      API.controllers[reqId] = new AbortController();
      options.signal = API.controllers[reqId].signal;
      delete options.requestId; // Clean up before passing to fetch
    }

    let usedToken = null;

    try {
      const headers = new Headers(options.headers || {});
      const isFormData =
        options.body &&
        (options.body instanceof FormData || typeof options.body.append === 'function');
      if (!isFormData && !headers.has('Content-Type')) {
        headers.append('Content-Type', 'application/json');
      }

      if (isProtected) {
        usedToken = API._getValidStoredToken();
        if (!usedToken) {
          if (!API._isLoginPage()) {
            window.location.replace('login.html');
          }
          return null;
        }
        headers.set('Authorization', `Bearer ${usedToken}`);
      }

      const fetchOptions = {
        ...options,
        headers,
        cache: 'no-store',
      };
      delete fetchOptions._retry;
      delete fetchOptions._silent;

      const url = `${API_BASE_URL}${endpoint}`;
      const response = await fetch(url, fetchOptions);

      // Manejo de HTTP 401 EXCLUSIVAMENTE para endpoints protegidos.
      // Una petición pública (isProtected === false, ej. index.html o login.php)
      // JAMÁS debe intentar refrescar, borrar tokens ni cerrar la sesión activa.
      const isAuthEndpoint =
        endpoint.includes('/auth/login.php') ||
        endpoint.includes('/auth/logout.php') ||
        endpoint.includes('/auth/refresh.php');

      if (response.status === 401 && isProtected && !isAuthEndpoint) {
        // Caso 1: otra pestaña ya renovó el token mientras esta petición estaba en vuelo
        const latestToken = API._getValidStoredToken();
        if (!options._retry && latestToken && latestToken !== usedToken) {
          API._logAuth('Reintentando petición con token ya renovado por otra pestaña');
          const retryOptions = { ...options, _retry: true };
          return API.fetch(endpoint, retryOptions, true);
        }

        // Caso 2: ya se reintentó con token renovado y el backend confirmó 401
        if (options._retry) {
          API._logAuth('Logout confirmado: 401 persistente tras renovación');
          API._clearAuthAndRedirect(usedToken, 'session_expired');
          return null;
        }

        // Caso 3: intentar renovación única con bloqueo intra/inter-pestaña
        if (!API._isRefreshing) {
          API._isRefreshing = true;
          let refreshResult;
          try {
            refreshResult = await API.refreshToken(usedToken);
          } finally {
            API._isRefreshing = false;
            API._onRefreshed(refreshResult || { ok: false, token: null, transient: true, status: 0 });
          }

          if (refreshResult && refreshResult.ok && refreshResult.token) {
            API._logAuth('Petición reintentada tras renovación exitosa');
            const retryOptions = { ...options, _retry: true };
            return API.fetch(endpoint, retryOptions, true);
          }

          if (refreshResult && refreshResult.transient) {
            // Fallo de red o error 5xx al renovar: NO borrar sesión ni redirigir
            const netErr = new Error('No se pudo verificar la sesión por un fallo temporal de conexión.');
            netErr.status = refreshResult.status || 0;
            netErr.isTransient = true;
            throw netErr;
          }

          // Confirmado por el backend (401/403 en refresh.php): sesión expirada o revocada
          API._logAuth('Logout confirmado por expiración/revocación en refresh.php');
          API._clearAuthAndRedirect(usedToken, 'session_expired');
          return null;
        } else {
          // Esperar a la renovación en curso en esta misma pestaña
          const refreshResult = await new Promise((resolve) => {
            API._subscribeTokenRefresh((res) => resolve(res));
          });

          if (refreshResult && refreshResult.ok && refreshResult.token) {
            API._logAuth('Petición en cola reintentada con nuevo token');
            const retryOptions = { ...options, _retry: true };
            return API.fetch(endpoint, retryOptions, true);
          }

          if (refreshResult && refreshResult.transient) {
            const netErr = new Error('No se pudo verificar la sesión por un fallo temporal de conexión.');
            netErr.status = refreshResult.status || 0;
            netErr.isTransient = true;
            throw netErr;
          }

          return null;
        }
      }

      // HTTP 403, 404, 422, 500, etc. (y 401 en endpoints públicos):
      // NUNCA cerrar sesión ni eliminar tokens.
      if (!response.ok) {
        let errorMsg = `Error HTTP: ${response.status}`;
        let errorPayload = null;
        try {
          errorPayload = await response.json();
          if (errorPayload && errorPayload.message) {
            errorMsg =
              errorPayload.message +
              (errorPayload.data && errorPayload.data.errors
                ? ': ' + JSON.stringify(errorPayload.data.errors)
                : '');
          }
        } catch (e) {
          // No era JSON, usamos el error genérico
        }

        if (!options._silent && typeof UI !== 'undefined' && UI.showToast) {
          const userFriendlyMsg = (response.status === 401 || (errorMsg && errorMsg.toLowerCase().includes('token')))
            ? 'Se requiere iniciar sesión para acceder a la información.'
            : errorMsg;
          UI.showToast(userFriendlyMsg, response.status === 403 ? 'warning' : 'error');
        }
        const httpErr = new Error(errorMsg);
        httpErr.status = response.status;
        httpErr.data = errorPayload;
        throw httpErr;
      }

      const data = await response.json();

      // Handle application-level errors (success: false)
      if (data && data.success === false) {
        const msg = data.message || 'Ocurrió un error en el servidor';
        if (!options._silent && typeof UI !== 'undefined' && UI.showToast) {
          UI.showToast(msg, 'error');
        }
        const appErr = new Error(msg);
        appErr.status = response.status;
        appErr.data = data;
        throw appErr;
      }

      return data;
    } catch (error) {
      if (error.name === 'AbortError') {
        return null;
      }

      console.error('API Error:', error);

      // Errores de red (Failed to fetch / ERR_INTERNET_DISCONNECTED):
      // JAMÁS borrar tokens ni cerrar sesión.
      if (!options._silent && error.name === 'TypeError' && typeof UI !== 'undefined' && UI.showToast) {
        UI.showToast('Error de conexión con el servidor. Tu sesión permanece activa.', 'warning');
      }
      throw error;
    }
  },

  /**
   * Helper for public GET requests
   */
  getPublic: (endpoint, options = {}) => {
    return API.fetch(endpoint, { method: 'GET', ...options }, false);
  },

  /**
   * Helper for public POST requests
   */
  postPublic: (endpoint, body, options = {}) => {
    const isFormData = body instanceof FormData;
    return API.fetch(endpoint, {
      method: 'POST',
      body: isFormData ? body : JSON.stringify(body),
      ...options
    }, false);
  },

  /**
   * Helper for protected GET requests
   */
  get: (endpoint, options = {}) => {
    return API.fetch(endpoint, { method: 'GET', ...options }, true);
  },

  /**
   * Helper for protected POST requests
   */
  post: (endpoint, body, options = {}) => {
    const isFormData = body instanceof FormData;
    return API.fetch(endpoint, {
      method: 'POST',
      body: isFormData ? body : JSON.stringify(body),
      ...options
    }, true);
  },

  /**
   * Helper for protected FormData POST requests
   */
  postForm: (endpoint, formData, options = {}) => {
    return API.post(endpoint, formData, options);
  },

  /**
   * Helper for protected PUT requests
   */
  put: (endpoint, body) => {
    return API.fetch(endpoint, {
      method: 'PUT',
      body: JSON.stringify(body)
    }, true);
  },

  /**
   * Helper for protected DELETE requests
   */
  delete: (endpoint) => {
    return API.fetch(endpoint, { method: 'DELETE' }, true);
  }
};

// Iniciar Keep Alive prudente al cargar el módulo
if (typeof window !== 'undefined') {
  API.initKeepAlive();
}
