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
   * Lišta nemá `overflow: hidden` — bubliny se kreslí do těla stránky, ale
   * fokusový rámeček tlačítek ořezaný být nesmí.
   */
  import Button from '../ui/Button.svelte';
  import Popover from '../ui/Popover.svelte';
  import ViewerViewGroupMenu from './ViewerViewGroupMenu.svelte';
  import ViewerFilterButton from './ViewerFilterButton.svelte';
  import ViewerFilterField from './ViewerFilterField.svelte';
  import { t } from '../../i18n/index.js';
  import {
    iconAdd, iconDelete, iconRefresh, iconFilter, iconExpandAll, iconCollapseAll, resolveIcon,
  } from '../../icons.js';
  import { splitFilters, filterValueLabel, differsFromDefaults } from '../../utils/viewerFilters.js';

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
</script>

<div class="shpd-viewer-bar" data-testid="viewer-bar">
  {#if viewGroups.length > 0}
    <ViewerViewGroupMenu groups={viewGroups} value={activeViewGroup} onChange={onViewGroupChange} />
  {/if}

  {#if actions.length > 0}
    <div class="shpd-viewer-bar__actions">
      {#each actions as action (action.id)}
        <Button
          label={action.label}
          icon={actionIcon(action)}
          variant={action.variant ?? 'secondary'}
          size={action.size ?? 'md'}
          disabled={action.disabled === true}
          testid={`viewer-action:${action.id}`}
          onclick={() => onAction?.(action.id)}
        />
      {/each}
    </div>
    <span class="shpd-viewer-bar__separator" aria-hidden="true"></span>
  {/if}

  <div class="shpd-viewer-bar__search">
    <input
      class="shpd-viewer-bar__search-input"
      data-testid="viewer-search"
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

  {#if layoutToggle}
    <!-- Ikona ukazuje CÍLOVÝ layout (další v pořadí meta.layouts). -->
    <Button
      iconOnly
      variant="ghost"
      icon={layoutToggle.icon}
      label={layoutToggle.label}
      testid="viewer-layout-toggle"
      onclick={() => onLayoutToggle?.()}
    />
  {/if}

  {#if tree}
    <Button
      iconOnly
      variant="ghost"
      icon={iconExpandAll}
      label={t('viewer.tree.expandAll')}
      testid="viewer-tree-expand-all"
      onclick={() => onTreeExpandAll?.()}
    />
    <Button
      iconOnly
      variant="ghost"
      icon={iconCollapseAll}
      label={t('viewer.tree.collapseAll')}
      testid="viewer-tree-collapse-all"
      onclick={() => onTreeCollapseAll?.()}
    />
  {/if}

  {#each barButtons as f (f.id)}
    <ViewerFilterButton
      filter={f}
      value={values[f.id] ?? ''}
      {values}
      valueLabel={labelOf(f)}
      onChange={(value, label) => onFilterChange?.(f.id, value, label)}
    />
  {/each}

  {#if split.more.length > 0}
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

    <Popover
      open={moreOpen}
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
  {/if}
</div>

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
