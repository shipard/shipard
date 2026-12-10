<script>
  // Dělené tlačítko (#199 D20, docs/design-system.md §8 → Dělené tlačítko):
  // hlavní akce a vedle ní šipka s nabídkou vzácnějších variant TÉŽE akce
  // („Uzavřít jako vyřešené“ ▾ „Uzavřít bez řešení“). Pro nesouvisející
  // akce je kebab (`KebabMenu`).
  //
  // Props:
  //   label      popisek hlavní části
  //   variant    'secondary' (výchozí) | 'primary'
  //   disabled   neaktivní obě části
  //   loading    hlavní část ukáže spinner, obě části jsou neaktivní
  //   onclick    klik na hlavní část
  //   items      [{key, label, danger?, disabled?, testid?, run}] — nabídka
  //              šipky. Bez položek se kreslí obyčejné tlačítko.
  //   menuLabel  popisek šipky pro čtečky (výchozí „Další možnosti“)
  //   placement  'bottom' | 'top' — strana nabídky; když se nevejde,
  //              Popover ji překlopí sám
  //   testid     `data-testid` hlavní části; šipka nese `<testid>-menu`,
  //              položky `item.testid`
  import Button from './Button.svelte';
  import Icon from './Icon.svelte';
  import Popover from './Popover.svelte';
  import MenuItems from './MenuItems.svelte';
  import { iconChevronDown } from '../../icons.js';
  import { t } from '../../i18n/index.js';

  let {
    label,
    variant = 'secondary',
    disabled = false,
    loading = false,
    onclick,
    items = [],
    menuLabel = t('splitButton.menu'),
    placement = 'bottom',
    testid = undefined,
  } = $props();

  let open = $state(false);
  let anchor = $state(null);

  const inactive = $derived(disabled || loading);

  // Klik mimo řeší Popover a kotvu vynechává — druhé ťuknutí na šipku proto
  // zavírá tady.
  function toggle() { open = !open; }
  function close() { open = false; }

  // Nejdřív zavřít, pak spustit — stejně jako kebab (docs/frontend.md →
  // Past: zavírání menu z handleru položky).
  function runItem(item) {
    close();
    item.run?.();
  }

  // Neaktivní tlačítko nabídku nedrží otevřenou (akce se právě provádí).
  $effect(() => {
    if (inactive) open = false;
  });
</script>

{#if items.length === 0}
  <Button {label} {variant} {disabled} {loading} {onclick} {testid} />
{:else}
  <span class="shpd-split shpd-split--{variant}" class:shpd-split--inactive={inactive}>
    <button
      type="button"
      class="shpd-split__main"
      disabled={inactive}
      data-testid={testid}
      {onclick}
    >
      {#if loading}
        <span class="shpd-split__spinner" aria-hidden="true"></span>
      {/if}
      <span class="shpd-split__label">{label}</span>
    </button>
    <button
      type="button"
      class="shpd-split__toggle"
      bind:this={anchor}
      disabled={inactive}
      aria-label={menuLabel}
      aria-haspopup="menu"
      aria-expanded={open}
      data-testid={testid ? `${testid}-menu` : undefined}
      onclick={toggle}
    >
      <Icon icon={iconChevronDown} size="sm" />
    </button>
  </span>

  {#if open}
    <Popover open={true} {anchor} {placement} flush onClose={close}>
      <MenuItems {items} onPick={runItem} />
    </Popover>
  {/if}
{/if}

<style>
  /* Jedno tlačítko výšky ovládacího prvku rozdělené svislou čarou. Vzhled
     částí odpovídá `Button` téže varianty (výška, písmo, odsazení, rámeček
     ovládacího prvku — §8 Výška ovládacího prvku); zaoblené jsou jen vnější
     rohy. */
  .shpd-split {
    display: inline-flex;
    align-items: stretch;
    height: var(--shpd-control-height);
    max-width: 100%;
    min-width: 0;
    flex: none;
  }

  .shpd-split__main,
  .shpd-split__toggle {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    box-sizing: border-box;
    height: 100%;
    font-family: var(--shpd-font-family);
    font-size: var(--shpd-font-size-control);
    font-weight: 500;
    line-height: 1;
    border: 1px solid transparent;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease;
  }

  .shpd-split__main {
    gap: var(--shpd-space-sm);
    min-width: 0;
    padding: 0 var(--shpd-space-lg);
    border-right: none;
    border-radius: var(--shpd-radius-md) 0 0 var(--shpd-radius-md);
    white-space: nowrap;
  }

  .shpd-split__label {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  /* Šipka: čtverec výšky ovládacího prvku, od hlavní části ho dělí čára. */
  .shpd-split__toggle {
    width: var(--shpd-control-height);
    flex-shrink: 0;
    padding: 0;
    border-radius: 0 var(--shpd-radius-md) var(--shpd-radius-md) 0;
  }

  .shpd-split__main:disabled,
  .shpd-split__toggle:disabled {
    cursor: not-allowed;
  }

  .shpd-split--inactive {
    opacity: 0.6;
  }

  /* Secondary — rámeček ovládacího prvku, dělicí čára v barvě čar. */
  .shpd-split--secondary .shpd-split__main,
  .shpd-split--secondary .shpd-split__toggle {
    background-color: var(--shpd-color-bg);
    color: var(--shpd-color-text);
    border-color: var(--shpd-color-border-control);
  }

  .shpd-split--secondary .shpd-split__toggle {
    border-left-color: var(--shpd-color-border);
  }

  /* Neaktivní prvek nemá rámeček ovládacího prvku (D109). */
  .shpd-split--secondary.shpd-split--inactive .shpd-split__main,
  .shpd-split--secondary.shpd-split--inactive .shpd-split__toggle {
    border-color: var(--shpd-color-border);
  }

  .shpd-split--secondary .shpd-split__main:hover:not(:disabled),
  .shpd-split--secondary .shpd-split__toggle:hover:not(:disabled) {
    background-color: var(--shpd-color-bg-hover);
  }

  /* Primary — plná plocha, dělicí čára z barvy textu na výplni. */
  .shpd-split--primary .shpd-split__main,
  .shpd-split--primary .shpd-split__toggle {
    background-color: var(--shpd-color-primary);
    color: var(--shpd-color-text-on-fill);
    border-color: var(--shpd-color-primary);
  }

  .shpd-split--primary .shpd-split__toggle {
    border-left-color: color-mix(in srgb, var(--shpd-color-text-on-fill) 40%, transparent);
  }

  .shpd-split--primary .shpd-split__main:hover:not(:disabled),
  .shpd-split--primary .shpd-split__toggle:hover:not(:disabled) {
    background-color: var(--shpd-color-primary-hover);
  }

  .shpd-split__spinner {
    display: inline-block;
    width: 0.875rem;
    height: 0.875rem;
    border: 2px solid currentColor;
    border-top-color: transparent;
    border-radius: 50%;
    animation: shpd-split-spin 0.6s linear infinite;
    flex-shrink: 0;
  }

  @keyframes shpd-split-spin {
    to { transform: rotate(360deg); }
  }

  /* Telefon: výška ovládacího prvku je tu vyšší sama (token), šipka dostává
     dotykovou šířku 44 px. */
  @media (max-width: 48rem) {
    .shpd-split__toggle {
      width: 2.75rem;
    }
  }
</style>
