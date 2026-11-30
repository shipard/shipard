// Položky stavového řádku (#128 D6, D7, D9) — jeden store pro řádek na
// desktopu (`layout/StatusBar`), indikátor na telefonu (`MobileTopBar`)
// i miniaplikace (#184): na `AppShell` nezávisí, kdo ho potřebuje, zavolá
// `start()` a po sobě `stop()`.
//
// Položky ze serveru (GET /_ui/status-items) se obnovují jako badge sekcí:
// à 60 s, při focusu okna, skrytá karta se neobnovuje, chyba i 401
// ponechají poslední známý stav. Po odmítnutém zápisu ve zdroji dat jen ke
// čtení se obnoví hned (U5). Položky z klienta přidává frontend sám —
// `setClientItem()` / `removeClientItem()`; první je výpadek připojení
// `client.offline` (U4), most nativní aplikace přijde s tiskem.
//
// Řazení, sloučení a rozdíl pro ohlášení jsou čisté funkce
// v `utils/statusItems.js`.

import { fetchStatusItems } from '../api/statusItems.js';
import { onDsReadOnly } from '../api/client.js';
import { t } from '../i18n/index.js';
import { diffItems, mergeItems, worstTone } from '../utils/statusItems.js';
import { noticeStore } from './notice.svelte.js';

const POLL_INTERVAL_MS = 60_000;
const OFFLINE_ID = 'client.offline';

let serverItems = [];
let clientItems = [];

let items = $state([]);

// Co ohlásit čtečce (D9): položky, které přibyly nebo se zhoršily. `seq`
// roste s každým ohlášením, aby se stejný text ohlásil i podruhé.
let announcement = $state({ seq: 0, items: [] });

// První odpověď serveru je výchozí stav stránky, ne změna — neohlašuje se.
let serverLoaded = false;
// Dvojice id + tón, na které už toast šel (`danger` jen jednou, D9).
const toasted = new Set();

let users = 0;
let intervalId = null;
let listeners = [];

function apply() {
  const next = mergeItems(serverItems, clientItems);
  const changed = diffItems(items, next);
  items = next;

  // Toast u `danger` jednou na dvojici id + tón; položka, která zmizela,
  // se při návratu ohlásí znovu.
  const present = new Set(next.map((item) => `${item.id}:${item.tone}`));
  for (const key of toasted) {
    if (!present.has(key)) toasted.delete(key);
  }
  for (const item of next) {
    const key = `${item.id}:${item.tone}`;
    if (item.tone === 'danger' && !toasted.has(key)) {
      toasted.add(key);
      noticeStore.show(item.text || item.label, { level: 'warning' });
    }
  }

  if (serverLoaded && changed.length > 0) {
    announcement = { seq: announcement.seq + 1, items: changed };
  }
}

async function refresh() {
  try {
    const fetched = await fetchStatusItems();
    if (fetched === null) return; // selhání / 401 — poslední známý stav zůstává
    serverItems = fetched;
    apply();
    serverLoaded = true;
  } catch {
    // Chyba sítě — poslední známý stav zůstává.
  }
}

function tick() {
  // Skrytá karta prohlížeče se neobnovuje — refresh dožene focus listener.
  if (document.hidden) return;
  refresh();
}

/**
 * Přidá nebo nahradí položku z klienta. Položka bez skupiny je `device`.
 *
 * @param {{id: string, label: string, text?: string, tone?: string, icon?: string,
 *          group?: string, order?: number, actions?: object[], progress?: object}} item
 */
function setClientItem(item) {
  if (!item || typeof item.id !== 'string' || item.id === '') return;
  clientItems = [...clientItems.filter((existing) => existing.id !== item.id), item];
  apply();
}

function removeClientItem(id) {
  if (!clientItems.some((existing) => existing.id === id)) return;
  clientItems = clientItems.filter((existing) => existing.id !== id);
  apply();
}

function syncConnection() {
  if (navigator.onLine === false) {
    setClientItem({
      id: OFFLINE_ID,
      group: 'device',
      tone: 'warning',
      icon: 'plug',
      label: t('statusBar.offline.label'),
      text: t('statusBar.offline.text'),
      order: 10,
    });
  } else {
    removeClientItem(OFFLINE_ID);
  }
}

function listen(target, type, handler) {
  target.addEventListener(type, handler);
  listeners.push(() => target.removeEventListener(type, handler));
}

/** Spustí obnovování; víc volajících (shell, miniaplikace) sdílí jeden polling. */
function start() {
  users += 1;
  if (users > 1) return;

  syncConnection();
  refresh();
  intervalId = setInterval(tick, POLL_INTERVAL_MS);
  listen(window, 'focus', refresh);
  listen(window, 'offline', syncConnection);
  listen(window, 'online', () => {
    syncConnection();
    refresh();
  });
  listeners.push(onDsReadOnly(refresh));
}

function stop() {
  if (users === 0) return;
  users -= 1;
  if (users > 0) return;

  clearInterval(intervalId);
  intervalId = null;
  for (const off of listeners) off();
  listeners = [];
}

export const statusItemsStore = {
  /** Seřazené položky serveru i klienta. */
  get items() { return items; },
  /** Nejhorší tón položek, `null` bez položek. */
  get worstTone() { return worstTone(items); },
  /** `{seq, items}` — co ohlásit čtečce od poslední změny. */
  get announcement() { return announcement; },
  refresh,
  setClientItem,
  removeClientItem,
  start,
  stop,
};
