# Task: Převod — výchozí data Shipardu, krok Účetní rozvrh, saldokonta a Reset oblasti (etapa 3d)

**Stav:** hotovo — 2026-12-03 (#185 D84–D89, etapa 3d); ověřeno testy, na jednorázovém zdroji dat v režimu převodu a na dev serveru se zdrojem `54dw-o…` (viz „Výsledek ověření“)

**Issue:** #185 (D67, D71, D72, D73, D79, D84–D90; komentář „Etapa 3d — rozhodnutí D84–D90“)

**Cíl:** Převod umí naplnit oblast **výchozími daty Shipardu** tak, aby to
přežilo Začít znovu, a krok **Účetní rozvrh** dostane vše, co cílový zdroj
dat potřebuje pro účetnictví:

- nový způsob oblasti **„výchozí Shipardu“** (`standard`) — Převést doplní
  chybějící výchozí řádky (D84, nahrazuje D69),
- krok Účetní rozvrh: oblast **Parametry osnovy**, **Účty** ze zdroje
  nebo výchozí, v obou způsobech **systémové účty**, oblast
  **Saldokonta** (D85, D87),
- mapa v oblasti, kterou nestaví převod, jde jen zmapovat nebo nepřevádět
  (D86),
- akce **Reset oblasti** (D88) a nález **data z jiného způsobu** (D89).

Souběžně privátní task `shipard_old_import:tasks/connector-chart-variant.md`
(návrh druhu osnovy podle zápisů deníku ve třídách 4 a 9).

## Před implementací přečti

- issue #185: D67–D73, D79, D84–D90 a komentáře k etapě 3 (3a, 3b, 3c,
  3c-1, 3c-2, 3d)
- `tasks/account-chart-seed.md` (D90 — parametr
  `economy.accountChartSeed`, jedno místo cesty k seedu osnovy)
- `docs/import-converter.md` § 2, § 5 (obnova, návrhy), § 6 (rozhodnutí),
  § 6a (plán, oblasti, stav, plán převodu, Převést, Hotovo), § 7 (další
  krok), § 8 (Začít znovu)
- `docs/ds-setup.md` § 2 (vrstva B — výchozí data) a D18
- `docs/accbal.md` (saldokonta, varianta seedu, #69 D18)
- kód:
  - imports.core `Areas/` (`ConversionPlan`, `ConversionPlanRules`,
    `PlanArea`, `AreaMode`, `AreaModeRules`, `AreaModes`, `AreaLocks`,
    `AreaLockRules`, `AreaStore`, `AreaState`, `PlanStatus`, `AreaDiff`,
    `AreaDiffReader`, `SettingsDiff`, `AreaConverter`, `ConvertTelling`,
    `AreaFocus`), `Maps/` (`MapRefresher`, `ProposalRules`,
    `EntryDecisions`, `MapEntryDocument`), `Actions/`, `Ui/`
  - `src/Core/Settings/LayerCParameterWriter.php`
  - `src/Command/DataSource/DsUpgradeCommand.php` (výchozí data, větev
    režimu převodu)
  - provisionery: `modules/economy/accounting/src/AccountChartProvisioner.php`,
    `TransitAccountsProvisioner.php`, `OffBalanceAccountsProvisioner.php`,
    `modules/economy/accbal/src/BalancesProvisioner.php`,
    `ClearingInfrastructureProvisioner.php`
- testy: testovací konektor `tests/Fixtures/modules/test/importConnector`

## Rozhodnutí k designu (potvrzená 2026-12-03, #185)

- **D84** — způsob „výchozí Shipardu“: Převést doplní chybějící výchozí
  řádky podle klíče, nic nepřepíše ani nesmaže, řádky bez původu; stav
  z toho, co chybí; Začít znovu oblast postaví znovu.
- **D85** — krok Účetní rozvrh: parametry osnovy s návrhem konektoru;
  Účty ze zdroje nebo výchozí; v obou způsobech systémové účty.
- **D86** — mapa v oblasti, kterou nestaví převod: jen zmapovat nebo
  nepřevádět; oblast hotová, až jsou položky rozhodnuté.
- **D87** — Saldokonta: „výchozí Shipardu“ nebo „ručně“, výchozí varianta
  (ne `legacy`).
- **D88** — Reset oblasti vrátí způsob a zámek u oblasti i u zamčených
  oblastí navazujících kroků; rozhodnutí map ani data nemění.
- **D89** — oblast, která není „ze zdroje“, a má v cíli řádky s původem
  z položek své mapy, není hotová; nález radí Začít znovu.

## Upřesnění pro implementaci

### U1 — Plniče výchozích dat

Rozhraní v imports.core (např. `Areas\Standard\StandardFill`):

| Metoda | Co dělá |
|---|---|
| `missing(...)` | **jen čte**: co by se doplnilo (počet a klíče, např. čísla účtů nebo kódy saldokont) a případně proč doplnit nejde (chybí parametr) |
| `fill(...)` | doplní chybějící řádky; existující nemění, nic nemaže; vrátí počty |

- **Plniče volají provisionery modulů** — stejný kód jako `ds-upgrade`,
  žádná kopie pravidel párování. Použitým provisionerům přibude čtecí
  `plan()` (co by `provision()` založil) nad stejnou logikou. Je to první
  krok ke směru „suchý běh výchozích dat“ z #185.
- **Registr plničů** v imports.core (`id` → třída). Plán oblasti na
  plnič odkazuje přes `id`; plnič se volá jen tehdy, když jsou aktivní
  moduly oblasti (`requiresModules`).
- **Plniče v 3d:**

| `id` | Co doplní | Provisionery |
|---|---|---|
| `accountChart` | výchozí osnovu druhu z `economy.accountChart`; bez rozhodnutého druhu nic a důvod „chybí druh osnovy“ | `AccountChartProvisioner` (cesta k seedu z jednoho místa, `account-chart-seed.md` U2) |
| `systemAccounts` | 261100, 261400 (+ syntetika 261), 756100, 799100 (+ syntetiky a povaha 75–79), 261200, 261300 | `TransitAccountsProvisioner`, `OffBalanceAccountsProvisioner`, účtová část `ClearingInfrastructureProvisioner` (rozdělit na účty a saldo skupinu) |
| `balances` | výchozí saldokonta (výchozí varianta, ne `legacy`) a skupinu `unmatched_payments` | `BalancesProvisioner`, saldo část `ClearingInfrastructureProvisioner` |

- Řádky plničů **nemají původ** (D71 — patří lidem) a zapisují je
  provisionery přímo jako v `ds-upgrade`. Je to jediná výjimka z pravidla
  „do tabulek nastavení zapisuje jen `AreaConverter`“ — volá je on.
- `missing()` se volá při každém čtení stavu plánu, proto levně: seed
  soubor jednou za požadavek, jeden dotaz na tabulku.

### U2 — Plán: nové vlastnosti oblasti

| Vlastnost | Význam | Pravidla (`ConversionPlanRules`) |
|---|---|---|
| `standard` | `id` plniče; oblast smí mít způsob „výchozí Shipardu“ | plnič existuje |
| `ensure` | seznam `id` plničů, které Převést spustí po zápisu oblasti ve způsobu „ze zdroje“ i „výchozí Shipardu“ | plniče existují |
| `fromSource: false` | oblast nemá způsob „ze zdroje“ — nemá mapu, tabulka nemusí mít `exchangeKey` ani původ | konektor jí mapu nepřipojí (`MapDefinitionRules`); bez `standard` smí jen „ručně“ |
| `modeParameters` | `{způsob: {klíč vrstvy C: hodnota}}` — parametry, které Převést v daném způsobu nastaví | klíč je v `LayerCParameters::SPECS`, jeho modul v `requiresModules`, hodnota projde `LayerCParameters::validate()` |

**Krok `chart` (Účetní rozvrh)** v `conversionPlan.jsonc`:

| Oblast | Název | Vlastnosti |
|---|---|---|
| `chartParameters` | Parametry osnovy | `kind: settings`, `parameters: ["economy.accountChart"]`, `requiresModules: ["economy.accounting"]` |
| `accounts` | Účty | beze změny + `standard: "accountChart"`, `ensure: ["systemAccounts"]`, `modeParameters: {"source": {"economy.accountChartSeed": false}, "standard": {"economy.accountChartSeed": true}}` |
| `balances` | Saldokonta | `table: economy_accbal_balances`, `fromSource: false`, `standard: "balances"`, `requiresModules: ["economy.accbal"]` |

### U3 — Způsob „výchozí Shipardu“ a Převést

- `AreaMode::Standard` (`standard`), texty `imports.core.areaModes`
  „Výchozí Shipardu“ / „Shipard defaults“. `AreaModeRules`: jen oblast se
  `standard`; způsob „ze zdroje“ nejde u `fromSource: false`.
- **Převést** (`AreaConverter`) v jedné transakci oblasti:
  1. ve způsobu „ze zdroje“ dnešní zápis podle mapy; ve způsobu „výchozí
     Shipardu“ `fill()` plniče oblasti,
  2. plniče z `ensure`,
  3. `modeParameters` aktuálního způsobu přes `LayerCParameterWriter` se
     stejnými pravidly jako oblast `settings`: nerozhodnutý parametr se
     nastaví, stejný je beze změny, **odlišný se nepřepíše a je nález**
     (D71).
- **Po doplnění výchozích dat** se obnoví mapa oblasti (po commitu,
  `MapRefresher` s `onlyMap`) — návrh „stejný kód“ potřebuje cílové
  řádky.
- **Stav oblasti** (`PlanStatus`): k dnešnímu plánu převodu se přičte
  `missing()` plniče oblasti a plničů `ensure` a rozdíl `modeParameters`.
  Ve způsobu „výchozí Shipardu“: něco chybí = `toConvert`
  (`lockedToConvert`), nic = `ready` (`done`). Plnič, který doplnit nemůže
  (chybí druh osnovy), je nález.
- **Převést vše a Začít znovu** fungují beze změny: fáze `convert` oblast
  ve způsobu „výchozí Shipardu“ naplní znovu.
- Výsledek a detail oblasti: „doplněno N výchozích řádků“ po plničích.

### U4 — Mapa v oblasti, kterou nestaví převod (D86)

Platí pro způsoby „ručně“ a „výchozí Shipardu“ u oblasti s mapou:

- **Návrhy** bez „založit“: obnova map dává `proposeCreate` jen ve
  způsobu „ze zdroje“ (`MapRefresher` zná způsob oblasti mapy).
- **Schválení „založit“** odmítne `EntryDecisions` i ruční cíl
  (`MapEntryDocument`) s textem „V oblasti, kterou plní ručně nebo
  výchozí data, se nezakládá — zmapuj na existující záznam, nebo
  nepřeváděj.“
- **Změna způsobu ze „ze zdroje“ na jiný** (`AreaModes::change()`):
  schválená rozhodnutí „založit“ mapy oblasti se vrátí na návrh (v novém
  způsobu nemají smysl), ostatní rozhodnutí zůstávají; mapa se obnoví.
  Opačný směr nemění nic.
- **Stav:** oblast s mapou v těchto způsobech je `toDecide`, dokud má
  položka ve snímku nerozhodnuté nebo neplatné rozhodnutí; jinak platí
  U3 (výchozí Shipardu), resp. `ready` (ručně).
- Hromadná schválení a Převzít úvodní nastavení (D81) se chovají stejně —
  schvalují jen návrhy, které v daném způsobu platí.

### U5 — Reset oblasti (D88)

Akce záznamu **Reset oblasti** (`resetArea`, jen správce) na oblasti:

- **Nabízí se**, když oblast není nerozhodnutá nebo je zamčená, a na
  zdroji neběží úloha.
- **Rozsah:** oblast + **zamčené** oblasti v krocích, které na kroku
  oblasti přímo nebo nepřímo závisí (`requires`). Potvrzení je
  vyjmenuje a řekne, že rozhodnutí map ani data se nemění.
- **Provedení** v jedné transakci: odemknout (bez pravidla „odzadu“ —
  rozsah je celý) a způsob na „nerozhodnuto“ přes `AreaModes::change()`
  (vrátí politiku mapy u způsobu „nepřevádí se“).
- Oblast `settings`: totéž (způsob a zámek), parametry v Nastavení
  zůstávají.

### U6 — Data z jiného způsobu (D89)

- Oblast s mapou, která **není ve způsobu „ze zdroje“**, a cílová tabulka
  má řádky s původem z položek její mapy (pravidlo párování D79) →
  nový stav **`mismatch`** („Data z jiného způsobu“), v pořadí stavů
  hned za `stale`. Platí i pro zamčenou oblast — hotová není.
- Detail oblasti a Další krok radí **Začít znovu** (změna způsobu se do
  dat promítne až jím). Převést se u takové oblasti nenabízí.
- Opačný směr (řádky výchozích dat v oblasti „ze zdroje“) poznat nejde —
  výchozí data nemají původ; kolize klíčů hlásí plán převodu jako dnes.

### U7 — Zobrazení, dokumentace, nápověda

- **Dialog Způsob:** „Výchozí Shipardu“ s nápovědou (co plnič doplní,
  u Účtů podle druhu osnovy).
- **Tab Kroky a detail oblasti:** chybějící výchozí řádky (počet,
  u malých tabulek seznam), `modeParameters` a jejich stav, stav
  `mismatch`, akce Reset oblasti.
- **Dokumentace:** `docs/import-converter.md` § 6a (způsob, plniče,
  vlastnosti plánu, D86, Reset, `mismatch`), § 7 (další krok), § 8
  (Začít znovu staví i výchozí data); `docs/ds-setup.md` § 2 odkaz na
  plniče převodu; README doplňku.
- **Nápověda** `help/import-dat/kroky-a-oblasti.md`: Účetní rozvrh
  (převést rozvrh, nebo výchozí osnova a mapa starých účtů na nové),
  Saldokonta, Reset oblasti, Data z jiného způsobu. Pak
  `python3 scripts/help-index.py`.

## Mimo rozsah

- rozdělení `economy.accountChart` (D90, `tasks/account-chart-seed.md`)
- návrh druhu osnovy konektorem (privátní task)
- oblasti číselných řad, jednotek a druhů položek (s kroky Položky
  a Příprava dokladů)
- akce Smazat rozhodnutí mapy; suchý běh výchozích dat v `ds-upgrade`
  mimo převod
- krok Osoby

## Kroky (commit strategie)

1. `plan()` u použitých provisionerů, rozdělení `ClearingInfrastructureProvisioner`,
   plniče a jejich registr (U1) + unit testy.
2. Vlastnosti plánu a pravidla, krok Účetní rozvrh v plánu (U2) + testy.
3. Způsob „výchozí Shipardu“, Převést s plniči a `modeParameters`, stav
   (U3) + integrační testy.
4. Mapa v oblasti, kterou nestaví převod (U4) + testy.
5. Reset oblasti (U5) a stav `mismatch` (U6) + testy.
6. Zobrazení, dokumentace, nápověda (U7), `python3 scripts/tasks-index.py`,
   stav tasku.

## Testy

**Unit:**

- `plan()` provisionerů odpovídá tomu, co `provision()` založí (prázdná
  tabulka, částečně plná, plná),
- pravidla plánu: `standard` / `ensure` s neznámým plničem, `fromSource`
  s mapou, `modeParameters` s neznámým klíčem nebo neplatnou hodnotou,
- `AreaModeRules` se způsobem `standard`,
- `ProposalRules` bez „založit“ mimo způsob „ze zdroje“.

**Integrační** (zdroj dat `free` v režimu převodu, testovací konektor):

- **Účty ze zdroje:** Převést založí účty mapy, doplní systémové účty
  a nastaví `economy.accountChartSeed = false`; druhý běh nic,
- **Účty výchozí:** bez druhu osnovy nález; s druhem Převést doplní
  osnovu a systémové účty, nastaví `true`; mapa pak navrhuje „stejný
  kód“; „založit“ nejde schválit; oblast hotová až s rozhodnutými
  položkami,
- **změna způsobu** ze zdroje na výchozí vrátí rozhodnutí „založit“ na
  návrhy a dá stav `mismatch`; Začít znovu ho vyřeší,
- **Saldokonta:** Převést doplní výchozí saldokonta a `unmatched_payments`,
  druhý běh nic,
- **odlišný `modeParameters`** (parametr rozhodnutý jinak) = nález,
  hodnota se nepřepíše,
- **Reset oblasti** u Účtů vrátí i zamčené navazující oblasti
  (Bankovní účty, Střediska) na nerozhodnuto, rozhodnutí map a data
  zůstanou,
- **Začít znovu:** oblasti ve způsobu „výchozí Shipardu“ jsou po něm
  znovu naplněné a vyrovnané.

## Ověření na dev serveru

Dělá člověk se zdrojem `54dw-o…` (`realCopy`), po `account-chart-seed.md`
a privátním tasku:

1. `ds-upgrade`, Obnovit mapy (nebo Načíst nový snímek).
2. Krok Účetní rozvrh ukáže nerozhodnuté Parametry osnovy a Saldokonta;
   Účty jsou zamčené ze zdroje a chybí jim systémové účty a parametr —
   „K převedení“.
3. Parametry osnovy převzít ze zdroje, Účty převést znovu (systémové
   účty, `economy.accountChartSeed = false`), Saldokonta „výchozí
   Shipardu“ a Převést; zamknout.
4. **Scénář nové osnovy** (volitelně): Reset oblasti Účty (vyjmenuje
   Bankovní účty a Střediska), způsob „výchozí Shipardu“ → stav „Data
   z jiného způsobu“ → Začít znovu → výchozí osnova, mapa starých účtů
   s návrhy „stejný kód“.

## Hotovo když

- [x] plniče výchozích dat s čtecím `plan()` provisionerů
- [x] způsob „výchozí Shipardu“ s Převést, stavem a `modeParameters`
- [x] krok Účetní rozvrh: Parametry osnovy, Účty se systémovými účty,
  Saldokonta
- [x] mapa v oblasti, kterou nestaví převod, jen zmapovat / nepřevádět
- [x] Reset oblasti a stav `mismatch`
- [x] testy prochází, dokumentace, nápověda a hlavička tasku aktualizované
- [x] ověření na dev serveru (člověk, 2026-12-03)

## Výsledek ověření (2026-12-03)

Jednorázový volný zdroj dat v režimu převodu (`ds-create --conversion`,
doplněk importu, syntetický snímek z `tests/Fixtures/raw/converter.sql`
přes `raw-load`), po ověření smazaný. Způsoby a zámky nastavené skriptem
nad službami doplňku (totéž co akce Způsob, Hotovo a Reset oblasti),
převod příkazy `import-convert` a `import-restart` — tedy **skutečné
seedy a skutečný reset**, které testy nad sdíleným zdrojem dat nekryjí:

- Účty „výchozí Shipardu“ bez druhu osnovy: suchý běh hlásí 12 systémových
  účtů k doplnění a nález „druh osnovy není rozhodnutý“.
- S druhem `default`: Převést doplnilo 677 účtů (všechny V pořádku, žádný
  s původem, 12 systémových mezi nimi) a nastavilo
  `economy.accountChartSeed = true`; Saldokonta 9 včetně
  `unmatched_payments`. Druhý běh nic nezapsal, oblasti „Připraveno“.
- Reset oblasti Účty vrátil na nerozhodnuto i zamčené Bankovní účty;
  data beze změny.
- Začít znovu (skutečný reset): zamčené oblasti „Hotovo, k převedení“
  s 677 + 9 řádky k doplnění, Převést vše je postavilo znovu a krok
  Účetní rozvrh byl hotový.

Naživo **neověřeno**: způsob „ze zdroje“ se systémovými účty, D86 a stav
„Data z jiného způsobu“ — konektor `testSystem` je fixture mimo kořeny
modulů serveru, takže ověřovací zdroj byl bez konektoru (bez map; fázi
`convert` proto Začít znovu přeskočilo a doběhlo ji `import-convert`).
Tyhle cesty kryjí integrační testy. Detail oblasti a tab Kroky
v prohlížeči neproklikané — obsah kryjí integrační testy viewerů.

### Dev server, zdroj `54dw-o…` (2026-12-03)

`realCopy`; způsoby, Reset, Začít znovu a Hotovo dělal člověk, kontrola
čtením a `import-convert --dry-run`.

- **Parametry osnovy** převzaté ze zdroje: druh `default` (návrh konektoru
  podle deníku).
- **Reset oblasti Účty** vrátil na nerozhodnuto i zamčené Bankovní účty
  a Střediska, rozhodnutí map a data zůstala.
- **Scénář nové osnovy:** Účty „výchozí Shipardu“ → Začít znovu →
  677 účtů výchozí osnovy bez původu včetně systémových účtů (261100,
  261200, 261300, 756100, 757100, 799100), `economy.accountChartSeed =
  true`; Saldokonta 9. Mapa starých účtů: 67 použitých účtů dostalo návrh
  „stejný kód“, 597 nepoužitých „nepřevádět“, dva použité účty bez
  protějšku zmapoval člověk ručně na účty výchozí osnovy.
- Všech devět oblastí je zamčených a suchý běh Převést vše nemá co zapsat.

**Nálezy z ověření** (zapsané v #185):

- Z detailu oblasti se nedá dostat k položkám mapy, které čekají na
  rozhodnutí — řeší navazující task (akce Rozhodnout položky).
- Položka bez protějšku ve výchozí osnově jde jen zmapovat nebo
  nepřevádět; vlastní analytika založená ručně nepřežije Začít znovu —
  D91, navazující task.
- Převedený bankovní účet nemá účet v účetnictví (`accounting_account`);
  konektor ho neposílá — k přípravě dokladů.

## Odchylky od zadání (implementace 2026-12-03)

- **Cesta k seedu bez `ModulePathResolver`** (U1). Plniče běží i ve
  viewerech a akcích, kde resolver není. Seed si provisioner najde vedle
  sebe: `AccountChartProvisioner::seedFile()` / `forKind($db, $kind)`
  (změna API z D90) a nový `BalancesProvisioner::forDefaultSeed($db)`.
- **Systémové účty podle kódu, ne podle tabulky v U1.** `261400` se dnes
  nezakládá (`TransitAccountsProvisioner` má 261 a 261100), podrozvaha
  zakládá i 757 a 757100. Plnič bere seznamy z provisionerů. **Povahu
  existujících účtů 75–79 plnič neopravuje** (`provision(fixKinds: false)`)
  — plnič existující řádek nemění; opravu dál dělá `ds-upgrade` mimo režim
  převodu.
- **Oblast s odvozenými rozhodnutími je z D86 vyjmutá** (U4). Položky
  fiskálních roků schvaluje pravidlo prvního roku jako „založit“ a jsou
  jen ke čtení — ve způsobu „ručně“ by oblast byla navždy `toDecide`.
- **Nerozhodnutá oblast návrhy „založit“ dostává dál** (U4) — Převzít
  úvodní nastavení a jeho počty se nemění.
- **Změna způsobu řídí nový způsob, ne starý** (U4). Zadání: „ze zdroje“ →
  jiný vrátí „založit“ na návrh, opačný směr nic. Implementace: vstup do
  „ručně“ / „výchozí Shipardu“ odkudkoli (i po Resetu z „nerozhodnuto“)
  vrátí schválená „založit“ mezi **nerozhodnuté** a mapu obnoví — položka
  dostane návrh platný v novém způsobu (stejný kód, nepoužito, nebo nic);
  opačný směr mapu obnoví také, aby se návrhy „založit“ vrátily. Jedno
  pravidlo `PlanArea::createsFromMap()`.
- **Výchozí Shipardu: nejdřív Převést, pak rozhodovat** (U3 × U4). Chybí-li
  výchozí řádky, je oblast `toConvert` i s nerozhodnutými položkami mapy —
  návrh „stejný kód“ přijde až s doplněnými řádky; teprve potom `toDecide`.
- **`mismatch` jen pro „nepřevádí se“, „ručně“ a „výchozí Shipardu“** (U6).
  Nerozhodnutá oblast se nehlídá (nejdřív volba způsobu). Počítají se
  řádky s původem z položek mapy **v jakémkoli stavu** — archivovaný účet
  dál drží číslo. Stav blokuje i Hotovo (pravidlo `mismatch`), ne jen
  Převést.
- **Reset oblasti rozhodnutí nemění, ale mapu může obnovit** (U5): byla-li
  oblast ve způsobu, který z mapy nestaví, vrátí se nerozhodnutým položkám
  návrhy „založit“. Schválená rozhodnutí a data zůstávají.
- **Nová oblast `chartParameters` potřebuje návrh konektoru.** Testovací
  konektor druh osnovy navrhuje; konektor starého Shipardu ho dodá
  privátní task — do té doby jde oblast jen „ručně“ (osnova v Nastavení).
- **Testy plničů běží nad vlastním seedem.** Sdílený integrační zdroj dat
  výchozí osnovu i saldokonta má, takže by plniče neměly co doplnit;
  registr plničů (`StandardFills::with()`) dostává v testu plnič nad
  fixture seedem. Skutečné seedy kryjí unit testy `plan()` × `provision()`
  a ověření člověkem.
- **Položky mapy v zamčené oblasti plněné ručně** nedávají upozornění
  „nové hodnoty v hotové oblasti“ — to dál počítá jen plán převodu oblasti
  „ze zdroje“. Zamčená oblast zůstává `done`.
