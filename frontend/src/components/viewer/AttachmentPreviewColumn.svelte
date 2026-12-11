<script>
  // Sloupec náhledu přílohy vedle údajů (#202 D163, D164, U11) — sdílí ho
  // široký detail záznamu (`ViewerDetail`) a editační formulář
  // (`FormEditor`, D165): nadpis skupiny vybrané přílohy se „Skrýt náhled“,
  // náhled přes zbytek výšky a pod ním dlaždice souborů, které zobrazit
  // nejdou (ISDOC, eml…).
  //
  // Hostitel ho kreslí jen v rozděleném rozložení — schovaný přes CSS by
  // soubor stejně stáhl — a dává mu sloupec mřížky s vlastní výškou;
  // sloupec s obsahem neroluje.
  //
  //  - `preview`  — `{items, others}` z `previewModel()` (detailPreview.js);
  //  - `onHide`   — „Skrýt náhled“: volbu drží hostitel, detail a formulář
  //    mají každý svou (U14), sloupec proto do store nesahá;
  //  - `onAction` — obsluha akcí hostitele (klik na kód zdrojové zprávy);
  //  - `linkable` — `false` ve formuláři: kód zprávy je jen text, odkaz by
  //    odešel z rozepsaného formuláře;
  //  - `headEnd`  — snippet na konci lišty za „Skrýt náhled“: formulář
  //    s náhledem přes celou výšku modalu tam kreslí křížek modalu
  //    (#209 D172); detail ho nepředává;
  //  - `testid`   — základ `data-testid` (`detail-preview` / `form-preview`).
  import AttachmentGrid from './AttachmentGrid.svelte';
  import AttachmentGroupTitle from './AttachmentGroupTitle.svelte';
  import AttachmentPreview from '../ui/AttachmentPreview.svelte';
  import SectionHeading from '../ui/SectionHeading.svelte';
  import ViewToggle from '../ui/ViewToggle.svelte';
  import { t } from '../../i18n/index.js';

  let {
    preview,
    onHide,
    onAction = null,
    linkable = true,
    headEnd = null,
    testid = 'detail-preview',
  } = $props();

  // Vybraná příloha náhledu — `null` = první. Výběr, který v seznamu není
  // (jiný záznam, smazaná příloha), se zahazuje, ať se k němu návrat na
  // původní záznam nevrátí; nadpis ukazuje skupinu vybrané přílohy.
  let selectedId = $state(null);

  $effect(() => {
    if (selectedId !== null && !preview.items.some((item) => item.id === selectedId)) {
      selectedId = null;
    }
  });

  let selected = $derived(
    preview.items.find((item) => item.id === selectedId) ?? preview.items[0] ?? null
  );
</script>

{#snippet hidePreview()}
  <!-- „Skrýt náhled“ (D167) — volbu si pamatuje hostitel, zvlášť pro
       detail a zvlášť pro formulář (U14). -->
  <ViewToggle
    label={t('viewer.attachments.hidePreview')}
    testid={`${testid}-hide`}
    onclick={() => onHide()}
  />
{/snippet}

{#snippet hidePreviewAside()}
  {#if headEnd}
    <span class="shpd-att-preview__head-end">
      {@render hidePreview()}
      {@render headEnd()}
    </span>
  {:else}
    {@render hidePreview()}
  {/if}
{/snippet}

<aside class="shpd-att-preview" data-testid={testid}>
  <div class="shpd-att-preview__head">
    <SectionHeading level={3} aside={hidePreviewAside}>
      <AttachmentGroupTitle group={selected?.group ?? null} {onAction} {linkable} />
    </SectionHeading>
  </div>
  <div class="shpd-att-preview__file">
    <AttachmentPreview attachments={preview.items} bind:selectedId />
  </div>
  {#if preview.others.length > 0}
    <div class="shpd-att-preview__others" data-testid={`${testid}-others`}>
      <AttachmentGrid attachments={preview.others} />
    </div>
  {/if}
</aside>

<style>
  /* Nadpis, náhled přes zbytek výšky, dlaždice ostatních souborů dole
     s vlastním rolováním. `min-width: 0` a `min-height: 0` — sloupec je
     položka mřížky hostitele a nesmí ji roztáhnout. */
  .shpd-att-preview {
    display: flex;
    flex-direction: column;
    min-width: 0;
    min-height: 0;
    border-left: 1px solid var(--shpd-color-border);
  }

  .shpd-att-preview__head {
    flex-shrink: 0;
    padding: var(--shpd-space-sm) var(--shpd-space-md) var(--shpd-space-xs);
    border-bottom: 1px solid var(--shpd-color-border);
  }

  /* „Skrýt náhled“ a prvek hostitele (křížek modalu) drží pohromadě jako
     jeden konec lišty. */
  .shpd-att-preview__head-end {
    display: inline-flex;
    align-items: center;
    gap: var(--shpd-space-sm);
  }

  .shpd-att-preview__file {
    flex: 1;
    min-height: 0;
  }

  .shpd-att-preview__others {
    flex-shrink: 0;
    max-height: 12rem;
    overflow-y: auto;
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    border-top: 1px solid var(--shpd-color-border);
  }

  /* Ostatní soubory jsou pod náhledem malé dlaždice: sloupce nerostou přes
     nejmenší šířku karty, takže se celá řada vejde do výšky pruhu a roluje
     až druhá. Horní mezeru mřížky nahrazuje odsazení pruhu. */
  .shpd-att-preview__others :global(.shpd-attgrid) {
    grid-template-columns: repeat(auto-fill, minmax(7rem, 8.75rem));
    margin-top: 0;
  }
</style>
