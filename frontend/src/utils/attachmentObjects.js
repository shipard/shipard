// Object URL příloh na jednom místě.
//
// Soubory z API se do `<img src>`, `<iframe src>`, `<a href>` ani
// `window.open` nedávají adresou — API vyžaduje hlavičku Authorization
// a tu prohlížeč k takové adrese nepřipojí. Stahují se přes `fetch`
// (`api/attachments.js`) a zobrazují z object URL:
//
//  - náhledy žijí v cache s horní mezí (`utils/objectUrlCache.js`) a po
//    odhlášení se zahodí;
//  - plný soubor (PDF v iframe, obrázek v plné velikosti) drží object URL
//    jen po dobu zobrazení — uvolní ho ten, kdo si ho vyžádal; naposledy
//    stažený soubor zůstává v paměti, aby ho opakované zobrazení téže
//    přílohy nestahovalo znovu;
//  - stažení a otevření v nové záložce si URL uvolní samy se zpožděním.

import { fetchThumbnail, fetchAttachment } from '../api/attachments.js';
import { noticeStore } from '../stores/notice.svelte.js';
import { t } from '../i18n/index.js';
import { saveBlob } from './download.js';
import { createObjectUrlCache } from './objectUrlCache.js';
import { opensInTab } from './attachmentTypes.js';

// Nová záložka si blob načte hned; rezerva je pro pomalé zobrazení PDF.
const TAB_URL_LIFETIME_MS = 60_000;

const thumbnails = createObjectUrlCache({
  load: async (key) => {
    const [id, width] = key.split(':');
    const res = await fetchThumbnail(Number(id), Number(width));
    return res?.success ? res.blob : null;
  },
  createUrl: (blob) => URL.createObjectURL(blob),
  revokeUrl: (url) => URL.revokeObjectURL(url),
});

function thumbnailKey(id, width) {
  return `${id}:${width}`;
}

/** Object URL náhledu, pokud už je v cache; jinak `null`. */
export function peekThumbnail(id, width) {
  return thumbnails.peek(thumbnailKey(id, width));
}

/**
 * Object URL náhledu přílohy. Uvolňuje ho cache, ne volající.
 *
 * @returns {Promise<string|null>} `null` = náhled se nepodařilo načíst
 */
export function loadThumbnail(id, width) {
  return thumbnails.get(thumbnailKey(id, width));
}

// Naposledy stažený plný soubor (#212): náhled přílohy v detailu se
// připojuje a odpojuje podle šířky detailu (práh `DETAIL_SPLIT_MIN`) —
// při tažení hrany seznamu, kroku klávesnicí i změně okna i několikrát po
// sobě — a každé připojení by soubor stáhlo znovu. Drží se jediný soubor:
// jiná příloha ho nahradí, odhlášení zahodí. Přílohu určuje id, její obsah
// se nemění. { id, blob } | null
let lastFile = null;

/** Zahodí náhledy a naposledy stažený soubor — volá se při odhlášení. */
export function clearAttachmentObjects() {
  thumbnails.clear();
  lastFile = null;
}

/**
 * Object URL původního souboru přílohy pro zobrazení v `<iframe>` / `<img>`.
 * Volající ho musí uvolnit (`URL.revokeObjectURL`), až soubor přestane
 * zobrazovat. Naposledy stažený soubor se nestahuje znovu — nové URL
 * vznikne nad týmž blobem.
 *
 * @param {number} id
 * @returns {Promise<string|null>} `null` = soubor se nepodařilo načíst
 */
export async function loadAttachmentUrl(id) {
  if (lastFile !== null && lastFile.id === id) {
    return URL.createObjectURL(lastFile.blob);
  }
  const res = await fetchAttachment(id);
  if (!res?.success) {
    return null;
  }
  lastFile = { id, blob: res.blob };
  return URL.createObjectURL(res.blob);
}

function reportFailure(res) {
  // `null` = 401, klient už vede uživatele na přihlášení.
  if (res !== null) noticeStore.show(t('attachments.loadFailed'), { level: 'warning' });
}

/**
 * Stáhne přílohu do souboru pod jejím názvem.
 *
 * @param {{id: number, name: string}} att
 * @returns {Promise<boolean>}
 */
export async function downloadAttachment(att) {
  const res = await fetchAttachment(att.id);
  if (!res?.success) {
    reportFailure(res);
    return false;
  }
  saveBlob(res.blob, att.name);
  return true;
}

/**
 * Otevře přílohu v nové záložce (PDF a obrázky), jinak ji stáhne.
 *
 * Volat přímo z obsluhy kliknutí: okno se otevírá synchronně, dřív než se
 * začne stahovat — po `await` by ho prohlížeč zablokoval jako vyskakovací.
 * Kde nová záložka nejde (aplikace na Macu, blokování oken), spadne na
 * stažení.
 *
 * @param {{id: number, name: string, mime_type?: string}} att
 * @returns {Promise<boolean>}
 */
export async function openAttachment(att) {
  const tab = opensInTab(att.mime_type) ? window.open('', '_blank') : null;
  if (tab) {
    try {
      tab.opener = null;
      tab.document.title = att.name;
    } catch {
      // Okno, do kterého nejde sáhnout, se jen přesměruje.
    }
  }

  const res = await fetchAttachment(att.id);
  if (!res?.success) {
    tab?.close();
    reportFailure(res);
    return false;
  }

  // Rozhoduje typ staženého souboru, ne údaj ze seznamu.
  if (tab && !tab.closed && opensInTab(res.blob.type)) {
    const url = URL.createObjectURL(res.blob);
    tab.location.replace(url);
    setTimeout(() => URL.revokeObjectURL(url), TAB_URL_LIFETIME_MS);
    return true;
  }

  tab?.close();
  saveBlob(res.blob, att.name);
  return true;
}
