<script>
  // Připojení účtu poskytovatele pozvánkou po návratu od poskytovatele
  // (#44 D17). Účet se nepřipojí sám: u poskytovatele mohl být v prohlížeči
  // přihlášený někdo jiný. Obrazovka ukáže, který účet se připojí ke kterému
  // uživateli, varuje při jiném e-mailu a čeká na Připojit nebo Zrušit.
  // Tatáž obrazovka ukazuje chyby připojení (`?invite_error=`) — nezávisle
  // na tom, jestli je v prohlížeči někdo přihlášený (D19).
  // Kód drží in-memory authAction store (main.js ho vytáhl z URL).
  import { onMount } from 'svelte';
  import { cancelInviteLink, confirmInviteLink, fetchPendingLink } from '../../api/auth.js';
  import { browserSession, inviteErrorView } from '../../api/authActions.js';
  import { authAction } from '../../stores/authAction.svelte.js';
  import { authStore } from '../../stores/auth.svelte.js';
  import { signOut } from '../../stores/signOut.js';
  import { t } from '../../i18n/index.js';
  import { translateError } from '../../i18n/errors.js';
  import Notice from '../ui/Notice.svelte';
  import AuthScreen from './AuthScreen.svelte';

  // `onLeave` — obrazovka končí; kam dál, ví App.
  let { onLeave } = $props();

  // Konečná chyba připojení (kód `oidc_*`) — účet se nepřipojil a kód
  // potvrzení už neplatí, pomůže jen nové otevření pozvánky.
  let failedCode = $state(authAction.kind === 'invite-error' ? authAction.code : null);
  // Chyba, kterou jde zopakovat (síť, limit požadavků).
  let errorMessage = $state('');
  let pending = $state(null);
  let cancelled = $state(false);
  // Běžící akce: 'confirm' | 'cancel' | null.
  let busy = $state(null);

  const failure = $derived(failedCode === null ? null : inviteErrorView(failedCode));
  const session = $derived(
    browserSession(authStore.isAuthenticated ? authStore.user : null, pending?.user.login),
  );
  const mismatchText = $derived.by(() => {
    if (!pending?.emailMismatch) return '';
    const email = pending.user.email ?? t('linkConfirm.noEmail');
    return pending.account.email
      ? t('linkConfirm.emailDiffers', { email })
      : t('linkConfirm.emailMissing', { email });
  });

  /** Volání API s kódem potvrzení; null = konečná nebo opakovatelná chyba už je na obrazovce. */
  async function call(request) {
    errorMessage = '';
    let response = null;
    try {
      response = await request(authAction.code);
    } catch {
      response = { error: { code: 'NETWORK_ERROR' } };
    }
    if (response?.success) return response;

    const code = response?.error?.code ?? '';
    if (code.startsWith('oidc_')) {
      failedCode = code;
    } else {
      errorMessage = response?.error ? translateError(response.error) : t('common.unknownError');
    }
    return null;
  }

  async function load() {
    const response = await call(fetchPendingLink);
    if (response) pending = response.data;
  }

  onMount(() => {
    if (failedCode === null) load();
  });

  async function confirm() {
    if (busy) return;
    busy = 'confirm';
    const response = await call(confirmInviteLink);
    if (!response) {
      busy = null;
      return;
    }
    // Relace jiného uživatele končí až teď, když je pozvaný připojený —
    // nepovedené potvrzení ho neodhlásí.
    if (session.relation === 'other') {
      await signOut();
    }
    authStore.setAuth(response);
    onLeave?.();
  }

  async function cancel() {
    if (busy) return;
    busy = 'cancel';
    const response = await call(cancelInviteLink);
    busy = null;
    if (response) cancelled = true;
  }
</script>

{#snippet leaveButton()}
  <button class="shpd-login__button" type="button" onclick={() => onLeave?.()}>
    {authStore.isAuthenticated ? t('tokenScreen.toApp') : t('setPassword.backToLogin')}
  </button>
{/snippet}

<AuthScreen heading={t('linkConfirm.heading')}>
  {#if failure}
    <div class="shpd-login__notice">
      <Notice tone="danger" data-testid="link-confirm-failed">{t(failure.textKey)}</Notice>
    </div>
    {#if failure.reopen}
      <p class="shpd-login__intro">{t('invite.error.reopen')}</p>
    {/if}
    {@render leaveButton()}
  {:else if cancelled}
    <div class="shpd-login__notice">
      <Notice tone="info" data-testid="link-confirm-cancelled">{t('linkConfirm.cancelled')}</Notice>
    </div>
    {@render leaveButton()}
  {:else if pending === null}
    {#if errorMessage}
      <div class="shpd-login__notice"><Notice tone="danger">{errorMessage}</Notice></div>
      <button class="shpd-login__button" type="button" onclick={load}>{t('tokenScreen.retry')}</button>
    {:else}
      <p class="shpd-login__status">{t('common.loading')}</p>
    {/if}
  {:else}
    <div class="shpd-link-confirm__account" data-testid="link-confirm-account">
      <div class="shpd-link-confirm__provider">{pending.account.provider}</div>
      {#if pending.account.name}
        <div class="shpd-link-confirm__name">{pending.account.name}</div>
      {/if}
      <div>{pending.account.email ?? t('linkConfirm.noEmail')}</div>
    </div>
    <p class="shpd-login__person" data-testid="link-confirm-person">
      {t('linkConfirm.target', {
        name: pending.user.fullName,
        login: pending.user.login,
        dataSource: pending.dataSource.name,
      })}
    </p>
    {#if mismatchText}
      <div class="shpd-login__notice">
        <Notice tone="warning" data-testid="link-confirm-mismatch">{mismatchText}</Notice>
      </div>
    {/if}
    {#if session.relation === 'other'}
      <div class="shpd-login__notice">
        <Notice tone="info" data-testid="token-screen-other-user">{t('tokenScreen.otherUser', { name: session.name })}</Notice>
      </div>
    {/if}
    {#if errorMessage}
      <div class="shpd-login__notice"><Notice tone="danger">{errorMessage}</Notice></div>
    {/if}
    <button
      class="shpd-login__button"
      type="button"
      data-testid="link-confirm-submit"
      disabled={busy !== null}
      onclick={confirm}
    >
      {busy === 'confirm' ? t('linkConfirm.submitting') : t('linkConfirm.submit')}
    </button>
    <button
      class="shpd-login__provider"
      type="button"
      data-testid="link-confirm-cancel"
      disabled={busy !== null}
      onclick={cancel}
    >
      {t('common.cancel')}
    </button>
  {/if}
</AuthScreen>

<style>
  .shpd-link-confirm__account {
    margin-bottom: var(--shpd-space-md);
    padding: var(--shpd-space-md);
    font-size: var(--shpd-font-size-base);
    color: var(--shpd-color-text);
    background-color: var(--shpd-color-bg-secondary);
    border: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-md);
    overflow-wrap: anywhere;
  }

  .shpd-link-confirm__provider {
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-link-confirm__name {
    font-weight: 500;
  }
</style>
