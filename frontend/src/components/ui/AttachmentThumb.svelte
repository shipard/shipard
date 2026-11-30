<script>
  /**
   * Náhled přílohy — `<img>` z object URL.
   *
   * Náhled se stahuje přes `fetch` s hlavičkou Authorization
   * (`utils/attachmentObjects.js`), ne adresou v `src`. Načítá se, až když
   * je prvek poblíž viditelné části stránky; během načítání ukazuje
   * točítko, při chybě ikonu typu souboru.
   *
   * Vyplní svého rodiče: `fit="cover"` ořízne náhled do jeho rozměrů,
   * `fit="contain"` zachová poměr stran a výšku určí obrázek.
   */
  import Icon from './Icon.svelte';
  import { iconFile, iconSpinner } from '../../icons.js';
  import { loadThumbnail, peekThumbnail } from '../../utils/attachmentObjects.js';

  let {
    id,
    width = 200,
    alt = '',
    fit = 'cover',
    // Ikona místo náhledu, který se nepodařilo načíst.
    icon = iconFile,
    // `false` = načíst hned (plovoucí náhled, který se právě otevřel).
    lazy = true,
  } = $props();

  let el = $state(null);
  let near = $state(false);
  let url = $state(null);
  let failed = $state(false);

  $effect(() => {
    if (!lazy || typeof IntersectionObserver === 'undefined') {
      near = true;
      return;
    }
    if (near || !el) return;
    const observer = new IntersectionObserver(
      (entries) => {
        if (entries.some((entry) => entry.isIntersecting)) {
          near = true;
          observer.disconnect();
        }
      },
      { rootMargin: '200px' },
    );
    observer.observe(el);
    return () => observer.disconnect();
  });

  $effect(() => {
    const thumbId = id;
    const thumbWidth = width;
    if (!near) return;

    let current = true;
    failed = false;
    // Lokální proměnná: efekt nesmí `url` číst, jinak by ho vlastní zápis
    // spustil znovu.
    const cached = peekThumbnail(thumbId, thumbWidth);
    url = cached;
    if (cached === null) {
      loadThumbnail(thumbId, thumbWidth).then((loaded) => {
        if (!current) return;
        url = loaded;
        failed = loaded === null;
      });
    }
    return () => {
      current = false;
    };
  });
</script>

<span
  class="shpd-att-thumb"
  class:shpd-att-thumb--contain={fit === 'contain'}
  bind:this={el}
>
  {#if url !== null && !failed}
    <img src={url} {alt} onerror={() => (failed = true)} />
  {:else if failed}
    <span class="shpd-att-thumb__state"><Icon {icon} size="xl" /></span>
  {:else}
    <span class="shpd-att-thumb__state"><Icon icon={iconSpinner} spin /></span>
  {/if}
</span>

<style>
  .shpd-att-thumb {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 100%;
    height: 100%;
    min-height: 0;
    overflow: hidden;
  }

  .shpd-att-thumb img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: cover;
  }

  .shpd-att-thumb--contain {
    height: auto;
  }

  .shpd-att-thumb--contain img {
    height: auto;
    min-height: 0;
    object-fit: contain;
  }

  .shpd-att-thumb__state {
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--shpd-color-text-secondary);
  }

  /* Bez obrázku nemá `contain` výšku z čeho vzít. */
  .shpd-att-thumb--contain .shpd-att-thumb__state {
    min-height: 6rem;
  }
</style>
