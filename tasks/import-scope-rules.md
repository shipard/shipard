# Task: Převod — rozsah převodu, pravidla (#225 D2–D8)

**Stav:** hotovo — 2026-12-28 (#225 D2–D8); integrační testy nad testovacím konektorem, nad zdrojem převodu s reálnými daty zatím neověřeno (odchylky na konci); průvodce a výběr v řádku navazují v `tasks/import-scope-wizard.md`

**Issue:** #225 (D2–D8), #185 (D33, D34, D67, D82, D84, D86, D89, D91, D94, D102–D104, D107, D114, D115, D144, D157)

**Cíl:** Převod umí převést jen vybranou část zdroje. Uživatel vybere, co
chce (osoby, položky, doklady, místa, smlouvy), a převod sám dopočítá, které
oblasti jsou k tomu potřeba, ostatní vynechá a rozhodovat nechá jen to, co
výběr opravdu používá. Po tomto tasku:

- plán převodu ví, co je volba uživatele a co podklad, a umí z výběru
  spočítat rozsah i s důvody (D2, D3);
- „nepřevádí se“ smí mít každá oblast, kterou nic vybraného nepotřebuje,
  a taková oblast je rovnou hotová (D2);
- položky mapy, které výběr nepotřebuje, neblokují oblast (D4);
- účty dostanou návrh i podle syntetiky (D5);
- rok pro doklady a rok pro „používané“ jsou dvě hodnoty (D6);
- bez Dokladů se účetní položka převede i bez účtu (D7);
- rozsah jde nastavit a změnit jednou službou a příkazem (D8).

Obrazovky se mění jen tak, aby po změně pravidel říkaly pravdu. Průvodce,
sbalené „Mimo rozsah“, výběr v řádku a seznam k doplnění jsou druhý task.
Do té doby se rozsah nastavuje příkazem `shpd-ds import-scope`.

**Modelový případ:** Osoby a Položky, výchozí osnova Shipardu, bez dokladů.
Na zdroji dat `8sxn-s…` to dnes znamená rozhodnout 235 použitých účtů
(113 má stejné číslo v nové osnově), než se vůbec otevřou Osoby. Položky
přitom potřebují 80 účtů: 3 mají stejné číslo, 37 má pod svou syntetikou
jediný analytický účet, 40 zůstane na výběr.

## Před implementací přečti

- issue #225, `docs/import-converter.md` § 2 (`ImportPeriod`), § 4, § 5
  (Obnova map, Návrhy), § 6a celou, § 7 (Další krok, Úvodní nastavení), § 8
- `modules/imports/core/config/conversionPlan.jsonc` (komentáře v hlavičce)
  a krok Smlouvy v `modules/facility/buildings/module.jsonc`
- kód `modules/imports/core/src/`:
  - `Areas/ConversionPlan.php`, `ConversionPlanRules.php`, `PlanArea.php`,
    `AreaModeRules.php`, `AreaModes.php`, `AreaState.php`, `AreaStatus.php`,
    `PlanStatus.php`, `AreaDiff.php`, `AreaDiffReader.php`,
    `ValueReferences.php`, `AreaReset.php`, `AreaLocks.php`,
    `ConversionDiscard.php`, `SettingsDiffReader.php`,
    `Records/RecordsReader.php`, `Records/RecordConverter.php`
  - `Maps/PendingEntries.php`, `ProposalRules.php`, `EntryProposer.php`,
    `MapRefresher.php`, `MapStore.php`, `EntryDecisions.php`,
    `SourceSetup.php`, `SourceDocument.php`
  - `Connector/ImportPeriod.php`, `Overview/ConversionStatus.php`,
    `ConversionState.php`, `MapCounts.php`, `AreaAdvice.php`
  - `Actions/ApproveProposalsAction.php`, `SetupAction.php`,
    `TakeSetupFromSourceAction.php`

## Rozhodnutí k designu (potvrzená 2026-12-28, #225)

- ✓ **D2** Vynechat jde každou oblast, kterou nic vybraného nepotřebuje;
  vynechaná oblast je rovnou vyřízená.
- ✓ **D3** Oblast čeká jen na to, co opravdu potřebuje. Osoby nečekají na
  Účetní rozvrh.
- ✓ **D4** Rozhodují se jen účty, které výběr potřebuje.
- ✓ **D5** Návrh účtu podle syntetiky, má-li nová osnova pod ní jediný
  analytický účet. Schvaluje člověk.
- ✓ **D6** Dvě volby roku: od kdy převést doklady a od kdy jsou osoby
  a položky „používané“. Bez Dokladů se fiskální roky nepřevádějí.
- ✓ **D7** Bez Dokladů se účetní položka převede i bez účtu; účet doplněný
  ručně další Převést nesmaže.
- ✓ **D8** Rozsah jde později změnit. Odebrání oblasti s převedenými daty
  vyžaduje Přestavět z rozhodnutí.

## Upřesnění pro implementaci

### U1 — Role oblasti v plánu (D2)

Oblast plánu dostane nepovinný klíč `scope`:

```jsonc
"scope": { "choice": true }                          // volba uživatele
"scope": { "choice": true, "with": ["fiscalYears"] } // a co navíc potřebuje
"scope": { "extraOf": "documents" }                  // volitelný doplněk volby
"scope": { "always": true }                          // v rozsahu vždy
```

Oblast bez `scope` je **podklad**: v rozsahu je, jen když ji něco potřebuje.

| Oblast | `scope` |
|---|---|
| `parameters`, `ownPerson` | `always` |
| `persons`, `items`, `places` | `choice` |
| `documents` | `choice`, `with: ["fiscalYears", "balances"]` |
| `costCenters`, `cashDesks`, `docKinds` | `extraOf: "documents"` |
| `accounts` | podklad, `with: ["chartParameters"]` |
| `contracts` (modul Budovy) | `choice`, `with: ["contractKinds", "places"]` |
| ostatní | podklad |

`with` smí mít i podklad a smí v něm být i oblast `settings` a oblast, na
kterou se neodkazuje (`fiscalYears`, `balances`) — proto to není
`references`. Pravidla v `ConversionPlanRules`: `always`, `choice`
a `extraOf` se vylučují, `extraOf` míří na oblast s `choice`, cílová oblast
doplňku je `optional`, `with` jmenuje existující oblasti a ne sebe.
`visibleFor()` z `with` vypouští oblasti, které zdroj dat nemá; volba
v kroku modulu (Smlouvy) funguje bez úpravy převodníku.

### U2 — Výpočet rozsahu (D2)

Čistá třída `Areas\Scope\ScopeResolver` (bez databáze):

```php
/** @param list<string> $choices vybrané volby a doplňky (id oblastí) */
public static function resolve(ConversionPlan $plan, array $choices): ScopePlan;
```

1. Začni volbami, doplňky a oblastmi `always`. Doplněk bez své volby je
   `\InvalidArgumentException`.
2. Opakuj, dokud se něco mění: ke každé oblasti v rozsahu přidej její
   `with` a z `references` ty oblasti, které **nejsou `optional`**, nebo
   jsou v `skipWhenNotConverted`. Volitelná oblast v `references` se
   nepřidává — odkaz do ní smí být prázdný (#185 D115), a platí to i pro
   `requiredReferences` (bez pokladen se nepřevedou jen faktury hotově,
   #185 D144).
3. `ScopePlan` u každé oblasti nese, jestli je v rozsahu, a **důvod**: které
   volby ji potřebují (id voleb, ne mezilehlých oblastí — Bankovní účty
   potřebují Doklady, ne Druhy smluv). Volba, kterou potřebuje jiná volba,
   je `forced` (Osoby u Dokladů).

Očekávané výsledky (testuj nad skutečným plánem):

| Volby | V rozsahu navíc k `parameters`, `ownPerson` |
|---|---|
| Osoby | `persons` |
| Položky | `items`, `units`, `itemKinds`, `vatGroups`, `accounts`, `chartParameters` |
| Místa | `places`, `placeKinds` |
| Doklady | vše kromě `places`, `placeKinds` a doplňků; `persons` a `items` `forced` |
| Smlouvy | `contracts`, `contractKinds`, `places` (`forced`), `placeKinds`, `persons`, `items` (`forced`) a podklady položek, `numberSeries`, `bankAccounts` |

### U3 — Uložení rozsahu a dvě data (D6)

`imports_core_sources` dostane sloupce (systémové, v `keepOnReset` už je):

| Sloupec | Obsah |
|---|---|
| `scope` | JSON seznam vybraných voleb a doplňků; `NULL` = rozsah nikdo nevybral |
| `usage_from` | začátek roku, od kterého se osoby a položky berou jako používané; `NULL` = celá historie |

`first_fiscal_year` a `convert_from` zůstávají a znamenají **jen doklady**
a fiskální roky. Zápis jen přes `RawRegistry`.

**Zdroj s `scope = NULL`** (převod rozpracovaný před touto změnou) se chová
přesně jako dnes: v rozsahu je celý plán, `usage_from` se nečte a používané
období začíná `convert_from`. Nic se nemigruje.

`ImportPeriod::ofSource()` se rozdělí:

| Metoda | Začátek období | Kdo volá |
|---|---|---|
| `ofUsage($source, …)` | `usage_from`; při `scope = NULL` `convert_from` | `MapRefresher` (statistika, návrhy, `AreaModeSource`) |
| `ofRecords($source, …)` | `convert_from`; bez Dokladů v rozsahu `usage_from` | `RecordsReader`, `RecordConverter`, `SettingsDiffReader` |

- `MapRefresher` dnes předává `FirstYearDecisions` hodnotu `$period->from`.
  Nově musí dostat `convert_from`, jinak by „používané od roku“ řídilo
  fiskální roky.
- Aktuálnost mapy (`period_from`) se porovnává s `usage_from`, resp. při
  `scope = NULL` s `convert_from` — `ConversionStatus`, `MapsViewer`.
- S Doklady v rozsahu musí být `usage_from` nejpozději `convert_from`,
  jinak by osobě z převáděného dokladu chyběl návrh. Pozdější hodnotu
  odmítni s vysvětlením.
- „Rok zvolený“ (`ConversionState::$yearChosen`, `extraDone` kroku `setup`,
  `TakeSetupFromSourceAction`) nově znamená **rozsah vybraný** a s Doklady
  i zvolený první rok; při `scope = NULL` dál `convert_from !== null`.
- Formulář zdroje (`SourceDocument`) dál mění jen první rok a jen s Doklady
  v rozsahu; je-li `usage_from` pozdější, posune ho s sebou.
- `ConversionDiscard` (Začít od začátku) maže i `scope` a `usage_from`;
  Přestavět z rozhodnutí je nechává.

Konektor se nemění — dostává `ImportPeriod` jako dosud.

### U4 — „Nepřevádí se“ podle rozsahu (D2)

- `AreaModeRules::violation()` dovolí `skip` oblasti, která je `optional`,
  **nebo ji nepotřebuje žádná oblast, která se převádí** (způsob jiný než
  `skip`; nerozhodnutá se počítá jako převáděná). Potřebu dává pravidlo
  z U2 nad skutečnými způsoby, ne nad uloženým `scope`. Platí pro oblasti
  s tabulkou, `settings` i `records`. Nový kód pravidla `neededBy` jmenuje
  oblasti, které ji potřebují.
- `optional` si nechává jediný další význam: odkaz do oblasti smí být
  prázdný (`ValueReferences::emptiesValue()`). Vynechání podle rozsahu
  `optional` **nenastavuje**.
- `AreaState`: způsob `skip` je `Done` i bez zámku (dnes `Ready`), i pro
  oblasti `settings` a `records`. `Mismatch` (data z jiného způsobu) má
  dál přednost. Hotovo se u takové oblasti nenabízí.
- Dialog Způsob nabídne „nepřevádí se“ podle stejného pravidla.

### U5 — Osoby nečekají na Účetní rozvrh (D3)

V `conversionPlan.jsonc` má krok `persons` `requires: ["setup"]`. Osoby na
účty neodkazují, pravidla `references` platí dál (Příprava dokladů dosáhne
na rozvrh přes Číselníky). Odemykání odzadu se tím u Osob uvolní samo.
Ostatní kroky zůstávají: vynechané oblasti jsou `Done` (U4), takže krok
z vynechaných oblastí nikoho nezdrží.

### U6 — Které položky mapy jsou potřeba (D4)

`imports_core_map_entries` dostane systémový sloupec `need` (tinyint,
výchozí 2):

| Hodnota | Význam |
|---|---|
| 0 | výběr ji nepotřebuje — neblokuje a nepočítá se k rozhodnutí |
| 1 | odkazuje na ni něco, co smí vzniknout i bez ní (U8) — nabízí se, neblokuje |
| 2 | potřebná — chování jako dnes |

Počítá ho jediná služba `Maps\NeededEntries` pro celý zdroj převodu:

- `scope = NULL` → všude 2;
- mapa oblasti s `choice`, `always` nebo `extraOf` a mapa s odvozenými
  rozhodnutími → 2;
- mapa podkladu, na jehož oblast odkazuje převáděná oblast **záznamů**
  (Doklady, Smlouvy) → 2, protože odkazy záznamů dopředu neznáme;
- jinak podle odkazů v uložených `create_values` a `create_children`
  položek map převáděných oblastí. Odkazy dává položka ve snímku, která
  sama má `need > 0`, má hodnoty pro založení a **není** „zmapovat“ ani
  „nepřevádět“. Výsledek je nejvyšší potřeba ze všech odkazů: 1, když
  odkaz smí zůstat prázdný (U8), jinak 2.

Mapy se procházejí od konce plánu — odkaz vždy míří do dřívější oblasti,
takže stačí jeden průchod (Položky → Druhy položek → Účty). Mapa bez
odkazů se nečte (osob jsou tisíce). Zapisují se jen změněné řádky.

**Kdy se přepočítá:** na konci obnovy map, po změně způsobu oblasti a po
rozhodnutí položky mapy, jejíž oblast má `references`; hromadné schválení
přepočítá jednou na konci. V téže transakci jako změna.

**Kdo ho čte:** `PendingEntries` (predikát i podmínka SQL — na rozhodnutí
čeká jen `need = 2`), `MapCounts`, `AreaDiff` (skupina `toDecide`)
a hromadná schválení (jen `need > 0`). Rozhodnutá položka s `need = 0` se
převádí dál podle rozhodnutí — kdo ji schválil, chce ji.

`AreaStatus` nese počet položek s `need = 1` bez rozhodnutí
(`optionalToDecide()`) a počet nepotřebných. Rada a řádek oblasti je řeknou
(„K výběru zbývá 40 účtů, převod na ně nečeká“), stav oblasti nemění.

### U7 — Návrh podle syntetiky (D5)

Oblast `accounts` v plánu dostane:

```jsonc
"proposeByPrefix": { "length": 3, "where": { "account_level": 4 } }
```

Obnova map u nerozhodnuté položky, která nemá cíl „stejný kód“, vezme první
tři znaky `same_code_candidate`. Je-li v cílové tabulce **právě jeden** živý
řádek (ne archiv, ne koš) s klíčem na tuhle předponu a podmínkou `where`,
navrhne „zmapovat“ na něj s navrhovatelem `samePrefix` („Jediný účet pod
518“).

- Pořadí v `ProposalRules`: nepoužito → stejný kód → **předpona** →
  založit → nezmapováno.
- Jen ve způsobu, kde se „založit“ nenavrhuje (`!proposesCreate()` —
  výchozí Shipardu, ručně). Ve způsobu „ze zdroje“ má účet vzniknout, ne
  splynout s jiným.
- Kandidát delší než předpona — syntetický účet zdroje se nenavrhuje.
- Kandidáti jedním dotazem na mapu (seskupit podle předpony), ne po
  položkách. Řádek s původem téže položky se nepočítá.
- `samePrefix` je heuristika (`isHeuristic()`), obnova ho smí přepsat.
  Pravidlo D153 (#195) pro schválené „stejný kód“ se na něj nevztahuje;
  zmizelý cíl hlásí nález „cíl neexistuje“.
- Sloupec důvodu, filtr, hromadné schválení „Schválit návrhy „jediný účet
  pod syntetikou““ na mapě i na zdroji.

### U8 — Odkaz, který smí zůstat prázdný bez Dokladů (D7)

Oblasti `items` a `itemKinds` dostanou:

```jsonc
"emptyReferences": { "to": ["accounts"], "unless": "documents" }
```

Platí, jen když se oblast `unless` nepřevádí (způsob `skip`). Pak odkaz do
jmenované oblasti s výsledkem `undecided` nebo `notConverted` není nález:

- **Sloupec** (účet položky) se z hodnot **vynechá**, ne vynuluje — nový
  řádek ho má prázdný a u existujícího se neporovnává.
- **Vyřešený** účet se zapíše při založení a do řádku, kde je účet prázdný.
  Účet, který v řádku už je, Převést v tomto režimu nemění — mohl ho
  doplnit člověk (D7).
- **Závislý řádek** (pravidlo účtování druhu položky), kterému odkaz chybí,
  se přeskočí a není to nález. Kolik jich je, řekne souhrn oblasti.
- Ostatní výsledky (`missing`, `notCreated`, `targetMissing`, …) zůstávají
  nálezem.

S Doklady v rozsahu se nemění nic: účet je povinný a nevyřešený odkaz je
nález. Pravidla plánu: `to` je podmnožina `references`, sloupec odkazu
v cílové tabulce je nullable, `unless` je existující oblast.

Smlouvy výjimku neruší — neúčtují se při převodu. Rada u Účtů má ale říct,
že faktura ze smlouvy s položkou bez účtu se zaúčtuje s chybou.

### U9 — Nastavení a změna rozsahu (D8)

Služba `Areas\Scope\ScopeSetup` je jediná cesta zápisu rozsahu, v jedné
transakci:

```php
public function plan(array $source, ScopeInput $input): ScopeChange;  // nic nezapisuje
public function apply(array $source, ScopeInput $input, ?int $userId): ScopeChange;
```

`ScopeInput`: volby a doplňky, odkud vzít podklady (`accounts`,
`itemKinds`, `numberSeries` → `source` / `standard`), první rok dokladů,
rok používaných. `apply()`:

1. uloží `scope`, `usage_from` a s Doklady první rok (bez Dokladů ho
   vyprázdní); změnu roku hlídá `AreaLocks::guardFirstYearChange()`,
2. nastaví způsoby podle tabulky níže,
3. obnoví mapy a přepočítá `need`.

| Oblast | Způsob |
|---|---|
| mimo rozsah | `skip` (i zamčená — zámek se sundá) |
| v rozsahu, dnes `skip` nebo nerozhodnutá | odpověď uživatele u `accounts`, `itemKinds`, `numberSeries`; `standard` u oblasti, kterou zdroj neplní nebo nemá způsob „ze zdroje“; jinak `source` |
| `parameters`, `ownPerson`, `fiscalYears` v rozsahu, nerozhodnuté | beze změny — řeší je krok Úvodní nastavení (#226) |
| v rozsahu s jiným způsobem | beze změny, kromě jiné odpovědi uživatele: pak Reset oblasti (#185 D88) a nový způsob |

`ScopeChange` vyjmenuje přidané, odebrané a změněné oblasti a ty, které po
změně zůstanou s daty z jiného způsobu a chtějí Přestavět z rozhodnutí.
Mimo režim převodu (ostrý provoz) přestavba nejde, takže odebrání oblasti
s převedenými daty služba **odmítne**. Přidat oblast jde i tam. Běžící
úloha změnu odmítne.

Akce Úvodní nastavení (`SetupAction`) do druhého tasku zůstává a volá
`ScopeSetup` s dosavadním rozsahem; u `scope = NULL` se chová jako dnes.

### U10 — Příkaz `import-scope`

```bash
shpd-ds import-scope <kód>                       # vypíše rozsah, důvody a způsoby
shpd-ds import-scope <kód> --choices=persons,items --accounts=standard \
    --item-kinds=standard --usage-from=2026 [--dry-run] [--json]
```

Volby `--choices` (i doplňky), `--accounts`, `--item-kinds`,
`--number-series` (`source` / `standard`), `--documents-from`,
`--usage-from` (rok zdroje, nebo `all`). Bez terminálu bez dotazu, vypíše
`ScopeChange`. Popis v `docs/cli.md`.

### U11 — Dokumentace a nápověda

- `docs/import-converter.md`: nový oddíl Rozsah převodu v § 6a (role
  oblastí, výpočet, `need`, prázdné odkazy), § 3 (sloupce), § 4 (dvě data),
  § 5 (pořadí návrhů), stavy a způsoby, § 8 (co maže Začít od začátku);
  hlavička `conversionPlan.jsonc` (`scope`, `emptyReferences`,
  `proposeByPrefix`).
- `modules/imports/core/README.md`, `modules/facility/buildings/README.md`.
- `help/import-dat/kroky-a-oblasti.md`: kdy jde oblast nepřevádět, Osoby
  nečekají na rozvrh, návrh podle syntetiky, položky bez účtu.
- Řádek v `tasks/README.md`, `scripts/tasks-index.py`,
  `scripts/help-index.py`.

## Testy

PHPUnit jen s úzkým `--filter`. Integrační testy jen na zdroji dat třídy
`free` (`SHIPARD_INTEGRATION_DS_PATH`).

- **`ScopeResolverTest`** (nový, unit): tabulka U2 nad skutečným plánem
  i s krokem Smlouvy, důvody, `forced`, doplněk bez volby.
- **`ConversionPlanTest`**: pravidla `scope`, `emptyReferences`,
  `proposeByPrefix`; Osoby `requires: ["setup"]`; `visibleFor()`.
- **`AreaModeRulesTest`**: `skip` nevolitelné oblasti, kterou nikdo
  nepotřebuje × potřebuje; oblast záznamů a `settings`.
- **`AreaStateTest`**: `skip` = `Done` bez zámku ve všech třech druzích;
  `Mismatch` má přednost; položky s `need < 2` stav nemění.
- **`ImportPeriodTest`**: `ofUsage` × `ofRecords`, `scope = NULL`.
- **`ProposalRulesTest`**: pořadí, předpona jen mimo „založit“, jediný ×
  dva × žádný kandidát, syntetický účet.
- **`NeededEntriesTest`** (nový, integrační): řetěz Položky → Druhy → Účty;
  položka „nepřevádět“ a „zmapovat“ odkazy nedává; oblast záznamů dá všem 2;
  `scope = NULL`; druhý běh nezapíše nic; shoda predikátu
  a `PendingEntries::condition()`.
- **`ItemsAreaTest`**: bez Dokladů položka bez rozhodnutého účtu vznikne
  s prázdným účtem a oblast jde označit Hotovo; ručně doplněný účet přežije
  Převést i pozdější rozhodnutí v mapě účtů; prázdný účet se po rozhodnutí
  doplní; s Doklady nález jako dnes; pravidlo druhu bez účtu se přeskočí.
- **`ScopeSetupTest`** (nový, integrační): modelový případ od začátku do
  Hotovo; přidání Dokladů do hotového převodu Osob a Položek; odebrání
  oblasti s daty → `Mismatch`, v ostrém provozu odmítnuto; jiná odpověď na
  podklady; `--dry-run` nezapisuje; `usage_from` po `convert_from`.
- **`MapRefreshTest`**, **`FirstYearDecisionsTest`**, **`SourceSetupTest`**,
  **`ConversionDiscardTest`**, **`RebuildJobTest`**: dvě data, rozsah přežije
  přestavbu a Začít od začátku ho smaže. **Zdroj s `scope = NULL`**: stávající
  testy projdou beze změny očekávání (kromě `skip` = `Done`).

## Kroky (commit strategie)

1. `feat(imports): role oblastí a výpočet rozsahu převodu (#225 D2, D3)` —
   U1, U2, U4, U5.
2. `feat(imports): rozsah a období používaných na zdroji převodu (#225 D6)`
   — U3.
3. `feat(imports): rozhodují se jen potřebné položky map (#225 D4)` — U6.
4. `feat(imports): návrh účtu podle syntetiky (#225 D5)` — U7.
5. `feat(imports): položka bez účtu, když se nepřevádějí doklady (#225 D7)`
   — U8.
6. `feat(imports): nastavení a změna rozsahu, příkaz import-scope (#225 D8)`
   — U9, U10.
7. `docs(imports): rozsah převodu, nápověda (#225)` — U11, hlavička tasku.

Commit a push dělá člověk.

## Hotovo když

- [ ] `import-scope` s volbami Osoby a Položky a výchozí osnovou nastaví
      způsoby všech oblastí, ostatní vynechá a u každé řekne proč.
- [ ] Osoby jdou převést hned po Úvodním nastavení.
- [ ] Účty jdou označit Hotovo, i když zbývají účty k výběru, a Položky se
      převedou s prázdným účtem.
- [ ] Ručně doplněný účet položky další Převést nezmění.
- [ ] S Doklady v rozsahu jsou účty povinné jako dnes.
- [ ] Zdroj převodu rozpracovaný před změnou se chová stejně jako dosud.
- [ ] Testy výše zelené, `tasks-index.py --check`, `help-index.py --check`,
      `check-sensitive.py` projdou.
- [ ] Docs a nápověda odpovídají kódu, hlavička tasku aktualizovaná.

## Pasti

- **`optional` má dnes dva významy** — smí se vynechat a odkaz do ní smí být
  prázdný. Rozsah mění jen ten první. Kdyby vynechaná nevolitelná oblast
  začala dávat prázdné odkazy, doklad by tiše vznikl bez řady nebo účtu.
- **`$period->from` ≠ první převáděný rok.** Všude, kde se dnes bere začátek
  období jako první rok, se rozhodni, které datum tam patří (U3).
- **`need` je odvozená hodnota.** Nikdy podle ní nemaž ani neměň rozhodnutí;
  po změně rozsahu se jen přepočítá.
- **Vynechat ≠ `null`.** Účet s hodnotou `null` v hodnotách by při dalším
  Převést smazal, co člověk doplnil (U8).
- **Zamčená oblast Účty:** po Hotovo jde položky mapy jen číst. Zbylé účty
  se pak doplňují u položek (druhý task), ne odemykáním.
- **Přestavět z rozhodnutí** staví položky znovu ze zdroje, takže účty
  doplněné ručně na kartách ztratí. Dialog přestavby to musí říct s počtem.
- **Bez Dokladů nevzniknou fiskální roky převodem.** Ověř testem, že je při
  přechodu do ostrého provozu založí provisioner z parametrů a že převod
  Smluv ani Číselných řad na nich dřív nestojí.
- **Výkon:** mapa osob má tisíce položek. `need` a předponu počítej
  hromadně, stav plánu se čte při každém zobrazení stránky.
- Testy nikdy nad sdíleným zdrojem dat s reálnými daty.

## Mimo rozsah

- Průvodce, karta Mimo rozsah, výběr v řádku a seznam k doplnění —
  `tasks/import-scope-wizard.md`.
- Převzetí vlastní firmy a bankovních účtů z Nastavení — #226.
- Rozdělení tržeb za služby na analytiky při převodu na osnovu Shipardu —
  otevřená otázka v #225.
- Chování Převést v ostrém provozu — #227.

## Odchylky od zadání (implementace 2026-12-28)

Schválené při plánování:

- **Oblast `scope.always` nejde nepřevádět** — způsob „nepřevádí se“
  odmítne pravidlo kódem `notOptional`, i když ji nic nepotřebuje.
- **Hotový krok, jehož předchůdce se znovu otevře** (oblast mimo rozsah se
  vrátí do rozsahu): zámky navazujícího kroku zůstávají a krok se ukazuje
  jako „Čeká na…“, dokud se předchůdce nedokončí.
- **Oblast v rozsahu bez mapy a bez výchozích dat** dostane způsob „ručně“
  (tabulka U9 pro ni způsob neříká).

Upřesnění při implementaci:

- **U6:** „převáděná oblast“ je oblast se způsobem jiným než „nepřevádí
  se“; odkazy, podle kterých se počítá `need`, dává jen oblast, kde se
  z mapy smí zakládat. Agenda Položky map dostala navíc filtr a štítek
  **Potřeba**, řádek oblasti počty „k výběru zbývá“ a „rozsah nepotřebuje“.
- **U7:** filtr **Navrhl** nabízí všechny navrhovatele, ne jen nového.
- **U8:** `emptyReferences` bez `unless` platí vždy; účet s rozhodnutím
  „nepřevádět“ se u měkkého odkazu chová jako nerozhodnutý (sloupec se
  vynechá).
- **U9 — Reset oblasti při jiné odpovědi** = sundání zámků oblastí
  z rozsahu Resetu oblasti a přímá změna způsobu; navazující oblasti si
  způsob nechají.
- **U9 — mimo režim převodu** služba odmítne každou změnu způsobu, která
  by nechala oblast s daty z jiného způsobu (širší než „odebrání oblasti“
  ze zadání — totéž platí pro jinou odpověď na podklad).
- **U9:** odpověď na podklad, který v rozsahu není, se ignoruje
  a `ScopeChange` ji vyjmenuje; s Doklady v rozsahu je první rok povinný;
  „používané od“ při prvním výběru rozsahu = první rok dokladů, bez
  Dokladů dosavadní začátek; nerozhodnuté oblasti kroku Úvodní nastavení
  zůstávají beze změny; Parametry osnovy v rozsahu dostanou „ze zdroje“.
- **U10:** příkaz se v terminálu ptá `[y/N]` (zadání řeší jen běh bez
  terminálu); názvy oblastí ve výpisu jsou v jazyce konfigurace.
- **Fiskální roky bez Dokladů** (past): v režimu převodu je provisioner
  nezakládá — vzniknou až po přechodu do ostrého provozu z parametrů
  (pravidlo `FiscalYearsProvisioning`, kryjí ho jeho stávající testy);
  že rozsah Smluv fiskální roky neobsahuje, hlídá
  `BuildingsImportPlanTest`, a že je krok Úvodní nastavení hotový i s roky
  „nepřevádí se“, `ScopeSetupTest`.
- **Testy:** `ScopeSetupTest` nepřevádí výchozí data Shipardu (sdílený
  testovací zdroj dat by si je nechal) — položku s prázdným účtem a ručně
  doplněný účet kryje `ItemsAreaTest`.

Neověřeno: celý průchod nad zdrojem převodu s reálnými daty a soukromým
konektorem (zdroje dat v režimu převodu potřebují `ds-upgrade` — nové
sloupce `scope`, `usage_from`, `need`).
