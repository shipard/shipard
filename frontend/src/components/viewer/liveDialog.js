/**
 * Čisté funkce živého dialogu akce záznamu (#225 D1) — dialog, jehož
 * podobu při každé změně pole přepočítá server (`LiveRecordAction`).
 *
 * Model: dialog si pamatuje **vlastní volby uživatele** pro každé pole,
 * které kdy ukázal (`values`). Zakázané pole ukazuje hodnotu serveru
 * (`field.value`), vlastní volba pod ním zůstává a vrátí se, až server
 * pole zase povolí. Žádné pravidlo závislostí tu není — to počítá jen
 * server.
 */

import { initialValues } from './recordActionRequest.js';

/** Zpoždění požadavku na popis u psaných polí (ms); přepínače hned. */
export const LIVE_TYPING_DELAY = 300;

/** Typy polí, do kterých se píše — popis se žádá až po pauze. */
const TYPED = ['text', 'textarea', 'number', 'date', 'datetime', 'password'];

/** Typy, jejichž hodnota do požadavku na popis nejde (tajemství, soubor). */
const NOT_DESCRIBED = ['password', 'file', 'notice'];

/** Za jak dlouho po změně pole požádat o nový popis. */
export function describeDelay(field) {
  return TYPED.includes(field?.type) ? LIVE_TYPING_DELAY : 0;
}

/**
 * Zapamatované hodnoty po novém popisu dialogu: co si dialog pamatuje,
 * zůstává (i u pole, které teď není vidět nebo je zakázané); pole, které
 * vidí poprvé, dostane výchozí hodnotu; `select`, jehož zapamatovaná
 * hodnota už v nabídce není, se vrací na výchozí.
 * @param {Record<string, any>} previous
 * @param {Array} fields pole nového popisu
 * @param {Date} [now]
 * @param {string|null} [zone]
 */
export function mergeValues(previous, fields, now = new Date(), zone = null) {
  const defaults = initialValues(fields, now, zone);
  const next = { ...previous };
  for (const field of fields) {
    if (!(field.id in defaults)) continue;
    if (!(field.id in next)) {
      next[field.id] = defaults[field.id];
      continue;
    }
    if (field.type === 'select' && next[field.id] !== null) {
      const offered = (field.options ?? []).some((option) => String(option.value) === String(next[field.id]));
      if (!offered) next[field.id] = defaults[field.id];
    }
  }
  return next;
}

/** Hodnota, kterou pole ukazuje: zakázané hodnotu serveru, jinak vlastní volbu. */
export function shownValue(field, values) {
  return field?.disabled === true ? (field.value ?? null) : values?.[field.id];
}

/**
 * Hodnoty polí právě zobrazeného dialogu tak, jak je uživatel vidí — pro
 * kontrolu před odesláním a tělo požadavku na provedení.
 * @param {Array} fields
 * @param {Record<string, any>} values
 */
export function shownValues(fields, values) {
  const out = {};
  for (const field of fields) {
    if (field.type === 'notice' || field.type === 'file') continue;
    out[field.id] = shownValue(field, values);
  }
  return out;
}

/**
 * Hodnoty pro požadavek na popis: vlastní volby uživatele (u zakázaného
 * pole ta zapamatovaná, ne vynucená) bez hesel. `seen` jsou typy polí,
 * která dialog kdy ukázal (`{<id>: <typ>}`).
 * @param {Record<string, any>} values
 * @param {Record<string, string>} seen
 */
export function describeValues(values, seen) {
  const out = {};
  for (const [id, value] of Object.entries(values ?? {})) {
    if (NOT_DESCRIBED.includes(seen?.[id])) continue;
    if (value === undefined) continue;
    out[id] = typeof value === 'string' && value.trim() === '' ? null : value;
  }
  return out;
}

/** Typy polí popisu přidané k dosud viděným. */
export function seenTypes(seen, fields) {
  const next = { ...seen };
  for (const field of fields) next[field.id] = field.type;
  return next;
}

/**
 * Pořadí odpovědí: požadavky se číslují a platí jen odpověď na poslední.
 * `begin()` vrací číslo požadavku, `isCurrent(n)` říká, jestli se jeho
 * odpověď má použít, `cancel()` zneplatní všechny rozeslané (zavření
 * dialogu).
 */
export function createLiveSequence() {
  let last = 0;
  return {
    begin() {
      last += 1;
      return last;
    },
    isCurrent(number) {
      return number === last;
    },
    cancel() {
      last += 1;
    },
  };
}

/**
 * Smí se dialog odeslat? U živého dialogu až když poslední změna má
 * odpověď a ta nebyla chyba; dialog s `submitDisabled` nikdy.
 * @param {{live: boolean, pending: boolean, failed: boolean, submitting: boolean, blocked?: boolean}} state
 */
export function canSubmit({ live, pending, failed, submitting, blocked = false }) {
  if (submitting || blocked) return false;
  return !live || (!pending && !failed);
}

/**
 * Má si dialog o popis říct hned při otevření? Živý dialog s `deferred`
 * nese z detailu jen zástupný popis.
 * @param {object|null|undefined} dialog popis dialogu z detailu
 */
export function describesOnOpen(dialog) {
  return dialog?.live === true && dialog?.deferred === true;
}

/**
 * Pole s nadpisem skupiny nad sebou: `[{field, heading}]`, `heading` je
 * text skupiny u jejího prvního pole, jinak `null`.
 * @param {Array} fields
 */
export function groupedFields(fields) {
  let current = null;
  return fields.map((field) => {
    const group = field.group ?? null;
    const heading = group !== null && group !== current ? group : null;
    current = group;
    return { field, heading };
  });
}

/**
 * Potvrzení před odesláním z popisu dialogu (`dialog.confirm`, #225 D23):
 * `{name, title, text, items, submitLabel}`, nebo `null`, když ho dialog
 * nemá. Popis bez jména potvrzením není — nebylo by co poslat.
 * @param {object|null|undefined} dialog
 * @returns {{name: string, title: string, text: string, items: string[], submitLabel: string|null}|null}
 */
export function confirmOf(dialog) {
  const confirm = dialog?.confirm;
  if (confirm === null || typeof confirm !== 'object' || typeof confirm.name !== 'string' || confirm.name === '') {
    return null;
  }
  return {
    name: confirm.name,
    title: typeof confirm.title === 'string' ? confirm.title : '',
    text: typeof confirm.text === 'string' ? confirm.text : '',
    items: Array.isArray(confirm.items) ? confirm.items.filter((item) => typeof item === 'string' && item !== '') : [],
    submitLabel: typeof confirm.submitLabel === 'string' && confirm.submitLabel !== '' ? confirm.submitLabel : null,
  };
}

/**
 * Má se dialog po odmítnutém odeslání zeptat znovu? Ano, když uživatel
 * potvrdil `confirmedName`, ale nový popis nese **jiné** potvrzení — stav
 * se mezitím změnil a potvrzení krylo jinou změnu. Stejné jméno znamená,
 * že server odmítl z jiného důvodu; bez potvrzení v novém popisu není na
 * co se ptát.
 * @param {string|null} confirmedName jméno, se kterým se odesílalo
 * @param {object|null|undefined} dialog nový popis dialogu
 */
export function asksAgain(confirmedName, dialog) {
  const next = confirmOf(dialog);
  return typeof confirmedName === 'string' && next !== null && next.name !== confirmedName;
}

/** Šířka dialogu akce: běžný a široký (`size: "wide"`). */
export const DIALOG_WIDTH = '32.5rem';
export const DIALOG_WIDTH_WIDE = '67.5rem';

/**
 * Rozměry dialogu akce (#225 D17). Široký živý dialog (průvodce) má
 * **pevnou výšku** obsahových modalů (`contentModalSize()`), ať se při
 * každém přepočtu popisu neposouvá — pole a obsah vedle nich pak rolují
 * každý zvlášť a tlačítka zůstávají vidět. Šířka se nemění; ostatní
 * dialogy mají výšku podle obsahu.
 * @param {{wide: boolean, live: boolean}} dialog
 * @param {{height: string, maxHeight: string|undefined}} contentSize výsledek `contentModalSize()`
 * @returns {{fixed: boolean, width: string, height: string|undefined, maxHeight: string|undefined}}
 */
export function dialogSize({ wide, live }, contentSize) {
  const width = wide ? DIALOG_WIDTH_WIDE : DIALOG_WIDTH;
  if (!wide || !live) return { fixed: false, width, height: undefined, maxHeight: undefined };
  return { fixed: true, width, height: contentSize.height, maxHeight: contentSize.maxHeight };
}
