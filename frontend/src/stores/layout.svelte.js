// Layout store — řídí mobilní vs. desktopový režim a stav drawera.
//
// `isMobile` se odvozuje z window.matchMedia nad breakpointem shellu
// (#133 D42): jediná hodnota `48rem`, stejná jako v `@media` shellových
// komponent (Modal, Viewer, review modal, AttachmentGrid). `rem` v media
// query i v matchMedia bere výchozí písmo prohlížeče, ne font-size kořene
// — aplikace kořenové písmo nenastavuje, takže CSS i JS se přepnou
// současně (při větším písmu přijde mobilní rozložení dřív). Shodu s CSS
// hlídá `scripts/check-css-units.py` v pre-commitu, ne komentáře
// v komponentách.
//
// `drawerOpen` je stav mobilního drawer sidebaru. Na desktopu se
// nepoužívá (drawer neexistuje, sidebar je pevný sloupec).

const MOBILE_BREAKPOINT = '48rem'; // breakpoint shellu (#133 D42), hlídá check-css-units.py

// Šířka seznamu vieweru (#212). Seznam má výchozí šířku `25rem` (D182)
// a každý si ji mění tažením hrany mezi seznamem a detailem — nejméně na
// `20rem` (D183), nejvýš tak, aby detailu zůstalo `30rem` (nejužší rozumný
// detail, práh úzkého obsahu D43; #133 D58), a nejvýš na polovinu vieweru.
// Viewer užší než seznam + nejužší detail roztáhne seznam přes celou šířku
// a detail otevře v draweru: bez uložené šířky je ten práh `55rem` jako
// před #212, samostatná konstanta pro něj není — počítá ho `panelLayout()`
// (utils/panelWidth.js) ze šířky těla vieweru, kterou měří Viewer.svelte,
// není to media query. Hodnoty hlídá check-css-units.py.
export const VIEWER_LIST_WIDTH = '25rem';
export const VIEWER_LIST_MIN_WIDTH = '20rem';
export const VIEWER_DETAIL_MIN_WIDTH = '30rem';

// Šířka sidebaru (#218 D219, U5). Výchozí šířka je táž jako token
// `--shpd-sidebar-width` ve `styles/variables.css` (ten platí, dokud sidebar
// nenastaví svou šířku inline — drawer na telefonu, ostatní shelly).
// Táhlem ji jde měnit od `12.5rem` do `25rem`, nejvýš na polovinu okna;
// tažení pod polovinu minima sidebar skryje do proužku. Kreslenou šířku
// počítá `sidebarLayout()` (utils/sidebarPanel.js), uloženou drží
// `stores/sidebarPanel.svelte.js`. Hodnoty hlídá check-css-units.py.
export const SIDEBAR_WIDTH = '16.25rem';
export const SIDEBAR_MIN_WIDTH = '12.5rem';
export const SIDEBAR_MAX_WIDTH = '25rem';

// Nejmenší šířka detailu záznamu, při které se vedle údajů vejde náhled
// přílohy (#202 D162): údaje aspoň `36rem` (řádky dokladu zůstávají
// tabulkou, práh D43) a náhled stránky A4 zhruba `30rem`. Řídí se šířkou
// detailu, ne okna — měří ji ViewerDetail.svelte (utils/viewerSplit.js),
// protože rozdělení mění, co se kreslí (náhled se bez něj nenačítá), a to
// CSS dotaz neumí. Hodnotu hlídá check-css-units.py.
export const DETAIL_SPLIT_MIN = '70rem';

// Stropy velkého obsahového modalu (#209 D171, U2; D178, D179): editační
// formulář i detail záznamu v modalu jsou v okně aspoň `73rem` širokém
// `min(100vw − 3rem, 120rem)` × `min(100dvh − 3rem, 80rem)` — skoro přes
// celé okno, na velkém monitoru nejvýš tolik. Okraj kolem
// (`--shpd-space-lg` z každé strany) odpovídá `max-width` karty modalu.
// Jména nesou původ (formulář s náhledem přílohy, D171); od D178 platí pro
// každý obsahový modal. Hodnoty hlídá check-css-units.py.
export const FORM_PREVIEW_MAX_WIDTH = '120rem';
export const FORM_PREVIEW_MAX_HEIGHT = '80rem';

// Meze obsahového modalu pro `contentModalSize()`
// (components/ui/contentModalSize.js): nejmenší šířka karty, od které je
// modal velký, a jeho stropy. Jedno místo pro FormDialog i
// ViewerDetailModal.
export const CONTENT_MODAL_LIMITS = Object.freeze({
  minWidth: DETAIL_SPLIT_MIN,
  maxWidth: FORM_PREVIEW_MAX_WIDTH,
  maxHeight: FORM_PREVIEW_MAX_HEIGHT,
});

// Šířka sub-tabulky formuláře, pod kterou se řádek s názvem (`title_column`
// z odpovědi serveru — řádky dokladu) kreslí na dvou linkách: název nad
// ostatními sloupci (#209 D174, U6). Měří se šířka sub-tabulky, ne okna —
// formulář s náhledem přílohy má sloupec polí úzký i na velkém monitoru
// (notebook 696 px, okno 1920 px 936 px), se skrytým náhledem je nad
// prahem. Měří FormSubTable.svelte; hodnotu hlídá check-css-units.py.
export const SUBTABLE_STACK_BELOW = '64rem';

let isMobile   = $state(false);
let drawerOpen = $state(false);

// --- Screen surface (publikovaný aktuální obrazovkou, čte shell) ---
//
// Obecný kanál: aktivní obrazovka (typicky Viewer) publikuje svůj povrch —
// kontext (list/detail), akce (pole {id, label, icon, variant, onClick}),
// titul override a back handler. Shell rozhoduje, kde a jak ho vykreslí;
// dnešním konzumentem je MobileTopBar (mobilní top bar), budoucí shelly
// ho konzumují po svém. Viz docs/ui-shells.md §6. (Dříve `topBar*` kanál.)
//
// `null` kontext = obrazovka nic nepublikuje → konzument fallback
// na hamburger + titul z navigace + prázdný slot (dashboard apod.).

let surfaceContext = $state(null);  // 'list' | 'detail' | null
let surfaceActions = $state([]);    // [{ id, label, icon, variant, onClick }]
let surfaceTitle   = $state(null);  // string | null (override; null = z navigace)
let surfaceBack    = $state(null);  // (() => void) | null

function setScreenSurface({ context = null, actions = [], title = null, back = null }) {
  surfaceContext = context;
  surfaceActions = actions;
  surfaceTitle   = title;
  surfaceBack    = back;
}

function clearScreenSurface() {
  surfaceContext = null;
  surfaceActions = [];
  surfaceTitle   = null;
  surfaceBack    = null;
}

// Inicializace matchMedia listeneru. Voláno jednou z main.js po mountu.
// Defenzivní — matchMedia nemusí existovat v SSR/test prostředí.
function initLayout() {
  if (typeof window === 'undefined' || !window.matchMedia) return;

  const mq = window.matchMedia(`(max-width: ${MOBILE_BREAKPOINT})`);

  // Počáteční hodnota
  isMobile = mq.matches;

  // Reaktivní update při změně viewportu (resize, rotace zařízení)
  const onChange = (e) => {
    isMobile = e.matches;
    // Když se přepne na desktop, drawer zavři — na desktopu nemá smysl
    // a zůstal by viset jako stav.
    if (!e.matches) drawerOpen = false;
  };

  // addEventListener('change') je moderní API; addListener je legacy
  // fallback pro starší Safari. Cílíme moderní prohlížeče, ale levné.
  if (mq.addEventListener) {
    mq.addEventListener('change', onChange);
  } else if (mq.addListener) {
    mq.addListener(onChange);
  }
}

function openDrawer()   { drawerOpen = true; }
function closeDrawer()  { drawerOpen = false; }
function toggleDrawer() { drawerOpen = !drawerOpen; }

export const layoutStore = {
  get isMobile()   { return isMobile; },
  get drawerOpen() { return drawerOpen; },
  get surfaceContext() { return surfaceContext; },
  get surfaceActions() { return surfaceActions; },
  get surfaceTitle()   { return surfaceTitle; },
  get surfaceBack()    { return surfaceBack; },
  initLayout,
  openDrawer,
  closeDrawer,
  toggleDrawer,
  setScreenSurface,
  clearScreenSurface,
};
