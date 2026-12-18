<script>
  // Nastavení → Aplikace → Doplňky (tasks/addons-settings-page.md, #178):
  // seznam doplňků zdroje dat se stavem, zapnutí / vypnutí / dokončení
  // a historie změn. Jen pro administrátora (server: `AddonsController`).
  //
  // Změna běží na serveru odpojená (POST → 202): stránka se po dobu běhu
  // sama obnovuje a po doběhnutí oznámí výsledek a obnoví navigaci — sekce
  // doplňku se objeví nebo zmizí bez obnovení stránky (D7, U9).
  //
  // Doplněk s `managed` spravuje správce serveru z konzole (#216 D5): stránka
  // ho ukáže s větou místo tlačítek.
  //
  // Co jde s doplňkem dělat, říká server (`addon.actions`, D12); stav,
  // tlačítka, obsah dialogu a texty výsledků počítají čisté funkce
  // v `utils/addons.js`.
  import { onMount } from 'svelte';
  import Badge from '../ui/Badge.svelte';
  import Button from '../ui/Button.svelte';
  import Card from '../ui/Card.svelte';
  import ConfirmDialog from '../ui/ConfirmDialog.svelte';
  import Modal from '../ui/Modal.svelte';
  import Notice from '../ui/Notice.svelte';
  import PageHeader from '../ui/PageHeader.svelte';
  import TableScroll from '../ui/TableScroll.svelte';
  import { t } from '../../i18n/index.js';
  import { translateError } from '../../i18n/errors.js';
  import { resolveIcon } from '../../icons.js';
  import { formatDateTime } from '../../utils/formatDate.js';
  import { navigationStore } from '../../stores/navigation.svelte.js';
  import { paletteStore } from '../../stores/palette.svelte.js';
  import { noticeStore } from '../../stores/notice.svelte.js';
  import {
    fetchAddons,
    fetchDisableCheck,
    enableAddon,
    disableAddon,
    finishAddon,
  } from '../../api/addons.js';
  import {
    stateBadge,
    addonButtons,
    managedNote,
    needsPolling,
    finishedChange,
    changeToast,
    changeOutcome,
    changeActionKey,
    changeAuthor,
    disableDialog,
    ruleMessage,
  } from '../../utils/addons.js';

  const POLL_INTERVAL_MS = 2000;

  let { item = null } = $props();
  const pageIcon = $derived(item?.icon ? resolveIcon(item.icon) : undefined);

  let loading = $state(true);
  let loadError = $state(null);
  let data = $state(null);

  // Chyba poslední akce (nad seznamem) a doplněk, jehož požadavek právě letí.
  let actionError = $state(null);
  let pendingId = $state(null);

  // Změna, jejíž doběhnutí stránka sleduje — založená tady, nebo zahlédnutá
  // jako běžící (jiný administrátor, konzole).
  let watchedChangeId = null;

  // Potvrzení Zapnout / Dokončit: { addon, action } | null.
  let confirmTarget = $state(null);
  // Dialog Vypnout: { addon, check, error } | null; `check` je odpověď
  // `disable-check` (nebo `details` chyby 409).
  let disableTarget = $state(null);
  let disableLoadingId = $state(null);

  const polling = $derived(needsPolling(data));
  const dialog = $derived(disableTarget ? disableDialog(disableTarget.check) : null);

  function errorText(error) {
    if (error?.code === 'ADDON_RULES') {
      const rule = ruleMessage(error);
      return t(rule.key, rule.params);
    }
    return translateError(error);
  }

  function authorText(change) {
    const author = changeAuthor(change);
    return author.text ?? t(author.key, author.params);
  }

  /** Nová odpověď serveru: sledování změny, a když doběhla, výsledek. */
  async function apply(next) {
    const finished = finishedChange(watchedChangeId, next);
    data = next;
    if (next.change) {
      watchedChangeId = next.change.id;
    } else if (!next.busy) {
      watchedChangeId = null;
    }
    if (finished) {
      await changeFinished(finished);
    }
  }

  /**
   * Změna doběhla: oznámení a obnovení navigace (D7, U9) — strom Nastavení,
   * strom aplikace i uložené stromy palety příkazů. Navigace se obnovuje
   * i po neúspěchu: nedokončená změna už `main.json` změnila.
   */
  async function changeFinished(change) {
    const toast = changeToast(change);
    noticeStore.show(t(toast.key, toast.params), { level: toast.level });
    await navigationStore.refreshAfterModulesChange();
    paletteStore.resetSources();
  }

  async function load() {
    loading = true;
    loadError = null;
    try {
      const result = await fetchAddons();
      if (result?.success) {
        await apply(result.data);
      } else {
        loadError = translateError(result?.error);
      }
    } catch (err) {
      loadError = t('addons.error.loadFailed');
      console.error('[AddonsPanel] load failed', err);
    } finally {
      loading = false;
    }
  }

  /** Tiché obnovení — chyba nechává poslední známý stav (server může být uprostřed změny). */
  async function refresh() {
    try {
      const result = await fetchAddons();
      if (result?.success) {
        await apply(result.data);
      }
    } catch {
      // Odpověď mimo JSON nebo výpadek sítě během upgradu — zkusí se znovu.
    }
  }

  // Obnovování po dobu běžící změny, jen když je stránka vidět (D4). Závisí
  // jen na `polling`, aby každá odpověď interval nezakládala znovu.
  $effect(() => {
    if (!polling) return;

    const tick = () => {
      if (!document.hidden) refresh();
    };
    const onVisible = () => {
      if (!document.hidden) refresh();
    };
    const interval = setInterval(tick, POLL_INTERVAL_MS);
    document.addEventListener('visibilitychange', onVisible);

    return () => {
      clearInterval(interval);
      document.removeEventListener('visibilitychange', onVisible);
    };
  });

  function startAction(addon, action) {
    actionError = null;
    if (action === 'disable') {
      openDisable(addon);
    } else {
      confirmTarget = { addon, action };
    }
  }

  /** Odeslání změny; 202 = založená, stránka ji začne sledovat. */
  async function submit(addon, request) {
    pendingId = addon.id;
    try {
      const result = await request();
      if (result?.success) {
        watchedChangeId = result.data?.change?.id ?? watchedChangeId;
        await refresh();
        return { ok: true };
      }
      return { ok: false, error: result?.error ?? null };
    } catch (err) {
      console.error('[AddonsPanel] action failed', err);
      return { ok: false, error: null };
    } finally {
      pendingId = null;
    }
  }

  async function confirmAction() {
    const { addon, action } = confirmTarget;
    const result = await submit(addon, () => (action === 'finish' ? finishAddon(addon.id) : enableAddon(addon.id)));
    confirmTarget = null;
    if (!result.ok) {
      actionError = errorText(result.error);
      // Stav se mohl mezitím změnit (jiný administrátor) — ukázat aktuální.
      await refresh();
    }
  }

  /** Vypnout: nejdřív kontroly doplňku, dialog ukáže jejich nálezy (D8, D10). */
  async function openDisable(addon) {
    disableLoadingId = addon.id;
    try {
      const result = await fetchDisableCheck(addon.id);
      if (result?.success) {
        disableTarget = { addon, check: result.data, error: null };
      } else {
        actionError = errorText(result?.error);
        await refresh();
      }
    } catch (err) {
      actionError = t('addons.error.checkFailed');
      console.error('[AddonsPanel] disable check failed', err);
    } finally {
      disableLoadingId = null;
    }
  }

  async function confirmDisable() {
    const { addon, check } = disableTarget;
    const result = await submit(addon, () => disableAddon(addon.id, dialog.fingerprint));
    if (result.ok) {
      disableTarget = null;
      return;
    }

    const code = result.error?.code;
    if (code === 'ADDON_DISABLE_BLOCKED' || code === 'ADDON_DISABLE_UNCONFIRMED') {
      // Nálezy se od otevření dialogu změnily — překreslit je; potvrzuje se
      // vždy to, co uživatel právě vidí.
      disableTarget = {
        addon,
        check: { ...check, ...(result.error.details ?? {}) },
        error: t('addons.disable.changed'),
      };
      return;
    }
    disableTarget = null;
    actionError = errorText(result.error);
    await refresh();
  }

  function closeDisable() {
    if (pendingId !== null) return;
    disableTarget = null;
  }

  onMount(load);
</script>

<div class="shpd-addons" data-testid="addons-panel">
  <PageHeader title={t('addons.title')} icon={pageIcon} />
  <p class="shpd-addons__intro">{t('addons.intro')}</p>

  {#if loading}
    <p class="shpd-addons__state">{t('common.loading')}</p>
  {:else if loadError}
    <div class="shpd-addons__notice"><Notice tone="danger">{loadError}</Notice></div>
  {:else if data}
    {#if !data.available}
      <div class="shpd-addons__notice"><Notice tone="warning">{t('addons.unavailable')}</Notice></div>
    {:else if data.busy && !data.change}
      <div class="shpd-addons__notice"><Notice tone="info">{t('addons.upgradeRunning')}</Notice></div>
    {/if}
    {#if actionError}
      <div class="shpd-addons__notice"><Notice tone="danger">{actionError}</Notice></div>
    {/if}

    {#if data.addons.length === 0}
      <p class="shpd-addons__state">{t('addons.empty')}</p>
    {:else}
      <ul class="shpd-addons__list">
        {#each data.addons as addon (addon.id)}
          {@const badge = stateBadge(addon.state)}
          {@const buttons = addonButtons(addon)}
          {@const managed = managedNote(addon)}
          <Card as="li" title={addon.name} headingLevel={2} data-testid="addon-{addon.id}">
            {#snippet aside()}
              <Badge style={badge.style} label={t(badge.labelKey)} data-testid="addon-state" />
            {/snippet}

            {#if addon.description}
              <p class="shpd-addons__description">{addon.description}</p>
            {/if}

            {#if managed}
              <p class="shpd-addons__note" data-testid="addon-managed">{t(managed)}</p>
            {/if}

            {#if addon.state === 'dependency' && addon.requiredBy.length > 0}
              <p class="shpd-addons__note">
                {t('addons.requiredBy', { modules: addon.requiredBy.map((m) => m.name).join(', ') })}
              </p>
            {/if}

            {#if addon.state === 'incomplete'}
              <div class="shpd-addons__notice">
                <Notice tone="danger" title={t('addons.incomplete.title')}>
                  <p class="shpd-addons__incomplete-text">{t('addons.incomplete.text')}</p>
                  {#if addon.outputTail}
                    <details class="shpd-addons__output">
                      <summary>{t('addons.incomplete.output')}</summary>
                      <pre>{addon.outputTail}</pre>
                    </details>
                  {/if}
                </Notice>
              </div>
            {/if}

            {#if addon.help.length > 0 || buttons.length > 0}
            <div class="shpd-addons__footer">
              {#if addon.help.length > 0}
                <p class="shpd-addons__help">
                  <span class="shpd-addons__help-label">{t('addons.help')}</span>
                  {#each addon.help as link, index (link.url)}
                    {#if index > 0}<span aria-hidden="true">{' · '}</span>{/if}
                    <a href={link.url} target="_blank" rel="noopener noreferrer">{link.title}</a>
                  {/each}
                </p>
              {/if}
              {#if buttons.length > 0}
                <div class="shpd-addons__actions">
                  {#each buttons as button (button.id)}
                    <Button
                      label={t(button.labelKey)}
                      variant={button.variant}
                      size="sm"
                      disabled={pendingId !== null || disableLoadingId !== null}
                      loading={disableLoadingId === addon.id && button.id === 'disable'}
                      onclick={() => startAction(addon, button.id)}
                      testid="addon-{button.id}"
                    />
                  {/each}
                </div>
              {/if}
            </div>
            {/if}
          </Card>
        {/each}
      </ul>
    {/if}

    <section class="shpd-addons__history">
      <h2 class="shpd-addons__subtitle">{t('addons.history.title')}</h2>
      {#if data.history.length === 0}
        <p class="shpd-addons__state">{t('addons.history.empty')}</p>
      {:else}
        <TableScroll>
          <table class="shpd-addons__table" data-testid="addons-history">
            <thead>
              <tr>
                <th>{t('addons.history.when')}</th>
                <th>{t('addons.history.addon')}</th>
                <th>{t('addons.history.action')}</th>
                <th>{t('addons.history.who')}</th>
                <th>{t('addons.history.result')}</th>
              </tr>
            </thead>
            <tbody>
              {#each data.history as change (change.id)}
                {@const outcome = changeOutcome(change)}
                <tr>
                  <td class="shpd-addons__nowrap">{formatDateTime(change.created)}</td>
                  <td>{change.moduleName}</td>
                  <td>{t(changeActionKey(change))}</td>
                  <td>{authorText(change)}</td>
                  <td class="shpd-addons__result shpd-addons__result--{outcome.tone}">
                    {t(outcome.labelKey)}{#if change.forced}{' '}<span class="shpd-addons__forced">{t('addons.history.forced')}</span>{/if}
                  </td>
                </tr>
              {/each}
            </tbody>
          </table>
        </TableScroll>
      {/if}
    </section>
  {/if}
</div>

{#if confirmTarget}
  <ConfirmDialog
    open
    title={t(confirmTarget.action === 'finish' ? 'addons.finish.title' : 'addons.enable.title', { name: confirmTarget.addon.name })}
    message={t(confirmTarget.action === 'finish' ? 'addons.finish.message' : 'addons.enable.message')}
    confirmLabel={t(confirmTarget.action === 'finish' ? 'addons.action.finish' : 'addons.action.enable')}
    busy={pendingId !== null}
    onConfirm={confirmAction}
    onCancel={() => { confirmTarget = null; }}
    testid="addon-confirm"
  />
{/if}

{#if disableTarget && dialog}
  <Modal
    title={t('addons.disable.title', { name: disableTarget.addon.name })}
    open
    onClose={closeDisable}
    width="34rem"
    fixedSize
    testid="addon-disable-dialog"
  >
    <div class="shpd-addons__dialog">
      {#if disableTarget.error}
        <Notice tone="info">{disableTarget.error}</Notice>
      {/if}
      {#if dialog.blocks.length > 0}
        <Notice tone="danger" title={t('addons.disable.blocked')} items={dialog.blocks} data-testid="addon-disable-blocks" />
      {/if}
      {#if dialog.warnings.length > 0}
        <Notice tone="warning" title={t('addons.disable.warnings')} items={dialog.warnings} data-testid="addon-disable-warnings" />
      {/if}
      <p class="shpd-addons__dialog-text">{t('addons.disable.message')}</p>
      {#if dialog.modules.length > 1}
        <p class="shpd-addons__dialog-text">
          {t('addons.disable.modules', { modules: dialog.modules.join(', ') })}
        </p>
      {/if}
    </div>

    {#snippet footer()}
      <Button
        label={t('common.cancel')}
        variant="secondary"
        disabled={pendingId !== null}
        onclick={closeDisable}
        testid="addon-disable-cancel"
      />
      <Button
        label={t('addons.action.disable')}
        variant="danger"
        disabled={!dialog.canConfirm || pendingId !== null}
        loading={pendingId !== null}
        onclick={confirmDisable}
        testid="addon-disable-ok"
      />
    {/snippet}
  </Modal>
{/if}

<style>
  .shpd-addons {
    padding: var(--shpd-space-lg);
    max-width: 56.25rem;
    container-type: inline-size;
  }

  .shpd-addons__intro {
    margin-top: var(--shpd-space-xs);
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-addons__state {
    margin-top: var(--shpd-space-sm);
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-sm);
  }

  /* Hlášky jsou sdílená Notice — obal dává jen mezeru nad ní. */
  .shpd-addons__notice {
    margin-top: var(--shpd-space-sm);
  }

  .shpd-addons__list {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
    margin: var(--shpd-space-lg) 0 0;
    padding: 0;
    list-style: none;
  }

  .shpd-addons__description {
    margin: 0;
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-addons__note {
    margin: var(--shpd-space-xs) 0 0;
    font-size: var(--shpd-font-size-sm);
  }

  .shpd-addons__incomplete-text {
    margin: 0;
  }

  .shpd-addons__output {
    margin-top: var(--shpd-space-xs);
  }

  .shpd-addons__output summary {
    cursor: pointer;
  }

  .shpd-addons__output pre {
    margin: var(--shpd-space-xs) 0 0;
    max-height: 16rem;
    overflow: auto;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    font-family: var(--shpd-font-family-mono);
    font-size: var(--shpd-font-size-xs);
  }

  /* Patička karty: odkazy na nápovědu vlevo, tlačítka vpravo. */
  .shpd-addons__footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--shpd-space-md);
    margin-top: var(--shpd-space-sm);
  }

  .shpd-addons__help {
    margin: 0;
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-addons__help-label {
    margin-right: var(--shpd-space-xs);
  }

  .shpd-addons__actions {
    display: flex;
    gap: var(--shpd-space-sm);
    margin-left: auto;
  }

  .shpd-addons__history {
    margin-top: var(--shpd-space-xl);
  }

  .shpd-addons__subtitle {
    margin: 0 0 var(--shpd-space-sm);
    font-size: var(--shpd-font-size-base);
    font-weight: 600;
  }

  .shpd-addons__table {
    width: 100%;
    border-collapse: collapse;
    font-size: var(--shpd-font-size-sm);
  }

  .shpd-addons__table th,
  .shpd-addons__table td {
    padding: var(--shpd-space-xs) var(--shpd-space-sm);
    border-bottom: 1px solid var(--shpd-color-border);
    text-align: left;
    vertical-align: top;
  }

  .shpd-addons__table th {
    font-size: var(--shpd-font-size-xs);
    font-weight: 500;
    color: var(--shpd-color-text-secondary);
  }

  .shpd-addons__nowrap {
    white-space: nowrap;
  }

  .shpd-addons__result--success {
    color: var(--shpd-color-success-text);
  }

  .shpd-addons__result--warning {
    color: var(--shpd-color-warning-text);
  }

  .shpd-addons__result--danger {
    color: var(--shpd-color-danger-text);
  }

  .shpd-addons__forced {
    color: var(--shpd-color-text-secondary);
  }

  .shpd-addons__dialog {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-sm);
  }

  .shpd-addons__dialog-text {
    margin: 0;
  }

  /* Úzká stránka (telefon): tlačítka pod odkazy, na celou šířku řádku. */
  @container (max-width: 30rem) {
    .shpd-addons__footer {
      flex-direction: column;
      align-items: stretch;
    }

    .shpd-addons__actions {
      margin-left: 0;
      justify-content: flex-end;
    }
  }
</style>
