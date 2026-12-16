<script>
  // Obrazovka odkazu z e-mailu — reset hesla (`set-password`) a pozvánka
  // (`invite`, #44 D8). Reset je jen formulář hesla. Pozvánka nabízí způsoby
  // přihlášení podle politiky zdroje dat: formulář hesla a tlačítko za
  // každého poskytovatele; co z toho ukázat, říká čistá funkce
  // tokenScreenContent(). Komu odkaz patří a jestli ještě platí, zjistí
  // obrazovka hned při otevření (`token-info`, D18) — neplatný odkaz ukáže
  // rovnou hlášku. O podobě rozhoduje účel tokenu ze serveru, ne odkaz.
  // Má přednost před relací v prohlížeči (D19): jiného přihlášeného
  // uživatele dokončení odhlásí a obrazovka to předem napíše. Token drží in-memory authAction store (main.js ho
  // vytáhl z URL před mountem). Heslo vrací na LoginScreen s flash hláškou;
  // poskytovatel odvede prohlížeč pryč a návrat už je běžné přihlášení.
  import { onMount } from 'svelte';
  import { fetchTokenInfo, resetPassword, startInviteLink } from '../../api/auth.js';
  import { browserSession, tokenScreenContent } from '../../api/authActions.js';
  import { authAction } from '../../stores/authAction.svelte.js';
  import { authStore } from '../../stores/auth.svelte.js';
  import { signOut } from '../../stores/signOut.js';
  import { loginNotice } from '../../stores/loginNotice.svelte.js';
  import { appInfoStore } from '../../stores/appInfo.svelte.js';
  import { brandingUrl } from '../../api/app.js';
  import { t } from '../../i18n/index.js';
  import { translateError } from '../../i18n/errors.js';
  import Notice from '../ui/Notice.svelte';
  import CenteredScreen from '../ui/CenteredScreen.svelte';
  import './authScreen.css';

  // `onLeave` — obrazovka končí (hotovo, neplatný odkaz); kam dál, ví App.
  let { onLeave } = $props();

  const MIN_LENGTH = 12;

  // Odpověď `token-info`: null = ještě se ověřuje.
  let info = $state(null);
  // Ověření se nepovedlo dokončit (síť, limit požadavků) — jde zopakovat.
  let infoError = $state('');

  let password = $state('');
  let confirm = $state('');
  let loading = $state(false);
  let errorMessage = $state('');
  // INVALID_TOKEN je terminální — formulář nahradí hláška s návratem na login.
  let tokenInvalid = $state(false);

  // Poskytovatel, u kterého právě běží start připojení. Po úspěchu se
  // nenuluje — prohlížeč odchází a tlačítka mají zůstat zablokovaná.
  let linkingProvider = $state(null);

  const kind = $derived(
    info === null ? authAction.kind : (info.kind === 'invite' ? 'invite' : 'set-password'),
  );
  const content = $derived(tokenScreenContent(kind, appInfoStore.auth));
  const person = $derived(info === null ? null : { name: info.user.fullName, login: info.user.login });
  const session = $derived(
    browserSession(authStore.isAuthenticated ? authStore.user : null, info?.user.login),
  );
  const busy = $derived(loading || linkingProvider !== null);
  const intro = $derived.by(() => {
    if (!content.invite) return t('setPassword.intro');
    if (content.choice) return t('invite.intro.choice');
    return content.password ? t('invite.intro.password') : t('invite.intro.provider');
  });

  let passwordInput = $state(null);

  $effect(() => {
    passwordInput?.focus();
  });

  async function loadInfo() {
    infoError = '';
    let response = null;
    try {
      response = await fetchTokenInfo(authAction.token);
    } catch {
      // Síťová chyba — obecná hláška níž.
    }

    if (response?.success) {
      info = response.data;
    } else if (response?.error?.code === 'INVALID_TOKEN') {
      tokenInvalid = true;
    } else {
      infoError = translateError(response?.error ?? { code: 'NETWORK_ERROR' });
    }
  }

  onMount(loadInfo);

  async function handleSubmit() {
    if (busy) return;

    errorMessage = '';
    if (password.length < MIN_LENGTH) {
      errorMessage = t('setPassword.tooShort', { min: MIN_LENGTH });
      return;
    }
    if (password !== confirm) {
      errorMessage = t('setPassword.mismatch');
      return;
    }

    loading = true;
    let response = null;
    try {
      response = await resetPassword(authAction.token, password);
    } catch {
      response = { error: { code: 'NETWORK_ERROR' } };
    }

    if (response?.success) {
      // Relaci jiného uživatele ukončíme my; relace pozvaného zrušil server
      // spolu s nastavením hesla, zbývá zahodit neplatný token v prohlížeči.
      if (session.relation === 'other') {
        await signOut();
      } else if (session.relation === 'same') {
        authStore.clearAuth();
      }
      loginNotice.set('password_set', 'success');
      onLeave?.();
      return;
    }
    loading = false;

    if (response?.error?.code === 'INVALID_TOKEN') {
      tokenInvalid = true;
      return;
    }
    errorMessage = response?.error ? translateError(response.error) : t('common.unknownError');
  }

  async function startProvider(providerId) {
    if (busy) return;

    errorMessage = '';
    linkingProvider = providerId;

    let response = null;
    try {
      response = await startInviteLink(authAction.token, providerId);
    } catch {
      // Síťová chyba — obecná hláška níž.
    }

    const url = response?.success ? response.data?.url : null;
    if (typeof url === 'string' && url !== '') {
      window.location.href = url;
      return;
    }

    linkingProvider = null;
    if (response?.error?.code === 'INVALID_TOKEN') {
      tokenInvalid = true;
      return;
    }
    errorMessage = response?.error ? translateError(response.error) : t('common.unknownError');
  }

  function leave() {
    loginNotice.clear();
    onLeave?.();
  }

  function handleKeydown(event) {
    if (event.key === 'Enter') {
      handleSubmit();
    }
  }
</script>

<CenteredScreen>
  {#if appInfoStore.companyLogo}
    <img
      class="shpd-login__logo"
      src={brandingUrl('companyLogo', appInfoStore.companyLogo.hash)}
      alt=""
    />
  {/if}
  <h1 class="shpd-login__heading" data-testid="token-screen-heading">
    {#if content.invite}
      {appInfoStore.name ? t('invite.heading', { name: appInfoStore.name }) : t('invite.headingNoName')}
    {:else}
      {appInfoStore.name ?? t('login.heading')}
    {/if}
  </h1>

  {#if tokenInvalid}
    <div class="shpd-login__notice">
      <Notice tone="danger" data-testid="token-screen-invalid">{t('setPassword.invalidToken')}</Notice>
    </div>
    <button class="shpd-login__button" type="button" onclick={leave}>
      {authStore.isAuthenticated ? t('tokenScreen.toApp') : t('setPassword.backToLogin')}
    </button>
  {:else if infoError}
    <div class="shpd-login__notice"><Notice tone="danger" data-testid="token-screen-error">{infoError}</Notice></div>
    <button class="shpd-login__button" type="button" onclick={loadInfo}>
      {t('tokenScreen.retry')}
    </button>
  {:else if info === null}
    <p class="shpd-login__status">{t('tokenScreen.loading')}</p>
  {:else if content.empty}
    <!-- Pozvánka do zdroje dat bez jediného způsobu přihlášení — chyba
         nastavení, kterou pozvaný sám nevyřeší. -->
    <div class="shpd-login__notice"><Notice tone="danger">{t('invite.noMethod')}</Notice></div>
    <button class="shpd-login__button" type="button" onclick={leave}>
      {authStore.isAuthenticated ? t('tokenScreen.toApp') : t('setPassword.backToLogin')}
    </button>
  {:else}
    <p class="shpd-login__person" data-testid="token-screen-person">
      {content.invite ? t('tokenScreen.forInvite', person) : t('tokenScreen.forPassword', person)}
    </p>
    {#if session.relation === 'other'}
      <div class="shpd-login__notice">
        <Notice tone="info" data-testid="token-screen-other-user">{t('tokenScreen.otherUser', { name: session.name })}</Notice>
      </div>
    {/if}
    <p class="shpd-login__intro">{intro}</p>

    {#if content.password}
    <div class="shpd-login__field">
      <label class="shpd-login__label" for="set-password">{t('setPassword.password')}</label>
      <input
        bind:this={passwordInput}
        id="set-password"
        class="shpd-login__input"
        type="password"
        autocomplete="new-password"
        disabled={busy}
        bind:value={password}
        onkeydown={handleKeydown}
      />
    </div>

    <div class="shpd-login__field">
      <label class="shpd-login__label" for="set-password-confirm">{t('setPassword.confirm')}</label>
      <input
        id="set-password-confirm"
        class="shpd-login__input"
        type="password"
        autocomplete="new-password"
        disabled={busy}
        bind:value={confirm}
        onkeydown={handleKeydown}
      />
    </div>

    <p class="shpd-login__hint">{t('setPassword.policyHint', { min: MIN_LENGTH })}</p>
    {/if}

    {#if errorMessage}
      <div class="shpd-login__notice"><Notice tone="danger" data-testid="token-screen-error">{errorMessage}</Notice></div>
    {/if}

    {#if content.password}
    <button
      class="shpd-login__button"
      type="button"
      disabled={busy}
      onclick={handleSubmit}
    >
      {loading ? t('setPassword.submitting') : t('setPassword.submit')}
    </button>
    {/if}

    {#if content.providers.length > 0}
      <!-- Oddělovač jen když je vidět i formulář hesla (jako LoginScreen) -->
      {#if content.password}
        <div class="shpd-login__divider">{t('login.providerHint')}</div>
      {/if}
      {#each content.providers as provider (provider.id)}
        <button
          class="shpd-login__provider"
          type="button"
          data-testid="invite-provider-{provider.id}"
          disabled={busy}
          onclick={() => startProvider(provider.id)}
        >
          {linkingProvider === provider.id ? t('invite.provider.starting') : provider.label}
        </button>
      {/each}
    {/if}
  {/if}
</CenteredScreen>
