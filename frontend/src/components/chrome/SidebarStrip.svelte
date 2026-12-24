<script>
  /**
   * Proužek skrytého sidebaru (#218 D216, D217, D219, U2, U5) — úzký pás
   * v barvě sidebaru u levého okraje. Kreslí a obsluhuje jen sebe; stav
   * sidebaru, časovače vysunutí a ukládání drží rodič (SidebarShell).
   * Pravidla: docs/design-system.md §8 Sidebar.
   *
   * Rodič dostává:
   *  - `onHoverStart()` / `onHoverEnd()` — ukazatel typu myš nebo pero je
   *    nad proužkem / odjel. Dotyk nehlásí (`pointerenter` přijde
   *    i z dotyku a klepnutí by sidebar vysunulo místo připnutí);
   *  - `onPress()` — stisk na proužku: ruší čekající vysunutí;
   *  - `onPin()` — klik, klepnutí nebo klávesa: sidebar rovnou připnout;
   *  - `onDragInput({ shown, width })` — tažení z proužku, živě nejvýš
   *    jednou za snímek (`stripDragState()`); šířka v rem;
   *  - `onDragCommit(width)` — puštění s ukázaným sidebarem: připnout
   *    v té šířce;
   *  - `onDragCancel()` — tažení skončilo bez volby (Esc, přerušení,
   *    návrat ukazatele zpět k proužku).
   *
   * Proužek drží ukazatel (`setPointerCapture`), a proto ho rodič po dobu
   * tažení nesmí odpojit: s ukázaným sidebarem mu dá `covered` — proužek
   * jde mimo tok a není vidět, ale v DOM zůstává.
   */
  import { stripDragState } from '../../utils/sidebarPanel.js';
  import { openLayer } from '../../utils/layerStack.js';

  let {
    /** `aria-label` a nápověda (`title`). */
    label,
    /** Nejmenší a největší šířka sidebaru, kterou jde teď nastavit (rem). */
    min,
    max,
    /** Sidebar je při tažení ukázaný přes proužek. */
    covered = false,
    /** Prvek proužku pro rodiče (klik mimo překryv, fokus po skrytí). */
    el = $bindable(null),
    onHoverStart = null,
    onHoverEnd = null,
    onPress = null,
    onPin = null,
    onDragInput = null,
    onDragCommit = null,
    onDragCancel = null,
  } = $props();

  // Sdílená třída s táhlem panelu (styles/base.css): kurzor, zákaz
  // označování textu a klepnutí do vložených dokumentů po dobu tažení.
  const RESIZING_CLASS = 'shpd-panel-resizing';

  // Stisk na proužku — obyčejný objekt, nic se z něj nekreslí:
  // { pointerId, startX, left, rootFontSize, dragging, shown, width,
  //   pendingX, frame, layer }
  let press = null;
  // Klik, který prohlížeč pošle po puštění tažení, sidebar nepřipíná.
  let suppressClick = false;

  function hovers(event) {
    return event.pointerType === 'mouse' || event.pointerType === 'pen';
  }

  function handlePointerEnter(event) {
    if (hovers(event)) onHoverStart?.();
  }

  function handlePointerLeave(event) {
    if (hovers(event)) onHoverEnd?.();
  }

  function handlePointerDown(event) {
    if (press !== null) return;
    if (event.pointerType === 'mouse' && event.button !== 0) return;
    onPress?.();
    press = {
      pointerId: event.pointerId,
      startX: event.clientX,
      left: el.getBoundingClientRect().left,
      rootFontSize: parseFloat(getComputedStyle(document.documentElement).fontSize),
      dragging: false,
      shown: false,
      width: min,
      pendingX: event.clientX,
      frame: null,
      layer: null,
    };
    try {
      el.setPointerCapture(event.pointerId);
    } catch {
      // ukazatel už neexistuje — stisk doběhne přes pointerup / cancel
    }
  }

  function handlePointerMove(event) {
    if (press === null || event.pointerId !== press.pointerId) return;
    press.pendingX = event.clientX;
    if (press.frame === null) {
      press.frame = requestAnimationFrame(applyMove);
    }
  }

  function applyMove() {
    if (press === null) return;
    press.frame = null;
    const state = stripDragState(
      press.pendingX - press.startX,
      press.pendingX - press.left,
      press.rootFontSize,
      { min, max },
    );
    if (!press.dragging) {
      // Do prahu jde o klik, ne o tažení.
      if (!state.shown) return;
      press.dragging = true;
      // Tažení je po svou dobu vrstva zásobníku (#160 D121): Esc ho zruší.
      press.layer = openLayer({ kind: 'drag', transient: false, onEscape: () => finishPress(false) });
      document.documentElement.classList.add(RESIZING_CLASS);
    }
    if (state.shown !== press.shown || state.width !== press.width) {
      press.shown = state.shown;
      press.width = state.width;
      onDragInput?.(state);
    }
  }

  function handlePointerUp(event) {
    if (press === null || event.pointerId !== press.pointerId) return;
    press.pendingX = event.clientX;
    finishPress(true);
  }

  function handlePointerLost(event) {
    // `lostpointercapture` přijde i po řádném puštění — to už stisk neběží.
    if (press === null || event.pointerId !== press.pointerId) return;
    finishPress(false);
  }

  /**
   * Konec stisku. Bez tažení se nic nehlásí — připnutí obstará `click`.
   * Po tažení: řádné puštění s ukázaným sidebarem je volba šířky, jinak
   * (Esc, přerušení, ukazatel zpět u proužku) se nic nemění.
   */
  function finishPress(commit) {
    const state = press;
    if (state === null) return;
    if (state.frame !== null) {
      cancelAnimationFrame(state.frame);
      state.frame = null;
    }
    if (commit) {
      applyMove();
    }
    press = null;
    cleanupPress(state);
    if (!state.dragging) return;

    // Klik po tažení přijde ještě v téže úloze; příznak ho pohltí a hned
    // zase zmizí, aby nespolkl další skutečný klik.
    suppressClick = true;
    setTimeout(() => { suppressClick = false; }, 0);
    if (commit && state.shown) {
      onDragCommit?.(state.width);
    } else {
      onDragCancel?.();
    }
  }

  function cleanupPress(state) {
    state.layer?.remove();
    if (state.dragging) {
      document.documentElement.classList.remove(RESIZING_CLASS);
    }
    try {
      if (el?.hasPointerCapture?.(state.pointerId)) {
        el.releasePointerCapture(state.pointerId);
      }
    } catch {
      // ukazatel už neexistuje
    }
  }

  function handleClick() {
    if (suppressClick) {
      suppressClick = false;
      return;
    }
    onPin?.();
  }

  // Proužek zmizí během stisku (telefon, jiný shell): uklidit třídu na
  // <html> i vrstvu, rodiči už se nic nehlásí.
  $effect(() => () => {
    if (press === null) return;
    const state = press;
    press = null;
    if (state.frame !== null) cancelAnimationFrame(state.frame);
    cleanupPress(state);
  });
</script>

<button
  type="button"
  class="shpd-sidebar-strip"
  class:shpd-sidebar-strip--covered={covered}
  data-testid="sidebar-strip"
  aria-label={label}
  title={label}
  bind:this={el}
  onpointerenter={handlePointerEnter}
  onpointerleave={handlePointerLeave}
  onpointerdown={handlePointerDown}
  onpointermove={handlePointerMove}
  onpointerup={handlePointerUp}
  onpointercancel={handlePointerLost}
  onlostpointercapture={handlePointerLost}
  onclick={handleClick}
></button>

<style>
  /* Bez ikony a bez odezvy na najetí — odezvou je vysunutí sidebaru. */
  .shpd-sidebar-strip {
    flex: 0 0 var(--shpd-sidebar-strip-width);
    width: var(--shpd-sidebar-strip-width);
    align-self: stretch;
    padding: 0;
    border: none;
    /* Hrana vůči obsahu jako u sidebaru (#221 D225) — jen tmavý vzhled. */
    border-right: 1px solid var(--shpd-color-sidebar-edge);
    border-radius: 0;
    /* Stejné proměnné jako sidebar — vlastní vzhled barví i proužek. */
    background: var(--shpd-sidebar-bg-image, var(--shpd-color-bg-sidebar));
    cursor: pointer;
    /* Bez toho tablet při tažení z proužku posouvá stránku. */
    touch-action: none;
  }

  /* Obrys dovnitř — shell má `overflow: hidden` a obrys vně by ořízl. */
  .shpd-sidebar-strip:focus-visible {
    outline: 2px solid var(--shpd-color-border-focus);
    outline-offset: -2px;
  }

  /* Při tažení z proužku je sidebar ukázaný přes něj: proužek drží
     ukazatel, takže zůstává v DOM, jen mimo tok a neviditelný. */
  .shpd-sidebar-strip--covered {
    position: absolute;
    top: 0;
    bottom: 0;
    left: 0;
    opacity: 0;
  }
</style>
