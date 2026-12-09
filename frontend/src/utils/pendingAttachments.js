// Čisté funkce pro čekající přílohy nového záznamu (#199 D19) — soubory
// vybrané ve formuláři dřív, než záznam existuje. Drží je prohlížeč
// a nahrají se hned po založení záznamu (docs/attachments.md § 7).
//
// Seznam je pole objektů `File`; funkce ho nikdy nemění v místě — vracejí
// nové pole, protože žije ve `$state` formuláře.

/** Klíč duplicity: název + velikost + čas změny. JSON kvůli oddělovači. */
function fileKey(file) {
  return JSON.stringify([file?.name ?? '', file?.size ?? 0, file?.lastModified ?? 0]);
}

/**
 * Přidá soubory na konec seznamu. Soubor, který v něm už je (stejný název,
 * velikost a čas změny), se nepřidá podruhé — ani když ho uživatel vybere
 * dvakrát v jednom přetažení.
 *
 * @param {File[]} pending
 * @param {Iterable<File>|ArrayLike<File>|null|undefined} files `FileList` i pole
 * @returns {File[]}
 */
export function addPending(pending, files) {
  const result = [...(pending ?? [])];
  const seen = new Set(result.map(fileKey));
  for (const file of Array.from(files ?? [])) {
    if (file == null) continue;
    const key = fileKey(file);
    if (seen.has(key)) continue;
    seen.add(key);
    result.push(file);
  }
  return result;
}

/**
 * Odebere soubor na dané pozici.
 *
 * @param {File[]} pending
 * @param {number} index
 * @returns {File[]}
 */
export function removePending(pending, index) {
  return (pending ?? []).filter((_, i) => i !== index);
}

/**
 * Nahraje soubory postupně, jeden po druhém. Nikdy nevyhodí výjimku:
 * selhání jednoho souboru (odpověď bez `success`, chyba sítě, odpověď,
 * která není JSON — třeba 413 od webového serveru) se zapíše a pokračuje
 * se dalším.
 *
 * @param {File[]} files
 * @param {(file: File) => Promise<{success?: boolean}|null|undefined>} upload
 * @param {(done: number, total: number) => void} [onProgress] po každém souboru
 * @returns {Promise<{uploaded: number, failed: string[]}>} `failed` = názvy souborů
 */
export async function uploadPending(files, upload, onProgress) {
  const list = Array.from(files ?? []);
  const failed = [];
  let uploaded = 0;
  for (let i = 0; i < list.length; i++) {
    const file = list[i];
    let ok = false;
    try {
      const res = await upload(file);
      ok = res?.success === true;
    } catch {
      ok = false;
    }
    if (ok) uploaded++;
    else failed.push(file?.name ?? '');
    onProgress?.(i + 1, list.length);
  }
  return { uploaded, failed };
}
