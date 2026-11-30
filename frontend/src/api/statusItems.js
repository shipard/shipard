import { get } from './client.js';

/**
 * Položky stavového řádku ze serveru (GET /_ui/status-items, #128 D6).
 * Vrací pole položek `{id, group, tone, icon, label, text, order, actions,
 * progress}` — texty už v jazyce uživatele — nebo null při selhání / 401.
 */
export async function fetchStatusItems() {
  const res = await get('/_ui/status-items');
  return res?.success && Array.isArray(res.data?.items) ? res.data.items : null;
}
