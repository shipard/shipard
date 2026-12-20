<script>
  // Štítek položky stavového řádku (#128 D1, D5) — sdílený řádkem
  // v `AppShell` i miniaplikacemi (D7). Je to tlačítko: klik otevře bublinu
  // s vysvětlením a akcemi (`StatusItemDetails`), Esc a klik mimo ji zavřou.
  //
  // Klidný stav nevyčnívá (D5, D97): `info` je ikona a text v roli meta;
  // `warning` / `danger` mají ikonu v barvě tónu a štítek `Badge` — tónový
  // text na tónovaném podkladu kreslí jen `Badge` (D90). Bez `title`:
  // vysvětlení je v bublině, tooltip by se na dotyku neukázal vůbec.
  //
  // Props:
  //   item       položka ze `statusItemsStore.items`
  //   iconOnly   jen ikona (úzký řádek) — název nese `aria-label`
  //   placement  strana bubliny (výchozí 'top': řádek je dole)
  //   inert      měřicí kopie: bez bubliny, mimo Tab a bez `data-testid`
  //   actions    nabízet v bublině navigační akce položky (výchozí ano)
  import Badge from './Badge.svelte';
  import Icon from './Icon.svelte';
  import Popover from './Popover.svelte';
  import StatusItemDetails from './StatusItemDetails.svelte';
  import { iconInfo, resolveIcon } from '../../icons.js';
  import { progressText } from '../../utils/statusItems.js';

  let { item, iconOnly = false, placement = 'top', inert = false, actions = true } = $props();

  let open = $state(false);
  let anchor = $state(null);

  let toned = $derived(item.tone === 'warning' || item.tone === 'danger');
  let progress = $derived(progressText(item));

  // Klik mimo řeší Popover a kotvu vynechává — druhý klik na štítek proto
  // zavírá tady.
  function toggle() { open = !open; }
  function close() { open = false; }
</script>

<button
  type="button"
  class="shpd-status-chip shpd-status-chip--{item.tone}"
  class:shpd-status-chip--icon-only={iconOnly}
  bind:this={anchor}
  onclick={toggle}
  tabindex={inert ? -1 : undefined}
  aria-label={iconOnly ? item.label : undefined}
  aria-haspopup="dialog"
  aria-expanded={open}
  data-testid={inert ? undefined : `status-item-${item.id}`}
  data-tone={item.tone}
>
  <Icon icon={resolveIcon(item.icon, iconInfo)} size="sm" />
  {#if !iconOnly}
    {#if toned}
      <Badge style={item.tone} label={item.label} />
    {:else}
      <span class="shpd-status-chip__label">{item.label}</span>
    {/if}
    {#if progress}
      <span class="shpd-status-chip__progress">{progress}</span>
    {/if}
  {/if}
</button>

{#if open && !inert}
  <Popover open={true} {anchor} {placement} onClose={close} testid="status-popover-{item.id}">
    <StatusItemDetails items={[item]} {actions} onAction={close} />
  </Popover>
{/if}

<style>
  .shpd-status-chip {
    display: inline-flex;
    align-items: center;
    gap: var(--shpd-space-xs);
    flex: none;
    box-sizing: border-box;
    min-width: 1.5rem;
    height: 100%;
    padding: 0 var(--shpd-space-xs);
    color: var(--shpd-color-text-secondary);
    background: transparent;
    border: 0;
    border-radius: var(--shpd-radius-sm);
    font: inherit;
    font-size: var(--shpd-font-size-meta);
    white-space: nowrap;
    cursor: pointer;
    transition: background-color 0.15s;
  }

  .shpd-status-chip:hover,
  .shpd-status-chip[aria-expanded='true'] {
    background-color: var(--shpd-color-bg-hover);
  }

  .shpd-status-chip:focus-visible {
    outline: 2px solid var(--shpd-color-border-focus);
    outline-offset: -2px;
  }

  .shpd-status-chip--icon-only {
    justify-content: center;
    width: 1.5rem;
    padding: 0;
  }

  /* Ikona s významem je text (D69): tón jde z `--shpd-color-{tón}-text`. */
  .shpd-status-chip--warning :global(.shpd-icon) {
    color: var(--shpd-color-warning-text);
  }

  .shpd-status-chip--danger :global(.shpd-icon) {
    color: var(--shpd-color-danger-text);
  }
</style>
