<script>
  // Portálový přehled „Moje zdroje dat" — panel hlavní navigace
  // (tasks/hosting-07-portal-in-shell.md, D1/D2). Seznam „moje DS" se čte
  // výhradně z /_hosting/portal/my-datasources (server scopuje na session
  // uživatele); hosting tabulky jsou pro ne-adminy zavřené (D9).
  // Self-service zakládání DS (tasks/hosting-08-self-service-ds.md):
  // tlačítko + wizard dle create-meta, pending karty s pollingem.
  // Odpojení účtu od zdroje dat (#44 D14): požadavek na hostingu, provede
  // ho agent — karta se do té doby kreslí ztlumeně bez vstupu.
  import { onMount, onDestroy } from 'svelte';
  import { fetchMyDatasources, fetchCreateMeta, leaveDatasource } from '../../api/portal.js';
  import { publishHostingList } from '../../native/hostingList.js';
  import { t } from '../../i18n/index.js';
  import Icon from '../ui/Icon.svelte';
  import Button from '../ui/Button.svelte';
  import PageHeader from '../ui/PageHeader.svelte';
  import Notice from '../ui/Notice.svelte';
  import Badge from '../ui/Badge.svelte';
  import ConfirmDialog from '../ui/ConfirmDialog.svelte';
  import NewDatasourceModal from './NewDatasourceModal.svelte';
  import { iconAdd, iconDatabase, iconOpenExternal, iconSpinner, iconSuccess, iconWarning, resolveIcon } from '../../icons.js';

  // Položka navigace, odkud stránka vznikla — nadpis stránky kreslí její
  // ikonu (PageHeader, #149 D78); bez ikony v navigaci je nadpis bez ikony.
  let { item = null } = $props();
  const pageIcon = $derived(item?.icon ? resolveIcon(item.icon) : undefined);

  let items = $state(null);   // null = načítá se
  let error = $state(false);
  let createMeta = $state(null);   // null = nenačteno / feature nedostupná
  let modalOpen = $state(false);

  // Snapshot starší než hodina se nevydává za aktuální — badge se nekreslí
  // vůbec (D7, tasks/hosting-06-stats.md).
  const STATS_FRESH_MS = 60 * 60 * 1000;

  // Polling pending karet (D5) — refetch po ~15 s, dokud existuje karta
  // „Připravuje se…" nebo „Odpojuje se…"; po dokončení založení se limity
  // změnily → refetch i create-meta.
  const POLL_MS = 15 * 1000;
  let pollTimer = null;

  function freshStats(ds) {
    if (!ds.stats?.collected_at) return null;
    // NaN neprojde; záporné age (drobný clock skew) je čerstvé.
    const age = Date.now() - Date.parse(ds.stats.collected_at);
    if (!(age < STATS_FRESH_MS)) return null;
    return ds.stats;
  }

  function statsTotal(stats) {
    return (stats.alerts ?? 0) + (stats.mail ?? 0);
  }

  function statsTitle(stats) {
    return t('portal.stats.tooltip', { alerts: stats.alerts ?? 0, mail: stats.mail ?? 0 });
  }

  async function load() {
    error = false;
    items = null;
    const result = await fetchMyDatasources();
    if (result === null) {
      error = true;
      items = [];
    } else {
      items = result;
      publishToNativeApp(result);
    }
    schedulePoll();
  }

  // Portál v nativní aplikaci jí předá seznam mostem (docs/native-bridge.md
  // §3.10, #177 D53) — po každém úspěšném načtení, i při pollingu. Bez
  // mostu se nic neděje a chyba mostu portál nezajímá.
  function publishToNativeApp(list) {
    void publishHostingList(list);
  }

  async function loadCreateMeta() {
    const res = await fetchCreateMeta();
    // Selhání (starší server bez endpointu, síť) → tlačítko se nekreslí.
    createMeta = res?.success ? res.data : null;
  }

  // ── Polling pending karet ──────────────────────────────────────────────────

  function hasCreating(list) {
    return (list ?? []).some((ds) => ds.state === 'creating');
  }

  function hasLeaving(list) {
    return (list ?? []).some((ds) => ds.leaving === true);
  }

  function schedulePoll() {
    if (pollTimer !== null) {
      clearTimeout(pollTimer);
      pollTimer = null;
    }
    if (!hasCreating(items) && !hasLeaving(items)) return;
    pollTimer = setTimeout(() => void refresh(), POLL_MS);
  }

  async function refresh() {
    pollTimer = null;
    const before = hasCreating(items);
    const result = await fetchMyDatasources();
    if (result !== null) {
      items = result;
      publishToNativeApp(result);
      if (before && !hasCreating(items)) {
        // Požadavek doběhl (active/failed) — limity se změnily.
        void loadCreateMeta();
      }
    }
    schedulePoll();
  }

  onDestroy(() => {
    if (pollTimer !== null) clearTimeout(pollTimer);
    clearTimeout(toastTimer);
  });

  // ── Wizard ────────────────────────────────────────────────────────────────

  const canCreate = $derived(createMeta?.canCreate === true);
  // Bez default serveru je feature vypnutá — tlačítko se nekreslí vůbec (D7).
  const showCreateButton = $derived(createMeta !== null && createMeta.reason !== 'no_server');
  const createDisabledHint = $derived.by(() => {
    if (canCreate) return null;
    if (createMeta?.reason === 'open_request') return t('portal.create.reasonOpenRequest');
    if (createMeta?.reason === 'max_owned') return t('portal.create.reasonMaxOwned');
    return null;
  });

  function handleCreated(item) {
    modalOpen = false;
    if (item) {
      items = [item, ...(items ?? [])];
    }
    showToast(t('portal.create.toast'));
    schedulePoll();
    // Otevřený požadavek změnil limity (D6) — tlačítko hned zešedne.
    void loadCreateMeta();
  }

  // ── Odpojení účtu od zdroje dat (#44 D14) ────────────────────────────────

  let leaveTarget = $state(null);   // karta, na kterou se ptá potvrzení
  let leaveBusy = $state(false);

  function leaveErrorText(code) {
    return code === 'lastAdmin' ? t('portal.leave.errorLastAdmin') : t('portal.leave.errorRefused');
  }

  async function confirmLeave() {
    const target = leaveTarget;
    if (!target) return;
    leaveBusy = true;
    const res = await leaveDatasource(target.id);
    leaveBusy = false;
    leaveTarget = null;
    if (!res?.success) {
      showToast(t('portal.leave.failed'));
      return;
    }
    items = (items ?? []).map((ds) => (ds.id === target.id ? { ...ds, leaving: true, leave_error: null } : ds));
    showToast(t('portal.leave.toast'));
    schedulePoll();
  }

  // ── Toast (lokální — app nemá toast infra, vzor Dashboard.svelte) ─────────

  let toast = $state({ visible: false, message: '' });
  let toastTimer = null;

  function showToast(message) {
    clearTimeout(toastTimer);
    toast = { visible: true, message };
    toastTimer = setTimeout(dismissToast, 8000);
  }

  function dismissToast() {
    clearTimeout(toastTimer);
    toast = { visible: false, message: '' };
  }

  onMount(() => {
    void load();
    void loadCreateMeta();
  });
</script>

{#snippet createAction()}
  <span title={createDisabledHint ?? undefined}>
    <Button
      label={t('portal.create.button')}
      icon={iconAdd}
      disabled={!canCreate}
      onclick={() => (modalOpen = true)}
    />
  </span>
{/snippet}

<div class="portal">
  <PageHeader
    title={t('portal.subtitle')}
    icon={pageIcon}
    class="portal__header"
    aside={showCreateButton ? createAction : undefined}
  />

  {#if items === null}
    <div class="portal__status">{t('portal.loading')}</div>
  {:else if error}
    <!-- Chyba načtení místo obsahu (#133 D60). -->
    <Notice tone="danger">
      <p class="portal__problem-text">{t('portal.error')}</p>
      <Button label={t('portal.retry')} variant="secondary" size="sm" onclick={load} />
    </Notice>
  {:else if items.length === 0}
    <div class="portal__status">
      {t('portal.empty')}
      {#if showCreateButton && canCreate}
        <div class="portal__empty-cta">
          <Button
            label={t('portal.create.button')}
            icon={iconAdd}
            onclick={() => (modalOpen = true)}
          />
        </div>
      {/if}
    </div>
  {:else}
    <div class="portal__grid">
      {#each items as ds (ds.id)}
        {@const stats = freshStats(ds)}
        <div
          class="portal__card"
          class:portal__card--pending={ds.state === 'creating' || ds.state === 'failed' || ds.leaving}
          data-testid="portal-card"
        >
          <div class="portal__card-icon">
            <Icon icon={iconDatabase} size="lg" />
          </div>
          <div class="portal__card-body">
            <div class="portal__card-name">
              {ds.name}
              {#if ds.role === 'admin'}
                <span class="portal__badge">{t('portal.role.admin')}</span>
              {/if}
            </div>
            {#if ds.state === 'creating'}
              <div class="portal__card-stats">
                <span class="portal__creating">
                  <span class="portal__spinner"><Icon icon={iconSpinner} size="sm" /></span>
                  {t('portal.state.creating')}
                </span>
              </div>
            {:else if ds.state === 'failed'}
              <div class="portal__card-stats">
                <span class="portal__failed">
                  <Icon icon={iconWarning} size="sm" />
                  <Badge style="danger" label={t('portal.state.failed')} />
                </span>
                <span class="portal__failed-hint">{t('portal.state.failedHint')}</span>
              </div>
            {:else if ds.leaving}
              <div class="portal__card-stats">
                <span class="portal__creating" data-testid="portal-leaving">
                  <span class="portal__spinner"><Icon icon={iconSpinner} size="sm" /></span>
                  {t('portal.state.leaving')}
                </span>
              </div>
            {:else if stats}
              <div class="portal__card-stats" title={statsTitle(stats)}>
                {#if statsTotal(stats) > 0}
                  <span class="portal__pending">{t('portal.stats.pending', { count: statsTotal(stats) })}</span>
                {:else}
                  <span class="portal__all-done">
                    <Icon icon={iconSuccess} size="sm" />
                    {t('portal.stats.allDone')}
                  </span>
                {/if}
              </div>
            {/if}
            {#if ds.leave_error && !ds.leaving}
              <div class="portal__leave-error" data-testid="portal-leave-error">
                <Icon icon={iconWarning} size="sm" />
                <span>{leaveErrorText(ds.leave_error)}</span>
              </div>
            {/if}
          </div>
          {#if ds.state !== 'creating' && ds.state !== 'failed' && !ds.leaving}
            <div class="portal__card-actions">
              <Button
                label={t('portal.leave.action')}
                variant="ghost"
                size="sm"
                testid="portal-leave"
                onclick={() => (leaveTarget = ds)}
              />
              <a
                class="portal__enter"
                href={ds.url_app}
                target="_blank"
                rel="noopener"
              >
                {t('portal.enter')}
                <Icon icon={iconOpenExternal} size="sm" />
              </a>
            </div>
          {/if}
        </div>
      {/each}
    </div>
  {/if}
</div>

<NewDatasourceModal
  open={modalOpen}
  meta={createMeta}
  onClose={() => (modalOpen = false)}
  onCreated={handleCreated}
/>

<ConfirmDialog
  open={leaveTarget !== null}
  title={t('portal.leave.title')}
  message={t('portal.leave.message', { name: leaveTarget?.name ?? '' })}
  confirmLabel={t('portal.leave.confirm')}
  variant="danger"
  busy={leaveBusy}
  onConfirm={confirmLeave}
  onCancel={() => (leaveTarget = null)}
  testid="portal-leave-confirm"
/>

{#if toast.visible}
  <div class="shpd-toast" role="status">
    <span class="shpd-toast__msg">{toast.message}</span>
    <button type="button" class="shpd-toast__close" onclick={dismissToast} aria-label={t('common.close')}>×</button>
  </div>
{/if}

<style>
  .portal {
    width: 100%;
    max-width: 45rem;
    margin: 0 auto;
    padding: var(--shpd-space-xl);
  }

  /* Nadpis stránky je sdílený PageHeader (#149 D78) — třída dává jen mezeru
     pod ním. */
  .portal :global(.portal__header) {
    margin-bottom: var(--shpd-space-lg);
  }

  .portal__status {
    padding: var(--shpd-space-xl);
    text-align: center;
    font-size: var(--shpd-font-size-base);
    color: var(--shpd-color-text-secondary);
    background-color: var(--shpd-color-bg);
    border: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-lg);
  }

  .portal__empty-cta {
    margin-top: var(--shpd-space-md);
  }

  .portal__problem-text {
    margin: 0 0 var(--shpd-space-sm);
  }

  .portal__grid {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
  }

  .portal__card {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--shpd-space-md);
    padding: var(--shpd-space-md) var(--shpd-space-lg);
    background-color: var(--shpd-color-bg);
    border: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-lg);
    box-shadow: var(--shpd-shadow-sm);
  }

  .portal__card--pending {
    opacity: 0.85;
  }

  .portal__card-icon {
    flex-shrink: 0;
    color: var(--shpd-color-text-secondary);
  }

  .portal__card-body {
    flex: 1;
    min-width: 12rem;
  }

  /* Akce karty vpravo; na úzké obrazovce se zalomí pod název. */
  .portal__card-actions {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-sm);
    flex-shrink: 0;
    margin-left: auto;
  }

  /* Zdroj dat odpojení odmítl — ikona a věta na pozadí karty. */
  .portal__leave-error {
    display: flex;
    align-items: flex-start;
    gap: var(--shpd-space-xs);
    margin-top: var(--shpd-space-xs);
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-danger-text);
  }

  .portal__card-name {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-sm);
    font-size: var(--shpd-font-size-base);
    font-weight: 600;
    color: var(--shpd-color-text);
  }

  .portal__badge {
    padding: 0.0625rem var(--shpd-space-sm);
    font-size: var(--shpd-font-size-sm);
    font-weight: 500;
    color: var(--shpd-color-accent);
    background-color: var(--shpd-color-accent-soft);
    border-radius: var(--shpd-radius-full);
  }

  .portal__card-stats {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-sm);
    margin-top: var(--shpd-space-xs);
    font-size: var(--shpd-font-size-sm);
  }

  .portal__pending {
    display: inline-block;
    padding: 0.0625rem var(--shpd-space-sm);
    font-weight: 500;
    color: var(--shpd-color-accent);
    background-color: var(--shpd-color-accent-soft);
    border-radius: var(--shpd-radius-full);
  }

  .portal__creating {
    display: inline-flex;
    align-items: center;
    gap: var(--shpd-space-xs);
    padding: 0.0625rem var(--shpd-space-sm);
    font-weight: 500;
    color: var(--shpd-color-accent);
    background-color: var(--shpd-color-accent-soft);
    border-radius: var(--shpd-radius-full);
  }

  .portal__spinner {
    display: inline-flex;
    animation: portal-spin 1s linear infinite;
  }

  @keyframes portal-spin {
    from { transform: rotate(0deg); }
    to { transform: rotate(360deg); }
  }

  /* Ikona varování na pozadí karty (barva `danger-text`) a vedle ní štítek
     — text na tónovaném podkladu jen přes sdílený Badge (#153 D90). */
  .portal__failed {
    display: inline-flex;
    align-items: center;
    gap: var(--shpd-space-xs);
    color: var(--shpd-color-danger-text);
  }

  .portal__failed-hint {
    color: var(--shpd-color-text-secondary);
  }

  .portal__all-done {
    display: inline-flex;
    align-items: center;
    gap: var(--shpd-space-xs);
    color: var(--shpd-color-success-text);
  }

  .portal__enter {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-xs);
    flex-shrink: 0;
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    font-size: var(--shpd-font-size-sm);
    font-weight: 500;
    color: var(--shpd-color-text-on-fill);
    background-color: var(--shpd-color-primary);
    border-radius: var(--shpd-radius-md);
    text-decoration: none;
    transition: background-color 0.15s;
  }

  .portal__enter:hover {
    background-color: var(--shpd-color-primary-hover);
  }

  /* Minimální toast — fixed dole na střed, auto-dismiss ~8 s
     (vzor Dashboard.svelte — app nemá sdílenou toast infra). */
  .shpd-toast {
    position: fixed;
    left: 50%;
    bottom: calc(var(--shpd-space-lg) + var(--shpd-statusbar-offset));
    transform: translateX(-50%);
    z-index: 1000;
    display: flex;
    align-items: center;
    gap: var(--shpd-space-md);
    max-width: min(90vw, 35rem);
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    background: var(--shpd-color-text);
    color: var(--shpd-color-bg);
    border-radius: var(--shpd-radius-md);
    box-shadow: var(--shpd-shadow-lg, 0 4px 16px rgba(0, 0, 0, 0.25));
    font-size: var(--shpd-font-size-sm);
  }

  .shpd-toast__msg {
    flex: 1;
    min-width: 0;
  }

  .shpd-toast__close {
    flex-shrink: 0;
    border: none;
    background: none;
    color: var(--shpd-color-bg);
    font-size: 1.1rem;
    line-height: 1;
    cursor: pointer;
    padding: 0 var(--shpd-space-xs);
    opacity: 0.7;
  }

  .shpd-toast__close:hover {
    opacity: 1;
  }
</style>
