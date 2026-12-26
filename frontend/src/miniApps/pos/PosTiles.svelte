<script>
  // Tlačítka kasy (#222 U27): záložky skupin (jediná skupina je nemá)
  // a mřížka dlaždic s textem a cenou, dost velkých na prst.
  //
  // Props:
  //   groups    `[{id, name, buttons: [{id, item, text, unit, color, ask, price}]}]`
  //   groupId   vybraná skupina (bindable)
  //   disabled  dlaždice nejdou stisknout (zdroj dat jen ke čtení)
  //   onPick    stisk dlaždice — dostane tlačítko
  import { t } from '../../i18n/index.js';
  import { formatPrice } from './display.js';
  import { toMinor } from './money.js';
  import { buttonAsks } from './saleRows.js';
  import { tileColor } from './tileColors.js';

  let { groups = [], groupId = $bindable(null), disabled = false, onPick } = $props();

  let group = $derived(groups.find((item) => item.id === groupId) ?? groups[0] ?? null);

  /** Druhý řádek dlaždice: cena, u dotazu na množství i s jednotkou. */
  function priceLine(button) {
    const minor = toMinor(button.price);
    if (minor === null) return t('posApp.tile.askPrice');
    const price = formatPrice(minor);
    return buttonAsks(button) === 'quantity' && button.unit ? `${price} / ${button.unit}` : price;
  }
</script>

<section class="shpd-pos-tiles" aria-label={t('posApp.tiles.label')}>
  {#if groups.length > 1}
    <div class="shpd-pos-tiles__tabs" role="tablist" aria-label={t('posApp.tiles.groups')}>
      {#each groups as item (item.id)}
        <button
          type="button"
          role="tab"
          class="shpd-pos-tiles__tab"
          class:shpd-pos-tiles__tab--active={item.id === group?.id}
          aria-selected={item.id === group?.id}
          onclick={() => (groupId = item.id)}
          data-testid="pos-group-{item.id}"
        >
          {item.name}
        </button>
      {/each}
    </div>
  {/if}

  <div class="shpd-pos-tiles__grid" role={groups.length > 1 ? 'tabpanel' : undefined} data-testid="pos-tiles">
    {#each group?.buttons ?? [] as button (button.id)}
      <button
        type="button"
        class="shpd-pos-tile shpd-pos-tile--{tileColor(button.color)}"
        {disabled}
        onclick={() => onPick?.(button)}
        data-testid="pos-tile-{button.id}"
      >
        <span class="shpd-pos-tile__text" data-testid="pos-tile-text">{button.text}</span>
        <span class="shpd-pos-tile__price" data-testid="pos-tile-price">{priceLine(button)}</span>
      </button>
    {/each}
  </div>
</section>

<style>
  .shpd-pos-tiles {
    display: flex;
    flex-direction: column;
    min-width: 0;
    min-height: 0;
    height: 100%;
  }

  /* Záložky skupin: jeden řádek, který se na úzké obrazovce posouvá. */
  .shpd-pos-tiles__tabs {
    display: flex;
    flex: none;
    gap: var(--shpd-space-xs);
    padding: var(--shpd-space-sm) var(--shpd-space-md) 0;
    overflow-x: auto;
    border-bottom: 1px solid var(--shpd-color-border);
  }

  .shpd-pos-tiles__tab {
    flex: none;
    min-height: 3rem;
    padding: 0 var(--shpd-space-md);
    background: transparent;
    border: 0;
    border-bottom: 3px solid transparent;
    color: var(--shpd-color-text-secondary);
    font: inherit;
    font-size: var(--shpd-font-size-control);
    white-space: nowrap;
    cursor: pointer;
    touch-action: manipulation;
  }

  .shpd-pos-tiles__tab:hover {
    color: var(--shpd-color-text);
  }

  .shpd-pos-tiles__tab--active {
    border-bottom-color: var(--shpd-color-primary-text);
    color: var(--shpd-color-primary-text);
    font-weight: var(--shpd-font-weight-strong);
  }

  .shpd-pos-tiles__tab:focus-visible {
    outline: 2px solid var(--shpd-color-border-focus);
    outline-offset: -2px;
  }

  .shpd-pos-tiles__grid {
    display: grid;
    flex: 1;
    grid-template-columns: repeat(auto-fill, minmax(8rem, 1fr));
    grid-auto-rows: min-content;
    gap: var(--shpd-space-sm);
    align-content: start;
    min-height: 0;
    padding: var(--shpd-space-md);
    overflow-y: auto;
  }

  /* Dlaždice: text a cena na podkladu z palety (tokeny dlaždic, D3).
     Výška aspoň 3,5 rem na prst (U27), dlouhý text se zalomí na dva řádky. */
  .shpd-pos-tile {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: var(--shpd-space-xs);
    min-width: 0;
    min-height: 4.5rem;
    padding: var(--shpd-space-sm) 0.75rem;
    border: 2px solid transparent;
    border-radius: var(--shpd-radius-md);
    font: inherit;
    text-align: left;
    cursor: pointer;
    touch-action: manipulation;
    user-select: none;
    transition: border-color 0.1s, transform 0.05s;
  }

  .shpd-pos-tile:hover:not(:disabled) {
    border-color: currentColor;
  }

  .shpd-pos-tile:active:not(:disabled) {
    transform: scale(0.97);
  }

  .shpd-pos-tile:focus-visible {
    outline: 2px solid var(--shpd-color-border-focus);
    outline-offset: 2px;
  }

  .shpd-pos-tile:disabled {
    opacity: 0.5;
    cursor: not-allowed;
  }

  .shpd-pos-tile__text {
    display: -webkit-box;
    overflow: hidden;
    font-size: var(--shpd-font-size-control);
    font-weight: var(--shpd-font-weight-strong);
    line-height: 1.25;
    overflow-wrap: anywhere;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
    line-clamp: 2;
  }

  .shpd-pos-tile__price {
    align-self: flex-end;
    font-size: var(--shpd-font-size-body);
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }

  .shpd-pos-tile--gray { background-color: var(--shpd-color-tile-gray-bg); color: var(--shpd-color-tile-gray-text); }
  .shpd-pos-tile--blue { background-color: var(--shpd-color-tile-blue-bg); color: var(--shpd-color-tile-blue-text); }
  .shpd-pos-tile--teal { background-color: var(--shpd-color-tile-teal-bg); color: var(--shpd-color-tile-teal-text); }
  .shpd-pos-tile--green { background-color: var(--shpd-color-tile-green-bg); color: var(--shpd-color-tile-green-text); }
  .shpd-pos-tile--yellow { background-color: var(--shpd-color-tile-yellow-bg); color: var(--shpd-color-tile-yellow-text); }
  .shpd-pos-tile--orange { background-color: var(--shpd-color-tile-orange-bg); color: var(--shpd-color-tile-orange-text); }
  .shpd-pos-tile--red { background-color: var(--shpd-color-tile-red-bg); color: var(--shpd-color-tile-red-text); }
  .shpd-pos-tile--purple { background-color: var(--shpd-color-tile-purple-bg); color: var(--shpd-color-tile-purple-text); }
</style>
