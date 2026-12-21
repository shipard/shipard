<script>
  /**
   * Táhlo nastavitelného panelu (#212 D185, D186, U5–U7) — svislá hrana
   * mezi panelem vlevo a jeho sousedem. Kreslí a obsluhuje jen táhlo:
   * šířku drží, měří a ukládá rodič (seznam vieweru, sidebar).
   * Pravidla: docs/design-system.md §8 Nastavitelné panely.
   *
   * Všechny šířky jsou v rem jako čísla. Rodič dostává:
   *  - `onInput(width)` — živě při tažení, nejvýš jednou za snímek;
   *  - `onCommit(width | null)` — volba uživatele: puštění táhla po změně
   *    šířky, klávesa; `null` = výchozí šířka (dvojklik);
   *  - `onCancel()` — tažení skončilo bez volby (Esc — tažení je po svou
   *    dobu vrstva zásobníku `utils/layerStack.js` —, klik bez pohybu,
   *    přerušené tažení): rodič zahodí živou šířku a nic neukládá.
   *
   * Skrytí tažením (#218 U5) je nepovinné — bez `collapseBelow` se táhlo
   * chová jako u seznamu vieweru. S ním:
   *  - ukazatel klesne pod `collapseBelow` → `onCollapse(true)`: rodič panel
   *    živě schová;
   *  - ukazatel se vrátí nad práh → `onInput(width)` (i když se šířka
   *    nezměnila): rodič panel zase ukáže;
   *  - puštění pod prahem → `onCollapse(false)`: volba uživatele „skrýt“,
   *    šířka se nemění a `onCommit` se nevolá;
   *  - Esc a přerušené tažení → `onCancel()` jako vždy.
   * Mezi prahem a minimem zůstává panel na minimu.
   *
   * Barvu zvýraznění hrany dává CSS proměnná `--shpd-panel-resizer-color`
   * (bez ní `--shpd-color-primary`) — na tmavém panelu ji rodič přepíše
   * (#218 D223).
   *
   * V rodiči je táhlo samostatný prvek MEZI panely (nulová šířka ve
   * flexu) — uvnitř panelu s `overflow: hidden` by se plocha táhla ořízla.
   */
  import { dragCollapsed, dragPanelWidth, keyPanelWidth, roundRem } from '../../utils/panelWidth.js';
  import { openLayer } from '../../utils/layerStack.js';

  let {
    /** Kreslená šířka panelu. */
    width,
    /** Nejmenší a největší šířka, kterou jde teď nastavit. */
    min,
    max,
    /** `aria-label` táhla. */
    label,
    /** Nápověda (`title`). */
    title = null,
    /** `id` panelu, jehož šířku táhlo mění (`aria-controls`). */
    controls = null,
    onInput = null,
    onCommit = null,
    onCancel = null,
    /** Práh skrytí tažením v rem; `null` = táhlo panel neskrývá. */
    collapseBelow = null,
    /** `(live: boolean)` — viz komentář nahoře. */
    onCollapse = null,
  } = $props();

  // Třída na <html> po dobu tažení (styles/base.css): vložené dokumenty
  // (PDF v detailu) nechytají ukazatel, text se neoznačuje a kurzor je
  // všude `col-resize`. S dočasnými vrstvami nesouvisí.
  const RESIZING_CLASS = 'shpd-panel-resizing';

  let el = $state(null);
  let dragging = $state(false);

  // Stav tažení — obyčejný objekt, nic se z něj nekreslí:
  // { pointerId, startX, startWidth, rootFontSize, width, collapsed,
  //   pendingX, frame, layer }
  let drag = null;

  function handlePointerDown(event) {
    if (drag !== null) return;
    if (event.pointerType === 'mouse' && event.button !== 0) return;

    const rootFontSize = parseFloat(getComputedStyle(document.documentElement).fontSize);
    drag = {
      pointerId: event.pointerId,
      startX: event.clientX,
      startWidth: width,
      rootFontSize,
      width,
      collapsed: false,
      pendingX: event.clientX,
      frame: null,
      // Tažení je po svou dobu vrstva zásobníku (#160 D121): Esc ho zruší
      // a nezavře nic pod ním. Nedočasná — sama žádnou vrstvu nezavírá.
      layer: openLayer({ kind: 'drag', transient: false, onEscape: () => finishDrag(false) }),
    };
    dragging = true;
    try {
      el.setPointerCapture(event.pointerId);
    } catch {
      // ukazatel už neexistuje — tažení doběhne přes pointerup / cancel
    }
    document.documentElement.classList.add(RESIZING_CLASS);
  }

  function handlePointerMove(event) {
    if (drag === null || event.pointerId !== drag.pointerId) return;
    drag.pendingX = event.clientX;
    if (drag.frame === null) {
      drag.frame = requestAnimationFrame(applyMove);
    }
  }

  function applyMove() {
    if (drag === null) return;
    drag.frame = null;
    const delta = drag.pendingX - drag.startX;
    const next = dragPanelWidth(drag.startWidth, delta, drag.rootFontSize, { min, max });
    const collapsed = dragCollapsed(drag.startWidth, delta, drag.rootFontSize, collapseBelow);
    if (collapsed !== drag.collapsed) {
      // Přechod přes práh skrytí: dolů rodič panel schová, nahoru ho ukáže
      // v šířce podle ukazatele — i kdyby se šířka nezměnila.
      drag.collapsed = collapsed;
      drag.width = next;
      if (collapsed) {
        onCollapse?.(true);
      } else {
        onInput?.(next);
      }
      return;
    }
    if (!collapsed && next !== drag.width) {
      drag.width = next;
      onInput?.(next);
    }
  }

  function handlePointerUp(event) {
    if (drag === null || event.pointerId !== drag.pointerId) return;
    drag.pendingX = event.clientX;
    finishDrag(true);
  }

  function handlePointerLost(event) {
    // `lostpointercapture` přijde i po řádném puštění — to už tažení neběží.
    if (drag === null || event.pointerId !== drag.pointerId) return;
    finishDrag(false);
  }

  /**
   * Konec tažení. `commit` = řádné puštění: poslední poloha ukazatele se
   * ještě započítá a šířka jiná než na začátku je volba uživatele; puštění
   * pod prahem skrytí je volba „skrýt“ a šířku nemění. Jinak (Esc,
   * přerušení, klik bez pohybu) se nic neukládá.
   */
  function finishDrag(commit) {
    const state = drag;
    if (state === null) return;
    if (state.frame !== null) {
      cancelAnimationFrame(state.frame);
      state.frame = null;
    }
    if (commit) {
      applyMove();
    }
    drag = null;
    dragging = false;
    cleanupDrag(state);

    if (commit && state.collapsed) {
      onCollapse?.(false);
      return;
    }
    const finalWidth = roundRem(state.width);
    if (commit && finalWidth !== roundRem(state.startWidth)) {
      onCommit?.(finalWidth);
    } else {
      onCancel?.();
    }
  }

  function cleanupDrag(state) {
    state.layer.remove();
    document.documentElement.classList.remove(RESIZING_CLASS);
    try {
      if (el?.hasPointerCapture?.(state.pointerId)) {
        el.releasePointerCapture(state.pointerId);
      }
    } catch {
      // ukazatel už neexistuje
    }
  }

  function handleDoubleClick() {
    onCommit?.(null);
  }

  function handleKeyDown(event) {
    if (drag !== null || event.altKey || event.ctrlKey || event.metaKey) return;
    const next = keyPanelWidth(width, event.key, event.shiftKey, { min, max });
    if (next === null) return;
    event.preventDefault();
    const rounded = roundRem(next);
    if (rounded !== roundRem(width)) {
      onCommit?.(rounded);
    }
  }

  // Táhlo zmizí během tažení (viewer se zúžil, jiná obrazovka): uklidit
  // třídu na <html> i vrstvu, rodiči už se nic nehlásí.
  $effect(() => () => {
    if (drag === null) return;
    const state = drag;
    drag = null;
    if (state.frame !== null) cancelAnimationFrame(state.frame);
    cleanupDrag(state);
  });
</script>

<div class="shpd-panel-resizer">
  <!-- Fokusovatelný separator s hodnotou je ovládací prvek (WAI-ARIA
       window splitter), ne statický oddělovač. -->
  <!-- svelte-ignore a11y_no_noninteractive_tabindex, a11y_no_noninteractive_element_interactions -->
  <div
    class="shpd-panel-resizer__handle"
    class:shpd-panel-resizer__handle--dragging={dragging}
    role="separator"
    aria-orientation="vertical"
    aria-label={label}
    aria-controls={controls}
    aria-valuenow={Math.round(width)}
    aria-valuemin={Math.round(min)}
    aria-valuemax={Math.round(max)}
    tabindex="0"
    {title}
    data-testid="panel-resizer"
    bind:this={el}
    onpointerdown={handlePointerDown}
    onpointermove={handlePointerMove}
    onpointerup={handlePointerUp}
    onpointercancel={handlePointerLost}
    onlostpointercapture={handlePointerLost}
    ondblclick={handleDoubleClick}
    onkeydown={handleKeyDown}
  ></div>
</div>

<style>
  /* Nulová šířka ve flexu rodiče — táhlo rozvržení panelů nemění. */
  .shpd-panel-resizer {
    position: relative;
    flex: 0 0 0;
    width: 0;
    align-self: stretch;
    z-index: 2;
  }

  /* Neviditelná plocha vycentrovaná na hraně panelu (jeho 1px čáře). */
  .shpd-panel-resizer__handle {
    position: absolute;
    top: 0;
    bottom: 0;
    left: calc(-1 * var(--shpd-space-xs));
    width: var(--shpd-space-sm);
    cursor: col-resize;
    /* Bez toho tablet místo tažení posouvá stránku. */
    touch-action: none;
  }

  /* Zvýraznění hrany: 2px čára přes 1px čáru panelu. Kreslí ji okraj
     pseudoprvku, ať se šířka čáry nepočítá mezi rozměry. */
  .shpd-panel-resizer__handle::after {
    content: '';
    position: absolute;
    top: 0;
    bottom: 0;
    left: calc(50% - 1px);
    border-left: 2px solid transparent;
    pointer-events: none;
  }

  .shpd-panel-resizer__handle:hover::after,
  .shpd-panel-resizer__handle:focus-visible::after,
  .shpd-panel-resizer__handle--dragging::after {
    border-left-color: var(--shpd-panel-resizer-color, var(--shpd-color-primary));
  }

  /* Obrys dovnitř — tělo vieweru má `overflow: hidden` a obrys vně plochy
     by nahoře a dole ořízlo. */
  .shpd-panel-resizer__handle:focus-visible {
    outline: 2px solid var(--shpd-color-border-focus);
    outline-offset: -2px;
  }
</style>
