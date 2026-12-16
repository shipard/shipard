<script>
  // Obrazovka odkazu z e-mailu — reset hesla (`set-password`) a pozvánka
  // (`invite`, #44 D8). Reset je jen formulář hesla. Pozvánka nabízí způsoby
  // přihlášení podle politiky zdroje dat: formulář hesla a tlačítko za
  // každého poskytovatele; co z toho ukázat, říká čistá funkce
  // tokenScreenContent(). Token drží in-memory authAction store (main.js ho
  // vytáhl z URL před mountem). Heslo vrací na LoginScreen s flash hláškou;
  // poskytovatel odvede prohlížeč pryč a návrat už je běžné přihlášení.
  import { resetPassword, startInviteLink } from '../../api/auth.js';
  import { tokenScreenContent } from '../../api/authActions.js';
  import { authAction } from '../../stores/authAction.svelte.js';
  import { loginNotice } from '../../stores/loginNotice.svelte.js';
  import { appInfoStore } from '../../stores/appInfo.svelte.js';
  import { brandingUrl } from '../../api/app.js';
  import { t } from '../../i18n/index.js';
  import { translateError } from '../../i18n/errors.js';
  import Notice from '../ui/Notice.svelte';
  import CenteredScreen from '../ui/CenteredScreen.svelte';

  const MIN_LENGTH = 12;

  let password = $state('');
  let confirm = $state('');
  let loading = $state(false);
  let errorMessage = $state('');
  // INVALID_TOKEN je terminální — formulář nahradí hláška s návratem na login.
  let tokenInvalid = $state(false);

  // Poskytovatel, u kterého právě běží start připojení. Po úspěchu se
  // nenuluje — prohlížeč odchází a tlačítka mají zůstat zablokovaná.
  let linkingProvider = $state(null);

  const content = $derived(tokenScreenContent(authAction.kind, appInfoStore.auth));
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
    const response = await resetPassword(authAction.token, password);
    loading = false;

    if (response?.success) {
      loginNotice.set('password_set', 'success');
      authAction.clear();
      return;
    }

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

  function backToLogin() {
    loginNotice.clear();
    authAction.clear();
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
    <div class="shpd-login__notice"><Notice tone="danger">{t('setPassword.invalidToken')}</Notice></div>
    <button class="shpd-login__button" type="button" onclick={backToLogin}>
      {t('setPassword.backToLogin')}
    </button>
  {:else if content.empty}
    <!-- Pozvánka do zdroje dat bez jediného způsobu přihlášení — chyba
         nastavení, kterou pozvaný sám nevyřeší. -->
    <div class="shpd-login__notice"><Notice tone="danger">{t('invite.noMethod')}</Notice></div>
    <button class="shpd-login__button" type="button" onclick={backToLogin}>
      {t('setPassword.backToLogin')}
    </button>
  {:else}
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

<style>
  /* Obal a kartu dává CenteredScreen. Pravidla obsahu mají stejné třídy
     jako LoginScreen (Svelte styly jsou scoped per komponenta). */
  .shpd-login__logo {
    display: block;
    max-height: 3rem;
    max-width: 12.5rem;
    margin: 0 auto var(--shpd-space-md);
  }

  .shpd-login__heading {
    margin-bottom: var(--shpd-space-lg);
    font-size: var(--shpd-font-size-xl);
    font-weight: 700;
    color: var(--shpd-color-text);
    text-align: center;
  }

  .shpd-login__intro {
    margin-bottom: var(--shpd-space-md);
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-login__field {
    margin-bottom: var(--shpd-space-md);
  }

  .shpd-login__label {
    display: block;
    margin-bottom: var(--shpd-space-xs);
    font-size: var(--shpd-font-size-sm);
    font-weight: 500;
    color: var(--shpd-color-text-secondary);
  }

  /* Pole přihlašovací karty je záměrně větší než běžné pole (vlastní
     měřítko obrazovky); rámeček má od ovládacího prvku (#156 D109). */
  .shpd-login__input {
    display: block;
    width: 100%;
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    font-size: var(--shpd-font-size-base);
    color: var(--shpd-color-text);
    background-color: var(--shpd-color-bg);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    outline: none;
    transition: border-color 0.15s;
  }

  .shpd-login__input:focus {
    border-color: var(--shpd-color-border-focus);
    box-shadow: 0 0 0 3px var(--shpd-color-focus-ring);
  }

  .shpd-login__input:disabled {
    opacity: 0.6;
    cursor: not-allowed;
    border-color: var(--shpd-color-border);
  }

  .shpd-login__hint {
    margin-bottom: var(--shpd-space-md);
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  /* Hláška přihlášení (#137 D40): sdílená Notice, obal dává jen mezeru. */
  .shpd-login__notice {
    margin-bottom: var(--shpd-space-md);
  }

  .shpd-login__button {
    display: block;
    width: 100%;
    margin-top: var(--shpd-space-lg);
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    font-size: var(--shpd-font-size-base);
    font-weight: 500;
    color: var(--shpd-color-text-on-fill);
    background-color: var(--shpd-color-primary);
    border-radius: var(--shpd-radius-md);
    transition: background-color 0.15s;
  }

  .shpd-login__button:hover:not(:disabled) {
    background-color: var(--shpd-color-primary-hover);
  }

  .shpd-login__button:disabled {
    opacity: 0.6;
    cursor: not-allowed;
  }

  .shpd-login__divider {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-sm);
    margin: var(--shpd-space-lg) 0 var(--shpd-space-md);
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-login__divider::before,
  .shpd-login__divider::after {
    content: '';
    flex: 1;
    border-top: 1px solid var(--shpd-color-border);
  }

  .shpd-login__provider {
    display: block;
    width: 100%;
    margin-top: var(--shpd-space-sm);
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    font-size: var(--shpd-font-size-base);
    font-weight: 500;
    color: var(--shpd-color-text);
    background-color: var(--shpd-color-bg);
    border: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-md);
    transition: border-color 0.15s, background-color 0.15s;
  }

  .shpd-login__provider:hover:not(:disabled) {
    background-color: var(--shpd-color-bg-secondary);
    border-color: var(--shpd-color-border-focus);
  }

  .shpd-login__provider:disabled {
    opacity: 0.6;
    cursor: not-allowed;
  }
</style>
