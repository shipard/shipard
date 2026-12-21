<script>
  // Chrome primitiv: „← Zpět do aplikace" v settings/account módu.
  import Icon from '../ui/Icon.svelte';
  import { iconChevronLeft } from '../../icons.js';
  import { navigationStore } from '../../stores/navigation.svelte.js';
  import { layoutStore } from '../../stores/layout.svelte.js';
  import { t } from '../../i18n/index.js';

  // Výstup ze sekundárního módu (Nastavení aplikace i Nastavení účtu) zpět
  // do aplikace. Na mobilu navíc zavři drawer — exitToApp neprochází přes
  // AppShell.handleNavigate, takže by drawer zůstal otevřený.
  function handleExitToApp() {
    navigationStore.exitToApp();
    if (layoutStore.isMobile) layoutStore.closeDrawer();
  }
</script>

<div class="shpd-modeback">
  <button class="shpd-modeback__button" onclick={handleExitToApp}>
    <Icon icon={iconChevronLeft} size="sm" />
    <span>{t('sidebar.backToApp')}</span>
  </button>
</div>

<style>
  .shpd-modeback {
    padding: var(--shpd-space-sm);
    border-bottom: 1px solid var(--shpd-color-bg-sidebar-border);
    flex-shrink: 0;
  }

  .shpd-modeback__button {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-sm);
    width: 100%;
    padding: var(--shpd-space-xs) var(--shpd-space-sm);
    background: transparent;
    border: none;
    border-radius: var(--shpd-radius-sm);
    color: var(--shpd-color-text-sidebar);
    font-size: var(--shpd-font-size-sm);
    cursor: pointer;
    text-align: left;
    transition: background-color 0.15s;
  }

  .shpd-modeback__button:hover {
    background-color: var(--shpd-color-bg-sidebar-hover);
  }
</style>
