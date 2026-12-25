<script>
  // Zobrazit účtenku (#222 U46) — náhled účtenky prodejky ve výsledku úhrady
  // i v dnešních prodejích, v prohlížeči i v nativní aplikaci. Účtenku ze
  // struktury kreslí sdílená `ReceiptView`; tady je jen načtení a obal.
  // Tisk z náhledu dostává načtenou účtenku — tiskne se, co je vidět.
  //
  // Vzniká s otevřením (`{#if}` u volajícího) a načte se sám. Účtenka, která
  // se nenačte, prodej nemění — je zaplacený dál.
  //
  // Props:
  //   number     číslo prodejky do titulku (nemusí být)
  //   width      šířka účtenky v mm z nastavení kasy
  //   load       () → odpověď `fetchReceipt()`
  //   canPrint   umí stránka účtenku vytisknout (tiskárna, nebo dialog prohlížeče)?
  //   printing   právě se tiskne
  //   onPrint    (receipt) vytisknout zobrazenou účtenku
  //   onExpired  přihlášení vypršelo
  //   onClose
  import Button from '../../components/ui/Button.svelte';
  import Modal from '../../components/ui/Modal.svelte';
  import Notice from '../../components/ui/Notice.svelte';
  import ReceiptView from '../../components/receipt/ReceiptView.svelte';
  import { t } from '../../i18n/index.js';
  import { iconPrint } from '../../icons.js';
  import { receiptFromResponse } from '../../utils/receiptRows.js';

  let { number = null, width = 80, load, canPrint = false, printing = false, onPrint, onExpired, onClose } = $props();

  let state = $state.raw({ status: 'loading', receipt: null });
  let seq = 0;

  async function refresh() {
    const mine = ++seq;
    state = { status: 'loading', receipt: null };
    let envelope;
    try {
      envelope = await load();
    } catch {
      envelope = { success: false };
    }
    if (mine !== seq) return;
    const next = receiptFromResponse(envelope);
    if (next.status === 'expired') {
      onExpired?.();
      return;
    }
    state = next;
  }

  refresh();

  let warnings = $derived(
    (state.receipt?.warnings ?? []).map((warning) => String(warning?.text ?? '')).filter((text) => text !== ''),
  );
</script>

<Modal
  title={number ? t('posApp.receipt.titleNumber', { number }) : t('posApp.receipt.title')}
  open={true}
  {onClose}
  width="30rem"
  testid="pos-receipt-dialog"
>
  <div class="shpd-pos-receipt" data-status={state.status}>
    {#if state.status === 'loading'}
      <p class="shpd-pos-receipt__hint" role="status">{t('common.loading')}</p>
    {:else if state.status === 'unavailable'}
      <Notice tone="warning" data-testid="pos-receipt-unavailable">{t('posApp.receipt.unavailable')}</Notice>
    {:else if state.status === 'failed'}
      <Notice tone="warning" data-testid="pos-receipt-failed">
        <p class="shpd-pos-receipt__text">{t('posApp.receipt.failed')}</p>
        <Button label={t('posApp.failed.retry')} variant="secondary" size="sm" onclick={refresh} testid="pos-receipt-retry" />
      </Notice>
    {:else}
      {#if warnings.length > 0}
        <Notice tone="warning" items={warnings} data-testid="pos-receipt-warnings" />
      {/if}
      <div class="shpd-pos-receipt__desk">
        <div class="shpd-pos-receipt__paper">
          <ReceiptView receipt={state.receipt} {width} />
        </div>
      </div>
    {/if}
  </div>

  {#snippet footer()}
    {#if canPrint && state.status === 'ready'}
      <Button label={t('posApp.result.print')} icon={iconPrint} loading={printing} onclick={() => onPrint?.(state.receipt)} testid="pos-receipt-print" />
    {/if}
    <Button label={t('common.close')} variant="secondary" dismiss onclick={onClose} testid="pos-receipt-close" />
  {/snippet}
</Modal>

<style>
  .shpd-pos-receipt {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-sm);
  }

  .shpd-pos-receipt__hint,
  .shpd-pos-receipt__text {
    margin: 0;
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-body);
  }

  .shpd-pos-receipt__text {
    margin-bottom: var(--shpd-space-sm);
    color: inherit;
  }

  /* Papír na podložce: účtenka je bílá i v tmavém vzhledu, podložka ji
     oddělí od karty dialogu. Širší účtenka než dialog (telefon) se posouvá. */
  .shpd-pos-receipt__desk {
    display: flex;
    padding: var(--shpd-space-md);
    overflow-x: auto;
    border-radius: var(--shpd-radius-md);
    background-color: var(--shpd-color-bg-secondary);
  }

  /* Na obrazovce o čtvrtinu větší než na papíře — čte se z odstupu. */
  .shpd-pos-receipt__paper {
    flex: none;
    margin: 0 auto;
    box-shadow: var(--shpd-shadow-md);
    zoom: 1.25;
  }
</style>
