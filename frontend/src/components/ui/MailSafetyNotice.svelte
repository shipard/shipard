<script>
  // Upozornění na pojistku odchozí pošty (#95) v dialogu Odeslat: při
  // zapnuté pojistce (redirect / allowlist / drop) řekne, že zpráva
  // skutečným příjemcům neodejde — důsledek se ukazuje tam, kde se projeví
  // (#128 D4). Stav sám je položka stavového řádku (`core.mailSafety`,
  // text ze serveru); věty tu zůstávají kvůli tomuto dialogu. Režim čte
  // z `appInfoStore` (veřejné `/_app/info`). Hláška je sdílená `Notice` (D40).
  import { appInfoStore } from '../../stores/appInfo.svelte.js';
  import { t } from '../../i18n/index.js';
  import Notice from './Notice.svelte';

  const KEYS = {
    redirect: 'mailSafety.notice.redirect',
    allowlist: 'mailSafety.notice.allowlist',
    drop: 'mailSafety.notice.drop',
  };

  const key = $derived(KEYS[appInfoStore.mailSafetyMode] ?? null);
</script>

{#if key}
  <Notice tone="warning" data-testid="mail-safety-notice">{t(key)}</Notice>
{/if}
