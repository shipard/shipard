<script>
  // Výchozí shell — levý sidebar (desktop) / top bar + drawer (mobil).
  // AppShellu zůstaly globální starosti (paleta, ThemePanel, ChatPanel,
  // badge polling, resolver shellu, zkratka Ctrl+B).
  //
  // Sidebar má na desktopu tři stavy (#218 D216–D223, U1):
  //  - připnutý — v toku vedle obsahu, nastavená šířka, táhlo na hraně;
  //  - skrytý — jen proužek u levého okraje, obsah má zbytek šířky;
  //  - vysunutý — skrytý + sidebar jako překryv přes obsah (najetí na
  //    proužek); vždy dočasný, neukládá se.
  // Připnutý / skrytý a šířku drží `sidebarPanelStore` (zařízení a zdroj
  // dat), vysunutí a živý stav tažení jen tahle komponenta. Sidebar je
  // jedna instance pro všechny tři stavy — mění se jen obal kolem něj.
  // Na telefonu se stav nepoužívá: drawer je vždy plný sidebar.
  // Pravidla: docs/design-system.md §8 Sidebar a Nastavitelné panely.
  import { tick, untrack } from 'svelte';
  import Sidebar from '../layout/Sidebar.svelte';
  import ContentArea from '../layout/ContentArea.svelte';
  import MobileTopBar from '../layout/MobileTopBar.svelte';
  import PanelResizer from '../ui/PanelResizer.svelte';
  import SidebarStrip from '../chrome/SidebarStrip.svelte';
  import { navigationStore } from '../../stores/navigation.svelte.js';
  import { layoutStore } from '../../stores/layout.svelte.js';
  import { sidebarPanelStore } from '../../stores/sidebarPanel.svelte.js';
  import { paletteStore } from '../../stores/palette.svelte.js';
  import { chatPanelStore } from '../../stores/chatPanel.svelte.js';
  import { openLayer } from '../../utils/layerStack.js';
  import { pxToRem } from '../../utils/panelWidth.js';
  import { sidebarLayout } from '../../utils/sidebarPanel.js';
  import { shortcutLabel, SIDEBAR_SHORTCUT_KEY } from '../../utils/shellShortcuts.js';
  import { t } from '../../i18n/index.js';

  let {
    onOpenThemePanel,
    // ThemePanel se renderuje v AppShellu (mobilní drawer má transform =
    // containing block pro position:fixed, panel uvnitř by se uvěznil) —
    // shell mu jen hlásí levý offset jako CSS délku, ať zůstanou tokeny.
    themePanelLeftOffset = $bindable('calc(var(--shpd-sidebar-width) + var(--shpd-space-sm))'),
  } = $props();

  // Prodleva vysunutí po najetí na proužek i schování po odjetí (D217).
  const PEEK_DELAY_MS = 300;
  const SIDEBAR_PANEL_ID = 'shpd-sidebar-panel';

  const limits = sidebarPanelStore.limits;
  const showLabel = t('sidebar.show', { shortcut: shortcutLabel(SIDEBAR_SHORTCUT_KEY) });

  // --- Šířka (U5) ---
  // Měří se shell (= okno), ne sidebar: strop šířky je polovina okna.
  let shellEl = $state(null);
  let shellWidthRem = $state(0);

  $effect(() => {
    const el = shellEl;
    if (layoutStore.isMobile || el == null || typeof ResizeObserver === 'undefined') {
      shellWidthRem = 0;
      return;
    }
    const measure = () => {
      const width = el.getBoundingClientRect().width;
      if (width <= 0) return;
      const rootFontSize = parseFloat(getComputedStyle(document.documentElement).fontSize);
      const widthRem = pxToRem(width, rootFontSize);
      shellWidthRem = Number.isFinite(widthRem) ? widthRem : 0;
    };
    measure();
    const observer = new ResizeObserver(measure);
    observer.observe(el);
    return () => observer.disconnect();
  });

  // Uložená šířka oříznutá podle okna — ořez se nikam neukládá.
  let layout = $derived(sidebarLayout(sidebarPanelStore.stored, shellWidthRem, limits));

  // --- Stav ---
  // Vysunutí přes obsah (jen ve skrytém stavu).
  let peek = $state(false);
  // Živý stav tažení: { source: 'edge' | 'strip', hidden, width } | null.
  // `edge` = táhlo na hraně sidebaru (připnutého i vysunutého), `strip` =
  // tažení z proužku. Kreslí se místo uloženého stavu, dokud tažení
  // neskončí; ukládá se až puštění.
  let live = $state(null);

  let width = $derived(live?.width ?? layout.width);
  // Sidebar je vidět (v toku nebo jako překryv).
  let shown = $derived(live !== null ? !live.hidden : (!sidebarPanelStore.hidden || peek));
  // Obal sidebaru je překryv přes obsah, ne sloupec v toku.
  let overlay = $derived(peek && sidebarPanelStore.hidden && live?.source !== 'strip');
  let inFlow = $derived(shown && !overlay);
  // Proužek je všude, kde sidebar není sloupcem v toku — i pod překryvem.
  // Při tažení z proužku zůstává v DOM (drží ukazatel), jen ho sidebar kryje.
  let stripVisible = $derived(!inFlow || live?.source === 'strip');
  // Táhlo: na hraně viditelného sidebaru; při vlastním tažení zůstává,
  // i když je sidebar živě skrytý (odpojení by tažení přerušilo).
  let resizerVisible = $derived(live?.source === 'edge' || (shown && live === null));

  let wrapEl = $state(null);
  let stripEl = $state(null);

  // --- Vysunutí najetím (D217, U3) ---
  let openTimer = null;
  let closeTimer = null;
  let peekLayer = null;
  // Ukazatel nad proužkem / nad sidebarem (i nad jeho potomky mimo jeho
  // plochu — uživatelské menu je v DOM uvnitř sidebaru).
  let overStrip = false;
  let overSidebar = false;
  // Po skrytí tažením bývá ukazatel u levého okraje, tedy nad proužkem:
  // najetí se počítá až poté, co se ukazatel jednou pohne mimo proužek.
  let hoverArmed = true;
  let stopRearm = null;

  function disarmHover() {
    stopRearm?.();
    hoverArmed = false;
    const rearm = (event) => {
      if (stripEl?.contains(event.target)) return;
      stopRearm?.();
    };
    stopRearm = () => {
      document.removeEventListener('pointermove', rearm);
      stopRearm = null;
      hoverArmed = true;
    };
    document.addEventListener('pointermove', rearm);
  }

  function clearOpenTimer() {
    if (openTimer !== null) {
      clearTimeout(openTimer);
      openTimer = null;
    }
  }

  function clearCloseTimer() {
    if (closeTimer !== null) {
      clearTimeout(closeTimer);
      closeTimer = null;
    }
  }

  function openPeek() {
    openTimer = null;
    if (!sidebarPanelStore.hidden || live !== null || layoutStore.isMobile) return;
    peek = true;
  }

  function closePeek() {
    clearOpenTimer();
    clearCloseTimer();
    overSidebar = false;
    peek = false;
  }

  function scheduleClose() {
    clearCloseTimer();
    closeTimer = setTimeout(tryClose, PEEK_DELAY_MS);
  }

  // Odjetí nezavírá, dokud je nad překryvem jiná vrstva (uživatelské menu,
  // bublina, panel vzhledu, tažení hrany) — zkusí to znovu, až zmizí.
  function tryClose() {
    closeTimer = null;
    if (!peek || overStrip || overSidebar) return;
    if (peekLayer !== null && !peekLayer.isTop()) {
      scheduleClose();
      return;
    }
    closePeek();
  }

  function handleStripHoverStart() {
    overStrip = true;
    clearCloseTimer();
    if (!hoverArmed || peek || openTimer !== null) return;
    openTimer = setTimeout(openPeek, PEEK_DELAY_MS);
  }

  function handleStripHoverEnd() {
    overStrip = false;
    clearOpenTimer();
    if (peek) scheduleClose();
  }

  function handleSidebarEnter() {
    overSidebar = true;
    clearCloseTimer();
  }

  function handleSidebarLeave() {
    overSidebar = false;
    if (peek) scheduleClose();
  }

  // Vysunutý sidebar je vrstva zásobníku (#160 D121): Esc ho schová, jen
  // když nad ním není jiná vrstva. Nedočasná — klik mimo si hlídá sám,
  // protože ho nesmí zavřít klik na proužek pod ním (ten připíná).
  $effect(() => {
    if (!peek) return;
    const layer = openLayer({ kind: 'panel', transient: false, onEscape: closePeek });
    peekLayer = layer;

    function onDocClick(event) {
      if (!layer.isTop()) return;
      // Cesta události z okamžiku kliku — cíl mohl mezitím zmizet z DOM
      // (položka stromu po překreslení).
      const path = event.composedPath();
      if (path.includes(wrapEl) || path.includes(stripEl)) return;
      closePeek();
    }

    document.addEventListener('click', onDocClick);
    return () => {
      document.removeEventListener('click', onDocClick);
      layer.remove();
      peekLayer = null;
    };
  });

  // Připnutí (tlačítko Připnout, klik na proužek, Ctrl+B) vysunutí končí;
  // proužek mizí i s ukazatelem nad sebou.
  $effect(() => {
    if (sidebarPanelStore.hidden) return;
    untrack(closePeek);
    overStrip = false;
  });

  // Schovaný sidebar pod ukazatelem `pointerleave` poslat nemusí.
  $effect(() => {
    if (!shown) overSidebar = false;
  });

  // Paleta a boční chat otevřené z vysunutého sidebaru ho schovají.
  $effect(() => {
    if (paletteStore.open) untrack(closePeek);
  });
  $effect(() => {
    if (chatPanelStore.isOpen) untrack(closePeek);
  });

  // Telefon: stav se nepoužívá — uklidit časovače, vysunutí i živé tažení.
  $effect(() => {
    if (!layoutStore.isMobile) return;
    untrack(() => {
      closePeek();
      live = null;
      overStrip = false;
      stopRearm?.();
    });
  });

  // Časovače a posluchač nepřežijí komponentu (přepnutí shellu).
  $effect(() => () => {
    clearOpenTimer();
    clearCloseTimer();
    stopRearm?.();
  });

  // Skrytí tlačítkem z klávesnice: fokus by zmizel se sidebarem, proužek ho
  // převezme (další Enter sidebar zase ukáže).
  let hadFocusInside = false;
  $effect.pre(() => {
    sidebarPanelStore.hidden;
    hadFocusInside = wrapEl?.contains(document.activeElement) === true;
  });
  $effect(() => {
    if (!sidebarPanelStore.hidden || !hadFocusInside) return;
    hadFocusInside = false;
    tick().then(() => stripEl?.focus());
  });

  // --- Táhlo na hraně (D219, U5) ---
  function handleEdgeInput(next) {
    live = { source: 'edge', hidden: false, width: next };
  }

  // `collapsed` = ukazatel klesl pod polovinu minima (živě); `false` =
  // puštění pod prahem: skrytý stav je volba uživatele, šířka se nemění.
  function handleEdgeCollapse(collapsed) {
    if (collapsed) {
      live = { source: 'edge', hidden: true, width: null };
      return;
    }
    live = null;
    disarmHover();
    if (peek) {
      closePeek();
    } else {
      sidebarPanelStore.hide();
    }
  }

  // Volba šířky; z vysunutého sidebaru ho zároveň připne.
  function handleEdgeCommit(next) {
    sidebarPanelStore.setWidth(next);
    live = null;
    if (sidebarPanelStore.hidden) sidebarPanelStore.pin();
  }

  // --- Tažení z proužku (U5) ---
  function handleStripDragInput(state) {
    clearOpenTimer();
    live = { source: 'strip', hidden: !state.shown, width: state.shown ? state.width : null };
  }

  function handleStripDragCommit(next) {
    sidebarPanelStore.setWidth(next);
    live = null;
    sidebarPanelStore.pin();
  }

  function handleStripDragCancel() {
    live = null;
    disarmHover();
  }

  // Panel vzhledu přiléhá k sidebaru, je-li vidět (i vysunutý — jinak by
  // skončil pod překryvem), jinak k proužku.
  $effect(() => {
    themePanelLeftOffset = shown
      ? `calc(${width}rem + var(--shpd-space-sm))`
      : 'calc(var(--shpd-sidebar-strip-width) + var(--shpd-space-sm))';
  });

  function handleNavigate(item) {
    navigationStore.navigate(item);
    // Na mobilu klik na položku zavře drawer (jinak by zůstal přes obsah),
    // na desktopu schová vysunutý sidebar.
    if (layoutStore.isMobile) layoutStore.closeDrawer();
    closePeek();
  }

  // Otevřený drawer na telefonu je vrstva zásobníku — Esc ho zavře, jen
  // když nad ním není jiná vrstva (uživatelské menu), #160 D121.
  $effect(() => {
    if (!layoutStore.isMobile || !layoutStore.drawerOpen) return;
    return openLayer({ kind: 'drawer', transient: false, onEscape: () => layoutStore.closeDrawer() }).remove;
  });
</script>

<div
  class="shpd-shell"
  data-testid="app-shell"
  class:shpd-shell--mobile={layoutStore.isMobile}
  bind:this={shellEl}
>
  {#if layoutStore.isMobile}
    <!-- Mobilní režim: top bar nahoře, sidebar jako overlay drawer. -->
    <MobileTopBar />

    {#if layoutStore.drawerOpen}
      <div
        class="shpd-shell__overlay"
        onclick={() => layoutStore.closeDrawer()}
        aria-hidden="true"
      ></div>
    {/if}

    <div
      class="shpd-shell__drawer"
      class:shpd-shell__drawer--open={layoutStore.drawerOpen}
    >
      <Sidebar onNavigate={handleNavigate} {onOpenThemePanel} />
    </div>

    <div class="shpd-shell__main">
      <ContentArea activeItem={navigationStore.activeItem} {onOpenThemePanel} />
    </div>
  {:else}
    <!-- Desktop: proužek (skrytý sidebar) · sidebar s táhlem · obsah. -->
    {#if stripVisible}
      <SidebarStrip
        label={showLabel}
        min={limits.min}
        max={layout.max}
        covered={inFlow}
        bind:el={stripEl}
        onHoverStart={handleStripHoverStart}
        onHoverEnd={handleStripHoverEnd}
        onPress={clearOpenTimer}
        onPin={() => sidebarPanelStore.pin()}
        onDragInput={handleStripDragInput}
        onDragCommit={handleStripDragCommit}
        onDragCancel={handleStripDragCancel}
      />
    {/if}

    <!-- Obal sidebaru: sloupec v toku (připnutý), nebo překryv přes obsah
         (vysunutý). Táhlo je sourozenec sidebaru — ten má `overflow: hidden`.
         Najetí a odjetí ukazatele jen řídí schování překryvu, obal sám
         ovládací prvek není. -->
    <!-- svelte-ignore a11y_no_static_element_interactions -->
    <div
      class="shpd-shell__sidebar"
      class:shpd-shell__sidebar--overlay={overlay}
      class:shpd-shell__sidebar--empty={!shown}
      data-testid={overlay ? 'sidebar-overlay' : null}
      bind:this={wrapEl}
      onpointerenter={handleSidebarEnter}
      onpointerleave={handleSidebarLeave}
    >
      <div id={SIDEBAR_PANEL_ID} class="shpd-shell__sidebar-panel">
        <Sidebar
          onNavigate={handleNavigate}
          {onOpenThemePanel}
          peek={overlay}
          {width}
          concealed={!shown}
        />
      </div>
      {#if resizerVisible}
        <PanelResizer
          {width}
          min={limits.min}
          max={layout.max}
          label={t('sidebar.widthLabel')}
          title={t('sidebar.widthTitle')}
          controls={SIDEBAR_PANEL_ID}
          collapseBelow={limits.collapseBelow}
          onInput={handleEdgeInput}
          onCommit={handleEdgeCommit}
          onCancel={() => { live = null; }}
          onCollapse={handleEdgeCollapse}
        />
      {/if}
    </div>

    <div class="shpd-shell__main">
      <ContentArea activeItem={navigationStore.activeItem} {onOpenThemePanel} />
    </div>
  {/if}
</div>

<style>
  .shpd-shell {
    display: flex;
    /* Shell vyplní rodiče — výšku okna (100dvh) drží obal v AppShell,
       který pod shell kreslí stavový řádek (#128 D2). */
    height: 100%;
    overflow: hidden;
    position: relative;
  }

  /* Mobilní režim: shell je vertikální (top bar nad obsahem).
     Sidebar drawer a overlay jsou position:fixed mimo tok. */
  .shpd-shell--mobile {
    flex-direction: column;
  }

  .shpd-shell__main {
    display: flex;
    flex-direction: column;
    flex: 1;
    overflow: hidden;
    min-height: 0;
  }

  /* --- Sidebar na desktopu (#218) --- */

  .shpd-shell__sidebar {
    display: flex;
    flex-shrink: 0;
    height: 100%;
    /* Zvýraznění hrany při tažení: na tmavém sidebaru světlou barvou,
       `--shpd-color-primary` by na něm nebyla vidět (D223). */
    --shpd-panel-resizer-color: var(--shpd-color-text-sidebar-muted);
  }

  .shpd-shell__sidebar-panel {
    display: flex;
    height: 100%;
  }

  /* Vysunutý sidebar: překryv u levého okraje nad obsahem — nad drawerem
     detailu (900), pod modaly a paletou (1000). Obsah se neposune. */
  .shpd-shell__sidebar--overlay {
    position: absolute;
    top: 0;
    bottom: 0;
    left: 0;
    height: auto;
    z-index: 950;
    /* Vlastní token (#221 D226): v tmavém vzhledu výraznější stín,
       `--shpd-shadow-lg` na tmavé bázi není vidět. */
    box-shadow: var(--shpd-shadow-sidebar);
    animation: shpd-sidebar-peek-in 0.15s ease-out;
  }

  /* Živě skrytý při tažení hrany: v obalu zůstává jen táhlo. */
  .shpd-shell__sidebar--empty {
    box-shadow: none;
  }

  /* Konec animace bez `transform` — zbylý transform by byl containing
     block pro fixní podmenu uživatelského menu. */
  @keyframes shpd-sidebar-peek-in {
    from { transform: translateX(-100%); }
    to   { transform: none; }
  }

  @media (prefers-reduced-motion: reduce) {
    .shpd-shell__sidebar--overlay {
      animation: none;
    }
  }

  /* --- Mobilní drawer + overlay --- */

  .shpd-shell__overlay {
    position: fixed;
    inset: 0;
    top: var(--shpd-header-height); /* pod top barem */
    background-color: var(--shpd-color-overlay);
    z-index: 90;
  }

  .shpd-shell__drawer {
    position: fixed;
    top: var(--shpd-header-height);
    bottom: 0;
    left: 0;
    width: 72%;
    max-width: 20rem;
    z-index: 100;
    transform: translateX(-100%);
    transition: transform 0.22s ease;
    /* Drawer obsahuje Sidebar, který má vlastní pozadí (modré).
       Sidebar uvnitř roztáhneme na plnou šířku i výšku drawera. */
    display: flex;
  }

  /* Sidebar uvnitř draweru vyplní celou jeho šířku (desktop má šířku
     z nastavení; v draweru chceme bez průhledného pruhu vpravo). */
  .shpd-shell__drawer :global(.shpd-sidebar) {
    width: 100%;
  }

  .shpd-shell__drawer--open {
    transform: translateX(0);
  }
</style>
