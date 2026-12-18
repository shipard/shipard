# Viewer — klíčová slova v hledání

**Stav:** hotovo — 2026-12-18 (#214 D202–D209, U1–U12, 3 commity; odchylky viz Jak to dopadlo), ručně ověřeno ve Firefoxu a na telefonu 2026-12-18 (body 1–9 a neplatné hodnoty), #214 uzavřené

## Kontext / Cíl

Po #213 jsou filtry seznamů tlačítka v liště vieweru. Kdo píše radši než
kliká, má jít filtr nastavit přímo v poli hledání: `typ:firma`,
`obdobi:2026/4q`, `je:po-splatnosti`. Dopsané klíčové slovo z pole zmizí
a rozsvítí se tlačítko filtru (jednosměrně); zbytek textu jde do hledání
jako dnes.

Hledání dnes posílá na server jen text (`search`, sloupce určuje viewer);
filtry má frontend popsané v definicích (`meta.filters`). Klíčová slova se
proto řeší **ve frontendu** — server jen doplní klíče do definic filtrů.

**Mimo rozsah:**

- odkazy AI asistenta „Otevřít v seznamu“ se stejnými klíči;
- hledání sbalené do ikony;
- focus v hledání po otevření vieweru (#215) — tady jen to, aby automatický
  focus neotevřel nápovědný řádek (D208);
- skryté filtry (`placement: hidden`) — klíč nemají, ručně nastavit nejdou;
- změna hledání na serveru (sloupce, způsob shody).

## Návaznost

- **#214** — D202–D209 (tělo issue)
- **#213** — lišta vieweru, kontrakt filtru (`placement`, typy `period`
  a `lookup`), `tasks/viewer-filter-bar.md`
- **#215** — focus v hledání po otevření (navazuje, nápovědný řádek D208)

## Před implementací přečti

- `tasks/viewer-filter-bar.md` — U1–U14 (kontrakt filtru, období, lookup,
  popisky hodnot)
- `docs/frontend.md` § *Filtry vieweru*; `docs/design-system.md` §8
  *Lišta vieweru a filtry*, *Zavírání vrstev*
- `frontend/src/components/viewer/ViewerBar.svelte` (pole hledání,
  kompaktní a telefonní režim), `Viewer.svelte` (`handleSearchInput` —
  debounce 300 ms, `handleFilterChange`, `knownFilterLabels`,
  `handleViewGroupChange`)
- `frontend/src/utils/viewerFilters.js` (`parsePeriodValue`,
  `formatPeriodValue`, `filterOptions`, `changedValues`) + test
- `frontend/src/utils/lookupSearch.js`, `ui/LookupInput.svelte` (endpoint
  `GET /_ui/lookup/{table}/search`, vzor kombinovaného pole s nabídkou)
- `reports/PeriodPicker.svelte` — `formatPeriodLabel` (tvar „2026 / 4Q“)
- `src/Core/Viewer/ViewerFilter.php`, `TableViewer::getFilters()`,
  `ViewerController` (meta)
- `help/seznamy.md`

## Rozhodnutí (potvrzená v #214)

- ✓ **D202** Zápis `klíč:hodnota`, víc klíčových slov = všechna najednou;
  hodnota s mezerou v uvozovkách; neznámý klíč = obyčejný text hledání.
- ✓ **D203** Klíče v definici filtru: malá písmena bez diakritiky
  v jazyce rozhraní + anglický alias. Filtr bez klíče klíčovým slovem
  nastavit nejde. ~~Stav `stav:archiv` / `state:`~~ — nahrazeno U3
  (stav přes `je:archiv`).
- ✓ **D204** Hodnoty: výběr — začátek názvu volby bez diakritiky,
  jednoznačně; období `2026`, `2026/4q`, `2026/10`; lookup — dohledání,
  při víc shodách nabídka; text — jak je.
- ✓ **D205** Zaškrtávací filtry krátce `je:po-splatnosti` / `is:overdue`.
- ✓ **D206** Jednosměrně — klíčové slovo z pole zmizí, rozsvítí se
  tlačítko; filtr z tlačítka se do pole nepíše.
- ✓ **D207** Napovídání klíčů a po dvojtečce hodnot; Esc zavře.
- ✓ **D208** Nápovědný řádek po kliknutí / Tab do prázdného pole a na konci
  nabídky při psaní; ne při automatickém focusu.
- ✓ **D209** Telefon stejně, nabídka jako seznam pod polem.

## Upřesnění v tasku (schválená 2026-12-18, komentář v #214)

- **U1 Klíč v definici filtru.** Viewer u filtru uvede `keyword` =
  **anglický klíč** (ASCII, malá písmena, slova spojená `-`, např.
  `period`, `due-within`). Lokalizovaný klíč dodá katalog: sdílený
  `core.system.filterKeywords` (`{period: {name: "period", "name:cs":
  "obdobi"}}`) pro běžná slova; modul smí mít vlastní katalog
  `<modul>.filterKeywords` stejného tvaru (hledá se nejdřív modul, pak
  `core.system`). Meta pak nese `keywords: ["obdobi", "period"]` — první je
  slovo jazyka rozhraní (ukazuje ho nabídka), další aliasy. Klíč bez
  překladu = jen anglický. Filtr `hidden` klíč nemá (ignoruje se).
  Kontrola: v jednom vieweru se klíč (ani alias) neopakuje a nekoliduje
  s vyhrazeným `je` / `is` — PHP test u viewerů, které jde postavit bez DB.
- **U2 Zaškrtávací filtry (D205).** Klíč zaškrtávacího filtru je
  **hodnota** slova `je` / `is`: `je:po-splatnosti`, `is:overdue`.
  `je` a `is` jsou vyhrazená slova (frontendový katalog i18n, platí obě
  v každém jazyce rozhraní).
- **U3 Stav přes `je:` místo `stav:` (mění poslední větu D203, schváleno).** Tři
  viewery mají filtr „Stav“ **a zároveň** skupiny stavů (Prodejky,
  Tiskové úlohy, Upozornění) — `stav:` by kolidoval. Návrh: skupiny stavů
  také přes `je:` (jako `is:open` na GitHubu) — `je:aktivni`, `je:archiv`,
  `je:kos`, `je:vse` / `is:active`, `is:archived`, `is:trash`, `is:all`;
  datové skupiny (saldokonto) slovem z názvu skupiny bez diakritiky
  (`je:pohledavky`). Slovo `stav` / `state` zůstane pro filtry, které se
  stavem jmenují. Kolize skupiny s klíčem zaškrtávacího filtru v témže
  vieweru hlídá test z U1.
- **U4 Hodnoty (D204).** Porovnání vždy bez velikosti písmen a diakritiky,
  pomlčka = mezera.
  - `select`: začátek názvu volby (`typ:fyz` → Fyzická osoba); přesná
    shoda celého názvu vyhrává nad začátkem jiného názvu; víc shod =
    nejednoznačné (U6).
  - `period`: `2026` (celý rok), `2026/4q` (čtvrtletí), `2026/1|2` nebo
    `2026/1p` (pololetí, jen kde ho filtr nabízí), `2026/10` (měsíc);
    rok podle názvu fiskálního roku. `vse` / `all` = filtr zrušit (přebije
    i výchozí rok deníku). Granularita mimo definici filtru = neplatné.
  - `lookup`: text se pošle na `GET /_ui/lookup/{table}/search`; jedna
    shoda = nastavit (popisek z výsledku jde do `knownFilterLabels`), víc
    shod = nabídka k výběru, žádná = neplatné.
  - `text`: hodnota tak, jak je (bez uvozovek).
  - závislý `select` (`parentFilter`): jen když má rodič hodnotu (jinak
    neplatné s vysvětlením „nejdřív …“).
- **U5 Kdy se klíčové slovo použije.** Mezera nebo Enter za úplným
  klíčovým slovem, výběr v nabídce, opuštění pole. **Ne** při pauze
  v psaní (debounce) — `typ:f` ani `partner:al` se nesmí použít předčasně.
  Nedokončené klíčové slovo (známý klíč s dvojtečkou) se **neposílá do
  hledání** — debounce posílá jen ostatní text. Po použití se slovo z pole
  vymaže a zbytek textu zůstane (kurzor na konci).
- **U6 Neplatná nebo nejednoznačná hodnota.** Slovo zůstane v poli, nepoužije
  se a do hledání nejde; nabídka pod polem řekne proč („Typ: nic
  neodpovídá ‚xyz‘“ / „Partner: víc shod — vyberte“) a ukáže možnosti.
  Enter s neplatnou hodnotou nic nepoužije. Neznámý klíč (D202) je
  obyčejný text a hledá se.
- **U7 Nabídka (D207).** Kombinované pole (ARIA `combobox` + `listbox`,
  `aria-activedescendant`, šipky, Enter vybere, Esc zavře, klik mimo zavře —
  dočasná vrstva jako nabídka `LookupInput`). Obsah podle místa kurzoru:
  - píše se slovo bez dvojtečky → klíče začínající tím textem (lokalizovaný
    klíč + popisek filtru, např. „obdobi: — Období“), nejvýš 6; zbytek
    textu se dál hledá;
  - za dvojtečkou → hodnoty: volby výběru, roky / čtvrtletí / měsíce
    období (nejnovější rok první, nejvýš 8), výsledky lookupu, u `je:`
    zaškrtávací filtry a skupiny stavů;
  - neplatná hodnota → vysvětlení z U6 nad možnostmi.
  Výběr klíče doplní `klíč:` a nabídne hodnoty; výběr hodnoty slovo hned
  použije (U5).
- **U8 Nápovědný řádek (D208).** Poslední řádek nabídky, šedý, není
  vybíratelný: „Filtry jde psát i sem: `obdobi:2026` · `typ:firma` ·
  `je:po-splatnosti`“ — tři příklady z filtrů tohoto vieweru (pořadí
  tlačítek, pro každý typ platný příklad z jeho dat). Odkaz na stránku
  nápovědy ne — aplikace dnes stránku nápovědy z vieweru otevřít neumí
  (nápovědu zná asistent). Ukáže se po kliknutí nebo Tab do **prázdného** pole (nabídka
  jen s tímto řádkem) a při psaní na konci nabídky. Programový focus
  (připravit příznak pro #215) nabídku neotevírá. Viewer bez klíčů řádek
  ani nabídku nemá.
- **U9 Kde to funguje.** Plná lišta, kompaktní lišta (úzký viewer) i
  telefon (D209 — nabídka přes celou šířku pod polem, výška nejvýš do
  poloviny obrazovky). Skryté filtry z prokliku nejdou přepsat klíčovým
  slovem; nastavený filtr klíčovým slovem se ruší jako každý jiný (tlačítko,
  štítek na telefonu).
- **U10 Kde je logika.** Čisté funkce v `utils/viewerKeywords.js`:
  rozklad textu na slova (uvozovky, pozice kurzoru), určení klíče a
  hodnoty, převod hodnoty na hodnotu filtru (`select`, `period`, `text`,
  `je`), návrhy pro nabídku. Lookup volá komponenta, ne čistá funkce.
  Bez diakritiky přes existující `foldDiacritics` z `utils/paletteMatch.js`
  (paleta příkazů), ne vlastní normalizací.
- **U11 Klíče u viewerů** (cs / en; `je:` = zaškrtávací filtr):

  | Viewer | Klíče |
  |---|---|
  | doklady | `obdobi` / `period`, `partner` |
  | Osoby | `typ` / `type` |
  | Účetní deník | `obdobi` / `period`, `ucet` / `account`, `partner`, `vs`, `stredisko` / `center`, `majetek` / `asset`, `zakazka` / `order`, `je:chyby` / `is:errors` |
  | Bankovní transakce | `je:chyby` / `is:errors` |
  | Saldokonto — Případy | `obdobi` / `period`, `partner`, `vs`, `druh` / `kind`, `mena` / `currency`, `splatne` / `due-within`, `je:po-splatnosti` / `is:overdue`, `je:uzavrene` / `is:closed` |
  | Saldokonto — Pohyby | `obdobi` / `period`, `partner`, `vs`, `ss`, `je:otevrene` / `is:open` |
  | Účty saldokonta | `saldokonto` / `balance` |
  | Pravidla účtování | `syntetika` / `synthetic`, `ucet` / `account` |
  | Majetek | `typ` / `type`, `skupina` / `group` |
  | Zakázky, Smlouvy | `druh` / `kind`, `typ` / `type` |
  | Prodejky | `obdobi` / `period`, `stav` / `state`, `registrace` / `registration`, `jednotka` / `unit` |
  | Úkoly | `resitel` / `assignee`, `je:moje` / `is:mine` |
  | Upozornění | `stav` / `state` |
  | Tiskové úlohy | `stav` / `state`, `druh` / `kind`, `zarizeni` / `device` |
  | Druhy dokladů, Kurzovní lístky | `typ` / `type` |
  | Koeficienty odpočtu | `registrace` / `registration`, `rok` / `year` |
  | Podání DPH | `priznani` / `report`, `druh` / `kind`, `rok` / `year` |
  | Období DPH | `priznani` / `report`, `registrace` / `registration`, `rok` / `year` |
  | Klíče adres | `druh` / `kind`, `vlastnik` / `owner` |
  | Spotřeba AI | `zdroj` / `source`, `je:chyby` / `is:errors` |
  | Zdroje starého Shipardu | `system` |
  | Importy — mapy | `zdroj` / `source` |
  | Importy — záznamy mapy | `mapa` / `map`, `stav` / `state`, `akce` / `action`, `ceka` / `pending`, `chybi-cil` / `missing-target`, `pouzito` / `used`, `pritomno` / `present` |
  | Importy — záznamy | `oblast` / `area`, `stav` / `state`, `skupina` / `group`, `nalez` / `finding` |

  Viewer, který v tabulce chybí a filtr má, dostane klíč podle stejného
  vzoru; nový viewer s filtrem klíč uvede (pravidlo do
  `docs/design-system.md`).
- **U12 Nápověda.** `help/seznamy.md` — oddíl „Filtr napsaný do hledání“:
  zápis, `je:`, období, uvozovky, anglické klíče, co se stane s neplatnou
  hodnotou; tabulka klíčů jen pro doklady, Osoby, deník a saldokonto
  (ostatní ukáže nabídka). `help/co-dnes-nejde.md` — pokud tam je věta
  o filtrech jen tlačítky, upravit.

## 1. Backend — klíče filtrů (U1, U2, U11)

- `core.system.filterKeywords` (cfgItem, `name` = anglický klíč, `name:cs`
  = český) se slovy z U11; modulové katalogy jen pro slova, která jinde
  nedávají smysl.
- `ViewerFilter`: rozbalení `keyword` na `keywords` (lokalizace z katalogu,
  `hidden` bez klíče), validace tvaru klíče; volání v jednom místě (meta
  v `ViewerController` nebo `TableViewer`), ne v každém vieweru.
- `keyword` u filtrů viewerů z U11.
- Testy: rozbalení klíče (překlad, bez překladu, modul před `core.system`,
  `hidden`), jedinečnost a vyhrazené `je` / `is` u viewerů z U11.

## 2. Frontend — rozklad a nabídka (U3–U10)

- `utils/viewerKeywords.js` + `tests/Unit/viewerKeywords.test.mjs`:
  - rozklad: více slov, uvozovky, text mezi slovy, kurzor uprostřed;
  - klíče: lokalizovaný i alias, neznámý klíč = text, `je` / `is`;
  - `select`: začátek, přesná shoda vyhrává, nejednoznačné, diakritika,
    pomlčka;
  - `period`: rok, čtvrtletí, pololetí, měsíc, `vse` / `all`, granularita
    mimo definici, neexistující rok, kratší fiskální rok;
  - `je:` — zaškrtávací filtr, skupina stavů, datová skupina;
  - závislý select bez rodiče;
  - text pro hledání bez nedokončených slov (U5).
- `ViewerSearchField.svelte` (pole + nabídka) místo `searchField` ve
  `ViewerBar.svelte`; `Viewer.svelte` — použití slova = `handleFilterChange`
  / `handleViewGroupChange` s popiskem, hledání jen se zbytkem textu.
- Příznak programového focusu pro #215 (U8).
- i18n `cs` / `en`: `je` / `is`, slova skupin stavů (`aktivni`, `archiv`,
  `kos`, `vse`), texty nabídky a nápovědného řádku, vysvětlení U6;
  `npm run check:i18n`.

## 3. Dokumentace a kontroly

- `docs/frontend.md` § *Filtry vieweru*: `keyword` / `keywords`, katalog,
  `utils/viewerKeywords.js`.
- `docs/design-system.md` §8 *Lišta vieweru a filtry*: klíčová slova —
  jednosměrnost, nabídka, nápovědný řádek, pravidlo „filtr s tlačítkem má
  klíč“.
- `help/seznamy.md` (U12); `python3 scripts/help-index.py --check`.
- `npm test`, `npm run check:i18n`, `npm run build`,
  `python3 scripts/check-css-tokens.py`, `python3 scripts/check-css-units.py`,
  `python3 scripts/tasks-index.py`.

## Commity

1. `feat(viewer): klíče filtrů pro hledání (#214, D203, U1, U2, U11)`
2. `feat(frontend): klíčová slova v poli hledání (#214, D202, D204–D209, U3–U10)`
3. `docs: klíčová slova v hledání (#214)` + `**Stav:**`

## Ověření

Ručně (Firefox, telefon), zdroj dat `free` s demo sadou:

1. Přijaté faktury: `obdobi:2026/4q` + mezera → tlačítko Období
   „2026 / 4Q“, slovo z pole zmizí; `obdobi:vse` zruší.
2. `partner:` + začátek jména → nabídka osob; jedna shoda + Enter nastaví;
   víc shod nabídne výběr; nesmysl → vysvětlení, nic se nepoužije.
3. Text a klíčové slovo dohromady (`servis typ:firma` v Osobách) — filtr
   se nastaví, `servis` se hledá; během psaní `typ:f` se seznam nefiltruje
   ani nehledá „typ:f“.
4. `je:archiv`, `je:vse` přepne stav; v Saldokontu `je:pohledavky`.
5. Deník: `je:chyby`, `ucet:3`, `obdobi:2025` (přebije výchozí rok);
   anglicky `period:2025/10`, `is:errors`.
6. Nápovědný řádek: klik do prázdného pole ho ukáže, Esc zavře; při psaní
   je na konci nabídky; viewer bez filtrů nabídku nemá.
7. Klávesnice: šipky, Enter, Esc; čtečka hlásí nabídku (combobox).
8. Úzký viewer a telefon: nabídka, použití slova, štítek filtru na
   telefonu.
9. Tmavý vzhled nabídky.

## Hotovo když

- [x] Klíče v definicích filtrů s překladem a aliasem, katalog, kontrola
      jedinečnosti (U1, U2, U11)
- [x] Klíčová slova nastavují filtry a stav, zbytek se hledá; nedokončená
      slova se nehledají (D202, D204–D206, U3–U6)
- [x] Nabídka klíčů a hodnot a nápovědný řádek (D207, D208, U7, U8)
- [x] Plná, kompaktní lišta i telefon (D209, U9)
- [x] Testy z kroků 1–2, `npm test`, `check:i18n`, `build`, kontroly CSS
      zelené
- [x] Dokumentace a nápověda (krok 3, U12)
- [x] Ruční ověření 1–9 (Firefox a telefon 2026-12-18, výsledek níže)

## Pasti

- **Debounce hledání** (300 ms) dnes posílá celý text pole. Po změně musí
  posílat jen text bez klíčových slov — jinak se `typ:f` během psaní hledá
  jako text a seznam bliká.
- **Uvozovky a kurzor** — rozklad musí znát pozici kurzoru, aby nabídka
  věděla, které slovo se píše (kurzor uprostřed pole, vložený text).
- **`period` hodnota** se ukládá s id roku (`"<id>:<od>-<do>"`,
  #213 U2), klíčové slovo píše název roku — převod přes `fiscalYears`
  z definice a `formatPeriodValue`, ne vlastní parser.
- **Lookup a závod požadavků** — rychlé psaní `partner:al` → `partner:alfa`
  nesmí použít starší odpověď (vzor `lookupSearch.js`).
- **Programový focus** (#215) nesmí otevřít nabídku — rozlišit focus
  z kódu a od uživatele (příznak nastavený před `focus()`).
- **Klávesa Enter** v poli dnes nic nedělá; po změně nesmí odeslat formulář
  ani spustit akci lišty.
- **Kolize klíčů** — saldokonto má datové skupiny (`je:pohledavky`)
  i zaškrtávací filtry (`je:po-splatnosti`); test z U1 musí brát skupiny
  ze stejného vieweru.
- **Lokalizace klíčů** je v katalogu na serveru — po přidání katalogu
  zdroje dat potřebují `ds-upgrade` (jinak jen anglické klíče).

## Jak to dopadlo

Implementováno 2026-12-18 ve třech commitech podle oddílu Commity.
Automaticky ověřeno: PHPUnit (celá sada), `npm test` (52 testů
`viewerKeywords.test.mjs`), `check:i18n`, `build`, kontroly CSS
a scénář v prohlížeči nad demo sadou (Chromium, uživatel `e2e`: plná
a úzká lišta, šířka telefonu, tmavý vzhled, čeština i angličtina).
Ruční ověření 1–9 ve Firefoxu a na telefonu proběhlo 2026-12-18 —
oddíl Ověřeno ručně.

**Odchylky a upřesnění proti zadání:**

- **Nápovědný řádek a napovídání klíčů jen s filtrem s klíčem.** Viewer,
  který má jen tlačítko stavu, umí `je:archiv` / `je:kos` / `je:vse`
  a po napsání `je:` nabídne hodnoty, ale po kliknutí do prázdného pole
  nic neukazuje (rozhodnuto 2026-12-18).
- **Řádek U11 „Prodejky“** je viewer Evidence tržeb
  (`economy.salesRegistration.sales`); doklad typu prodejka má klíče
  řádku „doklady“.
- **Kolize slova za `je:`** řeší pořadí zaškrtávací filtr → skupina
  stavů → datová skupina. Datové skupiny jsou řádky z databáze, test na
  serveru je nevidí — hlídá jen slova stavu; frontend kolizi ve vývoji
  hlásí do konzole.
- **`vse` / `all` ruší i filtr výběru** (`typ:vse`), pokud tak nezačíná
  některá volba — stejné slovo jako u období.
- **Hodnota za `je:` se bere začátkem slova** jako u výběru (přesná
  shoda vyhrává, víc shod = vybrat z nabídky).
- **Znaky mimo písmena a číslice jsou při porovnání jako pomlčka** —
  datová skupina „Zál. faktury vyd.“ je `je:zal-faktury-vyd`.
- **Vysvětlení neplatné hodnoty až po pokusu slovo použít** (mezera,
  Enter, opuštění pole) — rozepsané `obdobi:2026/` chybu nehlásí.
- **Dimenze deníku** dostávají klíč mapou id dimenze → klíč
  (`JournalViewer::DIMENSION_KEYWORDS`); dimenze mimo mapu klíč nemá
  a pravidlo „filtr s tlačítkem má klíč“ ji v testu nevidí (vzniká
  z konfigurace zdroje dat).
- **Focus z kódu (#215):** komponenta pole má `focusSilently()`, lišta
  ji zatím dál nevystavuje — zapojení patří do #215.
- **Katalogy modulů:** slova, která používá jen doplněk nebo hosting,
  jsou v `<modul>.filterKeywords` (`imports.core`, `hosting.core`,
  `hosting.legacy`, `economy.salesRegistration`), ne v `core.system`.

**Po nasazení:** česká slova klíčů jsou v kompilované konfiguraci —
zdroj dat je dostane až po `ds-upgrade`; do té doby fungují anglické
klíče.

## Ověřeno ručně (2026-12-18)

Firefox a telefon, ukázkový zdroj dat — body 1–9 v pořádku:

- období, partner (nabídka osob, víc shod, nesmysl s vysvětlením a Enter
  nic nepoužije), `servis typ:firma` v Osobách, během psaní `typ:f` se
  seznam nefiltruje ani nehledá;
- `je:archiv`, `je:vse`, datové skupiny Saldokonta; deník včetně
  anglických klíčů, majetku a zakázky;
- nápovědný řádek po kliknutí do prázdného pole (deník dva příklady —
  text a výběr osoby příklad nemají, deník nemá stavy; Zakázky tři), při
  psaní klíče na konci nabídky, při obyčejném textu ne; Esc zavře; viewer
  bez filtrů nabídku nemá;
- klávesnice, úzké okno a telefon (štítek filtru jde zrušit), tmavý
  vzhled;
- neplatné hodnoty (`typ:xyz`, `obdobi:2026/13`, pololetí u dokladů):
  slovo zůstane, vysvětlení, Enter nic nedělá.
