import { avatarStore } from './avatar.svelte.js';
import { clearAttachmentObjects } from '../utils/attachmentObjects.js';

const TOKEN_KEY = 'shpd_token';
const USER_KEY = 'shpd_user';

let token = $state(localStorage.getItem(TOKEN_KEY));
let user = $state(JSON.parse(localStorage.getItem(USER_KEY) || 'null'));

let isAuthenticated = $derived(token !== null);

/**
 * Store a successful login response — persist token and user to state and localStorage.
 * @param {{ data: { token: string, user: object, expires_at: string } }} loginResponse
 */
function setAuth(loginResponse) {
  token = loginResponse.data.token;
  user = loginResponse.data.user;
  localStorage.setItem(TOKEN_KEY, token);
  localStorage.setItem(USER_KEY, JSON.stringify(user));
}

/**
 * Clear all auth state and remove from localStorage.
 */
function clearAuth() {
  token = null;
  user = null;
  localStorage.removeItem(TOKEN_KEY);
  localStorage.removeItem(USER_KEY);
  // Zahodit avatar blob přihlášeného uživatele (object URL revoke).
  avatarStore.clear();
  // Náhledy příloh v cache patří odhlášenému uživateli — další přihlášený
  // ve stejné záložce je nesmí dostat podle čísla přílohy.
  clearAttachmentObjects();
}

/**
 * Update token only — called after a successful token refresh.
 * @param {string} newToken
 */
function updateToken(newToken) {
  token = newToken;
  localStorage.setItem(TOKEN_KEY, newToken);
}

function getToken() {
  return token;
}

function getUser() {
  return user;
}

export const authStore = {
  get token() { return token; },
  get user() { return user; },
  get isAuthenticated() { return isAuthenticated; },
  // Server je zdroj pravdy (guard + filtr settings navigace) — tohle slouží
  // jen k nezobrazování mrtvých odkazů v UI. Session z doby před nasazením
  // is_admin nemá pole v localStorage → false, srovná se dalším loginem.
  get isAdmin() { return user?.is_admin === true; },
  setAuth,
  clearAuth,
  updateToken,
  getToken,
  getUser,
};
