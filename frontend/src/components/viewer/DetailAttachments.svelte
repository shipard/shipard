<script>
  // Sdílená sekce příloh detailu záznamu (#136 D21) — kreslí
  // `detail.attachments.groups`, které skládá builder detailu na serveru.
  // Hostitel je ViewerDetail: na konci Přehledu (první tab) nebo ve
  // vlastním tabu s obsahem typu `attachments`.
  //
  // V širokém detailu s náhledem přílohy vedle údajů (#202 D163, D164) se
  // sekce na konci Přehledu nekreslí — přílohy jsou ve sloupci náhledu
  // a dvě kopie naráz být nesmí. Se skrytým náhledem (D167) je sekce zpět
  // a v řádku nadpisu první skupiny nabízí „Zobrazit náhled“
  // (`onShowPreview`, U5) — jen když je detail dost široký a má co ukázat,
  // o tom rozhoduje hostitel.
  //
  // Skupiny (nadpis kreslí sdílený AttachmentGroupTitle):
  //  - `mail` — přílohy zdrojové zprávy došlé pošty: nadpis je krátký kód
  //    zprávy jako odkaz (plný kód v tooltipu) a datum přijetí;
  //  - `record` (a cokoli jiného) — vlastní přílohy záznamu, nadpis „Přílohy“.
  //
  // Přepínač Miniatury / Velké náhledy sedí v řádku nadpisu první skupiny
  // (snippet `aside` sdíleného SectionHeading, #137 D28) a platí pro všechny
  // skupiny — režim drží sdílený attachmentViewStore (stejná volba jako
  // v detailu došlé pošty). Vzhled převzatý beze změny z někdejší sekce
  // příloh DocumentDetail; písmo přes typografické role
  // (--shpd-font-size-heading / body / meta, #135 D15, D16).
  import { t } from '../../i18n/index.js';
  import { attachmentViewStore } from '../../stores/attachmentView.svelte.js';
  import AttachmentGrid from './AttachmentGrid.svelte';
  import AttachmentGroupTitle from './AttachmentGroupTitle.svelte';
  import SectionHeading from '../ui/SectionHeading.svelte';

  let { groups = [], onAction = null, onShowPreview = null } = $props();

  let visibleGroups = $derived((groups ?? []).filter((group) => group));

  function groupKey(group, i) {
    return group.kind === 'mail' ? `mail-${group.message_ndx ?? i}` : `${group.kind ?? 'record'}-${i}`;
  }
</script>

{#snippet viewToggle()}
  <!-- Přepínač režimu náhledů — v řádku nadpisu první skupiny vpravo,
       platí pro všechny skupiny (sdílený store). Vedle něj cesta zpět ke
       skrytému náhledu vedle údajů (#202 U5). -->
  <span class="shpd-detail-att__aside">
    {#if onShowPreview}
      <button
        type="button"
        class="shpd-detail-att__toggle"
        data-testid="detail-preview-show"
        onclick={() => onShowPreview()}
      >
        {t('viewer.attachments.showPreview')}
      </button>
    {/if}
    <button
      type="button"
      class="shpd-detail-att__toggle"
      onclick={() => attachmentViewStore.toggle()}
    >
      {attachmentViewStore.mode === 'full'
        ? t('viewer.attachments.viewGrid')
        : t('viewer.attachments.viewFull')}
    </button>
  </span>
{/snippet}

{#if visibleGroups.length > 0}
  <section class="shpd-detail-att" data-testid="detail-attachments">
    {#each visibleGroups as group, i (groupKey(group, i))}
      <div>
        <SectionHeading level={3} aside={i === 0 ? viewToggle : undefined}>
          <AttachmentGroupTitle {group} {onAction} />
        </SectionHeading>
        <AttachmentGrid attachments={group.attachments ?? []} mode={attachmentViewStore.mode} />
      </div>
    {/each}
  </section>
{/if}

<style>
  /* Skupiny pod sebou; oddělení od obsahu nad sekcí (čára, odsazení) dává
     hostitel — ve vlastním tabu Přílohy čára nahoře nemá co oddělovat. */
  .shpd-detail-att {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-lg);
    font-size: var(--shpd-font-size-body);
  }

  /* Nadpis skupiny a řádek s přepínačem kreslí sdílený SectionHeading
     (#137 D28); mezeru pod nadpisem dává on. Tlačítka vpravo drží
     pohromadě jeden obal — řádek nadpisu je `space-between`. */
  .shpd-detail-att__aside {
    display: inline-flex;
    flex-wrap: wrap;
    gap: var(--shpd-space-xs);
  }

  .shpd-detail-att__toggle {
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

  .shpd-detail-att__toggle:hover {
    color: var(--shpd-color-text);
    border-color: var(--shpd-color-text-secondary);
  }
</style>
