<script>
  // Stránka Most (#177 D29): ověří most nativní aplikace `window.shipardNative`
  // kterékoli platformy proti kontraktu docs/native-bridge.md. Otevírá se
  // v nativní aplikaci, která má zdroj dat tohoto serveru přidaný — dashboard
  // sdílí jeho origin (povolené originy, kontrakt §2.1).
  //
  // Dashboard je stránka mimo zdroj dat — `info` tu čeká `dataSource: null`
  // (D33). Simulace mostu se tady nespouští; stránka jen přepíná příznak,
  // kterým se simulace zapne v aplikaci na tomto serveru (U11).
  //
  // Z aplikace bere jen native/bridge.js, native/contract.js, native/bytes.js,
  // native/escpos/*, native/mock/state.js (jen čtení uloženého seznamu zdrojů
  // dat) a ReceiptPreview — nic z toho netahá t() ani api/client.js.
  import { onMount } from 'svelte';
  import Button from '../../../components/ui/Button.svelte';
  import TableScroll from '../../../components/ui/TableScroll.svelte';
  import ReceiptPreview from '../../../components/native/ReceiptPreview.svelte';
  import Crumbs from '../../components/Crumbs.svelte';
  import InsecureContextAlert from '../../components/InsecureContextAlert.svelte';
  import { iconRefresh, iconPlay, iconPrint } from '../../../icons.js';
  import { t } from '../../i18n/index.js';
  import { formatDateTime, formatTime } from '../../format.js';
  import { NATIVE_MOCK_FLAG, isNativeAvailable, isNativeMock, nativeCall, onNativeEvent } from '../../../native/bridge.js';
  import { validateInfo } from '../../../native/contract.js';
  import { bytesToBase64, randomUuid } from '../../../native/bytes.js';
  import { CODE_PAGES, DEFAULT_CODE_PAGE } from '../../../native/escpos/codePages.js';
  import { decodeEscPos, defaultColumnsSmall } from '../../../native/escpos/decode.js';
  import { buildTestReceipt } from '../../../native/escpos/testReceipt.js';
  import { MOCK_HOSTING_LIST_KEY, loadHostingList } from '../../../native/mock/state.js';
  import { parseCallbackUrl } from '../../../native/externalAuth.js';
  import { runContractChecks, testHostingItems } from '../../bridge/checks.js';

  const EVENT_LIMIT = 50;
  const origin = window.location.origin;

  let available = $state(isNativeAvailable());
  let mockOn = $state(readFlag());
  let storageError = $state(false);

  let info = $state(null);
  let infoError = $state(null);
  let checks = $state(null);
  let checking = $state(false);
  let peripherals = $state(null);
  let peripheralsError = $state(null);

  // Výchozí šířky = široký profil katalogu serveru (escpos-80-cp852).
  let codePage = $state(DEFAULT_CODE_PAGE);
  let columns = $state(42);
  let columnsSmall = $state(56);
  let filePreview = $state(null); // {name, size, decoded, columns, columnsSmall, unknown} | {name, error}
  let printing = $state(false);
  let lastPrint = $state(null); // {jobId, peripheral, decoded, columns, result: {kind, text}, duplicate: {kind, text}|null}

  let events = $state([]);
  let eventSeq = 0;

  // Poslední seznam `hosting.dataSources`, který přijala simulace (#177 U65).
  // Simulace běží v aplikaci, ne tady — stránka ho čte z úložiště, které
  // s aplikací sdílí (stejný origin).
  let hostingList = $state(readHostingList());
  let sendingList = $state(false);
  let listResult = $state(null); // {kind, text}

  // Ruční zkouška rozboru `callbackUrl` metody `auth.external` (#177 U83).
  // Simulace metodu nenabízí — celý průběh jde ověřit jen v aplikaci.
  let callbackInput = $state('');
  const callbackText = $derived(callbackInput.trim());
  const callbackParsed = $derived(callbackText === '' ? null : parseCallbackUrl(callbackText));

  const infoFindings = $derived(info ? validateInfo(info) : []);
  const capabilities = $derived(Array.isArray(info?.capabilities) ? info.capabilities : []);
  const markLabels = {
    cut: t('bridge.mark.cut'),
    qr: t('bridge.mark.qr'),
    drawer: t('bridge.mark.drawer'),
    unknown: t('bridge.mark.unknown'),
  };

  function readFlag() {
    try {
      return localStorage.getItem(NATIVE_MOCK_FLAG) === '1';
    } catch {
      return false;
    }
  }

  function toggleMock() {
    try {
      if (mockOn) localStorage.removeItem(NATIVE_MOCK_FLAG);
      else localStorage.setItem(NATIVE_MOCK_FLAG, '1');
      storageError = false;
    } catch {
      storageError = true;
    }
    mockOn = readFlag();
  }

  const errorText = (e) => `${e?.code ?? 'ERROR'}: ${e?.message ?? String(e)}`;

  function readHostingList() {
    try {
      return loadHostingList(localStorage);
    } catch {
      return null;
    }
  }

  // Zkušební seznam jde mostem této stránky. Dashboard není portál hostingu:
  // aplikace má odpovědět NOT_SUPPORTED, simulace seznam přijme odkudkoli.
  async function sendTestList() {
    sendingList = true;
    const items = testHostingItems();
    try {
      await nativeCall('hosting.dataSources', { items });
      listResult = { kind: 'success', text: t('bridge.hosting.sent', { count: items.length }) };
    } catch (e) {
      listResult = { kind: e?.code === 'NOT_SUPPORTED' ? 'warning' : 'danger', text: t(e?.code === 'NOT_SUPPORTED' ? 'bridge.hosting.notSupported' : 'bridge.hosting.failed', { error: errorText(e) }) };
    }
    hostingList = readHostingList();
    sendingList = false;
  }

  async function load() {
    available = isNativeAvailable();
    hostingList = readHostingList();
    if (!available) return;
    try {
      info = await nativeCall('info');
      infoError = null;
    } catch (e) {
      info = null;
      infoError = errorText(e);
    }
    if (info && Array.isArray(info.capabilities) && info.capabilities.includes('peripherals')) {
      try {
        const list = await nativeCall('peripherals.list');
        peripherals = Array.isArray(list.peripherals) ? list.peripherals : [];
        peripheralsError = null;
      } catch (e) {
        peripherals = null;
        peripheralsError = errorText(e);
      }
    } else {
      peripherals = null;
      peripheralsError = null;
    }
  }

  async function runChecks() {
    checking = true;
    try {
      // Napřímo, bez obálky — kontroly chtějí vidět chybu tak, jak ji aplikace zamítla.
      checks = await runContractChecks((method, params) => window.shipardNative.call(method, params));
    } finally {
      checking = false;
    }
  }

  function peripheralDetails(peripheral) {
    if (peripheral.kind === 'printer') return peripheral.profileId ?? '';
    return Array.isArray(peripheral.reads) ? peripheral.reads.join(', ') : '';
  }

  /** Šířky papíru z polí stránky; neplatná hodnota = široký profil katalogu. */
  function paper() {
    const width = Number.isInteger(columns) && columns >= 16 && columns <= 96 ? columns : 42;
    const small = Number.isInteger(columnsSmall) && columnsSmall >= width && columnsSmall <= 128 ? columnsSmall : defaultColumnsSmall(width);
    return { codePage, columns: width, columnsSmall: small };
  }

  // Soubor s bajty ESC/POS ze serveru (`shpd-ds print-run --format=escpos`,
  // `print-escpos-test`) — náhled bez aplikace i bez tiskárny.
  async function previewFile(event) {
    // Po `await` už `event.currentTarget` není — pole si vzít hned.
    const input = event.currentTarget;
    const file = input.files?.[0];
    if (!file) return;
    try {
      const options = paper();
      const decoded = decodeEscPos(new Uint8Array(await file.arrayBuffer()), options);
      filePreview = {
        name: file.name,
        size: file.size,
        decoded,
        columns: options.columns,
        columnsSmall: options.columnsSmall,
        unknown: decoded.marks.filter((mark) => mark.kind === 'unknown').length,
      };
    } catch (e) {
      filePreview = { name: file.name, error: errorText(e) };
    }
    // Stejný soubor jde vybrat znovu (po novém běhu CLI).
    input.value = '';
  }

  async function testPrint(peripheral) {
    printing = true;
    const options = paper();
    const width = options.columns;
    const bytes = buildTestReceipt({ codePage, columns: width });
    const jobId = randomUuid();
    const print = { jobId, peripheral, data: bytesToBase64(bytes), decoded: decodeEscPos(bytes, options), columns: width, columnsSmall: options.columnsSmall, result: null, duplicate: null };
    try {
      await nativeCall('print.submit', { jobId, peripheralId: peripheral.id, format: 'escpos', data: print.data });
      print.result = { kind: 'success', text: t('bridge.print.sent', { name: peripheral.name, jobId }) };
    } catch (e) {
      print.result = { kind: 'danger', text: t('bridge.print.failed', { error: errorText(e) }) };
    }
    lastPrint = print;
    printing = false;
  }

  // Stejné jobId podruhé a bez `reprint` — aplikace musí odmítnout, nic se nevytiskne.
  async function checkDuplicate() {
    if (!lastPrint) return;
    printing = true;
    let duplicate;
    try {
      await nativeCall('print.submit', { jobId: lastPrint.jobId, peripheralId: lastPrint.peripheral.id, format: 'escpos', data: lastPrint.data });
      duplicate = { kind: 'danger', text: t('bridge.print.duplicateSent') };
    } catch (e) {
      duplicate = e?.code === 'DUPLICATE_JOB'
        ? { kind: 'success', text: t('bridge.print.duplicateOk') }
        : { kind: 'danger', text: t('bridge.print.duplicateOther', { error: errorText(e) }) };
    }
    lastPrint = { ...lastPrint, duplicate };
    printing = false;
  }

  function pushEvent(name, detail) {
    events = [{ seq: ++eventSeq, at: new Date().toISOString(), name, detail }, ...events].slice(0, EVENT_LIMIT);
  }

  onMount(() => {
    load();
    const stopScan = onNativeEvent('scan', (detail) => pushEvent('shipard:scan', detail));
    const stopPeripheral = onNativeEvent('peripheral', (detail) => {
      pushEvent('shipard:peripheral', detail);
      load();
    });
    // Portál v jiné záložce poslal simulaci nový seznam.
    const onStorage = (event) => {
      if (event.key === null || event.key === MOCK_HOSTING_LIST_KEY) hostingList = readHostingList();
    };
    window.addEventListener('storage', onStorage);
    return () => {
      stopScan();
      stopPeripheral();
      window.removeEventListener('storage', onStorage);
    };
  });
</script>

<Crumbs items={[{ label: t('app.nav.bridge') }]} />

<div class="dev-page__head">
  <h1>{t('app.nav.bridge')}</h1>
  <span class="dev-page__spacer"></span>
  <Button label={t('common.refresh')} icon={iconRefresh} variant="secondary" size="sm" onclick={load} testid="bridge-refresh" />
</div>
<p class="dev-muted bridge-intro">{t('bridge.intro')}</p>

<InsecureContextAlert context="bridge" />

<div class="dev-card" data-testid="bridge-status">
  <h2 class="dev-card__title">{t('bridge.status.title')}</h2>
  {#if available}
    <p>
      <span class="dev-badge dev-badge--free">{t('bridge.status.present')}</span>
      {#if isNativeMock()}<span class="dev-badge dev-badge--outline">{t('bridge.status.mock')}</span>{/if}
    </p>
  {:else}
    <p><span class="dev-badge dev-badge--outline">{t('bridge.status.absent')}</span></p>
    <p>{t('bridge.status.absentHelp', { origin })}</p>
  {/if}
</div>

<div class="dev-card" data-testid="bridge-mock">
  <h2 class="dev-card__title">{t('bridge.mock.title')}</h2>
  <p>{t('bridge.mock.help', { origin })}</p>
  <div class="dev-btnrow">
    <span class="dev-badge {mockOn ? 'dev-badge--free' : 'dev-badge--outline'}" data-testid="bridge-mock-state">{t(mockOn ? 'bridge.mock.on' : 'bridge.mock.off')}</span>
    <Button label={t(mockOn ? 'bridge.mock.disable' : 'bridge.mock.enable')} variant="secondary" size="sm" onclick={toggleMock} testid="bridge-mock-toggle" />
  </div>
  {#if storageError}
    <div class="dev-alert dev-alert--danger"><span class="dev-alert__text">{t('bridge.mock.storageError')}</span></div>
  {/if}
</div>

<div class="dev-card" data-testid="bridge-hosting">
  <div class="dev-page__head">
    <h2 class="dev-card__title">{t('bridge.hosting.title')}</h2>
    <span class="dev-page__spacer"></span>
    {#if available && capabilities.includes('hosting')}
      <Button label={t('bridge.hosting.send')} variant="secondary" size="sm" loading={sendingList} onclick={sendTestList} testid="bridge-hosting-send" />
    {/if}
  </div>
  <p>{t('bridge.hosting.help')}</p>
  {#if listResult}
    <div class="dev-alert dev-alert--{listResult.kind}" data-testid="bridge-hosting-result"><span class="dev-alert__text">{listResult.text}</span></div>
  {/if}
  {#if hostingList === null}
    <div class="dev-empty" data-testid="bridge-hosting-empty">{t('bridge.hosting.none')}</div>
  {:else}
    <dl class="dev-kv bridge-hosting-meta" data-testid="bridge-hosting-meta">
      <dt>{t('bridge.hosting.at')}</dt>
      <dd>{formatDateTime(hostingList.at)}</dd>
      <dt>{t('bridge.hosting.dataSource')}</dt>
      <dd><code>{hostingList.dataSource ?? '—'}</code></dd>
      <dt>{t('bridge.hosting.count')}</dt>
      <dd data-testid="bridge-hosting-count">{hostingList.items.length}</dd>
    </dl>
    {#if hostingList.items.length === 0}
      <div class="dev-empty">{t('bridge.hosting.emptyList')}</div>
    {:else}
      <div class="dev-table-wrap">
        <TableScroll>
          <table class="dev-table">
            <thead>
              <tr>
                <th>{t('bridge.hosting.col.name')}</th>
                <th>ID</th>
                <th>{t('bridge.hosting.col.url')}</th>
                <th>{t('bridge.hosting.col.role')}</th>
                <th>{t('bridge.hosting.col.alerts')}</th>
                <th>{t('bridge.hosting.col.mail')}</th>
                <th>{t('bridge.hosting.col.collected')}</th>
              </tr>
            </thead>
            <tbody>
              {#each hostingList.items as item, i (i)}
                <tr data-testid="bridge-hosting-row">
                  <td>{item.name}</td>
                  <td><code>{item.dsId}</code></td>
                  <td><code>{item.url}</code></td>
                  <td>{item.role}</td>
                  <td>{item.stats?.alerts ?? '—'}</td>
                  <td>{item.stats?.mail ?? '—'}</td>
                  <td class="dev-nowrap">{item.stats?.collected_at ? formatDateTime(item.stats.collected_at) : '—'}</td>
                </tr>
              {/each}
            </tbody>
          </table>
        </TableScroll>
      </div>
    {/if}
  {/if}
</div>

<div class="dev-card" data-testid="bridge-auth-external">
  <h2 class="dev-card__title">{t('bridge.authExternal.title')}</h2>
  <p>{t('bridge.authExternal.help')}</p>
  <div class="dev-field">
    <label for="bridge-callback-url">{t('bridge.authExternal.callbackUrl')}</label>
    <input id="bridge-callback-url" type="text" bind:value={callbackInput} placeholder="shipard://auth?login=oidc&code=…" autocorrect="off" autocapitalize="off" spellcheck="false" data-testid="bridge-callback-url" />
  </div>
  {#if callbackText !== ''}
    {#if callbackParsed === null}
      <div class="dev-alert dev-alert--danger" data-testid="bridge-callback-result"><span class="dev-alert__text">{t('bridge.authExternal.invalid')}</span></div>
    {:else if callbackParsed.kind === 'error'}
      <div class="dev-alert dev-alert--warning" data-testid="bridge-callback-result"><span class="dev-alert__text">{t('bridge.authExternal.error', { error: callbackParsed.error })}</span></div>
    {:else}
      <dl class="dev-kv bridge-callback-result" data-testid="bridge-callback-result">
        <dt>{t('bridge.authExternal.code')}</dt>
        <dd><code>{callbackParsed.code}</code></dd>
        <dt>{t('bridge.authExternal.opAuth')}</dt>
        <dd><code>{callbackParsed.opAuthTxn ?? '—'}</code></dd>
        <dt>{t('bridge.authExternal.miniApp')}</dt>
        <dd><code>{callbackParsed.miniAppId ?? '—'}</code></dd>
      </dl>
    {/if}
  {/if}
</div>

<div class="dev-card" data-testid="bridge-escpos">
  <h2 class="dev-card__title">{t('bridge.escpos.title')}</h2>
  <p>{t('bridge.escpos.help')}</p>
  <div class="dev-form__row bridge-print-options">
    <div class="dev-field">
      <label for="bridge-code-page">{t('bridge.print.codePage')}</label>
      <select id="bridge-code-page" bind:value={codePage} data-testid="bridge-code-page">
        {#each Object.entries(CODE_PAGES) as [name, page] (name)}
          <option value={name}>{page.label}</option>
        {/each}
      </select>
    </div>
    <div class="dev-field">
      <label for="bridge-columns">{t('bridge.print.columns')}</label>
      <input id="bridge-columns" type="number" min="16" max="96" step="1" bind:value={columns} autocorrect="off" autocapitalize="off" spellcheck="false" data-testid="bridge-columns" />
    </div>
    <div class="dev-field">
      <label for="bridge-columns-small">{t('bridge.print.columnsSmall')}</label>
      <input id="bridge-columns-small" type="number" min="16" max="128" step="1" bind:value={columnsSmall} autocorrect="off" autocapitalize="off" spellcheck="false" data-testid="bridge-columns-small" />
    </div>
    <div class="dev-field">
      <label for="bridge-escpos-file">{t('bridge.escpos.file')}</label>
      <input id="bridge-escpos-file" type="file" onchange={previewFile} data-testid="bridge-escpos-file" />
    </div>
  </div>
  {#if filePreview}
    <div class="bridge-print" data-testid="bridge-escpos-result">
      {#if filePreview.error}
        <div class="dev-alert dev-alert--danger"><span class="dev-alert__text">{t('bridge.escpos.failed', { name: filePreview.name, error: filePreview.error })}</span></div>
      {:else}
        <div class="dev-alert dev-alert--{filePreview.unknown > 0 ? 'warning' : 'success'}" data-testid="bridge-escpos-summary">
          <span class="dev-alert__text">{t(filePreview.unknown > 0 ? 'bridge.escpos.unknown' : 'bridge.escpos.ok', {
            name: filePreview.name,
            size: filePreview.size,
            lines: filePreview.decoded.lines.length,
            count: filePreview.unknown,
          })}</span>
        </div>
        <ReceiptPreview decoded={filePreview.decoded} columns={filePreview.columns} columnsSmall={filePreview.columnsSmall} labels={markLabels} />
      {/if}
    </div>
  {/if}
</div>

{#if available}
  <div class="dev-card" data-testid="bridge-info">
    <h2 class="dev-card__title">{t('bridge.info.title')}</h2>
    {#if infoError}
      <div class="dev-alert dev-alert--danger"><span class="dev-alert__text">{t('bridge.info.failed', { error: infoError })}</span></div>
    {:else if !info}
      <div class="dev-empty">{t('common.loading')}</div>
    {:else}
      <p class="bridge-caps">
        {#each capabilities as capability (capability)}
          <span class="dev-badge dev-badge--outline">{capability}</span>
        {:else}
          <span class="dev-muted">{t('bridge.info.noCapabilities')}</span>
        {/each}
      </p>
      {#if infoFindings.length}
        <div class="dev-alert dev-alert--warning" data-testid="bridge-info-findings">
          <span class="dev-alert__text">
            {t('bridge.info.findings')}
            <ul class="dev-blockers">{#each infoFindings as finding, i (i)}<li><code>{finding.path}</code> {finding.message}</li>{/each}</ul>
          </span>
        </div>
      {:else}
        <p class="dev-muted">{t('bridge.info.valid')}</p>
      {/if}
      <pre class="bridge-json">{JSON.stringify(info, null, 2)}</pre>
    {/if}
  </div>

  <div class="dev-card" data-testid="bridge-checks">
    <div class="dev-page__head">
      <h2 class="dev-card__title">{t('bridge.checks.title')}</h2>
      <span class="dev-page__spacer"></span>
      <Button label={t('bridge.checks.run')} icon={iconPlay} variant="primary" size="sm" loading={checking} onclick={runChecks} testid="bridge-checks-run" />
    </div>
    <p class="dev-muted">{t('bridge.checks.help')}</p>
    {#if checks}
      <div class="dev-table-wrap">
        <TableScroll>
          <table class="dev-table">
            <thead>
              <tr>
                <th>{t('bridge.checks.col.check')}</th>
                <th>{t('bridge.checks.col.result')}</th>
                <th>{t('bridge.checks.col.details')}</th>
              </tr>
            </thead>
            <tbody>
              {#each checks as row (row.id)}
                <tr data-testid="bridge-check-{row.id}" data-status={row.status}>
                  <td>{t(`bridge.check.${row.id}`)}</td>
                  <td><span class="dev-lvl dev-lvl--{row.status === 'ok' ? 'ok' : row.status === 'failed' ? 'bad' : 'warn'}">{t(`bridge.result.${row.status}`)}</span></td>
                  <td>{#each row.detail as line, i (i)}<div class="dev-small"><code>{line}</code></div>{/each}</td>
                </tr>
              {/each}
            </tbody>
          </table>
        </TableScroll>
      </div>
    {/if}
  </div>

  <div class="dev-card" data-testid="bridge-peripherals">
    <h2 class="dev-card__title">{t('bridge.peripherals.title')}</h2>
    {#if peripheralsError}
      <div class="dev-alert dev-alert--danger"><span class="dev-alert__text">{peripheralsError}</span></div>
    {:else if peripherals === null}
      <div class="dev-empty">{t('bridge.peripherals.noCapability')}</div>
    {:else if peripherals.length === 0}
      <div class="dev-empty">{t('bridge.peripherals.empty')}</div>
    {:else}
      <div class="dev-table-wrap">
        <TableScroll>
          <table class="dev-table">
            <thead>
              <tr>
                <th>{t('bridge.peripherals.col.name')}</th>
                <th>ID</th>
                <th>{t('bridge.peripherals.col.kind')}</th>
                <th>{t('bridge.peripherals.col.transport')}</th>
                <th>{t('bridge.peripherals.col.status')}</th>
                <th>{t('bridge.peripherals.col.details')}</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              {#each peripherals as peripheral (peripheral.id)}
                <tr>
                  <td>{peripheral.name}</td>
                  <td><code>{peripheral.id}</code></td>
                  <td>{peripheral.kind}</td>
                  <td>{peripheral.transport}</td>
                  <td>{peripheral.status}</td>
                  <td><code>{peripheralDetails(peripheral)}</code></td>
                  <td class="dev-actions">
                    <span class="dev-actions__inner">
                      {#if peripheral.kind === 'printer'}
                        <Button label={t('bridge.print.test')} icon={iconPrint} variant="secondary" size="sm" disabled={printing} onclick={() => testPrint(peripheral)} testid="bridge-test-print-{peripheral.id}" />
                      {/if}
                    </span>
                  </td>
                </tr>
              {/each}
            </tbody>
          </table>
        </TableScroll>
      </div>

      {#if lastPrint}
        <div class="bridge-print" data-testid="bridge-print-result">
          <div class="dev-alert dev-alert--{lastPrint.result.kind}"><span class="dev-alert__text">{lastPrint.result.text}</span></div>
          {#if lastPrint.result.kind === 'success'}
            <div class="dev-btnrow">
              <Button label={t('bridge.print.duplicate')} variant="secondary" size="sm" disabled={printing} onclick={checkDuplicate} testid="bridge-duplicate" />
            </div>
          {/if}
          {#if lastPrint.duplicate}
            <div class="dev-alert dev-alert--{lastPrint.duplicate.kind}" data-testid="bridge-duplicate-result"><span class="dev-alert__text">{lastPrint.duplicate.text}</span></div>
          {/if}
          <p class="dev-muted">{t('bridge.print.preview')}</p>
          <ReceiptPreview decoded={lastPrint.decoded} columns={lastPrint.columns} columnsSmall={lastPrint.columnsSmall} labels={markLabels} />
        </div>
      {/if}
    {/if}
  </div>

  <div class="dev-card" data-testid="bridge-events">
    <div class="dev-page__head">
      <h2 class="dev-card__title">{t('bridge.events.title')}</h2>
      <span class="dev-page__spacer"></span>
      <Button label={t('bridge.events.clear')} variant="secondary" size="sm" disabled={events.length === 0} onclick={() => (events = [])} />
    </div>
    {#if events.length === 0}
      <div class="dev-empty">{t('bridge.events.empty')}</div>
    {:else}
      <div class="dev-table-wrap">
        <TableScroll>
          <table class="dev-table">
            <thead>
              <tr>
                <th>{t('bridge.events.col.time')}</th>
                <th>{t('bridge.events.col.event')}</th>
                <th>{t('bridge.events.col.detail')}</th>
              </tr>
            </thead>
            <tbody>
              {#each events as event (event.seq)}
                <tr data-testid="bridge-event">
                  <td class="dev-nowrap">{formatTime(event.at)}</td>
                  <td><code>{event.name}</code></td>
                  <td><code>{JSON.stringify(event.detail)}</code></td>
                </tr>
              {/each}
            </tbody>
          </table>
        </TableScroll>
      </div>
    {/if}
  </div>
{/if}

<style>
  .bridge-intro { margin-bottom: var(--shpd-space-md); }
  .bridge-hosting-meta { margin-bottom: var(--shpd-space-md); }
  .bridge-callback-result { margin-top: var(--shpd-space-md); }

  .bridge-caps {
    display: flex;
    flex-wrap: wrap;
    gap: var(--shpd-space-xs);
  }

  .bridge-json {
    margin: var(--shpd-space-sm) 0 0;
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    overflow: auto;
    border: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-md);
    background: var(--shpd-color-bg-secondary);
    font-family: var(--dev-font-mono);
    font-size: var(--shpd-font-size-sm);
  }

  .bridge-print-options { margin-bottom: var(--shpd-space-sm); }

  .bridge-print {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-sm);
    margin-top: var(--shpd-space-md);
  }
</style>
