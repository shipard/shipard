<script>
  // Mřížka období — roky × měsíc | čtvrtletí | pololetí | rok (D8). Sdílí
  // ji výběr období reportů (PeriodPicker) a filtr období viewerů (#213
  // U2): tlačítko filtru i panel filtrů ji kreslí přímo, bez vlastního
  // popoveru. Controlled: dostane hodnotu a onSelect, stav drží rodič.
  // Nabízí jen povolené granularity; u kratšího fiskálního roku jen
  // existující měsíce a celá čtvrtletí / pololetí.
  import { t } from '../../i18n/index.js';

  let {
    /** Roky v pořadí zobrazení (nejnovější první): [{name, months}]. */
    years = [],
    granularities = [],
    /** {fiscalYear (název roku), monthFrom, monthTo} | null = Vše. */
    value = null,
    /** Řádek „Vše“ nad mřížkou — onSelect(null). */
    allowAll = false,
    /** Úzké místo (panel filtrů, telefon): řádek roku se zalamuje místo
     *  vodorovného posuvu — měsíce, čtvrtletí a rok pod sebou. */
    wrap = false,
    onSelect,
  } = $props();

  const showMonths = $derived(granularities.includes('month'));
  const showQuarters = $derived(granularities.includes('quarter'));
  const showHalves = $derived(granularities.includes('halfYear'));
  const showYear = $derived(granularities.includes('year'));

  function select(year, monthFrom, monthTo) {
    onSelect?.({ fiscalYear: String(year.name), monthFrom, monthTo });
  }

  function isActive(year, monthFrom, monthTo) {
    return value !== null
      && String(value.fiscalYear) === String(year.name)
      && value.monthFrom === monthFrom
      && value.monthTo === monthTo;
  }

  function range(count) {
    return Array.from({ length: count }, (_, i) => i + 1);
  }
</script>

<div class="shpd-period__grid" class:shpd-period__grid--wrap={wrap}>
  {#if allowAll}
    <div class="shpd-period__row">
      <button
        type="button"
        class="shpd-period__cell shpd-period__cell--all"
        class:shpd-period__cell--active={value === null}
        data-testid="period-all"
        onclick={() => onSelect?.(null)}
      >{t('reports.period.all')}</button>
    </div>
  {/if}
  {#each years as year (year.name)}
    <div class="shpd-period__row">
      <span class="shpd-period__year">{year.name}</span>
      {#if showMonths}
        <span class="shpd-period__cells shpd-period__cells--months">
          {#each range(Math.min(12, year.months)) as m}
            <button
              type="button"
              class="shpd-period__cell"
              class:shpd-period__cell--active={isActive(year, m, m)}
              onclick={() => select(year, m, m)}
            >{m}</button>
          {/each}
        </span>
      {/if}
      {#if showQuarters}
        <span class="shpd-period__cells shpd-period__cells--divided">
          {#each range(Math.floor(year.months / 3)) as q}
            <button
              type="button"
              class="shpd-period__cell"
              class:shpd-period__cell--active={isActive(year, 3 * q - 2, 3 * q)}
              onclick={() => select(year, 3 * q - 2, 3 * q)}
            >{q}Q</button>
          {/each}
        </span>
      {/if}
      {#if showHalves}
        <span class="shpd-period__cells shpd-period__cells--divided">
          {#each range(Math.floor(year.months / 6)) as h}
            <button
              type="button"
              class="shpd-period__cell"
              class:shpd-period__cell--active={isActive(year, 6 * h - 5, 6 * h)}
              onclick={() => select(year, 6 * h - 5, 6 * h)}
            >{h}|2</button>
          {/each}
        </span>
      {/if}
      {#if showYear}
        <span class="shpd-period__cells shpd-period__cells--divided">
          <button
            type="button"
            class="shpd-period__cell shpd-period__cell--year"
            class:shpd-period__cell--active={isActive(year, 1, year.months)}
            onclick={() => select(year, 1, year.months)}
          >{t('reports.period.yearColumn')}</button>
        </span>
      {/if}
    </div>
  {/each}
</div>

<style>
  .shpd-period__grid {
    display: flex;
    flex-direction: column;
    gap: 0.125rem;
    max-height: 60vh;
    overflow-y: auto;
  }

  .shpd-period__row {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-xs);
  }

  /* Zalamovaná mřížka (panel filtrů, telefon): měsíce ve dvou řadách po
     šesti vedle roku, čtvrtletí / pololetí / rok na další řadě pod nimi. */
  .shpd-period__grid--wrap {
    gap: var(--shpd-space-sm);
  }

  .shpd-period__grid--wrap .shpd-period__row {
    flex-wrap: wrap;
    align-items: flex-start;
    row-gap: 0.125rem;
  }

  .shpd-period__grid--wrap .shpd-period__year {
    padding-top: 0.125rem;
  }

  .shpd-period__grid--wrap .shpd-period__cells--months {
    display: grid;
    grid-template-columns: repeat(6, 2.5em);
    justify-content: start;
    flex: 0 0 calc(100% - 3.2em - var(--shpd-space-xs));
  }

  /* První skupina pod měsíci začíná pod nimi, ne pod rokem. */
  .shpd-period__grid--wrap .shpd-period__cells--months + .shpd-period__cells--divided {
    margin-left: calc(3.2em + var(--shpd-space-xs));
    padding-left: 0;
    border-left: none;
  }

  .shpd-period__year {
    width: 3.2em;
    flex: none;
    font-weight: 600;
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text);
  }

  .shpd-period__cells {
    display: inline-flex;
    gap: 0.125rem;
  }

  .shpd-period__cells--divided {
    padding-left: var(--shpd-space-xs);
    border-left: 1px solid var(--shpd-color-border);
    margin-left: var(--shpd-space-xs);
  }

  .shpd-period__cell {
    min-width: 2em;
    padding: 0.125rem var(--shpd-space-xs);
    background: none;
    border: 1px solid transparent;
    border-radius: var(--shpd-radius-sm);
    color: var(--shpd-color-text);
    font-size: var(--shpd-font-size-sm);
    font-variant-numeric: tabular-nums;
    cursor: pointer;
    text-align: center;
  }

  .shpd-period__cell:hover {
    background-color: var(--shpd-color-bg-hover);
  }

  .shpd-period__cell--active {
    background-color: var(--shpd-color-accent);
    color: var(--shpd-color-text-on-fill);
    font-weight: 600;
  }

  .shpd-period__cell--year {
    min-width: 3em;
  }

  .shpd-period__cell--all {
    min-width: 3em;
  }
</style>
