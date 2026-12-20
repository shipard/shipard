<script>
  // Stavový řádek (#128 D1–D5, D9): jeden řádek přes celou šířku okna pod
  // shellem — stav prostředí, zdroje dat, modulů, úloh na pozadí a tohoto
  // zařízení. Kreslí ho `AppShell`, shell o něm neví. Položky drží
  // `statusItemsStore`; řádek bez položek se nevykreslí (D5).
  //
  // Rozložení podle šířky (D5): plné štítky → jen ikony → ikony a „+N“.
  // Šířky se měří na skryté kopii štítků, rozhoduje čistá funkce
  // `pickLayout`; do „+N“ mizí nejdřív klidné stavy (`splitOverflow`).
  //
  // Ohlášení čtečce (D9) je mimo `<footer>` a žije i bez řádku — na
  // telefonu a ve chvíli, kdy první položka teprve přibývá: skrytá oblast
  // `role="status"` dostane text jen při nové nebo zhoršené položce, ne
  // s každým obnovením.
  //
  // Props:
  //   bar      kreslit řádek (AppShell ho na telefonu vypíná — tam je
  //            indikátor v `MobileTopBar`, D8)
  //   actions  nabízet v bublinách navigační akce položek (výchozí ano);
  //            hostitel miniaplikací je vypíná — cíle akcí jsou obrazovky
  //            hlavní aplikace (#184 U6)
  import Popover from '../ui/Popover.svelte';
  import StatusChip from '../ui/StatusChip.svelte';
  import StatusItemDetails from '../ui/StatusItemDetails.svelte';
  import { statusItemsStore } from '../../stores/statusItems.svelte.js';
  import { t } from '../../i18n/index.js';
  import { pickLayout, splitOverflow, zoneOf } from '../../utils/statusItems.js';
  import { untrack } from 'svelte';

  let { bar = true, actions = true } = $props();

  let items = $derived(statusItemsStore.items);
  let announcement = $derived(statusItemsStore.announcement);

  let rowEl = $state(null);
  let measureEl = $state(null);
  let layout = $state({ mode: 'full', visible: Infinity });

  let split = $derived(splitOverflow(items, layout.mode === 'more' ? layout.visible : items.length));
  let iconOnly = $derived(layout.mode !== 'full');
  let zones = $derived({
    left: split.shown.filter((item) => zoneOf(item) === 'left'),
    center: split.shown.filter((item) => zoneOf(item) === 'center'),
    right: split.shown.filter((item) => zoneOf(item) === 'right'),
  });

  let moreOpen = $state(false);
  let moreAnchor = $state(null);

  // Bublina „+N“ nemá co ukázat, jakmile se štítky zase vejdou.
  $effect(() => {
    if (split.hidden.length === 0) moreOpen = false;
  });

  // Měření: plné štítky, jedna ikona a „+N“ leží ve skryté řadě se stejnými
  // styly, takže šířky platí pro aktuální písmo i jazyk. Přepočítává se při
  // změně položek, šířky okna a velikosti měřicí řady (dočtené písmo).
  $effect(() => {
    if (!rowEl || !measureEl) return;
    const count = items.length; // závislost efektu

    const measure = () => {
      const widthOf = (selector) =>
        [...measureEl.querySelectorAll(selector)].map((el) => el.getBoundingClientRect().width);
      const styles = getComputedStyle(rowEl);
      const gap = parseFloat(styles.columnGap) || 0;
      const padding = (parseFloat(styles.paddingLeft) || 0) + (parseFloat(styles.paddingRight) || 0);
      const next = pickLayout({
        // Tři zóny dělí nejvýš dvě mezery navíc — rezerva, ať poslední
        // štítek nepřeteče o pár pixelů.
        available: rowEl.clientWidth - padding - 2 * gap,
        fullWidths: widthOf('[data-measure="full"] > *').slice(0, count),
        iconWidth: widthOf('[data-measure="icon"] > *')[0] ?? 0,
        moreWidth: widthOf('[data-measure="more"]')[0] ?? 0,
        gap,
      });
      if (next.mode !== layout.mode || next.visible !== layout.visible) layout = next;
    };

    // Měření čte i zapisuje `layout` — mimo sledování, ať se efekt nespouští sám sebou.
    untrack(measure);
    let raf = 0;
    const observer = new ResizeObserver(() => {
      cancelAnimationFrame(raf);
      raf = requestAnimationFrame(measure);
    });
    observer.observe(rowEl);
    observer.observe(measureEl);
    return () => {
      cancelAnimationFrame(raf);
      observer.disconnect();
    };
  });
</script>

{#if bar && items.length > 0}
  <footer class="shpd-statusbar" aria-label={t('statusBar.label')} data-testid="status-bar" data-mode={layout.mode}>
    <div class="shpd-statusbar__row" bind:this={rowEl}>
      <div class="shpd-statusbar__zone shpd-statusbar__zone--left">
        {#each zones.left as item (item.id)}
          <StatusChip {item} {iconOnly} {actions} />
        {/each}
        {#if split.hidden.length > 0}
          <button
            type="button"
            class="shpd-statusbar__more"
            bind:this={moreAnchor}
            onclick={() => (moreOpen = !moreOpen)}
            aria-label={t('statusBar.more', { count: split.hidden.length })}
            aria-haspopup="dialog"
            aria-expanded={moreOpen}
            data-testid="status-more"
          >+{split.hidden.length}</button>
          {#if moreOpen}
            <Popover open={true} anchor={moreAnchor} placement="top" onClose={() => (moreOpen = false)} testid="status-more-popover">
              <StatusItemDetails items={split.hidden} {actions} onAction={() => (moreOpen = false)} />
            </Popover>
          {/if}
        {/if}
      </div>
      {#if zones.center.length > 0}
        <div class="shpd-statusbar__zone shpd-statusbar__zone--center">
          {#each zones.center as item (item.id)}
            <StatusChip {item} {iconOnly} {actions} />
          {/each}
        </div>
      {/if}
      {#if zones.right.length > 0}
        <div class="shpd-statusbar__zone shpd-statusbar__zone--right">
          {#each zones.right as item (item.id)}
            <StatusChip {item} {iconOnly} {actions} />
          {/each}
        </div>
      {/if}
    </div>

    <!-- Měřicí kopie: mimo tok, mimo Tab i čtečku. -->
    <div class="shpd-statusbar__measure" bind:this={measureEl} aria-hidden="true" inert>
      <div class="shpd-statusbar__measure-row" data-measure="full">
        {#each items as item (item.id)}
          <StatusChip {item} inert />
        {/each}
      </div>
      <div class="shpd-statusbar__measure-row" data-measure="icon">
        <StatusChip item={items[0]} iconOnly inert />
      </div>
      <span class="shpd-statusbar__more" data-measure="more">+{items.length}</span>
    </div>
  </footer>
{/if}

<div class="shpd-statusbar__live" role="status" data-testid="status-live">
  {#key announcement.seq}
    {#if announcement.items.length > 0}
      <span>{t('statusBar.announce', { labels: announcement.items.map((item) => item.label).join(', ') })}</span>
    {/if}
  {/key}
</div>

<style>
  /* Výška z layout tokenu; spodní odsazení pro WebView na iPadu je uvnitř
     výšky řádku (border-box), takže stejný výraz dává i posun fixních
     vrstev nad řádek (`--shpd-statusbar-offset` v AppShell). Podklad a linka
     z tokenů ploch a rámečků — rodina `--shpd-color-alert-*` patří jen
     hlášce `Notice`. */
  .shpd-statusbar {
    position: relative;
    flex: none;
    box-sizing: border-box;
    height: calc(var(--shpd-statusbar-height) + env(safe-area-inset-bottom));
    padding-bottom: env(safe-area-inset-bottom);
    overflow: hidden;
    background: var(--shpd-color-bg);
    border-top: 1px solid var(--shpd-color-border);
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-meta);
  }

  .shpd-statusbar__row {
    display: flex;
    align-items: stretch;
    gap: var(--shpd-space-sm);
    box-sizing: border-box;
    height: 100%;
    padding: 0 var(--shpd-space-sm);
  }

  /* Zóny mají šířku svého obsahu — rozložení počítá s celou šířkou řádku,
     ne s třetinami. Volné místo rozdělují okraje `auto`: úlohy stojí
     uprostřed mezi levou a pravou zónou, zařízení u pravého okraje. */
  .shpd-statusbar__zone {
    display: flex;
    align-items: stretch;
    flex: none;
    gap: var(--shpd-space-sm);
  }

  .shpd-statusbar__zone--center {
    margin: 0 auto;
  }

  .shpd-statusbar__zone--right {
    margin-left: auto;
  }

  .shpd-statusbar__zone--center + .shpd-statusbar__zone--right {
    margin-left: 0;
  }

  .shpd-statusbar__more {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: none;
    box-sizing: border-box;
    min-width: 2rem;
    height: 100%;
    padding: 0 var(--shpd-space-xs);
    color: var(--shpd-color-text-secondary);
    background: transparent;
    border: 0;
    border-radius: var(--shpd-radius-sm);
    font: inherit;
    font-size: var(--shpd-font-size-meta);
    cursor: pointer;
  }

  .shpd-statusbar__more:hover,
  .shpd-statusbar__more[aria-expanded='true'] {
    background-color: var(--shpd-color-bg-hover);
  }

  .shpd-statusbar__more:focus-visible {
    outline: 2px solid var(--shpd-color-border-focus);
    outline-offset: -2px;
  }

  .shpd-statusbar__measure {
    position: absolute;
    top: 0;
    left: 0;
    display: flex;
    gap: var(--shpd-space-sm);
    height: var(--shpd-statusbar-height);
    visibility: hidden;
    pointer-events: none;
  }

  .shpd-statusbar__measure-row {
    display: flex;
    gap: var(--shpd-space-sm);
  }

  /* Jen pro čtečku: mimo tok, bez rozměru, text zůstává čitelný. */
  .shpd-statusbar__live {
    position: absolute;
    width: 0.0625rem;
    height: 0.0625rem;
    margin: -0.0625rem;
    padding: 0;
    overflow: hidden;
    clip-path: inset(50%);
    white-space: nowrap;
    border: 0;
  }
</style>
