<script>
  // Miniaplikace Hodiny (#184 U7) — testovací miniaplikace vývojářského
  // doplňku, na které se ladí obecná vrstva: adresa, hostitel, přihlášení,
  // vlastní endpointy, zdroj dat jen ke čtení a most nativní aplikace.
  //
  // Hodiny tikají podle hodin prohlížeče v časové zóně zdroje dat (zónu
  // říká server operací `now`, do její odpovědi `/_app/info`). Táž operace
  // při startu a jednou za minutu řekne, o kolik se hodiny prohlížeče liší
  // od serveru. „Zkusit zápis“ volá operaci `echo` (POST) — nic neukládá,
  // jen ukáže odpověď, nebo kód, kterým server zápis odmítl.
  import { onMount } from 'svelte';
  import Button from '../../components/ui/Button.svelte';
  import Card from '../../components/ui/Card.svelte';
  import Notice from '../../components/ui/Notice.svelte';
  import PropertyList from '../../components/ui/PropertyList.svelte';
  import { t } from '../../i18n/index.js';
  import { appInfoStore } from '../../stores/appInfo.svelte.js';
  import { nativeStore } from '../../stores/native.svelte.js';
  import { clockDrift, describeDrift, nowSecondsIn, todayIn } from '../../utils/dsClock.js';
  import { formatDate } from '../../utils/formatDate.js';

  const TICK_MS = 1000;
  const SERVER_POLL_MS = 60_000;

  let { app, api } = $props();

  let tick = $state(new Date());
  /** Poslední odpověď operace `now`, `null` před první odpovědí. */
  let server = $state(null);
  /** Rozdíl hodin z posledního dotazu; `null` = server neodpověděl. */
  let drift = $state(null);
  let asked = $state(false);

  let writing = $state(false);
  /** Výsledek posledního pokusu o zápis: `{ok, text}`. */
  let written = $state(null);

  let zone = $derived(server?.timeZone ?? appInfoStore.timeZone ?? null);
  let time = $derived(nowSecondsIn(zone, tick));
  let date = $derived(formatDate(todayIn(zone, tick)));

  let driftText = $derived.by(() => {
    if (!asked) return '';
    const described = describeDrift(drift);
    return t(`clockApp.drift.${described.kind}`, { seconds: described.seconds });
  });

  let bridgeText = $derived.by(() => {
    if (!nativeStore.available) return t('clockApp.bridge.none');
    if (nativeStore.mock) return t('clockApp.bridge.mock');
    const info = nativeStore.info;
    if (!info) return t('clockApp.bridge.silent');
    const version = info.app?.version ?? '';
    return version === '' ? String(info.platform ?? '') : t('clockApp.bridge.platform', { platform: info.platform ?? '', version });
  });

  let facts = $derived([
    { label: t('clockApp.dataSource'), value: server?.dataSource ?? null },
    { label: t('clockApp.zone'), value: zone },
    { label: t('clockApp.browserClock'), value: driftText },
    { label: t('clockApp.bridge'), value: bridgeText },
  ]);

  async function askServer() {
    const sent = Date.now();
    let response = null;
    try {
      response = await api.read('now');
    } catch {
      // Výpadek sítě — hodiny jdou dál, rozdíl se jen neurčí.
    }
    const received = Date.now();
    asked = true;
    if (response?.success) {
      server = response.data;
      drift = clockDrift(response.data.epochMs, sent, received);
    } else {
      drift = null;
    }
  }

  async function tryWrite() {
    writing = true;
    let response = null;
    try {
      response = await api.write('echo', { app: app.id, sentAt: new Date().toISOString() });
    } catch {
      // Výpadek sítě — řekne to hláška pod tlačítkem.
    }
    writing = false;
    if (response?.success) {
      written = { ok: true, text: JSON.stringify(response.data, null, 2) };
    } else if (response?.error) {
      written = { ok: false, text: t('clockApp.write.refused', { code: response.error.code ?? '?' }) };
    } else {
      written = { ok: false, text: t('clockApp.write.noResponse') };
    }
  }

  onMount(() => {
    const ticking = setInterval(() => { tick = new Date(); }, TICK_MS);
    const polling = setInterval(askServer, SERVER_POLL_MS);
    askServer();
    return () => {
      clearInterval(ticking);
      clearInterval(polling);
    };
  });
</script>

<div class="shpd-clock" data-testid="clock-app">
  <div class="shpd-clock__face">
    <div class="shpd-clock__time" data-testid="clock-time" role="timer" aria-live="off">{time}</div>
    <div class="shpd-clock__date" data-testid="clock-date">{date}</div>
  </div>

  <Card title={t('clockApp.environment')} data-testid="clock-facts">
    <PropertyList items={facts} />
  </Card>

  <Card title={t('clockApp.write.title')} data-testid="clock-write">
    <div class="shpd-clock__write">
      <p class="shpd-clock__hint">{t('clockApp.write.hint')}</p>
      <div>
        <Button
          label={t('clockApp.write.try')}
          variant="secondary"
          loading={writing}
          onclick={tryWrite}
          testid="clock-write-try"
        />
      </div>
      {#if written?.ok}
        <Notice tone="success" title={t('clockApp.write.answered')} data-testid="clock-write-ok">
          <pre class="shpd-clock__answer">{written.text}</pre>
        </Notice>
      {:else if written}
        <Notice tone="warning" data-testid="clock-write-refused">{written.text}</Notice>
      {/if}
    </div>
  </Card>
</div>

<style>
  .shpd-clock {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-lg);
    box-sizing: border-box;
    width: min(100%, 40rem);
    margin: 0 auto;
    padding: var(--shpd-space-xl) var(--shpd-space-md);
  }

  .shpd-clock__face {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--shpd-space-xs);
    padding: var(--shpd-space-lg) 0;
  }

  .shpd-clock__time {
    /* Jediné velké písmo miniaplikace: roste s oknem, na telefonu se vejde. */
    font-size: clamp(3rem, 16vw, 7rem);
    font-weight: 600;
    line-height: 1;
    font-variant-numeric: tabular-nums;
    color: var(--shpd-color-text);
  }

  .shpd-clock__date {
    font-size: var(--shpd-font-size-page);
    color: var(--shpd-color-text-secondary);
    font-variant-numeric: tabular-nums;
  }

  .shpd-clock__write {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
  }

  .shpd-clock__hint {
    margin: 0;
    font-size: var(--shpd-font-size-body);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-clock__answer {
    margin: 0;
    font-family: var(--shpd-font-family-mono);
    font-size: var(--shpd-font-size-meta);
    white-space: pre-wrap;
    overflow-wrap: anywhere;
  }
</style>
