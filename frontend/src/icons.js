/**
 * Centrální registr ikon pro celou aplikaci.
 *
 * Všechny ikony importujeme a re-exportujeme z jednoho místa.
 * Díky tomu:
 *   - tree-shaking zahrne jen použité ikony
 *   - stejný význam = stejná ikona všude (konzistence)
 *   - přejmenování/výměna ikony na jednom místě
 *
 * Pojmenování: icon{Význam} — ne podle vzhledu, ale podle účelu.
 */

import {
  faPlus,
  faPen,
  faTrash,
  faArrowUp,
  faArrowDown,
  faCopy,
  faFloppyDisk,
  faXmark,
  faCheck,
  faMagnifyingGlass,
  faFilter,
  faArrowsRotate,
  faChevronLeft,
  faLanguage,
  faChevronRight,
  faChevronDown,
  faChevronUp,
  faEllipsisVertical,
  faEllipsis,
  faArrowRightFromBracket,
  faGear,
  faGears,
  faCalculator,
  faChartColumn,
  faChartLine,
  faUser,
  faUsers,
  faBuilding,
  faFileInvoiceDollar,
  faFileArrowDown,
  faFileArrowUp,
  faFileContract,
  faFileImport,
  faFileLines,
  faBoxesStacked,
  faTag,
  faTags,
  faFolderOpen,
  faTable,
  faTableColumns,
  faList,
  faBars,
  faAnglesLeft,
  faThumbtack,
  faAnglesDown,
  faAnglesUp,
  faSitemap,
  faCircleNotch,
  faTriangleExclamation,
  faCircleInfo,
  faBan,
  faCircleCheck,
  faCircleQuestion,
  faPaperclip,
  faDownload,
  faFilm,
  faPlug,
  faPuzzlePiece,
  faTabletScreenButton,
  faPlay,
  faCloudArrowDown,
  faUpload,
  faFile,
  faFilePdf,
  faFileImage,
  faImage,
  faFileWord,
  faFileExcel,
  faFileZipper,
  faEnvelope,
  faRulerCombined,
  faCube,
  faBriefcase,
  faCalendarDays,
  faBook,
  faListCheck,
  faPercent,
  faWallet,
  faBuildingColumns,
  faHashtag,
  faSun,
  faMoon,
  faPalette,
  faBell,
  faGauge,
  faRobot,
  faComments,
  faLock,
  faGlobe,
  faArrowUpRightFromSquare,
  faServer,
  faDatabase,
  faEye,
  faHouse,
  faBagShopping,
  faShapes,
  faShuffle,
  faTableList,
  faScaleBalanced,
  faRightLeft,
  faCircleArrowUp,
  faCircleArrowDown,
  faMoneyBillTransfer,
  faCashRegister,
  faCreditCard,
  faTruck,
  faChartPie,
  faPaperPlane,
  faStamp,
  faInbox,
  faAddressBook,
  faWandMagicSparkles,
  faPrint,
  faMicrochip,
  faFlask,
  faStethoscope,
  faArrowUpFromBracket,
  faCodeCommit,
  faClock,
  faCoins,
  faMapLocationDot,
  faTableCellsLarge,
  faLayerGroup,
  faDoorOpen,
  faTree,
  faLocationDot,
  faMapPin,
  faPeopleGroup,
  faWarehouse,
  faUtensils,
  faSquareParking,
  faChair,
  faCity,
  faFileSignature,
  faBuildingUser,
  faHouseUser,
  faStore,
  faEnvelopesBulk,
  faShieldHalved,
  faBold,
  faItalic,
  faStrikethrough,
  faListUl,
  faListOl,
  faQuoteLeft,
  faLink,
  faLinkSlash,
  faRotateLeft,
  faRotateRight,
  faCode,
  faAlignLeft,
  faAlignCenter,
  faAlignRight,
  faMinus,
  faDeleteLeft,
} from '@fortawesome/free-solid-svg-icons';

// ── Akce (toolbary, tlačítka) ──────────────────────────────────
export const iconAdd = faPlus;
export const iconDecrease = faMinus; // − u množství (protějšek iconAdd jako +)
export const iconBackspace = faDeleteLeft; // smazání posledního znaku na číselné klávesnici
export const iconEdit = faPen;
export const iconDelete = faTrash;
export const iconSave = faFloppyDisk;
export const iconCancel = faXmark;
export const iconConfirm = faCheck;
export const iconSearch = faMagnifyingGlass;
export const iconFilter = faFilter;
export const iconRefresh = faArrowsRotate;
export const iconCopy = faCopy;
export const iconPreview = faEye; // 👁 — otevření read-only náhledu / review modalu
export const iconMoveUp = faArrowUp;     // ▲ — přesun řádku výš (sub-tabulka); pohyb, ne rozbalení (to je chevron)
export const iconMoveDown = faArrowDown; // ▼ — přesun řádku níž

// ── Navigace ────────────────────────────────────────────────────
export const iconChevronLeft = faChevronLeft;
export const iconChevronRight = faChevronRight;
export const iconChevronDown = faChevronDown;
export const iconChevronUp = faChevronUp;
export const iconMenu = faBars;
export const iconClose = faXmark; // ✕ — zavření drawera / panelu (význam „zavřít", odlišný od iconCancel)
export const iconCollapse = faAnglesLeft; // skrýt sidebar
export const iconPin = faThumbtack; // připnout vysunutý sidebar
export const iconExpandAll = faAnglesDown; // strom vieweru — rozbalit všechny uzly
export const iconCollapseAll = faAnglesUp; // strom vieweru — sbalit všechny uzly
export const iconHome = faHouse; // 🏠 — domeček `_top` v horním menu classic shellu
export const iconMore = faEllipsisVertical;
export const iconDots = faEllipsis; // ⋯ — sekce „Ostatní" v Nastavení
export const iconOpenExternal = faArrowUpRightFromSquare; // ⧉ — otevřít v plném zobrazení (chat panel → sekce Chat)

// ── Auth / uživatelé ────────────────────────────────────────────
export const iconLogout = faArrowRightFromBracket;
export const iconSettings = faGear;
export const iconAppSettings = faGears;
export const iconLanguage = faLanguage; // jazyk — podmenu v UserMenu
export const iconLayout = faTableColumns; // rozložení — podmenu v UserMenu
export const iconCalculator = faCalculator;
export const iconUser = faUser;
export const iconUsers = faUsers;
export const iconLock = faLock;
export const iconAddress = faGlobe; // adresa / vstup serveru (dev dashboard — menu Adresa)

// ── Číselníky / moduly (sidebar, navigace) ──────────────────────
export const iconChart = faChartColumn;
// Přehled firmy — stav firmy v číslech (#120)
export const iconOverview = faChartLine;
export const iconCompany = faBuilding;
export const iconInvoice = faFileInvoiceDollar;
export const iconInvoiceIn = faFileArrowDown; // ⬇ — přijaté faktury (směrová metafora)
export const iconInvoiceOut = faFileArrowUp; // ⬆ — vydané faktury
export const iconInvoiceProforma = faFileContract; // zálohové faktury vydané — výzva k platbě, ne daňový doklad
export const iconInvoiceProformaIn = faFileImport; // zálohové faktury přijaté — výzva dodavatele k platbě (šipka do dokladu, jiný tvar než invoice-in)
export const iconDocAccounting = faFileInvoiceDollar;
export const iconDocument = faFileLines;
export const iconWarehouse = faBoxesStacked;
export const iconItems = faBagShopping; // Položky
export const iconKinds = faShapes; // Druhy položek
export const iconTag = faTag;
export const iconTags = faTags;
export const iconShuffle = faShuffle; // Pravidla štítků
export const iconFolder = faFolderOpen;
export const iconTable = faTable;
export const iconTableList = faTableList; // Účtový rozvrh
export const iconList = faList;
export const iconTree = faSitemap; // stromový layout vieweru (přepínač layoutů)
export const iconMail = faEnvelope;
export const iconMailOut = faPaperPlane; // Odeslaná pošta
export const iconSend = faPaperPlane; // Odeslat / Odeslat znovu
export const iconSendWith = faPaperPlane; // Příloha se posílá se záznamem
export const iconInbox = faInbox; // Schránky
export const iconAddressBook = faAddressBook; // Odesílatelé
export const iconMagic = faWandMagicSparkles; // Preprocess pravidla
export const iconRuler = faRulerCombined;
export const iconBox = faCube;
export const iconBriefcase = faBriefcase;
export const iconCalendar = faCalendarDays;
export const iconBook = faBook;
export const iconListCheck = faListCheck;
export const iconVat = faPercent;
export const iconFiling = faStamp; // Podání na úřad (DPH a dál) — má lifecycle, na rozdíl od reportu
export const iconWallet = faWallet;
export const iconCashRegister = faCashRegister; // Pokladny
export const iconCreditCard = faCreditCard; // Platební terminály a brány
export const iconTruck = faTruck; // Způsoby dopravy
export const iconBank = faBuildingColumns;
export const iconMoneyTransfer = faMoneyBillTransfer; // Bankovní pohyby
export const iconBalance = faScaleBalanced; // Saldokonta + fallback saldokontních nav položek
export const iconMovements = faRightLeft; // Saldo pohyby
export const iconReceivable = faCircleArrowUp; // nav položka saldokonta pohledávkového typu (MD)
export const iconPayable = faCircleArrowDown; // nav položka saldokonta závazkového typu (DAL)
export const iconChartPie = faChartPie; // Střediska
export const iconHash = faHashtag;
export const iconExchangeRates = faCoins; // Kurzovní lístky
export const iconServer = faServer;
export const iconDatabase = faDatabase;

// ── Vývojářský dashboard (#129 D5) ──────────────────────────────
export const iconTesting = faFlask; // sekce Testování — evaluace AI nad sadami
export const iconDoctor = faStethoscope; // shpd-server doctor
export const iconUpgrade = faArrowUpFromBracket; // ds-upgrade jednoho zdroje dat i všech
export const iconCommit = faCodeCommit; // verze s hashem commitu v pruhu
export const iconClock = faClock; // periodické úlohy (cron vypnutý)

// ── Vzhled / theme ─────────────────────────────────────────────
export const iconThemeLight = faSun;
export const iconThemeDark = faMoon;
export const iconPalette = faPalette;

// ── Stav / feedback ─────────────────────────────────────────────
export const iconSpinner = faCircleNotch;
export const iconWarning = faTriangleExclamation;
export const iconInfo = faCircleInfo;
// Časová osa úkolu (#199): uzavřeno bez řešení, znovu otevřeno.
export const iconBan = faBan;
export const iconReopen = faRotateLeft;
export const iconSuccess = faCircleCheck;
export const iconQuestion = faCircleQuestion;
export const iconAlert = faBell;

// ── Dashboard ──────────────────────────────────────────────────
export const iconDashboard = faGauge;
export const iconRobot = faRobot;
export const iconChip = faMicrochip; // AI backendy
export const iconChat = faComments;

// ── Přílohy / soubory ─────────────────────────────────────────────
export const iconAttachment = faPaperclip;
export const iconDownload = faDownload;
export const iconVideo = faFilm; // oddíl Videa vývojářského dashboardu (#103 F7b)
export const iconPlug = faPlug; // most nativní aplikace — stránka Most vývojářského dashboardu (#177)
export const iconShield = faShieldHalved; // pojistka (odchozí pošty) — položka stavového řádku (#128)
export const iconPuzzle = faPuzzlePiece; // doplňky zdroje dat — stránka Doplňky v Nastavení (#178)
export const iconDevice = faTabletScreenButton; // registrované zařízení nativní aplikace — Nastavení → Zařízení (#177)
export const iconPlay = faPlay;
export const iconCloudDownload = faCloudArrowDown;
export const iconUpload = faUpload;
export const iconFile = faFile;
export const iconFilePdf = faFilePdf;
export const iconFileImage = faFileImage;
export const iconImage = faImage; // obrázkový placeholder (branding sloty)
export const iconFileWord = faFileWord;
export const iconFileExcel = faFileExcel;
export const iconFileZip = faFileZipper;
export const iconPrint = faPrint; // nastavení tisků

// ── Místa (base.places, #169 D14) ──────────────────────────────
// Sedm ikon typů + Ostatní a k nim ikony pro druhy. Klíče `place-*`
// odpovídají cfgItemům base.places.types (icon) a base.places.icons.
export const iconPlaceSite = faMapLocationDot;
export const iconPlaceBuilding = faBuilding;
export const iconPlaceSection = faTableCellsLarge;
export const iconPlaceFloor = faLayerGroup;
export const iconPlaceRoom = faDoorOpen;
export const iconPlaceOutdoor = faTree;
export const iconPlaceSpot = faLocationDot;
export const iconPlaceOther = faMapPin;
export const iconPlaceOffice = faBriefcase;
export const iconPlaceMeeting = faPeopleGroup;
export const iconPlaceStorage = faWarehouse;
export const iconPlaceKitchen = faUtensils;
export const iconPlaceTech = faServer;
export const iconPlaceParking = faSquareParking;
export const iconPlaceWorkplace = faChair;

// ── Smlouvy a správa budov ─────────────────────────────────────
// Obecné ikony podle významu: smlouva a její předmět (kancelář, byt,
// obchodní prostor, sklad, parkování, virtuální kancelář) a sekce pro
// víc budov. Klíče `contract-*` posílá server v cfgItemech typů smluv.
export const iconCity = faCity;
export const iconContract = faFileSignature;
export const iconContractOffice = faBuildingUser;
export const iconContractFlat = faHouseUser;
export const iconContractRetail = faStore;
export const iconContractStorage = faWarehouse;
export const iconContractParking = faSquareParking;
export const iconContractVirtualOffice = faEnvelopesBulk;

// ── Editor textu (Markdown, #192) ──────────────────────────────
export const iconTextBold = faBold;
export const iconTextItalic = faItalic;
export const iconTextStrike = faStrikethrough;
export const iconTextBulletList = faListUl;
export const iconTextOrderedList = faListOl;
export const iconTextQuote = faQuoteLeft;
export const iconTextLink = faLink;
export const iconTextUnlink = faLinkSlash;
export const iconTextUndo = faRotateLeft;
export const iconTextRedo = faRotateRight;
export const iconTextSource = faCode; // přepínač na zdrojový Markdown
export const iconTextAlignLeft = faAlignLeft;
export const iconTextAlignCenter = faAlignCenter;
export const iconTextAlignRight = faAlignRight;

// Úpravy tabulky: Font Awesome Free ikony „řádek nad / pod“, „sloupec vlevo
// / vpravo“ nemá, proto vlastní definice ve tvaru, který `Icon.svelte` čte
// (`icon = [šířka, výška, , , cesta]`). Plný pruh = stávající řádek nebo
// sloupec, plus / minus na straně, kde se přidává / co se maže.
const tableIcon = (iconName, path) => ({ prefix: 'shpd', iconName, icon: [512, 512, [], '', path] });
const PLUS_TOP = 'M232 48h48v72h72v48h-72v72h-48v-72h-72v-48h72z';
const PLUS_BOTTOM = 'M232 272h48v72h72v48h-72v72h-48v-72h-72v-48h72z';
const PLUS_LEFT = 'M120 160h48v72h72v48h-72v72h-48v-72H48v-48h72z';
const PLUS_RIGHT = 'M344 160h48v72h72v48h-72v72h-48v-72h-72v-48h72z';
export const iconTableRowAbove = tableIcon('table-row-above', `M32 320h448v128H32z${PLUS_TOP}`);
export const iconTableRowBelow = tableIcon('table-row-below', `M32 64h448v128H32z${PLUS_BOTTOM}`);
export const iconTableColumnLeft = tableIcon('table-column-left', `M320 32h128v448H320z${PLUS_LEFT}`);
export const iconTableColumnRight = tableIcon('table-column-right', `M64 32h128v448H64z${PLUS_RIGHT}`);
export const iconTableRowDelete = tableIcon('table-row-delete', 'M32 320h448v128H32zM160 120h192v48H160z');
export const iconTableColumnDelete = tableIcon('table-column-delete', 'M320 32h128v448H320zM48 232h192v48H48z');

/**
 * Mapování názvů ikon z API (string) → ikonový objekt.
 * Server může v navigaci poslat "icon": "users" a klient ho přeloží.
 * Fallback: iconTable.
 */
export const iconMap = {
  'add': iconAdd,
  'home': iconHome,
  'edit': iconEdit,
  'delete': iconDelete,
  'save': iconSave,
  'search': iconSearch,
  'filter': iconFilter,
  'refresh': iconRefresh,
  'settings': iconSettings,
  'user': iconUser,
  'users': iconUsers,
  'company': iconCompany,
  'invoice': iconInvoice,
  'invoice-in': iconInvoiceIn,
  'invoice-out': iconInvoiceOut,
  'invoice-proforma': iconInvoiceProforma,
  'invoice-proforma-in': iconInvoiceProformaIn,
  'doc-accounting': iconDocAccounting,
  'document': iconDocument,
  'warehouse': iconWarehouse,
  'items': iconItems,
  'kinds': iconKinds,
  'tag': iconTag,
  'tags': iconTags,
  'shuffle': iconShuffle,
  'folder': iconFolder,
  'table': iconTable,
  'table-list': iconTableList,
  'list': iconList,
  'tree': iconTree,
  'mail': iconMail,
  'mail-out': iconMailOut,
  'send-with': iconSendWith,
  'inbox': iconInbox,
  'address-book': iconAddressBook,
  'magic': iconMagic,
  'ruler': iconRuler,
  'box': iconBox,
  'briefcase': iconBriefcase,
  'calendar': iconCalendar,
  'book': iconBook,
  'list-check': iconListCheck,
  'vat': iconVat,
  'filing': iconFiling,
  'wallet': iconWallet,
  'cash-register': iconCashRegister,
  'copy': iconCopy,
  'credit-card': iconCreditCard,
  'truck': iconTruck,
  'bank': iconBank,
  'money-transfer': iconMoneyTransfer,
  'balance': iconBalance,
  'movements': iconMovements,
  'receivable': iconReceivable,
  'payable': iconPayable,
  'chart-pie': iconChartPie,
  'hash': iconHash,
  'exchange-rates': iconExchangeRates,
  'server': iconServer,
  'database': iconDatabase,
  'logout': iconLogout,
  'lock': iconLock,
  'address': iconAddress,
  'calculator': iconCalculator,
  'chart': iconChart,
  'overview': iconOverview,
  'app-settings': iconAppSettings,
  'alert': iconAlert,
  'dashboard': iconDashboard,
  'robot': iconRobot,
  'chip': iconChip,
  'chat': iconChat,
  'cloud-download': iconCloudDownload,
  'dots': iconDots,
  'print': iconPrint,
  // Feed karty (kind → stavová ikona)
  'check': iconSuccess,
  'question': iconQuestion,
  'warning': iconWarning,
  'info': iconInfo,
  // Události časové osy úkolu (tasks.core.timelineEvents)
  'ban': iconBan,
  'rotate': iconReopen,
  // vývojářský dashboard (#129 D5)
  'testing': iconTesting,
  'video': iconVideo,
  'plug': iconPlug,
  'shield': iconShield,
  'puzzle': iconPuzzle,
  'device': iconDevice,
  'play': iconPlay,
  'doctor': iconDoctor,
  'upgrade': iconUpgrade,
  'commit': iconCommit,
  'clock': iconClock,
  'place-site': iconPlaceSite,
  'place-building': iconPlaceBuilding,
  'place-section': iconPlaceSection,
  'place-floor': iconPlaceFloor,
  'place-room': iconPlaceRoom,
  'place-outdoor': iconPlaceOutdoor,
  'place-spot': iconPlaceSpot,
  'place-other': iconPlaceOther,
  'place-office': iconPlaceOffice,
  'place-meeting': iconPlaceMeeting,
  'place-storage': iconPlaceStorage,
  'place-kitchen': iconPlaceKitchen,
  'place-tech': iconPlaceTech,
  'place-parking': iconPlaceParking,
  'place-workplace': iconPlaceWorkplace,
  'city': iconCity,
  'contract': iconContract,
  'contract-office': iconContractOffice,
  'contract-flat': iconContractFlat,
  'contract-retail': iconContractRetail,
  'contract-storage': iconContractStorage,
  'contract-parking': iconContractParking,
  'contract-virtual-office': iconContractVirtualOffice,
};

/**
 * Resolve ikony podle stringu z API.
 * @param {string|undefined} name — název ikony
 * @param {object} fallback — výchozí ikona (default: iconTable)
 * @returns {object} FontAwesome icon definition
 */
export function resolveIcon(name, fallback = iconTable) {
  if (!name) return fallback;
  if (import.meta.env.DEV && !(name in iconMap)) {
    console.warn(`[icons] neznámý klíč ikony "${name}" — fallback na iconTable`);
  }
  return iconMap[name] ?? fallback;
}
