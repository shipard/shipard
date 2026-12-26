<script>
  // Hledání položky na kase (#222 D9, U25, U26) — jedno pole pro název, kód,
  // SKU i EAN. Psaní hledá text; Enter (i od čtečky v režimu klávesnice,
  // která do pole píše jako člověk) nejdřív zkusí přesnou shodu kódu a jedinou
  // prodejnou položku rovnou vybere. Neprodejná položka je v seznamu
  // neaktivní s důvodem.
  //
  // Vzniká s otevřením (`{#if}` u volajícího); `initial` je text, se kterým
  // se otevírá (kód načtený čtečkou, ke kterému není jediná shoda).
  //
  // Props:
  //   initial   text v poli po otevření
  //   currency  měna kasy
  //   search    (text) → odpověď operace `search` textem
  //   exact     (text) → odpověď operace `search` s přesnou shodou kódu
  //   onPick    dostane položku z hledání
  //   onClose
  //
  // Metody (bind:this):
  //   submitText(text)  text zvenku (čtečka přes most) — jako Enter v poli
  import { onDestroy } from 'svelte';
  import Button from '../../components/ui/Button.svelte';
  import Input from '../../components/ui/Input.svelte';
  import Modal from '../../components/ui/Modal.svelte';
  import Notice from '../../components/ui/Notice.svelte';
  import { t } from '../../i18n/index.js';
  import { formatPrice } from './display.js';
  import { SEARCH_MAX_LENGTH, SEARCH_MIN_LENGTH, canSearch, createItemSearch, scanOutcome, searchText } from './itemSearch.js';
  import { toMinor } from './money.js';

  let { initial = '', currency = '', search, exact, onPick, onClose } = $props();

  let query = $state(searchText(initial));
  let result = $state.raw({ status: 'idle', text: '', items: [], more: false });
  // Položka, kterou Enter našel přesnou shodou, ale prodat ji nejde.
  let refused = $state.raw(null);
  let box = $state(null);
  let submitting = 0;

  const runner = createItemSearch({
    search: (text) => search(text),
    onState: (state) => {
      result = state;
    },
  });
  onDestroy(() => runner.stop());

  if (query !== '') runner.now(query);

  function onInput() {
    refused = null;
    submitting += 1;
    runner.type(query);
  }

  /** Enter: přesná shoda kódu má přednost, jinak hledat text hned. */
  async function submit() {
    const text = searchText(query);
    if (text === '') return;
    refused = null;
    submitting += 1;
    const mine = submitting;
    runner.now(text);

    const response = await exact(text);
    if (mine !== submitting || response?.success !== true) return;
    const outcome = scanOutcome(response.data);
    if (outcome.kind === 'add') {
      onPick?.(outcome.item);
    } else if (outcome.kind === 'unavailable') {
      refused = outcome.item;
    }
  }

  export function submitText(text) {
    query = searchText(text);
    submit();
  }

  function onKeydown(event) {
    if (event.key === 'Enter') {
      event.preventDefault();
      submit();
    }
  }

  // Pole má fokus hned — obsluha píše, čtečka v režimu klávesnice také.
  $effect(() => {
    box?.querySelector('input')?.focus();
  });

  function priceText(item) {
    const minor = toMinor(item.price);
    if (minor === null) return t('posApp.tile.askPrice');
    return item.unit ? `${formatPrice(minor)} / ${item.unit}` : formatPrice(minor);
  }
</script>

<Modal title={t('posApp.search.title')} open={true} {onClose} width="32rem" height="36rem" testid="pos-search-dialog">
  <div class="shpd-pos-search">
    <div class="shpd-pos-search__field" bind:this={box}>
      <Input
        bind:value={query}
        placeholder={t('posApp.search.placeholder')}
        maxlength={SEARCH_MAX_LENGTH}
        oninput={onInput}
        onkeydown={onKeydown}
        autocomplete="off"
        testid="pos-search-input"
      />
    </div>

    {#if refused !== null}
      <Notice tone="warning" title={t('posApp.scan.unavailable', { name: refused.name, reason: refused.reason ?? '' })} data-testid="pos-search-refused" />
    {/if}

    <div class="shpd-pos-search__results" aria-live="polite" data-testid="pos-search-results" data-status={result.status}>
      {#if result.status === 'failed'}
        <Notice tone="danger" title={t('posApp.search.failed')}>
          <Button label={t('posApp.failed.retry')} variant="secondary" size="sm" onclick={() => runner.now(query)} testid="pos-search-retry" />
        </Notice>
      {:else if result.status === 'idle' || result.status === 'short'}
        <p class="shpd-pos-search__hint">{t('posApp.search.hint', { min: SEARCH_MIN_LENGTH })}</p>
      {:else if result.items.length === 0}
        <p class="shpd-pos-search__hint" data-testid="pos-search-empty">
          {result.status === 'loading' ? t('common.loading') : t('posApp.search.empty', { text: result.text })}
        </p>
      {:else}
        <ul class="shpd-pos-search__list" class:shpd-pos-search__list--stale={result.status === 'loading'}>
          {#each result.items as item (item.id)}
            <li>
              <button
                type="button"
                class="shpd-pos-search__item"
                disabled={!item.available}
                onclick={() => onPick?.(item)}
                data-testid="pos-search-item"
                data-item={item.id}
              >
                <span class="shpd-pos-search__main">
                  <span class="shpd-pos-search__name" data-testid="pos-search-item-name">{item.name}</span>
                  <span class="shpd-pos-search__code">
                    {item.code}{#if !item.available && item.reason}<span class="shpd-pos-search__reason" data-testid="pos-search-reason"> · {item.reason}</span>{/if}
                  </span>
                </span>
                <span class="shpd-pos-search__price">{priceText(item)}</span>
              </button>
            </li>
          {/each}
        </ul>
        {#if result.more}
          <p class="shpd-pos-search__hint" data-testid="pos-search-more">{t('posApp.search.more')}</p>
        {/if}
      {/if}
    </div>
  </div>

  {#snippet footer()}
    <Button label={t('common.close')} variant="secondary" dismiss onclick={onClose} testid="pos-search-close" />
  {/snippet}
</Modal>

<style>
  .shpd-pos-search {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
    min-height: 0;
  }

  .shpd-pos-search__hint {
    margin: 0;
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-body);
  }

  .shpd-pos-search__list {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-xs);
    margin: 0 0 var(--shpd-space-sm);
    padding: 0;
    list-style: none;
  }

  /* Výsledek minulého textu, dokud nepřijde nový. */
  .shpd-pos-search__list--stale {
    opacity: 0.6;
  }

  .shpd-pos-search__item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--shpd-space-md);
    width: 100%;
    min-height: 3.5rem;
    padding: var(--shpd-space-xs) var(--shpd-space-md);
    background-color: var(--shpd-color-bg);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    color: var(--shpd-color-text);
    font: inherit;
    text-align: left;
    cursor: pointer;
    touch-action: manipulation;
  }

  .shpd-pos-search__item:hover:not(:disabled) {
    background-color: var(--shpd-color-bg-hover);
  }

  .shpd-pos-search__item:focus-visible {
    outline: 2px solid var(--shpd-color-border-focus);
    outline-offset: 2px;
  }

  .shpd-pos-search__item:disabled {
    background-color: var(--shpd-color-bg-secondary);
    color: var(--shpd-color-text-secondary);
    cursor: default;
  }

  .shpd-pos-search__main {
    display: flex;
    flex-direction: column;
    min-width: 0;
  }

  .shpd-pos-search__name {
    overflow: hidden;
    font-size: var(--shpd-font-size-field);
    font-weight: var(--shpd-font-weight-strong);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .shpd-pos-search__code {
    overflow: hidden;
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-body);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .shpd-pos-search__reason {
    color: var(--shpd-color-warning-text);
  }

  .shpd-pos-search__price {
    flex: none;
    font-size: var(--shpd-font-size-field);
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }
</style>
