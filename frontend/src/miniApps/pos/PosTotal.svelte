<script>
  // Celkem a hlavní akce prodeje (#222 U21, U27, U28) — vždy vidět. Úhrada
  // přijde dalším taskem: Zaplatit je zatím neaktivní.
  //
  // Props:
  //   total     celkem v haléřích (místní, předběžné — po uložení ze serveru)
  //   currency  měna kasy
  //   status    stav uložení: saved | saving | unsaved | readOnly | rejected
  //   empty     prodej nemá řádky
  //   onCancel  Zrušit prodej
  import Button from '../../components/ui/Button.svelte';
  import { t } from '../../i18n/index.js';
  import { formatTotal } from './display.js';

  let { total = 0, currency = '', status = 'saved', empty = true, onCancel } = $props();

  let unsaved = $derived(status === 'unsaved' || status === 'readOnly' || status === 'rejected');
  let statusText = $derived.by(() => {
    if (status === 'saving') return t('posApp.status.saving');
    if (status === 'unsaved') return t('posApp.status.unsaved');
    if (unsaved) return t('posApp.status.notSaved');
    return empty ? '' : t('posApp.status.saved');
  });
</script>

<div class="shpd-pos-total" data-testid="pos-total">
  <div class="shpd-pos-total__line">
    <span class="shpd-pos-total__label">{t('posApp.total.label')}</span>
    <span class="shpd-pos-total__amount" data-testid="pos-total-amount">{formatTotal(total, currency)}</span>
  </div>
  <div class="shpd-pos-total__actions">
    <span class="shpd-pos-total__status" class:shpd-pos-total__status--unsaved={unsaved} role="status" data-testid="pos-save-status" data-status={status}>
      {statusText}
    </span>
    <Button label={t('posApp.cancel.action')} variant="secondary" disabled={empty} onclick={onCancel} testid="pos-cancel-sale" />
    <!-- Úhrada přijde dalším taskem (U28). -->
    <Button label={t('posApp.total.pay')} disabled testid="pos-pay" />
  </div>
</div>

<style>
  .shpd-pos-total {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-sm);
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    background-color: var(--shpd-color-bg);
    border-top: 1px solid var(--shpd-color-border);
  }

  .shpd-pos-total__line {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: var(--shpd-space-md);
  }

  .shpd-pos-total__label {
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-heading);
  }

  .shpd-pos-total__amount {
    font-size: 1.75rem;
    font-weight: var(--shpd-font-weight-strong);
    font-variant-numeric: tabular-nums;
    line-height: 1.2;
    white-space: nowrap;
  }

  .shpd-pos-total__actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: flex-end;
    gap: var(--shpd-space-sm);
  }

  .shpd-pos-total__status {
    flex: 1;
    min-width: 0;
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-meta);
  }

  .shpd-pos-total__status--unsaved {
    color: var(--shpd-color-warning-text);
    font-weight: var(--shpd-font-weight-strong);
  }
</style>
