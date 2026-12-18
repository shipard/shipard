<script>
  /**
   * Štítek aktivního filtru s × (#213 U10, U11): řádek pod hledáním na
   * telefonu a skryté filtry z prokliku v panelu filtrů. Klepnutí na ×
   * filtr zruší; hodnotu štítek měnit neumí.
   */
  import { t } from '../../i18n/index.js';

  let {
    label,
    /** Popisek hodnoty; prázdný u zaškrtávacího filtru. */
    value = '',
    filterId = undefined,
    onRemove,
  } = $props();
</script>

<span class="shpd-filter-chip" data-testid="viewer-filter-chip" data-filter-id={filterId}>
  <span class="shpd-filter-chip__text">
    {label}{#if value}: <strong>{value}</strong>{/if}
  </span>
  <button
    type="button"
    class="shpd-filter-chip__remove"
    aria-label={t('viewer.filters.remove', { label })}
    onclick={() => onRemove?.()}
  >×</button>
</span>

<style>
  .shpd-filter-chip {
    display: inline-flex;
    align-items: center;
    max-width: 100%;
    min-width: 0;
    background-color: var(--shpd-color-primary-soft);
    border-radius: var(--shpd-radius-md);
    color: var(--shpd-color-text);
    font-size: var(--shpd-font-size-sm);
  }

  .shpd-filter-chip__text {
    min-width: 0;
    padding: var(--shpd-space-xs) 0 var(--shpd-space-xs) var(--shpd-space-sm);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  /* Plocha klepnutí na celou výšku štítku. */
  .shpd-filter-chip__remove {
    align-self: stretch;
    min-width: 1.75rem;
    padding: 0 var(--shpd-space-xs);
    border: none;
    border-radius: 0 var(--shpd-radius-md) var(--shpd-radius-md) 0;
    background: none;
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-base);
    font-family: inherit;
    cursor: pointer;
    flex-shrink: 0;
  }

  .shpd-filter-chip__remove:hover {
    color: var(--shpd-color-text);
    background-color: var(--shpd-color-primary-soft-2);
  }

  .shpd-filter-chip__remove:focus-visible {
    outline: none;
    box-shadow: 0 0 0 2px var(--shpd-color-focus-ring);
  }
</style>
