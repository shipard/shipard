<script>
  import {
    listAttachments,
    uploadAttachment,
    deleteAttachment,
    renameAttachment,
    setAttachmentSendFlag,
    formatFileSize,
    notifyAttachmentChange,
  } from '../../api/attachments.js';
  import { addPending, removePending, uploadPending } from '../../utils/pendingAttachments.js';
  import { downloadAttachment } from '../../utils/attachmentObjects.js';
  import AttachmentThumb from '../ui/AttachmentThumb.svelte';
  import Button from '../ui/Button.svelte';
  import Icon from '../ui/Icon.svelte';
  import Notice from '../ui/Notice.svelte';
  import ViewToggle from '../ui/ViewToggle.svelte';
  import { iconUpload, iconDownload, iconDelete, iconEdit, iconFile, iconFilePdf, iconFileImage, iconSpinner, iconSendWith } from '../../icons.js';
  import { t } from '../../i18n/index.js';
  import { translateError } from '../../i18n/errors.js';

  let {
    tableId,
    recordId = null,
    disabled = false,
    // API path POSTed fire-and-forget after upload/delete; '{id}' = recordId
    // (server-driven via FormTab.changeEndpoint)
    changeEndpoint = null,
    // Přepínač „Odeslat s dokladem" u každé přílohy (server-driven via
    // FormTab.sendFlag). Příznak není obsah dokladu — přepínat jde
    // i u dokladu jen pro čtení (V pořádku, zámek), kde je zbytek panelu
    // `disabled`; proto má vlastní vypínač.
    sendFlag = false,
    sendFlagDisabled = false,
    // Čekající soubory nového záznamu (#199 D19): pole `File`, které drží
    // formulář a nahraje ho hned po založení záznamu. Jen s touto vazbou
    // (`bind:pending`) je panel bez `recordId` aktivní — jinak ukáže
    // hlášku „nejprve uložte“ (přílohy pod-záznamu ve FormTab).
    pending = $bindable(null),
    // Přílohy záznamu se změnily (nahrání, smazání, přejmenování) —
    // formulář podle toho obnoví panel náhledu vedle polí (#202 U8).
    onChanged = null,
    // „Zobrazit náhled“ v liště (#202 U12): formulář ho dává, jen když je
    // dost široký, má co ukázat a uživatel náhled skryl.
    onShowPreview = null,
  } = $props();

  const pendingMode = $derived(recordId == null && Array.isArray(pending));

  function notifyContentChange() {
    notifyAttachmentChange(changeEndpoint, recordId);
  }

  let attachments = $state([]);
  let loading = $state(false);
  let uploading = $state(false);
  let dragOver = $state(false);
  let renamingId = $state(null);
  let renameValue = $state('');
  let sendFlagBusyId = $state(null);
  let sendFlagError = $state(null);
  // Názvy souborů, které se při posledním nahrání nepodařilo uložit.
  let uploadFailed = $state([]);

  // ── Load attachments ────────────────────────────────────────────────────────

  async function fetchAttachments(tId, rId) {
    if (tId == null || rId == null) return;
    loading = true;
    const res = await listAttachments(tId, rId);
    if (res?.success) {
      attachments = res.data ?? [];
    }
    loading = false;
  }

  $effect(() => {
    const tId = tableId;
    const rId = recordId;
    if (rId != null) fetchAttachments(tId, rId);
  });

  // ── Upload ──────────────────────────────────────────────────────────────────

  async function handleFiles(files) {
    if (!files || files.length === 0 || disabled) return;
    // Nový záznam: soubory jen zařadit, nahraje je formulář po založení.
    if (pendingMode) {
      pending = addPending(pending, files);
      return;
    }
    if (recordId == null) return;
    // `FileList` z inputu se po vymazání jeho hodnoty vyprázdní — kopie.
    const list = Array.from(files);
    uploading = true;
    uploadFailed = [];
    const result = await uploadPending(list, (file) => uploadAttachment(tableId, recordId, file));
    uploading = false;
    uploadFailed = result.failed;
    await fetchAttachments(tableId, recordId);
    if (result.uploaded > 0) {
      notifyContentChange();
      onChanged?.();
    }
  }

  function removePendingFile(index) {
    if (disabled) return;
    pending = removePending(pending, index);
  }

  function handleFileInput(e) {
    handleFiles(e.target.files);
    e.target.value = '';
  }

  // ── Drag and drop ───────────────────────────────────────────────────────────

  function handleDragOver(e) {
    e.preventDefault();
    if (!disabled) dragOver = true;
  }

  function handleDragLeave() {
    dragOver = false;
  }

  function handleDrop(e) {
    e.preventDefault();
    dragOver = false;
    if (!disabled) handleFiles(e.dataTransfer?.files);
  }

  // ── Actions ─────────────────────────────────────────────────────────────────

  // Soubor jde přes fetch s hlavičkou Authorization — adresa API v novém
  // okně by přihlášení nenesla.
  function handleDownload(att) {
    void downloadAttachment(att);
  }

  async function handleDelete(att) {
    if (!confirm(t('attachments.confirmDelete', { name: att.name }))) return;
    await deleteAttachment(att.id);
    await fetchAttachments(tableId, recordId);
    notifyContentChange();
    onChanged?.();
  }

  async function toggleSendFlag(att) {
    if (sendFlagBusyId != null) return;
    sendFlagBusyId = att.id;
    sendFlagError = null;
    const res = await setAttachmentSendFlag(att.id, !att.send_with_record);
    if (res?.success) {
      const value = res.data?.send_with_record === true;
      attachments = attachments.map((a) => (a.id === att.id ? { ...a, send_with_record: value } : a));
    } else {
      sendFlagError = res?.error ? translateError(res.error) : t('attachments.sendWith.failed');
    }
    sendFlagBusyId = null;
  }

  function startRename(att) {
    renamingId = att.id;
    renameValue = att.name;
  }

  async function confirmRename() {
    if (renamingId == null || renameValue.trim() === '') return;
    await renameAttachment(renamingId, renameValue.trim());
    renamingId = null;
    renameValue = '';
    await fetchAttachments(tableId, recordId);
    onChanged?.();
  }

  function cancelRename() {
    renamingId = null;
    renameValue = '';
  }

  function handleRenameKeydown(e) {
    if (e.key === 'Enter') confirmRename();
    if (e.key === 'Escape') {
      // Esc tu ruší jen přejmenování. `preventDefault()` je značka pro
      // zásobník vrstev (utils/layerStack.js), že stisk je spotřebovaný —
      // jinak by týž Esc zavřel i formulář.
      e.preventDefault();
      cancelRename();
    }
  }

  // ── Helpers ─────────────────────────────────────────────────────────────────

  function hasThumbnail(att) {
    const mime = att.mime_type ?? '';
    return mime.startsWith('image/') || mime === 'application/pdf';
  }

  // Příloha ze serveru nese `mime_type`, čekající soubor (`File`) `type`.
  function fileIcon(att) {
    const mime = att.mime_type ?? att.type ?? '';
    if (mime === 'application/pdf') return iconFilePdf;
    if (mime.startsWith('image/')) return iconFileImage;
    return iconFile;
  }

  let fileInput = $state(null);
</script>

<!-- svelte-ignore a11y_no_static_element_interactions -->
<div
  class="shpd-attachments"
  class:shpd-attachments--dragover={dragOver}
  ondragover={handleDragOver}
  ondragleave={handleDragLeave}
  ondrop={handleDrop}
  role="region"
  aria-label={t('attachments.title')}
>
  {#if pendingMode}
    <!-- Nový záznam: soubory čekají v prohlížeči, nahrají se po založení. -->
    <div class="shpd-attachments__toolbar">
      <Button
        label={t('attachments.upload')}
        icon={iconUpload}
        variant="secondary"
        size="sm"
        {disabled}
        onclick={() => fileInput.click()}
        testid="attachments-pending-add"
      />
      <input
        bind:this={fileInput}
        type="file"
        multiple
        class="shpd-attachments__file-input"
        onchange={handleFileInput}
        data-testid="attachments-pending-input"
      />
      <span class="shpd-attachments__count">
        {t('attachments.count', { count: pending.length })}
      </span>
    </div>

    <div class="shpd-attachments__pending-hint">{t('attachments.pendingHint')}</div>

    {#if pending.length === 0}
      <div class="shpd-attachments__empty">
        <div class="shpd-attachments__drop-hint">
          {t('attachments.dropHint')}
        </div>
      </div>
    {:else}
      <ul class="shpd-attachments__pending" data-testid="attachments-pending-list">
        {#each pending as file, i (`${file.name}:${file.size}:${file.lastModified}`)}
          <li class="shpd-attachments__pending-item" data-testid="attachments-pending-item">
            <span class="shpd-attachments__pending-icon">
              <Icon icon={fileIcon(file)} size="md" />
            </span>
            <span class="shpd-attachments__pending-name" title={file.name}>{file.name}</span>
            <span class="shpd-attachments__size">{formatFileSize(file.size)}</span>
            <Button
              label={t('attachments.pendingRemove')}
              variant="secondary"
              size="sm"
              {disabled}
              onclick={() => removePendingFile(i)}
              testid="attachments-pending-remove"
            />
          </li>
        {/each}
      </ul>
    {/if}
  {:else if recordId == null}
    <div class="shpd-attachments__info">
      {t('attachments.saveFirst')}
    </div>
  {:else}
    <!-- Toolbar -->
    <div class="shpd-attachments__toolbar">
      <Button
        label={t('attachments.upload')}
        icon={iconUpload}
        variant="secondary"
        size="sm"
        disabled={disabled || uploading}
        loading={uploading}
        onclick={() => fileInput.click()}
      />
      <input
        bind:this={fileInput}
        type="file"
        multiple
        class="shpd-attachments__file-input"
        onchange={handleFileInput}
      />
      <span class="shpd-attachments__count">
        {t('attachments.count', { count: attachments.length })}
      </span>
      {#if onShowPreview}
        <span class="shpd-attachments__toolbar-end">
          <ViewToggle
            label={t('viewer.attachments.showPreview')}
            testid="form-preview-show"
            onclick={() => onShowPreview()}
          />
        </span>
      {/if}
    </div>

    {#if sendFlagError}
      <div class="shpd-attachments__notice"><Notice tone="danger">{sendFlagError}</Notice></div>
    {/if}

    {#if uploadFailed.length > 0}
      <div class="shpd-attachments__notice">
        <Notice tone="danger">{t('attachments.uploadFailed', { names: uploadFailed.join(', ') })}</Notice>
      </div>
    {/if}

    <!-- Content -->
    {#if loading}
      <div class="shpd-attachments__loading">
        <Icon icon={iconSpinner} spin />
        <span>{t('attachments.loading')}</span>
      </div>
    {:else if attachments.length === 0}
      <div class="shpd-attachments__empty">
        <div class="shpd-attachments__drop-hint">
          {t('attachments.dropHint')}
        </div>
      </div>
    {:else}
      <div class="shpd-attachments__grid">
        {#each attachments as att (att.id)}
          <div class="shpd-attachments__card">
            <!-- Thumbnail / Icon -->
            <button type="button" class="shpd-attachments__thumb" onclick={() => handleDownload(att)}>
              {#if hasThumbnail(att)}
                <AttachmentThumb id={att.id} width={200} alt={att.name} icon={fileIcon(att)} />
              {:else}
                <div class="shpd-attachments__thumb-icon">
                  <Icon icon={fileIcon(att)} size="xl" />
                </div>
              {/if}
            </button>

            <!-- Info -->
            <div class="shpd-attachments__info-row">
              {#if renamingId === att.id}
                <input
                  class="shpd-attachments__rename-input"
                  bind:value={renameValue}
                  onkeydown={handleRenameKeydown}
                  onblur={confirmRename}
                  autocorrect="off" autocapitalize="off" spellcheck="false"
                />
              {:else}
                <span class="shpd-attachments__name" title={att.name}>
                  {att.name}
                </span>
              {/if}
              <span class="shpd-attachments__size">
                {formatFileSize(att.file_size)}
              </span>
            </div>

            <!-- Odeslat s dokladem: přepínač, v režimu prohlížení jen značka -->
            {#if sendFlag}
              {#if !sendFlagDisabled}
                <button
                  type="button"
                  class="shpd-attachments__send"
                  class:shpd-attachments__send--on={att.send_with_record}
                  aria-pressed={att.send_with_record === true}
                  title={t(att.send_with_record ? 'attachments.sendWith.turnOff' : 'attachments.sendWith.turnOn')}
                  disabled={sendFlagBusyId === att.id}
                  data-testid="attachment-send-toggle"
                  onclick={() => toggleSendFlag(att)}
                >
                  <Icon icon={iconSendWith} size="sm" />
                  <span>{t('attachments.sendWith')}</span>
                </button>
              {:else if att.send_with_record}
                <div class="shpd-attachments__send shpd-attachments__send--on shpd-attachments__send--static">
                  <Icon icon={iconSendWith} size="sm" />
                  <span>{t('attachments.sendWith')}</span>
                </div>
              {/if}
            {/if}

            <!-- Actions -->
            {#if !disabled}
              <div class="shpd-attachments__actions">
                <button
                  class="shpd-attachments__action-btn"
                  title={t('attachments.action.download')}
                  onclick={() => handleDownload(att)}
                >
                  <Icon icon={iconDownload} size="sm" />
                </button>
                <button
                  class="shpd-attachments__action-btn"
                  title={t('attachments.action.rename')}
                  onclick={() => startRename(att)}
                >
                  <Icon icon={iconEdit} size="sm" />
                </button>
                <button
                  class="shpd-attachments__action-btn shpd-attachments__action-btn--danger"
                  title={t('common.delete')}
                  onclick={() => handleDelete(att)}
                >
                  <Icon icon={iconDelete} size="sm" />
                </button>
              </div>
            {/if}
          </div>
        {/each}
      </div>
    {/if}
  {/if}
</div>

<style>
  .shpd-attachments {
    padding: var(--shpd-space-lg);
    min-height: 12.5rem;
    transition: background-color 0.15s;
  }

  .shpd-attachments--dragover {
    background: color-mix(in srgb, var(--shpd-color-primary) 6%, transparent);
    outline: 2px dashed var(--shpd-color-primary-text);
    outline-offset: -4px;
    border-radius: var(--shpd-radius-md);
  }

  .shpd-attachments__file-input {
    display: none;
  }

  .shpd-attachments__toolbar {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-md);
    margin-bottom: var(--shpd-space-md);
  }

  .shpd-attachments__count {
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  /* „Zobrazit náhled“ na pravém konci lišty. */
  .shpd-attachments__toolbar-end {
    margin-left: auto;
  }

  .shpd-attachments__info {
    padding: var(--shpd-space-xl);
    text-align: center;
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-sm);
  }

  .shpd-attachments__loading {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--shpd-space-sm);
    padding: var(--shpd-space-xl);
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-sm);
  }

  .shpd-attachments__empty {
    display: flex;
    align-items: center;
    justify-content: center;
    padding: var(--shpd-space-xl) var(--shpd-space-lg);
  }

  .shpd-attachments__drop-hint {
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-sm);
    text-align: center;
  }

  /* Čekající soubory nového záznamu (#199 D19): nápověda a řádkový seznam —
     náhledy nejsou, soubor ještě není na serveru. */
  .shpd-attachments__pending-hint {
    margin-bottom: var(--shpd-space-md);
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-attachments__pending {
    display: flex;
    flex-direction: column;
    margin: 0;
    padding: 0;
    list-style: none;
    border: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-md);
    background: var(--shpd-color-bg);
  }

  .shpd-attachments__pending-item {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-md);
    min-width: 0;
    padding: var(--shpd-space-sm) var(--shpd-space-md);
  }

  .shpd-attachments__pending-item + .shpd-attachments__pending-item {
    border-top: 1px solid var(--shpd-color-border);
  }

  .shpd-attachments__pending-icon {
    display: inline-flex;
    flex-shrink: 0;
    color: var(--shpd-color-text-secondary);
  }

  .shpd-attachments__pending-name {
    flex: 1;
    min-width: 0;
    font-size: var(--shpd-font-size-sm);
    font-weight: 500;
    color: var(--shpd-color-text);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .shpd-attachments__pending-item .shpd-attachments__size {
    flex-shrink: 0;
  }

  /* Grid of cards */
  .shpd-attachments__grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(10rem, 1fr));
    gap: var(--shpd-space-md);
  }

  .shpd-attachments__card {
    border: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-md);
    overflow: hidden;
    background: var(--shpd-color-bg);
    transition: box-shadow 0.15s;
  }

  .shpd-attachments__card:hover {
    box-shadow: var(--shpd-shadow-md);
  }

  /* Thumbnail area */
  .shpd-attachments__thumb {
    aspect-ratio: 4 / 3;
    background: var(--shpd-color-bg-secondary);
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    overflow: hidden;
    border: none;
    width: 100%;
    padding: 0;
    font: inherit;
  }

  .shpd-attachments__thumb-icon {
    color: var(--shpd-color-text-secondary);
    font-size: 2rem;
  }

  /* Info row */
  .shpd-attachments__info-row {
    padding: var(--shpd-space-sm);
    display: flex;
    flex-direction: column;
    gap: 0.125rem;
    min-width: 0;
  }

  .shpd-attachments__name {
    font-size: var(--shpd-font-size-sm);
    font-weight: 500;
    color: var(--shpd-color-text);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .shpd-attachments__size {
    font-size: var(--shpd-font-size-xs);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-attachments__rename-input {
    font-size: var(--shpd-font-size-sm);
    font-family: var(--shpd-font-family);
    padding: 0.125rem var(--shpd-space-xs);
    border: 1px solid var(--shpd-color-border-focus);
    border-radius: var(--shpd-radius-sm);
    outline: none;
    width: 100%;
    box-sizing: border-box;
  }

  /* Chyba příznaku odeslání je sdílená Notice (#133 D61) — obal dává mezeru. */
  .shpd-attachments__notice {
    margin-bottom: var(--shpd-space-md);
  }

  /* Odeslat s dokladem */
  .shpd-attachments__send {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-xs);
    width: 100%;
    box-sizing: border-box;
    padding: var(--shpd-space-xs) var(--shpd-space-sm);
    border: none;
    border-top: 1px solid var(--shpd-color-border);
    background: none;
    font: inherit;
    font-size: var(--shpd-font-size-xs);
    color: var(--shpd-color-text-secondary);
    cursor: pointer;
    text-align: left;
    transition: background-color 0.12s, color 0.12s;
  }

  .shpd-attachments__send:hover:not(:disabled):not(.shpd-attachments__send--static):not(.shpd-attachments__send--on) {
    background: var(--shpd-color-bg-hover);
    color: var(--shpd-color-text);
  }

  .shpd-attachments__send:disabled {
    cursor: progress;
    opacity: 0.6;
  }

  .shpd-attachments__send--on {
    background: var(--shpd-color-primary-soft);
    color: var(--shpd-color-primary-text);
    font-weight: 500;
  }

  .shpd-attachments__send--on:hover:not(:disabled):not(.shpd-attachments__send--static) {
    background: var(--shpd-color-primary-soft-2);
  }

  .shpd-attachments__send--static {
    cursor: default;
  }

  /* Actions */
  .shpd-attachments__actions {
    display: flex;
    border-top: 1px solid var(--shpd-color-border);
  }

  .shpd-attachments__action-btn {
    flex: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: var(--shpd-space-xs) 0;
    background: none;
    border: none;
    cursor: pointer;
    color: var(--shpd-color-text-secondary);
    transition: background-color 0.12s, color 0.12s;
  }

  .shpd-attachments__action-btn:hover {
    background: var(--shpd-color-bg-hover);
    color: var(--shpd-color-text);
  }

  .shpd-attachments__action-btn--danger:hover {
    color: var(--shpd-color-danger-text);
  }

  .shpd-attachments__action-btn + .shpd-attachments__action-btn {
    border-left: 1px solid var(--shpd-color-border);
  }
</style>
