<script>
  // Účtenka nakreslená ze struktury (#222 U45, U46) — tatáž účtenka jako na
  // tiskárně, jen v prohlížeči: proporcionální písmo, české znaky bez
  // náhrad kódové stránky a zalamování podle šířky papíru.
  //
  // Text prvků se vkládá jako text, nikdy jako HTML. Vzhled je v samostatném
  // `receipt.css` (bez tokenů aplikace), protože stejnou komponentu kreslí
  // i dokument pro tisk.
  //
  // Props:
  //   receipt  struktura účtenky (`GET /_prints/…?format=receipt`)
  //   width    šířka papíru v mm (80 | 58), z nastavení kasy
  import './receipt.css';
  import { receiptPaper, receiptRows } from '../../utils/receiptRows.js';

  let { receipt, width = 80 } = $props();

  let paper = $derived(receiptPaper(width));
  let parsed = $derived(receiptRows(receipt?.elements));

  $effect(() => {
    if (parsed.unknown.length > 0) {
      console.warn('[receipt] prvky, kterým stránka nerozumí, jsou vynechané:', parsed.unknown.join(', '));
    }
  });

  /** Odsazení mezerami ze šablony: mezera ≈ necelá polovina výšky písma. */
  const indent = (row) => (row.indent > 0 ? `${row.indent * 0.45}em` : null);
</script>

<div
  class="shpd-receipt"
  style:--shpd-receipt-width="{paper.width}mm"
  style:--shpd-receipt-margin="{paper.margin}mm"
  style:--shpd-receipt-large={paper.large}
  style:--shpd-receipt-huge={paper.huge}
  lang={receipt?.language ?? null}
  data-testid="receipt"
  data-width={paper.width}
>
  {#each parsed.rows as row, index (index)}
    {#if row.kind === 'text'}
      <p
        class="shpd-receipt__text shpd-receipt__text--{row.align}"
        class:shpd-receipt__bold={row.bold}
        class:shpd-receipt__small={row.small}
        class:shpd-receipt__large={row.size === 'large'}
        class:shpd-receipt__huge={row.size === 'huge'}
        style:padding-left={indent(row)}
      >{row.text}</p>
    {:else if row.kind === 'row'}
      <div
        class="shpd-receipt__row"
        class:shpd-receipt__row--loose={row.rightWraps}
        class:shpd-receipt__bold={row.bold}
        class:shpd-receipt__small={row.small}
        class:shpd-receipt__large={row.size === 'large'}
        class:shpd-receipt__huge={row.size === 'huge'}
        style:padding-left={indent(row)}
      >
        <span class="shpd-receipt__left">{row.left}</span>
        {#if row.right !== null}
          <span class="shpd-receipt__right">{row.right}</span>
        {/if}
      </div>
    {:else if row.kind === 'line'}
      <hr class="shpd-receipt__line shpd-receipt__line--{row.style}" />
    {:else if row.kind === 'feed'}
      <div class="shpd-receipt__feed" style:height="{row.lines * 1.3}em"></div>
    {/if}
  {/each}
</div>
