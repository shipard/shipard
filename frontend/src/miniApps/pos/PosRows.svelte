<script>
  // Řádky prodeje (#222 U20): text, množství × cena, částka a tlačítka − / +.
  // Klepnutí na řádek otevře jeho úpravu. Naposledy přidaný nebo změněný
  // řádek se posune do zobrazení.
  //
  // Props:
  //   rows       řádky prodeje (saleRows.js)
  //   rejected   indexy řádků, které server odmítl (Set)
  //   focusKey   klíč řádku, který má být vidět
  //   onStep     (key, ±1)
  //   onEdit     (key)
  import Icon from '../../components/ui/Icon.svelte';
  import { iconAdd, iconDecrease, iconDelete } from '../../icons.js';
  import { t } from '../../i18n/index.js';
  import { formatPrice, formatQuantityUnit } from './display.js';
  import { ONE_MILLI } from './money.js';
  import { rowAmount } from './saleRows.js';

  let { rows = [], rejected = new Set(), focusKey = null, focusSeq = 0, onStep, onEdit } = $props();

  let list = $state(null);

  $effect(() => {
    void focusSeq;
    if (focusKey === null || list === null) return;
    const node = list.querySelector(`[data-row-key="${CSS.escape(focusKey)}"]`);
    node?.scrollIntoView({ block: 'nearest' });
  });
</script>

{#if rows.length === 0}
  <p class="shpd-pos-rows__empty" data-testid="pos-rows-empty">{t('posApp.rows.empty')}</p>
{:else}
  <ul class="shpd-pos-rows" bind:this={list} data-testid="pos-rows">
    {#each rows as row, index (row.key)}
      <li
        class="shpd-pos-row"
        class:shpd-pos-row--rejected={rejected.has(index)}
        class:shpd-pos-row--focus={row.key === focusKey}
        data-row-key={row.key}
        data-testid="pos-row"
      >
        <button type="button" class="shpd-pos-row__main" onclick={() => onEdit?.(row.key)} aria-label={t('posApp.rows.edit', { text: row.text })} data-testid="pos-row-edit">
          <span class="shpd-pos-row__text" data-testid="pos-row-text">{row.text}</span>
          <span class="shpd-pos-row__detail" data-testid="pos-row-detail">{formatQuantityUnit(row.quantity, row.unit)} × {formatPrice(row.price)}</span>
        </button>
        <span class="shpd-pos-row__amount" data-testid="pos-row-amount">{formatPrice(rowAmount(row))}</span>
        <span class="shpd-pos-row__steps">
          <button
            type="button"
            class="shpd-pos-row__step"
            onclick={() => onStep?.(row.key, -1)}
            aria-label={row.quantity <= ONE_MILLI ? t('posApp.rows.remove', { text: row.text }) : t('posApp.rows.decrease', { text: row.text })}
            data-testid="pos-row-minus"
          >
            <Icon icon={row.quantity <= ONE_MILLI ? iconDelete : iconDecrease} size="sm" />
          </button>
          <button type="button" class="shpd-pos-row__step" onclick={() => onStep?.(row.key, 1)} aria-label={t('posApp.rows.increase', { text: row.text })} data-testid="pos-row-plus">
            <Icon icon={iconAdd} size="sm" />
          </button>
        </span>
      </li>
    {/each}
  </ul>
{/if}

<style>
  .shpd-pos-rows {
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .shpd-pos-rows__empty {
    margin: 0;
    padding: var(--shpd-space-xl) var(--shpd-space-md);
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-body);
    text-align: center;
  }

  .shpd-pos-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto auto;
    align-items: center;
    gap: var(--shpd-space-sm);
    padding: var(--shpd-space-xs) var(--shpd-space-sm) var(--shpd-space-xs) 0;
    border-bottom: 1px solid var(--shpd-color-border);
    border-left: 4px solid transparent; /* stavový proužek řádku */
  }

  .shpd-pos-row--focus {
    background-color: var(--shpd-color-bg-hover);
  }

  .shpd-pos-row--rejected {
    border-left-color: var(--shpd-color-danger-mark);
  }

  .shpd-pos-row__main {
    display: flex;
    flex-direction: column;
    gap: 0.125rem;
    min-width: 0;
    min-height: 3rem;
    justify-content: center;
    padding: var(--shpd-space-xs) var(--shpd-space-sm);
    background: transparent;
    border: 0;
    border-radius: var(--shpd-radius-sm);
    color: var(--shpd-color-text);
    font: inherit;
    text-align: left;
    cursor: pointer;
    touch-action: manipulation;
  }

  .shpd-pos-row__main:hover {
    background-color: var(--shpd-color-bg-hover);
  }

  .shpd-pos-row__main:focus-visible,
  .shpd-pos-row__step:focus-visible {
    outline: 2px solid var(--shpd-color-border-focus);
    outline-offset: -2px;
  }

  .shpd-pos-row__text {
    overflow: hidden;
    font-size: var(--shpd-font-size-control);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .shpd-pos-row__detail {
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-body);
    font-variant-numeric: tabular-nums;
  }

  .shpd-pos-row__amount {
    font-size: var(--shpd-font-size-control);
    font-weight: var(--shpd-font-weight-strong);
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }

  .shpd-pos-row__steps {
    display: flex;
    gap: var(--shpd-space-xs);
  }

  .shpd-pos-row__step {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 2.75rem;
    height: 2.75rem;
    padding: 0;
    background-color: var(--shpd-color-bg);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    color: var(--shpd-color-text);
    cursor: pointer;
    touch-action: manipulation;
  }

  .shpd-pos-row__step:hover {
    background-color: var(--shpd-color-bg-hover);
  }
</style>
