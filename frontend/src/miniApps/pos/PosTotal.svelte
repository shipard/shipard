<script>
  // Celkem a hlavní akce prodeje (#222 U21, U27–U29) — vždy vidět.
  //
  // Cesta k úhradě (U29): kasa s tlačítky úhrady má přímo Hotově a Kartou
  // podle svého nastavení, kasa bez nich má Zaplatit — a stejně funguje
  // klepnutí na částku. Kartou, kterou kasa přijímá, ale platit jí nejde,
  // je neaktivní; důvod řekne obrazovka úhrady.
  //
  // Props:
  //   total      celkem v haléřích (místní, předběžné — po uložení ze serveru);
  //              u dokončeného prodeje zaplacená částka
  //   currency   měna kasy
  //   status     stav uložení: saved | saving | unsaved | readOnly | rejected
  //   empty      prodej nemá řádky
  //   done       prodej je dokončený — akce prodeje tu nejsou
  //   methods    způsoby úhrady kasy (payment.js `paymentMethods()`)
  //   buttons    kasa má tlačítka úhrady (Hotově / Kartou místo Zaplatit)
  //   payable    prodej teď jde platit (není prázdný, odmítnutý ani jen ke čtení)
  //   onPay      (method|null) — `null` = způsob vybere obrazovka úhrady
  //   onCancel   Zrušit prodej
  import Button from '../../components/ui/Button.svelte';
  import { t } from '../../i18n/index.js';
  import { formatTotal } from './display.js';

  let {
    total = 0,
    currency = '',
    status = 'saved',
    empty = true,
    done = false,
    methods = [],
    buttons = false,
    payable = false,
    onPay,
    onCancel,
  } = $props();

  let unsaved = $derived(status === 'unsaved' || status === 'readOnly' || status === 'rejected');
  let statusText = $derived.by(() => {
    if (done) return '';
    if (status === 'saving') return t('posApp.status.saving');
    if (status === 'unsaved') return t('posApp.status.unsaved');
    if (unsaved) return t('posApp.status.notSaved');
    return empty ? '' : t('posApp.status.saved');
  });
</script>

<div class="shpd-pos-total" data-testid="pos-total">
  <div class="shpd-pos-total__line">
    <span class="shpd-pos-total__label">{done ? t('posApp.total.paid') : t('posApp.total.label')}</span>
    {#if payable}
      <button type="button" class="shpd-pos-total__amount shpd-pos-total__amount--action" onclick={() => onPay?.(null)} title={t('posApp.total.pay')} data-testid="pos-total-amount">
        {formatTotal(total, currency)}
      </button>
    {:else}
      <span class="shpd-pos-total__amount" data-testid="pos-total-amount">{formatTotal(total, currency)}</span>
    {/if}
  </div>
  {#if !done}
    <div class="shpd-pos-total__actions">
      <span class="shpd-pos-total__status" class:shpd-pos-total__status--unsaved={unsaved} role="status" data-testid="pos-save-status" data-status={status}>
        {statusText}
      </span>
      <Button label={t('posApp.cancel.action')} variant="secondary" disabled={empty} onclick={onCancel} testid="pos-cancel-sale" />
      {#if buttons && methods.length > 0}
        {#each methods as entry (entry.method)}
          <Button
            label={t(`posApp.pay.${entry.method}`)}
            disabled={!payable || !entry.enabled}
            onclick={() => onPay?.(entry.method)}
            testid={`pos-pay-${entry.method}`}
          />
        {/each}
      {:else}
        <Button label={t('posApp.total.pay')} disabled={!payable} onclick={() => onPay?.(null)} testid="pos-pay" />
      {/if}
    </div>
  {/if}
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

  /* Klepnutí na částku vede k úhradě (U29) — vypadá jako částka, ne jako tlačítko. */
  .shpd-pos-total__amount--action {
    padding: 0;
    color: inherit;
    font-family: inherit;
    background: transparent;
    border: 0;
    cursor: pointer;
    touch-action: manipulation;
  }

  .shpd-pos-total__amount--action:focus-visible {
    outline: 2px solid var(--shpd-color-border-focus);
    outline-offset: 2px;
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
