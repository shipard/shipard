// Navigation store — manages navigation mode and the active item per mode.
// Modes: 'app' | 'settings' | 'account'.
// Each mode remembers its own activeItem so switching app→settings→app
// (nebo app→account→app) returns the user to where they were.
//
// `pendingRecordId` je jednorázový hint pro Viewer.svelte: když dashboard
// widget zavolá navigateToViewer(viewerId, recordId), Viewer si ho po mountu
// vyzvedne a předvybere ten záznam. State se konzumuje (resetuje) ve Vieweru,
// ne ve storu — viewer ji vyčistí po prvním použití, aby se neaplikovala
// znovu při následujících tab switchích na stejný viewer.

import { get } from '../api/client.js';
import { findLeafById, findRootSectionId, opensWindow } from '../utils/navTree.js';
import { openMiniApp } from '../miniApps/route.js';
import { recordRecent } from '../utils/recents.js';
import { wantsSearchFocus } from '../utils/viewerSearchFocus.js';
import { authStore } from './auth.svelte.js';

let mode = $state('app');
let appActiveItem      = $state(null);
let settingsActiveItem = $state(null);
let accountActiveItem  = $state(null);
let pendingRecordId    = $state(null);
// Jednorázový hint jako pendingRecordId, ale pro tab (viewGroup) vieweru —
// digest karta otevírá došlou poštu rovnou na tabu Archiv.
let pendingViewGroup   = $state(null);
// Jednorázový hint pro custom filtry vieweru ({filterId: value}) — akce
// „Pohyby případu" ze saldokonta otevírá pohyby s předvyplněným partnerem,
// VS a SS. Viewer je převezme do activeFilters (viditelné, uživatel je
// může uvolnit) a použije pro první fetch.
let pendingFilters     = $state(null);
// Jednorázový hint pro layout vieweru (#225 D9) — akce `open_viewer`
// s `target.layout` otevře seznam jako tabulku, i když výchozí je seznam.
// Uloženou volbu uživatele nemění.
let pendingLayout      = $state(null);
// Jednorázový hint pro záložku vieweru (#225 D10) — akce `open_viewer`
// s `target.tab` otevře seznam na dané záložce (id z `meta.bottomTabs`).
let pendingTab         = $state(null);
// Jednorázový hint pro ReportsPage — parametry z deep-link URL
// (?report=…&fy=…). Konzumuje se po resolvu katalogu, manuální navigace
// ho vyprazdňuje jako ostatní pendingy.
let pendingReportParams = $state(null);
// Jednorázový hint pro Viewer.svelte (#215 D210–D212): viewer otevřený
// navigací (sidebar, paleta, menu Nastavení, záložka wild shellu) dá po
// načtení focus do hledání. Nastavuje ho jen navigate() a jen pro položku,
// která viewer otevře (jinak by ho nikdo nevyzvedl a dostal by ho viewer,
// na který se uživatel vrátí); proklik (navigateTo*) a přepnutí módu ho
// nulují. Viewer ho vyzvedne při inicializaci jako pendingRecordId.
let pendingSearchFocus = $state(false);
// Okamžitý požadavek na focus do hledání pro viewer, který se znovu
// ukazuje bez navigace (sekce wild shellu po AI záložce) — viewer se
// neinicializuje a hint by nikdo nevyzvedl. Viewer sleduje změnu čísla
// (proklik #215). Klik na už aktivní položku navigaci dělá (nový objekt
// položky viewer inicializuje znovu) a hint vyzvedne.
let searchFocusRequest = $state(0);
// Deep-link stash z main.js (před mountem, přežije login obrazovku) —
// nereaktivní: čte se jednou po loadu app navigace.
let pendingReportDeepLink = null;
// Adresa záznamu z main.js (utils/recordLink.js) — stejný stash.
let pendingRecordLink = null;
// App navigační strom — načítá ho loadAppNavTree() (volá AppShell při
// vstupu do app módu; strom potřebují oba shelly i paleta). Účel: derivace
// `activeSection` (žádný zápis při navigaci → nemůže zestárnout, funguje
// i pro navigateToViewer z dashboardu a deep linky) a render navigace.
let appNavTree = $state(null);
// Počítadlo obnovení navigace Nastavení a účtu — zvýší ho změna modulů
// zdroje dat (refreshAfterModulesChange); Sidebar podle něj strom načte znovu.
let settingsNavVersion = $state(0);
// Chyba posledního loadu app stromu — {code: 'unauthenticated'|'failed',
// message: string|null} nebo null. Lokalizaci dělá komponenta.
let appNavError = $state(null);

// Aktivní položka pro aktuální mód — jedno místo pro tří-cestnou volbu,
// sdílené gettery i navigate().
function currentActiveItem() {
  if (mode === 'settings') return settingsActiveItem;
  if (mode === 'account')  return accountActiveItem;
  return appActiveItem;
}

const DASHBOARD_ITEM = Object.freeze({
  id: 'dashboard',
  label: 'Dashboard',
  type: 'dashboard',
  // Klíč ikony jako u syntetického leafu v NavigationController.
  icon: 'dashboard',
  table: null,
  viewerId: null,
  filter: null,
});

function navigate(item, { focusSearch = true } = {}) {
  // Miniaplikace (#184 U5) se otevírá v novém okně na vlastní adrese —
  // aktivní položka, čekající nápovědy ani nedávné položky se nemění.
  // Jediné místo: tudy jde klik ve všech shellech i výběr v paletě.
  if (opensWindow(item)) {
    openMiniApp(item.miniAppId);
    return;
  }
  const normalized = {
    id: item.id,
    label: item.label,
    type: item.type,
    // Klíč ikony položky navigace — nadpis stránky (PageHeader, #149 D78)
    // kreslí stejnou ikonu jako menu; ad-hoc cíle ji nemají.
    icon: item.icon ?? null,
    table: item.table,
    viewerId: item.viewerId,
    pageId: item.pageId ?? null,
    panelId: item.panelId ?? null,
    // Parametry panel komponenty ze serveru (reporty: {reportId}) — jedna
    // generická komponenta obslouží víc sidebar položek.
    panelParams: item.panelParams ?? null,
    filter: item.filter ?? null,
    // Napevno daný viewGroup vieweru (sidebar položky saldokont) — viewer
    // pak skryje chip lištu a všechny fetche filtruje touto hodnotou.
    fixedViewGroup: item.fixedViewGroup ?? null,
  };
  // Manuální navigace mimo dashboard widget — pending hinty vyprší.
  pendingRecordId = null;
  pendingViewGroup = null;
  pendingFilters = null;
  pendingLayout = null;
  pendingTab = null;
  pendingReportParams = null;
  pendingSearchFocus = wantsSearchFocus(normalized, focusSearch);
  if (mode === 'settings') {
    settingsActiveItem = normalized;
  } else if (mode === 'account') {
    accountActiveItem = normalized;
  } else {
    appActiveItem = normalized;
    // Recents pro command paletu — jen app mód a jen položky s id
    // (ad-hoc cíle navigateToViewer/navigateToPanel sem nevedou; paleta
    // nabízí jen to, co umí znovu otevřít). Učí se tak i z běžné
    // navigace sidebarem, ne jen z výběrů v paletě.
    if (normalized.id != null) {
      recordRecent(authStore.user?.id, {
        id: normalized.id,
        label: normalized.label,
        icon: item.icon ?? null,
        type: normalized.type,
      });
    }
  }
}

/**
 * Naviguj na konkrétní viewer a (volitelně) předvyber záznam v něm.
 * Volá se z dashboard widget rows a z akcí `open_viewer` detailu.
 *
 * Pokud viewerId neodpovídá žádné položce sidebar navigation tree,
 * activeItem se přesto nastaví — Viewer si table načte sám podle viewerId.
 * `recordId` se uloží do pendingRecordId, Viewer.svelte ho po mountu
 * vyzvedne a předvybere řádek; `viewGroup` a `filters` ({filterId: value})
 * stejně jednorázově nastaví chip a custom filtry cílového vieweru,
 * `layout` jeho layout a `tab` záložku.
 */
function navigateToViewer(viewerId, recordId = null, viewGroup = null, filters = null, layout = null, tab = null) {
  pendingRecordId = recordId;
  pendingViewGroup = viewGroup;
  pendingLayout = layout;
  pendingTab = tab;
  // Proklik z jiného záznamu — focus do hledání ne (#215 D211).
  pendingSearchFocus = false;
  pendingFilters = filters != null && typeof filters === 'object' && Object.keys(filters).length > 0
    ? { ...filters }
    : null;
  const item = {
    id: 'viewer:' + viewerId,
    label: viewerId,
    type: 'viewer',
    table: null,
    viewerId,
    filter: null,
    fixedViewGroup: null,
  };
  if (mode === 'settings') {
    settingsActiveItem = item;
  } else if (mode === 'account') {
    accountActiveItem = item;
  } else {
    appActiveItem = item;
  }
}

/**
 * Naviguj na panel v Nastavení (akce `open_panel` z karty feedu).
 *
 * enterSettings() je nutné: dashboard běží v režimu `app` a navigate()
 * zapisuje podle aktuálního mode — bez přepnutí by panel skončil
 * v appActiveItem a viditelně by se nestalo nic. `id` musí být
 * 'panel:' + panelId, přesně jak ho skládá SettingsController, jinak se
 * položka v sidebaru nezvýrazní. Label bere lokalizovaný z akce karty,
 * degradace na panelId jako u navigateToViewer.
 */
function navigateToPanel(panelId, label = null) {
  enterSettings();
  pendingSearchFocus = false;
  settingsActiveItem = {
    id: 'panel:' + panelId,
    label: label ?? panelId,
    type: 'panel',
    table: null,
    viewerId: null,
    pageId: null,
    panelId,
    filter: null,
    fixedViewGroup: null,
  };
}

/**
 * Viewer.svelte po mountu vyzvedne pendingRecordId, pokud existuje,
 * a vynuluje ho — aby další navigace bez recordId nedostala stale hodnotu.
 */
function consumePendingRecordId() {
  const id = pendingRecordId;
  pendingRecordId = null;
  return id;
}

/**
 * Viewer.svelte při navigaci vyzvedne pendingViewGroup (tab, na kterém se
 * má otevřít) a vynuluje ho — stejný jednorázový kontrakt jako recordId.
 */
function consumePendingViewGroup() {
  const group = pendingViewGroup;
  pendingViewGroup = null;
  return group;
}

/**
 * Viewer.svelte při navigaci vyzvedne pendingFilters (custom filtry, se
 * kterými se má otevřít) a vynuluje je — stejný jednorázový kontrakt.
 */
function consumePendingFilters() {
  const filters = pendingFilters;
  pendingFilters = null;
  return filters;
}

/**
 * Viewer.svelte při navigaci vyzvedne pendingLayout (layout, ve kterém se
 * má otevřít, #225 D9) a vynuluje ho — stejný jednorázový kontrakt.
 */
function consumePendingLayout() {
  const layout = pendingLayout;
  pendingLayout = null;
  return layout;
}

/**
 * Viewer.svelte při navigaci vyzvedne pendingTab (záložka, na které se má
 * otevřít, #225 D10) a vynuluje ho — stejný jednorázový kontrakt.
 */
function consumePendingTab() {
  const tab = pendingTab;
  pendingTab = null;
  return tab;
}

/**
 * Viewer.svelte při inicializaci vyzvedne hint focusu do hledání (#215)
 * a vynuluje ho — stejný jednorázový kontrakt jako recordId.
 */
function consumePendingSearchFocus() {
  const pending = pendingSearchFocus;
  pendingSearchFocus = false;
  return pending;
}

/**
 * Focus do hledání aktivního vieweru, který se znovu ukazuje bez
 * inicializace (sekce wild shellu po AI záložce, proklik #215). Jen když
 * aktivní položka je viewer; podmínky D213, D214 hlídá viewer.
 */
function requestSearchFocus() {
  if (wantsSearchFocus(currentActiveItem(), true)) searchFocusRequest += 1;
}

/** main.js: stash adresy záznamu před mountem (utils/recordLink.js). */
function setPendingRecordLink(link) {
  pendingRecordLink = link;
}

/**
 * Otevření adresy záznamu — po načtení app navigace, PŘED
 * ensureDefaultActiveItem. Viewer z navigace dostane svůj popisek a ikonu,
 * jiný se otevře jako ad-hoc cíl (stejně jako proklik z dashboardu);
 * záznam si viewer vyzvedne přes `consumePendingRecordId()`. Jednorázové.
 *
 * @returns {boolean} true když se viewer otevřel
 */
function activateRecordLink(navTree) {
  const link = pendingRecordLink;
  pendingRecordLink = null;
  if (!link || mode !== 'app' || appActiveItem !== null) {
    return false;
  }
  navigateToViewer(link.viewerId, link.recordId);
  const leaf = findLeafById(navTree, 'viewer:' + link.viewerId);
  if (leaf) {
    appActiveItem = {
      ...appActiveItem,
      id: leaf.id,
      label: leaf.label,
      icon: leaf.icon ?? null,
      table: leaf.table ?? null,
      filter: leaf.filter ?? null,
      fixedViewGroup: leaf.fixedViewGroup ?? null,
    };
  }
  return true;
}

/** main.js: stash deep-linku reportu před mountem (URL se nečistí). */
function setPendingReportDeepLink(link) {
  pendingReportDeepLink = link;
}

/**
 * ReportsPage po resolvu katalogu vyzvedne parametry z deep-linku —
 * stejný jednorázový kontrakt jako pendingRecordId.
 */
function consumePendingReportParams() {
  const params = pendingReportParams;
  pendingReportParams = null;
  return params;
}

/**
 * Aktivace deep-linku reportu — volá Sidebar po loadu app navigace, PŘED
 * ensureDefaultActiveItem. Najde leaf `report:<id>` ve stromu; nalezený
 * nastaví jako activeItem PŘÍMO (ne přes navigate() — ten by právě
 * nastavené pendingReportParams smazal). Neznámé id → normální start.
 * Jednorázové: stash se čistí při prvním volání bez ohledu na výsledek.
 *
 * @returns {boolean} true když byl report leaf aktivován
 */
function activateReportDeepLink(navTree) {
  const link = pendingReportDeepLink;
  pendingReportDeepLink = null;
  if (!link || mode !== 'app' || appActiveItem !== null) {
    return false;
  }
  const leaf = findLeafById(navTree, 'report:' + link.reportId);
  if (!leaf) {
    return false;
  }
  pendingReportParams = link.params;
  appActiveItem = {
    id: leaf.id,
    label: leaf.label,
    type: leaf.type,
    icon: leaf.icon ?? null,
    table: leaf.table ?? null,
    viewerId: leaf.viewerId ?? null,
    pageId: leaf.pageId ?? null,
    panelId: leaf.panelId ?? null,
    panelParams: leaf.panelParams ?? null,
    filter: leaf.filter ?? null,
    fixedViewGroup: leaf.fixedViewGroup ?? null,
  };
  return true;
}

/**
 * Naviguj na report (akce `open_report` z karty feedu a z detailu
 * upozornění). Leaf `report:<id>` se hledá v app stromu — report, který
 * uživatel v navigaci nemá, otevřít nejde. `params` (období + parametry
 * deklarace, tvar deep-linku) vyzvedne ReportsPage jednorázově jako overlay
 * nad výchozím stavem; neplatné hodnoty spadnou na default.
 *
 * @returns {boolean} true když byl report otevřen
 */
function navigateToReport(reportId, params = null) {
  const leaf = findLeafById(appNavTree, 'report:' + reportId);
  if (!leaf) {
    return false;
  }
  mode = 'app';
  pendingSearchFocus = false;
  pendingReportParams = params != null && typeof params === 'object' ? { ...params } : null;
  appActiveItem = {
    id: leaf.id,
    label: leaf.label,
    type: leaf.type,
    icon: leaf.icon ?? null,
    table: leaf.table ?? null,
    viewerId: leaf.viewerId ?? null,
    pageId: leaf.pageId ?? null,
    panelId: leaf.panelId ?? null,
    panelParams: leaf.panelParams ?? null,
    filter: leaf.filter ?? null,
    fixedViewGroup: leaf.fixedViewGroup ?? null,
  };
  return true;
}

/**
 * Naviguj na stránku modulu (akce `open_page`, #194 D4) — položka
 * `page:<globalId>` z app stromu, stejně jako klik v navigaci. Stránku,
 * kterou uživatel v navigaci nemá (vypnutý modul, `adminOnly`), otevřít
 * nejde.
 *
 * @returns {boolean} true když byla stránka otevřena
 */
function navigateToPage(pageId) {
  const leaf = findLeafById(appNavTree, 'page:' + pageId);
  if (!leaf) {
    return false;
  }
  mode = 'app';
  navigate(leaf, { focusSearch: false });
  return true;
}

/** Po loadu app navigace — viz komentář u `appNavTree`. */
function setAppNavTree(tree) {
  appNavTree = tree;
}

/**
 * Fetch app navigačního stromu (GET /_ui/navigation) + navazující side
 * effecty v závazném pořadí: strom do stavu (kvůli derivaci activeSection
 * PŘED aktivací položky), deep-link reportu, default položka. Dřív žilo
 * v Sidebar.svelte — hoist sem, protože strom potřebují všechny shelly
 * (SidebarShell i ClassicShell) a fetch nesmí záviset na tom, který je
 * zrovna namontovaný. Při refetchi (návrat do app módu) se starý strom
 * drží až do příchodu nového — žádný flash prázdné navigace.
 */
async function loadAppNavTree() {
  appNavError = null;
  try {
    const response = await get('/_ui/navigation');
    if (response === null) {
      appNavError = { code: 'unauthenticated', message: null };
      return;
    }
    if (!response.success) {
      appNavError = { code: 'failed', message: response.error?.message ?? null };
      return;
    }
    appNavTree = response.data;
    activateReportDeepLink(appNavTree);
    activateRecordLink(appNavTree);
    ensureDefaultActiveItem(appNavTree);
  } catch {
    appNavError = { code: 'failed', message: null };
  }
}

/**
 * Moduly zdroje dat se změnily (zapnutí nebo vypnutí doplňku na stránce
 * Doplňky, #178 D7, U9) — navigace se má obnovit bez obnovení stránky:
 *
 *  - strom Nastavení a účtu: `settingsNavVersion` čte efekt v Sidebaru;
 *  - strom aplikace: načte se hned (v módu Nastavení jen do stavu — výchozí
 *    položku tu `ensureDefaultActiveItem` nenastavuje);
 *  - otevřená položka aplikace, která byla ve stromu a po změně v něm není
 *    (viewer vypnutého doplňku), se zahodí — po návratu do aplikace se
 *    otevře výchozí. Položka, která ve stromu nikdy nebyla (záznam otevřený
 *    z dashboardu), zůstává.
 */
async function refreshAfterModulesChange() {
  settingsNavVersion += 1;

  const previousTree = appNavTree;
  const activeId = appActiveItem?.id ?? null;
  await loadAppNavTree();

  if (
    activeId !== null
    && appNavError === null
    && findLeafById(previousTree, activeId) !== null
    && findLeafById(appNavTree, activeId) === null
    && appActiveItem?.id === activeId
  ) {
    appActiveItem = null;
    ensureDefaultActiveItem(appNavTree);
  }
}

/**
 * Nastav výchozí activeItem v app módu — voláno po loadu navigace, pokud
 * zatím není nic vybraného. Výchozí = první root-level leaf stromu (uzel
 * s `type`; sekce bez `type` a miniaplikace se přeskočí) — na hosting DS portál, jinde
 * Dashboard (D6). Fallback při prázdném/chybějícím stromu: Dashboard.
 * Settings/account mód tím neovlivňujeme.
 */
function ensureDefaultActiveItem(navTree = null) {
  if (mode !== 'app' || appActiveItem !== null) {
    return;
  }
  // Položka, která otevírá okno (miniaplikace), výchozí být nesmí — okno
  // by se otevíralo samo po každém přihlášení.
  const leaf = Array.isArray(navTree) ? navTree.find((n) => n?.type && !opensWindow(n)) : null;
  if (!leaf) {
    appActiveItem = { ...DASHBOARD_ITEM };
    return;
  }
  // Načtení stránky rovnou na vieweru je taky otevření navigací (#215 D212).
  pendingSearchFocus = wantsSearchFocus(leaf, true);
  appActiveItem = {
    id: leaf.id,
    label: leaf.label,
    type: leaf.type,
    icon: leaf.icon ?? null,
    table: leaf.table ?? null,
    viewerId: leaf.viewerId ?? null,
    pageId: leaf.pageId ?? null,
    panelId: leaf.panelId ?? null,
    panelParams: leaf.panelParams ?? null,
    filter: leaf.filter ?? null,
    fixedViewGroup: leaf.fixedViewGroup ?? null,
  };
}

// Přepnutí módu je návrat na dřív otevřenou položku, ne navigace —
// vrácený viewer focus do hledání nedostane (#215 D211). Hint se nuluje
// ve všech pěti přepínačích; paleta přepíná mód PŘED navigate().
function enterSettings() {
  mode = 'settings';
  pendingSearchFocus = false;
}

function exitSettings() {
  mode = 'app';
  pendingSearchFocus = false;
}

function enterAccount() {
  mode = 'account';
  pendingSearchFocus = false;
}

function exitAccount() {
  mode = 'app';
  pendingSearchFocus = false;
}

// Společný návrat do aplikace z libovolného sekundárního módu
// (settings i account) — back-bar v sidebaru volá tento helper.
function exitToApp() {
  mode = 'app';
  pendingSearchFocus = false;
}

export const navigationStore = {
  get mode()       { return mode; },
  get activeItem() { return currentActiveItem(); },
  get activeId()   { return currentActiveItem()?.id ?? null; },
  // Sekce úrovně 1, do níž patří aktivní leaf — čistá derivace ze stromu.
  // Mimo app mód, pro `_top`/root leafy (dashboard, chat) a před loadem
  // stromu vrací null.
  get activeSection() {
    if (mode !== 'app' || !appActiveItem || !appNavTree) return null;
    return findRootSectionId(appNavTree, appActiveItem.id);
  },
  // App strom pro shelly a command paletu (zdroj app položek bez
  // dalšího fetche). null = ještě nenačten (loading stav).
  get appNavTree() { return appNavTree; },
  get appNavError() { return appNavError; },
  get settingsNavVersion() { return settingsNavVersion; },
  get pendingRecordId() { return pendingRecordId; },
  get pendingViewGroup() { return pendingViewGroup; },
  get pendingFilters() { return pendingFilters; },
  get pendingSearchFocus() { return pendingSearchFocus; },
  get searchFocusRequest() { return searchFocusRequest; },
  navigate,
  navigateToViewer,
  navigateToPanel,
  navigateToReport,
  navigateToPage,
  setAppNavTree,
  loadAppNavTree,
  refreshAfterModulesChange,
  consumePendingRecordId,
  consumePendingViewGroup,
  consumePendingFilters,
  consumePendingLayout,
  consumePendingTab,
  consumePendingSearchFocus,
  requestSearchFocus,
  setPendingReportDeepLink,
  setPendingRecordLink,
  consumePendingReportParams,
  activateReportDeepLink,
  ensureDefaultActiveItem,
  enterSettings,
  exitSettings,
  enterAccount,
  exitAccount,
  exitToApp,
};
