// Průchod kasy v prohlížeči nad sadou „Prodejna“ (#224 U18–U24): výběr kasy,
// prodej tlačítky, hledáním a čtečkou, úhrada hotově a kartou, výpadek
// odpovědi úhrady, zrušení prodeje, Dnešní prodeje, druhá kasa a tři velikosti
// obrazovky. Jeden test; každý krok je `test.step` s vlastním id a zapisuje
// se do `walkthrough.json` na místě karty (selhání se sbírají, trace jen
// u selhaného kroku). Co scénář prodal, zapisuje do `performed` — podle toho
// ověřuje server (`shpd-ds dataset-e2e`).
//
// Prvky se hledají přes `data-testid`; názvy kas, skupin, tlačítek a položek
// i čárové kódy se berou ze souborů sady (`SHPD_E2E_DATASET_DIR`), ne z textů
// rozhraní. **Očekávané částky jsou napsané ručně** (U20) — nepočítá je kód
// aplikace ani tenhle soubor: kdo změní cenu v sadě, opraví je tady.
import { test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { readEnv, traceFileName, CardFailure, summarize } from './lib/walkthrough.mjs';
import { STEP_ID_PREFIX, readPosDataset, plain, insideViewport, numberGaps, posUrl, PosWalkthroughState } from './lib/pos.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const env = readEnv(process.env, { defaultOutputDir: path.join(here, '.out') });
const tracesDir = path.join(env.outputDir, 'traces');
if (env.datasetDir === null) throw new Error('Chybí proměnná prostředí SHPD_E2E_DATASET_DIR (složka sady s kasami).');
const set = readPosDataset(env.datasetDir);

const MAIN = 'HLAVNI';
const STAND = 'STANEK';
const PAY_URL = '**/_ui/mini-apps/pos/op/pay';

const DESKTOP = { width: 1440, height: 900 };
const TABLET = { width: 1024, height: 768 };
const PHONE = { width: 390, height: 844 };

/** Čárový kód, který v sadě nemá žádná položka. */
const UNKNOWN_CODE = '2000000009993';

// --- čekání a selhání ------------------------------------------------------

function fail(step, reason, message, extra = {}) {
  return new CardFailure(step, reason, { message: String(message).slice(0, 500), ...extra });
}

/** Čeká, až `read()` vrátí hodnotu, kterou `ok` přijme; jinak selhání kroku s poslední hodnotou. */
async function until(read, ok, { step, reason, what, timeout = 10_000 }) {
  const deadline = Date.now() + timeout;
  let last;
  let error = null;
  for (;;) {
    try {
      last = await read();
      error = null;
      if (ok(last)) return last;
    } catch (caught) {
      error = caught;
    }
    if (Date.now() >= deadline) break;
    await new Promise((resolve) => setTimeout(resolve, 100));
  }
  const seen = error !== null ? `chyba: ${String(error.message ?? error).split('\n')[0]}` : JSON.stringify(last);
  throw fail(step, reason, `${what} — je ${seen}`);
}

async function expectText(locator, expected, { step, reason = 'text_mismatch', what }) {
  await until(async () => plain(await locator.first().textContent({ timeout: 2000 })), (text) => text === expected, {
    step,
    reason,
    what: `${what}: čekáno ${JSON.stringify(expected)}`,
  });
}

async function expectVisible(locator, { step, reason = 'not_visible', what, timeout = 10_000 }) {
  try {
    await locator.first().waitFor({ state: 'visible', timeout });
  } catch {
    throw fail(step, reason, `${what} se neobjevilo`);
  }
}

async function expectGone(locator, { step, reason = 'still_visible', what, timeout = 10_000 }) {
  try {
    await locator.first().waitFor({ state: 'hidden', timeout });
  } catch {
    throw fail(step, reason, `${what} nezmizelo`);
  }
}

async function expectCount(locator, expected, { step, reason = 'count_mismatch', what }) {
  await until(() => locator.count(), (count) => count === expected, { step, reason, what: `${what}: čekáno ${expected}` });
}

// --- obrazovka kasy --------------------------------------------------------

const tid = (page, id) => page.getByTestId(id);
const escapeRe = (text) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
const exactly = (text) => new RegExp(`^\\s*${escapeRe(text)}\\s*$`);

async function openPos(page, step = 'open') {
  await page.goto(posUrl(env.appUrl));
  if (await tid(page, 'login-name').count()) {
    throw fail(step, 'login', 'Aplikace ukazuje přihlášení — session ve storageState neplatí (origin nebo token).');
  }
  await expectVisible(page.locator('[data-testid="pos-app"], [data-testid="pos-register-choice"]'), {
    step,
    reason: 'pos_not_open',
    what: 'Obrazovka kasy ani výběr kasy',
    timeout: 30_000,
  });
}

async function pickRegister(page, code, step) {
  const name = set.register(code).name;
  const button = page
    .locator('[data-testid^="pos-pick-register-"]')
    .filter({ has: tid(page, 'pos-pick-register-name').getByText(name, { exact: true }) });
  await expectCount(button, 1, { step, reason: 'register_missing', what: `Kasa ${JSON.stringify(name)} ve výběru` });
  await button.click();
  await expectVisible(tid(page, 'pos-app'), { step, reason: 'register_not_open', what: 'Obrazovka kasy', timeout: 30_000 });
  await expectText(tid(page, 'pos-register-name'), name, { step, what: 'Název kasy v záhlaví' });
}

async function rows(page) {
  return tid(page, 'pos-row').evaluateAll((nodes) =>
    nodes.map((node) => ({
      text: node.querySelector('[data-testid="pos-row-text"]')?.textContent ?? '',
      detail: node.querySelector('[data-testid="pos-row-detail"]')?.textContent ?? '',
      amount: node.querySelector('[data-testid="pos-row-amount"]')?.textContent ?? '',
    })),
  );
}

const plainRows = (list) => list.map((row) => [plain(row.text), plain(row.detail), plain(row.amount)]);

/** Text řádku položky: přidaná tlačítkem kasy nese jeho text, z hledání a čtečky název položky. */
const rowText = (register, code) => (set.hasButton(register, code) ? set.button(register, code).text : set.itemName(code));

/**
 * Řádky prodeje: `[kód položky, množství × cena, částka]`, text řádku ze sady.
 *
 * @param {Array<[string, string, string]>} expected
 */
async function expectRows(page, expected, step, register = MAIN) {
  const wanted = expected.map(([code, detail, amount]) => [rowText(register, code), detail, amount]);
  await until(async () => plainRows(await rows(page)), (seen) => JSON.stringify(seen) === JSON.stringify(wanted), {
    step,
    reason: 'rows_mismatch',
    what: `Řádky prodeje: čekáno ${JSON.stringify(wanted)}`,
  });
}

async function expectTotal(page, expected, step) {
  await expectText(tid(page, 'pos-total-amount'), expected, { step, reason: 'total_mismatch', what: 'Celkem' });
}

async function waitSaved(page, step) {
  try {
    await page.locator('[data-testid="pos-save-status"][data-status="saved"]').waitFor({ state: 'attached', timeout: 15_000 });
  } catch {
    throw fail(step, 'not_saved', 'Prodej se do 15 s neuložil');
  }
}

/** Je otevřená kasa `code` s prázdným rozpracovaným prodejem? Jinak ji do toho stavu dostane. */
async function fresh(page, code, step) {
  const name = set.register(code).name;
  const onApp = (await tid(page, 'pos-app').count()) > 0;
  const dialogs = onApp ? await page.locator('[role="dialog"]').count() : 0;
  if (!onApp || dialogs > 0) await openPos(page, step);
  for (let i = 0; i < 4; i += 1) {
    if (await tid(page, 'pos-register-choice').count()) {
      await pickRegister(page, code, step);
      continue;
    }
    if (await tid(page, 'pos-result').count()) {
      await tid(page, 'pos-result-next').click();
      await expectGone(tid(page, 'pos-result'), { step, what: 'Výsledek úhrady' });
      continue;
    }
    if (await tid(page, 'pos-row').count()) {
      await cancelSale(page, step);
      continue;
    }
    if (plain(await tid(page, 'pos-register-name').textContent()) !== name) {
      await expectVisible(tid(page, 'pos-switch-register'), { step, reason: 'cannot_switch', what: 'Tlačítko jiné kasy' });
      await tid(page, 'pos-switch-register').click();
      await expectVisible(tid(page, 'pos-register-choice'), { step, reason: 'choice_missing', what: 'Výběr kasy' });
      continue;
    }
    break;
  }
  await expectVisible(tid(page, 'pos-rows-empty'), { step, reason: 'sale_not_empty', what: 'Prázdný prodej' });
  await expectText(tid(page, 'pos-register-name'), name, { step, what: 'Název kasy v záhlaví' });
}

async function cancelSale(page, step) {
  await tid(page, 'pos-cancel-sale').click();
  const dialog = tid(page, 'pos-cancel-dialog');
  await expectVisible(dialog, { step, reason: 'cancel_dialog', what: 'Dotaz na zrušení prodeje' });
  await dialog.getByTestId('confirm-ok').click();
  await expectVisible(tid(page, 'pos-rows-empty'), { step, reason: 'cancel_failed', what: 'Prázdný prodej po zrušení' });
}

async function selectGroup(page, groupName, step) {
  const tab = page.locator('[data-testid^="pos-group-"]').filter({ hasText: exactly(groupName) });
  await expectCount(tab, 1, { step, reason: 'group_missing', what: `Skupina ${JSON.stringify(groupName)}` });
  if ((await tab.getAttribute('aria-selected')) !== 'true') await tab.click();
}

function tileByText(page, text) {
  return page.locator('[data-testid^="pos-tile-"]').filter({ has: tid(page, 'pos-tile-text').getByText(text, { exact: true }) });
}

/** Dlaždice položky na kase: přepne na její skupinu a vrátí tlačítko. */
async function tile(page, register, code, step) {
  const button = set.button(register, code);
  await selectGroup(page, button.group, step);
  const locator = tileByText(page, button.text);
  await expectCount(locator, 1, { step, reason: 'tile_missing', what: `Tlačítko ${JSON.stringify(button.text)} ve skupině ${JSON.stringify(button.group)}` });
  return locator;
}

async function tap(page, register, code, step) {
  await (await tile(page, register, code, step)).click();
}

async function tileTexts(page) {
  return (await tid(page, 'pos-tiles').getByTestId('pos-tile-text').allTextContents()).map(plain);
}

/** Číslo na číselné klávesnici dialogu — klikáním na její klávesy (`12,5`). */
async function padType(dialog, text) {
  for (const ch of text) {
    await dialog.getByTestId(ch === ',' ? 'pad-key-decimal' : `pad-key-${ch}`).click();
  }
}

/** Tlačítko s dotazem (množství nebo cena): hodnota klávesnicí a potvrzení. */
async function tapAsk(page, register, code, value, step) {
  await tap(page, register, code, step);
  const dialog = tid(page, 'pos-ask-dialog');
  await expectVisible(dialog, { step, reason: 'ask_dialog', what: `Dotaz tlačítka ${code}` });
  await padType(dialog, value);
  await dialog.getByTestId('pos-ask-confirm').click();
  await expectGone(dialog, { step, what: 'Dotaz tlačítka' });
}

function rowOf(page, code, register = MAIN) {
  return tid(page, 'pos-row').filter({ has: tid(page, 'pos-row-text').getByText(rowText(register, code), { exact: true }) });
}

/**
 * Čtečka v režimu klávesnice (U22): znaky kódu těsně za sebou a Enter, mimo
 * textové pole — tak, jak ji vidí prohlížeč.
 */
async function scan(page, code) {
  await page.evaluate(() => {
    const active = document.activeElement;
    if (active instanceof HTMLInputElement || active instanceof HTMLTextAreaElement) active.blur();
  });
  await page.keyboard.type(`${code}\n`);
}

async function expectOnScreen(page, testids, step) {
  const viewport = page.viewportSize();
  for (const id of testids) {
    const locator = tid(page, id).first();
    await expectVisible(locator, { step, reason: 'off_screen', what: `Prvek ${id}` });
    const box = await locator.boundingBox();
    if (!insideViewport(box, viewport)) {
      throw fail(step, 'off_screen', `Prvek ${id} není celý v okně ${viewport.width}×${viewport.height}: ${JSON.stringify(box)}`);
    }
  }
  const page_ = await page.evaluate(() => ({
    width: document.documentElement.scrollWidth,
    height: document.documentElement.scrollHeight,
    innerWidth: window.innerWidth,
    innerHeight: window.innerHeight,
  }));
  if (page_.width > page_.innerWidth || page_.height > page_.innerHeight) {
    throw fail(step, 'page_overflow', `Stránka přetéká okno: ${JSON.stringify(page_)}`);
  }
}

// --- úhrada, tisk a účtenka ------------------------------------------------

/**
 * Zaplatí rozpracovaný prodej a přečte výsledek z obrazovky.
 *
 * @param {object} pay
 * @param {'cash'|'card'} pay.method
 * @param {string} pay.due            částka k úhradě na obrazovce úhrady
 * @param {string} [pay.received]     přijatá hotovost klávesnicí (`500`)
 * @param {number} [pay.note]         přijatá hotovost rychlou bankovkou (haléře)
 * @param {string} [pay.change]       vráceno
 * @param {string} [pay.receivedText] přijato ve výsledku
 * @param {number} [pay.timeout]      jak dlouho čekat na výsledek
 * @param {(page: import('@playwright/test').Page) => Promise<void>} [pay.inDialog]  kontrola otevřené úhrady
 * @returns {Promise<{number: string, docId: number|null}>}
 */
async function payAndRead(page, step, pay) {
  await tid(page, `pos-pay-${pay.method}`).click();
  const dialog = tid(page, 'pos-pay-dialog');
  await expectVisible(dialog, { step, reason: 'pay_dialog', what: 'Obrazovka úhrady' });
  await expectText(dialog.getByTestId('pos-pay-amount'), pay.due, { step, reason: 'due_mismatch', what: 'K úhradě' });
  if (pay.received !== undefined) await padType(dialog.getByTestId('pos-pay-pad'), pay.received);
  if (pay.note !== undefined) await dialog.getByTestId(`pos-pay-note-${pay.note}`).click();
  if (pay.change !== undefined) {
    await expectText(dialog.getByTestId('pos-pay-change'), pay.change, { step, reason: 'change_mismatch', what: 'Vráceno na obrazovce úhrady' });
  }
  if (pay.inDialog) await pay.inDialog(page);
  await dialog.getByTestId('pos-pay-confirm').click();

  const result = tid(page, 'pos-result');
  await expectVisible(result, { step, reason: 'not_paid', what: 'Výsledek úhrady', timeout: pay.timeout ?? 20_000 });
  await expectGone(dialog, { step, what: 'Obrazovka úhrady' });
  await expectText(result.getByTestId('pos-result-amount'), pay.due, { step, reason: 'paid_mismatch', what: 'Zaplaceno' });
  const method = await result.getAttribute('data-method');
  if (method !== pay.method) throw fail(step, 'method_mismatch', `Způsob úhrady ve výsledku: čekáno ${pay.method}, je ${method}`);
  if (pay.receivedText !== undefined) {
    await expectText(result.getByTestId('pos-result-received'), pay.receivedText, { step, reason: 'received_mismatch', what: 'Přijato' });
    await expectText(result.getByTestId('pos-result-change'), pay.change, { step, reason: 'change_mismatch', what: 'Vráceno' });
  } else {
    await expectCount(result.getByTestId('pos-result-change'), 0, { step, reason: 'change_unexpected', what: 'Vráceno bez přijaté hotovosti' });
  }
  const number = plain(await result.getByTestId('pos-result-number').textContent());
  if (number === '' || number === '—') throw fail(step, 'no_receipt_number', 'Výsledek úhrady nemá číslo prodejky');
  const doc = Number(await result.getAttribute('data-doc'));
  return { number, docId: Number.isInteger(doc) && doc > 0 ? doc : null };
}

/** Tisk se zachytává, netiskne (U21): kolikrát scénář viděl dialog tisku. */
async function expectPrints(prints, expected, step, what) {
  await until(() => prints.length, (count) => count >= expected, { step, reason: 'print_missing', what: `${what}: čekáno tisků ${expected}`, timeout: 10_000 });
  // Druhý tisk by přišel hned po prvním — chvíli počkat, jestli nepřijde.
  await new Promise((resolve) => setTimeout(resolve, 1200));
  if (prints.length !== expected) throw fail(step, 'print_extra', `${what}: čekáno tisků ${expected}, je ${prints.length}`);
}

/** Texty, které účtenka musí nést (bez ohledu na zalomení a mezery). */
function missingOnReceipt(text, wanted) {
  const flat = plain(text);
  return wanted.filter((piece) => !flat.includes(piece));
}

async function expectReceipt(text, wanted, step, what) {
  const missing = missingOnReceipt(text, wanted);
  if (missing.length > 0) throw fail(step, 'receipt_mismatch', `${what} nenese ${JSON.stringify(missing)} — je ${JSON.stringify(plain(text).slice(0, 300))}`);
}

/** Otevře účtenku z výsledku úhrady, přečte ji a zavře. */
async function readShownReceipt(page, step, { open, width }) {
  await open.click();
  const dialog = tid(page, 'pos-receipt-dialog');
  await expectVisible(dialog, { step, reason: 'receipt_dialog', what: 'Zobrazení účtenky' });
  const receipt = dialog.getByTestId('receipt');
  await expectVisible(receipt, { step, reason: 'receipt_not_loaded', what: 'Účtenka', timeout: 20_000 });
  const seenWidth = await receipt.getAttribute('data-width');
  if (seenWidth !== String(width)) throw fail(step, 'receipt_width', `Šířka účtenky: čekáno ${width} mm, je ${seenWidth}`);
  const text = await receipt.innerText();
  await dialog.getByTestId('pos-receipt-close').click();
  await expectGone(dialog, { step, what: 'Zobrazení účtenky' });
  return text;
}

// --- kroky scénáře ---------------------------------------------------------
//
// Krok dostane `run` = {page, state, prints}. `needs` jmenuje kroky, na jejichž
// výsledku stojí (rozpracovaný prodej prvního nákupu jde přes šest kroků).

/** Řádky prvního nákupu po jednotlivých krocích — ručně (U20). */
const FIRST_AFTER_TILES = [
  ['KOLAC', '2 ks × 18,00', '36,00'],
  ['ROHLIK', '5 ks × 3,00', '15,00'],
  ['SYR', '0,35 kg × 219,00', '76,65'],
  ['ZBOZI-R', '1 ks × 125,00', '125,00'],
];
const FIRST_AFTER_PRICES = [
  ['KOLAC', '2 ks × 20,00', '40,00'],
  ['ROHLIK', '5 ks × 3,00', '15,00'],
  ['SYR', '0,35 kg × 219,00', '76,65'],
  ['ZBOZI-R', '1 ks × 125,00', '125,00'],
  ['SESIT', '1 ks × 19,36', '19,36'],
  ['OBAL', '1 ks × 3,00', '3,00'],
];
const FIRST_AFTER_SEARCH = [...FIRST_AFTER_PRICES, ['DZUS', '1 ks × 39,90', '39,90']];
const FIRST_COMPLETE = [...FIRST_AFTER_SEARCH, ['VANOCKA', '2 ks × 59,00', '118,00']];

const STEPS = [
  {
    // 1. Výběr kasy ze dvou, záhlaví, skupiny a tlačítka; neprodejné tlačítko chybí.
    id: 'choose',
    async run({ page }) {
      const step = 'choose';
      await openPos(page, step);
      await expectVisible(tid(page, 'pos-register-choice'), { step, reason: 'choice_missing', what: 'Výběr kasy' });
      const offered = (await tid(page, 'pos-pick-register-name').allTextContents()).map(plain);
      if (JSON.stringify(offered) !== JSON.stringify(set.registerNames())) {
        throw fail(step, 'registers_mismatch', `Nabídka kas: čekáno ${JSON.stringify(set.registerNames())}, je ${JSON.stringify(offered)}`);
      }
      await pickRegister(page, MAIN, step);

      const groups = (await page.locator('[data-testid^="pos-group-"]').allTextContents()).map(plain);
      if (JSON.stringify(groups) !== JSON.stringify(set.groupNames(MAIN))) {
        throw fail(step, 'groups_mismatch', `Skupiny tlačítek: čekáno ${JSON.stringify(set.groupNames(MAIN))}, je ${JSON.stringify(groups)}`);
      }
      // Sezónní nabídka nemá cenu a tlačítko se na ni neptá: prodat nejde, na obrazovce není.
      const unsellable = set.button(MAIN, 'SEZONA');
      for (const group of set.groupNames(MAIN)) {
        await selectGroup(page, group, step);
        const wanted = set.buttonTexts(MAIN, group).filter((text) => text !== unsellable.text);
        await until(() => tileTexts(page), (seen) => JSON.stringify(seen) === JSON.stringify(wanted), {
          step,
          reason: 'tiles_mismatch',
          what: `Tlačítka skupiny ${JSON.stringify(group)}: čekáno ${JSON.stringify(wanted)}`,
        });
      }
      await expectCount(tileByText(page, unsellable.text), 0, { step, reason: 'unsellable_shown', what: 'Neprodejné tlačítko' });

      // Cena na tlačítku: s DPH, u dotazu na množství s jednotkou, dopočtená z ceny bez DPH.
      for (const [code, price] of [['KOLAC', '18,00'], ['ROHLIK', '3,00 / ks'], ['SYR', '219,00 / kg'], ['SESIT', '19,36']]) {
        await expectText((await tile(page, MAIN, code, step)).getByTestId('pos-tile-price'), price, { step, reason: 'tile_price', what: `Cena na tlačítku ${code}` });
      }
      await expectVisible(tid(page, 'pos-rows-empty'), { step, reason: 'sale_not_empty', what: 'Prázdný prodej' });
      await expectTotal(page, '0,00 CZK', step);
    },
  },
  {
    // 2. Prodej tlačítky: dvakrát totéž, plus a minus, odebrání řádku, dotaz na
    //    množství, kilogramy s desetinami, dotaz na cenu.
    id: 'tiles',
    async run({ page }) {
      const step = 'tiles';
      await fresh(page, MAIN, step);
      await tap(page, MAIN, 'KOLAC', step);
      await tap(page, MAIN, 'KOLAC', step);
      await expectRows(page, [['KOLAC', '2 ks × 18,00', '36,00']], step);
      await rowOf(page, 'KOLAC').getByTestId('pos-row-plus').click();
      await expectRows(page, [['KOLAC', '3 ks × 18,00', '54,00']], step);
      await rowOf(page, 'KOLAC').getByTestId('pos-row-minus').click();
      await expectRows(page, [['KOLAC', '2 ks × 18,00', '36,00']], step);

      // Minus u jednoho kusu řádek odebere.
      await tap(page, MAIN, 'BAGETA', step);
      await expectRows(page, [['KOLAC', '2 ks × 18,00', '36,00'], ['BAGETA', '1 ks × 14,00', '14,00']], step);
      await expectTotal(page, '50,00 CZK', step);
      await rowOf(page, 'BAGETA').getByTestId('pos-row-minus').click();
      await expectRows(page, [['KOLAC', '2 ks × 18,00', '36,00']], step);

      await tapAsk(page, MAIN, 'ROHLIK', '5', step);
      await tapAsk(page, MAIN, 'SYR', '0,35', step);
      await tapAsk(page, MAIN, 'ZBOZI-R', '125', step);
      await expectRows(page, FIRST_AFTER_TILES, step);
      await expectTotal(page, '252,65 CZK', step);
    },
  },
  {
    // 3. Změna ceny řádku; položka s cenou jen bez DPH; vratný obal; odebrání z dialogu řádku.
    id: 'prices',
    needs: ['tiles'],
    async run({ page }) {
      const step = 'prices';
      await rowOf(page, 'KOLAC').getByTestId('pos-row-edit').click();
      const dialog = tid(page, 'pos-row-dialog');
      await expectVisible(dialog, { step, reason: 'row_dialog', what: 'Úprava řádku' });
      // Druhé pole přepínače je cena (první množství).
      await dialog.getByTestId('pos-row-field').getByRole('radio').nth(1).click();
      await padType(dialog, '20');
      await expectText(dialog.getByTestId('pos-row-dialog-amount').locator('strong'), '40,00 CZK', { step, reason: 'row_amount', what: 'Částka v úpravě řádku' });
      await dialog.getByTestId('pos-row-save').click();
      await expectGone(dialog, { step, what: 'Úprava řádku' });
      await expectTotal(page, '256,65 CZK', step);

      await tap(page, MAIN, 'SESIT', step);
      await tap(page, MAIN, 'OBAL', step);
      await expectRows(page, FIRST_AFTER_PRICES, step);
      await expectTotal(page, '279,01 CZK', step);

      await tap(page, MAIN, 'TASKA', step);
      await expectTotal(page, '284,01 CZK', step);
      await rowOf(page, 'TASKA').getByTestId('pos-row-edit').click();
      await expectVisible(dialog, { step, reason: 'row_dialog', what: 'Úprava řádku' });
      await dialog.getByTestId('pos-row-remove').click();
      await expectGone(dialog, { step, what: 'Úprava řádku' });
      await expectRows(page, FIRST_AFTER_PRICES, step);
      await expectTotal(page, '279,01 CZK', step);
    },
  },
  {
    // 4. Hledání podle názvu; položka bez daňové skupiny ukáže důvod a nepřidá se.
    id: 'search',
    needs: ['prices'],
    async run({ page }) {
      const step = 'search';
      const dialog = tid(page, 'pos-search-dialog');
      const found = (code) => dialog.getByTestId('pos-search-item').filter({ has: tid(page, 'pos-search-item-name').getByText(set.itemName(code), { exact: true }) });

      await tid(page, 'pos-search-open').click();
      await expectVisible(dialog, { step, reason: 'search_dialog', what: 'Hledání' });
      await dialog.locator('input').fill(set.itemName('DZUS'));
      await expectCount(found('DZUS'), 1, { step, reason: 'search_not_found', what: `Položka ${JSON.stringify(set.itemName('DZUS'))} ve výsledcích` });
      await found('DZUS').click();
      await expectGone(dialog, { step, what: 'Hledání' });
      await expectRows(page, FIRST_AFTER_SEARCH, step);
      await expectTotal(page, '318,91 CZK', step);

      await tid(page, 'pos-search-open').click();
      await expectVisible(dialog, { step, reason: 'search_dialog', what: 'Hledání' });
      await dialog.locator('input').fill(set.itemName('NOVINKA'));
      await expectCount(found('NOVINKA'), 1, { step, reason: 'search_not_found', what: `Položka ${JSON.stringify(set.itemName('NOVINKA'))} ve výsledcích` });
      if (!(await found('NOVINKA').isDisabled())) throw fail(step, 'unsellable_offered', 'Položka bez daňové skupiny jde z hledání přidat');
      const reason = plain(await found('NOVINKA').getByTestId('pos-search-reason').textContent());
      if (reason.replace(/^·\s*/, '') === '') throw fail(step, 'no_reason', 'Neprodejná položka v hledání neříká důvod');
      await dialog.getByTestId('pos-search-close').click();
      await expectGone(dialog, { step, what: 'Hledání' });
      await expectRows(page, FIRST_AFTER_SEARCH, step);
      await expectTotal(page, '318,91 CZK', step);
    },
  },
  {
    // 5. Čtečka: položka bez tlačítka, táž podruhé, neznámý kód, kód během otevřeného dialogu.
    id: 'scanner',
    needs: ['search'],
    async run({ page }) {
      const step = 'scanner';
      if (set.hasButton(MAIN, 'VANOCKA')) throw fail(step, 'dataset_changed', 'Vánočka má na hlavní kase tlačítko — scénář čeká položku bez tlačítka');
      const code = set.ean('VANOCKA');

      await scan(page, code);
      await expectRows(page, [...FIRST_AFTER_SEARCH, ['VANOCKA', '1 ks × 59,00', '59,00']], step);
      await expectTotal(page, '377,91 CZK', step);
      await scan(page, code);
      await expectRows(page, FIRST_COMPLETE, step);
      await expectTotal(page, '436,91 CZK', step);

      // Neznámý kód otevře hledání s načteným textem a nic nepřidá.
      await scan(page, UNKNOWN_CODE);
      const search = tid(page, 'pos-search-dialog');
      await expectVisible(search, { step, reason: 'unknown_code', what: 'Hledání po neznámém kódu' });
      await until(() => search.locator('input').inputValue(), (value) => value === UNKNOWN_CODE, { step, reason: 'unknown_code', what: `Hledaný text: čekáno ${UNKNOWN_CODE}` });
      await expectVisible(search.getByTestId('pos-search-empty'), { step, reason: 'unknown_code', what: 'Prázdný výsledek hledání' });
      await search.getByTestId('pos-search-close').click();
      await expectGone(search, { step, what: 'Hledání' });
      await expectRows(page, FIRST_COMPLETE, step);

      // Kód načtený během otevřeného dotazu se neuplatní — ani jako položka, ani jako množství.
      await tap(page, MAIN, 'ROHLIK', step);
      const ask = tid(page, 'pos-ask-dialog');
      await expectVisible(ask, { step, reason: 'ask_dialog', what: 'Dotaz na množství' });
      await scan(page, code);
      await expectVisible(tid(page, 'global-toast'), { step, reason: 'scan_in_dialog', what: 'Oznámení, že se kód nepřidal' });
      await expectVisible(ask, { step, reason: 'scan_in_dialog', what: 'Dotaz na množství po načtení kódu' });
      await ask.getByTestId('pos-ask-cancel').click();
      await expectGone(ask, { step, what: 'Dotaz na množství' });
      await expectRows(page, FIRST_COMPLETE, step);
      await expectTotal(page, '436,91 CZK', step);
    },
  },
  {
    // 6. Obnovení stránky uprostřed prodeje: řádky zůstanou.
    id: 'reload',
    needs: ['scanner'],
    async run({ page }) {
      const step = 'reload';
      await waitSaved(page, step);
      await page.reload();
      await expectVisible(tid(page, 'pos-app'), { step, reason: 'pos_not_open', what: 'Obrazovka kasy po obnovení', timeout: 30_000 });
      await expectText(tid(page, 'pos-register-name'), set.register(MAIN).name, { step, what: 'Název kasy v záhlaví' });
      await expectRows(page, FIRST_COMPLETE, step);
      await expectTotal(page, '436,91 CZK', step);
    },
  },
  {
    // 7. Úhrada hotově s přijatou částkou: vráceno, číslo prodejky, účtenka, tisk Vždy jednou.
    id: 'cash',
    needs: ['reload'],
    async run({ page, state, prints }) {
      const step = 'cash';
      const before = prints.length;
      // Hotově se platí na koruny: 436,91 → 437,00.
      const paid = await payAndRead(page, step, { method: 'cash', due: '437,00 CZK', received: '500', change: '63,00 CZK', receivedText: '500,00 CZK' });
      state.sold({
        step: `${STEP_ID_PREFIX}${step}`,
        register: MAIN,
        method: 'cash',
        amount: 437,
        total: 436.91,
        ...paid,
        rows: [
          { item: 'KOLAC', quantity: 2, price: 20 },
          { item: 'ROHLIK', quantity: 5, price: 3 },
          { item: 'SYR', quantity: 0.35, price: 219 },
          { item: 'ZBOZI-R', quantity: 1, price: 125 },
          { item: 'SESIT', quantity: 1, price: 19.36 },
          { item: 'OBAL', quantity: 1, price: 3 },
          { item: 'DZUS', quantity: 1, price: 39.9 },
          { item: 'VANOCKA', quantity: 2, price: 59 },
        ],
      });

      // Kasa tiskne Vždy: dialog tisku právě jednou, list 80 mm, na něm účtenka.
      await expectPrints(prints, before + 1, step, 'Tisk po zaplacení');
      const printed = prints[before];
      if (String(printed.pageWidth) !== '80') throw fail(step, 'print_width', `Šířka tištěného listu: čekáno 80 mm, je ${printed.pageWidth}`);
      const wanted = [
        paid.number,
        // Položky s množstvím, cenou a částkou.
        ...FIRST_COMPLETE.flatMap(([code, detail, amount]) => [set.itemName(code), detail, amount]),
        // Rekapitulace DPH: snížená sazba 12 % z 249,65 (koláče, rohlíky, sýr, vánočky),
        // základní 21 % ze 184,26 (zboží různé, sešit, džus); vratný obal je mimo DPH.
        '222,90',
        '26,75',
        '249,65',
        '152,28',
        '31,98',
        '184,26',
        // Řádky dávají 436,91; hotově se platí na koruny.
        '0,09 CZK',
        '437,00 CZK',
      ];
      await expectReceipt(printed.text, wanted, step, 'Tištěná účtenka');
      const shown = await readShownReceipt(page, step, { open: tid(page, 'pos-result-receipt'), width: 80 });
      await expectReceipt(shown, wanted, step, 'Zobrazená účtenka');

      // Po obnovení stránky zůstává výsledek a účtenka se podruhé netiskne.
      await page.reload();
      const result = tid(page, 'pos-result');
      await expectVisible(result, { step, reason: 'result_lost', what: 'Výsledek úhrady po obnovení', timeout: 30_000 });
      await expectText(result.getByTestId('pos-result-number'), paid.number, { step, reason: 'result_lost', what: 'Číslo prodejky po obnovení' });
      await expectPrints(prints, before + 1, step, 'Tisk po obnovení stránky');

      await tid(page, 'pos-result-next').click();
      await expectVisible(tid(page, 'pos-rows-empty'), { step, reason: 'next_sale', what: 'Nový prodej' });
    },
  },
  {
    // 8. Úhrada kartou s potvrzením; zavřená úhrada nic nezaplatí.
    id: 'card',
    async run({ page, state, prints }) {
      const step = 'card';
      await fresh(page, MAIN, step);
      const before = prints.length;
      await tap(page, MAIN, 'KAVA', step);
      await tap(page, MAIN, 'MLEKO', step);
      const sale = [['KAVA', '1 ks × 45,00', '45,00'], ['MLEKO', '1 ks × 24,90', '24,90']];
      await expectRows(page, sale, step);
      await expectTotal(page, '69,90 CZK', step);

      // Hotově by to bylo na koruny, kartou na haléře; zavřená úhrada nic nezaplatí.
      await tid(page, 'pos-pay-cash').click();
      const dialog = tid(page, 'pos-pay-dialog');
      await expectVisible(dialog, { step, reason: 'pay_dialog', what: 'Obrazovka úhrady' });
      await expectText(dialog.getByTestId('pos-pay-amount'), '70,00 CZK', { step, reason: 'due_mismatch', what: 'K úhradě hotově' });
      await dialog.getByTestId('pos-pay-method-card').click();
      await expectText(dialog.getByTestId('pos-pay-amount'), '69,90 CZK', { step, reason: 'due_mismatch', what: 'K úhradě kartou' });
      await expectVisible(dialog.getByTestId('pos-pay-card-reminder'), { step, reason: 'card_reminder', what: 'Připomenutí platby na terminálu' });
      await dialog.getByTestId('pos-pay-back').click();
      await expectGone(dialog, { step, what: 'Obrazovka úhrady' });
      await expectCount(tid(page, 'pos-result'), 0, { step, reason: 'paid_on_close', what: 'Výsledek úhrady po zavření' });
      await expectRows(page, sale, step);

      const paid = await payAndRead(page, step, {
        method: 'card',
        due: '69,90 CZK',
        inDialog: (shown) => expectVisible(tid(shown, 'pos-pay-card-reminder'), { step, reason: 'card_reminder', what: 'Připomenutí platby na terminálu' }),
      });
      state.sold({
        step: `${STEP_ID_PREFIX}${step}`,
        register: MAIN,
        method: 'card',
        amount: 69.9,
        total: 69.9,
        ...paid,
        rows: [{ item: 'KAVA', quantity: 1, price: 45 }, { item: 'MLEKO', quantity: 1, price: 24.9 }],
      });
      await expectPrints(prints, before + 1, step, 'Tisk po zaplacení kartou');
      await tid(page, 'pos-result-next').click();
      await expectVisible(tid(page, 'pos-rows-empty'), { step, reason: 'next_sale', what: 'Nový prodej' });
    },
  },
  {
    // 9. Výpadek odpovědi (U23): úhrada na serveru proběhne, odpověď se zahodí
    //    a obrazovka ji zopakuje — musí vzniknout právě jedna prodejka.
    id: 'lost-response',
    async run({ page, state, prints }) {
      const step = 'lost-response';
      await fresh(page, MAIN, step);
      const before = prints.length;
      await tap(page, MAIN, 'CAJ', step);
      await tap(page, MAIN, 'MINERALKA', step);
      await expectRows(page, [['CAJ', '1 ks × 35,00', '35,00'], ['MINERALKA', '1 ks × 19,00', '19,00']], step);
      await expectTotal(page, '54,00 CZK', step);
      await waitSaved(page, step);

      let requests = 0;
      let dropped = 0;
      const handler = async (route) => {
        requests += 1;
        if (requests > 1) {
          await route.continue();
          return;
        }
        // Server úhradu provede, odpověď se k obrazovce nedostane.
        await route.fetch();
        dropped += 1;
        await route.abort('connectionreset');
      };
      await page.route(PAY_URL, handler);
      let paid;
      try {
        paid = await payAndRead(page, step, { method: 'cash', due: '54,00 CZK', note: 10000, change: '46,00 CZK', receivedText: '100,00 CZK', timeout: 45_000 });
      } finally {
        await page.unroute(PAY_URL, handler);
      }
      if (dropped !== 1 || requests < 2) {
        throw fail(step, 'not_retried', `Úhrada se po ztracené odpovědi neopakovala: volání ${requests}, zahozených odpovědí ${dropped}`);
      }
      state.sold({
        step: `${STEP_ID_PREFIX}${step}`,
        register: MAIN,
        method: 'cash',
        amount: 54,
        total: 54,
        ...paid,
        payRequests: requests,
        rows: [{ item: 'CAJ', quantity: 1, price: 35 }, { item: 'MINERALKA', quantity: 1, price: 19 }],
      });
      await expectPrints(prints, before + 1, step, 'Tisk po opakované úhradě');
      await tid(page, 'pos-result-next').click();
      await expectVisible(tid(page, 'pos-rows-empty'), { step, reason: 'next_sale', what: 'Nový prodej' });
    },
  },
  {
    // 10. Zrušení prodeje.
    id: 'cancel',
    async run({ page, state }) {
      const step = 'cancel';
      await fresh(page, MAIN, step);
      await tap(page, MAIN, 'KOLAC', step);
      await tap(page, MAIN, 'KAVA', step);
      const sale = [['KOLAC', '1 ks × 18,00', '18,00'], ['KAVA', '1 ks × 45,00', '45,00']];
      await expectRows(page, sale, step);
      await expectTotal(page, '63,00 CZK', step);
      await waitSaved(page, step);

      // Ponechat: prodej zůstává.
      await tid(page, 'pos-cancel-sale').click();
      const dialog = tid(page, 'pos-cancel-dialog');
      await expectVisible(dialog, { step, reason: 'cancel_dialog', what: 'Dotaz na zrušení prodeje' });
      await dialog.getByTestId('confirm-cancel').click();
      await expectGone(dialog, { step, what: 'Dotaz na zrušení prodeje' });
      await expectRows(page, sale, step);

      await cancelSale(page, step);
      state.cancelled += 1;
      await expectTotal(page, '0,00 CZK', step);
      // Zrušený prodej se po obnovení stránky nevrátí.
      await page.reload();
      await expectVisible(tid(page, 'pos-app'), { step, reason: 'pos_not_open', what: 'Obrazovka kasy po obnovení', timeout: 30_000 });
      await expectVisible(tid(page, 'pos-rows-empty'), { step, reason: 'cancel_failed', what: 'Prázdný prodej po obnovení' });
    },
  },
  {
    // 11. Dnešní prodeje: pořadí, částky, zobrazení účtenky.
    id: 'today',
    async run({ page, state }) {
      const step = 'today';
      await fresh(page, MAIN, step);
      const sold = state.salesOf(MAIN);
      if (sold.length === 0) throw fail(step, 'nothing_sold', 'Scénář na hlavní kase nic neprodal — není co porovnat');
      // Částky dnešních prodejů v pořadí od nejnovějšího — ručně k prodejům scénáře.
      const amounts = { 'pos:cash': '437,00 CZK', 'pos:card': '69,90 CZK', 'pos:lost-response': '54,00 CZK' };

      await tid(page, 'pos-today-open-list').click();
      const dialog = tid(page, 'pos-today-dialog');
      await expectVisible(dialog, { step, reason: 'today_dialog', what: 'Dnešní prodeje' });
      const wanted = sold.map((sale) => [sale.number, amounts[sale.step], sale.method, 'ok']);
      const read = () =>
        dialog.getByTestId('pos-today-sale').evaluateAll((nodes) =>
          nodes.map((node) => [
            node.querySelector('[data-testid="pos-today-number"]')?.textContent ?? '',
            node.querySelector('[data-testid="pos-today-amount"]')?.textContent ?? '',
            node.getAttribute('data-method'),
            node.getAttribute('data-receipt'),
          ]),
        );
      // Prodeje scénáře jsou nejnovější; pod nimi smějí být dřívější prodeje dne (běh bez přeseedování).
      const newest = async () => (await read()).slice(0, wanted.length).map(([number, amount, method, receipt]) => [plain(number), plain(amount), method, receipt]);
      await until(newest, (seen) => JSON.stringify(seen) === JSON.stringify(wanted), {
        step,
        reason: 'today_mismatch',
        what: `Dnešní prodeje od nejnovějšího: čekáno ${JSON.stringify(wanted)}`,
      });

      // Účtenka nejstaršího prodeje seznamu nese jeho položky.
      const last = sold[sold.length - 1];
      const shown = await readShownReceipt(page, step, { open: dialog.getByTestId('pos-today-sale').nth(sold.length - 1).getByTestId('pos-today-receipt'), width: 80 });
      await expectReceipt(shown, [last.number, ...last.rows.map((row) => set.itemName(row.item))], step, 'Účtenka z dnešních prodejů');
      await dialog.getByTestId('pos-today-close').click();
      await expectGone(dialog, { step, what: 'Dnešní prodeje' });
    },
  },
  {
    // Stánek: jen hotově, bez hledání a změny ceny, účtenka 58 mm, tisk jen na požádání.
    id: 'stand',
    async run({ page, state, prints }) {
      const step = 'stand';
      await fresh(page, STAND, step);
      const before = prints.length;
      await expectCount(tid(page, 'pos-search-open'), 0, { step, reason: 'search_offered', what: 'Tlačítko hledání na stánku' });
      await expectCount(tid(page, 'pos-pay-card'), 0, { step, reason: 'card_offered', what: 'Tlačítko úhrady kartou na stánku' });
      const groups = (await page.locator('[data-testid^="pos-group-"]').allTextContents()).map(plain);
      if (JSON.stringify(groups) !== JSON.stringify(set.groupNames(STAND))) {
        throw fail(step, 'groups_mismatch', `Skupiny tlačítek: čekáno ${JSON.stringify(set.groupNames(STAND))}, je ${JSON.stringify(groups)}`);
      }

      await tap(page, STAND, 'KOLAC', step);
      await tap(page, STAND, 'HOUSKA', step);
      await tap(page, STAND, 'KAVA', step);
      const sale = [['KOLAC', '1 ks × 18,00', '18,00'], ['HOUSKA', '1 ks × 4,00', '4,00'], ['KAVA', '1 ks × 45,00', '45,00']];
      await expectRows(page, sale, step, STAND);
      await expectTotal(page, '67,00 CZK', step);

      // Úprava řádku bez přepínače na cenu.
      await rowOf(page, 'KAVA', STAND).getByTestId('pos-row-edit').click();
      const dialog = tid(page, 'pos-row-dialog');
      await expectVisible(dialog, { step, reason: 'row_dialog', what: 'Úprava řádku' });
      await expectCount(dialog.getByTestId('pos-row-field'), 0, { step, reason: 'price_change_offered', what: 'Změna ceny na stánku' });
      await dialog.getByTestId('pos-row-cancel').click();
      await expectGone(dialog, { step, what: 'Úprava řádku' });

      // Kasa bez hledání čtečku neposlouchá.
      await scan(page, set.ean('MLEKO'));
      await new Promise((resolve) => setTimeout(resolve, 1000));
      await expectCount(tid(page, 'pos-search-dialog'), 0, { step, reason: 'scan_on_stand', what: 'Hledání po načtení kódu na stánku' });
      await expectRows(page, sale, step, STAND);

      const paid = await payAndRead(page, step, { method: 'cash', due: '67,00 CZK', received: '100', change: '33,00 CZK', receivedText: '100,00 CZK' });
      state.sold({
        step: `${STEP_ID_PREFIX}${step}`,
        register: STAND,
        method: 'cash',
        amount: 67,
        total: 67,
        ...paid,
        rows: [{ item: 'KOLAC', quantity: 1, price: 18 }, { item: 'HOUSKA', quantity: 1, price: 4 }, { item: 'KAVA', quantity: 1, price: 45 }],
      });

      // Tisk jen na požádání: sám nic, tlačítkem jednou, list 58 mm.
      await expectPrints(prints, before, step, 'Tisk po zaplacení na stánku');
      await tid(page, 'pos-result-print').click();
      await expectPrints(prints, before + 1, step, 'Tisk na požádání');
      const printed = prints[before];
      if (String(printed.pageWidth) !== '58') throw fail(step, 'print_width', `Šířka tištěného listu: čekáno 58 mm, je ${printed.pageWidth}`);
      const wanted = [paid.number, ...sale.flatMap(([code, detail, amount]) => [set.itemName(code), detail, amount]), '67,00 CZK'];
      await expectReceipt(printed.text, wanted, step, 'Tištěná účtenka');
      const shown = await readShownReceipt(page, step, { open: tid(page, 'pos-result-receipt'), width: 58 });
      await expectReceipt(shown, wanted, step, 'Zobrazená účtenka');
      await tid(page, 'pos-result-next').click();
      await expectVisible(tid(page, 'pos-rows-empty'), { step, reason: 'next_sale', what: 'Nový prodej' });
    },
  },
  {
    // Tablet: prodej dvou položek a úhrada kartou, nic není mimo obrazovku.
    id: 'tablet',
    async run(run) {
      await smallScreenSale(run, {
        step: 'tablet',
        viewport: TABLET,
        items: ['BAGETA-S', 'LIMONADA'],
        rows: [['BAGETA-S', '1 ks × 69,00', '69,00'], ['LIMONADA', '1 ks × 25,00', '25,00']],
        total: '94,00 CZK',
        pay: { method: 'card', due: '94,00 CZK' },
        sold: { method: 'card', amount: 94, total: 94, rows: [{ item: 'BAGETA-S', quantity: 1, price: 69 }, { item: 'LIMONADA', quantity: 1, price: 25 }] },
      });
    },
  },
  {
    // Telefon: prodej dvou položek a úhrada hotově na koruny, nic není mimo obrazovku.
    id: 'phone',
    async run(run) {
      await smallScreenSale(run, {
        step: 'phone',
        viewport: PHONE,
        layout: 'stacked',
        items: ['PECEN', 'MASLO'],
        rows: [['PECEN', '1 ks × 32,00', '32,00'], ['MASLO', '1 ks × 54,90', '54,90']],
        total: '86,90 CZK',
        pay: { method: 'cash', due: '87,00 CZK', received: '100', change: '13,00 CZK', receivedText: '100,00 CZK' },
        sold: { method: 'cash', amount: 87, total: 86.9, rows: [{ item: 'PECEN', quantity: 1, price: 32 }, { item: 'MASLO', quantity: 1, price: 54.9 }] },
      });
    },
  },
  {
    // Každá úhrada dala právě jednu prodejku: čísla prodejek scénáře jdou na
    // každé kase za sebou. Mezera je prodejka, o které obrazovka neví (U23).
    id: 'numbers',
    async run({ state }) {
      const step = 'numbers';
      if (state.sales.length === 0) throw fail(step, 'nothing_sold', 'Scénář nic neprodal — není co porovnat');
      for (const register of [MAIN, STAND]) {
        const numbers = state.salesOf(register).map((sale) => sale.number).reverse();
        const gaps = numberGaps(numbers);
        if (gaps.length > 0) {
          throw fail(step, 'receipt_number_gap', `Čísla prodejek kasy ${register} nejdou za sebou: ${JSON.stringify(numbers)} — mezi prodeji scénáře vznikla prodejka navíc`);
        }
      }
    },
  },
];

/** Zkrácený prodej na menší obrazovce (U24) — na hlavní kase, okno se po kroku vrátí. */
async function smallScreenSale({ page, state, prints }, { step, viewport, layout = null, items, rows: wantedRows, total, pay, sold }) {
  await page.setViewportSize(viewport);
  try {
    await openPos(page, step);
    await fresh(page, MAIN, step);
    if (layout !== null) {
      const seen = await tid(page, 'pos-app').getAttribute('data-layout');
      if (seen !== layout) throw fail(step, 'layout_mismatch', `Rozložení obrazovky: čekáno ${layout}, je ${seen}`);
    }
    const before = prints.length;
    await expectOnScreen(page, ['pos-register-name', 'pos-today-open-list', 'pos-total-amount', 'pos-cancel-sale', 'pos-pay-cash', 'pos-pay-card', 'pos-tiles'], step);
    for (const code of items) {
      const button = await tile(page, MAIN, code, step);
      await button.scrollIntoViewIfNeeded();
      if (!insideViewport(await button.boundingBox(), viewport)) throw fail(step, 'off_screen', `Tlačítko ${code} nejde dostat celé do okna`);
      await button.click();
    }
    await expectRows(page, wantedRows, step);
    await expectTotal(page, total, step);
    await expectOnScreen(page, ['pos-total-amount', 'pos-cancel-sale', 'pos-pay-cash', 'pos-pay-card'], step);

    const paid = await payAndRead(page, step, {
      ...pay,
      inDialog: (shown) => expectOnScreen(shown, ['pos-pay-amount', 'pos-pay-confirm', ...(pay.method === 'cash' ? ['pos-pay-pad', 'pos-pay-change'] : [])], step),
    });
    state.sold({ step: `${STEP_ID_PREFIX}${step}`, register: MAIN, ...sold, ...paid });
    await expectPrints(prints, before + 1, step, 'Tisk po zaplacení');
    await expectOnScreen(page, ['pos-result-amount', 'pos-result-number', 'pos-result-receipt', 'pos-result-next'], step);
    await tid(page, 'pos-result-next').click();
    await expectVisible(tid(page, 'pos-rows-empty'), { step, reason: 'next_sale', what: 'Nový prodej' });
  } finally {
    await page.setViewportSize(DESKTOP);
  }
}

// --- běh -------------------------------------------------------------------

function attachCollector(page, state) {
  page.on('dialog', (dialog) => {
    state.dialog(dialog.type(), dialog.message());
    // Dotaz prohlížeče při opuštění stránky nesmí průchod zastavit.
    (dialog.type() === 'beforeunload' ? dialog.accept() : dialog.dismiss()).catch(() => {});
  });
  page.on('pageerror', (error) => state.browserError('pageerror', error?.message ?? String(error)));
  page.on('console', (msg) => {
    // „Failed to load resource…“ je ozvěna odpovědi (eviduje ji posluchač
    // `response`) nebo odpovědi, kterou krok výpadku zahodil sám.
    if (msg.type() === 'error' && !/^Failed to load resource/.test(msg.text())) state.browserError('console', msg.text());
  });
  page.on('response', (response) => {
    if (response.status() >= 400) state.apiResponse(response.status(), response.request().method(), response.url());
  });
}

/**
 * Tisk se zachytává (U21): `print()` každého dokumentu — i skrytého rámu
 * s účtenkou — jen ohlásí, co by se tisklo, a hned skončí jako zavřený dialog.
 */
async function capturePrints(context, prints) {
  await context.exposeBinding('__shpdE2ePrint', (_source, payload) => {
    prints.push(payload);
  });
  await context.addInitScript(() => {
    window.print = function print() {
      const frame = window.frameElement;
      const payload = {
        inFrame: window !== window.top,
        title: document.title,
        pageWidth: frame?.dataset?.pageWidth ?? null,
        pageHeight: frame?.dataset?.pageHeight ?? null,
        receiptWidth: document.querySelector('[data-testid="receipt"]')?.getAttribute('data-width') ?? null,
        text: document.body?.innerText ?? '',
      };
      const report = window.__shpdE2ePrint ?? window.top?.__shpdE2ePrint;
      report?.(payload);
      window.dispatchEvent(new Event('afterprint'));
    };
  });
}

/** Po selhaném kroku: zrušit odchytávání odpovědí, vrátit okno a prodej do výchozího stavu. */
async function recover(page) {
  try {
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await page.setViewportSize(DESKTOP);
    await openPos(page, 'recover');
    if (await tid(page, 'pos-app').count()) {
      if (await tid(page, 'pos-result').count()) await tid(page, 'pos-result-next').click();
      else if (await tid(page, 'pos-row').count()) await cancelSale(page, 'recover');
    }
  } catch {
    // další krok si výchozí stav vyžádá sám a selže s vlastním důvodem
  }
}

async function runStep(run, context, definition, failedIds) {
  const { page, state } = run;
  const id = `${STEP_ID_PREFIX}${definition.id}`;
  state.begin(id);
  state.write();

  const blocker = (definition.needs ?? []).find((needed) => failedIds.has(needed));
  if (blocker !== undefined) {
    failedIds.add(definition.id);
    state.fail(new CardFailure('skipped', `after_failed:${blocker}`, { message: `Krok navazuje na krok ${blocker}, který selhal.` }));
    state.write();
    return;
  }

  await context.tracing.startChunk({ title: id });
  let failure = null;
  try {
    await test.step(id, () => definition.run(run));
  } catch (error) {
    failure = CardFailure.from(error, definition.id);
  }
  if (failure === null) {
    await context.tracing.stopChunk();
    state.applied_(null);
    state.write();
    return;
  }
  // Jediná kopie trace je v traces/ — tu nabízí detail úlohy ke stažení.
  const file = traceFileName(id);
  await context.tracing.stopChunk({ path: path.join(tracesDir, file) });
  failedIds.add(definition.id);
  state.fail(failure, file);
  state.write();
  await recover(page);
}

test.describe.configure({ mode: 'serial' });

test('průchod kasy nad sadou Prodejna', async ({ page, context }, testInfo) => {
  fs.mkdirSync(tracesDir, { recursive: true });
  const state = new PosWalkthroughState({ expected: STEPS.length, outputDir: env.outputDir, progressFile: env.progressFile });
  const prints = [];
  attachCollector(page, state);
  await capturePrints(context, prints);
  state.write();

  await context.tracing.start({ screenshots: true, snapshots: true, sources: false });
  const failedIds = new Set();
  const run = { page, state, prints };
  for (const definition of STEPS) {
    await runStep(run, context, definition, failedIds);
  }

  state.finish(0);
  const walkthroughPath = state.write();
  await context.tracing.stop();
  await testInfo.attach('walkthrough.json', { path: walkthroughPath, contentType: 'application/json' });

  const summary = summarize(state);
  const problems = [
    ...state.failed.map((f) => `${f.cardId}: ${f.step}/${f.reason}${f.message ? ` — ${f.message}` : ''}`),
    ...state.browserErrors.map((e) => `${e.cardId ?? '-'}: ${e.type}: ${e.message}`),
    ...state.apiResponses.filter((r) => r.status >= 500).map((r) => `${r.cardId ?? '-'}: ${r.status} ${r.method} ${r.url}`),
  ];
  if (!summary.ok || problems.length > 0) {
    throw new Error(`Průchod kasy má nálezy (prošlo ${summary.applied} z ${summary.expected} kroků):\n${problems.join('\n')}`);
  }
});
