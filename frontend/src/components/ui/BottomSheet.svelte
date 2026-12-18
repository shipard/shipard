<script>
  /**
   * Panel zdola (#213 D199, U11) — obsah přes celou šířku displeje, který
   * vyjede od spodního okraje: filtry vieweru na telefonu. Nejvýš 85 %
   * výšky, úchyt nahoře, ztmavené pozadí; delší obsah se posouvá uvnitř.
   *
   * Vrstva jako `Modal` — nedočasná: Esc (zásobník vrstev) a klepnutí na
   * pozadí panel zavřou. Po dobu otevření se stránka pod ním neposouvá
   * a po zavření se fokus vrátí na prvek, ze kterého se panel otevřel.
   *
   * Props:
   *   open      boolean
   *   title     název panelu — hlavička a `aria-label`
   *   onClose   () => void
   *   children  obsah (posouvá se)
   *   footer    volitelný pruh dole, který se neposouvá (tlačítko „Hotovo“)
   *   testid    volitelný `data-testid` panelu
   */
  import { openLayer, hasLayer } from '../../utils/layerStack.js';

  let {
    open = false,
    title = '',
    onClose,
    children,
    footer = undefined,
    testid = undefined,
  } = $props();

  let panelEl = $state(null);

  // Zápis do zásobníku vrstev, zámek posunu stránky a návrat fokusu.
  $effect(() => {
    if (!open) return;
    const opener = document.activeElement;
    const layer = openLayer({ kind: 'modal', transient: false, onEscape: () => onClose?.() });
    document.body.style.overflow = 'hidden';
    return () => {
      layer.remove();
      // Posun stránky vrátit, jen když už není otevřený žádný modal.
      if (!hasLayer('modal')) document.body.style.overflow = '';
      if (opener instanceof HTMLElement && opener.isConnected) opener.focus();
    };
  });

  // Fokus do panelu — čtečka i klávesnice začnou v něm, ne pod ním.
  $effect(() => {
    if (open && panelEl) panelEl.focus();
  });

  function handleBackdropClick(e) {
    if (e.target === e.currentTarget) onClose?.();
  }
</script>

{#if open}
  <!-- svelte-ignore a11y_click_events_have_key_events a11y_no_static_element_interactions -->
  <div class="shpd-sheet" onclick={handleBackdropClick}>
    <div
      class="shpd-sheet__panel"
      role="dialog"
      aria-modal="true"
      aria-label={title}
      tabindex="-1"
      data-testid={testid}
      bind:this={panelEl}
    >
      <div class="shpd-sheet__handle" aria-hidden="true"></div>
      {#if title}
        <div class="shpd-sheet__title">{title}</div>
      {/if}
      <div class="shpd-sheet__body">
        {@render children?.()}
      </div>
      {#if footer}
        <div class="shpd-sheet__footer">
          {@render footer()}
        </div>
      {/if}
    </div>
  </div>
{/if}

<style>
  .shpd-sheet {
    position: fixed;
    inset: 0;
    z-index: 1000;
    display: flex;
    align-items: flex-end;
    background: var(--shpd-color-overlay);
    animation: shpd-sheet-fade-in 0.15s ease;
  }

  @keyframes shpd-sheet-fade-in {
    from { opacity: 0; }
    to   { opacity: 1; }
  }

  .shpd-sheet__panel {
    display: flex;
    flex-direction: column;
    width: 100%;
    max-height: 85dvh;
    box-sizing: border-box;
    background: var(--shpd-color-bg);
    border-radius: var(--shpd-radius-lg) var(--shpd-radius-lg) 0 0;
    box-shadow: var(--shpd-shadow-lg, 0 4px 12px rgba(0, 0, 0, 0.15));
    outline: none;
    /* Spodní okraj displeje s gestovou lištou. */
    padding-bottom: env(safe-area-inset-bottom, 0);
    animation: shpd-sheet-slide-in 0.18s ease;
  }

  @keyframes shpd-sheet-slide-in {
    from { transform: translateY(1.5rem); }
    to   { transform: translateY(0); }
  }

  @media (prefers-reduced-motion: reduce) {
    .shpd-sheet,
    .shpd-sheet__panel {
      animation: none;
    }
  }

  /* Úchyt — znak panelu zdola. */
  .shpd-sheet__handle {
    align-self: center;
    width: 2.5rem;
    height: 0.25rem;
    margin: var(--shpd-space-sm) 0 var(--shpd-space-xs);
    border-radius: var(--shpd-radius-full);
    background-color: var(--shpd-color-border-control);
    flex-shrink: 0;
  }

  .shpd-sheet__title {
    padding: var(--shpd-space-xs) var(--shpd-space-lg) var(--shpd-space-sm);
    font-size: var(--shpd-font-size-lg);
    font-weight: 600;
    color: var(--shpd-color-text);
    flex-shrink: 0;
  }

  .shpd-sheet__body {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    overscroll-behavior: contain;
    padding: var(--shpd-space-sm) var(--shpd-space-lg) var(--shpd-space-lg);
  }

  .shpd-sheet__footer {
    display: flex;
    justify-content: flex-end;
    gap: var(--shpd-space-sm);
    padding: var(--shpd-space-sm) var(--shpd-space-lg) var(--shpd-space-md);
    border-top: 1px solid var(--shpd-color-border);
    flex-shrink: 0;
  }
</style>
