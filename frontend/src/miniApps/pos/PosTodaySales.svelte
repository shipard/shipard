<script>
  // Dnešní prodeje kasy (#222 U42) — dokončené prodeje této kasy za dnešek
  // se stavem prodejky. Jen čte: stornuje se v Shipardu, kam vede Otevřít
  // v Shipardu (nové okno). Součty dne tu nejsou — to bude uzávěrka.
  //
  // Vzniká s otevřením (`{#if}` u volajícího) a načte se sama.
  //
  // Props:
  //   load       () → odpověď operace `sales`
  //   currency   měna kasy
  //   canPrint   umí stránka účtenku vytisknout (tiskárna, nebo dialog prohlížeče)?
  //   printing   právě se tiskne (tlačítka tisku čekají)
  //   onPrint    (sale) vytisknout účtenku
  //   onShow     (sale) zobrazit účtenku (U46) — i stornované prodejky (U52)
  //   onOpen     (docId) otevřít prodejku v Shipardu
  //   onExpired  přihlášení vypršelo
  //   onClose
  import Badge from '../../components/ui/Badge.svelte';
  import Button from '../../components/ui/Button.svelte';
  import Modal from '../../components/ui/Modal.svelte';
  import Notice from '../../components/ui/Notice.svelte';
  import { t } from '../../i18n/index.js';
  import { iconOpenExternal, iconPreview, iconPrint } from '../../icons.js';
  import { formatTotal } from './display.js';
  import { canOpenSale, hasReceipt, receiptBadge, salesFromResponse } from './todaySales.js';

  let { load, currency = '', canPrint = false, printing = false, onPrint, onShow, onOpen, onExpired, onClose } = $props();

  let state = $state.raw({ status: 'loading', sales: [], more: false });
  let seq = 0;

  async function refresh() {
    const mine = ++seq;
    state = { ...state, status: 'loading' };
    let envelope;
    try {
      envelope = await load();
    } catch {
      envelope = { success: false };
    }
    if (mine !== seq) return;
    const next = salesFromResponse(envelope);
    if (next.status === 'expired') {
      onExpired?.();
      return;
    }
    state = next;
  }

  refresh();
</script>

<Modal title={t('posApp.today.title')} open={true} {onClose} width="36rem" testid="pos-today-dialog">
  <div class="shpd-pos-today" data-status={state.status}>
    {#if state.status === 'failed'}
      <Notice tone="warning" data-testid="pos-today-failed">
        <p class="shpd-pos-today__text">{t('posApp.today.failed')}</p>
        <Button label={t('posApp.failed.retry')} variant="secondary" size="sm" onclick={refresh} testid="pos-today-retry" />
      </Notice>
    {:else if state.status === 'loading' && state.sales.length === 0}
      <p class="shpd-pos-today__hint" role="status">{t('common.loading')}</p>
    {:else if state.sales.length === 0}
      <p class="shpd-pos-today__hint" data-testid="pos-today-empty">{t('posApp.today.empty')}</p>
    {:else}
      <ul class="shpd-pos-today__list" data-testid="pos-today-list">
        {#each state.sales as sale (sale.uuid)}
          {@const badge = receiptBadge(sale)}
          <li class="shpd-pos-today__item" data-testid="pos-today-sale" data-receipt={sale.receipt} data-doc={sale.docId ?? ''} data-method={sale.method}>
            <div class="shpd-pos-today__main">
              <span class="shpd-pos-today__time">{sale.time}</span>
              <span class="shpd-pos-today__number" data-testid="pos-today-number">{sale.docNumber ?? '—'}</span>
              {#if badge !== null}
                <Badge style={badge} label={t(`posApp.today.receipt.${sale.receipt}`)} />
              {/if}
              <span class="shpd-pos-today__amount" class:shpd-pos-today__amount--void={sale.receipt !== 'ok'} data-testid="pos-today-amount">
                {formatTotal(sale.amountMinor, currency)}
              </span>
            </div>
            <div class="shpd-pos-today__more">
              <span class="shpd-pos-today__method">{t(`posApp.pay.${sale.method}`)}</span>
              <span class="shpd-pos-today__actions">
                {#if hasReceipt(sale)}
                  <Button
                    label={t('posApp.receipt.show')}
                    icon={iconPreview}
                    variant="secondary"
                    size="sm"
                    onclick={() => onShow?.(sale)}
                    testid="pos-today-receipt"
                  />
                {/if}
                {#if canPrint && hasReceipt(sale)}
                  <Button
                    label={t('posApp.result.print')}
                    icon={iconPrint}
                    variant="secondary"
                    size="sm"
                    disabled={printing}
                    onclick={() => onPrint?.(sale)}
                    testid="pos-today-print"
                  />
                {/if}
                {#if canOpenSale(sale)}
                  <Button
                    label={t('posApp.today.openRecord')}
                    icon={iconOpenExternal}
                    variant="secondary"
                    size="sm"
                    onclick={() => onOpen?.(sale.docId)}
                    testid="pos-today-open"
                  />
                {/if}
              </span>
            </div>
          </li>
        {/each}
      </ul>
      {#if state.more}
        <p class="shpd-pos-today__hint" data-testid="pos-today-more">{t('posApp.today.more', { count: state.sales.length })}</p>
      {/if}
    {/if}
    <p class="shpd-pos-today__hint">{t('posApp.today.hint')}</p>
  </div>

  {#snippet footer()}
    <Button label={t('common.close')} variant="secondary" dismiss onclick={onClose} testid="pos-today-close" />
  {/snippet}
</Modal>

<style>
  .shpd-pos-today {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-sm);
  }

  .shpd-pos-today__hint,
  .shpd-pos-today__text {
    margin: 0;
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-meta);
  }

  .shpd-pos-today__text {
    margin-bottom: var(--shpd-space-sm);
    color: inherit;
    font-size: var(--shpd-font-size-body);
  }

  .shpd-pos-today__list {
    display: flex;
    flex-direction: column;
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .shpd-pos-today__item {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-xs);
    padding: var(--shpd-space-sm) 0;
    border-bottom: 1px solid var(--shpd-color-border);
  }

  .shpd-pos-today__item:last-child {
    border-bottom: 0;
  }

  .shpd-pos-today__main,
  .shpd-pos-today__more {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-sm);
    min-width: 0;
  }

  .shpd-pos-today__time {
    color: var(--shpd-color-text-secondary);
    font-variant-numeric: tabular-nums;
  }

  .shpd-pos-today__number {
    min-width: 0;
    overflow: hidden;
    font-weight: var(--shpd-font-weight-strong);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .shpd-pos-today__amount {
    margin-left: auto;
    font-weight: var(--shpd-font-weight-strong);
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }

  /* Prodejka, která neplatí (storno, koš): částka se do dne nepočítá. */
  .shpd-pos-today__amount--void {
    color: var(--shpd-color-text-secondary);
    font-weight: var(--shpd-font-weight-normal);
    text-decoration: line-through;
  }

  .shpd-pos-today__method {
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-meta);
  }

  .shpd-pos-today__actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: var(--shpd-space-xs);
    margin-left: auto;
  }
</style>
