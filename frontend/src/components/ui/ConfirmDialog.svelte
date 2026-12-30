<script>
  /**
   * Potvrzovací dialog nad Modal — náhrada `window.confirm` (issue #53,
   * fáze 1). V této fázi nasazený jen v FormSubTable; zbývající výskyty
   * `window.confirm` viz tasks/TODO.md.
   *
   * Klávesy: Enter = potvrdit (po otevření má fokus potvrzovací tlačítko,
   * takže Enter je jeho nativní klik — žádný globální listener, který by
   * kolidoval s formulářem pod dialogem), Esc = zrušit (řeší Modal přes
   * modal stack — zavře jen tento dialog, rodičovský zůstane). Karta je
   * `fixedSize` — na hloubce 2 by 480 px po depth-shrinku už nestačilo.
   *
   * Nepovinné `items` (#225 D23) jsou řádky pod textem — co přesně se
   * potvrzením stane; okno je pak smí nést i bez `message`.
   */
  import { tick } from 'svelte';
  import Modal from './Modal.svelte';
  import Button from './Button.svelte';
  import { t } from '../../i18n/index.js';

  let {
    open = false,
    title,
    message = '',
    /** Řádky pod textem — seznam toho, co se potvrzením stane. */
    items = [],
    confirmLabel = t('common.confirm'),
    cancelLabel = t('common.cancel'),
    /** 'primary' | 'danger' — barva potvrzovacího tlačítka. */
    variant = 'primary',
    /** Probíhá potvrzená akce — tlačítka vypnutá, potvrzení se spinnerem. */
    busy = false,
    onConfirm,
    onCancel,
    testid = 'confirm-dialog',
  } = $props();

  const confirmVariant = $derived(variant === 'danger' ? 'danger' : 'primary');

  // Fokus na potvrzovací tlačítko po vykreslení karty — Enter = potvrdit
  // a fokus opustí prvek pod overlayem (jinak by Enter klikl na něj).
  $effect(() => {
    if (!open) return;
    tick().then(() => {
      document
        .querySelector(`[data-testid="${testid}"] [data-testid="confirm-ok"]`)
        ?.focus();
    });
  });

  function handleCancel() {
    if (busy) return;
    onCancel?.();
  }

  function handleConfirm() {
    if (busy) return;
    onConfirm?.();
  }
</script>

<Modal {title} {open} onClose={handleCancel} width="30rem" fixedSize {testid}>
  <div class="shpd-confirm">
    {#if message || items.length === 0}
      <div class="shpd-confirm__message">{message}</div>
    {/if}
    {#if items.length > 0}
      <ul class="shpd-confirm__items" data-testid="confirm-items">
        {#each items as item}
          <li>{item}</li>
        {/each}
      </ul>
    {/if}
  </div>

  {#snippet footer()}
    <Button
      label={cancelLabel}
      variant="secondary"
      disabled={busy}
      onclick={handleCancel}
      testid="confirm-cancel"
    />
    <Button
      label={confirmLabel}
      variant={confirmVariant}
      loading={busy}
      disabled={busy}
      onclick={handleConfirm}
      testid="confirm-ok"
    />
  {/snippet}
</Modal>

<style>
  .shpd-confirm {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-sm);
  }

  .shpd-confirm__items {
    margin: 0;
    padding-left: var(--shpd-space-lg);
    list-style: disc;
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-xs);
    font-size: var(--shpd-font-size-base);
    color: var(--shpd-color-text);
    line-height: 1.5;
  }

  .shpd-confirm__message {
    font-size: var(--shpd-font-size-base);
    color: var(--shpd-color-text);
    line-height: 1.5;
    white-space: pre-line;
  }
</style>
