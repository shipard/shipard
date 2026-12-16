<script>
  import { authStore } from './stores/auth.svelte.js';
  import { authAction } from './stores/authAction.svelte.js';
  import { opAuth } from './stores/opAuth.svelte.js';
  import { startScreen } from './api/authActions.js';
  import { accountPrefs } from './stores/accountPrefs.svelte.js';
  import { avatarStore } from './stores/avatar.svelte.js';
  import LoginScreen from './components/auth/LoginScreen.svelte';
  import SetPasswordScreen from './components/auth/SetPasswordScreen.svelte';
  import LinkConfirmScreen from './components/auth/LinkConfirmScreen.svelte';
  import OpAuthScreen from './components/auth/OpAuthScreen.svelte';
  import AppShell from './components/layout/AppShell.svelte';
  import StatusScreen from './components/ui/StatusScreen.svelte';
  import { appInfoStore } from './stores/appInfo.svelte.js';
  import { nativeStore } from './stores/native.svelte.js';

  const screen = $derived(startScreen({
    unavailable: appInfoStore.unavailable,
    opAuth: Boolean(opAuth.txn),
    tokenKind: authAction.kind,
    authenticated: authStore.isAuthenticated,
  }));

  // Odchod z obrazovky odkazu z e-mailu a z potvrzení připojení účtu: na
  // přihlášení, nebo do aplikace,
  // když v prohlížeči relace je. Její preference start nenačítal (main.js).
  function handleTokenScreenLeave() {
    authAction.clear();
    if (authStore.isAuthenticated) {
      handleLoginSuccess();
    }
  }

  // Po úspěšném loginu načti per-user preference (vzhled, jazyk) ze serveru.
  function handleLoginSuccess() {
    accountPrefs.load();
    avatarStore.load();
  }
</script>

{#if screen === 'status'}
  <!-- Zavřený DS (suspended / maintenance / pending_deletion, #56): boot
       GET /_app/info vrátil 503 — stavová obrazovka místo čehokoli. -->
  <StatusScreen />
{:else if screen === 'opAuth'}
  <!-- Pending OIDC OP schválení (D10) — větev PŘED rozhodováním
       portál/shell, funguje pro adminy i ne-adminy. Bez session nejdřív
       LoginScreen; po loginu se authStore přepne a approve proběhne. -->
  <OpAuthScreen />
{:else if screen === 'token'}
  <!-- Odkaz z e-mailu má přednost před relací v prohlížeči (#44 D19). -->
  <SetPasswordScreen onLeave={handleTokenScreenLeave} />
{:else if screen === 'link'}
  <!-- Potvrzení připojení účtu pozvánkou a jeho chyby (#44 D17). -->
  <LinkConfirmScreen onLeave={handleTokenScreenLeave} />
{:else if screen === 'app'}
  <!-- Jednotný shell pro všechny přihlášené (revize D10, task hosting-07):
       ne-admin dostává serverem ořezanou navigaci, portál je panel. -->
  <AppShell />
{:else}
  <LoginScreen onSuccess={handleLoginSuccess} />
{/if}

<!-- Simulace mostu nativní aplikace (#177 U11): zapnutá je vždy vidět —
     pruh a panel nad čímkoli, i nad přihlášením. Panel se načítá až se
     simulací (dynamický import), do hlavního chunku nepatří. -->
{#if nativeStore.mock}
  {#await import('./components/native/NativeMockPanel.svelte') then panel}
    <panel.default />
  {/await}
{/if}
