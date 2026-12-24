<script>
  // Dotaz tlačítka kasy na množství nebo cenu (#222 U19, U27) — číselná
  // klávesnice na obrazovce, hardwarová funguje také (Enter potvrdí).
  // Vzniká s dotazem (`{#if}` u volajícího), takže každý dotaz začíná čistý.
  //
  // Props:
  //   button     tlačítko kasy, na které obsluha klepla
  //   kind       'quantity' | 'price'
  //   currency   měna kasy (na displeji u ceny)
  //   onConfirm  dostane množství v tisícinách, nebo cenu v haléřích
  //   onClose
  import Button from '../../components/ui/Button.svelte';
  import Modal from '../../components/ui/Modal.svelte';
  import NumberPad from '../../components/ui/NumberPad.svelte';
  import { t } from '../../i18n/index.js';
  import { formatPrice } from './display.js';
  import { parsePrice, parseQuantity, scaledToInput, toMinor } from './money.js';

  let { button, kind, currency = '', onConfirm, onClose } = $props();

  const isQuantity = kind === 'quantity';
  const itemPrice = toMinor(button.price);

  // Množství se zadává vždy; cena položky je předvyplněná a první stisk ji nahradí.
  let value = $state(isQuantity || itemPrice === null ? '' : scaledToInput(itemPrice, 2));
  let pad = $state(null);

  let parsed = $derived(isQuantity ? parseQuantity(value) : parsePrice(value));

  let hint = $derived.by(() => {
    if (!isQuantity) return t('posApp.ask.price');
    if (itemPrice === null) return t('posApp.ask.quantity');
    const price = button.unit ? `${formatPrice(itemPrice)} / ${button.unit}` : formatPrice(itemPrice);
    return t('posApp.ask.quantityPrice', { price });
  });

  function confirm() {
    if (parsed === null) return;
    onConfirm?.(parsed);
  }

  // Fokus zůstal na dlaždici pod dialogem — mezerník by ji stiskl znovu.
  $effect(() => {
    document.activeElement?.blur?.();
  });
</script>

<Modal title={button.text} open={true} {onClose} width="22rem" fixedSize testid="pos-ask-dialog" onKeydown={(event) => pad?.handleKey(event)}>
  <div class="shpd-pos-ask">
    <p class="shpd-pos-ask__hint">{hint}</p>
    <NumberPad
      bind:this={pad}
      bind:value
      decimals={isQuantity ? 3 : 2}
      maxIntegerDigits={isQuantity ? 5 : 7}
      unit={isQuantity ? button.unit : currency}
      label={isQuantity ? t('posApp.field.quantity') : t('posApp.field.price')}
      invalid={value !== '' && parsed === null}
      onSubmit={confirm}
    />
  </div>

  {#snippet footer()}
    <Button label={t('common.cancel')} variant="secondary" dismiss onclick={onClose} testid="pos-ask-cancel" />
    <Button label={t('posApp.ask.add')} disabled={parsed === null} onclick={confirm} testid="pos-ask-confirm" />
  {/snippet}
</Modal>

<style>
  .shpd-pos-ask {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
  }

  .shpd-pos-ask__hint {
    margin: 0;
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-body);
  }
</style>
