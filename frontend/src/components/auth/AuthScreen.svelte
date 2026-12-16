<script>
  // Společný rám obrazovek kolem přihlášení (#44 D17): karta uprostřed,
  // logo firmy a nadpis. Používá ho přihlášení, odkaz z e-mailu, potvrzení
  // připojení účtu a schválení OIDC transakce; styly obsahu karty jsou
  // v `authScreen.css`. `heading` bez hodnoty = název aplikace.
  import { appInfoStore } from '../../stores/appInfo.svelte.js';
  import { brandingUrl } from '../../api/app.js';
  import { t } from '../../i18n/index.js';
  import CenteredScreen from '../ui/CenteredScreen.svelte';
  import './authScreen.css';

  let { heading = null, children } = $props();
</script>

<CenteredScreen>
  {#if appInfoStore.companyLogo}
    <img
      class="shpd-login__logo"
      src={brandingUrl('companyLogo', appInfoStore.companyLogo.hash)}
      alt=""
    />
  {/if}
  <h1 class="shpd-login__heading" data-testid="auth-screen-heading">
    {heading ?? appInfoStore.name ?? t('login.heading')}
  </h1>
  {@render children()}
</CenteredScreen>
