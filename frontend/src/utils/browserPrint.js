// Tisk vlastního dokumentu přes dialog prohlížeče (#222 U47–U50,
// tasks/pos-browser-receipt.md): obsah se vykreslí do skrytého rámu
// s vlastním dokumentem a stylem, takže se tiskne jen on — ne obrazovka,
// ze které tisk vyšel — a styl stránky se do něj neplete.
//
// Stránka má šířku podle volajícího a **výšku podle obsahu**, změřenou po
// vykreslení a načtení písma: účtenka se tak nerozdělí na víc listů a nemá
// prázdný konec. Rozměr je pro prohlížeč doporučení — rozhoduje ovladač
// tiskárny a volba uživatele v dialogu.
//
// Výsledek tisku prohlížeč neprozradí (U50): funkce říká jen, jestli se
// dialog otevřel. Po jeho zavření vrátí fokus stránce, aby čtečka v režimu
// klávesnice psala dál do ní.

const MM_PER_PX = 25.4 / 96;
/** Rezerva výšky stránky: zaokrouhlení pixelů nesmí přidat druhý list. */
export const PAGE_HEIGHT_SLACK_MM = 1;
/** Nejmenší výška stránky — kratší prohlížeče odmítají. */
export const PAGE_HEIGHT_MIN_MM = 20;
/** Kdy rám uklidit, když prohlížeč konec tisku neohlásí. */
export const CLEANUP_FALLBACK_MS = 5 * 60 * 1000;

/**
 * Výška stránky v mm z výšky obsahu v CSS pixelech: nahoru na desetinu
 * milimetru, s rezervou a spodní mezí.
 *
 * @param {number} contentPx
 * @returns {number}
 */
export function pageHeightMm(contentPx) {
  const px = Number.isFinite(contentPx) && contentPx > 0 ? contentPx : 0;
  const mm = Math.ceil(px * MM_PER_PX * 10) / 10 + PAGE_HEIGHT_SLACK_MM;
  return Math.max(PAGE_HEIGHT_MIN_MM, Math.round(mm * 10) / 10);
}

/**
 * Styl stránky tištěného dokumentu: rozměr listu bez okrajů (okraje nese
 * obsah — tisková plocha tiskárny je užší než papír) a nic kolem obsahu.
 * Bez výšky jen základ pro měření.
 *
 * @param {number} widthMm
 * @param {number|null} [heightMm]
 * @returns {string}
 */
export function pageCss(widthMm, heightMm = null) {
  const base = 'html, body { margin: 0; padding: 0; background: white; }';
  if (heightMm === null) return base;
  return `@page { size: ${widthMm}mm ${heightMm}mm; margin: 0; }\n${base}`;
}

/** Kostra dokumentu rámu; titulek, jazyk a styl se dosazují přes DOM, ne textem. */
export const FRAME_DOCUMENT = '<!doctype html><html><head><meta charset="utf-8"></head><body></body></html>';

function nextFrame(view) {
  return new Promise((resolve) => {
    if (typeof view.requestAnimationFrame !== 'function') {
      resolve();
      return;
    }
    // Skrytá záložka snímky nekreslí — tisk na ně nesmí čekat věčně.
    const timer = setTimeout(resolve, 200);
    view.requestAnimationFrame(() => {
      clearTimeout(timer);
      resolve();
    });
  });
}

function loadFrame(doc) {
  return new Promise((resolve, reject) => {
    const frame = doc.createElement('iframe');
    frame.setAttribute('aria-hidden', 'true');
    frame.setAttribute('tabindex', '-1');
    frame.dataset.testid = 'browser-print-frame';
    // Mimo obrazovku, ale s rozměrem: obsah se musí dát změřit.
    frame.style.cssText = 'position:fixed;left:-300mm;top:0;width:120mm;height:20mm;border:0;opacity:0;pointer-events:none;';
    frame.addEventListener('load', () => resolve(frame), { once: true });
    frame.addEventListener('error', () => reject(new Error('print frame failed to load')), { once: true });
    frame.srcdoc = FRAME_DOCUMENT;
    doc.body.append(frame);
  });
}

let pendingCleanup = null;

/**
 * Vytiskne obsah přes dialog prohlížeče.
 *
 * @param {object} input
 * @param {string} input.title     název dokumentu (jméno úlohy a souboru PDF)
 * @param {string} [input.lang]    jazyk dokumentu
 * @param {string} input.css       styl obsahu
 * @param {number} input.widthMm   šířka listu
 * @param {(body: HTMLElement) => (HTMLElement|null)} input.render
 *        vykreslí obsah do těla dokumentu a vrátí prvek, jehož výška je výška listu
 * @param {() => void} [input.destroy]  úklid po `render` (odpojení komponenty)
 * @param {Document} [input.host]  dokument stránky (pro testy)
 * @returns {Promise<{ok: boolean}>}  `ok` = dialog tisku se otevřel
 */
export async function printInFrame({ title, lang = '', css, widthMm, render, destroy = null, host = document }) {
  // Předchozí tisk, který prohlížeč neohlásil jako skončený, uklidit teď.
  pendingCleanup?.();

  const view = host.defaultView;
  const focused = host.activeElement;
  const hostTitle = host.title;
  let frame = null;
  let cleaned = false;
  let fallback = null;

  function cleanup() {
    if (cleaned) return;
    cleaned = true;
    pendingCleanup = null;
    clearTimeout(fallback);
    try {
      destroy?.();
    } catch {
      // noop — rám mizí tak jako tak
    }
    frame?.remove();
    host.title = hostTitle;
    // Fokus zpět stránce: po zavření dialogu jinak zůstává u rámu, který zmizel.
    view?.focus();
    if (typeof focused?.focus === 'function' && focused.isConnected && focused !== host.body) {
      focused.focus({ preventScroll: true });
    }
  }

  try {
    frame = await loadFrame(host);
    const doc = frame.contentDocument;
    const frameView = frame.contentWindow;
    if (doc == null || frameView == null) throw new Error('print frame has no document');

    doc.title = title;
    if (lang !== '') doc.documentElement.lang = lang;
    const style = doc.createElement('style');
    style.textContent = `${pageCss(widthMm)}\n${css}`;
    doc.head.append(style);

    const content = render(doc.body);
    if (content == null) throw new Error('nothing to print');

    // Výška až po písmu a po vykreslení — jinak se změří jiné zalomení.
    await doc.fonts?.ready;
    await nextFrame(frameView);
    const heightMm = pageHeightMm(content.getBoundingClientRect().height);
    style.textContent = `${pageCss(widthMm, heightMm)}\n${css}`;
    frame.dataset.pageWidth = String(widthMm);
    frame.dataset.pageHeight = String(heightMm);
    await nextFrame(frameView);

    // Jméno úlohy bere Chrome ze stránky, Firefox a Safari z rámu — obojí je název dokumentu.
    host.title = title;
    pendingCleanup = cleanup;
    frameView.addEventListener('afterprint', cleanup, { once: true });
    frameView.focus();
    frameView.print();
    // Chrome a Firefox se z `print()` vrací po zavření dialogu a konec ohlásí;
    // prohlížeč, který ho neohlásí, uklidí pojistka nebo další tisk.
    if (!cleaned) fallback = setTimeout(cleanup, CLEANUP_FALLBACK_MS);
    return { ok: true };
  } catch {
    cleanup();
    return { ok: false };
  }
}
