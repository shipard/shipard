<script lang="ts">
  import { type Snippet } from 'svelte';
  import { t } from '../../i18n/index.js';
  import { openLayer, hasLayer, type LayerHandle } from '../../utils/layerStack.js';

  interface Props {
    title: string;
    open: boolean;
    onClose: () => void;
    children: Snippet;
    /** Optional second header line, rendered below the title in a smaller,
     *  lighter style. Useful for record identifiers (e.g. „IČO 68253848 ·
     *  Kód osoby TEST-0098"). When provided, `headerExtra` (typicky badge)
     *  se posune na začátek subtitle řádku — tvoří „kontext záznamu" cluster
     *  (stav + identifikace). Bez subtitle zůstává headerExtra vedle titulky. */
    subtitle?: Snippet;
    /** Optional content rendered in the header between title and close button.
     *  Useful for badges or other status indicators. Pozice závisí na `subtitle`:
     *  bez subtitle vpravo od titulky, se subtitle inline před subtitle textem. */
    headerExtra?: Snippet;
    /** Optional icon block rendered on the far left of the header. Snippet má
     *  zodpovědnost vrendrovat ikonu (typicky `<Icon icon={...} />`); Modal jen
     *  poskytuje wrapper s pevnou velikostí a vertikálním vystředěním na celou
     *  výšku hlavičky. */
    iconSlot?: Snippet;
    /** Optional right-aligned summary block (např. shrnutí cen u dokladů).
     *  Snippet musí emitovat páry sourozenců `<label-element><value-element>`
     *  — Modal je rozloží do 2-sloupcového gridu (label vpravo zarovnán,
     *  value tučně). Renderuje se mezi `headerExtra` a `×`. */
    summary?: Snippet;
    /** Optional content rendered in a footer strip below the body.
     *  Useful for action buttons (Save, Cancel, etc.). */
    footer?: Snippet;
    /** Modal width in rem (#133 D46), e.g. '45rem' or '75rem'. Default '40rem'.
     *  Special keyword `'full'` expands to 95vw × 95vh (no `height` needed). */
    width?: string;
    /** Modal height. If set, the card uses this fixed height (capped at 90vh).
     *  If not set, the card sizes to its content (max 90vh). Ignored when
     *  `width === 'full'` (which forces 95vh). */
    height?: string;
    /** Volitelný `data-testid` na kartě modalu (video-runner, smoke E2E). */
    testid?: string;
    /** Vyjme kartu z depth-shrinku vnořených modalů. Pro malé dialogy
     *  (ConfirmDialog, 480 px), které by po zmenšení o 60 px na každou
     *  hloubku přestaly být použitelné; rodič pod nimi vyčnívá i tak. */
    fixedSize?: boolean;
    /** Tělo bez odsazení — obsah sahá až k okrajům karty. Pro dialogy
     *  s vlastním rozvržením na celou plochu (formulář, detail záznamu,
     *  review, průvodce), které si odsazení řeší po sekcích. Výchozí
     *  (false) = tělo má padding `--shpd-space-lg`, vodorovně lícuje
     *  s hlavičkou a patičkou; obsah malých dialogů si ho nenese sám. */
    flush?: boolean;
    /** Navigační ovládání v hlavičce (šipky Předchozí/Další sub-záznamu,
     *  FormDialog `navigation`), renderované mezi `summary` a `×`. Na mobilu
     *  zůstává viditelné — na rozdíl od summary. */
    headerNav?: Snippet;
    /** Volitelný handler kláves. Modal ho volá jen když je tato karta
     *  naposledy otevřená vrstva (stejné pravidlo jako Esc), takže vnořený
     *  dialog neposílá klávesy rodiči a klávesy nedostane ani modal, nad
     *  kterým je otevřená bublina nebo nabídka pole. Esc obsluha neřeší —
     *  zavírá ho zásobník vrstev. */
    onKeydown?: (e: KeyboardEvent) => void;
    /** Pravý sloupec přes celou výšku karty (#209 D172): karta je pak
     *  mřížka o dvou sloupcích — vlevo hlavička, tělo a patička jako bez
     *  něj, vpravo tento snippet. Hlavička pak nemá křížek: Modal ho předá
     *  snippetu jako argument (`side(closeButton)`), aby ho hostitel
     *  vykreslil v pravém horním rohu karty (lišta náhledu přílohy) a
     *  zavírání zůstalo tady. Hlavička, tělo a patička jsou v obou
     *  případech tytéž prvky — zapnutí a vypnutí sloupce obsah modalu
     *  nevytváří znovu (formulář by přišel o rozepsaná data). Bez `side`
     *  je karta beze změny. */
    side?: Snippet<[Snippet]>;
    /** `grid-template-columns` karty se `side`. Výchozí dva stejné sloupce. */
    sideColumns?: string;
    /** Strop výšky karty s `height` (výraz pro `calc()`, bez závorek).
     *  Výchozí `90vh`; hloubka vnořených modalů se odečítá jako u výšky. */
    maxHeight?: string;
    /** Šířka karty v px (`bind:cardWidth`) — hostitel podle ní rozhoduje
     *  o rozložení obsahu (formulář s náhledem přílohy, #209 U3). */
    cardWidth?: number;
  }

  let {
    title,
    open,
    onClose,
    children,
    subtitle,
    headerExtra,
    iconSlot,
    summary,
    footer,
    width = '40rem',
    height,
    testid,
    fixedSize = false,
    flush = false,
    headerNav,
    onKeydown,
    side,
    sideColumns = 'minmax(0, 1fr) minmax(0, 1fr)',
    maxHeight = '90vh',
    cardWidth = $bindable(),
  }: Props = $props();

  // Vrstva v zásobníku (utils/layerStack.js) po dobu otevření. Esc zavírá
  // zásobník — jen naposledy otevřenou vrstvu, jeden stisk = jedna vrstva
  // (#160 D121); modal vlastní posluchač Esc nemá.
  let layer: LayerHandle | null = null;

  // Ostatní klávesy dostane volající přes `onKeydown` (FormDialog: Alt+←/→
  // Předchozí/Další) — jen když je tento modal naposledy otevřená vrstva.
  function handleKeydown(e: KeyboardEvent) {
    if (!layer?.isTop()) return;
    onKeydown?.(e);
  }

  // Close when clicking the overlay but not the card
  function handleOverlayClick(e: MouseEvent) {
    if (e.target === e.currentTarget) onClose();
  }

  // Hloubka mezi otevřenými modaly (0 = nejnižší/rodičovský, 1+ = vnořený).
  // Používá se pro postupné zmenšení vnořených modalů, aby uživatel viděl
  // rodičovský modal vyčnívat ze všech stran a vizuálně chápal hierarchii.
  let depth = $state(0);

  // Zápis do zásobníku vrstev + body scroll lock při otevření; úklid při
  // zavření i zničení komponenty.
  $effect(() => {
    if (open) {
      const opened = openLayer({ kind: 'modal', transient: false, onEscape: () => onClose() });
      layer = opened;
      depth = opened.depth;
      document.body.style.overflow = 'hidden';
      return () => {
        opened.remove();
        if (layer === opened) layer = null;
        // Body scroll obnovíme jen pokud už není otevřený žádný další modal.
        if (!hasLayer('modal')) {
          document.body.style.overflow = '';
        }
      };
    }
  });

  // Side offset (px na každé straně) pro vnořený modal. 30px x depth → vnořený
  // je o 60px užší/nižší než rodič a vycentrovaný → rodič vykřukuje ze všech stran.
  // Inline max-width/max-height musí přepsat CSS pravidla (max-width: 100vw-2*lg,
  // max-height: 90vh), jinak by se na úzkém/nízkém viewportu obě hloubky capnuly na
  // stejnou hodnotu a depth-shrink by nebyl vidět.
  const cardStyle = $derived.by(() => {
    const off = fixedSize ? 0 : depth * 30;
    // Sloupce karty se `side` (#209 D172) — jen šablona sloupců, zbytek
    // mřížky je v CSS.
    const columns = side ? ` grid-template-columns: ${sideColumns};` : '';
    if (width === 'full') {
      return `width: calc(95vw - ${off * 2}px); max-width: calc(95vw - ${off * 2}px); height: calc(95vh - ${off * 2}px); max-height: calc(95vh - ${off * 2}px);${columns}`;
    }
    if (height) {
      return `width: calc(${width} - ${off * 2}px); max-width: calc(100vw - var(--shpd-space-lg) * 2 - ${off * 2}px); height: calc(${height} - ${off * 2}px); max-height: calc(${maxHeight} - ${off * 2}px);${columns}`;
    }
    return `width: calc(${width} - ${off * 2}px); max-width: calc(100vw - var(--shpd-space-lg) * 2 - ${off * 2}px);${columns}`;
  });
</script>

<svelte:window onkeydown={open && onKeydown ? handleKeydown : undefined} />

<!-- Křížek: v hlavičce, se `side` ho kreslí hostitel ve svém sloupci
     (dostane ho jako argument snippetu) — vždy pravý horní roh karty. -->
{#snippet closeButton()}
  <button class="shpd-modal__close" onclick={onClose} aria-label={t('common.close')}>×</button>
{/snippet}

{#if open}
  <!-- svelte-ignore a11y_click_events_have_key_events a11y_no_static_element_interactions -->
  <div class="shpd-modal" onclick={handleOverlayClick} role="dialog" aria-modal="true" aria-label={title} tabindex="-1">
    <div
      class="shpd-modal__card"
      class:shpd-modal__card--side={!!side}
      style={cardStyle}
      data-testid={testid}
      bind:clientWidth={cardWidth}
    >
      <div class="shpd-modal__header">
        {#if iconSlot}
          <div class="shpd-modal__header-icon">
            {@render iconSlot()}
          </div>
        {/if}
        <div class="shpd-modal__header-main">
          <span class="shpd-modal__title">{title}</span>
          {#if subtitle}
            <div class="shpd-modal__subtitle-row">
              {#if headerExtra}
                <span class="shpd-modal__header-extra shpd-modal__header-extra--inline">
                  {@render headerExtra()}
                </span>
              {/if}
              <span class="shpd-modal__subtitle">{@render subtitle()}</span>
            </div>
          {/if}
        </div>
        {#if !subtitle && headerExtra}
          <span class="shpd-modal__header-extra">
            {@render headerExtra()}
          </span>
        {/if}
        {#if summary}
          <div class="shpd-modal__header-summary">
            {@render summary()}
          </div>
        {/if}
        {#if headerNav}
          <div class="shpd-modal__header-nav">
            {@render headerNav()}
          </div>
        {/if}
        {#if !side}
          {@render closeButton()}
        {/if}
      </div>
      <div class="shpd-modal__body" class:shpd-modal__body--padded={!flush}>
        {@render children()}
      </div>
      {#if footer}
        <div class="shpd-modal__footer">
          {@render footer()}
        </div>
      {/if}
      {#if side}
        <div class="shpd-modal__side">
          {@render side(closeButton)}
        </div>
      {/if}
    </div>
  </div>
{/if}

<style>
  .shpd-modal {
    position: fixed;
    inset: 0;
    z-index: 1000;
    display: flex;
    align-items: center;
    justify-content: center;
    background: var(--shpd-color-overlay);
    animation: shpd-modal-fade-in 0.15s ease;
  }

  @keyframes shpd-modal-fade-in {
    from { opacity: 0; }
    to   { opacity: 1; }
  }

  .shpd-modal__card {
    position: relative;
    max-width: calc(100vw - var(--shpd-space-lg) * 2);
    max-height: 90vh;
    display: flex;
    flex-direction: column;
    background: var(--shpd-color-bg);
    border-radius: var(--shpd-radius-lg);
    box-shadow: var(--shpd-shadow-lg);
    /* Clip dětských elementů podle zaoblených rohů — jinak vlastní pozadí
       FormEditor / FormStateBar přetéká přes spodní zaoblení. */
    overflow: hidden;
    /* min-height needed for flex children to overflow correctly */
    min-height: 0;
  }

  /* Karta se sloupcem přes celou výšku (#209 D172): mřížka o dvou
     sloupcích (šablonu sloupců dává inline styl z `sideColumns`). Hlavička,
     tělo a patička zůstávají přímými dětmi karty v prvním sloupci — řádky
     `auto / zbytek / auto` dávají totéž co flex sloupec bez `side` — a
     `side` zabírá druhý sloupec přes všechny řádky. Selektory s `>`:
     vnořený modal je v DOM potomkem těla rodiče a nesmí je zdědit. */
  .shpd-modal__card--side {
    display: grid;
    grid-template-rows: auto minmax(0, 1fr) auto;
  }

  .shpd-modal__card--side > .shpd-modal__header {
    grid-column: 1;
    grid-row: 1;
    min-width: 0;
  }

  .shpd-modal__card--side > .shpd-modal__body {
    grid-column: 1;
    grid-row: 2;
    min-width: 0;
  }

  .shpd-modal__card--side > .shpd-modal__footer {
    grid-column: 1;
    grid-row: 3;
    min-width: 0;
  }

  /* Obsah sloupce (cizí komponenta) se roztáhne na celou buňku a výšku
     si rozdělí sám; `min-*: 0` — sloupec nesmí kartu roztáhnout. */
  .shpd-modal__side {
    grid-column: 2;
    grid-row: 1 / 4;
    display: grid;
    grid-template: minmax(0, 1fr) / minmax(0, 1fr);
    min-width: 0;
    min-height: 0;
  }

  .shpd-modal__header {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-md);
    padding: var(--shpd-space-sm) var(--shpd-space-lg);
    border-bottom: 1px solid var(--shpd-color-border);
    flex-shrink: 0;
  }

  .shpd-modal__header-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    width: 2.5rem;
    height: 2.5rem;
    font-size: 1.75em;
    color: var(--shpd-color-text-secondary);
  }

  .shpd-modal__header-main {
    flex: 1;
    /* min-width: 0 je nutné, aby ellipsis fungoval uvnitř flex containeru */
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 0.125rem;
  }

  .shpd-modal__title {
    font-size: var(--shpd-font-size-lg);
    font-weight: 600;
    color: var(--shpd-color-text);
    /* truncate long titles instead of pushing close button off-screen */
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .shpd-modal__subtitle-row {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-sm);
    min-width: 0;
  }

  .shpd-modal__subtitle {
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
    font-weight: 400;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    min-width: 0;
  }

  .shpd-modal__header-extra {
    display: inline-flex;
    align-items: center;
    flex-shrink: 0;
  }

  /* Když je headerExtra na subtitle řádku (forma s HeaderInfo), nemá flex-shrink:0
     bránit elipsování subtitle textu — badge má pevnou velikost přes vlastní obsah. */
  .shpd-modal__header-extra--inline {
    flex-shrink: 0;
  }

  .shpd-modal__header-summary {
    display: grid;
    grid-template-columns: max-content max-content;
    column-gap: var(--shpd-space-sm);
    row-gap: 0.125rem;
    align-items: baseline;
    flex-shrink: 0;
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  /* Kontrakt: snippet emituje páry <label><value>. Lichý sourozenec = label
     (vpravo zarovnaný, sekundární barva), sudý = value (tučný, primární barva).
     :global() je nutné — elementy v summary snippetu vlastní volající komponenta
     (FormDialog), ne Modal, takže Svelte CSS scoping by je jinak minul. */
  .shpd-modal__header-summary > :global(:nth-child(odd)) {
    text-align: right;
    white-space: nowrap;
  }

  .shpd-modal__header-summary > :global(:nth-child(even)) {
    text-align: right;
    font-weight: 600;
    color: var(--shpd-color-text);
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }

  /* Navigace v hlavičce (‹ 2 / 12 ›) — kompaktní cluster před křížkem. */
  .shpd-modal__header-nav {
    display: inline-flex;
    align-items: center;
    gap: var(--shpd-space-xs);
    flex-shrink: 0;
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }

  .shpd-modal__close {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 1.75rem;
    height: 1.75rem;
    padding: 0;
    background: none;
    border: none;
    border-radius: var(--shpd-radius-sm);
    font-size: var(--shpd-font-size-xl);
    line-height: 1;
    color: var(--shpd-color-text-secondary);
    cursor: pointer;
    transition: background-color 0.15s ease, color 0.15s ease;
    flex-shrink: 0;
  }

  .shpd-modal__close:hover {
    background-color: var(--shpd-color-bg-hover);
    color: var(--shpd-color-text);
  }

  .shpd-modal__body {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    display: flex;
    flex-direction: column;
  }

  /* Výchozí odsazení obsahu (bez `flush`). Okraj u hrany drží padding,
     proto krajní děti ztrácejí vnější margin — jinak by se k paddingu
     přičetl (výchozí margin <p>, margin-bottom posledního pole). */
  .shpd-modal__body--padded {
    padding: var(--shpd-space-lg);
  }

  .shpd-modal__body--padded > :global(:first-child) {
    margin-top: 0;
  }

  .shpd-modal__body--padded > :global(:last-child) {
    margin-bottom: 0;
  }

  .shpd-modal__footer {
    padding: var(--shpd-space-md) var(--shpd-space-lg);
    border-top: 1px solid var(--shpd-color-border);
    display: flex;
    justify-content: flex-end;
    gap: var(--shpd-space-sm);
    flex-shrink: 0;
  }

  /* ============================================================
   * Mobilní fullscreen
   * ------------------------------------------------------------
   * Na ≤ 48rem (breakpoint shellu, #133 D42) je každý modál fullscreen
   * (100vw × 100vh), bez
   * zaoblení a okrajů. Přebíjí inline cardStyle (width/height/
   * max-* počítané z depth a width prop) — proto !important.
   *
   * Tentýž breakpoint jako MOBILE_BREAKPOINT v layout.svelte.js —
   * shodu hlídá check-css-units.py (D47).
   *
   * Depth-shrink (odsazení vnořených modálů) se tím ruší: všechny
   * hloubky dostanou stejný fullscreen rozměr, vnořený modál
   * překryje rodiče. Stack/Esc/zavírání funguje beze změny.
   * ============================================================ */
  @media (max-width: 48rem) {
    .shpd-modal {
      /* Overlay okraje pryč — karta vyplní celou plochu. */
      align-items: stretch;
      justify-content: stretch;
    }

    .shpd-modal__card {
      width: 100vw !important;
      max-width: 100vw !important;
      /* 100dvh (dynamic viewport height) řeší ořez footeru pod adresní
         lištou mobilních prohlížečů; druhá deklarace přebije 100vh tam,
         kde prohlížeč dvh zná, staré ji ignorují a použijí 100vh. */
      height: 100vh !important;
      height: 100dvh !important;
      max-height: 100vh !important;
      max-height: 100dvh !important;
      border-radius: 0 !important;
    }

    /* Summary blok v hlavičce (shrnutí cen u dokladů) se na mobilu
       skrývá — redundantní s obsahem formuláře, hlavička musí zůstat
       kompaktní na úzké obrazovce. */
    .shpd-modal__header-summary {
      display: none;
    }

    /* Footer tlačítka roztáhnout na plnou šířku (lepší pro dotyk).
       Tlačítka emituje volající komponenta přes footer snippet (ne Modal),
       takže scoped CSS by je minul → :global(). Stejný vzor jako
       .shpd-modal__header-summary > :global(...) výše. */
    .shpd-modal__footer {
      justify-content: stretch;
    }

    .shpd-modal__footer > :global(*) {
      flex: 1;
    }

    /* Zavírací tlačítko (Zavřít / Zrušit, `<Button dismiss>`) patička na
       telefonu nenese — zavírá × v hlavičce a místo zůstává akcím (#155
       D116). Selektor přes potomky: tlačítko bývá i v obalu snippetu
       (náhled tisku). Pravidlo je jen tady; dialogy kvůli němu `isMobile`
       nečtou. */
    .shpd-modal__footer :global([data-modal-dismiss]) {
      display: none;
    }

    /* Zbylo-li v patičce jen zavírací tlačítko, zmizí celá (dialog po
       odeslání, po zaúčtování). */
    .shpd-modal__footer:not(:has(> :global(:not([data-modal-dismiss])))) {
      display: none;
    }
  }
</style>
