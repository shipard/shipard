<script>
  // Náhled příloh, které jdou zobrazit (PDF, obrázek), s přepínáním mezi
  // nimi — sdílí ho review dokladu z pošty (levý sloupec review modalu)
  // a široký detail záznamu (sloupec náhledu vedle údajů, #202 D164).
  //
  // - 0 příloh  → prázdný stav
  // - 1 příloha → rovnou náhled, bez záložek
  // - 2+ příloh → záložky s názvem souboru
  //
  // PDF se kreslí v <iframe>, obrázek jako <img>; jiný typ dostane text
  // a tlačítko Stáhnout. Soubor jde přes fetch s hlavičkou Authorization
  // a zobrazuje se z object URL (utils/attachmentObjects.js) — adresa API
  // v `src` / `href` by přihlášení nenesla.
  //
  // Tvar přílohy je tvar detailu záznamu: `{id, name, mime_type}`. Hostitel
  // s jiným tvarem (review: `ndx`, `filename`) ho převede při předání.

  import { t } from '../../i18n/index.js';
  import { downloadAttachment } from '../../utils/attachmentObjects.js';
  import AttachmentFile from './AttachmentFile.svelte';
  import Button from './Button.svelte';

  let {
    attachments = [],
    // Vybraná příloha; `null` = první. Hostitel si ji smí navázat (nadpis
    // sloupce podle skupiny vybrané přílohy).
    selectedId = $bindable(null),
  } = $props();

  // Vybraná příloha v novém seznamu být nemusí (jiný záznam, jiný doklad
  // v review) — pak platí první.
  let selected = $derived(
    attachments.find((a) => a.id === selectedId) ?? attachments[0] ?? null,
  );

  function isPdf(mime) {
    return mime === 'application/pdf';
  }

  function isImage(mime) {
    return typeof mime === 'string' && mime.startsWith('image/');
  }
</script>

{#if attachments.length === 0}
  <div class="shpd-att-preview__empty">{t('attachments.preview.empty')}</div>
{:else}
  <div class="shpd-att-preview">
    {#if attachments.length > 1}
      <div class="shpd-att-preview__tabs" role="tablist">
        {#each attachments as att (att.id)}
          <button
            type="button"
            class="shpd-att-preview__tab"
            class:shpd-att-preview__tab--active={att.id === (selected?.id ?? null)}
            role="tab"
            aria-selected={att.id === (selected?.id ?? null)}
            onclick={() => (selectedId = att.id)}
          >
            {att.name}
          </button>
        {/each}
      </div>
    {/if}

    {#if selected && (isPdf(selected.mime_type) || isImage(selected.mime_type))}
      <AttachmentFile id={selected.id} lazy={false}>
        {#snippet children(url)}
          {#if isPdf(selected.mime_type)}
            <iframe class="shpd-att-preview__iframe" src={url} title={selected.name}></iframe>
          {:else}
            <div class="shpd-att-preview__img-wrap">
              <img class="shpd-att-preview__img" src={url} alt={selected.name} />
            </div>
          {/if}
        {/snippet}
      </AttachmentFile>
    {:else if selected}
      <div class="shpd-att-preview__unsupported">
        <p>{t('attachments.preview.unsupported')}</p>
        <p class="shpd-att-preview__filename">{selected.name}</p>
        <Button
          label={t('attachments.action.download')}
          variant="primary"
          onclick={() => downloadAttachment({ id: selected.id, name: selected.name })}
        />
      </div>
    {/if}
  </div>
{/if}

<style>
  .shpd-att-preview {
    display: flex;
    flex-direction: column;
    height: 100%;
    min-height: 0;
  }

  .shpd-att-preview__empty,
  .shpd-att-preview__unsupported {
    padding: var(--shpd-space-lg);
    color: var(--shpd-color-text-secondary);
    text-align: center;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: var(--shpd-space-sm);
    height: 100%;
  }

  .shpd-att-preview__filename {
    font-family: var(--shpd-font-family-mono);
    font-size: var(--shpd-font-size-body);
  }

  .shpd-att-preview__tabs {
    display: flex;
    gap: var(--shpd-space-xs);
    border-bottom: 1px solid var(--shpd-color-border);
    padding: 0 var(--shpd-space-xs);
    overflow-x: auto;
    flex-shrink: 0;
  }

  .shpd-att-preview__tab {
    border: 0;
    background: transparent;
    padding: var(--shpd-space-xs) var(--shpd-space-md);
    cursor: pointer;
    color: var(--shpd-color-text-secondary);
    border-bottom: 2px solid transparent;
    margin-bottom: -0.0625rem;
    white-space: nowrap;
    font-size: var(--shpd-font-size-body);
  }

  .shpd-att-preview__tab--active {
    color: var(--shpd-color-primary-text);
    border-bottom-color: var(--shpd-color-primary);
    font-weight: var(--shpd-font-weight-strong);
  }

  .shpd-att-preview__iframe {
    flex: 1;
    width: 100%;
    border: 0;
    min-height: 0;
  }

  .shpd-att-preview__img-wrap {
    flex: 1;
    overflow: auto;
    background: var(--shpd-color-bg-secondary);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: var(--shpd-space-sm);
  }

  .shpd-att-preview__img {
    max-width: 100%;
    max-height: 100%;
    object-fit: contain;
  }
</style>
