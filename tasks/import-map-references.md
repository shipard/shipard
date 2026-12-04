# Task: Převod — odkazy v hodnotách konektoru (#185 D102–D104, D107)

**Stav:** hotovo — 2026-12-04: odkazy v hodnotách konektoru (`ValueReference`, `references` v plánu, `SourceReferenceRules` při obnově map), vyhodnocení při čtení plánu převodu (`Areas\ValueReferences`), nález `unresolved` / `childUnresolved`, odkaz v detailu položky mapy, Bankovní účty → Účty; ověřeno na `54dw-o…` (Výsledek ověření). #185 D102–D104, D107; navazuje `tasks/import-items.md`

**Issue:** #185 (D68, D70, D79, D86, D91, D93, D102–D107; komentář „Krok Položky a odkazy mezi mapami — rozhodnutí D102–D107“)

**Cíl:** Konektor dosud dodával pro „založit“ jen hotové hodnoty sloupců.
Záznam, který odkazuje na jiný převáděný záznam (účet položky, druh
položky, účet v účetnictví u bankovního účtu, později osoby a položky na
dokladech), takhle převést nejde: id v cíli zná až převodník a přestavbu
nepřežije. Task zavádí **odkazy v hodnotách konektoru**, jejich
vyhodnocení při čtení plánu převodu, nález pro nevyřešený odkaz
a deklaraci závislostí v plánu. Prvním uživatelem je oblast Bankovní účty
(D107) — účet v účetnictví odkazem přes mapu účtů.

Krok Položky (D105, D106) je samostatný task `tasks/import-items.md`;
konektor starého Shipardu doplní privátní task
`shipard_old_import:tasks/connector-items.md`.

## Před implementací přečti

- issue #185: D68, D70, D79, D86, D91, D93, D102–D107
- `docs/import-converter.md` § 2 (konektor, `SourceValue`), § 5 (obnova
  map, D93), § 6a (plán převodu, oblasti, plán převodu oblasti, Převést)
- `docs/exchange-format.md` § 8 (gramatika reference),
  `docs/table-definitions.md` § 4 (`exchangeKey`,
  `exchangeLookupColumns`), § 5 (reference na jinou tabulku), § 9 (původ)
- kód imports.core:
  - `Connector/SourceValue.php`, `Connector/SourceChildrenRules.php`
  - `Maps/MapRefresher.php` (`refreshMap()`, `checkChildren()`),
    `Maps/TargetTables.php` (resolver, `labels()`, `lineageRows()`)
  - `Areas/AreaDiffReader.php`, `Areas/AreaDiff.php` (`compute()`,
    `changes()`, `same()`), `Areas/AreaDiffGroup.php`,
    `Areas/AreaDiffItem.php`, `Areas/AreaConverter.php` (`apply()`,
    `applyChildren()`), `Areas/AreaConvertFinding.php`,
    `Areas/ConvertTelling.php`
  - `Areas/PlanArea.php`, `Areas/ConversionPlan.php`,
    `Areas/ConversionPlanRules.php`, `config/conversionPlan.jsonc`
  - `Ui/MapEntriesViewer.php` (`detailTabs()`, `withTargetLabels()`)
- `modules/core/exchange/src/Resolve/ReferenceResolver.php`,
  `ReferenceValue.php`, `ReferenceException.php`
- testovací konektor `tests/Fixtures/modules/test/importConnector/`
  (`TestSystemConnector` — mapy `bankAccounts` a `accounts`),
  `tests/Integration/Imports/ImportMapsTestCase.php`
- `modules/economy/bank/extensions/economy_codebooks_bank_accounts.jsonc`
  (sloupec `accounting_account`)

## Rozhodnutí k designu (potvrzená 2026-12-04, #185)

- **D102** — hodnota sloupce v `createValues` i v závislých řádcích smí
  být odkaz: `{"ref": "@…"}` (přirozený klíč cíle přes `ReferenceResolver`)
  nebo `{"map": "<mapa>", "key": "<klíč>"}` (přes rozhodnutí položky jiné
  mapy: zmapovat → `target_ref`, založit → řádek s původem z té mapy).
  Vyhodnocuje se při čtení plánu převodu, porovnává se jako id; hromadně.
- **D103** — nevyřešený odkaz je nález: řádek se nezapíše (existující
  zůstane, jak je), oblast není vyrovnaná, nález řekne, co rozhodnout.
  V detailu položky mapy se odkaz zobrazí čitelně.
- **D104** — oblast v plánu jmenuje oblasti, na které odkazuje
  (`references`); odkazovaná oblast je v kroku z `requires`, nebo dřív ve
  stejném kroku. Odkaz konektoru mimo seznam je chyba obnovy map.
- **D107** — bankovní účty dostanou účet v účetnictví odkazem přes mapu
  účtů.

## Upřesnění pro implementaci

### U1 — Tvar odkazu (D102)

Hodnota sloupce v `SourceValue::$createValues` a v `values` závislého
řádku je jako dosud skalár, nebo **objekt odkazu** v jednom ze dvou tvarů:

| Tvar | Význam |
|---|---|
| `{"ref": "@klíč"}`, `{"ref": "@sloupec:hodnota"}` | záznam cílové tabulky sloupce podle přirozeného klíče nebo sloupce z `exchangeLookupColumns` — gramatika `docs/exchange-format.md` § 8, hledá `ReferenceResolver` |
| `{"map": "accounts", "key": "518100"}` | záznam, na který vede rozhodnutí položky `key` v mapě `map` téhož zdroje převodu |

- **Holé id v `ref` není dovolené** — id přestavbu nepřežije (proto odkazy
  vznikají). Dovolené jsou jen tvary se zavináčem.
- **Cílová tabulka odkazu** je `reference` sloupce v definici tabulky
  (oblasti, nebo závislé tabulky). Odkaz smí nést jen sloupec, který
  `reference` má.
- Objekt v jiném tvaru (jiné klíče, prázdný `key`, `ref` bez zavináče) je
  chyba konektoru — hlídá ho už konstruktor `SourceValue` (jako tvar
  závislých řádků).
- **Odkaz se ukládá tak, jak ho dal konektor** (`create_values`,
  `create_children`) — je to pravda zdroje. Vyřešené id se nikam neukládá;
  počítá se při každém čtení plánu.
- Čtení tvaru na jednom místě (např. `Connector\ValueReference` s
  `parse(mixed): ?ValueReference` — `null` = skalár); pravidla, obnova,
  vyhodnocení i detail položky ho sdílejí.

### U2 — Závislosti v plánu (D104)

`config/conversionPlan.jsonc`, oblast: nepovinné `references: [id oblasti,
…]` — oblasti, na jejichž řádky odkazují hodnoty oblasti (oběma tvary).
`PlanArea::$references`. Pravidla `ConversionPlanRules`:

- každé id je oblast plánu, ne oblast sama, ne oblast `settings`; v seznamu
  nejvýš jednou,
- odkazovaná oblast je v kroku, na kterém krok oblasti stojí (`requires`,
  i tranzitivně), nebo **dřív ve stejném kroku** (pořadí oblastí v kroku
  = pořadí Převést vše),
- odkazovaná oblast smí být `fromSource: false` (výchozí data bez mapy —
  odkazuje se na ni jen tvarem `ref`).

Komentář v hlavičce `conversionPlan.jsonc` popíše `references` stejně jako
ostatní pole. Plán převodu se tím nemění pro oblasti, které `references`
nemají.

**D107 v plánu:** oblast `bankAccounts` dostane `references: ["accounts"]`
(krok Číselníky stojí na kroku Účetní rozvrh).

### U3 — Pravidla odkazů při obnově map (D104)

Nová čistá funkce vedle `SourceChildrenRules` (např.
`Connector\SourceReferenceRules::violations(SourceValue, ?PlanArea,
tables, maps)`), volaná z `MapRefresher` pro hodnoty i závislé řádky:

- sloupec s odkazem má v definici tabulky `reference`,
- tvar `ref`: cílová tabulka sloupce je tabulkou některé oblasti
  z `references` oblasti mapy,
- tvar `map`: mapa je mapou konektoru, její oblast je v `references`
  oblasti mapy a její cílová tabulka je cílovou tabulkou sloupce,
- odkaz v hodnotě mapy, která do plánu nepatří, je porušení.

Porušení = `\LogicException` se jménem mapy a nejvýš pěti porušeními,
**obnova nic nezapíše** (jako `SourceChildrenRules` a D93). Celá obnova
porovnává proti mapám, které konektor deklaruje (`maps()`), obnova jedné
mapy (`--map`) stejně.

Sloupec, který cílová tabulka ve zdroji dat nemá (rozšíření modulu, který
není zapnutý — např. účet v účetnictví u bankovních účtů bez
`economy.bank`), porušení není: hodnota i odkaz se vynechají jako dosud
(U5).

### U4 — Vyhodnocení odkazů (D102)

`AreaDiffReader::read()` vyhodnotí odkazy **schválených „založit“** před
`AreaDiff::compute()` — v `create_values` i v řádcích `create_children`.
Nová služba (např. `Areas\ValueReferences`) vrací hodnoty s id místo
odkazů a seznam nevyřešených odkazů po položce a závislém řádku (sloupec,
odkaz, důvod).

**Tvar `map`** — položka `key` mapy `map` téhož zdroje převodu:

| Stav položky | Výsledek |
|---|---|
| v mapě není | nevyřešeno `missing` |
| mimo snímek (`present = 0`) | nevyřešeno `notInSnapshot` |
| bez schváleného rozhodnutí (`unmapped`, `proposed`) | nevyřešeno `undecided` |
| schválené „zmapovat“ (`map`) | `target_ref` v cílové tabulce mapy přes `ReferenceResolver`; nenalezený nebo nejednoznačný = `targetMissing` |
| schválené „založit“ (`create`) | živý řádek cílové tabulky mapy s původem `import.<druh zdroje>` a `source_ref = key` (D70, D79); žádný = `notCreated` (oblast se ještě nepřevedla), archivovaný nebo v koši = `notCreated` |
| schválené „Nepřevádět“ (`skip`, i ze schváleného návrhu „nepoužito“) | nevyřešeno `notConverted` |

**Tvar `ref`** — `ReferenceResolver::resolve()` nad cílovou tabulkou
sloupce: `reference_not_found` = `notFound`, `reference_ambiguous` =
`ambiguous`, jiná chyba reference = `notFound` s textem resolveru.

**Hromadně:** počet dotazů nezávisí na počtu položek oblasti. Na
odkazovanou mapu nejvýš dva dotazy — položky mapy s použitými klíči a řádky
s původem jejích schválených „založit“ (poddotazem nad položkami mapy,
vzor U3 z `tasks/import-persons.md`). Hodnoty `target_ref` a `ref` přes
`ReferenceResolver`, jeden dotaz na rozlišnou hodnotu (resolver si nalezené
pamatuje). Služba drží výsledky po dobu jednoho čtení plánu (sdílení stavu
plánu `PlanShare` ji smí použít).

**Porovnání:** vyřešená hodnota je `int` id; `AreaDiff::changes()` ji
porovná s uloženým id jako číslo (`same()`). Změna rozhodnutí v odkazované
mapě (jiný cíl „zmapovat“) se tak projeví jako aktualizace řádku.

**Sloupec, který tabulka nemá** (U3), se nevyhodnocuje; ověřit, že
`AreaConverter::apply()` / `applyChildren()` při založení posílají jen
sloupce tabulky — jinak je vynechat.

### U5 — Nevyřešený odkaz je nález (D103)

- **Skupiny plánu:** `AreaDiffGroup::Unresolved` (položka mapy) a
  `AreaDiffGroup::ChildUnresolved` (závislý řádek) — mezi `findings()`,
  ne mezi `operations()`; `ChildUnresolved` mezi `children()`.
  - Položka s aspoň jedním nevyřešeným odkazem v `create_values` se
    nezakládá ani neaktualizuje; řádek, který už v cíli je, zůstane, jak
    je (vzor `Blocked`). Její závislé řádky se nesrovnávají.
  - Závislý řádek s nevyřešeným odkazem se přeskočí; ostatní řádky téže
    položky se srovnají.
  - Nevyřešený odkaz u položky, která je zároveň blokovaná konektorem,
    se nehlásí — blokace má přednost.
- **Nález Převést:** `AreaConvertFinding::UNRESOLVED` (a pro závislý řádek
  tentýž druh s tabulkou v textu), text `ConvertTelling::unresolved()`:
  popisek položky, název sloupce a důvod. Texty důvodů v
  `config/texts.jsonc` (cs, en), např.:
  - `missing` — „{klíč} v mapě {mapa} není“
  - `notInSnapshot` — „{klíč} v mapě {mapa} už ve snímku není“
  - `undecided` — „{klíč} je v mapě {mapa} k rozhodnutí“
  - `notConverted` — „{klíč} se podle mapy {mapa} nepřevádí“
  - `notCreated` — „{klíč} z mapy {mapa} ještě nevznikl — převeď oblast {oblast}“
  - `targetMissing` — „cíl {cíl} položky {klíč} v mapě {mapa} v datech není“
  - `notFound` / `ambiguous` — „{hodnota} v tabulce {tabulka} není“ / „… odpovídá víc záznamům“
- **Stav oblasti:** nevyřešený odkaz je nález — oblast s ním není
  vyrovnaná a krok není hotový (stejně jako `Blocked`); počty nálezů na
  stránce Převod dat a v detailu oblasti ho zahrnou. Rada pro oblast
  (`AreaAdvice`) beze změny — nálezy už vede.
- Nález **nepotřebuje nové rozhodnutí v odkazující mapě**: vyřeší se
  rozhodnutím v odkazované mapě (případně Odemknout) a novým Převést.

### U6 — Odkaz v detailu položky mapy (D103)

`MapEntriesViewer::detailTabs()`, skupina „Založení ve zdroji dat“: za
každý sloupec `create_values` s odkazem řádek „<název sloupce>: <cíl>“ —

- vyřešený odkaz popiskem cílového záznamu (`TargetTables::labels()`,
  u účtu číslo a název),
- nevyřešený textem důvodu z U5,
- „založit“ odkazované položky, jejíž řádek ještě nevznikl, klíčem
  s dovětkem „(založí se)“ jako dnes u cíle položky.

Jen detail jedné položky; seznam položek mapy beze změny. Odkazy
v závislých řádcích detail nevypisuje (dnes ukazuje jen počty řádků).

### U7 — Testovací konektor, dokumentace, nápověda

- **Testovací konektor:** mapa `bankAccounts` posílá `accounting_account`
  jako `{"map": "accounts", "key": …}`; jedna hodnota s odkazem na účet,
  který mapa účtů nepřevádí; varianta konektoru s odkazem mimo
  `references` (porušení) a s neplatným tvarem.
- `docs/import-converter.md`: § 2 tvar odkazu v hodnotách konektoru,
  § 5 pravidla odkazů při obnově, § 6a `references` v plánu, vyhodnocení,
  skupiny `Unresolved` / `ChildUnresolved` a nález; README doplňku.
- **Nápověda** `help/import-dat/kroky-a-oblasti.md`: co znamená nález
  „odkaz“ a jak ho vyřešit (rozhodnout položku odkazované mapy, převést
  oblast); Bankovní účty dostávají účet v účetnictví z mapy účtů. Pak
  `python3 scripts/help-index.py`.

## Mimo rozsah

- krok Položky, jednotky a druhy položek — `tasks/import-items.md`
- odkazy ze správce daně u registrace DPH a odkazy na dokladech —
  příprava dokladů
- odkaz přes mapu, jejíž oblast je v pozdějším kroku (pořadí kroků je
  pravidlo, ne výjimka)
- uložení vyřešených id (počítají se při čtení)

## Kroky (commit strategie)

1. Tvar odkazu a jeho čtení (U1), `references` v plánu a pravidla (U2)
   + unit testy.
2. Pravidla odkazů při obnově map (U3) + testy obnovy.
3. Vyhodnocení odkazů a nález (U4, U5) + unit testy `AreaDiff` a služby,
   integrační testy Převést.
4. Odkaz v detailu položky mapy (U6), D107 v plánu a testovacím konektoru
   (U2, U7) + integrační testy.
5. Dokumentace a nápověda (U7), `python3 scripts/tasks-index.py`, stav
   tasku.

## Testy

**Unit:**

- tvar odkazu: oba tvary, skalár, holé id v `ref`, chybějící / prázdný
  `key`, neznámé klíče objektu; konstruktor `SourceValue` odmítne neplatný
  tvar v hodnotách i závislých řádcích,
- `ConversionPlanRules`: `references` na neexistující oblast, na sebe, na
  oblast `settings`, na oblast v pozdějším kroku, na pozdější oblast téhož
  kroku, na krok jen tranzitivně z `requires` (v pořádku), dvakrát totéž,
- `SourceReferenceRules`: sloupec bez `reference`, `ref` na tabulku mimo
  `references`, `map` na mapu mimo `references`, mapa s jinou cílovou
  tabulkou, sloupec, který tabulka nemá (není porušení),
- vyhodnocení: všechny řádky tabulky z U4 (zmapovat, založit se vzniklým
  i nevzniklým řádkem, archivovaný řádek, nepřevádět, nepoužito,
  k rozhodnutí, mimo snímek, v mapě není, cíl nenalezen), `ref` nalezen /
  nenalezen / nejednoznačný; počet dotazů se nemění s počtem položek
  oblasti,
- `AreaDiff`: vyřešený odkaz shodný s uloženým id = beze změny, jiné id =
  aktualizace, nevyřešený = `Unresolved` a řádek beze změny, nevyřešený
  v závislém řádku = `ChildUnresolved` a ostatní řádky se srovnají,
  blokovaná položka nehlásí nevyřešený odkaz.

**Integrační** (zdroj dat `free` v režimu převodu, testovací konektor):

- Bankovní účty po převedených Účtech: Převést založí bankovní účet
  s účtem v účetnictví podle mapy účtů; druhý běh nic,
- změna cíle „zmapovat“ v mapě účtů (Odemknout, jiný cíl, Hotovo) →
  bankovní účet je v plánu aktualizace a Převést ho přepíše,
- účet, který mapa účtů nepřevádí → nález s textem `notConverted`,
  bankovní účet se nezaloží, oblast není vyrovnaná; po rozhodnutí
  „zmapovat“ a Převést je oblast vyrovnaná,
- konektor s odkazem mimo `references` = chyba obnovy, mapy beze změny,
- detail položky mapy bankovních účtů ukazuje účet číslem a názvem,
  u nevyřešeného důvod,
- **Začít znovu:** bankovní účty se postaví znovu i s účtem v účetnictví,
- zdroj dat bez `economy.bank`: odkaz ve sloupci, který tabulka nemá, se
  vynechá bez nálezu (pokud integrační prostředí takový zdroj dat umí
  připravit; jinak unit testem nad definicí tabulky bez sloupce).

## Ověření na dev serveru

Dělá člověk se zdrojem `54dw-o…` (`realCopy`), po privátním tasku
(`connector-items.md` — účet u bankovních účtů):

1. `ds-upgrade`, Obnovit mapy.
2. Oblast Bankovní účty je v plánu k aktualizaci (účet v účetnictví).
3. Převést oblast → bankovní účet má účet v účetnictví podle mapy účtů,
   oblast vyrovnaná; `import-convert --dry-run` nemá co zapsat.
4. Detail položky mapy bankovních účtů ukazuje účet čitelně.

## Odchylky od zadání

- **Porušení pravidel odkazů vrací zápis jen té mapy** (U3): kontrola běží
  při obnově každé mapy vedle pravidel závislých řádků, mapy obnovené
  před ní zůstávají. Kontrola před prvním zápisem čehokoli by znamenala
  číst hodnoty všech map konektoru dvakrát.
- **Mapa oblasti, která se nepřevádí** (politika `skip`), dává důvod
  `notConverted`, ne `undecided` — nález jinak radí rozhodovat položky
  mapy, která se nepřevádí. Nad rámec tabulky U4.
- **Sloupec, který tabulka ve zdroji dat nemá, čtečka z hodnot vynechá
  vždy**, nejen s odkazem — plán i zápis tak vidí totéž a „založit“
  nespadne na SQL. Ověřeno nad definicí tabulky bez rozšíření modulu
  banky (zdroj dat bez `economy.bank` integrační prostředí nemá).
- **Odkazovanou mapu jmenují texty nálezu názvem její oblasti plánu** —
  název mapy konektoru potřebuje jazyk, který převod nemá.
- **`PlanShare` vyhodnocení odkazů nesdílí**: služba žije jedno čtení
  plánu oblasti, aby výsledek „ještě nevznikl“ nepřežil do zápisu
  navazující oblasti v témže běhu Převést vše.
- **Fixtura testovacího konektoru**: bankovní účet Y má ve zdroji měnu,
  IBAN a účet 221, účet Z účet 799 (nepoužitý), X zůstává bez nich —
  jediný účet, který konektor umí založit celý, je Y.
- **Nulové skupiny nevyřešených odkazů** se v souhrnu plánu oblasti
  nevypisují (jako Blokováno).

## Hotovo když

- [x] odkazy v hodnotách konektoru (oba tvary) a jejich pravidla při
  obnově map
- [x] `references` v plánu s pravidly; Bankovní účty odkazují na Účty
- [x] vyhodnocení odkazů při čtení plánu, hromadně
- [x] nevyřešený odkaz je nález (`Unresolved`, `ChildUnresolved`)
- [x] odkaz v detailu položky mapy čitelně
- [x] testy prochází, dokumentace, nápověda a hlavička tasku aktualizované
- [x] ověření na dev serveru (člověk)

## Výsledek ověření (2026-12-04)

Člověk na `54dw-o…` po privátním tasku konektoru (`ds-upgrade`, obnova
map, Převést), kontrola čtením a cílenými testy; agregovaně, bez názvů.

- **Testy:** unit testy odkazů, pravidel, vyhodnocení a plánu
  (`ValueReferenceTest`, `SourceReferenceRulesTest`, `ValueReferencesTest`,
  `AreaDiffTest`, `ConversionPlanTest` a další, 159 testů) a integrační
  `MapReferencesTest`, `MapRefreshTest`, `PersonsAreaTest`,
  `PlanStatusTest`, `StandardModeTest` procházejí.
- **Bankovní účty:** vlastní bankovní účet převedený dřív bez účtu
  v účetnictví ho po obnově map a Převést má — účet řady 221, na který
  vede rozhodnutí „zmapovat“ v mapě účtů. Oblast je zamčená a převedená,
  bez nálezů.
- **Odkazy položek** (`tasks/import-items.md`): účet všech převedených
  účetních položek odpovídá cíli „zmapovat“ jejich starého účtu v mapě
  účtů, jednotka odpovídá jednotce zdroje.
- **Plán převodu:** všech 13 oblastí zamčených, převedené bez nálezů;
  `import-convert --dry-run` nemá v žádné oblasti co zapsat.
