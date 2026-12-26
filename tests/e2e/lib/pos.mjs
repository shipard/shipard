// Čisté funkce průchodu kasy (#224 U20–U24): čtení sady „Prodejna“ z disku
// (názvy tlačítek, kas a položek se berou z dat sady, ne z textů rozhraní),
// čísla z obrazovky, poloha prvku v okně a zápis toho, co scénář provedl.
// Bez prohlížeče — testuje je `pos.test.mjs`.
import fs from 'node:fs';
import path from 'node:path';
import { WalkthroughState } from './walkthrough.mjs';

/** Prefix id kroků scénáře — v `walkthrough.json` jsou na místě id karet. */
export const STEP_ID_PREFIX = 'pos:';

/**
 * JSONC → hodnota: komentáře `//` a `/* *\/` mimo řetězce a čárky před
 * závorkou pryč. Soubory sady jsou generované, ale formát komentáře dovoluje.
 */
export function parseJsonc(text) {
  let out = '';
  let i = 0;
  const n = text.length;
  while (i < n) {
    const ch = text[i];
    if (ch === '"') {
      let j = i + 1;
      while (j < n && text[j] !== '"') j += text[j] === '\\' ? 2 : 1;
      out += text.slice(i, j + 1);
      i = j + 1;
    } else if (ch === '/' && text[i + 1] === '/') {
      while (i < n && text[i] !== '\n') i += 1;
    } else if (ch === '/' && text[i + 1] === '*') {
      const end = text.indexOf('*/', i + 2);
      i = end === -1 ? n : end + 2;
    } else {
      out += ch;
      i += 1;
    }
  }
  // Čárka před uzavírací závorkou (mimo řetězce — ty už jsou celé).
  let clean = '';
  for (let k = 0; k < out.length; k += 1) {
    const ch = out[k];
    if (ch === '"') {
      let j = k + 1;
      while (j < out.length && out[j] !== '"') j += out[j] === '\\' ? 2 : 1;
      clean += out.slice(k, j + 1);
      k = j;
    } else if (ch === ',' && /^\s*[}\]]/.test(out.slice(k + 1))) {
      // vynechat
    } else {
      clean += ch;
    }
  }
  return JSON.parse(clean);
}

function readFolder(datasetDir, folder) {
  const dir = path.join(datasetDir, folder);
  if (!fs.existsSync(dir)) return [];
  return fs
    .readdirSync(dir)
    .filter((name) => name.endsWith('.jsonc') || name.endsWith('.json'))
    .sort()
    .map((name) => parseJsonc(fs.readFileSync(path.join(dir, name), 'utf8')));
}

/**
 * Co scénář ze sady potřebuje: položky podle kódu (název, čárový kód)
 * a kasy podle kódu (název, skupiny, tlačítka s textem).
 *
 * @param {string} datasetDir
 * @returns {PosDataset}
 */
export function readPosDataset(datasetDir) {
  const items = new Map();
  for (const item of readFolder(datasetDir, 'items')) {
    if (typeof item?.code === 'string') items.set(item.code, { code: item.code, name: String(item.name ?? ''), ean: item.ean ?? null });
  }
  const registers = new Map();
  for (const file of readFolder(datasetDir, 'posRegisters')) {
    const register = file?.register;
    if (typeof register?.code !== 'string') continue;
    registers.set(register.code, {
      code: register.code,
      name: String(register.name ?? ''),
      sortOrder: Number(register.sortOrder ?? 0),
      groups: (file.groups ?? []).map((group) => ({
        name: String(group.name ?? ''),
        buttons: (group.buttons ?? []).map((button) => ({ item: button.item, label: button.label ?? null, ask: button.ask ?? null })),
      })),
    });
  }
  return new PosDataset(items, registers);
}

export class PosDataset {
  constructor(items, registers) {
    this.items = items;
    this.registers = registers;
  }

  item(code) {
    const item = this.items.get(code);
    if (!item) throw new Error(`Sada nemá položku ${code}.`);
    return item;
  }

  itemName(code) {
    return this.item(code).name;
  }

  ean(code) {
    const ean = this.item(code).ean;
    if (typeof ean !== 'string' || ean === '') throw new Error(`Položka ${code} nemá v sadě čárový kód.`);
    return ean;
  }

  register(code) {
    const register = this.registers.get(code);
    if (!register) throw new Error(`Sada nemá kasu ${code}.`);
    return register;
  }

  /** Názvy kas v pořadí nabídky. */
  registerNames() {
    return [...this.registers.values()].sort((a, b) => a.sortOrder - b.sortOrder).map((register) => register.name);
  }

  groupNames(registerCode) {
    return this.register(registerCode).groups.map((group) => group.name);
  }

  /** Skupina a text tlačítka položky na kase; text = popisek tlačítka, jinak název položky. */
  button(registerCode, itemCode) {
    for (const group of this.register(registerCode).groups) {
      const button = group.buttons.find((candidate) => candidate.item === itemCode);
      if (button) return { group: group.name, text: button.label ?? this.itemName(itemCode), ask: button.ask };
    }
    throw new Error(`Kasa ${registerCode} nemá v sadě tlačítko položky ${itemCode}.`);
  }

  /** Texty tlačítek skupiny v pořadí sady. */
  buttonTexts(registerCode, groupName) {
    const group = this.register(registerCode).groups.find((candidate) => candidate.name === groupName);
    if (!group) throw new Error(`Kasa ${registerCode} nemá v sadě skupinu ${groupName}.`);
    return group.buttons.map((button) => button.label ?? this.itemName(button.item));
  }

  hasButton(registerCode, itemCode) {
    return this.register(registerCode).groups.some((group) => group.buttons.some((button) => button.item === itemCode));
  }
}

/** Text z obrazovky bez pevných a úzkých mezer a okrajů. */
export function plain(text) {
  return String(text ?? '')
    .replace(/[\u00a0\u202f\u2009]/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

/**
 * Částka z obrazovky na haléře: `1 234,50 CZK` → 123450. Text bez částky → null.
 *
 * @param {string} text
 * @returns {number|null}
 */
export function minorFromText(text) {
  const match = /(-?\d[\d ]*)(?:[,.](\d{1,2}))?/.exec(plain(text));
  if (!match) return null;
  const whole = Number(match[1].replace(/ /g, ''));
  if (!Number.isFinite(whole)) return null;
  const cents = Number((match[2] ?? '').padEnd(2, '0') || '0');
  const sign = match[1].trim().startsWith('-') ? -1 : 1;
  return whole * 100 + sign * cents;
}

/** Haléře → částka do zápisu (`43700` → 437). */
export function amountFromMinor(minor) {
  return Math.round(minor) / 100;
}

/**
 * Mezery v číslech prodejek jedné řady: kde za číslem nenásleduje číslo
 * o jedna vyšší. Prodeje scénáře jdou na kase za sebou, takže mezera znamená
 * prodejku, o které scénář neví (dvojí úhrada).
 *
 * @param {string[]} numbers  čísla prodejek v pořadí, jak vznikaly
 * @returns {Array<{after: string, next: string}>}
 */
export function numberGaps(numbers) {
  const gaps = [];
  for (let i = 1; i < numbers.length; i += 1) {
    const before = /^(.*?)(\d+)$/.exec(numbers[i - 1]);
    const next = /^(.*?)(\d+)$/.exec(numbers[i]);
    const follows = before !== null && next !== null
      && next[1] === before[1]
      && BigInt(next[2]) === BigInt(before[2]) + 1n;
    if (!follows) gaps.push({ after: numbers[i - 1], next: numbers[i] });
  }
  return gaps;
}

/**
 * Leží obdélník prvku celý v okně? Tolerance půl pixelu na zaokrouhlení.
 *
 * @param {{x: number, y: number, width: number, height: number}|null} box
 * @param {{width: number, height: number}} viewport
 */
export function insideViewport(box, viewport) {
  if (!box) return false;
  const slack = 0.5;
  return (
    box.width > 0 &&
    box.height > 0 &&
    box.x >= -slack &&
    box.y >= -slack &&
    box.x + box.width <= viewport.width + slack &&
    box.y + box.height <= viewport.height + slack
  );
}

/** Adresa miniaplikace kasy z adresy aplikace (`…/app/` → `…/app/pos/`). */
export function posUrl(appUrl) {
  return `${appUrl.endsWith('/') ? appUrl : `${appUrl}/`}pos/`;
}

/**
 * Stav průchodu kasy: kroky scénáře na místě karet a navíc `performed` —
 * co scénář na kase provedl. Podle toho ověřuje server (U19).
 */
export class PosWalkthroughState extends WalkthroughState {
  constructor(options) {
    super(options);
    /** @type {Array<object>} dokončené prodeje v pořadí, jak vznikly */
    this.sales = [];
    /** Prodeje, které scénář zrušil — nesmí po nich zůstat nic rozepsaného. */
    this.cancelled = 0;
  }

  /**
   * @param {{step: string, register: string, method: 'cash'|'card', amount: number, total: number, number: string, docId: number|null, rows: Array<{item: string, quantity: number, price: number}>, payRequests?: number}} sale
   */
  sold(sale) {
    this.sales.push(sale);
  }

  /** Dokončené prodeje kasy od nejnovějšího — pořadí dialogu Dnešní prodeje. */
  salesOf(register) {
    return this.sales.filter((sale) => sale.register === register).reverse();
  }

  toJSON() {
    return { ...super.toJSON(), performed: { sales: this.sales, cancelled: this.cancelled } };
  }
}
