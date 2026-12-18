<script>
  /**
   * Stav seznamu v liště vieweru (#213 D188, U7): tlačítko s názvem
   * aktuální skupiny a ▾ (bez popisku „Stav:“), nabídka skupin v bublině.
   * Skupiny (včetně „Vše“) skládá viewer; komponenta se nekreslí u pevné
   * skupiny ani u vieweru bez skupin — to rozhoduje volající.
   */
  import Popover from '../ui/Popover.svelte';
  import MenuItems from '../ui/MenuItems.svelte';
  import { t } from '../../i18n/index.js';

  let {
    /** [{id, label}] */
    groups = [],
    value = null,
    /** Neviditelná kopie pro měření šířky lišty — bez `data-testid`. */
    measure = false,
    onChange,
  } = $props();

  let open = $state(false);
  let anchorEl = $state(null);

  const current = $derived(groups.find(g => g.id === value) ?? null);
  const items = $derived(groups.map(g => ({
    key: g.id,
    label: g.label,
    selected: g.id === value,
    testid: `viewer-view-group:${g.id}`,
    run: () => onChange?.(g.id),
  })));

  function pick(item) {
    open = false;
    item.run();
  }
</script>

<button
  type="button"
  class="shpd-view-group"
  bind:this={anchorEl}
  aria-haspopup="menu"
  aria-expanded={open}
  aria-label={t('viewer.viewGroup.label', { group: current?.label ?? '' })}
  data-testid={measure ? undefined : 'viewer-view-group'}
  onclick={() => { open = !open; }}
>
  <span class="shpd-view-group__value">{current?.label ?? ''}</span>
  <span class="shpd-view-group__arrow" aria-hidden="true">▾</span>
</button>

<Popover {open} anchor={anchorEl} placement="bottom" width="auto" flush onClose={() => { open = false; }}>
  <MenuItems {items} onPick={pick} />
</Popover>

<style>
  /* Ovládací prvek lišty (#156 D106–D109) — stejný jako tlačítko filtru. */
  .shpd-view-group {
    display: inline-flex;
    align-items: center;
    gap: var(--shpd-space-xs);
    box-sizing: border-box;
    height: var(--shpd-control-height);
    padding: 0 var(--shpd-space-sm);
    background-color: var(--shpd-color-bg);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    color: var(--shpd-color-text);
    font-size: var(--shpd-font-size-control);
    font-family: var(--shpd-font-family);
    font-weight: 600;
    white-space: nowrap;
    cursor: pointer;
    flex-shrink: 0;
  }

  .shpd-view-group:hover {
    background-color: var(--shpd-color-bg-hover);
  }

  .shpd-view-group:focus-visible {
    outline: none;
    border-color: var(--shpd-color-border-focus);
    box-shadow: 0 0 0 2px var(--shpd-color-focus-ring);
  }

  .shpd-view-group__arrow {
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-sm);
    font-weight: 400;
  }
</style>
