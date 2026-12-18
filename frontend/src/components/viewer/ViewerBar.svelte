<script>
  /**
   * Lišta vieweru (#213 D187, D198, U9) — jedna řada přes celou šířku
   * vieweru nad seznamem i detailem:
   *
   *   stav · akce · oddělovač · hledání · přepínač layoutu ·
   *   Rozbalit / Sbalit (strom) · tlačítka filtrů · „+ Filtr“
   *
   * Stejná u seznamu, tabulky i stromu. Akce jsou akce seznamu a výběrem
   * řádku se nemění (D196); Otevřít je bez vybraného řádku neaktivní.
   * Filtry jsou tlačítka (`ViewerFilterButton`): nejvýš tři s vlastním
   * tlačítkem, ostatní pod „+ Filtr“; aktivní filtr je v liště vždy vidět
   * (U5). Rozdělení, popisky hodnot a výchozí hodnoty počítají čisté funkce
   * `utils/viewerFilters.js`; stav drží `Viewer.svelte`.
   *
   * Tři režimy (#213 D199, D200, U10, U11):
   *
   *   - **plná** — vše výše v jedné řadě;
   *   - **kompaktní**, když se plná nevejde: akce · hledání · přepínače ·
   *     jedno tlačítko **Filtr** s počtem aktivních filtrů → bublina
   *     s panelem filtrů (`ViewerFilterPanel`, stav je v něm). Přirozená
   *     šířka plné lišty se měří z neviditelné kopie (`inert`, bez testid),
   *     dostupná z obalu — samotná lišta se neměří, její šířka závisí na
   *     režimu; přepnutí zpět má pásmo `2rem` (`utils/viewerBarLayout.js`);
   *   - **telefon** (`phone`): řádek hledání + čtvercové tlačítko Filtr
   *     s odznakem, pod ním štítky aktivních filtrů s ×; panel filtrů
   *     vyjede zdola (`BottomSheet`) a zavírá ho „Hotovo“. Akce nese horní
   *     pruh aplikace.
   *
   * Lišta nemá `overflow: hidden` — bubliny se kreslí do těla stránky, ale
   * fokusový rámeček tlačítek ořezaný být nesmí.
   */
  import { untrack } from 'svelte';
  import Button from '../ui/Button.svelte';
  import Popover from '../ui/Popover.svelte';
  import BottomSheet from '../ui/BottomSheet.svelte';
  import Icon from '../ui/Icon.svelte';
  import ViewerFilterPanel from './ViewerFilterPanel.svelte';
  import ViewerFilterChip from './ViewerFilterChip.svelte';
  import ViewerViewGroupMenu from './ViewerViewGroupMenu.svelte';
  import ViewerFilterButton from './ViewerFilterButton.svelte';
  import ViewerFilterField from './ViewerFilterField.svelte';
  import { t } from '../../i18n/index.js';
  import {
    iconAdd, iconDelete, iconRefresh, iconFilter, iconExpandAll, iconCollapseAll, resolveIcon,
  } from '../../icons.js';
  import {
    splitFilters,
    filterValueLabel,
    differsFromDefaults,
    activeFilters,
    panelFilters,
  } from '../../utils/viewerFilters.js';
  import { nextCompact, COMPACT_HYSTERESIS_REM } from '../../utils/viewerBarLayout.js';

  let {
    /** Id vieweru — jen pro upozornění ve vývoji. */
    viewerId = null,
    /** Skupiny stavů [{id, label}] včetně „Vše“; prázdné = bez tlačítka stavu. */
    viewGroups = [],
    activeViewGroup = null,
    onViewGroupChange,
    /** Akce seznamu (`listToolbarActions`); `disabled` u Otevřít bez výběru. */
    actions = [],
    onAction,
    /** Text v poli hledání (okamžitý, ne použitý). */
    search = '',
    onSearchInput,
    onSearchClear,
    /** Přepínač layoutu {icon, label} | null. */
    layoutToggle = null,
    onLayoutToggle,
    /** Strom: Rozbalit vše / Sbalit vše. */
    tree = false,
    onTreeExpandAll,
    onTreeCollapseAll,
    /** Definice filtrů (`supportedFilters`), hodnoty id → string. */
    filters = [],
    values = {},
    /** Popisky hodnot: `known` z výběru, `labels` z odpovědi `rows`. */
    knownLabels = {},
    serverLabels = {},
    onFilterChange,
    onFiltersReset,
    /** Telefon: řádek hledání s tlačítkem Filtr a panel zdola. */
    phone = false,
  } = $props();

  /** Ikony běžných akcí; akce s vlastní `icon` (jméno ze serveru) má přednost. */
  const defaultActionIcons = {
    add: iconAdd,
    create: iconAdd,
    new: iconAdd,
    delete: iconDelete,
    remove: iconDelete,
    refresh: iconRefresh,
    filter: iconFilter,
  };

  function actionIcon(action) {
    if (typeof action.icon === 'string' && action.icon !== '') {
      // Neznámé jméno = raději tlačítko bez ikony než ikona tabulky.
      return resolveIcon(action.icon, undefined);
    }
    return action.icon ?? defaultActionIcons[action.id] ?? undefined;
  }

  const split = $derived(splitFilters(filters, values));
  const barButtons = $derived([...split.bar, ...split.extra]);
  // „Zrušit všechny filtry“ jen když je co rušit — výchozí rok deníku ne.
  const resettable = $derived(differsFromDefaults(filters, values));

  // Víc než tři tlačítka je chyba definice vieweru (D191) — přebytek jde
  // pod „+ Filtr“ a ve vývoji se na něj upozorní.
  $effect(() => {
    if (import.meta.env.DEV && split.overflow.length > 0) {
      console.warn(
        `[viewer ${viewerId}] víc než tři filtry s vlastním tlačítkem — pod „+ Filtr“ jdou: ${split.overflow.join(', ')}`,
      );
    }
  });

  function labelOf(filter) {
    return filterValueLabel(filter, values[filter.id], { known: knownLabels, labels: serverLabels });
  }

  let moreOpen = $state(false);
  let moreAnchor = $state(null);

  function resetFilters() {
    moreOpen = false;
    onFiltersReset?.();
  }

  // --- Úzká lišta a telefon: jedno tlačítko Filtr s panelem ---

  const active = $derived(activeFilters(filters, values));
  // Panel má co nabídnout: stav, filtry, nebo aspoň aktivní skrytý filtr.
  const hasPanel = $derived(
    viewGroups.length > 0 || panelFilters(filters).length > 0 || active.length > 0,
  );

  let panelOpen = $state(false);
  let panelAnchor = $state(null);

  // Měření bez zpětné vazby: obal lišty (dostupná šířka) a neviditelná
  // plná kopie (přirozená šířka). Kopie reaguje i na delší popisek hodnoty.
  let hostEl = $state(null);
  let measureEl = $state(null);
  let compact = $state(false);

  $effect(() => {
    if (phone || !hostEl || !measureEl || typeof ResizeObserver === 'undefined') return;
    const host = hostEl;
    const copy = measureEl;
    const measure = () => {
      const rem = parseFloat(getComputedStyle(document.documentElement).fontSize) || 16;
      compact = nextCompact(untrack(() => compact), host.clientWidth, copy.offsetWidth, COMPACT_HYSTERESIS_REM * rem);
    };
    const observer = new ResizeObserver(measure);
    observer.observe(host);
    observer.observe(copy);
    measure();
    return () => observer.disconnect();
  });

  // Změna režimu zavře bubliny, jejichž kotva z lišty zmizela.
  $effect(() => {
    void compact;
    void phone;
    moreOpen = false;
    panelOpen = false;
  });
</script>

{#snippet actionButtons(measure)}
  {#if actions.length > 0}
    <div class="shpd-viewer-bar__actions">
      {#each actions as action (action.id)}
        <Button
          label={action.label}
          icon={actionIcon(action)}
          variant={action.variant ?? 'secondary'}
          size={action.size ?? 'md'}
          disabled={action.disabled === true}
          testid={measure ? undefined : `viewer-action:${action.id}`}
          onclick={() => onAction?.(action.id)}
        />
      {/each}
    </div>
    <span class="shpd-viewer-bar__separator" aria-hidden="true"></span>
  {/if}
{/snippet}

{#snippet searchField(measure)}
  <div class="shpd-viewer-bar__search">
    <input
      class="shpd-viewer-bar__search-input"
      data-testid={measure ? undefined : 'viewer-search'}
      type="text"
      value={search}
      placeholder={t('viewer.search.placeholder')}
      aria-label={t('viewer.search.placeholder')}
      oninput={(e) => onSearchInput?.(e.currentTarget.value)}
      autocorrect="off" autocapitalize="off" spellcheck="false" autocomplete="off"
    />
    {#if search}
      <button
        type="button"
        class="shpd-viewer-bar__search-clear"
        onclick={() => onSearchClear?.()}
        aria-label={t('viewer.search.clear')}
      >×</button>
    {/if}
  </div>
{/snippet}

{#snippet toggles(measure)}
  {#if layoutToggle}
    <!-- Ikona ukazuje CÍLOVÝ layout (další v pořadí meta.layouts). -->
    <Button
      iconOnly
      variant="ghost"
      icon={layoutToggle.icon}
      label={layoutToggle.label}
      testid={measure ? undefined : 'viewer-layout-toggle'}
      onclick={() => onLayoutToggle?.()}
    />
  {/if}

  {#if tree}
    <Button
      iconOnly
      variant="ghost"
      icon={iconExpandAll}
      label={t('viewer.tree.expandAll')}
      testid={measure ? undefined : 'viewer-tree-expand-all'}
      onclick={() => onTreeExpandAll?.()}
    />
    <Button
      iconOnly
      variant="ghost"
      icon={iconCollapseAll}
      label={t('viewer.tree.collapseAll')}
      testid={measure ? undefined : 'viewer-tree-collapse-all'}
      onclick={() => onTreeCollapseAll?.()}
    />
  {/if}
{/snippet}

<!-- Plná lišta. `measure` = neviditelná kopie pro měření: stejné prvky,
     bez testid, bez kotvy a bez bubliny „+ Filtr“. -->
{#snippet fullBar(measure)}
  {#if viewGroups.length > 0}
    <ViewerViewGroupMenu groups={viewGroups} value={activeViewGroup} {measure} onChange={onViewGroupChange} />
  {/if}

  {@render actionButtons(measure)}
  {@render searchField(measure)}
  {@render toggles(measure)}

  {#each barButtons as f (f.id)}
    <ViewerFilterButton
      filter={f}
      value={values[f.id] ?? ''}
      {values}
      valueLabel={labelOf(f)}
      {measure}
      onChange={(value, label) => onFilterChange?.(f.id, value, label)}
    />
  {/each}

  {#if split.more.length > 0}
    {#if measure}
      <span class="shpd-viewer-bar__more">
        <span aria-hidden="true">+</span>
        <span>{t('viewer.filters.more')}</span>
      </span>
    {:else}
      <button
        type="button"
        class="shpd-viewer-bar__more"
        bind:this={moreAnchor}
        aria-haspopup="dialog"
        aria-expanded={moreOpen}
        data-testid="viewer-filter-more"
        onclick={() => { moreOpen = !moreOpen; }}
      >
        <span aria-hidden="true">+</span>
        <span>{t('viewer.filters.more')}</span>
      </button>
    {/if}
  {/if}
{/snippet}

{#snippet filterPanel()}
  <ViewerFilterPanel
    {viewGroups}
    {activeViewGroup}
    {onViewGroupChange}
    {filters}
    {values}
    {knownLabels}
    {serverLabels}
    {onFilterChange}
    {onFiltersReset}
  />
{/snippet}

{#if phone}
  <div class="shpd-viewer-bar shpd-viewer-bar--phone" data-testid="viewer-bar" data-bar-mode="phone">
    <div class="shpd-viewer-bar__phone-row">
      {@render searchField(false)}
      {@render toggles(false)}
      {#if hasPanel}
        <button
          type="button"
          class="shpd-viewer-bar__filter shpd-viewer-bar__filter--square"
          class:shpd-viewer-bar__filter--active={active.length > 0}
          aria-haspopup="dialog"
          aria-expanded={panelOpen}
          aria-label={t('viewer.filters.buttonLabel', { count: active.length })}
          data-testid="viewer-filter-toggle"
          onclick={() => { panelOpen = true; }}
        >
          <Icon icon={iconFilter} />
          {#if active.length > 0}
            <span class="shpd-viewer-bar__count shpd-viewer-bar__count--badge" aria-hidden="true">{active.length}</span>
          {/if}
        </button>
      {/if}
    </div>

    {#if active.length > 0}
      <div class="shpd-viewer-bar__chips">
        {#each active as f (f.id)}
          <ViewerFilterChip
            label={f.label}
            value={labelOf(f)}
            filterId={f.id}
            onRemove={() => onFilterChange?.(f.id, '')}
          />
        {/each}
      </div>
    {/if}
  </div>

  <BottomSheet
    open={panelOpen}
    title={t('viewer.filters.more')}
    testid="viewer-filter-sheet"
    onClose={() => { panelOpen = false; }}
  >
    {@render filterPanel()}
    {#snippet footer()}
      <Button
        label={t('viewer.filters.done')}
        variant="primary"
        testid="viewer-filter-done"
        onclick={() => { panelOpen = false; }}
      />
    {/snippet}
  </BottomSheet>
{:else}
  <div class="shpd-viewer-bar-host" bind:this={hostEl}>
    <!-- Neviditelná plná lišta — jen pro měření přirozené šířky (U10). -->
    <div class="shpd-viewer-bar shpd-viewer-bar--measure" bind:this={measureEl} aria-hidden="true" inert>
      {@render fullBar(true)}
    </div>

    <div
      class="shpd-viewer-bar"
      class:shpd-viewer-bar--compact={compact}
      data-testid="viewer-bar"
      data-bar-mode={compact ? 'compact' : 'full'}
    >
      {#if compact}
        {@render actionButtons(false)}
        {@render searchField(false)}
        {@render toggles(false)}
        {#if hasPanel}
          <button
            type="button"
            class="shpd-viewer-bar__filter"
            class:shpd-viewer-bar__filter--active={active.length > 0}
            bind:this={panelAnchor}
            aria-haspopup="dialog"
            aria-expanded={panelOpen}
            aria-label={t('viewer.filters.buttonLabel', { count: active.length })}
            data-testid="viewer-filter-toggle"
            onclick={() => { panelOpen = !panelOpen; }}
          >
            <Icon icon={iconFilter} />
            <span>{t('viewer.filters.more')}</span>
            {#if active.length > 0}
              <span class="shpd-viewer-bar__count" aria-hidden="true">{active.length}</span>
            {/if}
          </button>
        {/if}
      {:else}
        {@render fullBar(false)}
      {/if}
    </div>
  </div>

  <Popover
    open={moreOpen && !compact}
    anchor={moreAnchor}
    placement="bottom"
    width="25rem"
    testid="viewer-filter-more-popover"
    onClose={() => { moreOpen = false; }}
  >
    <div class="shpd-viewer-bar__more-fields">
      {#each split.more as f (f.id)}
        <ViewerFilterField
          filter={f}
          value={values[f.id] ?? ''}
          {values}
          valueLabel={labelOf(f)}
          inline
          onChange={(value, label) => onFilterChange?.(f.id, value, label)}
        />
      {/each}
    </div>
    {#if resettable}
      <div class="shpd-viewer-bar__more-footer">
        <button type="button" class="shpd-viewer-bar__reset" data-testid="viewer-filter-reset" onclick={resetFilters}>
          {t('viewer.filters.clearAll')}
        </button>
      </div>
    {/if}
  </Popover>

  <Popover
    open={panelOpen && compact}
    anchor={panelAnchor}
    placement="bottom"
    width="25rem"
    testid="viewer-filter-panel-popover"
    onClose={() => { panelOpen = false; }}
  >
    {@render filterPanel()}
  </Popover>
{/if}

<style>
  /* Jedna řada ovládacích prvků; když se nevejde, zalomí se (úzký viewer
     má kompaktní lištu — zalomení je jen pojistka). */
  .shpd-viewer-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--shpd-space-sm);
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    border-bottom: 1px solid var(--shpd-color-border);
    background-color: var(--shpd-color-bg);
    flex-shrink: 0;
  }

  /* Obal: dostupná šířka pro měření a kotva neviditelné kopie. */
  .shpd-viewer-bar-host {
    position: relative;
    flex-shrink: 0;
    min-width: 0;
  }

  /* Neviditelná plná lišta v jedné řadě — její šířka je přirozená šířka
     plné lišty. Mimo tok, bez zásahu myši; `inert` ji vyjme i z fokusu. */
  .shpd-viewer-bar--measure {
    position: absolute;
    top: 0;
    left: 0;
    width: max-content;
    flex-wrap: nowrap;
    visibility: hidden;
    pointer-events: none;
    border-bottom-color: transparent;
  }

  /* V kopii má hledání svou základní šířku — v liště se smí zúžit. */
  .shpd-viewer-bar--measure .shpd-viewer-bar__search {
    flex: none;
    width: 16rem;
  }

  /* Kompaktní lišta: hledání bere zbylé místo a smí se zúžit dřív, než by
     se lišta zalomila. */
  .shpd-viewer-bar--compact .shpd-viewer-bar__search {
    flex: 1 1 10rem;
    min-width: 8rem;
    max-width: 24rem;
  }

  /* Telefon: řádek hledání s tlačítkem Filtr, pod ním štítky filtrů. */
  .shpd-viewer-bar--phone {
    flex-direction: column;
    align-items: stretch;
    flex-wrap: nowrap;
  }

  .shpd-viewer-bar__phone-row {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-sm);
    min-width: 0;
  }

  .shpd-viewer-bar__phone-row .shpd-viewer-bar__search {
    flex: 1 1 auto;
    min-width: 0;
  }

  .shpd-viewer-bar__chips {
    display: flex;
    flex-wrap: wrap;
    gap: var(--shpd-space-xs);
    min-width: 0;
  }

  /* Tlačítko Filtr (úzká lišta, telefon) — ovládací prvek lišty jako
     tlačítko filtru; s aktivním filtrem podbarvené. */
  .shpd-viewer-bar__filter {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: center;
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
    white-space: nowrap;
    cursor: pointer;
    flex-shrink: 0;
  }

  .shpd-viewer-bar__filter:hover {
    background-color: var(--shpd-color-bg-hover);
  }

  .shpd-viewer-bar__filter:focus-visible {
    outline: none;
    border-color: var(--shpd-color-border-focus);
    box-shadow: 0 0 0 2px var(--shpd-color-focus-ring);
  }

  .shpd-viewer-bar__filter--active {
    background-color: var(--shpd-color-primary-soft);
  }

  .shpd-viewer-bar__filter--active:hover {
    background-color: var(--shpd-color-primary-soft-2);
  }

  .shpd-viewer-bar__filter--square {
    width: var(--shpd-control-height);
    padding: 0;
  }

  /* Počet aktivních filtrů. */
  .shpd-viewer-bar__count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 1.25rem;
    height: 1.25rem;
    padding: 0 var(--shpd-space-xs);
    box-sizing: border-box;
    border-radius: var(--shpd-radius-full);
    background-color: var(--shpd-color-primary);
    color: var(--shpd-color-text-on-fill);
    font-size: var(--shpd-font-size-xs);
    font-weight: 600;
    font-variant-numeric: tabular-nums;
  }

  /* Odznak v rohu čtvercového tlačítka. */
  .shpd-viewer-bar__count--badge {
    position: absolute;
    top: -0.375rem;
    right: -0.375rem;
  }

  .shpd-viewer-bar__actions {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-sm);
    flex-shrink: 0;
  }

  /* Oddělovač akcí od hledání a filtrů — jen když viewer akce má. */
  .shpd-viewer-bar__separator {
    align-self: stretch;
    width: 1px; /* px-ok: vlasová čára */
    margin: var(--shpd-space-xs) 0;
    background-color: var(--shpd-color-border);
    flex-shrink: 0;
  }

  .shpd-viewer-bar__search {
    position: relative;
    flex: 0 1 16rem;
    min-width: 10rem;
  }

  /* Výška, písmo a rámeček ovládacího prvku z tokenů (#156 D106–D109). */
  .shpd-viewer-bar__search-input {
    width: 100%;
    box-sizing: border-box;
    height: var(--shpd-control-height);
    padding: 0 var(--shpd-space-sm);
    padding-right: 1.75rem;
    font-family: inherit;
    font-size: var(--shpd-font-size-field);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    background-color: var(--shpd-color-bg);
    color: var(--shpd-color-text);
    outline: none;
    transition: border-color 0.15s, box-shadow 0.15s;
  }

  .shpd-viewer-bar__search-input:focus {
    border-color: var(--shpd-color-border-focus);
    box-shadow: 0 0 0 2px var(--shpd-color-focus-ring);
  }

  .shpd-viewer-bar__search-clear {
    position: absolute;
    right: 0.25rem;
    top: 50%;
    transform: translateY(-50%);
    width: 1.25rem;
    height: 1.25rem;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0;
    border: none;
    background: none;
    font-size: var(--shpd-font-size-base);
    color: var(--shpd-color-text-secondary);
    cursor: pointer;
    border-radius: var(--shpd-radius-sm);
  }

  .shpd-viewer-bar__search-clear:hover {
    color: var(--shpd-color-text);
    background-color: var(--shpd-color-bg-hover);
  }

  /* „+ Filtr“ — přerušovaný rámeček odliší přidání filtru od filtru. */
  .shpd-viewer-bar__more {
    display: inline-flex;
    align-items: center;
    gap: var(--shpd-space-xs);
    box-sizing: border-box;
    height: var(--shpd-control-height);
    padding: 0 var(--shpd-space-sm);
    background: none;
    border: 1px dashed var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-control);
    font-family: var(--shpd-font-family);
    white-space: nowrap;
    cursor: pointer;
    flex-shrink: 0;
  }

  .shpd-viewer-bar__more:hover {
    color: var(--shpd-color-text);
    background-color: var(--shpd-color-bg-hover);
  }

  .shpd-viewer-bar__more:focus-visible {
    outline: none;
    border-color: var(--shpd-color-border-focus);
    box-shadow: 0 0 0 2px var(--shpd-color-focus-ring);
  }

  .shpd-viewer-bar__more-fields {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
  }

  .shpd-viewer-bar__more-footer {
    margin-top: var(--shpd-space-md);
    padding-top: var(--shpd-space-sm);
    border-top: 1px solid var(--shpd-color-border);
  }

  .shpd-viewer-bar__reset {
    padding: var(--shpd-space-xs) 0;
    border: none;
    background: none;
    font-family: inherit;
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-primary-text);
    cursor: pointer;
  }

  .shpd-viewer-bar__reset:hover {
    text-decoration: underline;
  }
</style>
