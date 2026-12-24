<script>
  // Úprava řádku prodeje (#222 U20): množství, cena (jen kdo ji smí měnit)
  // a Odebrat. Jedna číselná klávesnice, přepínač říká, co se zadává.
  // Vzniká s úpravou (`{#key}` u volajícího) — hodnoty bere z řádku při
  // otevření a obnova prodeje na pozadí je rozepsané nepřepíše.
  //
  // Props:
  //   row         upravovaný řádek (saleRows.js)
  //   allowPrice  smí obsluha měnit cenu
  //   currency    měna kasy
  //   onConfirm   dostane `{quantity, price}` — tisíciny a haléře
  //   onRemove
  //   onClose
  import Button from '../../components/ui/Button.svelte';
  import Modal from '../../components/ui/Modal.svelte';
  import NumberPad from '../../components/ui/NumberPad.svelte';
  import SegmentedControl from '../../components/ui/SegmentedControl.svelte';
  import { t } from '../../i18n/index.js';
  import { formatPrice, formatQuantityUnit, formatTotal } from './display.js';
  import { amountMinor, parsePrice, parseQuantity, scaledToInput } from './money.js';

  let { row, allowPrice = false, currency = '', onConfirm, onRemove, onClose } = $props();

  // svelte-ignore state_referenced_locally
  let quantityText = $state(scaledToInput(row.quantity, 3));
  // svelte-ignore state_referenced_locally
  let priceText = $state(scaledToInput(row.price, 2));
  let field = $state('quantity');
  let pad = $state(null);

  // svelte-ignore state_referenced_locally
  const { text, unit } = row;

  let quantity = $derived(parseQuantity(quantityText));
  let price = $derived(parsePrice(priceText));
  let valid = $derived(quantity !== null && price !== null);

  let fields = $derived([
    { value: 'quantity', label: `${t('posApp.field.quantity')}: ${quantity === null ? '—' : formatQuantityUnit(quantity, unit)}` },
    { value: 'price', label: `${t('posApp.field.price')}: ${price === null ? '—' : formatPrice(price)}` },
  ]);

  function confirm() {
    if (!valid) return;
    onConfirm?.({ quantity, price });
  }

  $effect(() => {
    document.activeElement?.blur?.();
  });
</script>

<Modal title={text} open={true} {onClose} width="22rem" fixedSize testid="pos-row-dialog" onKeydown={(event) => pad?.handleKey(event)}>
  <div class="shpd-pos-rowedit">
    {#if allowPrice}
      <SegmentedControl options={fields} bind:value={field} label={t('posApp.rowEdit.field')} data-testid="pos-row-field" />
    {/if}

    {#key field}
      {#if field === 'price'}
        <NumberPad
          bind:this={pad}
          bind:value={priceText}
          decimals={2}
          maxIntegerDigits={7}
          unit={currency}
          label={t('posApp.field.price')}
          invalid={priceText !== '' && price === null}
          onSubmit={confirm}
        />
      {:else}
        <NumberPad
          bind:this={pad}
          bind:value={quantityText}
          decimals={3}
          maxIntegerDigits={5}
          {unit}
          label={t('posApp.field.quantity')}
          invalid={quantityText !== '' && quantity === null}
          onSubmit={confirm}
        />
      {/if}
    {/key}

    <p class="shpd-pos-rowedit__amount" data-testid="pos-row-dialog-amount">
      {#if valid}
        {formatQuantityUnit(quantity, unit)} × {formatPrice(price)} = <strong>{formatTotal(amountMinor(quantity, price), currency)}</strong>
      {:else}
        {t('posApp.rowEdit.invalid')}
      {/if}
    </p>
  </div>

  {#snippet footer()}
    <Button label={t('posApp.rowEdit.remove')} variant="danger" onclick={onRemove} testid="pos-row-remove" />
    <Button label={t('common.cancel')} variant="secondary" dismiss onclick={onClose} testid="pos-row-cancel" />
    <Button label={t('posApp.rowEdit.save')} disabled={!valid} onclick={confirm} testid="pos-row-save" />
  {/snippet}
</Modal>

<style>
  .shpd-pos-rowedit {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
  }

  .shpd-pos-rowedit__amount {
    margin: 0;
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-body);
    font-variant-numeric: tabular-nums;
    text-align: right;
  }

  .shpd-pos-rowedit__amount strong {
    color: var(--shpd-color-text);
    font-weight: var(--shpd-font-weight-strong);
  }
</style>
