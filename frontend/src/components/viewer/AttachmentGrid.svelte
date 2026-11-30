<script>
  // Read-only zobrazení příloh ve dvou režimech:
  //
  //  - mode="grid" (default) — grid karet s thumbnail/ikonou, název,
  //    velikost. Sdílí ji detail došlé pošty (content typ
  //    `attachment-grid`), sdílená sekce příloh záznamu DetailAttachments
  //    (`detail.attachments.groups`, #136 D21) a Odeslaná pošta.
  //
  //  - mode="full" — velké náhledy přes celou šířku: PDF v <iframe>
  //    (nativní PDF viewer prohlížeče, všechny stránky), obrázky jako
  //    <img>. Ostatní MIME typy se inline nezobrazují a zůstávají jako
  //    karta.
  //
  // Soubory jdou přes fetch s hlavičkou Authorization a zobrazují se
  // z object URL (utils/attachmentObjects.js) — adresa API v `src` / `href`
  // by přihlášení nenesla. Karta přílohu stáhne, název ve velkém náhledu
  // ji otevře v nové záložce.
  //
  //    Pozn.: iOS Safari vykreslí PDF v <iframe> jen jako první stránku
  //    (limitace WebKitu) — odkaz v popisku otevře plný viewer v nové
  //    záložce. Proto attachmentViewStore na mobilu defaultuje na "grid".
  import { formatFileSize } from '../../api/attachments.js';
  import { downloadAttachment, openAttachment } from '../../utils/attachmentObjects.js';
  import AttachmentFile from '../ui/AttachmentFile.svelte';
  import AttachmentThumb from '../ui/AttachmentThumb.svelte';
  import Icon from '../ui/Icon.svelte';
  import { iconFile, iconFilePdf, iconFileImage } from '../../icons.js';
  import { t } from '../../i18n/index.js';

  let { attachments = [], mode = 'grid' } = $props();

  // Mime → ikona pro přílohy bez náhledu (mirror AttachmentPanel.fileIcon).
  function attachmentIcon(mime) {
    if (mime === 'application/pdf') return iconFilePdf;
    if ((mime ?? '').startsWith('image/')) return iconFileImage;
    return iconFile;
  }

  function attachmentHasThumbnail(mime) {
    return (mime ?? '').startsWith('image/') || mime === 'application/pdf';
  }

  function isPdf(mime) {
    return mime === 'application/pdf';
  }

  function isImage(mime) {
    return (mime ?? '').startsWith('image/');
  }

  // Co jde zobrazit přímo na stránce.
  function isInlineRenderable(mime) {
    return isPdf(mime) || isImage(mime);
  }
</script>

{#snippet card(att)}
  <button
    type="button"
    class="shpd-attgrid__card"
    title={att.name}
    onclick={() => downloadAttachment(att)}
  >
    <div class="shpd-attgrid__thumb">
      {#if attachmentHasThumbnail(att.mime_type)}
        <AttachmentThumb
          id={att.id}
          width={200}
          alt={att.name}
          icon={attachmentIcon(att.mime_type)}
        />
      {:else}
        <div class="shpd-attgrid__thumb-icon">
          <Icon icon={attachmentIcon(att.mime_type)} size="xl" />
        </div>
      {/if}
    </div>
    <div class="shpd-attgrid__info">
      <span class="shpd-attgrid__name">{att.name}</span>
      <span class="shpd-attgrid__size">
        {formatFileSize(att.file_size)}
        {#if att.generated}
          <!-- Příloha vygenerovaná předzpracováním zprávy (provenance metadata). -->
          <span class="shpd-attgrid__badge">{t('attachments.generated')}</span>
        {/if}
        {#if att.send_with_record}
          <!-- Příloha se posílá spolu s dokladem (#94). -->
          <span class="shpd-attgrid__badge">{t('attachments.sendWith')}</span>
        {/if}
      </span>
    </div>
  </button>
{/snippet}

{#if mode === 'full'}
  <div class="shpd-attgrid shpd-attgrid--full">
    {#each attachments as att (att.id)}
      {#if isInlineRenderable(att.mime_type)}
        <figure class="shpd-attgrid__full-item">
          <figcaption class="shpd-attgrid__full-caption">
            <button
              type="button"
              class="shpd-attgrid__full-name"
              onclick={() => openAttachment(att)}
            >{att.name}</button>
            <span class="shpd-attgrid__size">{formatFileSize(att.file_size)}</span>
            {#if att.generated}
              <span class="shpd-attgrid__badge">{t('attachments.generated')}</span>
            {/if}
            {#if att.send_with_record}
              <span class="shpd-attgrid__badge">{t('attachments.sendWith')}</span>
            {/if}
          </figcaption>
          <AttachmentFile id={att.id}>
            {#snippet children(url)}
              {#if isPdf(att.mime_type)}
                <iframe class="shpd-attgrid__full-pdf" src={url} title={att.name}></iframe>
              {:else}
                <img class="shpd-attgrid__full-img" src={url} alt={att.name} />
              {/if}
            {/snippet}
          </AttachmentFile>
        </figure>
      {:else}
        <!-- Inline nerenderovatelné typy zůstávají jako karta. -->
        <div class="shpd-attgrid__full-card">
          {@render card(att)}
        </div>
      {/if}
    {/each}
  </div>
{:else}
  <div class="shpd-attgrid">
    {#each attachments as att (att.id)}
      {@render card(att)}
    {/each}
  </div>
{/if}

<style>
  .shpd-attgrid__badge {
    display: inline-block;
    margin-left: var(--shpd-space-xs);
    padding: 0 0.375rem;
    border-radius: var(--shpd-radius-sm);
    font-size: 0.75em;
    line-height: 1.5;
    background: var(--shpd-color-primary-soft);
    color: var(--shpd-color-primary-text);
    vertical-align: middle;
  }

  .shpd-attgrid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(8.75rem, 1fr));
    gap: var(--shpd-space-md);
    margin-top: var(--shpd-space-sm);
  }

  .shpd-attgrid__card {
    display: flex;
    flex-direction: column;
    border: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-md);
    overflow: hidden;
    background: var(--shpd-color-bg);
    color: inherit;
    font: inherit;
    text-align: left;
    padding: 0;
    width: 100%;
    cursor: pointer;
    transition: box-shadow 0.15s;
  }

  .shpd-attgrid__card:hover {
    box-shadow: var(--shpd-shadow-md);
  }

  .shpd-attgrid__thumb {
    aspect-ratio: 4 / 3;
    background: var(--shpd-color-bg-secondary);
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
  }

  .shpd-attgrid__thumb-icon {
    color: var(--shpd-color-text-secondary);
    font-size: 2rem;
  }

  .shpd-attgrid__info {
    padding: var(--shpd-space-sm);
    display: flex;
    flex-direction: column;
    gap: 0.125rem;
    min-width: 0;
  }

  .shpd-attgrid__name {
    font-size: var(--shpd-font-size-sm);
    font-weight: 500;
    color: var(--shpd-color-text);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .shpd-attgrid__size {
    font-size: var(--shpd-font-size-xs);
    color: var(--shpd-color-text-secondary);
  }

  /* ── Režim "full" — velké náhledy ───────────────────────────────────── */

  .shpd-attgrid--full {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
  }

  .shpd-attgrid__full-item {
    margin: 0;
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-xs);
  }

  .shpd-attgrid__full-caption {
    display: flex;
    align-items: baseline;
    gap: var(--shpd-space-sm);
    min-width: 0;
  }

  .shpd-attgrid__full-name {
    font-size: var(--shpd-font-size-sm);
    font-weight: 500;
    color: var(--shpd-color-text);
    font-family: inherit;
    text-align: left;
    background: none;
    border: none;
    padding: 0;
    min-width: 0;
    cursor: pointer;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .shpd-attgrid__full-name:hover {
    color: var(--shpd-color-primary-text);
    text-decoration: underline;
  }

  .shpd-attgrid__full-pdf {
    width: 100%;
    height: 70vh;
    border: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-md);
    background: var(--shpd-color-bg-secondary);
  }

  @media (max-width: 48rem) {
    /* Breakpoint shellu (#133 D42): výška náhledu je vázaná na okno (vh),
       proto media query, ne kontejner. Hodnotu hlídá check-css-units.py. */
    .shpd-attgrid__full-pdf {
      height: 50vh;
    }
  }

  .shpd-attgrid__full-img {
    display: block;
    max-width: 100%;
    border: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-md);
  }

  .shpd-attgrid__full-card {
    max-width: 13.75rem;
  }
</style>
