<script>
  // Výsledek úhrady (#222 U39) — místo řádků prodeje: zaplacená částka,
  // u hotovosti přijato a vrátit, číslo prodejky a Nový prodej. Tlačítka
  // s položkami zůstávají v provozu: první položka rovnou začne nový prodej.
  //
  // Přijato a vrátit zná jen okno, které platilo (přijatá hotovost se
  // neukládá) — po obnovení stránky tu nejsou.
  //
  // Props:
  //   result    výsledek úhrady (saleSync.js `paidResult`), nebo `null` = načítá se
  //   currency  měna kasy
  //   onNext    Nový prodej
  //   children  další akce výsledku (tisk účtenky)
  import Button from '../../components/ui/Button.svelte';
  import Icon from '../../components/ui/Icon.svelte';
  import { iconSuccess } from '../../icons.js';
  import { t } from '../../i18n/index.js';
  import { formatTotal } from './display.js';

  let { result = null, currency = '', onNext, children = undefined } = $props();

  let change = $derived(
    result !== null && result.receivedMinor !== null && result.receivedMinor >= result.amountMinor
      ? result.receivedMinor - result.amountMinor
      : null,
  );
</script>

{#if result === null}
  <p class="shpd-pos-result__loading" role="status" data-testid="pos-result-loading">{t('posApp.result.loading')}</p>
{:else}
  <div class="shpd-pos-result" data-testid="pos-result" data-doc={result.docId} data-method={result.method}>
    <p class="shpd-pos-result__title">
      <span class="shpd-pos-result__icon"><Icon icon={iconSuccess} /></span>
      {t(`posApp.result.paid.${result.method === 'card' ? 'card' : 'cash'}`)}
    </p>
    <p class="shpd-pos-result__amount" data-testid="pos-result-amount">{formatTotal(result.amountMinor, currency)}</p>

    <dl class="shpd-pos-result__list">
      {#if change !== null}
        <div class="shpd-pos-result__line">
          <dt>{t('posApp.pay.received')}</dt>
          <dd data-testid="pos-result-received">{formatTotal(result.receivedMinor, currency)}</dd>
        </div>
        <div class="shpd-pos-result__line shpd-pos-result__line--strong">
          <dt>{t('posApp.pay.change')}</dt>
          <dd data-testid="pos-result-change">{formatTotal(change, currency)}</dd>
        </div>
      {/if}
      <div class="shpd-pos-result__line">
        <dt>{t('posApp.result.receipt')}</dt>
        <dd data-testid="pos-result-number">{result.docNumber ?? '—'}</dd>
      </div>
    </dl>

    <div class="shpd-pos-result__actions">
      {@render children?.()}
      <Button label={t('posApp.result.next')} onclick={onNext} testid="pos-result-next" />
    </div>
    <p class="shpd-pos-result__hint">{t('posApp.result.hint')}</p>
  </div>
{/if}

<style>
  .shpd-pos-result {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-sm);
    padding: var(--shpd-space-md);
  }

  .shpd-pos-result__title {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-sm);
    margin: 0;
    font-size: var(--shpd-font-size-heading);
    font-weight: var(--shpd-font-weight-strong);
  }

  .shpd-pos-result__icon {
    color: var(--shpd-color-success-text);
  }

  .shpd-pos-result__amount {
    margin: 0;
    font-size: 1.75rem;
    font-weight: var(--shpd-font-weight-strong);
    font-variant-numeric: tabular-nums;
    line-height: 1.2;
  }

  .shpd-pos-result__list {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-xs);
    margin: 0;
  }

  .shpd-pos-result__line {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: var(--shpd-space-md);
    font-size: var(--shpd-font-size-body);
  }

  .shpd-pos-result__line dt {
    color: var(--shpd-color-text-secondary);
  }

  .shpd-pos-result__line dd {
    margin: 0;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }

  .shpd-pos-result__line--strong dd {
    font-size: var(--shpd-font-size-heading);
    font-weight: var(--shpd-font-weight-strong);
  }

  .shpd-pos-result__actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--shpd-space-sm);
    margin-top: var(--shpd-space-sm);
  }

  .shpd-pos-result__hint,
  .shpd-pos-result__loading {
    margin: 0;
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-meta);
  }

  .shpd-pos-result__loading {
    padding: var(--shpd-space-md);
    font-size: var(--shpd-font-size-body);
  }
</style>
