<script>
  /**
   * Tlačítko filtru v liště vieweru (#213 U4). Výška a rámeček ovládacího
   * prvku (vzor spouštěče výběru období, #156):
   *
   *   - neaktivní: „Popisek ▾“;
   *   - aktivní: „Popisek: **hodnota** ▾“ na podbarvení, dlouhá hodnota
   *     ořezaná (plná v `title`);
   *   - `checkbox` je přepínací tlačítko bez šipky (`aria-pressed`).
   *
   * Klik otevře popover s ovládáním filtru — select jako seznam voleb,
   * ostatní typy pole (`ViewerFilterField`) — a dole „Zrušit filtr“.
   * Skrytý filtr (`hidden`, jen z prokliku) jde jen zrušit.
   */
  import Popover from '../ui/Popover.svelte';
  import MenuItems from '../ui/MenuItems.svelte';
  import ViewerFilterField from './ViewerFilterField.svelte';
  import { t } from '../../i18n/index.js';
  import {
    PLACEMENT_HIDDEN,
    placementOf,
    isActiveValue,
    filterOptions,
    isFilterDisabled,
  } from '../../utils/viewerFilters.js';

  let {
    filter,
    value = '',
    values = {},
    /** Popisek aktivní hodnoty (`filterValueLabel`). */
    valueLabel = '',
    /** Neviditelná kopie pro měření šířky lišty — bez `data-testid`. */
    measure = false,
    onChange,
  } = $props();

  let open = $state(false);
  let anchorEl = $state(null);

  const active = $derived(isActiveValue(value));
  const hidden = $derived(placementOf(filter) === PLACEMENT_HIDDEN);
  const disabled = $derived(isFilterDisabled(filter, values));

  const optionItems = $derived(
    filter.type === 'select' && !hidden
      ? filterOptions(filter, values).map(o => ({
          key: String(o.value),
          label: o.label,
          selected: String(o.value) === String(value ?? ''),
          run: () => onChange?.(String(o.value)),
        }))
      : [],
  );

  function close() {
    open = false;
  }

  function clear() {
    close();
    onChange?.('');
  }

  // Bublinu nejdřív zavřít, pak provést volbu (docs/frontend.md → Past:
  // zavírání menu z handleru položky).
  function pick(item) {
    close();
    item.run();
  }
</script>

{#if filter.type === 'checkbox'}
  <button
    type="button"
    class="shpd-filter-btn"
    class:shpd-filter-btn--active={active}
    aria-pressed={active}
    data-testid={measure ? undefined : 'viewer-filter'}
    data-filter-id={filter.id}
    onclick={() => onChange?.(active ? '' : '1')}
  >
    <span class="shpd-filter-btn__label">{filter.label}</span>
  </button>
{:else}
  <button
    type="button"
    class="shpd-filter-btn"
    class:shpd-filter-btn--active={active}
    bind:this={anchorEl}
    {disabled}
    aria-haspopup="dialog"
    aria-expanded={open}
    title={active ? `${filter.label}: ${valueLabel}` : undefined}
    data-testid={measure ? undefined : 'viewer-filter'}
    data-filter-id={filter.id}
    onclick={() => { open = !open; }}
  >
    <span class="shpd-filter-btn__label">{filter.label}{active ? ':' : ''}</span>
    {#if active}
      <span class="shpd-filter-btn__value">{valueLabel}</span>
    {/if}
    <span class="shpd-filter-btn__arrow" aria-hidden="true">▾</span>
  </button>

  <Popover
    {open}
    anchor={anchorEl}
    placement="bottom"
    width={filter.type === 'period' ? 'content' : filter.type === 'select' || hidden ? 'auto' : '18rem'}
    flush
    testid="viewer-filter-popover"
    onClose={close}
  >
    {#if hidden}
      <!-- Skrytý filtr hodnotu měnit neumí — jen ji ukáže a jde zrušit. -->
      <div class="shpd-filter-btn__body shpd-filter-btn__body--note">{valueLabel}</div>
    {:else if filter.type === 'select'}
      <MenuItems items={optionItems} onPick={pick} />
    {:else}
      <div class="shpd-filter-btn__body">
        <ViewerFilterField
          {filter}
          {value}
          {values}
          {valueLabel}
          hideLabel
          autofocus
          onChange={(next, label) => onChange?.(next, label)}
          onCommit={close}
        />
      </div>
    {/if}
    {#if active}
      <div class="shpd-filter-btn__footer">
        <button type="button" class="shpd-filter-btn__clear" data-testid="viewer-filter-clear" onclick={clear}>
          {t('viewer.filters.clear')}
        </button>
      </div>
    {/if}
  </Popover>
{/if}

<style>
  /* Ovládací prvek lišty (#156 D106–D109): výška, písmo a rámeček z tokenů,
     stejně jako pole hledání a tlačítko vedle něj. */
  .shpd-filter-btn {
    display: inline-flex;
    align-items: center;
    gap: var(--shpd-space-xs);
    box-sizing: border-box;
    height: var(--shpd-control-height);
    max-width: 100%;
    padding: 0 var(--shpd-space-sm);
    background-color: var(--shpd-color-bg);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    color: var(--shpd-color-text);
    font-size: var(--shpd-font-size-control);
    font-family: var(--shpd-font-family);
    white-space: nowrap;
    cursor: pointer;
    flex-shrink: 0;
  }

  .shpd-filter-btn:hover:not(:disabled) {
    background-color: var(--shpd-color-bg-hover);
  }

  .shpd-filter-btn:focus-visible {
    outline: none;
    border-color: var(--shpd-color-border-focus);
    box-shadow: 0 0 0 2px var(--shpd-color-focus-ring);
  }

  .shpd-filter-btn:disabled {
    opacity: 0.6;
    cursor: not-allowed;
    border-color: var(--shpd-color-border);
  }

  /* Aktivní filtr — podbarvení, při najetí myší o stupeň silnější. */
  .shpd-filter-btn--active {
    background-color: var(--shpd-color-primary-soft);
  }

  .shpd-filter-btn--active:hover:not(:disabled) {
    background-color: var(--shpd-color-primary-soft-2);
  }

  /* Hodnota tučně, dlouhá se ořízne — plná je v title tlačítka. */
  .shpd-filter-btn__value {
    max-width: 14rem;
    overflow: hidden;
    text-overflow: ellipsis;
    font-weight: 600;
  }

  .shpd-filter-btn__arrow {
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-sm);
  }

  .shpd-filter-btn__body {
    padding: var(--shpd-space-md);
  }

  .shpd-filter-btn__body--note {
    max-width: 20rem;
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text);
    overflow-wrap: anywhere;
  }

  .shpd-filter-btn__footer {
    padding: var(--shpd-space-xs) var(--shpd-space-md) var(--shpd-space-sm);
    border-top: 1px solid var(--shpd-color-border);
  }

  .shpd-filter-btn__clear {
    padding: var(--shpd-space-xs) 0;
    border: none;
    background: none;
    font-family: inherit;
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-primary-text);
    cursor: pointer;
  }

  .shpd-filter-btn__clear:hover {
    text-decoration: underline;
  }
</style>
