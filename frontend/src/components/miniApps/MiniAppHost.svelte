<script>
  // Hostitel miniaplikací (#184 U6, docs/mini-apps.md): obal na celou
  // obrazovku pro dokument na adrese `/app/<id>/` — lišta s ikonou a názvem,
  // přepínač miniaplikací (jen když jich uživatel má víc), uživatel
  // s odhlášením a odkazem do Shipardu; pod obsahem stavový řádek, nad vším
  // globální oznámení. `App.svelte` ho načítá dynamickým importem místo
  // `AppShell` — z hlavní aplikace (AppShell, Sidebar, ContentArea, shelly)
  // neimportuje nic, hlídá `tests/Unit/miniAppImports.test.mjs`.
  //
  // Komponentu miniaplikace bere z registru `miniApps/index.js` podle klíče
  // `component` ze seznamu `GET /_ui/mini-apps`. Miniaplikace, kterou seznam
  // nemá (neznámá, vypnutý modul, jen pro správce) nebo kterou nezná build,
  // dostane obrazovku s hláškou a odkazem do Shipardu.
  //
  // Položky stavového řádku jsou tu jen k přečtení — jejich navigační akce
  // vedou na obrazovky hlavní aplikace, proto se nenabízejí.
  //
  // Props:
  //   miniAppId  id miniaplikace z adresy dokumentu
  import StatusBar from '../layout/StatusBar.svelte';
  import Button from '../ui/Button.svelte';
  import GlobalToast from '../ui/GlobalToast.svelte';
  import Icon from '../ui/Icon.svelte';
  import MenuItems from '../ui/MenuItems.svelte';
  import Notice from '../ui/Notice.svelte';
  import Popover from '../ui/Popover.svelte';
  import { list, miniAppApi } from '../../api/miniApps.js';
  import { iconChevronDown, iconUser, resolveIcon } from '../../icons.js';
  import { t } from '../../i18n/index.js';
  import { loadMiniAppComponent } from '../../miniApps/index.js';
  import { mainAppUrl, miniAppUrl, openMainApp } from '../../miniApps/route.js';
  import { appInfoStore } from '../../stores/appInfo.svelte.js';
  import { authStore } from '../../stores/auth.svelte.js';
  import { signOut } from '../../stores/signOut.js';
  import { statusItemsStore } from '../../stores/statusItems.svelte.js';
  import { applyStatusBarOffset } from '../../utils/statusBarOffset.js';

  let { miniAppId } = $props();

  // 'loading' | 'ready' | 'unknown' | 'failed'
  let status = $state('loading');
  let apps = $state([]);
  let app = $state(null);
  let Component = $state(null);

  // Adresa se za běhu nemění, id tedy taky ne — `$derived` jen kvůli
  // pravidlu Svelte o čtení propu mimo reaktivní kontext.
  let api = $derived(miniAppApi(miniAppId));

  async function load() {
    status = 'loading';
    const response = await list();
    if (response === null) {
      // Relace skončila — zpět na přihlášení, adresa miniaplikace zůstává.
      authStore.clearAuth();
      return;
    }
    if (!response.success) {
      status = 'failed';
      return;
    }
    apps = response.data ?? [];
    const found = apps.find((item) => item.id === miniAppId) ?? null;
    const pending = found ? loadMiniAppComponent(found.component) : null;
    if (pending === null) {
      status = 'unknown';
      return;
    }
    try {
      Component = await pending;
      app = found;
      status = 'ready';
    } catch {
      status = 'failed';
    }
  }

  load();

  // Položky stavového řádku — stejný store a životní cyklus jako v AppShell.
  $effect(() => {
    statusItemsStore.start();
    return () => statusItemsStore.stop();
  });

  // Řádek je v miniaplikaci i na telefonu (hostitel nemá horní lištu
  // s indikátorem); fixní vrstvy u spodního okraje stojí nad ním.
  $effect(() => {
    if (statusItemsStore.items.length === 0) return;
    return applyStatusBarOffset();
  });

  // Titulek okna = název miniaplikace. `appInfoStore` ho při každém načtení
  // přepisuje názvem zdroje dat, proto efekt čte i jeho název; po odchodu
  // (odhlášení) se vrací titulek aplikace.
  let title = $derived(app?.name ?? t('miniApps.title'));
  $effect(() => {
    void appInfoStore.shortName;
    document.title = title;
    return () => appInfoStore.apply();
  });

  // Přepínač miniaplikací — každá je vlastní dokument, přepnutí je
  // přechod na její adresu.
  let switcherOpen = $state(false);
  let switcherAnchor = $state(null);
  let switchable = $derived(apps.length > 1 || (apps.length === 1 && apps[0].id !== miniAppId));
  let switcherItems = $derived(apps.map((item) => ({
    key: item.id,
    label: item.name,
    selected: item.id === miniAppId,
    testid: `mini-app-switch-${item.id}`,
    run: () => {
      if (item.id !== miniAppId) window.location.assign(miniAppUrl(item.id));
    },
  })));

  let userOpen = $state(false);
  let userAnchor = $state(null);
  let userName = $derived(authStore.user?.full_name ?? '');
  const userItems = [
    { key: 'shipard', label: t('miniApps.openShipard'), testid: 'mini-app-open-shipard', run: openMainApp },
    // Odhlášení platí pro celý prohlížeč — relaci sdílí i hlavní aplikace.
    { key: 'logout', label: t('sidebar.logout'), testid: 'mini-app-logout', run: signOut },
  ];

  // Nejdřív zavřít bublinu, pak spustit (docs/frontend.md → Past: zavírání
  // menu z handleru položky).
  function pick(item, close) {
    close();
    item.run();
  }

  function goToMainApp() {
    window.location.assign(mainAppUrl());
  }

  function reload() {
    window.location.reload();
  }
</script>

<div class="shpd-miniapp" data-testid="mini-app-host" data-mini-app={miniAppId} data-status={status}>
  <header class="shpd-miniapp__bar">
    {#if switchable}
      <button
        type="button"
        class="shpd-miniapp__title shpd-miniapp__title--button"
        bind:this={switcherAnchor}
        onclick={() => (switcherOpen = !switcherOpen)}
        aria-haspopup="menu"
        aria-expanded={switcherOpen}
        aria-label={t('miniApps.switch')}
        data-testid="mini-app-switcher"
      >
        <Icon icon={resolveIcon(app?.icon)} />
        <span class="shpd-miniapp__name">{title}</span>
        <Icon icon={iconChevronDown} size="sm" />
      </button>
      {#if switcherOpen}
        <Popover open={true} anchor={switcherAnchor} placement="bottom" flush onClose={() => (switcherOpen = false)} testid="mini-app-switcher-menu">
          <MenuItems items={switcherItems} onPick={(item) => pick(item, () => (switcherOpen = false))} />
        </Popover>
      {/if}
    {:else}
      <div class="shpd-miniapp__title" data-testid="mini-app-title">
        <Icon icon={resolveIcon(app?.icon)} />
        <span class="shpd-miniapp__name">{title}</span>
      </div>
    {/if}

    <button
      type="button"
      class="shpd-miniapp__user"
      bind:this={userAnchor}
      onclick={() => (userOpen = !userOpen)}
      aria-haspopup="menu"
      aria-expanded={userOpen}
      aria-label={userName === '' ? t('miniApps.userMenu') : undefined}
      data-testid="mini-app-user"
    >
      <Icon icon={iconUser} size="sm" />
      {#if userName !== ''}
        <span class="shpd-miniapp__user-name">{userName}</span>
      {/if}
      <Icon icon={iconChevronDown} size="sm" />
    </button>
    {#if userOpen}
      <Popover open={true} anchor={userAnchor} placement="bottom" flush onClose={() => (userOpen = false)} testid="mini-app-user-menu">
        <MenuItems items={userItems} onPick={(item) => pick(item, () => (userOpen = false))} />
      </Popover>
    {/if}
  </header>

  <main class="shpd-miniapp__content">
    {#if status === 'ready'}
      <svelte:boundary>
        <Component {app} {api} />
        {#snippet failed()}
          <div class="shpd-miniapp__message" data-testid="mini-app-crashed">
            <Notice tone="danger" title={t('miniApps.crashed.title')}>
              {t('miniApps.crashed.text')}
            </Notice>
            <div class="shpd-miniapp__message-actions">
              <Button label={t('miniApps.reload')} variant="primary" onclick={reload} />
            </div>
          </div>
        {/snippet}
      </svelte:boundary>
    {:else if status === 'unknown'}
      <div class="shpd-miniapp__message" data-testid="mini-app-unknown">
        <Notice tone="warning" title={t('miniApps.unknown.title')}>
          {t('miniApps.unknown.text', { id: miniAppId })}
        </Notice>
        <div class="shpd-miniapp__message-actions">
          <Button label={t('miniApps.openShipard')} variant="primary" onclick={goToMainApp} testid="mini-app-go-shipard" />
        </div>
      </div>
    {:else if status === 'failed'}
      <div class="shpd-miniapp__message" data-testid="mini-app-failed">
        <Notice tone="danger" title={t('miniApps.failed.title')}>
          {t('miniApps.failed.text')}
        </Notice>
        <div class="shpd-miniapp__message-actions">
          <Button label={t('miniApps.reload')} variant="primary" onclick={reload} />
          <Button label={t('miniApps.openShipard')} variant="secondary" onclick={goToMainApp} />
        </div>
      </div>
    {:else}
      <p class="shpd-miniapp__loading" role="status">{t('common.loading')}</p>
    {/if}
  </main>

  <!-- Stavový řádek jen k přečtení; ohlášení změn čtečce drží i bez řádku. -->
  <StatusBar bar={true} actions={false} />
</div>

<!-- Globální oznámení (noticeStore) — např. 403 DS_READ_ONLY z client.js. -->
<GlobalToast />

<style>
  /* Sloupec na výšku okna jako obal hlavní aplikace (`AppShell`): lišta,
     obsah, stavový řádek. `100dvh` = viditelná výška na telefonu. */
  .shpd-miniapp {
    display: flex;
    flex-direction: column;
    height: 100vh;
    height: 100dvh;
    overflow: hidden;
    background-color: var(--shpd-color-bg-secondary);
  }

  /* Lišta v barvách chrome aplikace — stejně jako horní lišta na telefonu,
     takže ji barví i vlastní vzhled uživatele. */
  .shpd-miniapp__bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--shpd-space-md);
    flex: none;
    box-sizing: border-box;
    height: var(--shpd-header-height);
    padding: 0 var(--shpd-space-md);
    background-color: var(--shpd-color-bg-sidebar);
    color: var(--shpd-color-text-sidebar);
    border-bottom: 1px solid var(--shpd-color-bg-sidebar-border);
  }

  .shpd-miniapp__title,
  .shpd-miniapp__user {
    display: inline-flex;
    align-items: center;
    gap: var(--shpd-space-sm);
    min-width: 0;
    color: inherit;
    font: inherit;
  }

  .shpd-miniapp__title {
    font-size: var(--shpd-font-size-title);
    font-weight: var(--shpd-font-weight-strong);
  }

  .shpd-miniapp__title--button,
  .shpd-miniapp__user {
    height: var(--shpd-control-height);
    padding: 0 var(--shpd-space-sm);
    background: transparent;
    border: 0;
    border-radius: var(--shpd-radius-sm);
    cursor: pointer;
    transition: background-color 0.15s;
  }

  .shpd-miniapp__title--button {
    font-size: var(--shpd-font-size-title);
    font-weight: var(--shpd-font-weight-strong);
  }

  .shpd-miniapp__user {
    flex: none;
    max-width: 50%;
    font-size: var(--shpd-font-size-body);
  }

  .shpd-miniapp__title--button:hover,
  .shpd-miniapp__title--button[aria-expanded='true'],
  .shpd-miniapp__user:hover,
  .shpd-miniapp__user[aria-expanded='true'] {
    background-color: var(--shpd-color-bg-sidebar-hover);
  }

  .shpd-miniapp__title--button:focus-visible,
  .shpd-miniapp__user:focus-visible {
    outline: 2px solid var(--shpd-color-border-focus);
    outline-offset: -2px;
  }

  .shpd-miniapp__name,
  .shpd-miniapp__user-name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .shpd-miniapp__content {
    flex: 1;
    min-height: 0;
    overflow: auto;
  }

  .shpd-miniapp__message {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
    box-sizing: border-box;
    max-width: 35rem;
    margin: 0 auto;
    padding: var(--shpd-space-xl) var(--shpd-space-md);
  }

  .shpd-miniapp__message-actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--shpd-space-sm);
  }

  .shpd-miniapp__loading {
    margin: 0;
    padding: var(--shpd-space-xl) var(--shpd-space-md);
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-body);
    text-align: center;
  }
</style>
