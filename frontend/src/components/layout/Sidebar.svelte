<script>
  // Sidebar shell — kompozice chrome primitiv (components/chrome/):
  // BrandingHeader + akce hlavičky, ModeBackBar (settings/account),
  // NavTree, UserMenu v patce.
  // Vlastní zůstává: fetch navigace per mode, loading/error. Stav připnutý /
  // skrytý / vysunutý (#218) drží SidebarShell a `sidebarPanelStore` —
  // sidebar je jedna instance pro všechny tři, takže rozbalení stromu
  // i načtený strom Nastavení přežijí skrytí.
  import { get } from '../../api/client.js';
  import { navigationStore } from '../../stores/navigation.svelte.js';
  import { layoutStore } from '../../stores/layout.svelte.js';
  import { paletteStore } from '../../stores/palette.svelte.js';
  import { sectionBadgesStore } from '../../stores/sectionBadges.svelte.js';
  import { chatStore } from '../../stores/chat.svelte.js';
  import { chatPanelStore } from '../../stores/chatPanel.svelte.js';
  import { sidebarPanelStore } from '../../stores/sidebarPanel.svelte.js';
  import { shortcutLabel, PALETTE_SHORTCUT_KEY, SIDEBAR_SHORTCUT_KEY } from '../../utils/shellShortcuts.js';
  import { t } from '../../i18n/index.js';
  import Icon from '../ui/Icon.svelte';
  import BrandingHeader from '../chrome/BrandingHeader.svelte';
  import ModeBackBar from '../chrome/ModeBackBar.svelte';
  import NavTree from '../chrome/NavTree.svelte';
  import UserMenu from '../chrome/UserMenu.svelte';
  import {
    iconCollapse,
    iconPin,
    iconClose,
    iconSearch,
    iconSpinner,
    iconWarning,
    iconChat,
  } from '../../icons.js';

  let {
    onNavigate,
    onOpenThemePanel,
    // Vysunutý přes obsah (#218 D217): v hlavičce je Připnout místo Skrýt.
    peek = false,
    // Kreslená šířka v rem; `null` = výchozí token (drawer na telefonu má
    // šířku draweru). Jde na kořen jako `--shpd-sidebar-width`, takže ji
    // dědí i fixní nabídka UserMenu v patce.
    width = null,
    // Sidebar je schovaný (skrytý stav bez vysunutí) — zůstává v DOM, jen
    // se nekreslí. Uživatelské menu se odpojí, aby po sobě nenechalo
    // otevřenou vrstvu.
    concealed = false,
  } = $props();

  // App strom vlastní navigationStore (loadAppNavTree volá AppShell —
  // strom potřebují všechny shelly). Lokální fetch zůstává jen pro
  // settings/account strom, který jiný shell nekreslí.
  let modeTree    = $state([]);
  let modeLoading = $state(true);
  let modeError   = $state(null);

  // Mód, pro který je `modeTree` načtený — obnovení téhož módu (změna
  // modulů zdroje dat, `settingsNavVersion`) drží starý strom, dokud
  // nepřijde nový; přepnutí módu ho vyprázdní.
  let loadedMode = null;

  $effect(() => {
    const mode = navigationStore.mode;
    // Závislost: po zapnutí nebo vypnutí doplňku se strom načte znovu (#178 U9).
    navigationStore.settingsNavVersion;
    if (mode === 'app') return;

    const url = mode === 'settings'
      ? '/_ui/settings/navigation'
      : '/_ui/account/navigation';

    const refresh = loadedMode === mode;
    modeError = null;
    if (!refresh) {
      modeLoading = true;
      modeTree    = [];
    }

    (async () => {
      try {
        const response = await get(url);
        if (navigationStore.mode !== mode) return;
        if (response === null) { modeError = t('sidebar.notAuthenticated'); return; }
        if (!response.success) { modeError = response.error?.message ?? t('sidebar.navigationLoadFailed'); return; }
        modeTree = response.data;
        loadedMode = mode;
      } catch {
        if (navigationStore.mode === mode) modeError = t('sidebar.navigationLoadFailed');
      } finally {
        if (navigationStore.mode === mode) modeLoading = false;
      }
    })();
  });

  // App mód: strom + loading/error ze storu (null strom bez chyby =
  // ještě se načítá); ostatní módy z lokálního fetche.
  const navTree = $derived(
    navigationStore.mode === 'app' ? (navigationStore.appNavTree ?? []) : modeTree
  );
  const loading = $derived(
    navigationStore.mode === 'app'
      ? (navigationStore.appNavTree === null && navigationStore.appNavError === null)
      : modeLoading
  );
  const error = $derived.by(() => {
    if (navigationStore.mode !== 'app') return modeError;
    const e = navigationStore.appNavError;
    if (!e) return null;
    if (e.code === 'unauthenticated') return t('sidebar.notAuthenticated');
    return e.message ?? t('sidebar.navigationLoadFailed');
  });

  // `icon` nese položka kvůli nadpisu stránky (PageHeader, #149 D78)
  // a recents palety — stejně jako ClassicShell / WildShell.
  function handleItemClick(item) {
    const navItem = { id: item.id, label: item.label, type: item.type, table: item.table, viewerId: item.viewerId, pageId: item.pageId, panelId: item.panelId, panelParams: item.panelParams, filter: item.filter, fixedViewGroup: item.fixedViewGroup, icon: item.icon, miniAppId: item.miniAppId };
    navigationStore.navigate(navItem);
    onNavigate?.(navItem);
  }

  // Trigger command palety — tooltip nese zkratku dle platformy (R5/D5).
  const searchTitle = t('palette.trigger') + ' · ' + shortcutLabel(PALETTE_SHORTCUT_KEY);
  const hideTitle = t('sidebar.hide', { shortcut: shortcutLabel(SIDEBAR_SHORTCUT_KEY) });

  // Text u Připnout jen od výchozí šířky — užšímu sidebaru by z hlavičky
  // vytlačil název aplikace (zbyla by z něj jedna litera).
  const pinLabelShown = $derived(width == null || width >= sidebarPanelStore.limits.defaultWidth);

  function openPalette() {
    paletteStore.openPalette();
    // Na mobilu by drawer zůstal přes overlay palety.
    if (layoutStore.isMobile) layoutStore.closeDrawer();
  }

  // Vstup do ChatPanelu z chrome (UI shells Fáze 5) — nová konverzace
  // zdědí scope z aktivní sekce. Gate = Chat leaf ve stromu (týž výraz
  // jako capability `chat` v /_ui/dashboard).
  const hasChat = $derived(
    navigationStore.mode === 'app'
      && (navigationStore.appNavTree ?? []).some((n) => n?.type === 'chat'),
  );

  function toggleChatPanel() {
    if (chatPanelStore.isOpen) {
      chatPanelStore.close();
      return;
    }
    chatStore.newConversation(navigationStore.activeSection);
    chatPanelStore.open();
    if (layoutStore.isMobile) layoutStore.closeDrawer();
  }
</script>

<nav
  class="shpd-sidebar"
  data-testid="sidebar"
  class:shpd-sidebar--concealed={concealed}
  style:--shpd-sidebar-width={width != null ? `${width}rem` : null}
>
  <div class="shpd-sidebar__header">
    <BrandingHeader />
    <div class="shpd-sidebar__header-actions">
      <!-- Lupa = trigger command palety. -->
      <button
        class="shpd-sidebar__toggle"
        onclick={openPalette}
        title={searchTitle}
        aria-label={searchTitle}
      >
        <Icon icon={iconSearch} size="sm" />
      </button>
      {#if hasChat}
        <button
          class="shpd-sidebar__toggle"
          onclick={toggleChatPanel}
          title={t('chat.panel.title')}
          aria-label={t('chat.panel.title')}
        >
          <Icon icon={iconChat} size="sm" />
        </button>
      {/if}
      {#if layoutStore.isMobile}
        <!-- Na mobilu je místo skrytí ✕, které zavře drawer — skrytý stav
             se na telefonu nepoužívá (drawer je buď otevřený, nebo zavřený). -->
        <button
          class="shpd-sidebar__toggle"
          onclick={() => layoutStore.closeDrawer()}
          aria-label={t('app.menu.close')}
        >
          <Icon icon={iconClose} size="sm" />
        </button>
      {:else if peek}
        <!-- Vysunutý sidebar: Připnout ho vrátí natrvalo (#218 U3). -->
        <button
          class="shpd-sidebar__pin"
          data-testid="sidebar-pin"
          onclick={() => sidebarPanelStore.pin()}
          title={t('sidebar.pin')}
          aria-label={t('sidebar.pin')}
        >
          <Icon icon={iconPin} size="sm" />
          {#if pinLabelShown}<span>{t('sidebar.pin')}</span>{/if}
        </button>
      {:else}
        <button
          class="shpd-sidebar__toggle"
          data-testid="sidebar-hide"
          onclick={() => sidebarPanelStore.hide()}
          title={hideTitle}
          aria-label={hideTitle}
        >
          <Icon icon={iconCollapse} size="sm" />
        </button>
      {/if}
    </div>
  </div>

  {#if navigationStore.mode !== 'app'}
    <ModeBackBar />
  {/if}

  <div class="shpd-sidebar__nav">
    {#if loading}
      <div class="shpd-sidebar__status">
        <Icon icon={iconSpinner} spin size="sm" />
        <span>{t('common.loading')}</span>
      </div>
    {:else if error}
      <div class="shpd-sidebar__status shpd-sidebar__status--error">
        <span class="shpd-sidebar__status-icon"><Icon icon={iconWarning} size="sm" /></span>
        <span>{error}</span>
      </div>
    {:else}
      <!-- Badge stavů sekcí jen v app módu — settings/account strom je nemá. -->
      <NavTree
        tree={navTree}
        activeId={navigationStore.activeId}
        onNavigate={handleItemClick}
        sectionBadges={navigationStore.mode === 'app' ? sectionBadgesStore.badges : {}}
      />
    {/if}
  </div>

  {#if !concealed}
    <UserMenu {onOpenThemePanel} />
  {/if}
</nav>

<style>
  .shpd-sidebar {
    display: flex;
    flex-direction: column;
    width: var(--shpd-sidebar-width);
    height: 100%;
    /* Shorthand kvůli custom gradientu (--shpd-sidebar-bg-image je
       image, ne barva) — token existuje jen jako inline property
       z theme storu, jinak platí fallback na solid barvu. */
    background: var(--shpd-sidebar-bg-image, var(--shpd-color-bg-sidebar));
    /* Hrana vůči obsahu (#221 D225) — viditelná jen v tmavém vzhledu,
       jinak průhledná. Jde dovnitř (`border-box`), šířka se nemění.
       Ne přes `inset` stín: aktivní položka by čáru přerušila. */
    border-right: 1px solid var(--shpd-color-sidebar-edge);
    color: var(--shpd-color-text-sidebar);
    flex-shrink: 0;
    /* Šířka nemá `transition` — při tažení hrany by se za ukazatelem
       opožďovala (design-system §8 Nastavitelné panely). */
    overflow: hidden;
  }

  /* Skrytý sidebar zůstává v DOM (stav stromu, načtená navigace), jen se
     nekreslí. */
  .shpd-sidebar--concealed {
    display: none;
  }

  .shpd-sidebar__header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--shpd-space-sm);
    height: var(--shpd-header-height);
    padding: 0 var(--shpd-space-md);
    flex-shrink: 0;
    border-bottom: 1px solid var(--shpd-color-bg-sidebar-border);
  }

  .shpd-sidebar__nav {
    flex: 1;
    overflow-y: auto;
    min-height: 0;
  }

  .shpd-sidebar__header-actions {
    display: flex;
    align-items: center;
    gap: 0.125rem;
    flex-shrink: 0;
  }

  .shpd-sidebar__toggle {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 1.75rem;
    height: 1.75rem;
    color: var(--shpd-color-text-sidebar-muted);
    border-radius: var(--shpd-radius-sm);
    transition: color 0.15s, background-color 0.15s;
    flex-shrink: 0;
  }

  .shpd-sidebar__toggle:hover {
    color: var(--shpd-color-text-sidebar);
    background-color: var(--shpd-color-bg-sidebar-hover);
  }

  /* Připnout ve vysunutém sidebaru — ikona s textem. */
  .shpd-sidebar__pin {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-xs);
    height: 1.75rem;
    padding: 0 var(--shpd-space-sm);
    color: var(--shpd-color-text-sidebar);
    font-size: var(--shpd-font-size-sm);
    white-space: nowrap;
    border-radius: var(--shpd-radius-sm);
    transition: background-color 0.15s;
    flex-shrink: 0;
  }

  .shpd-sidebar__pin:hover {
    background-color: var(--shpd-color-bg-sidebar-hover);
  }

  .shpd-sidebar__status {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-sm);
    padding: var(--shpd-space-md);
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-sidebar-muted);
  }

  /* Chyba na pozadí sidebaru: tónová barva tu nedá kontrast textu ani
     ikony (`danger-text` na výchozím sidebaru 2,6 : 1, vlastní vzhled barvu
     sidebaru mění). Text i ikona proto mají barvu textu sidebaru — tón
     nenese ani ikona, význam nese její tvar a text (#153 D89). */
  .shpd-sidebar__status--error {
    color: var(--shpd-color-text-sidebar);
  }

  .shpd-sidebar__status-icon {
    flex: none;
    color: var(--shpd-color-text-sidebar);
  }
</style>
