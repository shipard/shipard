// Cache object URL s horní mezí — čisté jádro bez DOM a bez API.
//
// Soubor stažený přes `fetch` s hlavičkou Authorization se do `<img>` dává
// jako object URL. Každé takové URL drží blob v paměti, dokud ho někdo
// neuvolní — cache proto vyřazuje nejdéle nepoužité položky (LRU) a při
// vyřazení volá `revokeUrl`. Mez je počtem položek i součtem velikostí.
//
// Uvolněné URL nechává už vykreslený obrázek na obrazovce (prohlížeč má
// data dekódovaná); znovu načíst ho z něj nejde, proto `peek()` vrací jen
// živé položky.

/**
 * @param {object} options
 * @param {(key: string) => Promise<Blob|null>} options.load  stáhne blob; `null` = nepovedlo se (neukládá se)
 * @param {(blob: Blob) => string} options.createUrl
 * @param {(url: string) => void} options.revokeUrl
 * @param {number} [options.limit]     nejvyšší počet položek
 * @param {number} [options.maxBytes]  nejvyšší součet velikostí blobů
 */
export function createObjectUrlCache({ load, createUrl, revokeUrl, limit = 300, maxBytes = 64 * 1024 * 1024 }) {
  /** Pořadí vložení = pořadí použití; první položka je nejdéle nepoužitá. */
  const entries = new Map(); // key → { url, size }
  const pending = new Map(); // key → Promise<string|null>
  let bytes = 0;
  // `clear()` zvedne generaci — načítání rozběhnuté před ním už nic neuloží.
  let generation = 0;

  function touch(key, entry) {
    entries.delete(key);
    entries.set(key, entry);
  }

  function evict() {
    for (const [key, entry] of entries) {
      // Poslední položku nevyřazuje ani nad mezí velikosti — jinak by se
      // velký soubor načítal při každém zobrazení znovu.
      if (entries.size <= 1 || (entries.size <= limit && bytes <= maxBytes)) break;
      entries.delete(key);
      bytes -= entry.size;
      revokeUrl(entry.url);
    }
  }

  /** Živé URL bez načítání, nebo `null`. */
  function peek(key) {
    const entry = entries.get(key);
    if (!entry) return null;
    touch(key, entry);
    return entry.url;
  }

  /** URL položky; souběžná volání téhož klíče sdílejí jedno načtení. */
  function get(key) {
    const cached = peek(key);
    if (cached !== null) return Promise.resolve(cached);

    const running = pending.get(key);
    if (running) return running;

    const startedIn = generation;
    const promise = (async () => {
      let blob = null;
      try {
        blob = await load(key);
      } catch {
        blob = null;
      }
      if (pending.get(key) === promise) pending.delete(key);
      if (blob === null || startedIn !== generation) return null;

      const entry = { url: createUrl(blob), size: blob.size ?? 0 };
      entries.set(key, entry);
      bytes += entry.size;
      evict();
      return entry.url;
    })();
    pending.set(key, promise);
    return promise;
  }

  /** Uvolní všechno — po odhlášení nesmí náhledy zůstat dalšímu uživateli. */
  function clear() {
    generation++;
    pending.clear();
    for (const entry of entries.values()) revokeUrl(entry.url);
    entries.clear();
    bytes = 0;
  }

  return {
    get,
    peek,
    clear,
    get size() { return entries.size; },
    get bytes() { return bytes; },
  };
}
