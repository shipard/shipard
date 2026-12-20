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
  import StatusScreen from './components/ui/StatusScreen.svelte';
  import CenteredScreen from './components/ui/CenteredScreen.svelte';
  import Notice from './components/ui/Notice.svelte';
  import Button from './components/ui/Button.svelte';
  import { currentMiniAppId } from './miniApps/route.js';
  import { t } from './i18n/index.js';
  import { appInfoStore } from './stores/appInfo.svelte.js';
  import { nativeStore } from './stores/native.svelte.js';

  // Dokument na adrese `/app/<id>/` je miniaplikace (#184): přihlášený
  // uživatel dostane místo hlavní aplikace jejího hostitele. Adresa se za
  // běhu nemění (start ji po návratu z přihlášení přepisuje před mountem).
  const miniAppId = currentMiniAppId();

  // Rozdělení buildu (#184 U9): obal hlavní aplikace i hostitel
  // miniaplikací jsou samostatné chunky — miniaplikace hlavní aplikaci
  // nestahuje a naopak. Přihlášení a stavová obrazovka zůstávají společné.
  //
  // Oba `import()` stojí v šabloně každý ve své větvi, ne v jedné funkci:
  // Vite dává dynamickému importu seznam chunků k přednačtení a dva
  // importy v jednom výrazu (ternár, i ten, který z `if` / `return` udělá
  // až minifikátor) dostanou jeden společný — miniaplikace pak přednačte
  // celý chunk hlavní aplikace. Hotový build hlídá `scripts/check-chunks.mjs`.

  function reload() {
    window.location.reload();
  }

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

{#snippet loadFailed()}
  <CenteredScreen testid="app-load-failed">
    <div class="shpd-app-load-failed">
      <Notice tone="danger" title={t('app.loadFailed.title')}>
        {t('app.loadFailed.text')}
      </Notice>
      <Button label={t('app.loadFailed.reload')} variant="primary" onclick={reload} />
    </div>
  </CenteredScreen>
{/snippet}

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
       ne-admin dostává serverem ořezanou navigaci, portál je panel.
       Na adrese miniaplikace je místo něj hostitel miniaplikací. Chunk,
       který se nestáhl (výpadek sítě, nová verze na serveru), končí
       hláškou s obnovením stránky. -->
  {#if miniAppId}
    {#await import('./components/miniApps/MiniAppHost.svelte') then host}
      <host.default {miniAppId} />
    {:catch}
      {@render loadFailed()}
    {/await}
  {:else}
    {#await import('./components/layout/AppShell.svelte') then shell}
      <shell.default />
    {:catch}
      {@render loadFailed()}
    {/await}
  {/if}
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

<style>
  .shpd-app-load-failed {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: var(--shpd-space-md);
  }
</style>
