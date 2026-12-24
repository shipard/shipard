<script>
  // Obrazovka úhrady (#222 U29–U34): částka k úhradě, způsob, který jde
  // přepnout, u hotovosti nepovinné Přijato s rychlými bankovkami a kolik
  // vrátit. Potvrzuje se tlačítkem Zaplaceno; Zpět vrátí prodej beze změny.
  //
  // Po odeslání je úhrada zamčená, dokud není znám výsledek (U34) — dialog
  // nejde zavřít a říká, co se děje. Stav i přechody drží volající
  // (payment.js); komponenta je jen kreslí.
  //
  // Props:
  //   pay        stav úhrady (payment.js)
  //   methods    způsoby úhrady kasy s částkami (paymentMethods())
  //   currency   měna kasy
  //   notes      rychlé bankovky měny kasy (celé jednotky)
  //   ready      prodej je uložený a jde platit; jinak se čeká na uložení
  //   confirmable jde stisknout Zaplaceno
  //   onMethod   (method)
  //   onReceived (text)
  //   onConfirm  Zaplaceno
  //   onClose    Zpět
  import Button from '../../components/ui/Button.svelte';
  import Modal from '../../components/ui/Modal.svelte';
  import Notice from '../../components/ui/Notice.svelte';
  import NumberPad from '../../components/ui/NumberPad.svelte';
  import { t } from '../../i18n/index.js';
  import { formatNote, formatTotal } from './display.js';
  import { scaledToInput } from './money.js';
  import {
    METHOD_CASH,
    PAY_FAILED,
    PAY_SENDING,
    PAY_VERIFYING,
    changeDue,
    chosen,
    isLocked,
    quickNotes,
    receivedTooLow,
  } from './payment.js';

  let { pay, methods = [], currency = '', notes = [], ready = false, confirmable = false, onMethod, onReceived, onConfirm, onClose } = $props();

  let pad = $state(null);
  // Rychlá bankovka hodnotu nastaví celou — klávesnice pak začíná znovu.
  let padSeq = $state(0);

  let locked = $derived(isLocked(pay));
  let method = $derived(chosen(pay, methods));
  let payable = $derived(method?.minor ?? null);
  let isCash = $derived(pay.method === METHOD_CASH);
  let change = $derived(changeDue(pay, payable));
  let tooLow = $derived(receivedTooLow(pay, payable));
  let quick = $derived(isCash ? quickNotes(notes, payable) : []);

  function pickNote(minor) {
    onReceived?.(scaledToInput(minor, 2));
    padSeq += 1;
  }

  function confirm() {
    if (confirmable) onConfirm?.();
  }

  function close() {
    if (!locked) onClose?.();
  }

  // Fokus zůstal na tlačítku pod dialogem — mezerník by ho stiskl znovu.
  $effect(() => {
    document.activeElement?.blur?.();
  });
</script>

<Modal
  title={t('posApp.pay.title')}
  open={true}
  onClose={close}
  width="24rem"
  fixedSize
  testid="pos-pay-dialog"
  onKeydown={(event) => {
    if (locked) return;
    if (isCash) {
      pad?.handleKey(event);
    } else if (event.key === 'Enter') {
      event.preventDefault();
      confirm();
    }
  }}
>
  <div class="shpd-pos-pay" data-phase={pay.phase} data-method={pay.method}>
    {#if methods.length > 1}
      <div class="shpd-pos-pay__methods" role="group" aria-label={t('posApp.pay.method')}>
        {#each methods as entry (entry.method)}
          <button
            type="button"
            class="shpd-pos-pay__method"
            class:shpd-pos-pay__method--active={entry.method === pay.method}
            aria-pressed={entry.method === pay.method}
            disabled={locked || !entry.enabled}
            onclick={() => onMethod?.(entry.method)}
            data-testid={`pos-pay-method-${entry.method}`}
          >
            {t(`posApp.pay.${entry.method}`)}
          </button>
        {/each}
      </div>
    {/if}
    {#each methods.filter((entry) => !entry.enabled && entry.reason) as entry (entry.method)}
      <p class="shpd-pos-pay__hint" data-testid={`pos-pay-reason-${entry.method}`}>{entry.reason}</p>
    {/each}

    <div class="shpd-pos-pay__amount">
      <span class="shpd-pos-pay__label">{t('posApp.pay.due')}</span>
      <span class="shpd-pos-pay__value" data-testid="pos-pay-amount">
        {payable === null ? '…' : formatTotal(payable, currency)}
      </span>
    </div>

    {#if locked}
      <p class="shpd-pos-pay__progress" role="status" data-testid="pos-pay-progress">
        {pay.phase === PAY_VERIFYING ? t('posApp.pay.verifying') : t('posApp.pay.sending')}
      </p>
      {#if pay.phase === PAY_VERIFYING}
        <p class="shpd-pos-pay__hint">{t('posApp.pay.verifyingHint')}</p>
      {/if}
    {:else}
      {#if pay.phase === PAY_FAILED}
        <Notice tone="danger" title={t('posApp.pay.failed.title')} data-testid="pos-pay-failed">
          {t(`posApp.pay.failed.${pay.problem === 'readOnly' ? 'readOnly' : 'server'}`)}
        </Notice>
      {/if}
      {#if !ready}
        <p class="shpd-pos-pay__progress" role="status" data-testid="pos-pay-saving">{t('posApp.pay.saving')}</p>
      {/if}

      {#if isCash}
        {#key padSeq}
          <NumberPad
            bind:this={pad}
            decimals={2}
            maxIntegerDigits={7}
            unit={currency}
            label={t('posApp.pay.received')}
            invalid={tooLow}
            onSubmit={confirm}
            testid="pos-pay-pad"
            bind:value={() => pay.received, (text) => onReceived?.(text)}
          />
        {/key}
        {#if quick.length > 0}
          <div class="shpd-pos-pay__notes" role="group" aria-label={t('posApp.pay.notes')}>
            {#each quick as minor (minor)}
              <Button label={formatNote(minor)} variant="secondary" onclick={() => pickNote(minor)} testid={`pos-pay-note-${minor}`} />
            {/each}
          </div>
        {/if}
        <div class="shpd-pos-pay__change" class:shpd-pos-pay__change--low={tooLow}>
          <span class="shpd-pos-pay__label">{tooLow ? t('posApp.pay.tooLow') : t('posApp.pay.change')}</span>
          <span class="shpd-pos-pay__change-value" data-testid="pos-pay-change">
            {change === null ? '—' : formatTotal(change, currency)}
          </span>
        </div>
        <p class="shpd-pos-pay__hint">{t('posApp.pay.receivedHint')}</p>
      {:else}
        <Notice tone="info" data-testid="pos-pay-card-reminder">{t('posApp.pay.cardReminder')}</Notice>
      {/if}
    {/if}
  </div>

  {#snippet footer()}
    <Button label={t('posApp.pay.back')} variant="secondary" dismiss disabled={locked} onclick={close} testid="pos-pay-back" />
    <Button
      label={pay.phase === PAY_FAILED ? t('posApp.pay.retry') : t('posApp.pay.confirm')}
      disabled={!confirmable}
      loading={pay.phase === PAY_SENDING}
      onclick={confirm}
      testid="pos-pay-confirm"
    />
  {/snippet}
</Modal>

<style>
  .shpd-pos-pay {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
  }

  .shpd-pos-pay__methods {
    display: flex;
    gap: var(--shpd-space-xs);
  }

  .shpd-pos-pay__method {
    flex: 1;
    min-height: 3rem;
    padding: 0 var(--shpd-space-md);
    color: var(--shpd-color-text);
    font: inherit;
    font-size: var(--shpd-font-size-body);
    background-color: var(--shpd-color-bg);
    border: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-md);
    cursor: pointer;
    touch-action: manipulation;
  }

  .shpd-pos-pay__method:focus-visible {
    outline: 2px solid var(--shpd-color-border-focus);
    outline-offset: 2px;
  }

  .shpd-pos-pay__method--active {
    color: var(--shpd-color-text-on-fill);
    font-weight: var(--shpd-font-weight-strong);
    background-color: var(--shpd-color-primary);
    border-color: var(--shpd-color-primary);
  }

  .shpd-pos-pay__method:disabled {
    color: var(--shpd-color-text-secondary);
    cursor: default;
    opacity: 0.6;
  }

  .shpd-pos-pay__amount,
  .shpd-pos-pay__change {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: var(--shpd-space-md);
  }

  .shpd-pos-pay__label {
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-body);
  }

  .shpd-pos-pay__value {
    font-size: 1.75rem;
    font-weight: var(--shpd-font-weight-strong);
    font-variant-numeric: tabular-nums;
    line-height: 1.2;
    white-space: nowrap;
  }

  .shpd-pos-pay__change-value {
    min-height: 1.5rem;
    font-size: var(--shpd-font-size-heading);
    font-weight: var(--shpd-font-weight-strong);
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }

  .shpd-pos-pay__change--low .shpd-pos-pay__label {
    color: var(--shpd-color-danger-text);
  }

  /* Bankovky jsou nejvýš čtyři (MAX_QUICK_NOTES) — jedna řada stejně širokých tlačítek. */
  .shpd-pos-pay__notes {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: var(--shpd-space-xs);
  }

  .shpd-pos-pay__hint {
    margin: 0;
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-meta);
  }

  .shpd-pos-pay__progress {
    margin: 0;
    font-size: var(--shpd-font-size-body);
    font-weight: var(--shpd-font-weight-strong);
  }
</style>
