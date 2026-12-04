# Task: Převod — stránka Převod dat (#185 D95–D101)

**Stav:** hotovo — 2026-12-04: stránka Převod dat nad #194 (hlavička a Další krok, karty kroků, oblasti s náhledy, Účty jako strom, `AreaAdvice`, detail zdroje bez tabu Kroky, sdílený stav plánu `PlanShare`); ověřeno naostro na jednorázovém zdroji dat a člověkem na `54dw-o…` (Výsledek ověření). #185 D95–D101

**Issue:** #185 (D76, D95–D101; komentář „Stránka Převod dat — rozhodnutí D95–D101“), #194

**Cíl:** Hlavní vstup do převodu je stránka **Převod dat**: hlavička
zdroje, Další krok, karty kroků se stavem a hlavní akcí, po rozbalení
oblasti s náhledy toho, co převod v cíli postavil — účtový rozvrh jako
strom. Stránka je třída doplňku nad mechanismem jádra z #194, bez
vlastního kódu ve frontendu. Detail zdroje převodu ztrácí tab Kroky
a Další krok.

**Předpoklad:** hotový `tasks/content-pages.md` (#194: `pages`, kontrakt
stránky, líná těla karet, `open_page`, typ obsahu `tree`).

## Před implementací přečti

- issue #185: D67, D72, D73, D76, D82, D84–D91, D95–D101; #194 D1–D6
- `tasks/content-pages.md` a dokumentace, kterou vytvořil (`docs/modules.md`
  Pole `pages`, `docs/frontend.md` Stránka modulu a typ `tree`)
- `docs/import-converter.md` § 6a (plán, stav oblasti a kroku, plán
  převodu oblasti, výchozí data, Převést, Hotovo, Reset) a § 7 (Přehled
  převodu — Další krok, Oblasti převodu, stavový řádek)
- `help/import-dat/kroky-a-oblasti.md`
- kód doplňku `modules/imports/core/src/`:
  - `Overview/ConversionStatus.php`, `ConversionState.php`, `NextStep.php`
  - `Areas/PlanStatus.php`, `StepStatus.php`, `AreaStatus.php`,
    `AreaFocus.php`, `StepState.php`, `AreaState.php`, `AreaModeNames.php`
  - `Ui/SourcesViewer.php` (`overviewTab()`, `nextStepNotice()`,
    `newValuesNotices()`, `stepsContent()`), `Ui/ImportsViewerBase.php`
    (`planStatus()`, `settingsTable()`, `standardBlocks()`,
    `decideEntriesAction()`), `Ui/AreasViewer.php` (stav a počty oblasti,
    akce)
  - `Status/ConversionStatusProvider.php`, `config/conversionPlan.jsonc`,
    `module.jsonc` (`recordActions`)

## Rozhodnutí k designu (potvrzená 2026-12-03, #185)

- **D95** — stránka „Převod dat“ první v sekci Import dat, jen správce;
  stavový řádek vede sem; jediný otevřený zdroj (D75), jinak prázdný stav;
  agendy zůstávají v sekci pod ní (Podrobnosti).
- **D96** — obsah skládá server: hlavička zdroje, Další krok s hlavní
  akcí, akce zdroje, karty kroků; akce = stávající akce záznamu
  a navigace; po akci nové načtení, při běžící úloze obnova.
- **D97** — karta kroku: název, štítek stavu, věta o tom, na čem krok
  stojí, hlavní akce = rada pro tu oblast; čekající šedé „Čeká na: …“,
  hotové sbalené, rozbalený krok, na kterém převod stojí.
- **D98** — oblast: název (odkaz do detailu oblasti), způsob (návrh
  zdroje), stav, počty; hlavní akce a menu.
- **D99** — náhled = co oblast v cíli postavila + věta z plánu převodu;
  druh náhledu deklaruje plán; načte se po rozbalení.
- **D100** — detail zdroje bez tabu Kroky a Dalšího kroku, místo nich
  odkaz na stránku.
- **D101** — Účty jako strom třída → skupina → syntetika → analytika se
  sloupci účet, druh, původ, staré účty.

## Upřesnění pro implementaci

### U1 — Stránka a vstup (D95)

- `module.jsonc` → `pages`: `conversion`, „Převod dat“ / „Data
  conversion“, ikona `cloud-download`, `navSection: "imports"`,
  `navOrder: 5`, `adminOnly: true`, třída `Ui\ConversionPage`.
- **Stavový řádek** „Převod dat“ (`ConversionStatusProvider`): akce pro
  správce `open_page` na stránku místo `open_viewer` na zdroj (u jednoho
  i více zdrojů).
- **Bez otevřeného zdroje:** hláška podle situace — zdroj převodu ještě
  není (napojí ho správce serveru `raw-source set`, ručně `shpd-ds
  raw-load`), nebo je převod ukončený (zdroj zamčený); odkaz na agendu
  Zdroje převodu. Karty se neukazují.

### U2 — Hlavička, Další krok, akce zdroje (D96)

- **Titulek** „Převod dat“, **podtitul** kód zdroje · čas aktivního snímku
  · převáděné období (`convert_from` → konec snímku); bez snímku nebo roku
  jen to, co je.
- **Štítky:** režim převodu (D65), zamčený zdroj.
- **Další krok** jako první hláška — text a úroveň z `NextStep` (stejné
  pořadí podmínek jako dnes, § 7), běžící úloha s fází. Hlavní akce stránky
  = dnešní hlavní tlačítko detailu zdroje pro tento krok (Načíst nový
  snímek, Úvodní nastavení, Obnovit mapy, Převzít úvodní nastavení ze
  zdroje, Rozhodnout položky, Převést vše, Otevřít oblast → `open_viewer`
  na oblast).
- **Další hlášky** z dnešního tabu Kroky: hotové oblasti k převedení
  (rada Převést vše), nové hodnoty v hotových oblastech, data z jiného
  způsobu (rada Začít znovu).
- **Menu akcí zdroje:** akce záznamu zdroje z `PageContext::recordActions()`
  (Převést vše, Načíst nový snímek, Obnovit mapy, Úvodní nastavení,
  Ověřit spojení, Začít znovu, hromadná schválení návrhů) — dostupnost
  a dialogy řeší akce samy; hlavní akce v menu znovu není.
- **Obnova:** běží-li pro zdroj úloha, `refreshSeconds: 5`.

### U3 — Karty kroků (D97)

- Karta na krok plánu v pořadí plánu, `id` = id kroku, titulek
  „<pořadí> · <název>“.
- **Štítek** podle `StepState` (texty jako stav kroku v tabu Kroky);
  `tone`: hotový `success`, `mismatch` `warning`, ostatní `neutral`.
- **Čekající krok** (`Locked`): `muted`, štítek „Čeká na: <kroky z
  `requires`, které nejsou hotové>“, bez akcí; jde rozbalit (oblasti bez
  akcí, náhledy ano).
- **Podtitul** = věta o oblasti, na které krok stojí — stejná rada jako
  Další krok, jen pro první nedokončenou oblast kroku
  (`StepStatus::firstOpenArea()`); u hotového kroku kdy a kdo ho dokončil
  (poslední Hotovo v kroku).
- **Hlavní akce karty** = akce té oblasti podle jejího stavu:
  `undecided` → Způsob (u kroku Úvodní nastavení s kandidáty Převzít
  úvodní nastavení ze zdroje), `stale` → Obnovit mapy, `mismatch` → Začít
  znovu, `toDecide` → Rozhodnout položky (`open_viewer` s filtry, jako
  `decideEntriesAction()`), `toConvert` / `lockedToConvert` → Převést,
  `ready` → Hotovo. Rozhodování o radě se **nezdvojí**: vytáhnout ho
  z `NextStep` / `SourcesViewer` do jedné třídy (např. `Overview\AreaAdvice`),
  kterou použije Další krok i karta.
- **Rozbalení:** `open` = krok, na kterém převod stojí
  (`PlanStatus::currentStep()`); ostatní sbalené. Těla karet jsou vždy
  líná (`lazy`) — čtou cílová data.

### U4 — Oblasti v těle karty (D98)

Položka na oblast kroku v pořadí plánu:

- **název** s `link` = `open_viewer` na `imports.core.areas` a řádek
  oblasti,
- **štítky:** stav oblasti (texty jako seznam oblastí), štítek nových
  hodnot,
- **meta:** způsob (`AreaModeNames`), u nerozhodnuté oblasti s návrhem
  „zdroj navrhuje: <způsob>“, počty „k rozhodnutí N · k zápisu N · nálezy
  N“ (stejné počty jako seznam oblastí); u hotové kdy převedená,
- **hlavní akce** podle stavu jako u karty (U3); **menu:** ostatní akce
  záznamu oblasti (Způsob, Převést, Hotovo, Odemknout, Reset oblasti),
  Rozhodnout položky a Otevřít položky (`open_viewer` na položky mapy),
  Otevřít oblast,
- **obsah** = náhled (U5); u čekajícího kroku bez akcí.

### U5 — Náhledy oblastí (D99)

- **Deklarace v plánu** u oblasti: `preview` = druh náhledu z registru
  doplňku (`Areas\Preview\…`), u `table` navíc sloupce. Oblast bez
  `preview` náhled nemá. Kontrolu deklarace dělá načtení plánu
  (`ConversionPlanRules`).
- **Každý náhled** začíná větou: kolik řádků oblasti je v cíli (z toho
  s původem) a co udělá Převést podle plánu převodu oblasti („Převést
  založí 11, aktualizuje 2“ / „Převést nic nezapíše“; u výchozích dat
  „chybí N výchozích řádků“). Nerozhodnutá oblast: „Oblast zatím nemá
  způsob.“ a náhled cíle.
- **Druhy a oblasti:**

| Oblast | Náhled |
|---|---|
| Parametry zdroje dat, Parametry osnovy | tabulka parametrů jako v detailu oblasti (`settingsTable()`) |
| Fiskální roky | tabulka: rok, od, do, počet měsíců, původ |
| Vlastní firma | vlastnosti: název, kód, IČO, DIČ, sídlo, počet adres a bankovních účtů, původ |
| Registrace DPH | tabulka: kód, název, DIČ, periodicita přiznání, platnost |
| Účty | strom (U6) |
| Saldokonta | tabulka: název, účet, druh |
| Bankovní účty | tabulka: název, číslo účtu / IBAN, měna, účet v účetnictví |
| Střediska | tabulka: kód, název |
| Osoby | souhrn: počty podle typu (Firma, Člověk), z toho s původem, adresy, bankovní účty; odkaz `open_viewer` do agendy Osoby |

- **Tabulky** nejvýš 20 řádků (jako plán převodu oblasti), pak „a dalších
  N“; řádek s původem je odkaz `open_detail`, je-li viewer cílové tabulky.
- Náhled čte cíl **hromadně** (počty agregací, žádný dotaz na řádek).

### U6 — Účty jako strom (D101)

- **Řádky:** všechny účty cílové osnovy; rodič podle úrovně —
  skupina pod třídou (`g1`), syntetika pod skupinou (`g2`), analytika pod
  syntetikou (`g3`); chybějící rodič = kořen (`TreeRowsBuilder`).
  Sourozenci podle čísla účtu.
- **Sloupce:**
  - **účet** (stromový): číslo a název,
  - **druh**: rozvaha / výsledovka / podrozvaha (`account_kind`),
  - **původ**: štítek „ze zdroje“ u řádku s původem převodu, „systémový“
    u `is_system`,
  - **staré účty**: klíče zdroje, které na účet vedou — položky mapy účtů
    se schváleným „zmapovat“ s cílem `@<číslo>` a řádek s původem
    (založit); nejvýš tři, pak „+N“. Jeden agregační dotaz nad položkami
    mapy.
- `expandDepth: 1` (třídy rozbalené). Nad 5 000 účtů hláška (#194 D6).

### U7 — Detail zdroje převodu (D100)

- `SourcesViewer`: tab Kroky a hláška Další krok zanikají; Přehled začíná
  hláškou „Převod řídí stránka Převod dat“ s akcí `open_page`. Hlavní akce
  detailu podle Dalšího kroku zaniká (akce záznamu zdroje zůstávají).
- Ostatní taby (Přehled bez Dalšího kroku, Roky, Mapy, Snímky, Úlohy) beze
  změny. Kód, který přešel na stránku nebo do `AreaAdvice`, se z vieweru
  odstraní, ne zdvojí.

### U8 — Dokumentace a nápověda

- `docs/import-converter.md` § 7: nová podkapitola **Stránka Převod dat**
  (kontrakt karet, rady, náhledy, strom) místo „Přehled převodu (D40)“;
  detail zdroje zkrácený; stavový řádek s `open_page`; § 6a deklarace
  `preview`.
- `modules/imports/core/README.md`, `help/import-dat/kroky-a-oblasti.md`
  (práce ze stránky, náhledy, strom účtů), `python3 scripts/help-index.py`.

## Mimo rozsah

- grafy a diagnostika převodu
- náhledy položek a dokladů (oblasti zatím nejsou)
- mazání rozhodnutí mapy (D88)
- skrytí agend z postranního panelu (navigace to neumí)

## Kroky (commit strategie)

1. Rada pro oblast (`AreaAdvice`) vytažená z Dalšího kroku a tabu Kroky —
   beze změny chování + testy.
2. Náhledy oblastí: deklarace v plánu, registr, tabulky, vlastnosti,
   souhrn, parametry (U5) + testy.
3. Strom účtů (U6) + testy.
4. Stránka `ConversionPage`: hlavička, Další krok, akce zdroje, karty,
   oblasti (U1–U4), stavový řádek + testy.
5. Detail zdroje bez tabu Kroky (U7) + úprava testů.
6. Dokumentace a nápověda (U8), `python3 scripts/tasks-index.py`, stav
   tasku.

## Testy

- **Unit:** `AreaAdvice` (každý stav oblasti → rada a akce; krok Úvodní
  nastavení s kandidáty), karta kroku (štítek, tón, `muted`, „Čeká na“,
  `open`), meta oblasti, věta náhledu z plánu převodu, strom účtů z pole
  řádků (rodiče podle `g1`–`g3`, chybějící rodič, staré účty „+N“),
  kontrola deklarace `preview`.
- **Integrační** (testovací konektor, zdroj dat `free` v režimu převodu):
  - stránka bez zdroje, se zdrojem bez snímku, s plánem v průběhu
    (otevřený krok, čekající kroky šedé), hotový plán,
  - tělo každé karty: oblasti s akcemi z `recordActions`, náhledy všech
    druhů, strom účtů se sloupcem starých účtů ve způsobu „výchozí
    Shipardu“ s mapou,
  - běžící úloha → `refreshSeconds`,
  - stavový řádek s `open_page`, detail zdroje bez tabu Kroky.

## Ověření na dev serveru

Člověk se zdrojem `54dw-o…` (`realCopy`):

1. Import dat → Převod dat: hlavička, „Plán převodu je hotový“, čtyři
   hotové karty sbalené.
2. Rozbalit každý krok: oblasti se stavem a akcemi, náhledy; Účty jako
   strom (třídy rozbalené, sloupec starých účtů), Osoby jako souhrn.
3. Reset jedné oblasti a zpět (Způsob, Převést, Hotovo) ze stránky — karta
   a Další krok se mění s akcemi.
4. Stavový řádek „Převod dat“ otevře stránku; detail zdroje má odkaz na
   stránku a nemá tab Kroky.

## Hotovo když

- [x] stránka Převod dat v sekci Import dat se stavovým řádkem, prázdnými stavy a hlavičkou
- [x] karty kroků se stavem, radou, hlavní akcí, šedými čekajícími kroky a línými těly
- [x] oblasti s počty, akcemi a náhledy; Účty jako strom se starými účty
- [x] rada pro oblast na jednom místě pro Další krok i karty
- [x] detail zdroje bez tabu Kroky a Dalšího kroku
- [x] testy prochází, dokumentace, nápověda a hlavička tasku aktualizované
- [x] ověření na dev serveru (člověk)

## Výsledek ověření

**Naostro s přihlášením** (2026-12-03, headless Chromium, jednorázový zdroj
dat třídy `free` v režimu převodu se syntetickým snímkem, po ověření
smazaný): položka stavového řádku „Převod dat“ → **Otevřít Převod dat**
(`open_page`) → stránka; položka **Převod dat** první v sekci Import dat;
hlavička (kód · snímek · období, štítek Režim převodu), Další krok, čtyři
karty kroků (čekající tlumené s „Čeká na: …“), líná těla (`…/cards/<krok>`
200), řádky oblastí se štítky, počty a náhledy; akce záznamu z karet přes
sdílený dialog — Způsob, Převést (Účty výchozí Shipardu: 677 výchozích
řádků a 1 parametr), Hotovo — a po každé nové načtení: karta i Další krok
se mění, hotový krok se sbalí a další otevře; strom účtů (sloupce Účet /
Povaha účtu / Původ / Staré účty, třídy rozbalené), tabulka parametrů;
menu oblasti a stránky; detail zdroje s taby Přehled / Roky / Mapy / Snímky
/ Úlohy, hláškou a tlačítkem Otevřít Převod dat, bez Dalšího kroku.

**Co naostro ověřit nešlo:** testovací konektor je fixtura mimo kořeny
modulů serveru, takže jednorázový zdroj dat konektor neměl — hlavní akce
stránky a stavy závislé na mapách (ze zdroje, rozhodnout položky, Převést
vše, data z jiného způsobu, načtení snímku) kryjí integrační testy
(`ConversionPageTest`, `AreaPreviewsTest`, `ImportOverviewTest`).

**Člověk na `54dw-o…`** (2026-12-04, se skutečným konektorem po
`ds-upgrade`): stránka funguje a vypadá dobře. Kontrola čtením: zkompilovaná
konfigurace zdroje dat nese `core.pages`, plán převodu beze změny (deset
oblastí zamčených, bez nálezů), `import-convert --dry-run` nemá co zapsat.

**Cena stránky** (měřeno jen čtením na `54dw-o…`, hotový plán, deset
oblastí): po první verzi stála stránka ≈ 0,25–0,4 s a 155 dotazů, tělo
karty ≈ 0,5–0,75 s a 240–270 dotazů (strom účtů ≈ 170 kB JSON) — SQL bylo
z toho pod 0,1 s, zbytek PHP: každá třída akce záznamu si načítala stav
plánu sama a Reset oblasti u každé oblasti i definice tabulek z modulů.
Od 2026-12-04 stránka stav plánu a definice tabulek akcím po dobu čtení
sdílí (`Areas\PlanShare`, `docs/import-converter.md` § 7 → Sdílený stav
plánu): stránka ≈ 60–110 ms a 75 dotazů, tělo karty ≈ 65–80 ms
a 85–110 dotazů. Změna jádra potřeba nebyla — definice tabulek má kontext
stránky. Detail oblasti a zdroje ve vieweru sdílení nemá (stav plánu tam
čte každá třída akce jednou na požadavek).

## Odchylky od zadání

- **Hlavní akce stránky u oblasti** (U2) není „Otevřít oblast“, ale akce,
  která radu provede — akce záznamu oblasti s názvem oblasti v popisku
  („Účty: Převést“), u rozhodování Rozhodnout položky; Otevřít oblast jen
  u oblasti `settings`, která se rozhoduje v Nastavení.
- **Bez hlavní akce** je prvním tlačítkem stránky odkaz „Zdroj převodu
  <kód>“; štítek „Zdroj zamčený“ je jen v prázdném stavu po ukončení
  převodu (zamčený zdroj není otevřený, stránka ho jako zdroj neukazuje).
- **Karty neradí, dokud převod stojí před plánem** (běžící úloha, snímek,
  konektor, mapy) — říká to Další krok; položka oblasti radí vždy akci nad
  oblastí samotnou (převzetí celého kroku nabízí karta).
- **Řádek oblasti neopakuje nerozhodnutý způsob** (říká ho štítek) a počet
  nálezů zahrnuje i uložené nálezy posledního Převést — stejně teď počítá
  seznam oblastí.
- **Hláška v detailu zdroje nemá tlačítko** (blok hlášky akci nenese) —
  `open_page` je hlavní tlačítko detailu.
- **Položka stavového řádku s běžící úlohou** (`imports.core.jobs`) vede
  dál na detail zdroje — výsledek úlohy je tam.
- **Sloupec „druh“ stromu účtů** se jmenuje podle sloupce tabulky „Povaha
  účtu“; Saldokonta mají sloupce název, účty (seznam čísel z tabulky účtů
  saldokonta) a kategorii úhrady; bankovní účty mají účet v účetnictví jen
  s modulem, který sloupec přidává.
- **Rozcestník nápovědy** (`scripts/help-index.py`) bere jako agendu menu
  i stránku modulu s `navSection` — jinak by řádek „Převod dat“ v katalogu
  neprošel kontrolou.
