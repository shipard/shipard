<script>
  // Obsah bubliny stavového řádku (#128 D1, U3): u každé položky štítek,
  // plné vysvětlení, průběh a navigační akce. Sdílí ho bublina jednoho
  // štítku (`StatusChip`), bublina „+N“ (`layout/StatusBar`) i seznam na
  // telefonu (`MobileTopBar`). Texty položek ze serveru jsou už přeložené
  // (U1) — kreslí se, jak přišly.
  //
  // Props:
  //   items     položky ze `statusItemsStore.items`
  //   onAction  () => void — zavolá se po provedení akce (zavření bubliny)
  //   actions   nabízet navigační akce (výchozí ano). Miniaplikace je
  //             vypíná: položky jsou v ní jen k přečtení, cíle akcí jsou
  //             obrazovky hlavní aplikace (#184 U6)
  import Button from './Button.svelte';
  import Icon from './Icon.svelte';
  import { iconInfo, resolveIcon } from '../../icons.js';
  import { t } from '../../i18n/index.js';
  import { NAV_ACTION_KINDS, runNavAction } from '../../utils/navActions.js';

  let { items = [], onAction = () => {}, actions = true } = $props();

  function actionsOf(item) {
    if (!actions) return [];
    return (item.actions ?? []).filter((action) => NAV_ACTION_KINDS.includes(action.kind));
  }

  // Nejdřív zavřít, pak navigovat — cíl akce kreslí jinou obrazovku
  // a bublina by nad ní zůstala viset.
  function run(action) {
    onAction();
    runNavAction(action);
  }
</script>

<ul class="shpd-status-details">
  {#each items as item (item.id)}
    <li class="shpd-status-details__item" data-testid="status-detail-{item.id}">
      <div class="shpd-status-details__title shpd-status-details__title--{item.tone}">
        <Icon icon={resolveIcon(item.icon, iconInfo)} size="sm" />
        <span>{item.label}</span>
      </div>
      {#if item.text}
        <p class="shpd-status-details__text">{item.text}</p>
      {/if}
      {#if item.progress}
        <p class="shpd-status-details__progress">
          {t('statusBar.progress', { done: item.progress.done, total: item.progress.total })}
        </p>
      {/if}
      {#if actionsOf(item).length > 0}
        <div class="shpd-status-details__actions">
          {#each actionsOf(item) as action (action.id)}
            <Button label={action.label} variant="secondary" size="sm" onclick={() => run(action)} />
          {/each}
        </div>
      {/if}
    </li>
  {/each}
</ul>

<style>
  .shpd-status-details {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
    margin: 0;
    padding: var(--shpd-space-xs);
    list-style: none;
  }

  .shpd-status-details__item {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-xs);
  }

  .shpd-status-details__title {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-sm);
    font-size: var(--shpd-font-size-body);
    font-weight: var(--shpd-font-weight-strong);
    color: var(--shpd-color-text);
  }

  /* Ikona s významem je text (D69) — tón nese ikona, nadpis zůstává
     v barvě textu. `info` je klidný stav bez tónu (D5). */
  .shpd-status-details__title :global(.shpd-icon) {
    flex-shrink: 0;
    color: var(--shpd-color-text-secondary);
  }

  .shpd-status-details__title--warning :global(.shpd-icon) {
    color: var(--shpd-color-warning-text);
  }

  .shpd-status-details__title--danger :global(.shpd-icon) {
    color: var(--shpd-color-danger-text);
  }

  .shpd-status-details__text,
  .shpd-status-details__progress {
    margin: 0;
    font-size: var(--shpd-font-size-body);
    line-height: 1.5;
    color: var(--shpd-color-text);
  }

  .shpd-status-details__progress {
    font-size: var(--shpd-font-size-meta);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-status-details__actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--shpd-space-sm);
    margin-top: var(--shpd-space-xs);
  }
</style>
