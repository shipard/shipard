<script>
  // Nadpis skupiny příloh detailu — obsah nadpisu (do `SectionHeading`),
  // sdílený sekcí příloh `DetailAttachments` a sloupcem náhledu
  // (`AttachmentPreviewColumn`, #202 D164):
  //  - `mail` — přílohy zdrojové zprávy došlé pošty: krátký kód zprávy jako
  //    odkaz (plný kód v tooltipu) a datum přijetí;
  //  - `record` (a cokoli jiného) — vlastní přílohy záznamu, „Přílohy“.
  //
  // `linkable: false` (sloupec náhledu ve formuláři, U11) kreslí kód zprávy
  // jako text — odkaz by odešel z rozepsaného formuláře.
  import { t } from '../../i18n/index.js';
  import { navigationStore } from '../../stores/navigation.svelte.js';

  let { group = null, onAction = null, linkable = true } = $props();

  // Klik na kód zdrojové zprávy (tasks/mail-source-message-link.md D6, D10):
  // s hostitelem, který obsluhuje akce (Viewer.svelte), otevře read-only
  // detail zprávy v modalu a viewer se nepřepne. Akční id 'openSourceMessage'
  // není ve sdíleném slovníku vestavěných akcí, propadne na obsluhu podle
  // kind. Bez onAction (uvnitř read-only ViewerDetailModal) zůstává přechod
  // do vieweru Došlá pošta.
  function openSourceMessage() {
    if (!group?.sourceViewerId) return;
    if (onAction) {
      onAction('openSourceMessage', {
        id: 'openSourceMessage',
        kind: 'open_detail',
        target: { viewerId: group.sourceViewerId, recordId: group.message_ndx, tabId: 'content' },
      });
      return;
    }
    navigationStore.navigateToViewer(group.sourceViewerId, group.message_ndx);
  }
</script>

{#if group?.kind === 'mail'}
  <!-- Krátký kód zprávy, plný v tooltipu (D9). -->
  {#if group.sourceViewerId && linkable}
    <button
      type="button"
      class="shpd-att-group-title__msglink"
      title={group.message_id}
      onclick={openSourceMessage}
    >
      #{group.message_code_short ?? group.message_id}
    </button>
  {:else}
    <span title={group.message_id}>#{group.message_code_short ?? group.message_id}</span>
  {/if}
  {#if group.received_at}
    <span class="shpd-att-group-title__msgdate">· {group.received_at}</span>
  {/if}
{:else}
  {t('viewer.attachments.record')}
{/if}

<style>
  .shpd-att-group-title__msglink {
    border: none;
    background: none;
    padding: 0;
    font: inherit;
    font-weight: var(--shpd-font-weight-strong);
    color: var(--shpd-color-primary-text);
    cursor: pointer;
  }

  .shpd-att-group-title__msglink:hover {
    text-decoration: underline;
  }

  .shpd-att-group-title__msgdate {
    font-weight: var(--shpd-font-weight-normal);
  }
</style>
