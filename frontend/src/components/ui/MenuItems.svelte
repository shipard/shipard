<script>
  // Položky nabídky v bublině — sdílí je kebab (`KebabMenu`) a dělené
  // tlačítko (`SplitButton`), aby nabídka akcí vypadala všude stejně.
  // Kreslí jen seznam; bublinu (`Popover`), její otevření a zavření drží
  // volající.
  //
  // Props:
  //   items   [{key, label, danger?, disabled?, testid?, run}] — neaktivní
  //           položka zůstává vidět; skrytí je věc volajícího
  //   onPick  (item) => void — klik na položku. Volající má bublinu nejdřív
  //           zavřít a teprve pak spustit `item.run()` (docs/frontend.md →
  //           Past: zavírání menu z handleru položky).
  let { items = [], onPick } = $props();
</script>

<div class="shpd-menu-items" role="menu">
  {#each items as item (item.key)}
    <button
      type="button"
      role="menuitem"
      class="shpd-menu-items__item"
      class:shpd-menu-items__item--danger={item.danger}
      disabled={item.disabled}
      data-testid={item.testid}
      onclick={() => onPick?.(item)}
    >
      {item.label}
    </button>
  {/each}
</div>

<style>
  /* Světlé pozadí dává Popover — i u nabídky otevřené z barevné lišty. */
  .shpd-menu-items {
    display: flex;
    flex-direction: column;
    min-width: 11.25rem;
    padding: var(--shpd-space-xs) 0;
  }

  .shpd-menu-items__item {
    text-align: left;
    padding: 0.625rem 0.875rem;
    border: none;
    background: none;
    font-family: inherit;
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text);
    cursor: pointer;
  }

  .shpd-menu-items__item:hover:not(:disabled) {
    background-color: var(--shpd-color-bg-hover);
  }

  .shpd-menu-items__item:disabled {
    opacity: 0.5;
    cursor: not-allowed;
  }

  /* Destruktivní akce červeně — závažnost je vidět i bez velkého tlačítka. */
  .shpd-menu-items__item--danger {
    color: var(--shpd-color-danger-text);
  }
</style>
