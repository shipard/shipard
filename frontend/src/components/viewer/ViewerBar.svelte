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
   *
   * Akce, hledání a přepínače jsou v plné i kompaktní liště tytéž prvky —
   * kreslí se jednou, mimo větev režimu. Pole hledání tak přepnutí režimu
   * přežije i s focusem a rozepsaným slovem (#215): lišta se po načtení
   * filtrů nebo po nastavení filtru z hledání smí přepnout pod rukama.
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
  import ViewerSearchField from './ViewerSearchField.svelte';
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
    /** `onSearchInput(text, query)` — text pole a text pro hledání bez
     *  klíčových slov; `onSearchKeywords({filters, viewGroup, raw, query})`
     *  — klíčová slova použitá v poli (#214). */
    onSearchInput,
    onSearchClear,
    onSearchKeywords,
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

  // Skutečné pole hledání (ne měřicí kopie) — plná, kompaktní i telefonní lišta.
  let searchRef = $state(null);

  /**
   * Focus do pole hledání (#215). `silent` = focus z kódu po otevření
   * vieweru: nápovědný řádek neotevře (D214). Bez něj jako kliknutí do pole
   * s označeným textem (zkratka `/`, D215).
   *
   * @returns {boolean} má pole focus? (false = pole není vidět)
   */
  export function focusSearch({ silent = false } = {}) {
    if (!searchRef) return false;
    return silent ? searchRef.focusSilently() : searchRef.focusAndSelect();
  }
</script>

{#snippet viewGroupMenu(measure)}
  {#if viewGroups.length > 0}
    <ViewerViewGroupMenu groups={viewGroups} value={activeViewGroup} {measure} onChange={onViewGroupChange} />
  {/if}
{/snippet}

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
  <!-- Pole hledání s klíčovými slovy filtrů (#214). Úzká lišta a telefon:
       nabídku pod polem kotví lišta — je přes celou její šířku. -->
  <div class="shpd-viewer-bar__search">
    {#if measure}
      <ViewerSearchField
        value={search}
        {filters}
        {values}
        {viewGroups}
        measure
      />
    {:else}
      <ViewerSearchField
        bind:this={searchRef}
        value={search}
        {filters}
        {values}
        {viewGroups}
        onInput={onSearchInput}
        onClear={onSearchClear}
        onKeywords={onSearchKeywords}
        wide={phone || compact}
      />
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

<!-- Tlačítka filtrů plné lišty a „+ Filtr“. `measure` = neviditelná kopie
     pro měření: stejné prvky, bez testid, bez kotvy a bez bubliny. -->
{#snippet filterButtons(measure)}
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
      {@render viewGroupMenu(true)}
      {@render actionButtons(true)}
      {@render searchField(true)}
      {@render toggles(true)}
      {@render filterButtons(true)}
    </div>

    <div
      class="shpd-viewer-bar"
      class:shpd-viewer-bar--compact={compact}
      data-testid="viewer-bar"
      data-bar-mode={compact ? 'compact' : 'full'}
    >
      <!-- Stav je v kompaktní liště v panelu filtrů. -->
      {#if !compact}
        {@render viewGroupMenu(false)}
      {/if}
      {@render actionButtons(false)}
      {@render searchField(false)}
      {@render toggles(false)}
      {#if compact}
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
        {@render filterButtons(false)}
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

  /* Kotva nabídky klíčových slov pod polem hledání (#214). */
  .shpd-viewer-bar--compact {
    position: relative;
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
    /* Kotva nabídky klíčových slov pod polem hledání (#214). */
    position: relative;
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

  /* Místo pole hledání v liště; pole samo je `ViewerSearchField`. */
  .shpd-viewer-bar__search {
    flex: 0 1 16rem;
    min-width: 10rem;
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
