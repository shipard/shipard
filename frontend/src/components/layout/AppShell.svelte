<script>
  // AppShell — globální starosti nad shelly (UI shells Fáze 4): resolver
  // shellu, load app navigace, Ctrl/Cmd+K, Ctrl/Cmd+B, badge polling, ThemePanel,
  // CommandPalette, ChatPanel. Samotný layout chrome (sidebar/drawer,
  // resp. horní menu) kreslí komponenty v components/shells/.
  //
  // Obal aplikace je sloupec na výšku okna: nahoře aktivní shell, pod ním
  // stavový řádek přes celou šířku (#128 D2) — jeden pro všechny shelly
  // i módy Nastavení a Účet. Shell řádek nekreslí a vlastní výšku nemá.
  import StatusBar from './StatusBar.svelte';
  import ThemePanel from './ThemePanel.svelte';
  import ChatPanel from '../chat/ChatPanel.svelte';
  import CommandPalette from '../chrome/CommandPalette.svelte';
  import GlobalToast from '../ui/GlobalToast.svelte';
  import { shellComponents } from '../shells/index.js';
  import { navigationStore } from '../../stores/navigation.svelte.js';
  import { layoutStore } from '../../stores/layout.svelte.js';
  import { chatPanelStore } from '../../stores/chatPanel.svelte.js';
  import { paletteStore } from '../../stores/palette.svelte.js';
  import { sectionBadgesStore } from '../../stores/sectionBadges.svelte.js';
  import { shellStore } from '../../stores/shell.svelte.js';
  import { statusItemsStore } from '../../stores/statusItems.svelte.js';
  import { applyStatusBarOffset } from '../../utils/statusBarOffset.js';
  import { sidebarPanelStore } from '../../stores/sidebarPanel.svelte.js';
  import { isPaletteShortcut, isSidebarShortcut } from '../../utils/shellShortcuts.js';

  // Resolver shellu (R2): alternativní shell jen na desktopu v app módu —
  // mobil (D5) i settings/account módy (D6) jedou vždy v sidebar-style
  // chrome. Přepnutí je soft swap komponenty: navigationStore přežije,
  // uživatel zůstane na aktivní položce (D4). Neznámé jméno padá na
  // sidebar (druhá pojistka vedle server allowlistu).
  const shellName = $derived(
    (!layoutStore.isMobile && navigationStore.mode === 'app')
      ? shellStore.effective
      : 'sidebar'
  );
  const ShellComponent = $derived(shellComponents[shellName] ?? shellComponents.sidebar);

  // App nav strom vlastní navigationStore (potřebují ho oba shelly
  // i paleta) — load při každém vstupu do app módu (refetch jako dřív,
  // starý strom drží do příchodu nového).
  $effect(() => {
    if (navigationStore.mode === 'app') navigationStore.loadAppNavTree();
  });

  // Panel custom vzhledu žije tady, ne v shellu — mobilní drawer má
  // transform (containing block pro position:fixed) a Sidebar overflow:
  // hidden, takže panel/Modal renderovaný uvnitř by se ořízl. Otevírá ho
  // ThemeField (Nastavení účtu → Základní) přes onOpenThemePanel probublaný
  // skrz shell → ContentArea; levý offset (CSS délka) hlásí aktivní shell
  // přes bind — sidebar podle své šířky a stavu, classic konstantou šířky pásu.
  let themePanelOpen = $state(false);
  let themePanelLeftOffset = $state('calc(var(--shpd-sidebar-width) + var(--shpd-space-sm))');

  function openThemePanel() {
    themePanelOpen = true;
  }

  // Globální zkratka Ctrl/Cmd+K otevírá command paletu (R7). Nereaguje,
  // když uživatel píše v inputu/textarea/contenteditable mimo paletu
  // (kolize s editací ve FormDialogu — čistá detekce „dialog otevřen"
  // neexistuje, focus test je v1 dostatečný). Klávesa je v
  // utils/shellShortcuts.js — nativní aplikace ji nepoužije a webová
  // aplikace nepoužije zkratky vyhrazené aplikaci (native-bridge.md §2.7).
  //
  // Ctrl/Cmd+B skryje nebo připne sidebar (#218 D218) — jen v sidebar
  // shellu na desktopu; z vysunutého stavu připne. Na rozdíl od palety
  // funguje i v poli (po otevření vieweru je focus v hledání, #215),
  // nereaguje jen v editoru formátovaného textu, kde je Ctrl+B tučné písmo
  // (`isSidebarShortcut` čte cíl události). `preventDefault()` i při držené
  // klávese — Firefox by jinak otevřel postranní panel záložek.
  $effect(() => {
    function onKeyDown(e) {
      if (isSidebarShortcut(e)) {
        if (shellName !== 'sidebar' || layoutStore.isMobile) return;
        e.preventDefault();
        if (!e.repeat) sidebarPanelStore.toggle();
        return;
      }
      if (!isPaletteShortcut(e)) return;
      const el = document.activeElement;
      if (el && !paletteStore.open
          && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.isContentEditable)) {
        return;
      }
      e.preventDefault();
      paletteStore.openPalette();
    }
    document.addEventListener('keydown', onKeyDown);
    return () => document.removeEventListener('keydown', onKeyDown);
  });

  // Polling badge stavů sekcí (60 s + focus) — žije v AppShellu, ne
  // v shellech: přežije soft swap shellu bez restartu intervalu.
  $effect(() => {
    sectionBadgesStore.startPolling();
    return () => sectionBadgesStore.stopPolling();
  });

  // Položky stavového řádku (#128 D6, D7) — stejný životní cyklus jako
  // badge sekcí; store běží i na telefonu, kde ho čte indikátor v liště.
  $effect(() => {
    statusItemsStore.start();
    return () => statusItemsStore.stop();
  });

  // Řádek je jen na desktopu a jen s položkami (D5, D8). Fixní vrstvy
  // u spodního okraje (chat, toast, šuplík detailu) stojí nad ním: jeho
  // aktuální výšku čtou z `--shpd-statusbar-offset` na <html> — výchozí
  // hodnota tokenu je nula (`utils/statusBarOffset.js`, sdílené s hostitelem
  // miniaplikací).
  const statusBarVisible = $derived(!layoutStore.isMobile && statusItemsStore.items.length > 0);

  $effect(() => {
    if (!statusBarVisible) return;
    return applyStatusBarOffset();
  });
</script>

<div class="shpd-app">
  <div class="shpd-app__shell">
    <ShellComponent
      onOpenThemePanel={openThemePanel}
      bind:themePanelLeftOffset
    />
  </div>

  <!-- Stavový řádek pod shellem; ohlášení změn čtečce drží i bez řádku. -->
  <StatusBar bar={!layoutStore.isMobile} />
</div>

<ThemePanel
  open={themePanelOpen}
  onClose={() => { themePanelOpen = false; }}
  leftOffset={themePanelLeftOffset}
/>

<!-- Command palette — shell-nezávislá, shelly dodávají jen trigger. -->
<CommandPalette />

<!-- Globální toast (noticeStore) — např. 403 DS_READ_ONLY z client.js. -->
<GlobalToast />

<!-- Boční AI chat panel — mimo shell, geometrii si řeší sám přes
     layoutStore.isMobile. Otevírá ho dashboardový ChatLauncher. -->
{#if chatPanelStore.isOpen}
  <ChatPanel />
{/if}

<style>
  /* 100dvh (dynamic viewport height) řeší ořez spodku pod adresní lištou
     mobilních prohlížečů (sticky launcher, composer) — stejný pattern jako
     fullscreen Modal. Staré prohlížeče dvh ignorují a zůstanou na 100vh. */
  .shpd-app {
    position: relative;
    display: flex;
    flex-direction: column;
    height: 100vh;
    height: 100dvh;
    overflow: hidden;
  }

  .shpd-app__shell {
    flex: 1;
    min-height: 0;
  }
</style>
