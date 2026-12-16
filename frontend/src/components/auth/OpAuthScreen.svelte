<script>
  import { onMount } from 'svelte';
  import { opAuth } from '../../stores/opAuth.svelte.js';
  import { approveOpAuth } from '../../api/oidcOp.js';
  import { t } from '../../i18n/index.js';
  import Notice from '../ui/Notice.svelte';
  import AuthScreen from './AuthScreen.svelte';
  import { translateError } from '../../i18n/errors.js';

  // Schválení OIDC OP transakce (session bridge D10): mountuje se jen
  // s přihlášenou session a pending opAuth.txn. Úspěch = plná navigace
  // zpět na klientský DS (obrazovka zůstává na „Přesměrování…"), chyba
  // (expirovaná/použitá transakce) = hláška + návrat na portál.
  let errorMessage = $state(null);

  onMount(async () => {
    const response = await approveOpAuth(opAuth.txn);
    if (response?.success && response.data?.redirect) {
      window.location = response.data.redirect;
      return;
    }
    errorMessage = response?.error ? translateError(response.error) : t('common.unknownError');
  });

  function backToPortal() {
    // Vyčištění pending transakce — App.svelte spadne na portál/app shell.
    opAuth.clear();
  }
</script>

<AuthScreen>

  {#if errorMessage}
    <div class="shpd-login__notice"><Notice tone="danger">{t('opAuth.error')}</Notice></div>
    <p class="shpd-login__intro">{errorMessage}</p>
    <button class="shpd-login__button" type="button" onclick={backToPortal}>
      {t('opAuth.backToPortal')}
    </button>
  {:else}
    <p class="shpd-login__status">{t('opAuth.redirecting')}</p>
  {/if}
</AuthScreen>
