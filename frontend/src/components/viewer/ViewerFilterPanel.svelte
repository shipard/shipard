<script>
  /**
   * Panel filtrů vieweru (#213 U10, U11) — stav a všechny filtry pod sebou.
   * Sdílí ho úzká lišta (v bublině pod tlačítkem Filtr) a telefon (panel
   * zdola). Změny platí hned; zavření řeší obal.
   *
   *   - stav: segmentový přepínač, nad čtyři skupiny rozbalovací seznam;
   *   - filtry kromě skrytých (`hidden`), období první;
   *   - aktivní skryté filtry z prokliku jako štítky s × — jdou jen zrušit;
   *   - dole „Zrušit všechny filtry“, když se hodnoty liší od výchozích.
   */
  import SegmentedControl from '../ui/SegmentedControl.svelte';
  import Select from '../ui/Select.svelte';
  import ViewerFilterField from './ViewerFilterField.svelte';
  import ViewerFilterChip from './ViewerFilterChip.svelte';
  import { t } from '../../i18n/index.js';
  import {
    panelFilters,
    activeHiddenFilters,
    filterValueLabel,
    differsFromDefaults,
  } from '../../utils/viewerFilters.js';

  /** Nad tolik skupin je segmentový přepínač nepřehledný. */
  const MAX_SEGMENTS = 4;

  let {
    viewGroups = [],
    activeViewGroup = null,
    onViewGroupChange,
    filters = [],
    values = {},
    knownLabels = {},
    serverLabels = {},
    onFilterChange,
    onFiltersReset,
  } = $props();

  const fields = $derived(panelFilters(filters));
  const hiddenActive = $derived(activeHiddenFilters(filters, values));
  const resettable = $derived(differsFromDefaults(filters, values));
  const groupOptions = $derived(viewGroups.map(g => ({ value: g.id, label: g.label })));

  function labelOf(filter) {
    return filterValueLabel(filter, values[filter.id], { known: knownLabels, labels: serverLabels });
  }
</script>

<div class="shpd-filter-panel" data-testid="viewer-filter-panel">
  {#if viewGroups.length > 0}
    <div class="shpd-filter-panel__field">
      <span class="shpd-filter-panel__label">{t('viewer.filters.state')}</span>
      {#if viewGroups.length <= MAX_SEGMENTS}
        <SegmentedControl
          options={groupOptions}
          value={activeViewGroup}
          label={t('viewer.filters.state')}
          data-testid="viewer-panel-view-group"
          onchange={(group) => onViewGroupChange?.(group)}
        />
      {:else}
        <Select
          value={activeViewGroup}
          options={groupOptions}
          onchange={(e) => onViewGroupChange?.(e.currentTarget.value)}
        />
      {/if}
    </div>
  {/if}

  {#each fields as f (f.id)}
    <ViewerFilterField
      filter={f}
      value={values[f.id] ?? ''}
      {values}
      valueLabel={labelOf(f)}
      inline
      onChange={(value, label) => onFilterChange?.(f.id, value, label)}
    />
  {/each}

  {#if hiddenActive.length > 0}
    <div class="shpd-filter-panel__chips">
      {#each hiddenActive as f (f.id)}
        <ViewerFilterChip
          label={f.label}
          value={labelOf(f)}
          filterId={f.id}
          onRemove={() => onFilterChange?.(f.id, '')}
        />
      {/each}
    </div>
  {/if}

  {#if resettable}
    <div class="shpd-filter-panel__footer">
      <button type="button" class="shpd-filter-panel__reset" data-testid="viewer-filter-reset" onclick={() => onFiltersReset?.()}>
        {t('viewer.filters.clearAll')}
      </button>
    </div>
  {/if}
</div>

<style>
  .shpd-filter-panel {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
    min-width: 0;
  }

  .shpd-filter-panel__field {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-xs);
    min-width: 0;
  }

  .shpd-filter-panel__label {
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-filter-panel__chips {
    display: flex;
    flex-wrap: wrap;
    gap: var(--shpd-space-xs);
  }

  .shpd-filter-panel__footer {
    padding-top: var(--shpd-space-sm);
    border-top: 1px solid var(--shpd-color-border);
  }

  .shpd-filter-panel__reset {
    padding: var(--shpd-space-xs) 0;
    border: none;
    background: none;
    font-family: inherit;
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-primary-text);
    cursor: pointer;
  }

  .shpd-filter-panel__reset:hover {
    text-decoration: underline;
  }
</style>
