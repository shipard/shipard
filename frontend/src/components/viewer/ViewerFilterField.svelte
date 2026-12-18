<script>
  /**
   * Jedno pole filtru vieweru (#213 U4, U5) — ovládání hodnoty podle typu
   * definice. Kreslí ho popover tlačítka filtru (`ViewerFilterButton`, bez
   * popisku), „+ Filtr“ a panel filtrů (popisek nad polem, vzor formuláře).
   *
   *   - select   `Select` s prázdnou volbou „— vše —“; závislý select
   *              (`parentFilter`) bez zvoleného rodiče je neaktivní
   *   - text     pole se zpožděným použitím, Enter použije hned
   *   - checkbox zaškrtávací pole s popiskem filtru
   *   - lookup   `LookupInput` nad tabulkou z definice (jako pole formuláře)
   *   - period   mřížka období sdílená s reporty, s řádkem „Vše“
   *
   * Controlled: hodnotu (string, prázdná = bez filtru) drží viewer.
   * `onChange(value, label?)` — `label` je popisek hodnoty, který pole zná
   * z výběru (lookup). `onCommit()` hlásí hotový výběr (volba, Enter),
   * aby se popover tlačítka mohl zavřít.
   */
  import { untrack } from 'svelte';
  import Select from '../ui/Select.svelte';
  import Checkbox from '../ui/Checkbox.svelte';
  import LookupInput from '../ui/LookupInput.svelte';
  import PeriodGrid from '../reports/PeriodGrid.svelte';
  import { t } from '../../i18n/index.js';
  import {
    filterOptions,
    isFilterDisabled,
    parsePeriodValue,
    formatPeriodValue,
  } from '../../utils/viewerFilters.js';

  let {
    filter,
    value = '',
    /** Hodnoty všech filtrů — rodič závislého selectu. */
    values = {},
    /** Popisek aktuální hodnoty (lookup ho ukáže ve svém poli). */
    valueLabel = '',
    hideLabel = false,
    /** Pole v úzkém sloupci (panel filtrů, „+ Filtr“) — mřížka období se
     *  zalamuje místo vodorovného posuvu. */
    inline = false,
    autofocus = false,
    onChange,
    onCommit,
  } = $props();

  const TEXT_DEBOUNCE_MS = 300;

  const fieldId = $props.id();
  let inputEl = $state(null);

  // --- text: rozepsaný text žije tady, viewer dostává oříznutou hodnotu
  // se zpožděním. Z hodnoty vieweru se přebírá jen cizí změna (zrušení
  // filtru) — jinak by použití hodnoty smazalo právě napsanou mezeru.
  let text = $state('');
  let textTimer = null;

  $effect(() => {
    const incoming = String(value ?? '');
    if (incoming !== untrack(() => text).trim()) text = incoming;
  });

  function handleTextInput(e) {
    text = e.currentTarget.value;
    clearTimeout(textTimer);
    const pending = text.trim();
    textTimer = setTimeout(() => onChange?.(pending), TEXT_DEBOUNCE_MS);
  }

  function handleTextKeydown(e) {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    clearTimeout(textTimer);
    onChange?.(text.trim());
    onCommit?.();
  }

  $effect(() => {
    if (autofocus && inputEl) inputEl.focus();
  });

  // --- select: hodnoty voleb jako stringy, ať se shodují s hodnotou filtru.
  const options = $derived(
    filterOptions(filter, values).map(o => ({ value: String(o.value), label: o.label })),
  );
  const disabled = $derived(isFilterDisabled(filter, values));

  function handleSelectChange(e) {
    onChange?.(e.currentTarget.value ?? '');
    onCommit?.();
  }

  // --- lookup: LookupInput váže hodnotu i popis; drží je místní stav
  // synchronizovaný s hodnotou vieweru.
  let lookupValue = $state(null);
  let lookupResolved = $state(null);

  $effect(() => {
    if (filter.type !== 'lookup') return;
    const incoming = String(value ?? '');
    if (incoming === String(untrack(() => lookupValue) ?? '')) return;
    lookupValue = incoming === '' ? null : incoming;
    lookupResolved = incoming === '' ? null : { id: incoming, primary: valueLabel || incoming, secondary: null };
  });

  function handleLookupChange() {
    const picked = lookupValue == null ? '' : String(lookupValue);
    onChange?.(picked, lookupResolved?.primary ?? null);
    if (picked !== '') onCommit?.();
  }

  function handlePeriodSelect(period) {
    onChange?.(formatPeriodValue(period, filter.fiscalYears));
    onCommit?.();
  }
</script>

<div class="shpd-viewer-filter-field" data-filter-id={filter.id}>
  {#if !hideLabel && filter.type !== 'checkbox'}
    {#if filter.type === 'period'}
      <span class="shpd-viewer-filter-field__label">{filter.label}</span>
    {:else}
      <label class="shpd-viewer-filter-field__label" for={fieldId}>{filter.label}</label>
    {/if}
  {/if}

  {#if filter.type === 'select'}
    <Select
      id={fieldId}
      value={value === '' ? null : String(value)}
      {options}
      {disabled}
      placeholder={t('viewer.filters.all')}
      onchange={handleSelectChange}
    />
  {:else if filter.type === 'text'}
    <input
      id={fieldId}
      class="shpd-viewer-filter-field__input"
      type="text"
      value={text}
      aria-label={hideLabel ? filter.label : undefined}
      bind:this={inputEl}
      oninput={handleTextInput}
      onkeydown={handleTextKeydown}
      autocorrect="off" autocapitalize="off" spellcheck="false" autocomplete="off"
    />
  {:else if filter.type === 'checkbox'}
    <div class="shpd-viewer-filter-field__check">
      <Checkbox
        checked={value === '1'}
        label={filter.label}
        onchange={(e) => onChange?.(e.currentTarget.checked ? '1' : '')}
      />
    </div>
  {:else if filter.type === 'lookup'}
    <LookupInput
      id={fieldId}
      bind:value={lookupValue}
      bind:resolved={lookupResolved}
      lookup={filter.lookup}
      placeholder={t('viewer.filters.lookupPlaceholder')}
      onchange={handleLookupChange}
    />
  {:else if filter.type === 'period'}
    <PeriodGrid
      years={filter.fiscalYears ?? []}
      granularities={filter.granularities ?? []}
      value={parsePeriodValue(value, filter.fiscalYears)}
      allowAll
      wrap={inline}
      onSelect={handlePeriodSelect}
    />
  {/if}
</div>

<style>
  .shpd-viewer-filter-field {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-xs);
    min-width: 0;
  }

  .shpd-viewer-filter-field__label {
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  /* Výška, písmo a rámeček ovládacího prvku z tokenů (#156 D106–D109). */
  .shpd-viewer-filter-field__input {
    width: 100%;
    box-sizing: border-box;
    height: var(--shpd-control-height);
    padding: 0 var(--shpd-space-sm);
    font-family: var(--shpd-font-family);
    font-size: var(--shpd-font-size-field);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    background-color: var(--shpd-color-bg);
    color: var(--shpd-color-text);
    outline: none;
    transition: border-color 0.15s ease;
  }

  .shpd-viewer-filter-field__input:focus {
    border-color: var(--shpd-color-border-focus);
    box-shadow: 0 0 0 2px var(--shpd-color-focus-ring);
  }

  /* Checkbox nese spodní okraj pro formulář — mezery tu dává sloupec polí. */
  .shpd-viewer-filter-field__check :global(.shpd-checkbox) {
    margin-bottom: 0;
  }
</style>
