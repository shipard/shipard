<script>
  import { get, post, del } from '../../api/client.js';
  import {
    runDueAlertChecks,
    snoozeAlert,
    dismissAlert,
    unsnoozeAlert,
    runAlertCheck,
  } from '../../api/alerts.js';
  import { reaccountDocument } from '../../api/accounting.js';
  import { createCorrectiveDoc } from '../../api/docs.js';
  import { createdDocId, errorText } from './detailActionResult.js';
  import { recomposeFiling, generateFilingFiles, reloadFilingHeader, lockReportPeriod, accountFiling } from '../../api/vat.js';
  import { importStatement, reaccountTransaction } from '../../api/bank.js';
  import { fileFromMessage } from '../../api/registry.js';
  import ViewerRow from './ViewerRow.svelte';
  import ViewerGrid from './ViewerGrid.svelte';
  import ViewerTree from './ViewerTree.svelte';
  import ViewerDetail from './ViewerDetail.svelte';
  import ViewerDetailDrawer from './ViewerDetailDrawer.svelte';
  import ViewerBar from './ViewerBar.svelte';
  import SetPasswordPrompt from './SetPasswordPrompt.svelte';
  import ActionHost from '../actions/ActionHost.svelte';
  import ContentBlock from '../content/ContentBlock.svelte';
  import { NAV_ACTION_KINDS } from '../../utils/navActionCall.js';
  import { noticeStore } from '../../stores/notice.svelte.js';
  import AssetsDepreciationRunDialog from './AssetsDepreciationRunDialog.svelte';
  import PrintPreviewDialog from './PrintPreviewDialog.svelte';
  import PrintJobErrorDialog from '../native/PrintJobErrorDialog.svelte';
  import { submitPrintJob } from '../../api/printJobs.js';
  import { printJobSuccessKey } from '../../native/printJobs.js';
  import SendDialog from './SendDialog.svelte';
  import FormDialog from '../form/FormDialog.svelte';
  import RegistryImportWizard from '../registry/RegistryImportWizard.svelte';
  import Modal from '../ui/Modal.svelte';
  import ConfirmDialog from '../ui/ConfirmDialog.svelte';
  import Button from '../ui/Button.svelte';
  import PanelResizer from '../ui/PanelResizer.svelte';
  import { t } from '../../i18n/index.js';
  import { translateError } from '../../i18n/errors.js';
  import { replaceRowById } from '../ui/choiceCell.js';
  import { navigationStore } from '../../stores/navigation.svelte.js';
  import { layoutStore } from '../../stores/layout.svelte.js';
  import { viewerListWidthStore } from '../../stores/viewerListWidth.svelte.js';
  import { getViewerLayout, setViewerLayout } from '../../utils/viewerLayout.js';
  import { availableLayouts, effectiveLayoutOf, nextLayout } from '../../utils/viewerLayoutPick.js';
  import { getExpanded, setExpanded } from '../../utils/viewerTreeState.js';
  import {
    ancestorIds,
    defaultExpanded,
    expandableIds,
    isTemporaryView,
    pruneExpanded,
    toggleExpanded,
    withExpanded,
  } from '../../utils/viewerTree.js';
  import { panelLayout, pxToRem } from '../../utils/panelWidth.js';
  import { supportedFilters, initialFilterValues, changedValues, defaultValues, listStateQuery } from '../../utils/viewerFilters.js';
  import { listToolbarActions, recordToolbarActions } from '../../utils/viewerToolbar.js';
  import { iconTable, iconList, iconTree } from '../../icons.js';
  import { formatAmount, formatCount } from '../../utils/formatNumber.js';
  import { TABS_TOP, tabsPlacement, initialTab, activeTabAfter, countsById, tabCount, shownTabs } from '../../utils/viewerTabs.js';
  import { untrack, tick } from 'svelte';
  import { hasBlockingLayer } from '../../utils/layerStack.js';
  import { isSearchShortcut, isTouchOnly, shouldAutoFocusSearch } from '../../utils/viewerSearchFocus.js';

  let { tab } = $props();

  // id panelu seznamu pro `aria-controls` táhla šířky.
  const uid = $props.id();
  const listPanelId = `${uid}-list`;

  // --- Meta state ---
  let meta = $state(null);
  let loadingMeta = $state(true);

  // --- View group tabs (docState skupiny nebo datové skupiny z backendu) ---
  // 'active' | 'archive' | 'trash' | 'all' | datové id (např. kód saldokonta).
  // Počáteční 'active' je jen pre-meta placeholder — skutečný default přijde
  // z meta.defaultViewGroup po fetchMeta() (init $effect níže).
  let activeViewGroup = $state('active');

  // --- Bottom tabs (spodní lišta) ---
  // `null` = viewer nemá záložky (prázdné meta.bottomTabs.tabs). Jinak id
  // jedné z nich — pro frontend neprůhledné (string i int), význam zná jen
  // viewer na serveru (číselná řada, šanon…). Posílá se zpět nezměněné
  // jako filter[bottomTab]. U vieweru, který otevírá na první neprázdné
  // záložce (#225 D10), je `null` i do první odpovědi řádků — záložku
  // vybere server a řekne ji v `bottomTabs.active`.
  let activeBottomTab = $state(null);
  // Počty na záložkách (mapa text id → počet) z první stránky řádků;
  // `null` = viewer počty nedává.
  let tabCounts = $state(null);

  const VIEW_GROUP_LABEL_KEYS = {
    active:  'viewer.tab.active',
    archive: 'viewer.tab.archive',
    trash:   'viewer.tab.trash',
  };

  // Tabs to display: viewGroups from meta + always the "all" tab.
  // Položka je buď string (docState skupiny — i18n mapování tady), nebo
  // objekt {id, label} s labelem už lokalizovaným backendem (datové
  // skupiny, např. saldokonta v Saldo pohybech).
  let viewTabs = $derived(() => {
    const groups = meta?.viewGroups ?? [];
    const tabs = groups.map(vg => typeof vg === 'string'
      ? { id: vg, label: VIEW_GROUP_LABEL_KEYS[vg] ? t(VIEW_GROUP_LABEL_KEYS[vg]) : vg }
      : { id: vg.id, label: vg.label });
    tabs.push({ id: 'all', label: t('viewer.tab.all') });
    return tabs;
  });

  // Fixní viewGroup ze sidebar položky (tab.fixedViewGroup, např. saldokonto
  // Pohledávky) tlačítko stavu skrývá — skupina je daná napevno, není co přepínat.
  let hasViewGroups = $derived(
    (tab.fixedViewGroup ?? null) == null && (meta?.viewGroups ?? []).length > 0
  );
  // Skupiny pro tlačítko stavu v liště (#213 U7); prázdné = bez tlačítka.
  let barViewGroups = $derived(hasViewGroups ? viewTabs() : []);

  // --- Bottom tabs ---
  // Lišta se ukáže jen když je víc než 1 záložka; při jedné se filter stejně
  // aplikuje (přes activeBottomTab), ale single-tab by vizuálně nedával smysl.
  // Záložka s `hideEmpty` se bez záznamů neukazuje; lišta leží pod seznamem,
  // nebo nad ním (`meta.bottomTabs.placement`, #225 D10).
  let bottomTabs = $derived(meta?.bottomTabs?.tabs ?? []);
  let visibleTabs = $derived(shownTabs(bottomTabs, tabCounts, activeBottomTab));
  let hasBottomTabs = $derived(visibleTabs.length > 1);
  let tabsOnTop = $derived(tabsPlacement(meta?.bottomTabs) === TABS_TOP);
  // Úzká lišta roluje do strany (telefon, seznam vedle detailu): aktivní
  // záložka — i ta, kterou vybral server nebo odkaz — musí být vidět celá.
  let tabStripEl = $state(null);
  $effect(() => {
    void activeBottomTab;
    void visibleTabs;
    tabStripEl?.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
  });

  // --- Row list state ---
  let rows = $state([]);
  let hasMore = $state(false);
  let loadingRows = $state(false);
  let loadingMore = $state(false);
  let pageNumber = $state(0);

  // --- Layout (list | grid | tree) — docs/viewer-grid.md §4.1,
  // docs/viewer-tree.md ---
  // activeLayout = zvolený layout (uložená volba, jinak meta.defaultLayout).
  // Efektivní layout z něj dělá effectiveLayoutOf(): grid na mobilu
  // degraduje na list (D2), strom zůstává (#169 D24), layout mimo
  // meta.layouts padá na list. Tvary řádků layoutů se liší → změna
  // efektivního layoutu = reset page + refetch (layout-change $effect níže).
  let activeLayout = $state('list');
  let effectiveLayout = $derived(
    effectiveLayoutOf(activeLayout, meta?.layouts, layoutStore.isMobile)
  );
  let isGrid = $derived(effectiveLayout === 'grid');
  let isTree = $derived(effectiveLayout === 'tree');

  // --- Úzký viewer (#133 D58) ---
  // Viewer se seznamem měří SVOU šířku (ne okno): užší než seznam
  // + nejužší rozumný detail roztáhne seznam přes celou šířku a detail
  // otevře v draweru jako u gridu. Mění se jen umístění detailu —
  // effectiveLayout (tvar řádků, dotaz) zůstává, žádný refetch.
  // Měří ResizeObserver $effect níže; na mobilu se neměří.
  let bodyEl = $state(null);
  // Změřená šířka těla vieweru v px (0 = neměřeno / mobil). Horní mez
  // šířky draweru — drawer nesmí přesáhnout přes navigaci vlevo od
  // vieweru; platí pro list i grid.
  let bodyWidth = $state(0);
  // Táž šířka v rem podle písma kořene v okamžiku měření (0 = neměřeno).
  let bodyWidthRem = $state(0);

  // --- Šířka seznamu (#212 D180–D185, U1) ---
  // Uloženou šířku drží store (jedna pro všechny viewery); kreslenou šířku
  // a úzký viewer z ní a ze šířky TĚLA vieweru počítá panelLayout().
  // Seznam ani detail se neměří — šířka seznamu by si měnila vlastní práh.
  // Ořez podle okna se nikam neukládá.
  let listLayout = $derived(
    panelLayout(viewerListWidthStore.stored, bodyWidthRem, viewerListWidthStore.limits)
  );
  let isNarrow = $derived(listLayout.narrow);
  // Živá šířka při tažení hrany (rem) — kreslí se místo spočítané, dokud
  // tažení neskončí; úzký viewer se dál řídí uloženou šířkou.
  let liveListWidth = $state(null);
  let listWidth = $derived(liveListWidth ?? listLayout.width);
  // Kde žije detail: drawer (grid, strom, úzký viewer) × panel vedle
  // seznamu. Na mobilu nikdy drawer — tam platí přepínání seznam / detail
  // (D42).
  let detailInDrawer = $derived(!layoutStore.isMobile && (isGrid || isTree || isNarrow));
  // Seznam a detail vedle sebe: jen tady má seznam nastavitelnou šířku
  // a táhlo. Na telefonu a s detailem v draweru šířku řídí CSS (seznam
  // přes celou šířku) — inline šířka by ho přebila.
  let listBesideDetail = $derived(!detailInDrawer && !layoutStore.isMobile);

  function handleListWidthCommit(width) {
    viewerListWidthStore.set(width);
    liveListWidth = null;
  }

  // Součtový footer gridu — přichází jen s page 0, append ho nemění (D7).
  let footer = $state(null);
  // Obsah nad seznamem (#225 D10): blok sdíleného obsahu od vieweru —
  // přichází s page 0 a s řádkem načteným po výběru v buňce.
  let listHeader = $state(null);
  // Sloupce gridu podle filtrů (#225 D10) — s page 0; null = sloupce z meta.
  let gridColumns = $state(null);
  // Předchozí efektivní layout — obyčejná (ne-reaktivní) proměnná.
  // null = init po přepnutí tabu ještě neproběhl; layout-change $effect
  // pak nesmí střílet (initial fetch řeší tab-change flow).
  let prevLayout = null;
  // Přepínač layoutů: další layout v pořadí meta.layouts, po posledním
  // zase první (docs/viewer-grid.md §7.2, D10). Ukáže se, když jsou na
  // daném zařízení aspoň dva — na telefonu grid není, takže tam přepínač
  // má jen viewer se stromem. Volba se persistuje per-DS/viewer.
  let hasLayoutToggle = $derived(
    availableLayouts(meta?.layouts, layoutStore.isMobile).length > 1
  );
  // Ikona a popisek přepínače ukazují CÍLOVÝ layout.
  let layoutToggleTarget = $derived(
    nextLayout(effectiveLayout, meta?.layouts, layoutStore.isMobile)
  );
  const LAYOUT_ICONS = { list: iconList, grid: iconTable, tree: iconTree };
  const LAYOUT_LABEL_KEYS = {
    list: 'viewer.layout.showList',
    grid: 'viewer.layout.showGrid',
    tree: 'viewer.layout.showTree',
  };

  // --- Řazení gridu (D9) — {column, dir} | null (výchozí řazení vieweru).
  // Cyklus asc → desc → výchozí; přežívá viewGroup/filtry/hledání,
  // resetuje se při přepnutí vieweru a při přechodu na list layout.
  let activeSort = $state(null);

  // Active search term used for API calls (updated after debounce)
  let activeSearch = $state('');
  // Text v poli hledání — okamžitý; do dotazu jde až `activeSearch`.
  let searchText = $state('');

  // --- Custom filters (meta.filters) ---
  // Plain objekt id → string hodnota; prázdná hodnota = filtr neaktivní
  // (klíč se maže). Definice kreslí lišta vieweru (ViewerBar) — tlačítka,
  // „+ Filtr“ a aktivní skryté filtry z prokliku; neznámé typy se
  // odfiltrují. Rozdělení do lišty, výchozí hodnoty (`default` v definici)
  // a precedence pending filtrů z open_viewer řeší utils/viewerFilters.js.
  // Filtry se nepamatují (D193) — žádný localStorage.
  let activeFilters = $state({});
  let viewerFilters = $derived(supportedFilters(meta?.filters));
  // Popisky aktivních hodnot pro tlačítka filtrů (#213 U6): `filterLabels`
  // z odpovědi `rows` (lookup, skrytý filtr z prokliku) a popisky, které
  // frontend zná z výběru (id → {value, label}) — ty mají přednost.
  let serverFilterLabels = $state({});
  let knownFilterLabels = $state({});

  // --- Strom: rozbalení (#169 D22, docs/viewer-tree.md) ---
  // treeExpanded = uložená sada rozbalených uzlů (null = nic uloženo →
  // rozbalené kořeny). Set se nikdy nemění na místě, vždy nová instance.
  // V dočasném pohledu (hledání, vlastní filtr, jiná záložka stavů) je
  // strom rozbalený celý a klikání na chevrony žije jen v treeTempExpanded
  // (null = všechno rozbalené) — nic se neukládá a po návratu platí zase
  // uložený stav.
  //
  // Fetch helpery stav rozbalení nečtou: rozbalení nikdy nespouští refetch.
  let treeExpanded = $state(null);
  let treeTempExpanded = $state(null);
  // Vybraných uzlů je víc než strop (D25) — místo stromu hláška.
  let treeTooMany = $state(false);
  let treeTempMode = $derived(isTemporaryView({
    search: activeSearch,
    viewGroup: activeViewGroup,
    defaultViewGroup: tab.fixedViewGroup ?? meta?.defaultViewGroup ?? 'active',
    filters: activeFilters,
    defaultFilters: initialFilterValues(meta?.filters, null),
  }));
  let treeExpandedView = $derived(
    treeTempMode ? treeTempExpanded : (treeExpanded ?? defaultExpanded(rows))
  );
  let treeExpandAll = $derived(treeTempMode && treeTempExpanded === null);

  // --- Detail state ---
  let selectedRowId = $state(null);
  let detail = $state(null);
  let detailToolbar = $state([]);
  let detailLoading = $state(false);
  // Právě běžící akce detailu (id) — ViewerDetail jí zablokuje tlačítko,
  // aby dvojklik nezaložil dva doklady (#92 task B U8). Nastavuje ji
  // Vystavit opravný doklad, tisk na účtenkovou tiskárnu a — přes sdílený
  // spouštěč — akce záznamu z modulů.
  let busyActionId = $state(null);
  // Sdílený spouštěč akcí (#194 D4): navigační akce, read-only náhled
  // záznamu a akce záznamu z modulů (`kind: "record_action"`, #172 D12)
  // včetně jejich dialogu a potvrzení.
  let actionHost = $state(null);

  // --- Form dialog state ---
  let formOpen = $state(false);
  let editRecordId = $state(null);
  let formDefaultData = $state({});
  // Pokud non-null, FormDialog otevírá formulář pro tuto tabulku místo
  // `meta.table`. Používá se pro custom detail akce `kind: 'open_form'`,
  // kde detail.action.target.table cílí na jinou tabulku než viewer
  // (např. alert v core_alerts_alerts otevírá form pro base_persons_persons).
  let formTable = $state(null);
  // Nenápadná informační notice v hlavičce FormDialogu (např. warning
  // DUPLICATE_IN_REGISTRY při zařazení zprávy do Spisovny). Null = nic.
  let formNotice = $state(null);

  // --- Search debounce ---
  let searchTimer = null;

  // --- Refs ---
  let listEl = $state(null);

  // --- Derived ---
  // Akce lišty jsou akce seznamu (#213 D196, D197): pevný `meta.toolbar`,
  // výběr řádku je nemění. Otevřít je aktivní jen s vybraným řádkem,
  // jehož detail akci `edit` nese — zamčený záznam ji nemá.
  let canOpenSelected = $derived(
    selectedRowId != null && (detailToolbar ?? []).some(a => a.id === 'edit')
  );
  let toolbarActions = $derived(listToolbarActions(meta?.toolbar, canOpenSelected));
  // Hlavička draweru nese akce záznamu — akce seznamu má lišta nad ním,
  // dvakrát vedle sebe být nemají.
  let drawerActions = $derived(recordToolbarActions(detailToolbar, meta?.toolbar));

  // --- Data fetching ---

  async function fetchMeta(viewerId, pendingTab = null) {
    loadingMeta = true;
    const result = await get(`/_ui/viewer/${viewerId}/meta`);
    if (result?.success) {
      meta = result.data;
      // Výchozí záložka: záložka z odkazu, jinak meta.bottomTabs.default
      // (musí být v seznamu), jinak první. Viewer bez záložek a viewer,
      // který otevírá na první neprázdné → null a filter[bottomTab] se
      // neposílá (utils/viewerTabs.js).
      activeBottomTab = initialTab(meta.bottomTabs, pendingTab);
    }
    loadingMeta = false;
  }

  /**
   * Fetch rows from the API.
   * Takes explicit parameters to avoid reading $state inside $effect.
   */
  async function fetchRowsExplicit(viewerId, search, viewGroup, bottomTab, filterValues, page, layout = 'list', sort = null, append = false) {
    if (append) {
      loadingMore = true;
    } else {
      loadingRows = true;
    }

    let path = `/_ui/viewer/${viewerId}/rows?page=${page}`;
    // layout=grid / tree jen explicitně — list query zůstává beze změny.
    // Sort má smysl jen v gridu (list má vlastní pevné řazení, strom řadí
    // server podle pořadí sourozenců). Strom se nestránkuje — server
    // `page` ignoruje a vrací hasMore: false.
    if (layout === 'grid') {
      path += '&layout=grid';
      if (sort != null) {
        path += `&sort=${encodeURIComponent(`${sort.column}:${sort.dir}`)}`;
      }
    } else if (layout === 'tree') {
      path += '&layout=tree';
    }
    // Stav seznamu (utils/viewerFilters.js): hledání, viewGroup — posílá se
    // i 'all', jinak by backend spadl na výchozí 'active' —, záložka (id je
    // pro frontend neprůhledné, interpretuje ho viewer v selectRows())
    // a filtry lišty, které backend parsuje genericky jako filter[id]=value.
    path += listStateQuery({ search, viewGroup, bottomTab, filters: filterValues });

    const result = await get(path);

    if (result?.success) {
      if (append) {
        rows = [...rows, ...result.data.rows];
      } else {
        rows = result.data.rows;
        // Footer přichází jen s page 0 (grid); list odpověď klíč nemá → null.
        footer = result.data.footer ?? null;
        listHeader = result.data.header ?? null;
        gridColumns = Array.isArray(result.data.columns) ? result.data.columns : null;
        // Strop stromu (D25) — jen odpověď layoutu tree klíč nese.
        treeTooMany = result.data.tooMany === true;
        // Popisky aktivních filtrů přicházejí jen s první stránkou.
        serverFilterLabels = result.data.filterLabels ?? {};
        // Počty záložek také (#225 D10). Dotaz bez záložky dostal aktivní
        // od serveru — první neprázdnou; kdo mezitím záložku vybral sám,
        // toho odpověď nepřepíše.
        tabCounts = countsById(result.data.bottomTabs?.counts);
        if (bottomTab == null && activeBottomTab == null) {
          activeBottomTab = activeTabAfter(bottomTabs, activeBottomTab, result.data.bottomTabs);
        }
      }
      hasMore = result.data.hasMore;
    }

    loadingRows = false;
    loadingMore = false;
  }

  /** Convenience wrapper — call from event handlers, NOT from $effect */
  function fetchRows(append = false) {
    fetchRowsExplicit(tab.viewerId, activeSearch, activeViewGroup, activeBottomTab, activeFilters, pageNumber, effectiveLayout, activeSort, append);
  }

  // `silent`: detail se načte znovu bez vyprázdnění panelu — obsah
  // (časová osa úkolu s polem pro komentář, #199 U7) zůstane připojený
  // a jen dostane nová data. Odpověď pro mezitím opuštěný záznam se zahodí.
  async function fetchDetail(id, { silent = false } = {}) {
    if (!silent) {
      detailLoading = true;
      detail = null;
      detailToolbar = meta?.toolbar ?? [];
    }

    const result = await get(`/_ui/viewer/${tab.viewerId}/detail/${id}`);

    if (silent && selectedRowId !== id) return;

    if (result?.success) {
      detail = result.data.detail;
      detailToolbar = result.data.toolbar ?? [];
    }

    if (!silent) detailLoading = false;
  }

  // Rozepsaný text v detailu (komentář úkolu, #199 U7) — hlásí ho obsah
  // detailu přes `onDirtyChange`. Přepnutí na jiný řádek a zavření draweru
  // se pak ptá (Zahodit / Zůstat); záložky, filtry a hledání se nehlídají.
  let detailDirty = $state(false);
  let pendingLeave = $state(null);

  function leaveDetail(action) {
    if (!detailDirty) {
      action();
      return;
    }
    pendingLeave = action;
  }

  function confirmLeave() {
    const action = pendingLeave;
    pendingLeave = null;
    detailDirty = false;
    action?.();
  }

  // --- Handlers ---

  function handleTabClick(viewGroup) {
    if (viewGroup === activeViewGroup) return;
    activeViewGroup = viewGroup;
    treeTempExpanded = null;
    selectedRowId = null;
    detail = null;
    pageNumber = 0;
    fetchRowsExplicit(tab.viewerId, activeSearch, viewGroup, activeBottomTab, activeFilters, 0, effectiveLayout, activeSort);
  }

  function handleBottomTabClick(tabId) {
    if (tabId === activeBottomTab) return;
    activeBottomTab = tabId;
    selectedRowId = null;
    detail = null;
    pageNumber = 0;
    fetchRowsExplicit(tab.viewerId, activeSearch, activeViewGroup, tabId, activeFilters, 0, effectiveLayout, activeSort);
  }

  // `label` = popisek hodnoty, který pole filtru zná z výběru (lookup).
  function handleFilterChange(filterId, value, label = null) {
    const next = changedValues(viewerFilters, activeFilters, filterId, value);
    if (label != null && next[filterId] != null) {
      knownFilterLabels = { ...knownFilterLabels, [filterId]: { value: next[filterId], label } };
    }
    applyFilters(next);
  }

  // „Zrušit všechny filtry“ — zpět na výchozí hodnoty z definic (deník
  // a saldokonto na aktuální rok), filtry z prokliku zmizí.
  function handleFiltersReset() {
    applyFilters(defaultValues(viewerFilters));
  }

  function applyFilters(next) {
    activeFilters = next;
    treeTempExpanded = null;
    pageNumber = 0;
    fetchRowsExplicit(tab.viewerId, activeSearch, activeViewGroup, activeBottomTab, next, 0, effectiveLayout, activeSort);
  }

  // `value` = text pole, `query` = text pro hledání bez klíčových slov
  // filtrů (#214 U5) — nedokončené `typ:f` se nehledá a nic nezahodí:
  // dotaz jde jen tehdy, když se hledaný text opravdu změnil.
  function handleSearchInput(value, query = value) {
    searchText = value;
    clearTimeout(searchTimer);
    if (query === activeSearch) return;
    searchTimer = setTimeout(() => {
      activeSearch = query;
      treeTempExpanded = null;
      selectedRowId = null;
      detail = null;
      pageNumber = 0;
      fetchRowsExplicit(tab.viewerId, query, activeViewGroup, activeBottomTab, activeFilters, 0, effectiveLayout, activeSort);
    }, 300);
  }

  // Klíčová slova použitá v poli hledání (#214 D206): hodnoty filtrů,
  // skupina stavů a zbylý text pro hledání — všechno jedním dotazem.
  // Výběr řádku zahodí jen změna stavu nebo hledaného textu, jako jindy.
  function handleSearchKeywords({ filters: changes = [], viewGroup = null, raw = '', query = '' }) {
    clearTimeout(searchTimer);
    searchText = raw;
    let next = activeFilters;
    let labels = knownFilterLabels;
    for (const change of changes) {
      next = changedValues(viewerFilters, next, change.id, change.value);
      if (change.label != null && next[change.id] != null) {
        labels = { ...labels, [change.id]: { value: next[change.id], label: change.label } };
      }
    }
    const nextViewGroup = viewGroup !== null && barViewGroups.some(g => g.id === viewGroup)
      ? viewGroup
      : activeViewGroup;
    if (nextViewGroup !== activeViewGroup || query !== activeSearch) {
      selectedRowId = null;
      detail = null;
    }
    knownFilterLabels = labels;
    activeFilters = next;
    activeViewGroup = nextViewGroup;
    activeSearch = query;
    treeTempExpanded = null;
    pageNumber = 0;
    fetchRowsExplicit(tab.viewerId, query, nextViewGroup, activeBottomTab, next, 0, effectiveLayout, activeSort);
  }

  function handleSearchClear() {
    searchText = '';
    clearTimeout(searchTimer);
    activeSearch = '';
    treeTempExpanded = null;
    selectedRowId = null;
    detail = null;
    pageNumber = 0;
    fetchRowsExplicit(tab.viewerId, '', activeViewGroup, activeBottomTab, activeFilters, 0, effectiveLayout, activeSort);
  }

  /**
   * Po výběru v buňce gridu (#225 D9): řádek se načte znovu a nahradí na
   * místě — zůstává, i když už filtru neodpovídá; seznam se načte až
   * změnou filtru, hledání nebo obnovou. Otevřený detail téhož záznamu se
   * obnoví, pokud v něm není rozepsaný text. Se stavem seznamu v dotazu
   * vrátí server i nové počty záložek (#225 D10) — mění se jen ty.
   */
  async function handleChoiceDone(row) {
    const listState = listStateQuery({
      search: activeSearch, viewGroup: activeViewGroup, bottomTab: activeBottomTab, filters: activeFilters,
    });
    const result = await get(`/_ui/viewer/${tab.viewerId}/rows/${encodeURIComponent(row.id)}?layout=grid${listState}`);
    if (result?.success && result.data?.row) {
      rows = replaceRowById(rows, result.data.row);
      if (result.data.bottomTabs?.counts) {
        tabCounts = countsById(result.data.bottomTabs.counts);
      }
      // Obsah nad seznamem se mění s počty (počet v tlačítku Schválit návrhy).
      listHeader = result.data.header ?? null;
    }
    if (row.id === selectedRowId && !detailDirty) {
      fetchDetail(row.id, { silent: true });
    }
  }

  function handleRowClick(row) {
    // Klik na už vybraný řádek by detail načetl znovu a rozepsaný text zahodil.
    if (detailDirty && row.id === selectedRowId) return;
    leaveDetail(() => {
      selectedRowId = row.id;
      fetchDetail(row.id);
    });
  }

  // Dvojklik na grid řádek → edit akce, jen pokud ji detail toolbar nabízí
  // (u read-only viewerů jako deník je toolbar prázdný — nic se nestane).
  function handleRowDblClick(row) {
    if (detailDirty && row.id === selectedRowId) return;
    leaveDetail(async () => {
      selectedRowId = row.id;
      await fetchDetail(row.id);
      if ((detailToolbar ?? []).some(a => a.id === 'edit')) {
        editRecordId = row.id;
        formOpen = true;
      }
    });
  }

  // Infinite scroll gridu — scroll detekci má ViewerGrid uvnitř, sem jde
  // jen požadavek na další stránku (stejná logika jako handleScroll listu).
  function handleGridLoadMore() {
    pageNumber += 1;
    fetchRows(true);
  }

  // Klik na sortable hlavičku gridu — cyklus asc → desc → výchozí (null);
  // jiný sloupec začíná asc. Výběr/drawer se NEruší (řazení nemění
  // identitu záznamů); footer je na pořadí nezávislý.
  function handleSortChange(colId) {
    if (activeSort?.column === colId) {
      activeSort = activeSort.dir === 'asc' ? { column: colId, dir: 'desc' } : null;
    } else {
      activeSort = { column: colId, dir: 'asc' };
    }
    pageNumber = 0;
    fetchRowsExplicit(tab.viewerId, activeSearch, activeViewGroup, activeBottomTab, activeFilters, 0, effectiveLayout, activeSort);
  }

  // Přepínač layoutů (D10): další layout v pořadí. Jen přepne stav
  // a persistuje volbu — refetch řeší stávající layout-change $effect
  // (ruční fetch = dvojí fetch).
  function handleLayoutToggle() {
    const target = layoutToggleTarget;
    if (target === effectiveLayout) return;
    if (target !== 'grid') {
      activeSort = null;
    }
    activeLayout = target;
    setViewerLayout(tab.viewerId, target);
  }

  // --- Strom: rozbalování (#169 D22) ---

  // Uloží rozbalení do paměti prohlížeče. `prune` zahodí uzly, které ve
  // stromu nejsou nebo nemají děti — jen tam, kde je vidět celý strom
  // (mimo dočasný pohled, kam se stejně neukládá).
  function saveTreeExpanded(next, prune = true) {
    const value = prune ? pruneExpanded(next, rows) : next;
    treeExpanded = value;
    setExpanded(tab.viewerId, value);
  }

  function handleTreeToggle(row) {
    if (treeTempMode) {
      // Dočasná kopie vzniká až prvním kliknutím — ze stavu „vše rozbaleno“.
      treeTempExpanded = toggleExpanded(treeTempExpanded ?? expandableIds(rows), row.id);
      return;
    }
    saveTreeExpanded(toggleExpanded(treeExpanded ?? defaultExpanded(rows), row.id));
  }

  function handleTreeExpandAll() {
    if (treeTempMode) {
      treeTempExpanded = null;
      return;
    }
    saveTreeExpanded(expandableIds(rows));
  }

  function handleTreeCollapseAll() {
    if (treeTempMode) {
      treeTempExpanded = new Set();
      return;
    }
    saveTreeExpanded(new Set());
  }

  // Rozbalí zadané uzly (cestu k řádku, řádek akce) a uloží. Bez
  // pročištění: řádek, pod kterým teprve vznikne první podřízený záznam,
  // děti ještě nemá.
  function expandTreeNodes(ids) {
    if (!isTree || ids.length === 0) return;
    if (treeTempMode) {
      if (treeTempExpanded !== null) {
        treeTempExpanded = withExpanded(treeTempExpanded, ids);
      }
      return;
    }
    const current = treeExpanded ?? defaultExpanded(rows);
    const next = withExpanded(current, ids);
    if (next !== current) {
      saveTreeExpanded(next, false);
    }
  }

  // Výběr řádku, který je schovaný pod sbaleným předkem (otevření záznamu
  // odjinud), rozbalí cestu k němu.
  function revealTreeRow(id) {
    expandTreeNodes(ancestorIds(rows, id));
  }

  // Akce, která zakládá podřízený záznam (preset nese sloupec rodiče
  // stromu), rozbalí svůj řádek — nový záznam je po uložení vidět. Platí
  // pro „+“ na řádku i pro tutéž akci v detailu.
  function expandTreeRowForAction(action) {
    const target = action?.target ?? {};
    const parentColumn = meta?.tree?.parentColumn;
    if (!isTree || !parentColumn || target.table !== meta?.table) return;
    const parentId = target.preset?.[parentColumn];
    if (parentId == null || !rows.some(r => r.id === parentId)) return;
    expandTreeNodes([...ancestorIds(rows, parentId), parentId]);
  }

  // Akce řádku stromu („+“) a gridu (tlačítko na konci řádku) — stejný
  // formát jako akce detailu, ale nezávisí na výběru: řádek akce vybraný
  // být nemusí a výběr se nemění. Co není formulář, provede sdílený
  // spouštěč akcí (akce záznamu s dialogem, navigace).
  async function handleRowAction(row) {
    const action = row?.rowAction;
    if (!action) return;
    if (action.kind === 'open_form') {
      openFormFromAction(action);
      return;
    }
    if (await actionHost?.run(action)) return;
    console.warn('Unknown row action', action);
  }

  // Formulář podle akce `kind: 'open_form'` (akce detailu i řádku stromu).
  function openFormFromAction(action) {
    const target = action.target ?? {};
    if (!target.table) return;
    expandTreeRowForAction(action);
    formTable = target.table;
    editRecordId = target.mode === 'edit' ? (target.id ?? null) : null;
    formDefaultData = target.preset ?? {};
    formOpen = true;
  }

  function handleDrawerClose() {
    leaveDetail(() => {
      selectedRowId = null;
      detail = null;
    });
  }

  function handleScroll() {
    if (!listEl || !hasMore || loadingMore || loadingRows) return;
    const { scrollTop, scrollHeight, clientHeight } = listEl;
    if (scrollHeight - scrollTop - clientHeight < 100) {
      pageNumber += 1;
      fetchRowsExplicit(tab.viewerId, activeSearch, activeViewGroup, activeBottomTab, activeFilters, pageNumber, effectiveLayout, activeSort, true);
    }
  }

  // Náhled tisku záznamu (detail akce print) — { printId, recordId, languages } | null.
  let printPreview = $state(null);
  // Neúspěšný tisk na účtenkovou tiskárnu — otevírá dialog s důvodem.
  let printJobFailure = $state(null);
  // Dialog odeslání záznamu e-mailem (akce `send`): { printId, recordId }.
  let sendDialog = $state(null);

  // --- Registry import wizard state ---
  let registryWizardOpen = $state(false);

  // --- Reanalyze dialog state ---
  let reanalyzeDialogOpen = $state(false);
  let reanalyzeProfileNdx = $state('');
  let reanalyzeProfiles = $state([]);
  let reanalyzeSubmitting = $state(false);

  // Import bankovního výpisu (akce import_statement)
  let importInProgress = $state(false);
  let importFileInput = $state(null);

  // Nastavení hesla SMTP senderu (detail akce setPassword)
  let passwordDialogOpen = $state(false);
  let passwordSubmitting = $state(false);

  // Odpisy majetku za období (toolbar i detail akce depreciation_run;
  // detail posílá target.assetId = jen jedna karta)
  let depreciationRunOpen = $state(false);
  let depreciationRunAssetId = $state(null);

  function openDepreciationRun(assetId = null) {
    depreciationRunAssetId = assetId;
    depreciationRunOpen = true;
  }

  function handleDepreciationRunDone(result) {
    alert(t('assets.depreciationRun.done', { count: result?.count ?? 0, total: formatAmount(result?.total ?? 0) }));
    refreshAfterAction();
  }

  function handleToolbarAction(actionId) {
    if (actionId === 'create') {
      editRecordId = null;
      // Per-type viewery exponují newRecordDefaults (např. doc_type). Přes ně
      // se slijí výchozí hodnoty aktivní spodní záložky (číselná řada,
      // šanon…) — o významu záložky ví jen server, frontend jen slévá.
      const activeTab = bottomTabs.find(bt => bt.id === activeBottomTab);
      formDefaultData = {
        ...(meta?.newRecordDefaults ?? {}),
        ...(activeTab?.newRecordDefaults ?? {}),
      };
      formOpen = true;
    } else if (actionId === 'edit' && selectedRowId != null) {
      editRecordId = selectedRowId;
      formOpen = true;
    } else if (actionId === 'import_from_registry') {
      registryWizardOpen = true;
    } else if (actionId === 'import_statement') {
      importFileInput?.click();
    } else if (actionId === 'depreciation_run') {
      openDepreciationRun(null);
    } else if (actionId === 'runDue') {
      handleRunDue();
    } else {
      // Navigační akce lišty (#225 D9): viewer ji posílá s `kind`
      // (`open_page`, `open_viewer`…) a provede ji sdílený spouštěč akcí —
      // odkaz ze seznamu Položky map zpět na stránku Převod dat.
      const action = (meta?.toolbar ?? []).find(a => a.id === actionId);
      if (action && NAV_ACTION_KINDS.includes(action.kind)) actionHost?.run(action);
    }
  }

  // --- Zařazení zprávy do Spisovny (akce detailu fileToRegistry) ---
  let fileToRegistryInProgress = $state(false);

  async function handleFileToRegistry() {
    if (selectedRowId == null || fileToRegistryInProgress) return;
    fileToRegistryInProgress = true;
    try {
      const result = await fileFromMessage(selectedRowId);
      if (!result?.success) {
        alert(t('viewer.fileToRegistry.failed', { msg: translateError(result?.error) }));
        return;
      }
      const { id, warning } = result.data ?? {};
      // Otevřít FormDialog nad novým Konceptem Spisovny (jiná tabulka než
      // viewer — stejný vzor jako custom akce open_form). Duplicitní příloha
      // ve Spisovně se ukáže jako nenápadná notice v dialogu, neblokuje.
      formTable = 'base_registry_documents';
      editRecordId = id ?? null;
      formDefaultData = {};
      formNotice = warning?.code === 'DUPLICATE_IN_REGISTRY'
        ? t('viewer.fileToRegistry.duplicate')
        : null;
      formOpen = true;
      // Zpráva mezitím přešla do Hotovo + dostala vazbu target_* — refetch.
      refreshAfterAction();
    } finally {
      fileToRegistryInProgress = false;
    }
  }

  let runDueInProgress = $state(false);

  async function handleRunDue() {
    if (runDueInProgress) return;
    runDueInProgress = true;
    try {
      const result = await runDueAlertChecks();
      if (!result?.success) {
        alert(translateError(result?.error) || 'Alerts run failed');
        return;
      }
      const d = result.data ?? {};
      if (d.checksRun === 0) {
        alert('Žádné kontroly nejsou naplánované ke spuštění.');
      } else {
        const parts = [
          `Spuštěno ${d.checksRun} kontrol`,
          `${d.totalFindings} nálezů (${d.newFindings} nových)`,
        ];
        if ((d.stats?.error ?? 0) > 0) parts.push(`${d.stats.error} chyba`);
        alert(parts.join(', '));
      }
      // Refresh rows so any newly created alerts appear.
      pageNumber = 0;
      fetchRowsExplicit(tab.viewerId, activeSearch, activeViewGroup, activeBottomTab, activeFilters, 0, effectiveLayout, activeSort);
      if (selectedRowId != null) {
        fetchDetail(selectedRowId);
      }
    } finally {
      runDueInProgress = false;
    }
  }

  async function handleImportStatementFile(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file || importInProgress) return;
    importInProgress = true;
    try {
      const result = await importStatement(file);
      if (!result?.success) {
        alert(translateError(result?.error) || 'Import výpisu selhal');
        return;
      }
      const d = result.data ?? {};
      const parts = [
        `Vytvořeno ${d.created ?? 0} transakcí`,
        `přeskočeno ${d.skipped ?? 0}`,
      ];
      const errs = (d.statements ?? []).filter((s) => s.error).map((s) => s.error);
      if (errs.length > 0) parts.push('chyby: ' + errs.join('; '));
      alert(parts.join(', '));
      refreshAfterAction();
    } finally {
      importInProgress = false;
    }
  }

  async function submitReanalyze() {
    if (selectedRowId == null || reanalyzeSubmitting) return;
    reanalyzeSubmitting = true;
    try {
      const body = {};
      if (reanalyzeProfileNdx !== '' && Number(reanalyzeProfileNdx) > 0) {
        body.profile_override_ndx = Number(reanalyzeProfileNdx);
      }
      const result = await post(`/_mail/messages/${selectedRowId}/reanalyze`, body);
      if (result?.success) {
        reanalyzeDialogOpen = false;
        // Refresh detail i list — zpráva mohla změnit stav
        pageNumber = 0;
        fetchRowsExplicit(tab.viewerId, activeSearch, activeViewGroup, activeBottomTab, activeFilters, 0, effectiveLayout, activeSort);
        fetchDetail(selectedRowId);
      } else {
        alert(t('viewer.reanalyze.failed', { msg: translateError(result?.error) }));
      }
    } finally {
      reanalyzeSubmitting = false;
    }
  }

  function closeReanalyzeDialog() {
    if (reanalyzeSubmitting) return;
    reanalyzeDialogOpen = false;
  }

  async function submitSetPassword(password) {
    if (selectedRowId == null || passwordSubmitting) return;
    passwordSubmitting = true;
    try {
      const result = await post(`/_mail/senders/${selectedRowId}/password`, { password });
      if (result?.success) {
        passwordDialogOpen = false;
        refreshAfterAction();
      } else {
        alert(t('viewer.detail.setPasswordFailed', { msg: translateError(result?.error) }));
      }
    } finally {
      passwordSubmitting = false;
    }
  }

  function closePasswordDialog() {
    if (passwordSubmitting) return;
    passwordDialogOpen = false;
  }

  function handleRegistryWizardClose() {
    registryWizardOpen = false;
  }

  function handleRegistryWizardSaved(personId) {
    // Refresh the list so the new record appears, and focus it. The list
    // is sorted by docState/name, so the new record may not be at the top
    // — fetchDetail still highlights it in the detail panel even if it's
    // scrolled out of view.
    pageNumber = 0;
    fetchRowsExplicit(tab.viewerId, activeSearch, activeViewGroup, activeBottomTab, activeFilters, 0, effectiveLayout, activeSort);
    if (personId != null) {
      selectedRowId = personId;
      fetchDetail(personId);
    }
  }

  function handleDetailRefresh(opts = undefined) {
    if (selectedRowId != null) {
      fetchDetail(selectedRowId, { silent: opts?.silent === true });
      // Také refresh list — apply/reject mohlo přepnout stav zprávy 30→40
      pageNumber = 0;
      fetchRowsExplicit(tab.viewerId, activeSearch, activeViewGroup, activeBottomTab, activeFilters, 0, effectiveLayout, activeSort);
    }
  }

  function refreshAfterAction() {
    pageNumber = 0;
    fetchRowsExplicit(tab.viewerId, activeSearch, activeViewGroup, activeBottomTab, activeFilters, 0, effectiveLayout, activeSort);
    if (selectedRowId != null) {
      // Akce záznamu (Přeřadit) nesmí zahodit rozepsaný komentář.
      fetchDetail(selectedRowId, { silent: detailDirty });
    }
  }

  async function handleDetailAction(actionId, action, value) {
    if (selectedRowId == null) return;
    const recordId = selectedRowId;

    // Vestavěné alerts akce — identifikujeme podle id. Záměrně neřešíme
    // viewer/tabulku: id je sdílený slovník („snooze", „dismiss", „recheck",
    // „unsnooze") a jiný viewer ho zatím nepoužívá. Až bude víc konzumentů
    // se stejnými id, přesuneme dispatch na backend přes action.kind/target.
    if (actionId === 'snooze') {
      if (!value) return;
      const result = await snoozeAlert(recordId, value);
      if (result?.success) refreshAfterAction();
      else alert(translateError(result?.error));
      return;
    }
    if (actionId === 'dismiss') {
      const result = await dismissAlert(recordId);
      if (result?.success) refreshAfterAction();
      else alert(translateError(result?.error));
      return;
    }
    if (actionId === 'unsnooze') {
      const result = await unsnoozeAlert(recordId);
      if (result?.success) refreshAfterAction();
      else alert(translateError(result?.error));
      return;
    }
    // Došlá pošta — akce zprávy (#213 D197: z horní lišty do detailu).
    // Znovu analyzovat otevře dialog s profily z `action.meta.profiles`.
    if (actionId === 'reanalyze') {
      reanalyzeProfiles = action?.meta?.profiles ?? [];
      reanalyzeProfileNdx = '';
      reanalyzeDialogOpen = true;
      return;
    }
    if (actionId === 'fileToRegistry') {
      handleFileToRegistry();
      return;
    }
    if (actionId === 'recheck') {
      const checkId = action.meta?.checkId;
      if (!checkId) return;
      const result = await runAlertCheck(checkId);
      if (result?.success) refreshAfterAction();
      else alert(translateError(result?.error));
      return;
    }
    // Tisk záznamu (generická akce z registru tisků, docs/prints.md):
    // jeden tisk = tlačítko s target.printId, víc tisků = dropdown, kde
    // hodnota položky je id tisku. Otevře náhled PDF; target.languages
    // jsou jazyky tisku pro přepínač v náhledu.
    if (actionId === 'print') {
      const printId = value ?? action.target?.printId;
      if (printId) printPreview = { printId, recordId, languages: action.target?.languages ?? [] };
      return;
    }
    // Tisk na účtenkovou tiskárnu (#177 U40, docs/prints.md kap. 14): stejný
    // tvar akce jako Tisk, ale místo náhledu vzniká tisková úloha a jde přes
    // most na tiskárnu. Akci posílá generický háček jádra jako `print`
    // a `send`, ne modul — proto je mezi pevnými id, i když jsou jinak
    // uzavřený seznam.
    if (actionId === 'printPos') {
      const printId = value ?? action.target?.printId;
      if (!printId || busyActionId !== null) return;
      busyActionId = actionId;
      try {
        const result = await submitPrintJob({ kind: 'print', printId, recordId });
        if (result.ok) {
          noticeStore.show(t(printJobSuccessKey('print')), { level: 'success' });
        } else {
          printJobFailure = result;
        }
      } finally {
        busyActionId = null;
      }
      return;
    }
    // Odeslat (docs/prints.md → Odesílání): stejný tvar akce jako Tisk —
    // jeden odesílatelný tisk = tlačítko, víc = dropdown. Otevře dialog
    // s návrhem odeslání.
    if (actionId === 'send') {
      const printId = value ?? action.target?.printId;
      if (printId) sendDialog = { printId, recordId };
      return;
    }
    // Přeúčtovat doklad (DocsHeadsViewer, doklad ve stavu 40). Success
    // zahrnuje i výsledek „zaúčtováno s chybami" — refresh detailu ukáže
    // banner v tabu Zaúčtování.
    if (actionId === 'reaccount') {
      const result = await reaccountDocument(recordId);
      if (result?.success) refreshAfterAction();
      else alert(translateError(result?.error));
      return;
    }
    // Přeúčtovat bankovní transakci (BankTransactionsViewer, stav 40) —
    // jiný endpoint/payload než doklad. Success vč. „zaúčtováno s chybami".
    if (actionId === 'reaccountTransaction') {
      const result = await reaccountTransaction(recordId);
      if (result?.success) refreshAfterAction();
      else alert(translateError(result?.error));
      return;
    }
    // Přepočítat snapshot podání DPH (FilingsViewer, koncept ve stavu 10).
    // Doménová chyba sestavení (kód DPH bez mapování) přijde jako 422 —
    // uživatel ji musí vidět, snapshot zůstane nezměněný.
    if (actionId === 'recomposeFiling') {
      const result = await recomposeFiling(recordId);
      if (result?.success) refreshAfterAction();
      else alert(translateError(result?.error));
      return;
    }
    // Načíst hlavičku podání znovu z profilu podatele (FilingsViewer,
    // koncept ve stavu 10). Přepíše i ruční úpravy v tabu Hlavička, proto
    // potvrzení; přepočet snapshotu hlavičku schválně nechává být.
    if (actionId === 'reloadFilingHeader') {
      if (!confirm(t('viewer.detail.reloadFilingHeaderConfirm'))) return;
      const result = await reloadFilingHeader(recordId);
      if (result?.success) refreshAfterAction();
      else alert(translateError(result?.error));
      return;
    }
    // Vyrobit soubory podání pro daňový portál (FilingsViewer). Chyby
    // hlavičky přijdou jako 422 se seznamem polí — uživatel je doplní ve
    // formuláři, proto se vypisují i s názvem pole. Hotové soubory jsou
    // v záložce Přílohy.
    if (actionId === 'generateFilingFiles') {
      const result = await generateFilingFiles(recordId);
      if (result?.success) {
        const names = (result.data?.files ?? []).map((f) => f.name).join(', ');
        const warnings = result.data?.warnings ?? [];
        alert(
          t('viewer.detail.filingFilesCreated', { names })
          + (warnings.length ? `\n\n${warnings.join('\n')}` : ''),
        );
        refreshAfterAction();
      } else {
        const details = result?.error?.details ?? [];
        alert(
          translateError(result?.error)
          + (details.length ? `\n\n${details.map((d) => `• ${d.message}`).join('\n')}` : ''),
        );
      }
      return;
    }
    // Zaúčtovat podané přiznání DPH (FilingsViewer, #55 D28–D31): služba
    // založí účetní doklad jako koncept — po úspěchu se otevře rovnou ve
    // formuláři, uživatel ho zkontroluje a uzavře. Varování (chybějící
    // správce daně) se ukážou před otevřením; odmítnutí (živý doklad,
    // chybějící účet, zámek měsíce) přijde jako 422 s detaily.
    if (actionId === 'accountFiling') {
      const result = await accountFiling(recordId);
      if (result?.success) {
        const warnings = result.data?.warnings ?? [];
        alert(t('viewer.detail.filingAccounted') + (warnings.length ? `\n\n${warnings.join('\n')}` : ''));
        refreshAfterAction();
        const docId = result.data?.docId ?? null;
        if (docId != null) {
          formTable = 'docs_core_heads';
          editRecordId = docId;
          formDefaultData = {};
          formOpen = true;
        }
      } else {
        const details = (result?.error?.details ?? []).filter((d) => d.code !== 'existing');
        alert(
          translateError(result?.error)
          + (details.length ? `\n\n${details.map((d) => `• ${d.message}`).join('\n')}` : ''),
        );
      }
      return;
    }
    // Vystavit opravný doklad (#92 D6, task B U8, DocsHeadsViewer): služba
    // založí koncept s převrácenými řádky, odkazem na původní fakturu, datem
    // plnění a kurzem původního dokladu — po úspěchu se obnoví detail (sekce
    // Opravné doklady) a koncept se otevře ve formuláři, kde uživatel upraví
    // řádky a doplní důvod opravy. Tlačítko je po dobu volání zablokované.
    // Odmítnutí (jiný typ / stav, chyby applieru) přijde jako 422 s detaily.
    if (actionId === 'createCorrectiveDoc') {
      if (busyActionId !== null) return;
      busyActionId = actionId;
      let result;
      try {
        result = await createCorrectiveDoc(recordId);
      } finally {
        busyActionId = null;
      }
      const docId = createdDocId(result);
      if (docId != null) {
        refreshAfterAction();
        formTable = 'docs_core_heads';
        editRecordId = docId;
        formDefaultData = {};
        formOpen = true;
      } else {
        alert(errorText(result, translateError));
      }
      return;
    }
    // Zamknout / odemknout instanci tvrzení DPH (#55 D25) — z detailu
    // instance (ReportPeriodsViewer) i podaného podání (FilingsViewer,
    // „Uzamknout tvrzení"); id instance nese action.target.periodId.
    // Potvrzení odemknutí řeší ViewerDetail přes action.confirm.
    if (actionId === 'lockReportPeriod' || actionId === 'unlockReportPeriod') {
      const periodId = action.target?.periodId ?? recordId;
      const result = await lockReportPeriod(periodId, actionId === 'lockReportPeriod');
      if (result?.success) {
        refreshAfterAction();
      } else {
        const details = result?.error?.details ?? [];
        alert(
          translateError(result?.error)
          + (details.length ? `\n\n${details.map((d) => `• ${d.message}`).join('\n')}` : ''),
        );
      }
      return;
    }
    // Nastavit heslo SMTP senderu (SendersViewer) — dialog, plaintext jde
    // jen na dedikovaný endpoint; sloupec je sensitive, CRUD ho nevidí.
    if (actionId === 'setPassword') {
      passwordDialogOpen = true;
      return;
    }
    // Odepsat (AssetsViewer) — dialog Odpisy za období jen pro tuto kartu.
    if (actionId === 'depreciation_run') {
      openDepreciationRun(action?.target?.assetId ?? recordId);
      return;
    }
    // Smazat pravidlo štítku (TagRulesViewer) — bezstavová tabulka bez
    // koše, hard DELETE přes generický CRUD; unique(IČO) nesmí blokovat
    // budoucí re-learning (content-tag-ui D28).
    if (actionId === 'deleteTagRule') {
      if (!confirm(t('viewer.detail.deleteTagRuleConfirm'))) return;
      const result = await del(`/core_exchange_tag_rules/${recordId}`);
      if (result?.success) {
        selectedRowId = null;
        pageNumber = 0;
        fetchRowsExplicit(tab.viewerId, activeSearch, activeViewGroup, activeBottomTab, activeFilters, 0, effectiveLayout, activeSort);
      } else {
        alert(translateError(result?.error));
      }
      return;
    }

    // Custom akce — generická obsluha podle kind.
    if (action.kind === 'open_form') {
      openFormFromAction(action);
      return;
    }
    // Výběr záznamu téhož vieweru (#169 D26 — Podřízená místa v detailu):
    // je-li v načtených řádcích, vybere se (strom odkryje cestu) a detail
    // se přepne na něj — žádný modal nad drawerem. Pojistka: záznam mezi
    // řádky není (jiná záložka stavů, stránkování seznamu) → read-only
    // náhled jako open_detail se stejným targetem.
    if (action.kind === 'select_row') {
      const target = action.target ?? {};
      if (target.recordId == null) return;
      if (target.viewerId === tab.viewerId && rows.some(r => r.id === target.recordId)) {
        revealTreeRow(target.recordId);
        selectedRowId = target.recordId;
        fetchDetail(target.recordId);
        return;
      }
      actionHost?.openDetail(target);
      return;
    }
    // Ostatní druhy provede sdílený spouštěč akcí (#194 D4):
    //   - navigace: `open_viewer` (i s chipem a filtry cílového vieweru —
    //     saldokonto → „Pohyby případu"), `open_report` s parametry (alert
    //     nesouladu evidence majetku), `open_panel`, `open_page`,
    //   - `open_detail`: read-only náhled jiného záznamu v modalu (odkaz na
    //     doklad z tabulky detailu) — uživatel zůstává ve vieweru,
    //   - `record_action`: akce záznamu s obsluhou v modulu (#172 D12–D14).
    //     Nové akce detailu jdou už jen touto cestou (D19); pevná id výše
    //     jsou uzavřený seznam.
    if (await actionHost?.run(action)) return;

    console.warn('Unknown detail action', actionId, action);
  }

  function handleFormClose() {
    // Formulář odeslané zprávy (otevřený ze sekce Odeslaná pošta u záznamu)
    // mění stav transportu i mimo Uložit (Odeslat znovu) — detail záznamu
    // se po zavření načte znovu.
    if (formTable === 'core_mail_sent_messages' && selectedRowId != null) {
      fetchDetail(selectedRowId);
    }
    formOpen = false;
    editRecordId = null;
    formTable = null;
    formDefaultData = {};
    formNotice = null;
  }

  function handleFormSaved(record, info) {
    // Formulář, který se po založení zavírá (`close_on_create`, #199 U11):
    // nový záznam tabulky vieweru se rovnou vybere a ukáže se jeho detail.
    // Jiné formuláře otevřené z vieweru (formTable) výběr nemění.
    const previousRowId = selectedRowId;
    if (info?.wasNew && info?.closeOnCreate && record?.id != null
      && (formTable == null || formTable === meta?.table)) {
      selectedRowId = record.id;
    }
    pageNumber = 0;
    fetchRowsExplicit(tab.viewerId, activeSearch, activeViewGroup, activeBottomTab, activeFilters, 0, effectiveLayout, activeSort);
    if (selectedRowId != null) {
      // Rozepsaný text v detailu téhož záznamu přežije jen tiché načtení.
      fetchDetail(selectedRowId, { silent: detailDirty && selectedRowId === previousRowId });
    }
    // formTable/formDefaultData se NEresetují tady. Formulář může po Uložit
    // zůstat otevřený a tyto props ho parametrizují — přepisování `formDefaultData = {}`
    // tvoří novou object referenci, která spouští re-run `$effect`u v `FormEditor`u
    // a v kombinaci s probíhajícím `loadForm(table, newId)` způsobuje race condition
    // (form se vynuluje na prázdný nový záznam). Reset proběhne až v handleFormClose.
    // Viz docs/edit-forms.md sekce 19.
  }

  // --- Focus v hledání (#215 D210–D215) ---
  // Lišta vieweru a pořadí inicializace — obojí nereaktivní: čte se jen
  // v obsluze události a po `await`, nikdy v šabloně ani v $effectu.
  let barRef = null;
  let initSeq = 0;

  /**
   * Viewer otevřený navigací dá focus do hledání — až po načtení meta
   * a vykreslení lišty, a jen když uživatel mezitím neklikl jinam, není
   * otevřená vrstva a zařízení není jen dotykové (D213, D214). Podmínky
   * se čtou v okamžiku focusu, ne při navigaci. `seq` zahodí odpověď
   * navigace, kterou už nahradila další.
   */
  async function focusSearchAfterOpen(seq) {
    await tick();
    if (seq !== initSeq) return;
    const allowed = shouldAutoFocusSearch({
      pending: true,
      touchOnly: isTouchOnly(),
      activeElement: document.activeElement,
      hasLayer: hasBlockingLayer(),
    });
    if (allowed) barRef?.focusSearch({ silent: true });
  }

  // Okamžitý požadavek na focus (#215, proklik): táž položka se znovu
  // ukázala bez inicializace — sekce wild shellu po AI záložce. Reaguje jen na změnu čísla po mountu; viewer bez meta
  // (ještě se načítá) focus dostane z hintu inicializace.
  let seenSearchFocusRequest = untrack(() => navigationStore.searchFocusRequest);
  $effect(() => {
    const request = navigationStore.searchFocusRequest;
    if (request === seenSearchFocusRequest) return;
    seenSearchFocusRequest = request;
    if (untrack(() => meta) == null) return;
    focusSearchAfterOpen(initSeq);
  });

  // Zkratka `/` skočí do hledání odkudkoli ve vieweru (D215). Posluchač má
  // jen vykreslený viewer; viewer skrytý pod záložkou AI wild shellu focus
  // nedostane (`focusSearch` vrátí false) a stisk nechá být. `preventDefault`
  // zastaví rychlé hledání Firefoxu i vepsání znaku do pole.
  $effect(() => {
    function onKeyDown(e) {
      if (!isSearchShortcut(e, document.activeElement) || hasBlockingLayer()) return;
      if (barRef?.focusSearch()) e.preventDefault();
    }
    document.addEventListener('keydown', onKeyDown);
    return () => document.removeEventListener('keydown', onKeyDown);
  });

  // Re-initialize ONLY when the navigation item changes.
  // IMPORTANT: this $effect must not read any $state other than the tab
  // props on the next lines. Trackuje IDENTITU POLOŽKY (tab.id), ne jen
  // tab.viewerId — dvě sidebar položky můžou sdílet viewer (Pohledávky /
  // Závazky nad economy.accbal.ledger, liší se jen fixedViewGroup)
  // a přepnutí mezi nimi musí viewer reinicializovat.
  $effect(() => {
    void tab.id;
    const viewerId = tab.viewerId;
    const fixedViewGroup = tab.fixedViewGroup ?? null;

    // Reset all state
    meta = null;
    rows = [];
    selectedRowId = null;
    detail = null;
    detailToolbar = [];
    activeSearch = '';
    searchText = '';
    clearTimeout(searchTimer);
    // Pre-meta placeholder — bez meta se tlačítko stavu nekreslí; skutečný
    // default (meta.defaultViewGroup) se nastaví po fetchMeta() níže.
    activeViewGroup = 'active';
    activeBottomTab = null;
    tabCounts = null;
    activeFilters = {};
    serverFilterLabels = {};
    knownFilterLabels = {};
    pageNumber = 0;
    hasMore = false;
    activeLayout = 'list';
    activeSort = null;
    footer = null;
    listHeader = null;
    gridColumns = null;
    treeExpanded = null;
    treeTempExpanded = null;
    treeTooMany = false;
    // Sentinel: init nového vieweru běží — layout-change $effect nesmí
    // střílet, dokud fetchMeta().then nenastaví prevLayout.
    prevLayout = null;

    // Vyzvedneme pending record (z dashboard widget klikání) — pokud existuje,
    // po načtení řádků nastavíme selectedRowId a fetchneme detail. Konzumace
    // hned vrátí store do nuly, aby se efekt neaplikoval podruhé.
    //
    // POZOR: consumePendingRecordId() čte i zapisuje $state pendingRecordId.
    // Bez untrack() by se tím pendingRecordId stal závislostí tohoto $effectu
    // a jeho zápis na null by efekt znovu naplánoval — re-run by přepsal
    // activeViewGroup zpět na 'active', takže přepnutí na záložku „Vše" by se
    // potichu ztratilo (hledání ve „Vše" vracelo jen aktivní záznamy).
    // untrack() drží efekt závislý jen na tab.viewerId, jak slibuje komentář
    // výše. Stejný vzor jako FormEditor.svelte.
    const pendingRecord = untrack(() => navigationStore.consumePendingRecordId());

    // Pending viewGroup (digest karta → tab Archiv) — stejný jednorázový
    // kontrakt a untrack() důvody jako pendingRecord výše.
    const pendingViewGroup = untrack(() => navigationStore.consumePendingViewGroup());
    if (pendingViewGroup != null) {
      activeViewGroup = pendingViewGroup;
    }

    // Pending custom filtry (akce open_viewer s `filters`) — předvyplní
    // panel filtrů a jdou do prvního fetche; stejný jednorázový kontrakt.
    // Slévají se s výchozími hodnotami filtrů až po fetchMeta() níže
    // (defaulty zná jen meta); pending vítězí.
    const pendingFilters = untrack(() => navigationStore.consumePendingFilters());

    // Pending layout (akce open_viewer s `target.layout`, #225 D9) — viewer
    // se otevře v daném layoutu; uložená volba uživatele se nemění.
    const pendingLayout = untrack(() => navigationStore.consumePendingLayout());

    // Pending záložka (akce open_viewer s `target.tab`, #225 D10) — stejný
    // jednorázový kontrakt; záložku, kterou viewer nemá, ignoruje.
    const pendingTab = untrack(() => navigationStore.consumePendingTab());

    // Hint focusu do hledání (#215) — nastaví ho jen navigace (sidebar,
    // paleta, menu Nastavení, záložka wild shellu), ne proklik ani návrat;
    // stejný jednorázový kontrakt a untrack() důvody jako pendingRecord.
    const pendingSearchFocus = untrack(() => navigationStore.consumePendingSearchFocus());
    const seq = ++initSeq;

    // Sequence: meta first (sets activeBottomTab from bottomTabs), then rows
    // with that filter, then optional pending-record detail.
    fetchMeta(viewerId, pendingTab).then(() => {
      if (pendingSearchFocus) focusSearchAfterOpen(seq);
      // Efektivní layout pro initial fetch. Čtení meta/isMobile tady už
      // netrackuje ($effect trackuje jen synchronní čtení), ale isMobile
      // bereme přes untrack pro jistotu konzistence s disciplínou souboru.
      // prevLayout se nastavuje PŘED activeLayout — až derived
      // effectiveLayout přepočítá a layout-change $effect se probudí,
      // uvidí shodu a neudělá druhý fetch.
      const isMobile = untrack(() => layoutStore.isMobile);
      const layouts = untrack(() => meta)?.layouts ?? [];
      // Persistovaná volba (toggle, D10) má přednost před defaultLayout;
      // hodnota mimo meta.layouts se ignoruje.
      const persisted = getViewerLayout(viewerId);
      const chosenLayout = pendingLayout !== null && layouts.includes(pendingLayout)
        ? pendingLayout
        : persisted !== null && layouts.includes(persisted)
          ? persisted
          : (untrack(() => meta)?.defaultLayout ?? 'list');
      const layout = effectiveLayoutOf(chosenLayout, layouts, isMobile);
      prevLayout = layout;
      activeLayout = chosenLayout;
      // Uložené rozbalení stromu (null = nic uloženo → rozbalené kořeny).
      treeExpanded = getExpanded(viewerId);

      // Výchozí viewGroup zná až meta — docState viewery vrací 'active',
      // datové (LedgerViewer) kód první skupiny. Fixní skupina ze sidebar
      // položky přebíjí všechno (položka je napevno filtrovaná), jinak má
      // přednost pendingViewGroup (digest karta → tab Archiv). Stejnou
      // hodnotou nastavíme i activeViewGroup — všechny další fetche
      // (hledání, filtry, refresh) ji pak posílají samy; u fixní skupiny
      // ji nemá jak změnit ani uživatel (chip lišta je skrytá).
      const viewGroup = fixedViewGroup
        ?? pendingViewGroup
        ?? untrack(() => meta)?.defaultViewGroup
        ?? 'active';
      activeViewGroup = viewGroup;

      // Počáteční filtry = výchozí hodnoty z meta.filters (`default`)
      // přepsané pending filtry z akce open_viewer (pending > default).
      // Předáváme lokální hodnotu, protože tento $effect nesmí číst jiný
      // $state než tab.viewerId.
      const filters = initialFilterValues(untrack(() => meta)?.filters, pendingFilters);
      activeFilters = filters;
      fetchRowsExplicit(viewerId, '', viewGroup, activeBottomTab, filters, 0, layout).then(() => {
        if (pendingRecord != null) {
          selectedRowId = pendingRecord;
          // Ve stromu může být řádek schovaný pod sbaleným předkem.
          revealTreeRow(pendingRecord);
          fetchDetail(pendingRecord);
        }
      });
    });
  });

  // Změna efektivního layoutu po initu (v F1 jen resize přes mobile
  // breakpoint; v F2 přibude toggle). Tvary řádků layoutů se liší →
  // reset stránkování + výběru a refetch. Čte JEN effectiveLayout;
  // prevLayout je ne-reaktivní guard proti dvojímu fetchi při mountu
  // (init fetch jde z tab-change $effectu výše).
  $effect(() => {
    const layout = effectiveLayout;
    if (prevLayout === null || layout === prevLayout) {
      return;
    }
    prevLayout = layout;
    untrack(() => {
      // List má vlastní pevné řazení a strom pořadí sourozenců — sort
      // patří jen gridu (D9).
      if (layout !== 'grid') {
        activeSort = null;
      }
      selectedRowId = null;
      detail = null;
      pageNumber = 0;
      // Řádky starého layoutu mají jiný tvar — do příchodu nových se
      // ukáže načítání, ne řádky nakreslené cizí komponentou.
      rows = [];
      treeTooMany = false;
      fetchRowsExplicit(tab.viewerId, activeSearch, activeViewGroup, activeBottomTab, activeFilters, 0, layout, activeSort);
    });
  });

  // Měření šířky vieweru (#133 D58). Sleduje se .shpd-viewer__body — má
  // šířku seznamu + detailu a přepnutí ji nemění (drawer je position:
  // fixed, seznam přes celou šířku zabere místo detail panelu), takže na
  // hraně nic nekmitá a hystereze není potřeba.
  //
  // První měření je synchronní v efektu: efekt běží po připojení DOM, ale
  // před vykreslením, takže se detail panel vedle seznamu v úzkém vieweru
  // nemihne. (Alternativa „detail do prvního měření nevykreslovat“ by
  // přidala třetí stav a v širokém vieweru by problikla opačně.)
  //
  // Šířka se přepočítává na rem při KAŽDÉM měření — písmo prohlížeče se
  // může změnit; s ním se mění i šířka sidebaru v rem, takže observer
  // vystřelí. Šířka 0 (element bez rozměru) se ignoruje, zůstává poslední
  // stav. Čte jen isMobile a bodyEl; na mobilu se neměří (bez změřené
  // šířky viewer úzký není a detailInDrawer je tam false tak jako tak).
  //
  // Měří se bez ohledu na layout — změřená šířka (bodyWidth) je i horní
  // mez šířky draweru, a ten má grid vždy.
  $effect(() => {
    const el = bodyEl;
    if (layoutStore.isMobile || el == null || typeof ResizeObserver === 'undefined') {
      bodyWidth = 0;
      bodyWidthRem = 0;
      return;
    }
    const measure = () => {
      const width = el.getBoundingClientRect().width;
      if (width <= 0) return;
      bodyWidth = width;
      const rootFontSize = parseFloat(getComputedStyle(document.documentElement).fontSize);
      const widthRem = pxToRem(width, rootFontSize);
      bodyWidthRem = Number.isFinite(widthRem) ? widthRem : 0;
    };
    measure();
    const observer = new ResizeObserver(measure);
    observer.observe(el);
    return () => observer.disconnect();
  });

  // Publikování akcí do MobileTopBaru (jen mobil). Na desktopu se akce
  // renderují v liště vieweru (ViewerBar), takže top bar nečteme.
  //
  // Reaktivně čte isMobile, selectedRowId, meta, detail, detailToolbar, tab —
  // přepočítá se při výběru řádku i při přepnutí mobil/desktop (žádoucí).
  // Úzký desktopový viewer (D58) sem nepatří: akce detailu má hlavička
  // draweru, ne top bar — podmínka zůstává jen isMobile.
  //
  // Mapování handlerů: jak list akce (meta.toolbar), tak detail akce
  // (detailToolbar = result.data.toolbar) jdou přes `handleToolbarAction`,
  // přesně jako lišta vieweru na desktopu (onAction={handleToolbarAction}).
  // Akce záznamu (snooze, tisk, Znovu analyzovat, kind akce…) NEJSOU
  // v detailToolbaru — žijí v `detail.actions` uvnitř ViewerDetail (na
  // mobilu plná šířka detailu), takže se do top baru vůbec nedostanou.
  $effect(() => {
    if (!layoutStore.isMobile) {
      layoutStore.clearScreenSurface();
      return;
    }

    if (selectedRowId == null) {
      // Seznam — akce z meta.toolbar (Přidat, Přidat z registru, …) bez
      // Otevřít: na telefonu se záznam otevírá klepnutím na řádek (#213 U8).
      const actions = (meta?.toolbar ?? []).filter(a => a.id !== 'edit').map(a => ({
        id: a.id,
        label: a.label,
        icon: a.icon,
        variant: a.variant,
        onClick: () => handleToolbarAction(a.id),
      }));
      layoutStore.setScreenSurface({
        context: 'list',
        actions,
        title: tab.label ?? null,
        back: null,
      });
    } else {
      // Detail — akce z detailToolbar. První = hlavní (ikona), zbytek kebab.
      // `create` (Přidat) patří jen do seznamu — backend ho ale vrací i pro
      // vybraný řádek (viz TableViewer::getToolbarActions). Na mobilu ho
      // z detailu odfiltrujeme, ať hlavní akce je Otevřít (edit), ne Přidat.
      const actions = (detailToolbar ?? [])
        .filter(a => a.id !== 'create' && a.id !== 'add' && a.id !== 'new')
        .map(a => ({
          id: a.id,
          label: a.label,
          icon: a.icon,
          variant: a.variant,
          onClick: () => handleToolbarAction(a.id),
        }));
      layoutStore.setScreenSurface({
        context: 'detail',
        actions,
        title: detail?.title ?? tab.label ?? null,
        back: () => {
          selectedRowId = null;
          detail = null;
        },
      });
    }
  });

  // Úklid při unmountu — ať akce nezůstanou na další obrazovce.
  $effect(() => {
    return () => layoutStore.clearScreenSurface();
  });
</script>

{#if meta?.table || formTable}
  <FormDialog
    table={formTable ?? meta.table}
    recordId={editRecordId}
    open={formOpen}
    onClose={handleFormClose}
    onSaved={handleFormSaved}
    defaultData={formDefaultData}
    notice={formNotice}
  />
{/if}

<RegistryImportWizard
  open={registryWizardOpen}
  onClose={handleRegistryWizardClose}
  onSaved={handleRegistryWizardSaved}
/>

<!-- Lišta záložek vieweru: pod seznamem (číselné řady, šanony), nebo nad
     ním s počty (#225 D10). Jedna podoba pro obě umístění — liší se jen
     hrana a strana podtržení. Úzká lišta roluje do strany. -->
{#snippet tabStrip(top)}
  <div
    class="shpd-viewer__bottom-tabs"
    class:shpd-viewer__bottom-tabs--top={top}
    role="tablist"
    data-testid="viewer-tabs"
    bind:this={tabStripEl}
  >
    {#each visibleTabs as bt (bt.id)}
      {@const count = tabCount(tabCounts, bt.id)}
      <button
        class="shpd-viewer__bottom-tab"
        class:shpd-viewer__bottom-tab--active={activeBottomTab === bt.id}
        onclick={() => handleBottomTabClick(bt.id)}
        type="button"
        role="tab"
        aria-selected={activeBottomTab === bt.id}
        data-testid="viewer-tab"
        data-tab-id={bt.id}
      >
        {bt.label}
        {#if count !== null}
          <span class="shpd-viewer__tab-count" class:shpd-viewer__tab-count--empty={count === 0}>{formatCount(count)}</span>
        {/if}
      </button>
    {/each}
  </div>
{/snippet}

<div class="shpd-viewer">
  <!-- Skrytý file input pro import bankovního výpisu (akce import_statement) -->
  <input
    type="file"
    bind:this={importFileInput}
    onchange={handleImportStatementFile}
    accept=".xml,.gpc,.json,.sta,.txt,.csv"
    style="display: none"
  />

  <!-- Lišta vieweru přes seznam i detail (#213 D187): stav, akce seznamu,
       hledání, přepínače a filtry; úzká se sbalí do tlačítka Filtr. Na
       telefonu jsou akce v horním pruhu (publikované přes layout store)
       a lišta je řádek hledání s tlačítkem Filtr (panel zdola). -->
  <ViewerBar
    bind:this={barRef}
    viewerId={tab.viewerId}
    viewGroups={barViewGroups}
    {activeViewGroup}
    onViewGroupChange={handleTabClick}
    actions={layoutStore.isMobile ? [] : toolbarActions}
    onAction={handleToolbarAction}
    search={searchText}
    onSearchInput={handleSearchInput}
    onSearchClear={handleSearchClear}
    onSearchKeywords={handleSearchKeywords}
    layoutToggle={hasLayoutToggle ? {
      icon: LAYOUT_ICONS[layoutToggleTarget] ?? iconList,
      label: t(LAYOUT_LABEL_KEYS[layoutToggleTarget] ?? 'viewer.layout.showList'),
    } : null}
    onLayoutToggle={handleLayoutToggle}
    tree={isTree}
    onTreeExpandAll={handleTreeExpandAll}
    onTreeCollapseAll={handleTreeCollapseAll}
    filters={viewerFilters}
    values={activeFilters}
    knownLabels={knownFilterLabels}
    serverLabels={serverFilterLabels}
    onFilterChange={handleFilterChange}
    onFiltersReset={handleFiltersReset}
    phone={layoutStore.isMobile}
  />

  <div
    class="shpd-viewer__body"
    class:shpd-viewer__body--mobile={layoutStore.isMobile}
    class:shpd-viewer__body--detail={layoutStore.isMobile && selectedRowId != null}
    bind:this={bodyEl}
  >
    <!-- Left panel: řádky seznamu (stav, hledání a filtry nese lišta
         vieweru nad tělem). S detailem v draweru (grid, úzký viewer — D58)
         panel zabírá celou šířku. Vedle detailu má šířku nastavenou
         uživatelem (#212), jinak ji řídí CSS. -->
    <div
      class="shpd-viewer__list-panel"
      class:shpd-viewer__list-panel--full={detailInDrawer}
      id={listPanelId}
      style:width={listBesideDetail ? `${listWidth}rem` : null}
    >

      <!-- Záložky nad seznamem (#225 D10), pod lištou vieweru. -->
      {#if hasBottomTabs && tabsOnTop}
        {@render tabStrip(true)}
      {/if}

      <!-- Obsah nad seznamem (#225 D10): věta, hláška a tlačítka od vieweru.
           Akce provede sdílený spouštěč akcí jako tlačítko detailu. -->
      {#if listHeader}
        <div class="shpd-viewer__list-header" data-testid="viewer-list-header">
          <ContentBlock
            block={listHeader}
            onAction={(action) => actionHost?.run(action)}
            isBusy={(action) => busyActionId === action.id}
          />
        </div>
      {/if}

      <!-- Row list / grid -->
      {#if isGrid}
        <ViewerGrid
          columns={gridColumns ?? meta?.grid?.columns ?? []}
          showIndex={meta?.grid?.showIndex ?? true}
          {rows}
          {footer}
          {selectedRowId}
          {hasMore}
          {loadingRows}
          {loadingMore}
          sort={activeSort}
          onSortChange={handleSortChange}
          onRowClick={handleRowClick}
          onRowDblClick={handleRowDblClick}
          onLoadMore={handleGridLoadMore}
          onChoiceDone={handleChoiceDone}
          onRowAction={handleRowAction}
        />
      {:else if isTree}
        {#if treeTooMany}
          <!-- Strop stromu (D25): strom se nikdy neořezává napůl. -->
          <div class="shpd-viewer__rows" data-testid="viewer-tree-too-many">
            <div class="shpd-viewer__status">
              {t('viewer.tree.tooMany')}
            </div>
          </div>
        {:else}
          <ViewerTree
            columns={meta?.tree?.columns ?? []}
            {rows}
            {selectedRowId}
            expanded={treeExpandedView}
            expandAll={treeExpandAll}
            {loadingRows}
            onSelect={handleRowClick}
            onRowDblClick={handleRowDblClick}
            onToggle={handleTreeToggle}
            onRowAction={handleRowAction}
          />
        {/if}
      {:else}
      <div
        class="shpd-viewer__rows"
        data-testid="viewer-rows"
        bind:this={listEl}
        onscroll={handleScroll}
      >
        {#if loadingRows && rows.length === 0}
          <div class="shpd-viewer__status">
            <span class="shpd-viewer__spinner"></span>
            <span>{t('common.loading')}</span>
          </div>
        {:else if rows.length === 0}
          <div class="shpd-viewer__status">
            {t('common.empty')}
          </div>
        {:else}
          {#each rows as row, i (row.id)}
            <ViewerRow
              {row}
              index={i + 1}
              selected={selectedRowId === row.id}
              onclick={() => handleRowClick(row)}
            />
          {/each}

          {#if loadingMore}
            <div class="shpd-viewer__status">
              <span class="shpd-viewer__spinner"></span>
              <span>{t('common.loading')}</span>
            </div>
          {:else if !hasMore && rows.length > 0}
            <div class="shpd-viewer__status shpd-viewer__status--end">
              {t('viewer.endOfList')}
            </div>
          {/if}
        {/if}
      </div>
      {/if}

      <!-- Bottom bar: viewer-defined tabs (shown only when >1 tab) -->
      {#if hasBottomTabs && !tabsOnTop}
        {@render tabStrip(false)}
      {/if}
    </div>

    <!-- Right panel: detail. V gridu a v úzkém vieweru (D58) se
         nerenderuje — detail žije v non-modálním draweru
         (ViewerDetailDrawer); prázdný stav „Vyberte záznam“ tam není. -->
    {#if listBesideDetail}
      <!-- Táhlo šířky seznamu (#212 D185): samostatný prvek mezi panely,
           ne potomek seznamu — ten má `overflow: hidden`. Není na telefonu
           ani s detailem v draweru (tabulka, strom, úzký viewer). -->
      <PanelResizer
        width={listWidth}
        min={viewerListWidthStore.limits.min}
        max={listLayout.max}
        label={t('viewer.listWidth.label')}
        title={t('viewer.listWidth.title')}
        controls={listPanelId}
        onInput={(width) => { liveListWidth = width; }}
        onCommit={handleListWidthCommit}
        onCancel={() => { liveListWidth = null; }}
      />
    {/if}
    {#if !detailInDrawer}
      <div class="shpd-viewer__detail-panel" data-testid="viewer-detail">
        {#if selectedRowId != null}
          <ViewerDetail
            {detail}
            loading={detailLoading}
            onRefresh={handleDetailRefresh}
            onAction={handleDetailAction}
            {busyActionId}
            onDirtyChange={(dirty) => { detailDirty = dirty; }}
          />
        {:else}
          <div class="shpd-viewer__detail-empty">
            {t('viewer.selectRecord')}
          </div>
        {/if}
      </div>
    {/if}
  </div>
</div>

<!-- Detail drawer — non-modální slide-over zprava (D4 gridu): grid a úzký
     viewer se seznamem (#133 D58). Bez overlay, klik na jiný řádek přepíná
     detail v otevřeném draweru. Výběr přežívá přepnutí panel ↔ drawer —
     selectedRowId a detail žijí tady, mění se jen místo vykreslení. -->
{#if detailInDrawer && selectedRowId != null}
  <ViewerDetailDrawer
    {detail}
    loading={detailLoading}
    actions={drawerActions}
    viewerWidth={bodyWidth}
    onToolbarAction={handleToolbarAction}
    onAction={handleDetailAction}
    {busyActionId}
    onRefresh={handleDetailRefresh}
    onDirtyChange={(dirty) => { detailDirty = dirty; }}
    onClose={handleDrawerClose}
  />
{/if}

<!-- Rozepsaný text v detailu (komentář úkolu): přepnutí na jiný záznam
     ho zahodí — nejdřív se zeptat. -->
<ConfirmDialog
  open={pendingLeave != null}
  title={t('form.unsavedTitle')}
  message={t('form.unsavedChanges')}
  confirmLabel={t('form.unsavedDiscard')}
  cancelLabel={t('form.unsavedStay')}
  variant="danger"
  onConfirm={confirmLeave}
  onCancel={() => { pendingLeave = null; }}
  testid="viewer-detail-leave-confirm"
/>

<!-- Sdílený spouštěč akcí (#194 D4): read-only náhled jiného záznamu
     (open_detail), dialog a potvrzení akce záznamu z modulu (record_action,
     #172 D12). Po akci se obnoví detail i seznam. -->
<ActionHost bind:this={actionHost} bind:busyActionId onChanged={refreshAfterAction} />

<!-- Náhled tisku záznamu (detail akce print). -->
<PrintPreviewDialog
  open={printPreview !== null}
  printId={printPreview?.printId ?? ''}
  recordId={printPreview?.recordId ?? null}
  languages={printPreview?.languages ?? []}
  onClose={() => { printPreview = null; }}
/>

<!-- Neúspěšný tisk na účtenkovou tiskárnu: důvod a Zkusit znovu. -->
<PrintJobErrorDialog
  bind:failure={printJobFailure}
  onSuccess={(_result, request) => noticeStore.show(t(printJobSuccessKey(request?.kind)), { level: 'success' })}
/>

<!-- Odeslání záznamu e-mailem; po odeslání se obnoví detail — sekce
     Odeslaná pošta u záznamu ukáže novou zprávu. -->
<SendDialog
  open={sendDialog !== null}
  printId={sendDialog?.printId ?? ''}
  recordId={sendDialog?.recordId ?? null}
  onClose={() => { sendDialog = null; }}
  onSent={refreshAfterAction}
/>

<!-- Reanalyze dialog — sdílená Modal komponenta (../ui/Modal.svelte). -->
<Modal
  title={t('viewer.reanalyze.title')}
  open={reanalyzeDialogOpen}
  onClose={closeReanalyzeDialog}
  width="32.5rem"
>
  <p>{t('viewer.reanalyze.body', { states: t('viewer.reanalyze.replaceableStates') })}</p>

  <label class="shpd-reanalyze__label">
    {t('viewer.reanalyze.profileLabel')}
    <select class="shpd-reanalyze__input" bind:value={reanalyzeProfileNdx}>
      <option value="">{t('viewer.reanalyze.defaultProfile')}</option>
      {#each reanalyzeProfiles as p (p.ndx)}
        <option value={String(p.ndx)}>{p.name} ({p.profile_id})</option>
      {/each}
    </select>
  </label>

  {#snippet footer()}
    <Button label={t('common.cancel')} variant="secondary" dismiss disabled={reanalyzeSubmitting} onclick={closeReanalyzeDialog} />
    <Button
      label={reanalyzeSubmitting ? t('viewer.reanalyze.submitting') : t('viewer.reanalyze.submit')}
      variant="primary"
      disabled={reanalyzeSubmitting}
      onclick={submitReanalyze}
    />
  {/snippet}
</Modal>

<!-- Nastavení hesla SMTP senderu (detail akce setPassword) -->
<SetPasswordPrompt
  open={passwordDialogOpen}
  submitting={passwordSubmitting}
  onConfirm={submitSetPassword}
  onClose={closePasswordDialog}
/>

<!-- Odpisy majetku za období (toolbar / detail akce depreciation_run) -->
<AssetsDepreciationRunDialog
  open={depreciationRunOpen}
  assetId={depreciationRunAssetId}
  onDone={handleDepreciationRunDone}
  onChanged={refreshAfterAction}
  onClose={() => { depreciationRunOpen = false; }}
/>

<style>
  .shpd-viewer {
    display: flex;
    flex-direction: column;
    height: 100%;
    overflow: hidden;
  }

  .shpd-viewer__body {
    display: flex;
    flex: 1;
    overflow: hidden;
  }

  /* --- Mobilní list/detail přepínání --- */
  /* Na mobilu je vidět jen jeden panel. Bez vybraného řádku seznam přes
     celou šířku; s vybraným řádkem detail přes celou šířku, seznam skrytý.
     Breakpoint shellu (#133 D42) — tentýž jako MOBILE_BREAKPOINT
     v layout.svelte.js, shodu hlídá check-css-units.py. */
  @media (max-width: 48rem) {
    .shpd-viewer__body--mobile .shpd-viewer__list-panel {
      width: 100%;
      flex-shrink: 1;
      border-right: none;
    }

    .shpd-viewer__body--mobile .shpd-viewer__detail-panel {
      display: none;
    }

    /* Detail stav: seznam pryč, detail přes celou šířku. */
    .shpd-viewer__body--detail .shpd-viewer__list-panel {
      display: none;
    }

    .shpd-viewer__body--detail .shpd-viewer__detail-panel {
      display: block;
    }
  }

  /* Left panel. Šířku vedle detailu nastavuje inline styl (výchozí
     `VIEWER_LIST_WIDTH`, jinak volba uživatele — #212); bez přechodu,
     tažení hrany by se za ukazatelem opožďovalo. */
  .shpd-viewer__list-panel {
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
    border-right: 1px solid var(--shpd-color-border);
    overflow: hidden;
  }

  /* Detail v draweru (grid, úzký viewer — D58): seznam nebo tabulka přes
     celou šířku body. */
  .shpd-viewer__list-panel--full {
    width: auto;
    flex: 1;
    border-right: none;
  }

  .shpd-viewer__rows {
    flex: 1;
    overflow-y: auto;
  }

  /* Right panel */
  .shpd-viewer__detail-panel {
    flex: 1;
    overflow: hidden;
    background-color: var(--shpd-color-bg);
  }

  .shpd-viewer__detail-empty {
    display: flex;
    align-items: center;
    justify-content: center;
    height: 100%;
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-sm);
  }

  /* Status messages */
  .shpd-viewer__status {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--shpd-space-sm);
    padding: var(--shpd-space-md);
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-sm);
  }

  .shpd-viewer__status--end {
    opacity: 0.6;
    font-style: italic;
  }

  /* Reanalyze dialog — jen styly form polí uvnitř.
     Modální shell (overlay, header, body, footer) je ve sdílené Modal komponentě. */
  .shpd-reanalyze__label {
    display: block;
    margin-top: var(--shpd-space-md);
    font-weight: 500;
  }

  /* Výška, písmo a rámeček ovládacího prvku z tokenů (#156 D106–D109). */
  .shpd-reanalyze__input {
    display: block;
    margin-top: 0.375rem;
    box-sizing: border-box;
    height: var(--shpd-control-height);
    padding: 0 var(--shpd-space-sm);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-sm);
    min-width: 17.5rem;
    max-width: 100%;
    font-family: inherit;
    font-size: var(--shpd-font-size-field);
    background: var(--shpd-color-bg);
    color: var(--shpd-color-text);
  }

  /* Spodní lišta záložek vieweru (číselné řady, šanony…). Ortogonální
     k viewGroup tabům nahoře — viewGroup filtruje docState, záložka posílá
     filter[bottomTab]. V 400px panelu se 4+ záložek začne tísnit, proto
     horizontální scroll; žádné wrapping. */
  .shpd-viewer__bottom-tabs {
    display: flex;
    flex-shrink: 0;
    border-top: 1px solid var(--shpd-color-border);
    background-color: var(--shpd-color-bg);
    overflow-x: auto;
    overflow-y: hidden;
    scrollbar-width: thin;
  }

  .shpd-viewer__bottom-tab {
    padding: var(--shpd-space-xs) var(--shpd-space-md);
    border: none;
    border-top: 2px solid transparent;
    background: none;
    font-family: inherit;
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
    cursor: pointer;
    white-space: nowrap;
    flex-shrink: 0;
    transition: color 0.12s, border-color 0.12s;
  }

  .shpd-viewer__bottom-tab:hover {
    color: var(--shpd-color-text);
  }

  .shpd-viewer__bottom-tab--active {
    color: var(--shpd-color-primary-text);
    border-top-color: var(--shpd-color-primary);
    font-weight: 600;
  }

  /* Záložky nad seznamem (#225 D10): hrana i podtržení dole, výška jako
     taby detailu. Na telefonu se nezalamují — lišta roluje do strany. */
  .shpd-viewer__bottom-tabs--top {
    border-top: none;
    border-bottom: 1px solid var(--shpd-color-border);
  }

  .shpd-viewer__bottom-tabs--top .shpd-viewer__bottom-tab {
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    border-top: none;
    border-bottom: 2px solid transparent;
    font-size: var(--shpd-font-size-body);
  }

  .shpd-viewer__bottom-tabs--top .shpd-viewer__bottom-tab--active {
    border-bottom-color: var(--shpd-color-primary);
  }

  /* Obsah nad seznamem (#225 D10): odsazení jako řádky seznamu, vlastní
     výšku nedrží — seznam pod ním roluje. */
  .shpd-viewer__list-header {
    flex-shrink: 0;
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    border-bottom: 1px solid var(--shpd-color-border);
  }

  /* Počet záznamů na záložce; nula je tlumená, ať je vidět, kde je co dělat. */
  .shpd-viewer__tab-count {
    margin-left: var(--shpd-space-xs);
    font-weight: 400;
    font-variant-numeric: tabular-nums;
    color: var(--shpd-color-text-secondary);
  }

  .shpd-viewer__bottom-tab--active .shpd-viewer__tab-count {
    color: inherit;
  }

  .shpd-viewer__tab-count--empty {
    opacity: 0.6;
  }

  /* Spinner */
  .shpd-viewer__spinner {
    display: inline-block;
    width: 1.125rem;
    height: 1.125rem;
    border: 2px solid var(--shpd-color-border);
    border-top-color: var(--shpd-color-primary);
    border-radius: 50%;
    animation: shpd-viewer-spin 0.7s linear infinite;
    flex-shrink: 0;
  }

  @keyframes shpd-viewer-spin {
    to { transform: rotate(360deg); }
  }
</style>
