<script>
  // Tichý přepínač zobrazení — malé tlačítko s rámečkem vedle nadpisu nebo
  // v liště: „Velké náhledy“ / „Miniatury“, „Skrýt náhled“ / „Zobrazit
  // náhled“ (#202 D167, U5, U12). Jeden vzhled pro sekci příloh detailu,
  // sloupec náhledu i tab Přílohy formuláře; popisek dodává hostitel.
  let { label, onclick, testid = null } = $props();
</script>

<button type="button" class="shpd-view-toggle" data-testid={testid} {onclick}>
  {label}
</button>

<style>
  .shpd-view-toggle {
    border: 1px solid var(--shpd-color-border);
    background: var(--shpd-color-bg);
    color: var(--shpd-color-text-secondary);
    border-radius: var(--shpd-radius-md);
    padding: 0.125rem 0.625rem;
    font: inherit;
    font-size: var(--shpd-font-size-meta);
    white-space: nowrap;
    cursor: pointer;
  }

  .shpd-view-toggle:hover {
    color: var(--shpd-color-text);
    border-color: var(--shpd-color-text-secondary);
  }
</style>
