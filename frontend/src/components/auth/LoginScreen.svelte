<script>
  import { login, oidcStartUrl, exchangeOidc, forgotPassword } from '../../api/auth.js';
  import { authStore } from '../../stores/auth.svelte.js';
  import { opAuth } from '../../stores/opAuth.svelte.js';
  import { appInfoStore } from '../../stores/appInfo.svelte.js';
  import { loginNotice } from '../../stores/loginNotice.svelte.js';
  import { language, t } from '../../i18n/index.js';
  import { translateError } from '../../i18n/errors.js';
  import Notice from '../ui/Notice.svelte';
  import AuthScreen from './AuthScreen.svelte';
  import { currentMiniAppId, signInReturnUrl } from '../../miniApps/route.js';
  import { miniAppReturnTo } from '../../utils/miniAppRoute.js';
  import { startProviderSignIn } from '../../native/externalAuth.js';

  let { onSuccess } = $props();

  let loginName = $state('');
  let password = $state('');
  let loading = $state(false);
  // Předvyplněná chyba z OIDC redirectu (?login_error=…) — main.js ji uloží
  // do loginNotice před mountem.
  let errorMessage = $state(loginNotice.error ? t(`login.error.${loginNotice.error}`) : '');
  // Úspěšná flash hláška (např. heslo nastavené na SetPasswordScreen).
  let successMessage = $state(
    loginNotice.type === 'success' ? t(`login.notice.${loginNotice.code}`) : ''
  );

  // Inline režim „Zapomenuté heslo?" — identifier + submit, odpověď je vždy
  // stejná (anti-enumerace řeší server).
  let forgotMode = $state(false);
  let forgotIdentifier = $state('');
  let forgotSent = $state(false);

  // Auth politika z /_app/info: než se načte (null), zobrazuje se lokální
  // formulář bez provider tlačítek — bezpečný default shodný s dneškem.
  const localEnabled = $derived(appInfoStore.auth?.local !== false);
  const providers = $derived(appInfoStore.auth?.providers ?? []);

  let loginInput = $state(null);

  $effect(() => {
    loginInput?.focus();
  });

  // Přihlášení v systémovém přihlašovacím okně nativní aplikace právě běží
  // (#177 U83) — tlačítka poskytovatelů do jeho konce čekají.
  let externalSignIn = $state(false);

  async function startOidc(providerId) {
    if (externalSignIn) return;
    loginNotice.clear();
    // Rozjednaná OP transakce (?op_auth=…) by plnou navigaci na IdP
    // nepřežila — server ji vrátí v handoff redirectu (return_to). Stejně
    // se vrací id miniaplikace, ze které přihlášení začalo (#184 U2) —
    // poskytovatel vrací na /app/ a start adresu přepíše zpět. Transakce
    // OP má přednost, obojí najednou se neposílá.
    const returnTo = opAuth.txn ? `?op_auth=${opAuth.txn}` : miniAppReturnTo(currentMiniAppId());

    // V prohlížeči a pro Shipard ID navigace stránky jako vždy. V nativní
    // aplikaci s capability `auth.external` jde každý jiný poskytovatel
    // mostem (#177 U79): poskytovatelé vložené WebView odmítají a navigace
    // mimo povolené originy by skončila v Safari.
    externalSignIn = true;
    errorMessage = '';
    successMessage = '';
    const result = await startProviderSignIn({
      providerId,
      startUrl: (challenge) => oidcStartUrl(providerId, returnTo, challenge),
      origin: window.location.origin,
      navigate: (url) => { window.location.href = url; },
      exchange: exchangeOidc,
    });

    if (result.status === 'signedIn') {
      // Dál stejnou cestou jako po návratu od poskytovatele v prohlížeči:
      // relace je uložená a start aplikace na cílové adrese převezme
      // rozjednanou transakci OP nebo miniaplikaci.
      authStore.setAuth(result.response);
      window.location.replace(signInReturnUrl(result));
      return;
    }

    externalSignIn = false;
    if (result.status === 'error') {
      errorMessage = t(`login.error.${result.error}`);
    } else if (result.status === 'failed') {
      errorMessage = t('login.failed');
    }
    // 'cancelled' (uživatel okno zavřel) nic neukáže; 'navigated' = stránka odchází.
  }

  async function handleSubmit() {
    if (loading) return;

    loading = true;
    errorMessage = '';

    const response = await login(loginName, password);

    loading = false;

    if (response?.success) {
      authStore.setAuth(response);
      onSuccess?.();
    } else {
      errorMessage = response?.error ? translateError(response.error) : t('login.failed');
    }
  }

  function handleKeydown(event) {
    if (event.key === 'Enter') {
      handleSubmit();
    }
  }

  function enterForgotMode() {
    forgotMode = true;
    forgotSent = false;
    forgotIdentifier = loginName;
    errorMessage = '';
    successMessage = '';
    loginNotice.clear();
  }

  function exitForgotMode() {
    forgotMode = false;
    forgotSent = false;
  }

  async function handleForgotSubmit() {
    if (loading || forgotIdentifier.trim() === '') return;

    loading = true;
    try {
      await forgotPassword(forgotIdentifier.trim());
    } catch {
      // Odpověď je informačně prázdná — i síťovou chybu skryjeme za
      // jednotnou hlášku, ať flow nic neprozrazuje.
    }
    loading = false;
    forgotSent = true;
  }

  function handleForgotKeydown(event) {
    if (event.key === 'Enter') {
      handleForgotSubmit();
    }
  }

  // Discreet picker v patce karty — Phase 1B varianta B. Native <select>:
  // klávesnice + a11y dostupné zadarmo, žádný vlastní open/close state,
  // a v sidebar dropdown už dropdown stejně máme. setMode() reloadne stránku.
  const languageOptions = [
    { value: 'cs',   labelKey: 'sidebar.language.cs' },
    { value: 'en',   labelKey: 'sidebar.language.en' },
    { value: 'auto', labelKey: 'sidebar.language.auto' },
  ];

  function handleLanguageChange(event) {
    language.setMode(event.target.value);
  }
</script>

<AuthScreen>

  {#if forgotMode}
    {#if forgotSent}
      <div class="shpd-login__notice"><Notice tone="success">{t('login.forgot.sent')}</Notice></div>
      <button class="shpd-login__button" type="button" onclick={exitForgotMode}>
        {t('login.forgot.backToLogin')}
      </button>
    {:else}
      <p class="shpd-login__intro">{t('login.forgot.intro')}</p>
      <div class="shpd-login__field">
        <label class="shpd-login__label" for="forgot-identifier">{t('login.forgot.identifier')}</label>
        <input
          id="forgot-identifier"
          class="shpd-login__input"
          type="text"
          autocomplete="username"
          disabled={loading}
          bind:value={forgotIdentifier}
          onkeydown={handleForgotKeydown}
          autocorrect="off" autocapitalize="off" spellcheck="false"
        />
      </div>
      <button
        class="shpd-login__button"
        type="button"
        disabled={loading}
        onclick={handleForgotSubmit}
      >
        {loading ? t('login.forgot.submitting') : t('login.forgot.submit')}
      </button>
      <button class="shpd-login__link" type="button" onclick={exitForgotMode}>
        {t('login.forgot.backToLogin')}
      </button>
    {/if}
  {:else}
  {#if localEnabled}
    <div class="shpd-login__field">
      <label class="shpd-login__label" for="login-name">{t('login.username')}</label>
      <input
        bind:this={loginInput}
        id="login-name"
        data-testid="login-name"
        class="shpd-login__input"
        type="text"
        autocomplete="username"
        disabled={loading}
        bind:value={loginName}
        onkeydown={handleKeydown}
        autocorrect="off" autocapitalize="off" spellcheck="false"
      />
    </div>

    <div class="shpd-login__field">
      <label class="shpd-login__label" for="login-password">{t('login.password')}</label>
      <input
        id="login-password"
        data-testid="login-password"
        class="shpd-login__input"
        type="password"
        autocomplete="current-password"
        disabled={loading}
        bind:value={password}
        onkeydown={handleKeydown}
      />
    </div>
  {/if}

  {#if successMessage}
    <div class="shpd-login__notice"><Notice tone="success">{successMessage}</Notice></div>
  {/if}

  {#if errorMessage}
    <div class="shpd-login__notice"><Notice tone="danger" data-testid="login-error">{errorMessage}</Notice></div>
  {/if}

  {#if localEnabled}
    <button
      class="shpd-login__button"
      type="button"
      disabled={loading}
      onclick={handleSubmit}
    >
      {loading ? t('login.submitting') : t('login.submit')}
    </button>
    <button class="shpd-login__link" type="button" onclick={enterForgotMode}>
      {t('login.forgot.link')}
    </button>
  {/if}

  {#if providers.length > 0}
    <!-- Oddělovač jen když je vidět i lokální formulář -->
    {#if localEnabled}
      <div class="shpd-login__divider">{t('login.providerHint')}</div>
    {/if}
    {#each providers as provider (provider.id)}
      <button
        class="shpd-login__provider"
        type="button"
        disabled={externalSignIn}
        onclick={() => startOidc(provider.id)}
      >
        {provider.label}
      </button>
    {/each}
  {/if}
  {/if}

  <div class="shpd-login__footer">
    <label class="shpd-login__lang-label" for="login-language">
      {t('login.languagePicker.label')}
    </label>
    <select
      id="login-language"
      class="shpd-login__lang-select"
      value={language.mode}
      onchange={handleLanguageChange}
    >
      {#each languageOptions as opt}
        <option value={opt.value}>{t(opt.labelKey)}</option>
      {/each}
    </select>
  </div>
</AuthScreen>

<style>
  .shpd-login__link {
    display: block;
    margin: var(--shpd-space-md) auto 0;
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
    background: none;
    border: none;
    cursor: pointer;
    text-decoration: underline;
  }

  .shpd-login__link:hover {
    color: var(--shpd-color-text);
  }

  .shpd-login__footer {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: var(--shpd-space-sm);
    margin-top: var(--shpd-space-lg);
    padding-top: var(--shpd-space-md);
    border-top: 1px solid var(--shpd-color-border);
  }

  .shpd-login__lang-label {
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-login__lang-select {
    padding: var(--shpd-space-xs) var(--shpd-space-sm);
    font-size: var(--shpd-font-size-sm);
    font-family: inherit;
    color: var(--shpd-color-text);
    background-color: var(--shpd-color-bg);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-sm);
    cursor: pointer;
  }

  .shpd-login__lang-select:focus {
    outline: none;
    border-color: var(--shpd-color-border-focus);
    box-shadow: 0 0 0 2px var(--shpd-color-focus-ring);
  }
</style>
