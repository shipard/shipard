<script>
  // Miniaplikace Kasa (#222 D1) — prodejní obrazovka maloobchodní kasy.
  //
  // Zatím jen zástupná komponenta: logika obrazovky bez DOM už v adresáři je
  // (money.js, saleRows.js, saleSync.js, registerChoice.js, wedgeScanner.js),
  // obrazovku samu přinese další commit tasku `tasks/pos-sale-screen.md`.
  // Do té doby adresa `/app/pos/` říká, na čem je, místo hlášky o neznámé
  // miniaplikaci.
  import Notice from '../../components/ui/Notice.svelte';
  import { t } from '../../i18n/index.js';

  // Hostitel předává `app` a `api`; zástupná komponenta je zatím nepotřebuje.
  let { app, api } = $props();
</script>

<div class="shpd-pos" data-testid="pos-app" data-app={app?.id ?? ''} data-api={api ? 'ready' : 'none'}>
  <Notice tone="info" title={t('posApp.preparing.title')}>
    {t('posApp.preparing.text')}
  </Notice>
</div>

<style>
  .shpd-pos {
    box-sizing: border-box;
    width: min(100%, 40rem);
    margin: 0 auto;
    padding: var(--shpd-space-xl) var(--shpd-space-md);
  }
</style>
