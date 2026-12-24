<script>
  // Číselná klávesnice na obrazovce (#222 U27): displej s rozepsaným číslem
  // a mřížka kláves 3 × 4 na prst. Zadávání množství a ceny na dotykové
  // obrazovce bez systémové klávesnice — proto displej není `<input>`
  // (fokus pole by na tabletu systémovou klávesnici vysunul).
  //
  // `value` (bindable) je rozepsané číslo s desetinnou tečkou (`''`, `'12'`,
  // `'0.'`, `'1.5'`); co je platná hodnota, rozhoduje volající. První stisk
  // číslice nebo čárky nad hodnotou předvyplněnou při vzniku komponenty ji
  // nahradí (jako psaní do označeného pole), mazání ji upravuje. Komponenta
  // proto vzniká s dialogem (`{#if open}`), ne jednou pro více zadání.
  //
  // Hardwarová klávesnice: komponenta sama neposlouchá — volající jí předá
  // událost přes `handleKey(event)` z místa, které ví, že je navrchu
  // (`Modal` `onKeydown`). Vrací true, když klávesu zpracovala; Enter
  // volá `onSubmit`.
  //
  // Props:
  //   value             rozepsané číslo (bindable)
  //   decimals          nejvíc desetinných míst; 0 = bez klávesy čárky
  //   maxIntegerDigits  nejvíc číslic před čárkou
  //   unit              text za číslem na displeji (jednotka, měna)
  //   label             popisek displeje pro čtečku obrazovky
  //   invalid           displej v barvě chyby (hodnota mimo meze)
  //   onSubmit          Enter na hardwarové klávesnici
  //   testid            `data-testid` kořene; klávesy mají `pad-key-<klávesa>`
  import Icon from './Icon.svelte';
  import { iconBackspace } from '../../icons.js';
  import { language, t } from '../../i18n/index.js';
  import {
    PAD_BACKSPACE,
    PAD_CLEAR,
    PAD_DECIMAL,
    PAD_ENTER,
    padDisplay,
    padKeyFromEvent,
    padPress,
  } from '../../utils/numberPad.js';

  let {
    value = $bindable(''),
    decimals = 2,
    maxIntegerDigits = 7,
    unit = '',
    label = undefined,
    invalid = false,
    onSubmit = undefined,
    testid = 'number-pad',
  } = $props();

  const separator = language.current === 'en' ? '.' : ',';
  const DIGIT_ROWS = [['7', '8', '9'], ['4', '5', '6'], ['1', '2', '3']];

  // Předvyplněná hodnota čeká na první stisk, který ji nahradí.
  // svelte-ignore state_referenced_locally
  let replace = $state(value !== '');

  function press(key) {
    value = padPress(value, key, { decimals, maxIntegerDigits, replace });
    replace = false;
  }

  /** Klávesa hardwarové klávesnice; true = zpracovaná. */
  export function handleKey(event) {
    const key = padKeyFromEvent(event);
    if (key === null) return false;
    // Enter by jinak ještě „klikl“ na klávesu s fokusem.
    event.preventDefault();
    if (key === PAD_ENTER) {
      onSubmit?.();
      return true;
    }
    press(key);
    return true;
  }

  let shown = $derived(padDisplay(value, separator));
</script>

<div class="shpd-numpad" data-testid={testid}>
  <output
    class="shpd-numpad__display"
    class:shpd-numpad__display--pending={replace}
    class:shpd-numpad__display--invalid={invalid}
    aria-label={label}
    aria-live="polite"
    data-testid="pad-display"
  >
    <span class="shpd-numpad__number" class:shpd-numpad__number--empty={shown === ''}>{shown === '' ? '0' : shown}</span>
    {#if unit}
      <span class="shpd-numpad__unit">{unit}</span>
    {/if}
  </output>

  <div class="shpd-numpad__keys">
    {#each DIGIT_ROWS as row (row[0])}
      {#each row as digit (digit)}
        <button type="button" class="shpd-numpad__key" onclick={() => press(digit)} data-testid="pad-key-{digit}">{digit}</button>
      {/each}
    {/each}
    {#if decimals > 0}
      <button type="button" class="shpd-numpad__key" onclick={() => press(PAD_DECIMAL)} aria-label={t('numberPad.decimal')} data-testid="pad-key-decimal">{separator}</button>
    {:else}
      <button type="button" class="shpd-numpad__key shpd-numpad__key--action" onclick={() => press(PAD_CLEAR)} aria-label={t('numberPad.clear')} data-testid="pad-key-clear">C</button>
    {/if}
    <button type="button" class="shpd-numpad__key" onclick={() => press('0')} data-testid="pad-key-0">0</button>
    <button type="button" class="shpd-numpad__key shpd-numpad__key--action" onclick={() => press(PAD_BACKSPACE)} aria-label={t('numberPad.backspace')} data-testid="pad-key-backspace">
      <Icon icon={iconBackspace} />
    </button>
  </div>
</div>

<style>
  .shpd-numpad {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
  }

  .shpd-numpad__display {
    display: flex;
    align-items: baseline;
    justify-content: flex-end;
    gap: var(--shpd-space-sm);
    box-sizing: border-box;
    min-height: 3.5rem;
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    background-color: var(--shpd-color-bg-secondary);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    color: var(--shpd-color-text);
    font-variant-numeric: tabular-nums;
  }

  .shpd-numpad__display--invalid {
    border-color: var(--shpd-color-danger-text);
  }

  .shpd-numpad__number {
    min-width: 0;
    overflow: hidden;
    font-size: 2rem;
    font-weight: var(--shpd-font-weight-strong);
    line-height: 1.2;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  /* Předvyplněná hodnota, kterou první stisk nahradí — jako označený text. */
  .shpd-numpad__display--pending .shpd-numpad__number {
    padding: 0 var(--shpd-space-xs);
    background-color: var(--shpd-color-primary-soft);
    border-radius: var(--shpd-radius-sm);
  }

  .shpd-numpad__number--empty {
    color: var(--shpd-color-text-secondary);
  }

  .shpd-numpad__unit {
    flex: none;
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-heading);
  }

  .shpd-numpad__keys {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: var(--shpd-space-sm);
  }

  .shpd-numpad__key {
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 3.5rem;
    padding: 0;
    background-color: var(--shpd-color-bg);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    color: var(--shpd-color-text);
    font: inherit;
    font-size: 1.5rem;
    font-variant-numeric: tabular-nums;
    cursor: pointer;
    /* Rychlé klepání na dotykové obrazovce nesmí přibližovat stránku. */
    touch-action: manipulation;
    user-select: none;
    transition: background-color 0.1s;
  }

  .shpd-numpad__key:hover {
    background-color: var(--shpd-color-bg-hover);
  }

  .shpd-numpad__key:active {
    background-color: var(--shpd-color-primary-soft);
  }

  .shpd-numpad__key:focus-visible {
    outline: 2px solid var(--shpd-color-border-focus);
    outline-offset: 2px;
  }

  .shpd-numpad__key--action {
    color: var(--shpd-color-text-secondary);
  }
</style>
