<script>
  // Výběr v buňce (#225 D9): buňka gridu vieweru nebo sloupce bloku
  // `table`, ve které uživatel vybere záznam z velké tabulky — bez
  // otevření detailu. Výběr zavolá akci záznamu (`choice.action`) s hodnotou
  // `{[choice.field]: id}`; práva, validace i log jsou tytéž jako u akce
  // spuštěné odjinud. Komponenta nic jiného nezapisuje.
  //
  // Nabídku kreslí `Popover` (plovoucí vrstva — rolovací oblast tabulky ji
  // neořízne) a hledá sdílené hledání lookupu jako pole formuláře. Po
  // otevření platí `lookup.prefer` (zúžená nabídka), psaním se hledá ve
  // všech záznamech lookupu.
  //
  // Stav: běžící buňka je zakázaná a ukazuje vybranou položku; chyba (422)
  // se ukáže pod buňkou a buňka se vrátí na hodnotu serveru; po úspěchu
  // zavolá `onDone(data)` (hostitel řádek překreslí) a fokus přejde na další
  // nevyřízený výběr ve stejné tabulce (`[data-choice-scope]`).
  //
  // Klávesnice: Tab mezi výběry, Enter / mezerník / šipka dolů otevře
  // nabídku, šipky vybírají, Enter potvrdí, Esc zavře a vrátí fokus na
  // buňku. Znak napsaný na buňce s fokusem nabídku otevře a je začátkem
  // hledání (`cellKeyIntent()`): fokus přejde do pole hledání ještě během
  // stisku a znak tam vloží prohlížeč — komponenta ho nepíše, takže se
  // nezdvojí a háček s písmenem se složí až v poli. Klávesy bere jen
  // tlačítko buňky, které má fokus — ne dokument.
  // Čisté funkce: choiceCell.js. Pravidla: docs/design-system.md §8.
  import { flushSync, tick } from 'svelte';
  import Popover from './Popover.svelte';
  import Icon from './Icon.svelte';
  import { iconChevronDown } from '../../icons.js';
  import { t } from '../../i18n/index.js';
  import { get } from '../../api/client.js';
  import { runRecordAction } from '../../api/recordActions.js';
  import { noticeStore } from '../../stores/notice.svelte.js';
  import { createLookupSearch } from '../../utils/lookupSearch.js';
  import { hasBlockingLayer, hasTransientLayer } from '../../utils/layerStack.js';
  import {
    CELL_KEY_OPEN, cellKeyIntent, choiceBody, choiceErrorText, choiceLookup, donePhase, failedPhase, idlePhase,
    isPending, nextPendingIndex, runningPhase, shownChoice,
  } from './choiceCell.js';

  let {
    /** Výběr z buňky (`cell.choice`). */
    choice,
    /** Popisek pro čtečky — název sloupce a řádku. */
    label = '',
    /** Po úspěchu: `onDone(data)` s odpovědí akce; smí být asynchronní. */
    onDone = undefined,
  } = $props();

  let rootEl = $state(null);
  let buttonEl = $state(null);
  let inputEl = $state(null);

  let phase = $state(idlePhase());
  let open = $state(false);
  let term = $state('');
  let results = $state([]);
  let loading = $state(false);
  let searchError = $state(null);
  let activeIndex = $state(-1);

  let shown = $derived(shownChoice(choice, phase));
  let pending = $derived(isPending(choice, phase));
  let running = $derived(phase.status === 'running');

  // Nová buňka od serveru (překreslený řádek) ruší místní stav — kromě
  // běžícího výběru, který si svůj výsledek zapíše sám.
  let seenChoice = choice;
  $effect(() => {
    if (choice !== seenChoice) {
      seenChoice = choice;
      if (phase.status !== 'running') phase = idlePhase();
    }
  });

  const search = createLookupSearch({
    get,
    getLookup: () => choiceLookup(choice, term),
    onState: (patch) => {
      loading = patch.loading;
      searchError = patch.failure
        ? (patch.failure.network ? t('common.unknownError') : (patch.failure.error?.message ?? t('lookup.error')))
        : null;
      if (patch.items !== undefined) {
        results = patch.items;
        activeIndex = results.length > 0 ? 0 : -1;
      }
    },
  });

  /**
   * Otevře nabídku. Bez psaní hledá hned (zúžená nabídka `prefer`).
   * S psaním (`typing`) čeká na znak: první hledání je odložené jako při
   * psaní do pole a znak ho nahradí hledáním textu — nabídka neproblikne
   * zúženým seznamem. Když znak nepřijde (mrtvá klávesa bez písmene),
   * odložené hledání ukáže zúženou nabídku.
   */
  function openMenu({ typing = false } = {}) {
    if (running) return;
    open = true;
    term = '';
    results = [];
    if (typing) {
      loading = true;
      searchError = null;
      search.schedule('');
    } else {
      search.run('');
    }
  }

  /**
   * Leží nad buňkou jiná vrstva — dialog, paleta, bublina? Fokus pod ní
   * zůstat může (dialog otevřený výsledkem akce), psát se pod ní nemá.
   * Jediná vrstva, pod kterou buňka neleží, je dialog, ve kterém sama je,
   * a jen když je nahoře.
   */
  function coveredByLayer() {
    if (!hasBlockingLayer()) return false;
    const modals = document.querySelectorAll('.shpd-modal');
    const top = modals.length > 0 ? modals[modals.length - 1] : null;
    return !(top !== null && top.contains(rootEl) && !hasTransientLayer());
  }

  /** Klávesa na buňce s fokusem: šipka dolů otevře, znak začne hledání. */
  function handleButtonKeydown(event) {
    if (running || event.target !== event.currentTarget) return;
    if (!open && coveredByLayer()) return;
    const intent = cellKeyIntent(event);
    if (intent === null) return;
    if (intent === CELL_KEY_OPEN) {
      event.preventDefault();
      if (!open) openMenu();
      return;
    }
    // Psaní: bez `preventDefault`. Pole hledání musí mít fokus dřív, než
    // obsluha stisku skončí — proto synchronní vykreslení nabídky.
    if (!open) openMenu({ typing: true });
    flushSync();
    inputEl?.focus();
  }

  function close({ refocus = true } = {}) {
    if (!open) return;
    open = false;
    search.cancel();
    if (refocus) buttonEl?.focus();
  }

  /**
   * Zavření z vrstvy — Esc, nebo klik mimo. Fokus se vrací na buňku, jen
   * když je ještě ve výběru: to je Esc. Klik mimo ho už přenesl jinam
   * a buňka mu ho nebere.
   */
  function closeFromLayer() {
    close({ refocus: rootEl?.contains(document.activeElement) === true });
  }

  $effect(() => {
    if (open && inputEl) inputEl.focus();
  });

  function handleInput(event) {
    term = event.currentTarget.value;
    search.schedule(term);
  }

  function handleKeydown(event) {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      if (results.length === 0) return;
      const step = event.key === 'ArrowDown' ? 1 : -1;
      activeIndex = (activeIndex + step + results.length) % results.length;
    } else if (event.key === 'Enter') {
      event.preventDefault();
      if (activeIndex >= 0 && results[activeIndex]) pick(results[activeIndex]);
    } else if (event.key === 'Tab') {
      // Fokus je v plovoucí vrstvě — Tab ji zavře a vrátí se na buňku.
      event.preventDefault();
      close();
    }
  }

  async function pick(item) {
    close();
    if (item.id === shown.value) return;

    phase = runningPhase(item);
    let result;
    try {
      result = await runRecordAction(choice.action.target, choice.action.id, choiceBody(choice, item.id));
    } catch {
      result = null;
    }
    if (!result?.success) {
      phase = failedPhase(choiceErrorText(result, t('choice.failed')));
      await tick();
      buttonEl?.focus();
      return;
    }

    phase = donePhase(phase);
    // Tichý úspěch — řádek se překreslí; zprávu ukáže jen varování a info.
    const data = result.data ?? {};
    if (data.message && (data.level === 'warning' || data.level === 'info')) {
      noticeStore.show(data.message, { level: data.level });
    }
    await onDone?.(data);
    await tick();
    focusNextPending();
  }

  /** Fokus na další nevyřízený výběr téže tabulky; bez něj zůstává tady. */
  function focusNextPending() {
    const scope = rootEl?.closest('[data-choice-scope]');
    const cells = scope ? [...scope.querySelectorAll('[data-choice-cell]')] : [];
    const next = nextPendingIndex(cells.map((cell) => cell.dataset.choicePending === 'true'), cells.indexOf(rootEl));
    const target = next >= 0 ? cells[next] : rootEl;
    target?.querySelector('button')?.focus();
  }

  /** Klik do výběru není klik na řádek (označení, otevření detailu). */
  function keepInCell(event) {
    event.stopPropagation();
  }
</script>

<!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_static_element_interactions -->
<span
  class="shpd-choice"
  class:shpd-choice--error={phase.status === 'error'}
  bind:this={rootEl}
  data-choice-cell
  data-choice-pending={pending ? 'true' : 'false'}
  data-testid="choice-cell"
  onclick={keepInCell}
  ondblclick={keepInCell}
>
  <button
    type="button"
    class="shpd-choice__button"
    class:shpd-choice__button--empty={pending}
    bind:this={buttonEl}
    aria-label={label || undefined}
    aria-haspopup="listbox"
    aria-expanded={open}
    aria-busy={running}
    disabled={running}
    onclick={() => (open ? close() : openMenu())}
    onkeydown={handleButtonKeydown}
  >
    <span class="shpd-choice__value">
      {#if shown.resolved}
        <span class="shpd-choice__primary">{shown.resolved.primary}</span>
        {#if shown.resolved.secondary}
          <span class="shpd-choice__secondary">{shown.resolved.secondary}</span>
        {/if}
      {:else if shown.value !== null}
        <span class="shpd-choice__primary">{shown.value}</span>
      {:else}
        {choice.placeholder ?? t('choice.placeholder')}
      {/if}
    </span>
    <Icon icon={iconChevronDown} size="sm" />
  </button>
  {#if phase.error}
    <span class="shpd-choice__error" role="alert" data-testid="choice-cell-error">{phase.error}</span>
  {/if}

  <Popover {open} anchor={buttonEl} placement="bottom" width="22.5rem" flush onClose={closeFromLayer} testid="choice-cell-menu">
    <div class="shpd-choice__panel">
      <input
        class="shpd-choice__search"
        type="text"
        bind:this={inputEl}
        value={term}
        placeholder={t('choice.search')}
        aria-label={t('choice.search')}
        autocomplete="off"
        autocorrect="off"
        autocapitalize="off"
        spellcheck="false"
        oninput={handleInput}
        onkeydown={handleKeydown}
      />
      <div class="shpd-choice__results" role="listbox" aria-label={label || undefined}>
        {#if loading}
          <div class="shpd-choice__status">{t('lookup.loading')}</div>
        {:else if searchError}
          <div class="shpd-choice__status shpd-choice__status--error">{searchError}</div>
        {:else if results.length === 0}
          <div class="shpd-choice__status">{t('lookup.empty')}</div>
        {:else}
          {#each results as item, i (item.id)}
            <button
              type="button"
              class="shpd-choice__item"
              class:shpd-choice__item--active={i === activeIndex}
              role="option"
              aria-selected={i === activeIndex}
              tabindex="-1"
              onmouseenter={() => (activeIndex = i)}
              onclick={() => pick(item)}
            >
              <span class="shpd-choice__primary">{item.primary}</span>
              {#if item.secondary}
                <span class="shpd-choice__secondary">{item.secondary}</span>
              {/if}
            </button>
          {/each}
        {/if}
      </div>
    </div>
  </Popover>
</span>

<style>
  /* Výběr vyplní šířku buňky — sloupec drží šířku z definice tabulky. */
  .shpd-choice {
    display: flex;
    flex-direction: column;
    width: 100%;
    min-width: 0;
  }

  /* Buňka je ovládací prvek v řádku tabulky: kompaktní výška z tokenu
     (na telefonu vyšší — docs/design-system.md §8 Výška ovládacího prvku),
     rámeček ovládacího prvku, písmo řádku. */
  .shpd-choice__button {
    display: inline-flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--shpd-space-sm);
    width: 100%;
    min-width: 0;
    height: var(--shpd-control-height-sm);
    padding: 0 var(--shpd-space-sm);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    background: var(--shpd-color-bg);
    font: inherit;
    color: var(--shpd-color-text);
    text-align: left;
    cursor: pointer;
  }

  .shpd-choice__button:hover:not(:disabled) {
    border-color: var(--shpd-color-primary-text);
  }

  .shpd-choice__button:focus-visible {
    outline: 2px solid var(--shpd-color-primary-text);
    outline-offset: 1px;
  }

  .shpd-choice__button:disabled {
    opacity: 0.6;
    cursor: progress;
  }

  .shpd-choice__button--empty {
    color: var(--shpd-color-text-secondary);
  }

  .shpd-choice--error .shpd-choice__button {
    border-color: var(--shpd-color-danger-text);
  }

  .shpd-choice__value {
    display: inline-flex;
    gap: var(--shpd-space-sm);
    min-width: 0;
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .shpd-choice__primary {
    font-variant-numeric: tabular-nums;
  }

  .shpd-choice__secondary {
    overflow: hidden;
    text-overflow: ellipsis;
    color: var(--shpd-color-text-secondary);
  }

  .shpd-choice__error {
    margin-top: var(--shpd-space-xs);
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-danger-text);
    white-space: normal;
  }

  .shpd-choice__panel {
    display: flex;
    flex-direction: column;
    min-height: 0;
  }

  .shpd-choice__search {
    margin: var(--shpd-space-sm);
    padding: var(--shpd-space-xs) var(--shpd-space-sm);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    background: var(--shpd-color-bg);
    font-family: var(--shpd-font-family);
    font-size: var(--shpd-font-size-field);
    color: var(--shpd-color-text);
  }

  .shpd-choice__search:focus-visible {
    outline: 2px solid var(--shpd-color-primary-text);
    outline-offset: 1px;
  }

  .shpd-choice__results {
    max-height: 17.5rem;
    overflow-y: auto;
    padding-bottom: var(--shpd-space-xs);
  }

  .shpd-choice__status {
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-choice__status--error {
    color: var(--shpd-color-danger-text);
  }

  .shpd-choice__item {
    display: flex;
    align-items: baseline;
    gap: var(--shpd-space-sm);
    width: 100%;
    min-height: var(--shpd-control-height-sm);
    padding: var(--shpd-space-xs) var(--shpd-space-md);
    border: none;
    background: transparent;
    font: inherit;
    font-size: var(--shpd-font-size-body);
    color: var(--shpd-color-text);
    text-align: left;
    cursor: pointer;
  }

  .shpd-choice__item--active {
    background: var(--shpd-color-primary-soft);
  }
</style>
