<script module>
  /**
   * Label zvoleného období dle vzoru starého Shipardu:
   * „2026 / 8", „2026 / 2Q", „2026 / 1|2", „2026" (celý rok);
   * nezarovnaný interval (deep-link) degraduje na „2026 / 2–4".
   *
   * @param {{fiscalYear: string, monthFrom: number, monthTo: number}|null} value
   * @param {Array<{name: string, months: number}>} fiscalYears
   * @returns {string}
   */
  export function formatPeriodLabel(value, fiscalYears = []) {
    if (!value) return '';
    const { fiscalYear, monthFrom: a, monthTo: b } = value;
    const months = fiscalYears.find((y) => String(y.name) === String(fiscalYear))?.months ?? 12;
    if (a === 1 && b === months) return String(fiscalYear);
    if (a === b) return `${fiscalYear} / ${a}`;
    if (b - a === 2 && a % 3 === 1) return `${fiscalYear} / ${(a + 2) / 3}Q`;
    if (b - a === 5 && (a === 1 || a === 7)) return `${fiscalYear} / ${a === 1 ? 1 : 2}|2`;
    return `${fiscalYear} / ${a}–${b}`;
  }
</script>

<script>
  // Picker období — spouštěč s popoverem nad sdílenou mřížkou PeriodGrid
  // (D8). Controlled: dostane hodnotu a onChange, stav drží rodič.
  import Popover from '../ui/Popover.svelte';
  import PeriodGrid from './PeriodGrid.svelte';
  import { t } from '../../i18n/index.js';

  let {
    fiscalYears = [],
    granularities = [],
    value = null,
    disabled = false,
    /** Řádek „Vše“ nad mřížkou — onChange(null); filtr období viewerů. */
    allowAll = false,
    /** Popisek spouštěče; výchozí „Období“. */
    label = null,
    onChange,
  } = $props();

  let open = $state(false);
  let anchorEl = $state(null);

  // Roky sestupně — nejnovější nahoře, jako ve starém Shipardu.
  const years = $derived([...fiscalYears].reverse());

  function select(period) {
    open = false;
    onChange?.(period);
  }
</script>

<button
  type="button"
  class="shpd-period__trigger"
  bind:this={anchorEl}
  {disabled}
  aria-haspopup="dialog"
  aria-expanded={open}
  onclick={() => { if (!disabled) open = !open; }}
>
  <span class="shpd-period__trigger-label">{label ?? t('reports.period.label')}:</span>
  <span class="shpd-period__trigger-value">{value ? formatPeriodLabel(value, fiscalYears) : t('reports.period.all')}</span>
  <span class="shpd-period__trigger-arrow" aria-hidden="true">▾</span>
</button>

<Popover {open} anchor={anchorEl} placement="bottom" width="auto" onClose={() => { open = false; }}>
  <PeriodGrid {years} {granularities} {value} {allowAll} onSelect={select} />
</Popover>

<style>
  /* Spouštěč popoveru = ovládací prvek lišty (#156 D106–D109): výška, písmo
     a rámeček z tokenů, stejně jako výběr a tlačítko vedle něj. */
  .shpd-period__trigger {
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
    cursor: pointer;
  }

  .shpd-period__trigger:disabled {
    opacity: 0.6;
    cursor: not-allowed;
    border-color: var(--shpd-color-border);
  }

  .shpd-period__trigger:hover:not(:disabled) {
    background-color: var(--shpd-color-bg-secondary);
  }

  .shpd-period__trigger-label {
    color: var(--shpd-color-text-secondary);
  }

  .shpd-period__trigger-value {
    font-weight: 600;
  }

  .shpd-period__trigger-arrow {
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-sm);
  }
</style>
