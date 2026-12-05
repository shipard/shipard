# Task: Převod — oblast záznamů a krok Doklady (#185 D111, D113–D119)

**Stav:** hotovo — 2026-12-05 (#185 D111, D113–D119); ověřeno na `54dw-o…` (kap. Výsledek ověření) — zamknutí oblasti Doklady (Hotovo) je na člověku; odchylky v kap. Výsledek implementace

**Issue:** #185 (D33, D70–D72, D102–D104, D109–D120; komentář „Příprava dokladů a doklady — rozhodnutí D109–D120“)

**Cíl:** Převod dostane **nový druh oblasti — oblast záznamů** — a první
krok, který ji používá: **Doklady**. Doklady nejsou mapa: o jednotlivém
dokladu nikdo nerozhoduje, rozhoduje se o tom, na co odkazuje. Konektor
dodá doklad jako **pokyn výměnného formátu s odkazy** (D102), převodník
odkazy vyhodnotí a doklad uloží `DocumentApplier`em v importním módu —
stejně jako `dataset-seed`. Výsledek každého dokladu se eviduje, převod
běží jako úloha na pozadí a jde ho nejdřív **zkontrolovat** bez zápisu.

Tento task je jádro (veřejné repo). Konektor starého Shipardu — převod
faktur vydaných, přijatých a účetních dokladů — je privátní
`shipard_old_import:tasks/connector-documents.md`; pustí se po krocích
1–3 tohoto tasku (rozhraní konektoru a převod).

## Před implementací přečti

- issue #185: D33, D70–D72, D102–D104, D109–D120
- `tasks/import-docs-prep.md`, `tasks/import-map-references.md` (odkazy,
  `ValueReferences`), `tasks/import-areas.md` (oblasti, Převést)
- `docs/import-converter.md` § 2 (konektor, odkazy), § 6a (plán, stav,
  Převést, Převést vše, Hotovo), § 7 (stránka Převod dat, Další krok,
  stavový řádek úlohy), § 8 (Začít znovu)
- `docs/raw-layer.md` kap. 13 (úlohy na pozadí, odpojený proces, zámek
  zdroje převodu)
- `docs/exchange-format.md` § 5 (Idempotence pokynu — `source.ref`,
  Reference na záznamy), § 8 (Reference a hledání), § 9 (`_resolve`,
  kódy nálezů), § 10 (Importní mód, Apply uvnitř cizí transakce,
  Idempotence a souběh), § 11 (`/preview`)
- `docs/accounting.md` § 1, § 7.2–7.4 (zaúčtování při uložení,
  `accounting_state`, chyby účtování)
- `modules/docs/core/tables/docs_core_number_series.md` (vzorec čísla),
  `docs_core_number_counters.md`
- `docs/table-definitions.md` § 9 (původ záznamu)
- kód:
  - `modules/core/exchange/src/Document/DocumentApplier.php` (`create()`,
    `apply()`, `preview()`, `existingBySource()`),
    `src/Command/DataSource/DatasetSeedCommand.php` (jak se applier staví
    v procesu), `modules/core/exchange/src/Dataset/Seed/DocumentSeeder.php`
  - `src/Core/Numbering/NumberPattern.php`, `modules/docs/core/src/DocDocument.php`
    (`resolvePattern`, `getFiscalYearLabel`), `FiscalYearLookup`
  - imports.core: `Areas/` (`ConversionPlan`, `ConversionPlanRules`,
    `PlanArea`, `AreaStatus`, `StepStatus`, `AreaConverter`,
    `ValueReferences`, `UnresolvedReference`, `AreaLockRules`),
    `Connector/` (`ImportConnector`, `ValueReference`,
    `SourceReferenceRules`, `ImportPeriod`), `Jobs/` (`Job`, `JobRun`,
    `JobSpawner`), `Command/ImportConvertCommand.php`,
    `ImportRestartCommand.php`, `Actions/ConvertAreaAction.php`,
    `ConvertAllAction.php`, `RestartAction.php`, `Ui/` (`ConversionPage`,
    `Page/StepCards`, `AreaTelling`, `JobTelling`, `Preview/`),
    `Status/ImportJobsStatusProvider.php`, `tables/imports_core_jobs.jsonc`
  - `tests/Fixtures/modules/test/importConnector/src/TestSystemConnector.php`

## Rozhodnutí k designu (potvrzená 2026-12-04, #185)

- **D113** — oblast záznamů `records`: bez mapy a bez rozhodování
  o jednotlivých záznamech; konektor dodá pokyn s odkazy, převodník odkazy
  vyhodnotí a záznam uloží aplikátorem formátu v importním módu, každý ve
  vlastní transakci; páruje se podle původu hlavičky. Krok Doklady po
  Přípravě dokladů a Položkách.
- **D114** — převáděné období podle účetního data; stavy jako runner 1:1
  (Hotovo → V pořádku, Stornováno → Storno, Nově rozpracováno → Koncept,
  V opravě → V pořádku; Smazané ne, Potvrzeno blokované — převod stavů je
  v konektoru). Doklady řady „nepřevádět“ a typů bez protějšku jsou ve
  skupině „Nepřevádí se“ s důvodem a počtem — nejsou nález.
- **D115** — povinný odkaz, který vyřešit nejde → záznam nevznikne, nález;
  odkaz na volitelnou oblast, která se nepřevádí → `null`.
- **D116** — Převést záznamy jen zakládá; otisk vyhodnoceného pokynu, jiný
  otisk = nález „změněný“, zmizelý záznam = nález; cesta je Začít znovu.
- **D117** — výsledek po záznamech v tabulce mimo `keepOnReset`.
- **D118** — převod jako úloha na pozadí s průběhem; Zkontrolovat = běh bez
  zápisu; konzole s filtry.
- **D119** — Hotovo jen, když jsou všechny záznamy převedené nebo
  „nepřevádí se“; nálezy drží oblast mimo hotovo, dokud nebude protokol.
- **D111** — pořadí čísla dokladu jen při shodě vzorce cílové řady, jinak
  číslo mimo vzorec.
- **D120** — autor `null`, bez příloh; pokladní a zálohové doklady
  a opravné doklady nejsou v prvním kole (řeší konektor — blokuje nebo
  hlásí „nepřevádí se“).

## Upřesnění pro implementaci

### U1 — Druh oblasti `records` v plánu

`PlanArea::KIND_RECORDS` (`records`). Oblast záznamů má:

| Klíč | Význam |
|------|--------|
| `table` | tabulka hlavičky záznamu s původem (`source_kind`, `source_ref`); `exchangeKey` nepotřebuje |
| `format` | formát pokynu — zatím jen `shpd.docs.document.v1` (registr aplikátorů v jádru převodu, ne v plánu) |
| `references` | oblasti, na které pokyn smí odkazovat (D104) |
| `skipWhenNotConverted` | podmnožina `references`: když odkaz do takové oblasti vede na položku „nepřevádět“ (nebo oblast „nepřevádí se“), záznam se **nepřevede a není to nález** — patří do skupiny „Nepřevádí se“ (D114: doklady řady, která se nepřevádí) |
| `preview` | `{"kind": "records"}` (U9) |
| `requiresModules` | jako u ostatních oblastí |

Oblast záznamů **nemá** `children`, `decisions`, `standard`, `ensure`,
`modeParameters`, `parameters`, `fromSource: false` ani `optional`.
Způsoby: nerozhodnuto a „ze zdroje“. Pravidla hlídá `ConversionPlanRules`
(test nad plánem i čtení plánu).

`config/conversionPlan.jsonc`:

- **Krok `documents`** — „Doklady“ / „Documents“, `order: 70`,
  `requires: ["docsPrep", "items"]`.
- **Oblast `documents`** — „Doklady“ / „Documents“, `kind: records`,
  `format: shpd.docs.document.v1`, `table: docs_core_heads`,
  `references: ["persons", "ownPerson", "items", "accounts",
  "numberSeries", "vatRegistrations", "bankAccounts", "costCenters"]`
  (`ownPerson` doplněno 2026-12-05: vlastní firma je partnerem
  otevíracích a uzávěrkových účetních dokladů a mapa osob ji nemá),
  `skipWhenNotConverted: ["numberSeries"]`, `preview: {kind: records}`,
  `requiresModules: ["docs.core"]`.

### U2 — Rozhraní konektoru `Connector\RecordSource`

Volitelné rozhraní vedle `ImportConnector` (vzor `AreaModeSource`).
Konektor bez něj oblast záznamů neplní: oblast zůstane „ze zdroje“
nepřevoditelná s nálezem `records.notSupported`.

| Metoda | Vrací |
|--------|-------|
| `recordDefinitions()` | `list<RecordDefinition>` — `area` (id oblasti plánu `records`), `format`. Nesmí záviset na snímku |
| `recordGroups(area, RawSnapshotReader, ImportPeriod)` | `list<RecordGroup>` — skupiny záznamů v období s počty: `id`, `names` (cs/en), `count`, `convertible`; nepřevoditelná skupina má `reason` (věta pro člověka). Levné — agregační dotazy, počítá se při čtení stavu (U8) |
| `recordKeys(area, RawSnapshotReader, ImportPeriod)` | `iterable<RecordKey>` — `key`, `group` všech převoditelných záznamů v období. Levné — jeden dotaz; podklad pro „zmizelé“ a průběh |
| `records(area, RawSnapshotReader, ImportPeriod, RecordFilter)` | `iterable<SourceRecord>` v pořadí převodu (u dokladů účetní datum, klíč) |

**`SourceRecord`**: `key` (1–60 znaků, stane se `source_ref`), `group`,
`label` (do 100 znaků — u dokladu číslo), `date`, `payload` (pokyn formátu
oblasti, nebo `null`), `blocked` (věta, proč záznam převést nejde, nebo
`null`; s `payload` se vylučuje).

**`RecordFilter`**: klíče, skupiny, datum od–do, limit — pro konzoli
a ladění (U7).

Pravidla (`Connector\RecordSourceRules`):

- `area` je oblast plánu druhu `records`, každá nejvýš jednou; `format`
  souhlasí s plánem,
- pokyn **nenese `source`** — `source.kind` a `source.ref` doplní převodník
  (`import.<druh zdroje>`, klíč záznamu),
- odkaz převodu je v pokynu kdekoli uzel **`{"map": …, "key": …}`**
  (objekt právě s těmito dvěma klíči, `ValueReference`); mapa odkazu patří
  oblasti z `references` (D104), totéž jako `SourceReferenceRules` u map.
  **Upřesnění 2026-12-04:** forma `"@klíč"` a `{"ref": "@klíč", …}` je
  nativní reference výměnného formátu (strana, položka, účet) — převodník
  ji nechává být a vyhodnotí ji aplikátor. Tabulku takového odkazu ve
  stromu pokynu nic neříká (u map ji dává sloupec cílové tabulky)
  a objekt s `ref` je zároveň tvar strany a položky formátu,
- porušení u jednoho záznamu je **chyba konektoru u záznamu** — výsledek
  `failed` s kódem `records.connectorError` a záznam v logu; běh pokračuje
  (u map obnova padá celá — u tisíců dokladů by jedna vada zastavila vše).

Konektor čte **po dávkách** (hlavičky, řádky, osoby po stovkách), ne dotaz
na záznam. Jádro iterátor spotřebovává průběžně, celý seznam pokynů
v paměti nedrží.

### U3 — Vyhodnocení pokynu

`Areas\Records\RecordResolver` z pokynu konektoru udělá pokyn pro
aplikátor:

1. **Odkazy** projde celý strom pokynu a každý odkaz `{map, key}` nahradí
   id záznamu cíle (`ValueReferences`, stejná pravidla a důvody jako
   u map, D102, D103). **Hromadně a s pamětí na běh**: odkazované mapy se
   načtou jednou (položky a řádky s původem), stejný odkaz se vyhodnocuje
   jednou — počet dotazů nezávisí na počtu záznamů. Nativní reference
   formátu (`"@klíč"`, `{"ref": …}` — upřesnění u U2) se nevyhodnocují:
   nenalezená skončí u aplikátoru jako `failed` s jeho kódem
   (`reference_not_found`), ne jako `unresolved`.
2. **Nepřevedená volitelná oblast** (D115): odkaz do oblasti, která je
   `optional` a má způsob „nepřevádí se“, nebo na položku „nepřevádět“
   v takové oblasti → `null`.
3. **`skipWhenNotConverted`** (U1): odkaz do takové oblasti na
   „nepřevádět“ → záznam se přeskočí jako „nepřevádí se“ (skupina
   výsledku „řada nepřevedená“ s názvem odkazované položky).
4. Ostatní nevyřešený odkaz → záznam nevznikne, výsledek `unresolved`
   s odkazem a důvodem slovy (`ConvertTelling::unresolvedReason()`).
5. **Původ:** `source.kind` = `import.<druh>`, `source.ref` = klíč.
6. **Pořadí čísla (D111):** u pokynu s `applyOptions.importNumber` se
   `sequenceNumber` ponechá, jen když vzorec cílové řady (vyřešené
   `numberSeries`) s kódem v čísle, popiskem fiskálního roku podle
   účetního data a tímto pořadím dá **přesně** `docNumber` — stejný výpočet
   jako `DocDocument::resolvePattern` (`NumberPattern`, `%D` typu). Jinak
   `sequenceNumber: null` a výsledek nese poznámku `numberOutsidePattern`
   (není nález).
7. **Otisk:** SHA-256 kanonického JSON (klíče seřazené) vyhodnoceného
   pokynu.

### U4 — Výsledky `imports_core_records`

Tabulka modulu `imports.core`, `adminOnly`, `systemManaged`, **mimo
`keepOnReset`** (D117). Zapisuje jen `Areas\Records\RecordStore`.

| Sloupec | Obsah |
|---------|-------|
| `source`, `area` | zdroj převodu, oblast plánu |
| `source_key`, `record_group`, `label`, `record_date` | klíč, skupina, popis (číslo dokladu), datum ze `SourceRecord` |
| `state` | `ready` (kontrola prošla, ještě nepřevedeno) / `converted` / `skipped` (nepřevádí se podle `skipWhenNotConverted` — není nález) / `failed` / `blocked` / `unresolved` / `changed` / `gone` |
| `target_id` | id záznamu v cíli (hlavička dokladu), u `converted`, `changed`, `gone` |
| `fingerprint` | otisk vyhodnoceného pokynu (U3) při převodu |
| `findings` | JSON — `[{code, path, message}]` z `_resolve.issues` aplikátoru, z blokace nebo nevyřešeného odkazu; nejvýš 20 |
| `notes` | JSON — poznámky, které nálezem nejsou (`numberOutsidePattern`, varování aplikátoru) |
| `checked_at`, `converted_at` | čas poslední kontroly a převodu |

Unikátní (`source`, `area`, `source_key`); index (`source`, `area`,
`state`). Stavy jsou enum `Areas\Records\RecordState` s texty v cfgItemu.
Viewer U9.

### U5 — Převod záznamů (`Areas\Records\RecordConverter`)

Jeden běh nad oblastí (Převést i Zkontrolovat, U6):

1. **Předpoklady** jako u Převést (`AreaConvertRules`): způsob „ze
   zdroje“, krok není zamčený, mapy aktuální, konektor má `RecordSource`,
   na zdroji neběží jiná úloha (tento běh drží zámek zdroje převodu).
2. **Zmizelé:** řádky tabulky oblasti s původem druhu zdroje, jejichž
   `source_ref` není v `recordKeys()` → výsledek `gone` (nález). Převod je
   nemaže.
3. **Záznam za záznamem** z `records()`:
   - `blocked` → výsledek `blocked`,
   - vyhodnocení (U3) → `skipped` / `unresolved`,
   - **existuje živý záznam s původem** (koš se nepočítá — doklad v koši
     nový pokyn neblokuje, `docs/exchange-format.md` § 5): otisk stejný →
     beze změny (`converted`), jiný → `changed` (nález, D116); záznam se
     nemění. Záznam bez uloženého otisku (výsledek chybí) se vezme jako
     `converted` a otisk se zapíše,
   - jinak **uložení** aplikátorem v importním módu — vlastní transakce
     aplikátoru, ne transakce oblasti. Úspěch → `converted` + id + otisk;
     odmítnutí → `failed` s nálezy z `_resolve.issues`; výjimka → `failed`
     s kódem `records.exception` a záznam v logu. Jeden doklad běh
     nezastaví.
   - **Chyba účtování** (doklad uložený s `accounting_state = 2`) je
     `converted` s nálezem `records.accountingError` (zprávy účtování
     v `findings`) — drží oblast mimo hotovo (D119); oprava je rozhodnutí
     v mapě a Začít znovu.
4. **Výsledek běhu:** počty po stavech a skupinách, prvních pět nálezů
   slovy (`ConvertTelling`), čas.

Aplikátor se staví jako v `DatasetSeedCommand` (`DocumentApplier::create()`
s dispatcherem — doklady ve stavu V pořádku se zaúčtují). Paměť: po dávce
uvolnit cache aplikátoru a ORM, pokud je drží; ověřit na tisících
záznamech testovacím konektorem.

### U6 — Zkontrolovat

Tentýž běh bez zápisu (D118): místo `apply()` `preview()` aplikátoru.
Výsledek u záznamů, které v cíli nejsou: `ready` (prošel), `failed`,
`blocked`, `unresolved`, `skipped`; převedených se kontrola nedotkne
(`converted` / `changed` počítá jen Převést). `checked_at` se zapíše vždy.
Kontrola nic nezakládá — ani instance daňových tvrzení, řady ani čítače
(ověřit testem; `preview()` je bez zápisu podle § 11).

### U7 — Úloha na pozadí, konzole, Převést vše, Začít znovu

- **Druh úlohy `records`** („Převod záznamů“) v `jobKinds`, režimy
  `convert` / `check`; fáze `records` v `jobPhases` („Převod dokladů“).
  **Průběh počtem záznamů** (hotovo / celkem z `recordKeys()`) — `Job`
  a `JobRun` dostanou obecný průběh vedle průběhu stahování; stavový řádek
  a stránka ho ukážou („Doklady 120 / 216“).
- **Spouští** `JobSpawner::spawnRecords()` →
  `shpd-ds import-convert <kód> --area=<id> --job=<id> [--dry-run]`.
  Úloha drží zámek zdroje převodu.
- **Konzole** `import-convert <kód> --area=<id>` (bez `--job`) běží v
  procesu s výpisem průběhu; `--dry-run` = Zkontrolovat; filtry `--group`,
  `--from`, `--to`, `--key` (opakovatelný), `--limit`. Bez `--area` dnešní
  chování (tabulkové oblasti) a oblasti záznamů jen vypíše, že se
  převádějí s `--area`. [cli.md](../docs/cli.md).
- **Převést** na oblasti záznamů (`ConvertAreaAction`) a **Zkontrolovat**
  (nová akce oblasti) úlohu založí a spustí; potvrzení ukáže počty
  skupin. Synchronně v požadavku se záznamy nepřevádějí nikdy.
- **Převést vše** (`ConvertAllAction`) převede tabulkové oblasti jako dnes;
  když je oblast záznamů převoditelná (její krok je otevřený), založí na
  konci úlohu převodu záznamů a výsledek to řekne.
- **Začít znovu** (fáze `convert` úlohy `restart`): po tabulkových
  oblastech převede oblasti záznamů **v témže procesu** s fází `records`
  a průběhem. Doklady se tak postaví z rozhodnutí jako ostatní oblasti.

### U8 — Stav oblasti a kroku

Stav oblasti záznamů se počítá **bez stavby pokynů**: z `recordGroups()`
(počty převoditelných), z výsledků (`imports_core_records`, agregace)
a z počtu živých řádků s původem v tabulce oblasti.

| Stav | Kdy |
|------|-----|
| `undecided` | způsob nerozhodnutý |
| `stale` | mapy neaktuální (jako u ostatních oblastí) |
| `toConvert` | jsou převoditelné záznamy bez výsledku `converted` / `skipped`, nebo nálezy |
| `ready` | všechny převoditelné záznamy jsou `converted` nebo `skipped` a žádný nález |
| `done` | `ready` a zamčeno |

Nálezy = `failed`, `blocked`, `unresolved`, `changed`, `gone`
a `records.accountingError` (D119). Hotovo se zamyká jen ve `ready`;
odemknutí podle `AreaLockRules` beze změny. Běžící úloha převodu záznamů
se v oblasti ukáže jako průběh. Výsledky z běhu před změnou rozhodnutí
v odkazovaných oblastech zůstávají, dokud nepoběží další Převést nebo
Zkontrolovat — detail oblasti ukazuje čas poslední kontroly a převodu.

### U9 — Stránka Převod dat, detail, viewer

- **Náhled `records`** (`PreviewKinds`, `Ui/Preview/RecordsPreview`):
  tabulka skupin — název, v období, převedeno, nálezy; pod ní skupiny
  „Nepřevádí se“ s důvodem a počtem. Věta plánu: „Převést založí N
  dokladů, M s nálezem“ z výsledků poslední kontroly, jinak „Zatím
  nezkontrolováno“.
- **Karta kroku a oblast** (D97, D98): hlavní akce oblasti podle stavu —
  Zkontrolovat (nezkontrolováno), Převést (k převodu), Hotovo (`ready`);
  v menu i druhá z akcí. Běžící úloha → průběh místo akce.
- **Detail oblasti:** nálezy seskupené podle kódu a skupiny (počet,
  příklad), odkaz do vieweru.
- **Viewer `imports.core.records`** („Doklady převodu“, sekce Import dat,
  Podrobnosti): filtry stav a skupina; sloupce číslo, datum, skupina, stav,
  první nález; detail s všemi nálezy a poznámkami. Řádek s `target_id`
  vede na doklad v cíli. **Surová vrstva prohlížeč nemá** — detail ukáže
  klíč ve zdroji; odkaz přibude s prohlížečem.
- Další krok stránky (§ 7) zná oblast záznamů: „Zkontrolovat doklady“,
  „Převést doklady“, „Vyřešit nálezy dokladů“ s odkazem do vieweru.

### U10 — Testovací konektor

`TestSystemConnector` implementuje `RecordSource` pro oblast `documents`:
fixtura `tests/Fixtures/raw/converter*.sql` dostane hlavičky a řádky
dokladů (faktura vydaná s DPH, účetní doklad, doklad řady „nepřevádět“,
blokovaný doklad, doklad s odkazem na nerozhodnutou osobu, doklad se
střediskem) a konektor z nich staví jednoduché pokyny s odkazy na své
mapy. Generátor tisíců záznamů pro test paměti a času (bez fixtury).

### U11 — Dokumentace, nápověda

- `docs/import-converter.md`: nový oddíl o oblasti záznamů (druh v plánu,
  `RecordSource`, vyhodnocení, výsledky, Převést / Zkontrolovat, stav,
  úloha), krok Doklady v § 6a, § 7 (náhled, viewer, Další krok), § 8
  (Začít znovu s doklady); README doplňku; `docs/cli.md`
  (`import-convert --area`); `docs/raw-layer.md` kap. 13 (druh úlohy).
- **Nápověda** `help/import-dat/kroky-a-oblasti.md`: krok Doklady — co se
  převádí, Zkontrolovat a Převést, skupina „Nepřevádí se“, nálezy (co
  znamenají a kde se řeší — rozhodnutí v odkazované oblasti, zdroj, Začít
  znovu), proč doklady nejdou opravit převodem. `python3 scripts/help-index.py`.

## Mimo rozsah

- bankovní výpisy (etapa 4) a párování saldokonta
- kontrola deníku přes převodní můstek (etapa 3)
- přílohy, autor dokladu, pokladny, zálohové a opravné doklady (D120)
- migrační protokol a přijetí odchylky (D119)
- rozdílový převod — oprava a mazání převedených záznamů (D116)
- prohlížeč surové vrstvy

## Kroky (commit strategie)

1. Tabulka výsledků, `RecordStore`, stavy (U4) + testy.
2. Druh oblasti `records`, krok a oblast Doklady v plánu, rozhraní
   `RecordSource` s pravidly, testovací konektor se záznamy (U1, U2, U10)
   + testy.
3. Vyhodnocení pokynu včetně D111 a převod záznamů, Zkontrolovat (U3, U5,
   U6) + integrační testy.
4. Úloha na pozadí, průběh, konzole, Převést vše a Začít znovu (U7)
   + testy.
5. Stav oblasti, stránka, náhled, detail, viewer, Další krok (U8, U9)
   + testy.
6. Dokumentace a nápověda (U11), `python3 scripts/tasks-index.py`, stav
   tasku.

## Testy

**Unit:** pravidla plánu pro `records` (povolené a zakázané klíče,
`skipWhenNotConverted` ⊂ `references`); `RecordSourceRules` (pokyn se
`source`, odkaz mimo `references`, klíč příliš dlouhý); `RecordResolver`
— odkazy v hloubce stromu, `null` u nepřevedené volitelné oblasti,
`skipWhenNotConverted`, nevyřešený odkaz, otisk stabilní na pořadí klíčů;
D111 — číslo podle vzorce (pořadí zůstane), jiný kód v čísle, jiný rok,
vzorec bez roku (pořadí `null`); stav oblasti z počtů a výsledků.

**Integrační** (zdroj dat `free` v režimu převodu, testovací konektor):

- Převést: doklady vzniknou s původem, číslem a pořadím ze zdroje,
  zaúčtované; druhý běh nic nezapíše (`converted` beze změny),
- doklad řady „nepřevádět“ = `skipped`, ne nález; doklad se střediskem při
  Střediscích „nepřevádí se“ vznikne bez střediska,
- nerozhodnutá osoba → `unresolved`, po rozhodnutí a Převést `converted`,
- odmítnutý pokyn (chybějící kód DPH) → `failed` s nálezem aplikátoru,
  ostatní doklady vzniknou,
- změna rozhodnutí v mapě po převodu → `changed`; zmizelý záznam → `gone`,
- Zkontrolovat nic nezapíše (doklady, řady, čítače, instance tvrzení),
- Začít znovu postaví doklady znovu; výsledky po resetu odpovídají,
- úloha: průběh, zámek zdroje (souběžné Načíst snímek odmítnuto),
- tisíce záznamů — paměť a čas v rozumných mezích (číslo do výsledku
  implementace).

## Ověření na dev serveru

Dělá člověk se zdrojem `54dw-o…` (`realCopy`), po privátním
`connector-documents.md`:

1. `ds-upgrade`, Obnovit mapy.
2. Krok Doklady je otevřený; oblast Doklady „ze zdroje“. Náhled: faktury
   vydané 25, přijaté 59, účetní doklady 42; „Nepřevádí se“ bankovní
   výpisy 49 (převede etapa 4) a příkazy k úhradě 44.
3. Zkontrolovat → očekávání 126 `ready`, žádný nález (jinak rozebrat).
4. Převést → 126 dokladů s původem, čísla a pořadí ze zdroje, stav
   V pořádku, zaúčtované bez chyby; Hotovo.
5. `import-convert <kód> --area=documents --dry-run` nemá co zapsat.

## Hotovo když

- [x] oblast záznamů v plánu, rozhraní `RecordSource`, výsledky po
  záznamech
- [x] Převést a Zkontrolovat jako úloha na pozadí s průběhem, konzole,
  Převést vše a Začít znovu s doklady
- [x] D111 — pořadí čísla podle shody vzorce
- [x] stav oblasti, stránka, náhled, viewer, Další krok
- [x] testy prochází, dokumentace, nápověda a hlavička tasku aktualizované
- [x] ověření na dev serveru (člověk)

## Výsledek implementace (2026-12-04)

Šest commitů podle kroků a jedna drobná oprava textu potvrzení. Unit sada a integrační testy
`tests/Integration/Imports/` (volný zdroj dat v režimu převodu, konektor
`testSystem`) procházejí.

**Čas a paměť** (integrační test s generovanými záznamy, 601 dokladů
s řádky, DPH a zaúčtováním): 8,1–10,4 s, tedy 13,5–17,2 ms na doklad;
paměť procesu po první dávce 48,4 MB, po poslední 48,5 MB (aplikátor se
po 200 záznamech staví znovu), špička 56,5 MB.

**Odchylky a upřesnění proti zadání:**

- **Odkazy v pokynu** — převodník vyhodnocuje jen `{map, key}`; `"@klíč"`
  a `{ref: "@klíč"}` jsou nativní reference formátu a řeší je aplikátor
  (U2 / U3, upřesnění výše). Nenalezená nativní reference je proto
  `failed` s kódem aplikátoru, ne `unresolved`.
- **D111** — číslo dokladu se bere z `applyOptions.importNumber.docNumber`
  (kořenové `docNumber` je číslo dokladu partnera). Výpočet čísla ze
  vzorce je vytažený do `docs.core` (`Numbering\DocNumberFormula`),
  `DocDocument` ho volá — chování číslování beze změny.
- **Živý doklad** se počítá jako v aplikátoru (cokoli mimo koš), aby se
  převod a idempotence pokynu nerozcházely.
- **Chyba účtování** nemá vlastní stav: je to `converted` s nálezem
  `records.accountingError`. Stav oblasti tak zůstává jedním agregačním
  dotazem.
- **Zúžený běh** (`--group`, `--from`, `--to`, `--key`, `--limit`) nehledá
  zmizelé záznamy a zapisuje jen výsledky vybraných; oblast je vyrovnaná
  až po úplném běhu Převést nad aktivním snímkem.
- **Stav oblasti s nálezem** je „K převedení“ (rada Vyřešit nálezy), ne
  zvláštní stav — Hotovo ji odmítne (D119).
- **Běh z konzole** nad oblastí záznamů je vždy úloha v evidenci (původ
  `cli`), i `--dry-run`; tím drží zámek zdroje a pravidlo jedné úlohy.
- **Viewer** Doklady převodu je v sekci Import dat vedle Položek map —
  skupina „Podrobnosti“ v navigaci není.
- **Fixtura** — doklady testovacího konektoru mají vlastní tabulky
  `rec_docs` / `rec_doc_rows`; tabulka `docs` dál krmí statistiky použití
  ostatních testů.
- Stránka Převod dat a viewer jsou ověřené integračními testy nad
  serverem (stránka je skládaná serverem, frontend se neměnil);
  v prohlížeči je neproklikal nikdo.

## Výsledek ověření (2026-12-05)

Člověk na `54dw-o…` po privátním `connector-documents.md` (`ds-upgrade`,
obnova map, Převést oblasti Doklady úlohou na pozadí); kontrola čtením
a cílenými testy, agregovaně, bez názvů.

- **Testy:** unit (`DocNumberFormulaTest`, `ConversionPlanTest`,
  `RecordReferencesTest`, `RecordResultTest`, `RecordsStateTest`,
  `RecordSourceRulesTest`, `AreaTellingRecordsTest`, `StepCardsTest`,
  `PreviewSentenceTest`, `DocDocumentNumberingTest`,
  `DocDocumentImportNumberTest`) a integrační (`RecordConverterTest`,
  `RecordStoreTest`, `RecordsJobTest`, `RecordsUiTest`) nad `vlm9-y…`
  procházejí; testy privátního konektoru (unit i integrační včetně
  převodu fixtury jádrem) také.
- **Úloha:** jeden běh převodu záznamů — 125 ze 125 převedeno za 2,5 s,
  bez nálezu. Výsledky: faktury vydané 25, přijaté 59, účetní doklady 41,
  všechny `converted`, žádný nález ani poznámka.
- **Doklady v cíli:** 125 s původem a příznakem převzetí, všechny
  V pořádku a zaúčtované bez chyby; 14 otevíracích a 5 uzávěrkových
  účetních dokladů v měsících otevření a uzavření. Jiné doklady zdroj dat
  nemá.
- **Proti zdroji (po dokladech):** číslo a účetní datum shodné u všech;
  u faktur celkem a základ shodné se zdrojem (celkem = `sumTotal +
  rounding`); u účetních dokladů celkem = polovina staré hlavičky (stará
  drží součet obou stran — konvence runneru).
- **Pořadí čísla (D111):** všech 125 dokladů má pořadí; čítače řad jsou
  srovnané na nejvyšší převzaté pořadí v každém roce.
- **Deník:** 380 řádků, žádný chybový, MD = D. Součet strany MD každého
  dokladu se rovná součtu MD jeho zápisů ve starém deníku — u všech 125.
  Srovnání po účtech přes převodní můstek je etapa 3.
- **Suchý běh** `import-convert <kód> --area=documents --dry-run` (pustil
  člověk, úloha v evidenci): 125 ze 125 zkontrolováno, všechny
  `converted`, nic k zápisu, 0,1 s.
- **Zbývá člověku:** Hotovo na oblasti Doklady.
