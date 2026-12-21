<script>
  import TableBrowser from '../browser/TableBrowser.svelte';
  import Viewer from '../viewer/Viewer.svelte';
  import Dashboard from '../dashboard/Dashboard.svelte';
  import ChatView from '../chat/ChatView.svelte';
  import SettingsPage from '../settings/SettingsPage.svelte';
  import AccountSecurity from '../account/AccountSecurity.svelte';
  import DsSetup from '../settings/DsSetup.svelte';
  import DsAbout from '../settings/DsAbout.svelte';
  import AddonsPanel from '../settings/AddonsPanel.svelte';
  import ContentTagsSettings from '../settings/ContentTagsSettings.svelte';
  import ThisDevicePanel from '../devices/ThisDevicePanel.svelte';
  import PortalContent from '../portal/PortalContent.svelte';
  import ReportsPage from '../reports/ReportsPage.svelte';
  import CompanyOverview from '../overview/CompanyOverview.svelte';
  import ContentPage from '../page/ContentPage.svelte';
  import { t } from '../../i18n/index.js';

  let { activeItem = null, onOpenThemePanel } = $props();

  // Panel = klientská komponenta registrovaná v module.jsonc `panels[]`;
  // server posílá jen {type: 'panel', panelId}, mapa je tady.
  const panelComponents = {
    accountSecurity: AccountSecurity,
    dsSetup: DsSetup,
    dsAbout: DsAbout,
    addons: AddonsPanel,
    contentTags: ContentTagsSettings,
    thisDevice: ThisDevicePanel,
    hostingPortal: PortalContent,
    reports: ReportsPage,
    companyOverview: CompanyOverview,
  };

  const PanelComponent = $derived(
    activeItem?.type === 'panel' ? (panelComponents[activeItem.panelId] ?? null) : null
  );
</script>

<!-- `data-content-area` (CONTENT_AREA_ATTRIBUTE, utils/viewerSearchFocus.js):
     focus uvnitř obsahu = uživatel po navigaci klikl jinam (#215 D214). -->
<main class="shpd-content" data-content-area>
  {#if activeItem?.type === 'dashboard'}
    <Dashboard item={activeItem} />
  {:else if activeItem?.type === 'chat'}
    <ChatView />
  {:else if activeItem?.type === 'viewer'}
    <Viewer tab={activeItem} />
  {:else if activeItem?.type === 'table'}
    <TableBrowser tab={activeItem} />
  {:else if activeItem?.type === 'page'}
    <SettingsPage tab={activeItem} {onOpenThemePanel} />
  {:else if activeItem?.type === 'contentPage'}
    <!-- Stránka modulu skládaná serverem (#194): jedna komponenta pro
         všechny stránky, pro každou stránku nová instance. -->
    {#key activeItem.pageId}
      <ContentPage item={activeItem} />
    {/key}
  {:else if PanelComponent}
    <!-- item: panel s panelParams (reporty) — ostatní panely prop ignorují -->
    <PanelComponent item={activeItem} />
  {:else if activeItem}
    <!-- Placeholder for future content types (form, …) -->
    <div class="shpd-content__empty">
      <p class="shpd-content__empty-text">{t('app.unsupportedPanel', { type: activeItem.type })}</p>
    </div>
  {:else}
    <div class="shpd-content__empty">
      <p class="shpd-content__empty-text">{t('app.selectMenuItem')}</p>
    </div>
  {/if}
</main>

<style>
  .shpd-content {
    flex: 1;
    overflow-y: auto;
    background-color: var(--shpd-color-bg-secondary);
  }

  .shpd-content__empty {
    display: flex;
    align-items: center;
    justify-content: center;
    height: 100%;
  }

  .shpd-content__empty-text {
    font-size: var(--shpd-font-size-lg);
    color: var(--shpd-color-text-secondary);
  }

</style>
