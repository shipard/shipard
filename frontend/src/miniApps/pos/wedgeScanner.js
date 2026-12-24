// Čtečka v režimu klávesnice (#222 D9, U26) — rozpoznání načteného kódu
// v proudu kláves. Čtečka se počítači hlásí jako klávesnice: pošle znaky
// kódu těsně za sebou a zakončí je Enterem. Od psaní člověka ji odliší jen
// rychlost: člověk mezi klávesami nechává desítky až stovky milisekund,
// čtečka jednotky.
//
// Pravidla:
//  - kód = aspoň `minLength` znaků, mezi sousedními nejvýš `maxGapMs`,
//    zakončených Enterem do téže prodlevy;
//  - klávesy v textovém poli se neposuzují vůbec (mimo textové pole) —
//    tam píše člověk a čtečka do pole píše jako on;
//  - klávesa s Ctrl, Alt nebo Meta je zkratka, ne znak;
//  - samotný Shift řadu nepřerušuje (čtečka jím píše velká písmena).
//
// Bez DOM: detektor dostává jen popis klávesy a čas; kdo ho krmí
// (`keydown` na okně) a co s kódem udělá, je věc obrazovky.

export const WEDGE_MAX_GAP_MS = 60;
export const WEDGE_MIN_LENGTH = 3;

/**
 * Je cíl klávesy textové pole? Stačí popis prvku — `tagName`, `type`,
 * `isContentEditable`, `readOnly`, `disabled`.
 *
 * @param {{tagName?: string, type?: string, isContentEditable?: boolean, readOnly?: boolean, disabled?: boolean}|null|undefined} target
 */
export function isTextEntry(target) {
  if (!target) return false;
  if (target.isContentEditable === true) return true;
  const tag = String(target.tagName ?? '').toUpperCase();
  if (tag === 'TEXTAREA' || tag === 'SELECT') return true;
  if (tag !== 'INPUT') return false;
  const type = String(target.type ?? 'text').toLowerCase();
  return !['button', 'submit', 'reset', 'checkbox', 'radio', 'range', 'color', 'file', 'image'].includes(type);
}

/**
 * Detektor kódu čtečky v proudu kláves.
 *
 * @param {{maxGapMs?: number, minLength?: number}} [options]
 * @returns {{feed: (key: {key: string, time: number, ctrlKey?: boolean, altKey?: boolean, metaKey?: boolean, textEntry?: boolean}) => string|null, reset: () => void, pending: () => number}}
 *          `feed` vrací načtený kód při Enteru, který ho zakončil, jinak `null`
 */
export function createWedgeDetector({ maxGapMs = WEDGE_MAX_GAP_MS, minLength = WEDGE_MIN_LENGTH } = {}) {
  let buffer = '';
  let last = 0;

  function reset() {
    buffer = '';
    last = 0;
  }

  function feed({ key, time, ctrlKey = false, altKey = false, metaKey = false, textEntry = false }) {
    if (textEntry) {
      reset();
      return null;
    }
    if (key === 'Shift') return null;

    const fast = buffer !== '' && time - last <= maxGapMs;

    if (key === 'Enter') {
      const code = fast && buffer.length >= minLength ? buffer : null;
      reset();
      return code;
    }
    if (typeof key !== 'string' || key.length !== 1 || ctrlKey || altKey || metaKey) {
      reset();
      return null;
    }

    // Pomalá klávesa řadu nezakončí kódem — začíná jí nová.
    buffer = fast ? buffer + key : key;
    last = time;
    return null;
  }

  return { feed, reset, pending: () => buffer.length };
}
