<script>
  /**
   * Původní soubor přílohy jako object URL pro `<iframe>` / `<img>`.
   *
   * Komponenta nic nekreslí sama — soubor stáhne přes `fetch` s hlavičkou
   * Authorization a object URL předá snippetu `children(url)`, který si
   * rodič nastyluje po svém. URL žije jen po dobu zobrazení: uvolní se při
   * změně přílohy i při zániku komponenty.
   *
   * Načítá se, až když je místo poblíž viditelné části stránky (velké
   * náhledy pod sebou by jinak stáhly všechny soubory najednou).
   */
  import Icon from './Icon.svelte';
  import { iconSpinner } from '../../icons.js';
  import { t } from '../../i18n/index.js';
  import { loadAttachmentUrl } from '../../utils/attachmentObjects.js';

  let {
    id,
    // `false` = načíst hned (panel, který je celý vidět).
    lazy = true,
    children,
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

  // Stažení se řídí HODNOTOU id, ne signálem propu (#209): `id` čte rodičův
  // výraz (`selected.id`) a efekt by se bez derivace spustil pokaždé, když
  // rodič dostane nový objekt téže přílohy (obnovený seznam příloh, nový
  // stav hostitele) — soubor by se stáhl znovu a `<iframe>` s PDF probliklo.
  // Derivace nad primitivem se při stejné hodnotě dál nešíří.
  const stableId = $derived(id);

  $effect(() => {
    const fileId = stableId;
    if (!near) return;

    let current = true;
    let loaded = null;
    url = null;
    failed = false;

    loadAttachmentUrl(fileId).then((objectUrl) => {
      if (!current) {
        // Mezitím jiná příloha nebo zavřeno — URL nikdo nezobrazí.
        if (objectUrl !== null) URL.revokeObjectURL(objectUrl);
        return;
      }
      loaded = objectUrl;
      url = objectUrl;
      failed = objectUrl === null;
    });

    return () => {
      current = false;
      if (loaded !== null) URL.revokeObjectURL(loaded);
    };
  });
</script>

{#if url !== null}
  {@render children(url)}
{:else}
  <div class="shpd-att-file" bind:this={el}>
    {#if failed}
      <span>{t('attachments.loadFailed')}</span>
    {:else}
      <Icon icon={iconSpinner} spin />
    {/if}
  </div>
{/if}

<style>
  .shpd-att-file {
    display: flex;
    align-items: center;
    justify-content: center;
    flex: 1;
    min-height: 6rem;
    padding: var(--shpd-space-lg);
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-sm);
  }
</style>
