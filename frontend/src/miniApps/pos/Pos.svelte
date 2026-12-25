<script>
  // Miniaplikace Kasa (#222 D1, D4, D6, D7) — prodejní obrazovka maloobchodní
  // kasy: výběr kasy, tlačítka po skupinách, řádky rozpracovaného prodeje
  // a celkem. Obrazovka reaguje hned a prodej se průběžně ukládá na server
  // (U14); logika bez DOM je v sousedních modulech (saleRows.js, saleSync.js,
  // registerChoice.js, money.js) a tahle komponenta ji jen spojuje se
  // serverem, paměťí prohlížeče a dialogy.
  //
  // Hledání a čtečka (D9, U25, U26) jsou jedno: čtečka přes most
  // (`shipard:scan`) i v režimu klávesnice vede do `scan()`, hledání obsluhy
  // do téže operace `search`. Kasa s vypnutým hledáním nemá ani jedno.
  //
  // Úhrada (U29–U35, payment.js): platí se jen uložený prodej, částku dává
  // server. Dokud není znám výsledek, je obrazovka zamčená — prodej nejde
  // změnit, zrušit ani opustit a čtečka i dlaždice mlčí. Zaplacený prodej
  // ukáže výsledek místo řádků (U39); další položka začne nový prodej.
  //
  // Co komponenta drží:
  //   offer   nabídka kas z operace `registers`
  //   screen  otevřená kasa z operace `open` (nastavení kasy, skupiny, měna)
  //   sale    stav prodeje (saleSync.js) — jediné místo, kde se mění, jsou
  //           `change()`, smyčka ukládání, převzetí stavu ze serveru a výsledek úhrady
  //   pay     stav úhrady (payment.js), `null` = neplatí se
  //
  // Obnova (tlačítka i prodej) běží při návratu do okna a jednou za 5 minut;
  // rozepsané řádky ani otevřený dialog nepřepíše (`adoptOpened`).
  import { onDestroy, tick, untrack } from 'svelte';
  import Button from '../../components/ui/Button.svelte';
  import ConfirmDialog from '../../components/ui/ConfirmDialog.svelte';
  import Notice from '../../components/ui/Notice.svelte';
  import PrintJobErrorDialog from '../../components/native/PrintJobErrorDialog.svelte';
  import { printReceiptInBrowser } from '../../components/receipt/printReceipt.js';
  import { DATA_SOURCE_ID } from '../../api/config.js';
  import { fetchReceipt } from '../../api/prints.js';
  import { pageCanPrintPos, submitPrintJob } from '../../api/printJobs.js';
  import { t } from '../../i18n/index.js';
  import { iconList, iconPreview, iconPrint, iconSearch } from '../../icons.js';
  import { isNativeAvailable, nativeInfo } from '../../native/bridge.js';
  import { randomUuid } from '../../native/bytes.js';
  import { printJobErrorKey, printJobSuccessKey } from '../../native/printJobs.js';
  import { onScan } from '../../native/scanRouter.js';
  import { openRecord } from '../route.js';
  import { authStore } from '../../stores/auth.svelte.js';
  import { nativeStore } from '../../stores/native.svelte.js';
  import { noticeStore } from '../../stores/notice.svelte.js';
  import { statusItemsStore } from '../../stores/statusItems.svelte.js';
  import { receiptFromResponse } from '../../utils/receiptRows.js';
  import PosAskDialog from './PosAskDialog.svelte';
  import {
    AFTER_PAY_KEY,
    PRINT_PATH_BROWSER,
    PRINT_PATH_NONE,
    RECEIPT_PRINT_ID,
    afterPayPlan,
    createAfterPayMarks,
    drawerRequest,
    receiptPrintPath,
    receiptPrintRequest,
  } from './afterPay.js';
  import PosPayment from './PosPayment.svelte';
  import PosReceiptDialog from './PosReceiptDialog.svelte';
  import PosRegisterChoice from './PosRegisterChoice.svelte';
  import PosResult from './PosResult.svelte';
  import PosRowDialog from './PosRowDialog.svelte';
  import PosRows from './PosRows.svelte';
  import PosSearchDialog from './PosSearchDialog.svelte';
  import PosTiles from './PosTiles.svelte';
  import PosTodaySales from './PosTodaySales.svelte';
  import PosTotal from './PosTotal.svelte';
  import { itemAsButton, scanGate, scanOutcome, searchText } from './itemSearch.js';
  import {
    beginPay,
    canConfirm,
    chosen,
    createPayRun,
    defaultMethod,
    isLocked,
    isPayable,
    openPayment,
    paymentMethods,
    receivedMinor,
    refusedRowIndexes,
    withMethod,
    withReceived,
  } from './payment.js';
  import {
    canSwitchRegister,
    chooseRegister,
    deviceIdFromBridge,
    deviceNotes,
    posStorageKey,
    readRememberedRegister,
    readRememberedSale,
    saleUuidFor,
    writeRememberedRegister,
    writeRememberedSale,
  } from './registerChoice.js';
  import {
    MAX_ROWS,
    addEntry,
    buttonAsks,
    editRow,
    entryFromButton,
    mayChangePrice,
    removeRow,
    stepRow,
    totalMinor,
  } from './saleRows.js';
  import {
    NOTICE_MISSING,
    adoptOpened,
    adoptPayConflict,
    createSaveLoop,
    dismissNotice,
    doneSale,
    isDirty,
    isDone,
    leavesRegister,
    needsServerCancel,
    newSale,
    rejectedRowIndexes,
    retrySave,
    saveStatus,
    withRows,
  } from './saleSync.js';
  import { hasTwoColumns } from './screenLayout.js';
  import { RECEIPTS_VIEWER } from './todaySales.js';
  import { createWedgeDetector, isTextEntry } from './wedgeScanner.js';

  let { app, api } = $props();

  /** Obnova při návratu do okna nejdřív po této době od poslední. */
  const FOCUS_REFRESH_MIN_MS = 10_000;
  const REFRESH_INTERVAL_MS = 5 * 60_000;
  /** Položka stavového řádku, kterou jádro hlásí zdroj dat jen ke čtení. */
  const READ_ONLY_STATUS_ID = 'core.readOnly';

  // 'loading' | 'failed' | 'none' | 'choose' | 'sale'
  let phase = $state('loading');
  let offer = $state.raw({ registers: [], fixed: null });
  let locked = $state(false);
  let screen = $state.raw(null);
  let sale = $state.raw(null);
  let groupId = $state(null);

  // Přihlášení vypršelo a na obrazovce jsou neuložené řádky — rozhodne obsluha.
  let sessionExpired = $state(false);

  // Řádek, který má být vidět (naposledy přidaný nebo změněný).
  let focusKey = $state(null);
  let focusSeq = $state(0);

  // Dialogy.
  let ask = $state.raw(null); // {button, kind}
  let editKey = $state(null);
  let confirmCancel = $state(false);
  let cancelling = $state(false);
  let searchOpen = $state(false);
  let searchInitial = $state('');
  let searchDialog = $state(null);
  // Čtečka psala do číselné klávesnice dialogu — dialog začne znovu.
  let dialogSeq = $state(0);

  // Úhrada: stav obrazovky úhrady a důvody, proč prodejka nevznikla (U37, U38).
  let pay = $state.raw(null);
  let payRefusal = $state.raw(null); // {details}
  // Přijatá hotovost právě placeného prodeje — zná ji jen tohle okno (D10).
  let payReceived = null;

  // Po zaplacení (U40, U41, U47, U48): účtenka jde tiskovou úlohou přes most
  // nativní aplikace, v obyčejném prohlížeči dialogem tisku; zásuvka jen přes
  // most. Co se má stát samo, stane se jednou za prodej (afterPay.js).
  const afterPayMarks = createAfterPayMarks(browserStorage(), posStorageKey(AFTER_PAY_KEY, DATA_SOURCE_ID));
  // Prodej, jehož úhradu dokončilo tohle okno — pro prohlížeč bez paměti.
  let ownPaidUuid = null;
  let printing = $state(false);
  let printFailure = $state(null);
  // Dialog Dnešní prodeje (U42).
  let todayOpen = $state(false);
  // Zobrazená účtenka (U46): {docId, number} — z výsledku úhrady i z dnešních prodejů.
  let shownReceipt = $state.raw(null);

  // Obnova tlačítek a prodeje: běží nejvýš jedna, čas poslední hlídá návrat do okna.
  let refreshing = false;
  let lastRefresh = 0;

  // --- server -------------------------------------------------------------

  /** Vypršelé přihlášení: bez neuložených řádků rovnou na přihlášení. */
  function expired() {
    if (sale !== null && isDirty(sale)) {
      sessionExpired = true;
    } else {
      authStore.clearAuth();
    }
  }

  async function read(operation, params) {
    const response = await api.read(operation, params);
    if (response === null) expired();
    return response;
  }

  async function write(operation, body) {
    const response = await api.write(operation, body);
    if (response === null) expired();
    return response;
  }

  const loop = createSaveLoop({
    write,
    getState: () => sale,
    setState: (next) => {
      sale = next;
    },
    newUuid: randomUuid,
  });
  onDestroy(() => loop.stop());

  // --- úhrada (U29–U35) -----------------------------------------------------

  const payRun = createPayRun({
    send: (body) => api.write('pay', body),
    check: () => api.read('open', { register: pay.request.register, sale: pay.request.sale }),
    getPay: () => pay,
    setPay: (next) => {
      pay = next;
    },
    onOutcome: settlePay,
  });
  onDestroy(() => payRun.stop());

  /** K úhradě: způsob vybere tlačítko kasy, jinak obrazovka úhrady (U29). */
  function startPay(method = null) {
    if (!payable || pay !== null) return;
    const wanted = method ?? defaultMethod(methods);
    if (wanted === null) return;
    payRefusal = null;
    sale = dismissNotice(sale);
    pay = openPayment(wanted);
    // Neuložený prodej se nejdřív uloží (U30).
    loop.poke();
  }

  function closePay() {
    if (pay !== null && !isLocked(pay)) pay = null;
  }

  function confirmPay() {
    if (!canConfirm(pay, sale, methods)) return;
    // Přijato zná jen tohle okno — výsledek ho ukáže, na server nejde (D10).
    payReceived = receivedMinor(pay);
    pay = beginPay(pay, sale, chosen(pay, methods).minor).pay;
    // Značka před odesláním: po obnovení stránky se pozná, že platilo tohle okno.
    afterPayMarks.started(sale.uuid);
    payRun.start();
  }

  function browserStorage() {
    try {
      return window.localStorage;
    } catch {
      return null;
    }
  }

  /**
   * Vytisknout účtenku prodejky — tlačítkem i sama u tisku Vždy (U40, U48).
   * Cestu určuje stránka (U47): tisková úloha, nebo dialog prohlížeče.
   *
   * @param {number} docId
   * @param {{number?: string|null, receipt?: object|null}} [known]
   *        číslo prodejky (název tištěného dokumentu) a už načtená účtenka
   */
  async function printReceipt(docId, { number = null, receipt = null } = {}) {
    if (printing || !(docId > 0) || printPath === PRINT_PATH_NONE) return;
    // Tlačítko tisku je po dobu tisku zablokované a fokus mu tím uteče.
    const pressed = document.activeElement;
    printing = true;
    try {
      if (printPath === PRINT_PATH_BROWSER) {
        await printInBrowser(docId, number, receipt);
        printing = false;
        await tick();
        if (document.activeElement === document.body && pressed instanceof HTMLElement && pressed.isConnected) {
          pressed.focus({ preventScroll: true });
        }
        return;
      }
      const result = await submitPrintJob(receiptPrintRequest(docId));
      if (result.ok) {
        noticeStore.show(t(printJobSuccessKey('print')), { level: 'success' });
      } else {
        printFailure = result;
      }
    } finally {
      printing = false;
    }
  }

  /**
   * Dialog tisku prohlížeče. Účtenka, která se nenačte, je jen upozornění —
   * prodej je zaplacený a tlačítko tisku zůstává. Jak tisk dopadl, prohlížeč
   * neřekne, takže po zavření dialogu kasa nic netvrdí (U50).
   */
  async function printInBrowser(docId, number, loaded) {
    let receipt = loaded;
    if (receipt === null) {
      let envelope;
      try {
        envelope = await fetchReceipt(RECEIPT_PRINT_ID, docId);
      } catch {
        envelope = { success: false };
      }
      const answer = receiptFromResponse(envelope);
      if (answer.status === 'expired') {
        authStore.clearAuth();
        return;
      }
      if (answer.status !== 'ready') {
        noticeStore.show(t(answer.status === 'unavailable' ? 'posApp.receipt.unavailable' : 'posApp.receipt.failed'), { level: 'warning' });
        return;
      }
      receipt = answer.receipt;
    }
    const opened = await printReceiptInBrowser({ receipt, width: screen?.register.receiptWidth, title: number });
    if (!opened.ok) noticeStore.show(t('posApp.receipt.printFailed'), { level: 'warning' });
  }

  /** Zásuvka: neúspěch je jen upozornění, prodej tím netrpí (U41). */
  async function openDrawer() {
    const result = await submitPrintJob(drawerRequest());
    if (!result.ok) noticeStore.show(t('posApp.drawer.failed', { reason: t(printJobErrorKey(result)) }), { level: 'warning' });
  }

  /** Co se po zaplacení stane samo — jednou za prodej a jen v okně, které platilo. */
  async function runAfterPay(uuid, result) {
    const plan = afterPayPlan({ register: screen?.register ?? null, result, printPath });
    if (plan.print === null && !plan.drawer) return;
    if (!afterPayMarks.claim(uuid, { own: ownPaidUuid === uuid })) return;
    // Zásuvka první: obsluha vrací hotovost, zatímco se tiskne.
    if (plan.drawer) await openDrawer();
    if (plan.print !== null) await printReceipt(result.docId, { number: result.docNumber ?? null });
  }

  /** Úhrada má výsledek (payment.js `createPayRun`). */
  function settlePay(outcome) {
    switch (outcome.kind) {
      case 'paid':
        ownPaidUuid = sale.uuid;
        sale = doneSale(sale, outcome.paid, payReceived);
        focusKey = null;
        break;
      case 'conflict':
        sale = adoptPayConflict(sale, outcome.sale);
        break;
      case 'missing':
        sale = { ...newSale(randomUuid(), sale.register), notice: NOTICE_MISSING };
        break;
      case 'refused':
        payRefusal = { details: outcome.details ?? [] };
        break;
      case 'expired':
        // Výsledek zjistí obrazovka po novém přihlášení operací `open`.
        authStore.clearAuth();
        break;
      default:
        // `failed`: obrazovka úhrady zůstává otevřená a řekne proč.
        break;
    }
  }

  /** Nový prodej po zaplaceném (U39). */
  function nextSale() {
    if (sale === null || !isDone(sale)) return;
    sale = newSale(randomUuid(), sale.register);
    focusKey = null;
  }

  // --- výběr a otevření kasy (U24) ----------------------------------------

  /**
   * Načte nabídku kas a otevře tu, která vychází z pořadí výběru.
   *
   * @param {{skip?: number|null, forceChoice?: boolean}} [options]
   *   skip = kasa, kterou server právě odmítl otevřít; forceChoice = obsluha
   *   chce vybrat jinou kasu
   */
  async function start({ skip = null, forceChoice = false } = {}) {
    phase = 'loading';
    // Zařízení z mostu je nápověda pro server (U22–U24): kasa zařízení je
    // pevná, pokladna zařízení nabídku zúží. Bez mostu se nic neposílá.
    const deviceId = await deviceIdFromBridge(isNativeAvailable() ? nativeInfo : null);
    const response = await read('registers', deviceId === null ? undefined : { deviceId });
    if (response === null) return;
    if (!response.success) {
      phase = 'failed';
      return;
    }
    offer = response.data;
    const choice = chooseRegister(offer, forceChoice ? null : readRememberedRegister(DATA_SOURCE_ID));
    if (choice.kind === 'open' && deviceNotes(offer).registerUnavailable) {
      // Kasa se otevře bez obrazovky výběru — že nastavení zařízení
      // neplatí, se obsluha dozví tady.
      noticeStore.show(t('posApp.device.registerUnavailable'), { level: 'warning' });
    }
    if (choice.kind !== 'open') {
      locked = false;
      phase = choice.kind;
      return;
    }
    if (choice.id === skip) {
      // Nabídka kasu nese, ale otevřít nejde — nezkoušet to dokola.
      phase = 'failed';
      return;
    }
    locked = choice.locked;
    await openRegister(choice.id);
  }

  async function openRegister(id) {
    phase = 'loading';
    const uuid = saleUuidFor(readRememberedSale(DATA_SOURCE_ID), id, randomUuid);
    const response = await read('open', { register: id, sale: uuid });
    if (response === null) return;
    if (!response.success) {
      if (response.error?.code === 'MINI_APP_INVALID') {
        // Kasa přestala být k prodeji (archiv, koš): zapomenout a vybrat znovu.
        writeRememberedRegister(DATA_SOURCE_ID, null);
        await start({ skip: id });
        return;
      }
      phase = 'failed';
      return;
    }
    screen = response.data;
    sale = adoptOpened(newSale(uuid, id), response.data.sale, randomUuid);
    groupId = screen.groups[0]?.id ?? null;
    sessionExpired = false;
    writeRememberedRegister(DATA_SOURCE_ID, id);
    lastRefresh = Date.now();
    phase = 'sale';
  }

  start();

  // Prodej patří prohlížeči, který ho založil (U17): pamatuje si jeho UUID.
  let saleRef = $derived(sale === null ? null : `${sale.register}:${sale.uuid}`);
  $effect(() => {
    if (saleRef === null) return;
    writeRememberedSale(DATA_SOURCE_ID, { register: sale.register, uuid: sale.uuid });
  });

  // --- obnova tlačítek a prodeje -------------------------------------------

  async function refresh() {
    // Zamčená úhrada si výsledek zjišťuje sama — obnova by jí měnila prodej pod rukama.
    if (phase !== 'sale' || refreshing || sessionExpired || isLocked(pay)) return;
    refreshing = true;
    const { uuid, register } = sale;
    const response = await api.read('open', { register, sale: uuid });
    refreshing = false;
    lastRefresh = Date.now();
    if (response === null) {
      expired();
      return;
    }
    // Obsluha mezitím přešla jinam (jiná kasa, výběr) nebo odeslala úhradu.
    if (phase !== 'sale' || sale.register !== register || isLocked(pay)) return;
    if (!response.success) {
      // Kasa přestala být k prodeji a prodej je prázdný: zpět na výběr.
      // Řádky ani výsledek zaplaceného prodeje obnova neopouští (`leavesRegister`).
      if (leavesRegister(sale, response)) {
        writeRememberedRegister(DATA_SOURCE_ID, null);
        start({ skip: register });
      }
      return;
    }
    screen = response.data;
    if (!screen.groups.some((group) => group.id === groupId)) {
      groupId = screen.groups[0]?.id ?? null;
    }
    if (sale.uuid === uuid) {
      const next = adoptOpened(sale, response.data.sale, randomUuid);
      if (next !== sale) sale = next;
    }
  }

  $effect(() => {
    const onFocus = () => {
      if (Date.now() - lastRefresh >= FOCUS_REFRESH_MIN_MS) refresh();
    };
    const onVisible = () => {
      if (document.visibilityState === 'visible') onFocus();
    };
    // Spojení je zpět: neuložený prodej ani úhrada nečekají na další pokus.
    const onOnline = () => {
      loop.poke();
      payRun.poke();
    };
    // Zavření stránky by neuložené řádky zahodilo — prohlížeč se zeptá.
    // Stejně tak během úhrady, dokud není znám výsledek.
    const onBeforeUnload = (event) => {
      if ((sale !== null && saveStatus(sale) === 'unsaved') || isLocked(pay)) event.preventDefault();
    };
    window.addEventListener('focus', onFocus);
    document.addEventListener('visibilitychange', onVisible);
    window.addEventListener('online', onOnline);
    window.addEventListener('beforeunload', onBeforeUnload);
    const interval = setInterval(() => {
      if (document.visibilityState === 'visible') refresh();
    }, REFRESH_INTERVAL_MS);
    return () => {
      window.removeEventListener('focus', onFocus);
      document.removeEventListener('visibilitychange', onVisible);
      window.removeEventListener('online', onOnline);
      window.removeEventListener('beforeunload', onBeforeUnload);
      clearInterval(interval);
    };
  });

  // --- řádky --------------------------------------------------------------

  /** Obsluha změnila řádky: obrazovka hned, uložení na pozadí. */
  function change(rows, key = null) {
    if (sale === null || rows === sale.rows || pay !== null) return;
    payRefusal = null;
    sale = withRows(dismissNotice(sale), rows);
    if (key !== null) {
      focusKey = key;
      focusSeq += 1;
    }
    loop.poke();
  }

  function add(entry) {
    if (pay !== null) return;
    // Po zaplaceném prodeji první položka rovnou začne nový (U39).
    if (isDone(sale)) nextSale();
    const result = addEntry(sale.rows, entry, randomUuid());
    if (result.key === null) {
      noticeStore.show(t('posApp.rows.full', { max: MAX_ROWS }), { level: 'warning' });
      return;
    }
    change(result.rows, result.key);
  }

  function pickButton(button) {
    const kind = buttonAsks(button);
    if (kind === null) {
      add(entryFromButton(button));
    } else {
      ask = { button, kind };
    }
  }

  function confirmAsk(value) {
    const { button, kind } = ask;
    ask = null;
    add(entryFromButton(button, kind === 'quantity' ? { quantity: value } : { price: value }));
  }

  function confirmEdit(values) {
    const key = editKey;
    editKey = null;
    change(editRow(sale.rows, key, values), key);
  }

  function removeEdited() {
    const key = editKey;
    editKey = null;
    change(removeRow(sale.rows, key));
  }

  // --- hledání a čtečka (U25, U26) ------------------------------------------

  const searchItems = (text) => read('search', { register: sale.register, q: text });
  const searchExact = (text) => read('search', { register: sale.register, q: text, exact: 1 });

  /** Položka z hledání nebo čtečky — stejnou cestou jako tlačítko kasy. */
  function addItem(item) {
    pickButton(itemAsButton(item));
  }

  function pickFound(item) {
    searchOpen = false;
    addItem(item);
  }

  function openSearch(text = '') {
    searchInitial = text;
    searchOpen = true;
  }

  function scanState() {
    return scanGate({
      searchEnabled,
      blocked: readOnly || sessionExpired,
      // Během úhrady čtečka nic nepřidá (U34).
      dialogOpen: ask !== null || editKey !== null || confirmCancel || pay !== null || todayOpen || shownReceipt !== null,
    });
  }

  /** Čtečka načetla kód — přes most i v režimu klávesnice. */
  async function scan(data) {
    const text = searchText(data);
    if (text === '') return;
    const gate = scanState();
    if (gate === 'off') return;
    if (gate !== 'ok') {
      noticeStore.show(t(`posApp.scan.${gate}`), { level: 'warning' });
      return;
    }
    if (searchOpen) {
      searchDialog?.submitText(text);
      return;
    }
    const register = sale.register;
    const response = await searchExact(text);
    if (response === null) return;
    // Obsluha mezitím přešla jinam nebo otevřela dialog: kód nic nepřidá.
    if (phase !== 'sale' || sale.register !== register || scanState() !== 'ok') return;
    if (searchOpen) {
      searchDialog?.submitText(text);
      return;
    }
    if (!response.success) {
      noticeStore.show(t('posApp.scan.failed', { code: text }), { level: 'warning' });
      return;
    }
    const outcome = scanOutcome(response.data);
    if (outcome.kind === 'add') {
      addItem(outcome.item);
    } else if (outcome.kind === 'unavailable') {
      noticeStore.show(t('posApp.scan.unavailable', { name: outcome.item.name, reason: outcome.item.reason ?? '' }), { level: 'warning' });
    } else {
      openSearch(text);
    }
  }

  // --- zrušení prodeje a přepnutí kasy --------------------------------------

  /** Počká, až smyčka nic neposílá, a vrátí stav prodeje. */
  async function settledSale() {
    do {
      await loop.settled();
    } while (sale.sending !== null);
    return sale;
  }

  /** Zrušit prodej (U21): na serveru se maže, jen když ho server zná. */
  async function cancelSale() {
    cancelling = true;
    const current = await settledSale();
    if (needsServerCancel(current)) {
      const response = await write('cancel', { sale: current.uuid, register: current.register });
      if (response?.success !== true) {
        cancelling = false;
        confirmCancel = false;
        noticeStore.show(t('posApp.cancel.failed'), { level: 'warning' });
        return;
      }
    }
    sale = newSale(randomUuid(), current.register);
    focusKey = null;
    cancelling = false;
    confirmCancel = false;
  }

  /** Jiná kasa — jen s prázdným prodejem (U24). */
  async function switchRegister() {
    if (!canSwitch) return;
    const current = await settledSale();
    if (current.rows.length > 0) return;
    if (needsServerCancel(current)) {
      // Prázdný prodej na serveru nenechávat; když to nevyjde, smaže ho úklid.
      await write('cancel', { sale: current.uuid, register: current.register });
    }
    sale = newSale(randomUuid(), current.register);
    await start({ forceChoice: true });
  }

  function retryReadOnly() {
    sale = retrySave(sale);
    loop.poke();
  }

  // --- odvozené hodnoty -----------------------------------------------------

  let rows = $derived(sale?.rows ?? []);
  let total = $derived(totalMinor(rows));
  let status = $derived(sale === null ? 'saved' : saveStatus(sale));
  let done = $derived(sale !== null && isDone(sale));
  // Tisknout smí jen registrované zařízení s mostem, který umí účtenky (U40).
  let posPrint = $derived(pageCanPrintPos({ available: nativeStore.available, info: nativeStore.info }));
  // Kudy stránka tiskne účtenku (U47): úlohou, dialogem prohlížeče, nebo vůbec.
  let printPath = $derived(receiptPrintPath({ bridge: nativeStore.available, posPrint }));
  let canPrint = $derived(printPath !== PRINT_PATH_NONE);
  // Řádky s důvodem: odmítnuté uložením, nebo ty, kvůli kterým nevznikla prodejka.
  let rejected = $derived.by(() => {
    if (sale === null) return new Set();
    return payRefusal === null ? rejectedRowIndexes(sale) : refusedRowIndexes(payRefusal.details);
  });
  let refusalMessages = $derived(
    payRefusal === null ? [] : [...new Set(payRefusal.details.map((detail) => String(detail?.message ?? '')).filter((message) => message !== ''))],
  );
  let methods = $derived(screen === null ? [] : paymentMethods(screen.register, sale !== null && !isDirty(sale) ? sale.payables : null));
  let rejectedMessages = $derived(
    status === 'rejected' ? [...new Set(sale.details.map((detail) => String(detail?.message ?? '')).filter((message) => message !== ''))] : [],
  );
  let editingRow = $derived(editKey === null ? null : (rows.find((row) => row.key === editKey) ?? null));
  let canSwitch = $derived(phase === 'sale' && sale !== null && canSwitchRegister(offer, locked, rows));
  let readOnly = $derived(status === 'readOnly' || statusItemsStore.items.some((item) => item.id === READ_ONLY_STATUS_ID));
  let groups = $derived(screen?.groups ?? []);
  let searchEnabled = $derived(phase === 'sale' && screen?.register.allowItemSearch === true);
  // K úhradě jde prodej s řádky, který jde ukládat; uložení dožene obrazovka úhrady (U30).
  let payable = $derived(
    phase === 'sale' && sale !== null && !done && rows.length > 0 && !readOnly && !sessionExpired && status !== 'rejected' && methods.some((entry) => entry.enabled),
  );
  // Obrazovka úhrady nemá co platit: prodej se změnil jinde, zmizel, je
  // zaplacený nebo ho server odmítl uložit — obsluha uvidí důvod v prodeji.
  $effect(() => {
    if (pay === null || isLocked(pay)) return;
    if (done || rows.length === 0 || status === 'rejected' || sale.notice !== null) pay = null;
  });
  // Výsledek zaplaceného prodeje je na obrazovce: tisk Vždy a zásuvka.
  // Čeká i na most — po obnovení stránky se `info` načítá až po prodeji
  // a stránka s mostem do té doby netiskne nijak.
  $effect(() => {
    const result = done ? sale.done.result : null;
    if (result === null || printPath === PRINT_PATH_NONE) return;
    const uuid = sale.uuid;
    untrack(() => runAfterPay(uuid, result));
  });
  // Zaplacený prodej se otevřel bez výsledku (dokončilo ho jiné okno): načíst ho.
  $effect(() => {
    if (!done || sale.done.result !== null) return;
    refresh();
    const timer = setInterval(refresh, 5000);
    return () => clearInterval(timer);
  });

  // Čtečka jen při otevřené kase s hledáním (U25): odběr mostu i klávesy.
  $effect(() => {
    if (!searchEnabled) return;
    const stopBridge = onScan((event) => {
      if (event?.kind === 'barcode') scan(event.data);
    });

    // Režim klávesnice: rychlý sled znaků zakončený Enterem mimo textové pole.
    const wedge = createWedgeDetector();
    const onKey = (event) => {
      const code = wedge.feed({
        key: event.key,
        time: event.timeStamp,
        ctrlKey: event.ctrlKey,
        altKey: event.altKey,
        metaKey: event.metaKey,
        textEntry: isTextEntry(event.target),
      });
      if (code === null) return;
      // Enter čtečky nesmí stisknout tlačítko s fokusem ani potvrdit dialog.
      event.preventDefault();
      event.stopPropagation();
      if (ask !== null || editKey !== null) dialogSeq += 1;
      // Čtečka psala do Přijato: číslice z kódu tam nepatří.
      if (pay !== null && !isLocked(pay)) {
        pay = withReceived(pay, '');
        paySeq += 1;
      }
      scan(code);
    };
    window.addEventListener('keydown', onKey, true);
    return () => {
      stopBridge();
      window.removeEventListener('keydown', onKey, true);
    };
  });
  // Obrazovka úhrady vzniká znovu, když jí čtečka zapsala do Přijato.
  let paySeq = $state(0);
  let hasNotices = $derived(
    sessionExpired || readOnly || status === 'rejected' || payRefusal !== null || (sale !== null && sale.notice !== null),
  );

  // Rozložení podle změřené plochy obrazovky kasy (U27).
  let width = $state(0);
  let height = $state(0);
  let twoColumns = $derived(
    hasTwoColumns(width, height, parseFloat(getComputedStyle(document.documentElement).fontSize)),
  );
</script>

{#if phase === 'sale'}
  <div
    class="shpd-pos"
    class:shpd-pos--columns={twoColumns}
    bind:clientWidth={width}
    bind:clientHeight={height}
    data-testid="pos-app"
    data-app={app?.id ?? ''}
    data-register={screen.register.id}
    data-layout={twoColumns ? 'columns' : 'stacked'}
  >
    <section class="shpd-pos__sale" aria-label={t('posApp.sale.label')}>
      <header class="shpd-pos__register">
        <span class="shpd-pos__register-name" data-testid="pos-register-name">{screen.register.name}</span>
        <span class="shpd-pos__register-actions">
          {#if canSwitch}
            <Button label={t('posApp.register.switch')} variant="ghost" size="sm" onclick={switchRegister} testid="pos-switch-register" />
          {/if}
          <Button
            label={t('posApp.today.open')}
            icon={iconList}
            variant="ghost"
            size="sm"
            disabled={sessionExpired || pay !== null}
            onclick={() => (todayOpen = true)}
            testid="pos-today-open-list"
          />
          {#if searchEnabled}
            <Button
              label={t('posApp.search.open')}
              icon={iconSearch}
              variant="secondary"
              size="sm"
              disabled={readOnly || sessionExpired || pay !== null}
              onclick={() => openSearch()}
              testid="pos-search-open"
            />
          {/if}
        </span>
      </header>

      <div class="shpd-pos__scroll">
        {#if hasNotices}
        <div class="shpd-pos__notices">
          {#if sessionExpired}
            <Notice tone="danger" title={t('posApp.session.title')} data-testid="pos-session-expired">
              <p class="shpd-pos__notice-text">{t('posApp.session.text')}</p>
              <Button label={t('posApp.session.signIn')} variant="secondary" size="sm" onclick={() => authStore.clearAuth()} />
            </Notice>
          {/if}
          {#if readOnly}
            <Notice tone="warning" title={t('posApp.readOnly.title')} data-testid="pos-read-only">
              <p class="shpd-pos__notice-text">{t('posApp.readOnly.text')}</p>
              {#if status === 'readOnly'}
                <Button label={t('posApp.readOnly.retry')} variant="secondary" size="sm" onclick={retryReadOnly} testid="pos-read-only-retry" />
              {/if}
            </Notice>
          {/if}
          {#if status === 'rejected'}
            <Notice tone="danger" title={t('posApp.rejected.title')} items={rejectedMessages} data-testid="pos-rejected">
              <p class="shpd-pos__notice-text">{t('posApp.rejected.text')}</p>
            </Notice>
          {/if}
          {#if payRefusal !== null}
            <Notice tone="danger" title={t('posApp.pay.refused.title')} items={refusalMessages} data-testid="pos-pay-refused">
              <p class="shpd-pos__notice-text">{t('posApp.pay.refused.text')}</p>
              <Button label={t('posApp.notice.dismiss')} variant="secondary" size="sm" onclick={() => (payRefusal = null)} testid="pos-pay-refused-dismiss" />
            </Notice>
          {/if}
          {#if sale.notice !== null}
            <Notice tone="warning" title={t(`posApp.notice.${sale.notice}.title`)} data-testid="pos-sale-notice" data-notice={sale.notice}>
              <p class="shpd-pos__notice-text">{t(`posApp.notice.${sale.notice}.text`)}</p>
              <Button label={t('posApp.notice.dismiss')} variant="secondary" size="sm" onclick={() => (sale = dismissNotice(sale))} testid="pos-notice-dismiss" />
            </Notice>
          {/if}
        </div>
        {/if}

        {#if done}
          <PosResult result={sale.done.result} currency={screen.currency} onNext={nextSale}>
            {#if sale.done.result?.docId > 0}
              <Button
                label={t('posApp.receipt.show')}
                icon={iconPreview}
                variant="secondary"
                onclick={() => (shownReceipt = { docId: sale.done.result.docId, number: sale.done.result.docNumber ?? null })}
                testid="pos-result-receipt"
              />
            {/if}
            {#if canPrint && sale.done.result?.docId > 0}
              <Button
                label={t('posApp.result.print')}
                icon={iconPrint}
                variant="secondary"
                loading={printing}
                onclick={() => printReceipt(sale.done.result.docId, { number: sale.done.result.docNumber ?? null })}
                testid="pos-result-print"
              />
            {/if}
          </PosResult>
        {:else}
          <PosRows {rows} {rejected} {focusKey} {focusSeq} onStep={(key, step) => change(stepRow(sale.rows, key, step), key)} onEdit={(key) => (editKey = key)} />
        {/if}
      </div>
    </section>

    <div class="shpd-pos__total">
      <PosTotal
        total={done ? (sale.done.result?.amountMinor ?? 0) : total}
        currency={screen.currency}
        {status}
        empty={rows.length === 0}
        {done}
        {methods}
        buttons={screen.register.showPaymentButtons}
        {payable}
        onPay={startPay}
        onCancel={() => (confirmCancel = true)}
      />
    </div>

    <div class="shpd-pos__tiles">
      {#if groups.length === 0}
        <div class="shpd-pos__message">
          <Notice tone="info" title={t('posApp.noButtons.title')} data-testid="pos-no-buttons">
            {t('posApp.noButtons.text')}
          </Notice>
        </div>
      {:else}
        <PosTiles {groups} bind:groupId disabled={readOnly || sessionExpired || pay !== null} onPick={pickButton} />
      {/if}
    </div>
  </div>

  {#if searchOpen}
    <PosSearchDialog
      bind:this={searchDialog}
      initial={searchInitial}
      currency={screen.currency}
      search={searchItems}
      exact={searchExact}
      onPick={pickFound}
      onClose={() => (searchOpen = false)}
    />
  {/if}

  {#if todayOpen}
    <PosTodaySales
      load={() => api.read('sales', { register: screen.register.id })}
      currency={screen.currency}
      {canPrint}
      {printing}
      onPrint={(printed) => printReceipt(printed.docId, { number: printed.docNumber ?? null })}
      onShow={(shown) => (shownReceipt = { docId: shown.docId, number: shown.docNumber })}
      onOpen={(docId) => openRecord(RECEIPTS_VIEWER, docId)}
      onExpired={() => authStore.clearAuth()}
      onClose={() => (todayOpen = false)}
    />
  {/if}

  {#if shownReceipt !== null}
    {#key shownReceipt.docId}
      <PosReceiptDialog
        number={shownReceipt.number}
        width={screen.register.receiptWidth}
        load={() => fetchReceipt(RECEIPT_PRINT_ID, shownReceipt.docId)}
        {canPrint}
        {printing}
        onPrint={(receipt) => printReceipt(shownReceipt.docId, { number: shownReceipt.number, receipt })}
        onExpired={() => authStore.clearAuth()}
        onClose={() => (shownReceipt = null)}
      />
    {/key}
  {/if}

  <PrintJobErrorDialog bind:failure={printFailure} onSuccess={() => noticeStore.show(t(printJobSuccessKey('print')), { level: 'success' })} />

  {#if pay !== null}
    {#key paySeq}
      <PosPayment
        {pay}
        {methods}
        currency={screen.currency}
        notes={screen.quickCash ?? []}
        ready={isPayable(sale)}
        confirmable={canConfirm(pay, sale, methods)}
        onMethod={(method) => (pay = withMethod(pay, method))}
        onReceived={(text) => (pay = withReceived(pay, text))}
        onConfirm={confirmPay}
        onClose={closePay}
      />
    {/key}
  {/if}

  {#if ask !== null}
    {#key dialogSeq}
      <PosAskDialog button={ask.button} kind={ask.kind} currency={screen.currency} onConfirm={confirmAsk} onClose={() => (ask = null)} />
    {/key}
  {/if}

  {#if editingRow !== null}
    {#key `${editKey}:${dialogSeq}`}
      <PosRowDialog
        row={editingRow}
        allowPrice={mayChangePrice(editingRow, screen.register.allowPriceChange)}
        currency={screen.currency}
        onConfirm={confirmEdit}
        onRemove={removeEdited}
        onClose={() => (editKey = null)}
      />
    {/key}
  {/if}

  <ConfirmDialog
    open={confirmCancel}
    title={t('posApp.cancel.title')}
    message={t('posApp.cancel.message')}
    confirmLabel={t('posApp.cancel.confirm')}
    cancelLabel={t('posApp.cancel.keep')}
    variant="danger"
    busy={cancelling}
    onConfirm={cancelSale}
    onCancel={() => (confirmCancel = false)}
    testid="pos-cancel-dialog"
  />
{:else if phase === 'choose'}
  <PosRegisterChoice registers={offer.registers} notes={deviceNotes(offer)} onPick={openRegister} />
{:else if phase === 'none'}
  {@const notes = deviceNotes(offer)}
  <div class="shpd-pos__message" data-testid="pos-no-register">
    {#if notes.registerUnavailable}
      <Notice tone="warning" data-testid="pos-device-register-unavailable">
        {t('posApp.device.registerUnavailable')}
      </Notice>
    {/if}
    {#if notes.cashDesk !== null}
      <Notice tone="info" title={t('posApp.noRegister.cashDeskTitle')} data-testid="pos-device-cash-desk">
        {t('posApp.noRegister.cashDeskText', { name: notes.cashDesk })}
      </Notice>
    {:else}
      <Notice tone="info" title={t('posApp.noRegister.title')}>
        {t('posApp.noRegister.text')}
      </Notice>
    {/if}
  </div>
{:else if phase === 'failed'}
  <div class="shpd-pos__message" data-testid="pos-failed">
    <Notice tone="danger" title={t('posApp.failed.title')}>
      {t('posApp.failed.text')}
    </Notice>
    <div>
      <Button label={t('posApp.failed.retry')} onclick={() => start()} testid="pos-retry" />
    </div>
  </div>
{:else}
  <p class="shpd-pos__loading" role="status" data-testid="pos-loading">{t('common.loading')}</p>
{/if}

<style>
  /* Obrazovka na celou plochu hostitele. Výchozí rozložení je na výšku
     (telefon, tablet na výšku): řádky nahoře, celkem uprostřed, tlačítka
     dole — celkem a hlavní akce jsou vidět vždy, posouvají se jen řádky
     a mřížka tlačítek. */
  .shpd-pos {
    display: grid;
    grid-template:
      'sale' minmax(0, 2fr)
      'total' auto
      'tiles' minmax(0, 3fr)
      / minmax(0, 1fr);
    height: 100%;
    overflow: hidden;
  }

  /* Na šířku: vlevo řádky a celkem, vpravo tlačítka (U27). */
  .shpd-pos--columns {
    grid-template:
      'sale tiles' minmax(0, 1fr)
      'total tiles' auto
      / minmax(20rem, 2fr) minmax(0, 3fr);
  }

  .shpd-pos__sale {
    display: flex;
    grid-area: sale;
    flex-direction: column;
    min-width: 0;
    min-height: 0;
    background-color: var(--shpd-color-bg);
  }

  .shpd-pos__total {
    grid-area: total;
    min-width: 0;
  }

  .shpd-pos__tiles {
    grid-area: tiles;
    min-width: 0;
    min-height: 0;
    border-top: 1px solid var(--shpd-color-border);
  }

  .shpd-pos--columns .shpd-pos__tiles {
    border-top: 0;
    border-left: 1px solid var(--shpd-color-border);
  }

  .shpd-pos__register {
    display: flex;
    flex: none;
    align-items: center;
    justify-content: space-between;
    gap: var(--shpd-space-sm);
    min-height: var(--shpd-control-height);
    padding: var(--shpd-space-xs) var(--shpd-space-md);
    border-bottom: 1px solid var(--shpd-color-border);
  }

  .shpd-pos__register-actions {
    display: flex;
    flex: none;
    align-items: center;
    gap: var(--shpd-space-xs);
  }

  .shpd-pos__register-name {
    overflow: hidden;
    font-size: var(--shpd-font-size-heading);
    font-weight: var(--shpd-font-weight-strong);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .shpd-pos__scroll {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
  }

  .shpd-pos__notices {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-sm);
    padding: var(--shpd-space-sm) var(--shpd-space-md);
  }

  .shpd-pos__notice-text {
    margin: 0 0 var(--shpd-space-sm);
  }

  .shpd-pos__message {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
    box-sizing: border-box;
    width: min(100%, 35rem);
    margin: 0 auto;
    padding: var(--shpd-space-xl) var(--shpd-space-md);
  }

  .shpd-pos__loading {
    margin: 0;
    padding: var(--shpd-space-xl) var(--shpd-space-md);
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-body);
    text-align: center;
  }
</style>
