/**
 * Authentication and authorization utility (SIGMURH)
 */

const Auth = {
  /**
   * Checks if user has a locally stored session token
   * @returns {boolean}
   */
  isAuthenticated: () => {
    const token = localStorage.getItem('token');
    return typeof token === 'string' && token.trim() !== '' && token !== 'null' && token !== 'undefined';
  },

  /**
   * Returns the authorized home page for a given user object
   * @param {object|null} user
   * @returns {string}
   */
  getHomePage: (user = null) => {
    const u = user || Auth.getUser();
    const rol = u && u.rol ? String(u.rol).toLowerCase().trim() : '';
    return rol === 'nube' ? 'nube_dashboard.html' : 'dashboard.html';
  },

  /**
   * Clears all local session keys without touching backend
   */
  clearLocalSession: () => {
    localStorage.removeItem('fcm_token_registrado');
    localStorage.removeItem('token');
    localStorage.removeItem('refresh_token');
    localStorage.removeItem('usuario');
    localStorage.removeItem('session_expires_at');
    localStorage.removeItem('sigmurh_last_refresh_at');
    localStorage.removeItem('sigmurh_refresh_lock');
  },

  /**
   * Validates the active session against GET /auth/me.php.
   * Preserves local session on transient network/5xx errors.
   * @param {object} opts
   * @returns {Promise<{valid: boolean|null, user: object|null, transient?: boolean}>}
   */
  validateSession: async (opts = {}) => {
    const { redirectOnInvalid = false } = opts;
    if (!Auth.isAuthenticated()) {
      if (redirectOnInvalid) {
        window.location.replace('login.html');
      }
      return { valid: false, user: null };
    }

    const token = localStorage.getItem('token');
    if (typeof API_BASE_URL === 'undefined') {
      return { valid: true, user: Auth.getUser() };
    }

    try {
      const response = await fetch(`${API_BASE_URL}/auth/me.php`, {
        method: 'GET',
        headers: {
          'Content-Type': 'application/json',
          Authorization: `Bearer ${token}`,
        },
        cache: 'no-store',
      });

      if (response.ok) {
        const data = await response.json();
        if (data && data.success && data.data) {
          const prev = Auth.getUser() || {};
          const merged = { ...prev, ...data.data };
          localStorage.setItem('usuario', JSON.stringify(merged));
          return { valid: true, user: merged };
        }
      }

      if (response.status === 401) {
        // Intentar renovación controlada una sola vez si existe API.refreshToken
        if (typeof API !== 'undefined' && typeof API.refreshToken === 'function') {
          const refreshRes = await API.refreshToken(token);
          if (refreshRes && refreshRes.ok && refreshRes.token) {
            return { valid: true, user: Auth.getUser() };
          }
          if (refreshRes && refreshRes.transient) {
            return { valid: null, user: Auth.getUser(), transient: true };
          }
        }
        Auth.clearLocalSession();
        if (redirectOnInvalid) {
          window.location.replace('login.html?reason=session_expired');
        }
        return { valid: false, user: null };
      }

      // 403 / 500 / otros: no destruir sesión por error no-401
      return { valid: null, user: Auth.getUser(), transient: true };
    } catch (err) {
      // Fallo temporal de red: mantener sesión local vigente
      console.warn('[Auth] validateSession omitido por error de red:', err);
      return { valid: null, user: Auth.getUser(), transient: true };
    }
  },

  /**
   * Handles user login
   * @param {string} correo
   * @param {string} password
   */
  login: async (correo, password) => {
    try {
      if (typeof UI !== 'undefined' && UI.showLoading) UI.showLoading();

      const response = await API.postPublic('/auth/login.php', { correo, password }, { _silent: true });

      if (response && response.success && response.data && response.data.token) {
        // Guardar token, refresh_token, expiración y datos de usuario (nunca contraseña)
        localStorage.setItem('token', response.data.token);
        if (response.data.refresh_token) {
          localStorage.setItem('refresh_token', response.data.refresh_token);
        }
        if (response.data.expira_en) {
          localStorage.setItem('session_expires_at', response.data.expira_en);
        }
        localStorage.setItem('sigmurh_last_refresh_at', String(Date.now()));

        const userObj = response.data.usuario || {};
        localStorage.setItem('usuario', JSON.stringify(userObj));

        if (typeof UI !== 'undefined' && UI.showToast) {
          UI.showToast(response.message || 'Inicio de sesión exitoso', 'success');
        }

        // Redirección inmediata al panel autorizado según rol
        window.location.replace(Auth.getHomePage(userObj));
        return response;
      }

      throw new Error((response && response.message) || 'Respuesta inesperada al iniciar sesión.');
    } catch (error) {
      console.error('Error detallado en login:', error);
      throw error;
    } finally {
      if (typeof UI !== 'undefined' && UI.hideLoading) UI.hideLoading();
    }
  },

  /**
   * Logs out the user and revokes the session in MySQL
   */
  logout: async () => {
    const fcmToken = localStorage.getItem('fcm_token_registrado');
    const apiToken = localStorage.getItem('token');

    // Revocar sesión en backend (la revocación de `sesiones` basta para bloquear envíos FCM sin mutar fcm_tokens)
    const requests = [];
    if (apiToken && typeof API_BASE_URL !== 'undefined') {
      requests.push(
        fetch(`${API_BASE_URL}/auth/logout.php`, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            Authorization: `Bearer ${apiToken}`,
          },
          body: JSON.stringify({ fcm_token: fcmToken || null }),
          keepalive: true,
        }).catch(() => {})
      );
    }

    if (requests.length > 0) {
      // Esperar brevemente la confirmación de revocación (máx 1.5s) para asegurar consistencia
      await Promise.race([
        Promise.allSettled(requests),
        new Promise((resolve) => setTimeout(resolve, 1500)),
      ]);
    }

    Auth.clearLocalSession();
    window.location.replace('login.html');
  },

  /**
   * Retrieves the logged-in username
   * @returns {string}
   */
  getUserName: () => {
    const raw = localStorage.getItem('usuario');
    if (!raw) return 'Usuario';
    try {
      const parsed = JSON.parse(raw);
      return parsed?.nombre || parsed?.usuario || parsed?.correo || 'Usuario';
    } catch (e) {
      return 'Usuario';
    }
  },

  /**
   * Formats a raw role key into a human-readable display label
   * @param {string} rol
   * @returns {string}
   */
  formatRole: (rol) => {
    if (!rol) return 'Usuario';
    const roleMap = {
      administrador_sistema: 'Administrador del Sistema',
      administrador: 'Administrador',
      mecanico: 'Mecánico',
      consulta: 'Consulta',
      nube: 'Administrador Nube',
    };
    const key = String(rol).toLowerCase().trim();
    if (roleMap[key]) return roleMap[key];
    return key
      .split('_')
      .map((w) => w.charAt(0).toUpperCase() + w.slice(1))
      .join(' ');
  },

  /**
   * Retrieves the formatted role label of the logged-in user
   * @returns {string}
   */
  getUserRole: () => {
    const user = Auth.getUser();
    if (!user || !user.rol) return 'Usuario';
    return Auth.formatRole(user.rol);
  },

  /**
   * Retrieves the logged-in user data
   * @returns {object|null}
   */
  getUser: () => {
    const raw = localStorage.getItem('usuario');
    if (!raw) return null;
    try {
      return JSON.parse(raw);
    } catch (e) {
      return null;
    }
  },

  /**
   * Protects a route, redirects to login if not authenticated
   */
  protectRoute: () => {
    if (!Auth.isAuthenticated()) {
      window.location.replace('login.html');
      return false;
    }
    return true;
  },

  /**
   * Checks if the user has one of the allowed roles, otherwise redirects
   * @param {string[]} allowedRoles
   */
  checkRoleAccess: (allowedRoles) => {
    if (!Auth.protectRoute()) return;

    const user = Auth.getUser();
    if (!user || !user.rol) {
      // Si hay token pero falta el objeto usuario en localStorage, restaurarlo desde /auth/me.php
      // antes de expulsar prematuramente al usuario.
      Auth.validateSession({ redirectOnInvalid: true }).then((res) => {
        if (res && res.valid && res.user && res.user.rol) {
          if (!allowedRoles.includes(res.user.rol)) {
            window.location.replace(Auth.getHomePage(res.user));
          }
        }
      });
      return;
    }

    if (!allowedRoles.includes(user.rol)) {
      if (typeof UI !== 'undefined' && UI.showToast) {
        UI.showToast('Acceso denegado', 'error');
      }
      setTimeout(() => {
        window.location.replace(Auth.getHomePage(user));
      }, 800);
    }
  },
};

// Sincronización segura entre pestañas: si se cierra sesión manualmente en otra pestaña
// (token eliminado), redirigir las pestañas protegidas al login.
if (typeof window !== 'undefined') {
  window.addEventListener('storage', (event) => {
    if (event.key !== 'token') return;
    const path = (window.location.pathname || '').toLowerCase();
    const isPublicPage =
      path.endsWith('/login.html') ||
      path.endsWith('login.html') ||
      path.endsWith('/index.html') ||
      path.endsWith('index.html') ||
      path.endsWith('/consulta_publica.html') ||
      path.endsWith('consulta_publica.html');

    if (!event.newValue && !isPublicPage) {
      window.location.replace('login.html');
    }
  });
}
