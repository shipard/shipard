// Konec relace v tomto prohlížeči: odhlášení na serveru i lokálně. Selhání
// volání (síť, relace už neplatí) odhlášení nezastaví — lokální stav zmizí
// vždy. Uživatelské menu a dokončení pozvánky, když je v prohlížeči
// přihlášený jiný uživatel (#44 D19).
import { logout } from '../api/auth.js';
import { authStore } from './auth.svelte.js';

export async function signOut() {
  try {
    await logout();
  } catch {
    // pokračuje se lokálně
  }
  authStore.clearAuth();
}
