# Modul: Importy — surová vrstva a převodník (imports.core)

**Doplněk** (`"kind": "addon"`, #170) — import dat z cizích systémů (#185):

- **surová vrstva** (D2) — kompletní snímek databáze zdroje nahraný do
  samostatné databáze jen ke čtení, evidence snímků a kontrola úplnosti
  příloh,
- **automatický přenos** (D49–D56) — zdroj dat si snímek spárovaného
  zdroje stáhne sám jedním příkazem `raw-fetch`; přenos je vyměnitelný,
  první je klient brány `shpd-raw-export` (`sshGateway`),
- **načtení snímku z aplikace** (D57–D63) — správce ho spustí tlačítkem
  v detailu zdroje jako úlohu na pozadí: evidence úloh, průběh ve
  stavovém řádku, výsledek v detailu, mapy se po snímku obnoví samy,
- **převodník** (D23, D29–D35, D38) — konektory cizích systémů, mapy hodnot
  zdroje na záznamy zdroje dat, návrhy a jejich schvalování v sekci
  **Import dat**,
- **plán kroků, oblasti a Převést** (D66–D68, D72, D75) — převod jde po
  krocích s oblastmi; schválení položky mapy jen rozhoduje, do cíle
  zapisuje akce **Převést**, která ho opakovaně srovná s rozhodnutími,
  a rozhodnutí hotové oblasti zamyká **Hotovo** — převést ji jde dál,
- **závislé záznamy oblasti** (D67, etapa 3b) — oblast plánu deklaruje
  závislé tabulky, konektor k hodnotě dodá jejich řádky a Převést je
  zakládá a srovnává s nadřazeným záznamem (měsíce fiskálního roku);
  o převodu fiskálních roků rozhoduje **první převáděný rok**, ne člověk
  po položkách,
- **parametry zdroje dat ze zdroje** (D73, D74) — balík snímku nese
  vyjmenované konfigurační soubory zdroje (jen ty, které povoluje registr
  brány na zdrojovém serveru), konektor z nich navrhne
  začátek fiskálního roku, domácí měnu a agendu DPH (oblast plánu bez
  tabulky **Parametry zdroje dat**) a Převést je zapíše stejnou cestou
  jako Nastavení; akce **Převzít úvodní nastavení ze zdroje** převezme
  celý krok jedním voláním,
- **vlastní firma a registrace DPH** (D78–D81, etapa 3c-2) — vlastní
  Osoba s adresami jako závislými záznamy (krok Úvodní nastavení)
  a registrace DPH (od D112 v kroku Příprava dokladů); oblast páruje jen
  řádky s původem položek své mapy, takže víc oblastí smí sdílet jednu
  cílovou tabulku, a Převzít úvodní nastavení schválí i návrhy mapy
  vlastní firmy,
- **krok Osoby** (D92–D94) — partneři zdroje s adresami a bankovními účty
  týmž převodem osoby jako vlastní firma; „založit“ se navrhuje osobám
  použitým v převáděném období, ostatním „nepoužito“. Stejný klíč ve dvou
  mapách nad jednou tabulkou je chyba obnovy map,
- **krok Položky** (D105, D106) — jednotky a systémové druhy položek jako
  výchozí data Shipardu, typy položek zdroje jako mapa nad druhy
  a položky s druhem, jednotkou a účtem odkazem; „založit“ se navrhuje
  položkám použitým v převáděném období,
- **krok Příprava dokladů** (D109, D110, D112, D159, D160) — volitelné
  druhy dokladů zdroje; číselné řady ze zdroje
  (číslování zůstává, jak ho firma zná), nebo výchozí řady Shipardu, na
  které se řady zdroje zmapují, s výchozím druhem odkazem do mapy druhů;
  registrace DPH se správcem daně odkazem na položku mapy osob,
- **pravidla účtování jako závislé záznamy druhů** (D157) — druhy položek
  a druhy dokladů, které převod zakládá, dostanou pravidla „syntetika →
  analytika“ s cílem z mapy účtů; jen se zapnutým účetnictvím (závislá
  tabulka s moduly),
- **oblast Pokladny a záznam založený v archivu** (D141–D144) — pokladny
  v kroku Číselníky s účtem z mapy účtů; pokladnu, kterou zdroj vede
  v archivu, Převést založí a drží v archivu (příznak hodnoty konektoru
  `createArchived`); řady pokladního dokladu a prodejky vznikají
  s pokladnou; faktura hotově nese pokladnu odkazem do mapy pokladen,
- **krok Místa a oblast se stromem** (D121–D123) — seedové druhy míst
  jako výchozí data Shipardu a místa ze zdroje i se stromem: nadřazené
  místo je položka téže mapy a jeden Převést staví strom od kořene,
- **krok Doklady a oblast záznamů** (D111, D113–D119) — doklady se
  nepřevádějí po položkách mapy, ale **po záznamech**: konektor dodá
  pokyn výměnného formátu s odkazy na své mapy, převod odkazy vyhodnotí
  a doklad uloží aplikátor v importním módu, každý ve vlastní transakci.
  Běží jako **úloha na pozadí**, jde nejdřív **zkontrolovat bez zápisu**
  a výsledek se eviduje u každého záznamu; převedený doklad se nepřepisuje
  ani nemaže,
- **návrh způsobu oblasti** (D82) — konektor řekne, jestli se volitelná
  oblast ve zdroji používá; návrh ukládá obnova map a dialog Způsob ho
  nabídne jako výchozí hodnotu,
- **původ záznamu** (D70, D71) — záznam založený převodníkem nese
  `source_kind` = `import.<druh zdroje>` a `source_ref` = klíč ve zdroji;
  v detailu má štítek **Převzato převodem**,
- **rozsah převodu** (#225 D2–D8) — uživatel vybere, co chce převést
  (Osoby, Položky, Místa, Doklady a jejich doplňky), a plán z rolí oblastí
  odvodí, co se převádí jako podklad a co vůbec; v podkladu se rozhoduje
  jen o položkách, na které vybrané záznamy odkazují (`need`), starému
  účtu se navrhne jediný účet pod jeho syntetikou, položka se bez Dokladů
  převede i bez účtu a osoby a položky mají vlastní začátek „používané
  od“; rozsah nastavuje a mění průvodce **Co chci převést** na stránce
  Převod dat (dialog, který při každé změně řekne, co se převede, doplní
  a vynechá) a příkaz `import-scope`,
- **výběr v řádku** (#225 D9) — starý účet se zmapuje výběrem cíle přímo
  v seznamu Položky map (Rozhodnout účty) a účetním položkám převedeným
  bez účtu se účet doplní na kartě Doplnit účty položek stránky Převod
  dat nebo v seznamu Položky,
- **opravy po prokliku rozsahu** (#225 D12, D14, D15) — konflikt klíče má
  řešení (akce **Vyřešit konflikt**: převést pod jiným kódem, sloučit,
  nepřevádět) a oblast, které zbyly jen konflikty, vlastní stav
  **Konflikt**; po přidání Dokladů se rozhodují jen používané hodnoty
  podkladů a stránka řekne pravý důvod; hotová oblast jde odemknout
  i s navazujícími; účet doplněný ručně u položek se bere jako návrh pro
  starý účet,
- **rozhodování se záložkami** (#225 D10, D11, D13, D16–D18) — seznam
  Položky map dělí položky do záložek nad seznamem podle toho, co s nimi
  udělat (Konflikty, S návrhem, K výběru, Vybrané, Nepřevádí se, Ostatní)
  a pod záložkami říká větou, co s nimi; **Schválit návrhy (N)** schválí
  všechny návrhy najednou a v potvrzení řekne po druzích, co se stane;
  na víc starých hodnot mířících na týž cíl upozorní (Založit je zvlášť /
  Nechat sloučené); starému typu položek se navrhne jediný výchozí druh
  téhož typu; stránka Převod dat u převedené oblasti říká, **co Převést
  změní** (Převést změny (N), Ukázat rozdíly), hotovou oblast s novými
  hodnotami označí „Potřebuje dorozhodnout“ a konflikt kódu se řeší
  dialogem s volbami, které říkají, co udělají,
- **převodní můstek účtů** (D43) — report nad surovou vrstvou a mapami:
  obraty starých účtů seskupené podle nového účtu.

Zapíná ho správce serveru z konzole (nebo agent hostingu při zahájení
převodu) — doplněk má `"offer": "none"` (#216 D5, `docs/modules.md` §9 →
Pole `offer`), takže ho stránka Doplňky vypnutý nenabízí a zapnutý ukazuje
jako spravovaný správcem serveru, bez tlačítek:

```bash
shpd-ds ds-module enable imports.core
```

Vypnutí hlídá kontrola `Addon\ActiveSnapshotDisableCheck` (`disableChecks`,
`docs/modules.md` kap. 5): dokud existuje aktivní snímek, vypnutí je
**zablokované** (v konzoli přebije `--force`). Bez doplňku by surové
databáze a `raw/` zůstaly bez příkazů, které je umí smazat — nejdřív
`shpd-ds raw-drop <kód>`.

Design: issue #185. Zadání: `tasks/raw-layer-core.md` (surová vrstva),
`tasks/import-maps-core.md` (převodník), `tasks/import-overview.md` (přehled
převodu), `tasks/import-status-item.md` (stavový řádek),
`tasks/import-account-bridge.md` (převodní můstek účtů),
`tasks/raw-export-gateway.md` (brána pro automatický přenos snímku),
`tasks/raw-transport-core.md` (přenos, párování a `raw-fetch`),
`tasks/import-fetch-job.md` (načtení snímku z aplikace jako úloha na
pozadí), `tasks/import-lineage.md` (původ záznamu),
`tasks/import-areas.md` (plán kroků, oblasti a Převést),
`tasks/import-area-children.md` (závislé záznamy oblasti a fiskální roky
z prvního roku), `tasks/import-setup-params.md` (konfigurace zdroje
v balíku a oblast Parametry), `tasks/import-own-person-vat.md` (vlastní
firma, registrace DPH a návrh způsobu oblasti),
`tasks/import-standard-mode.md` (výchozí data Shipardu, krok Účetní
rozvrh, saldokonta a Reset oblasti), `tasks/import-persons.md` (krok
Osoby, kolize klíčů mezi mapami, párování přes tabulku položek),
`tasks/import-items.md` (krok Položky — jednotky, druhy položek
a položky), `tasks/import-docs-prep.md` (krok Příprava dokladů — číselné
řady a registrace DPH se správcem daně), `tasks/import-records.md` (oblast
záznamů a krok Doklady), `tasks/import-places.md` (krok Místa a oblast se
stromem), `tasks/import-accounting-rules.md` (oblast Druhy dokladů
a pravidla účtování jako závislé záznamy druhů),
`tasks/import-scope-fixes.md` (opravy po prokliku rozsahu — řešení
konfliktu klíče, potřeba s doklady, odemčení s navazujícími).
Specifikace:
[docs/raw-layer.md](../../../docs/raw-layer.md) a
[docs/import-converter.md](../../../docs/import-converter.md). Postup jednoho
snímku pro člověka: [scripts/raw-pack/README.md](../../../scripts/raw-pack/README.md).

Převod počátečních stavů, bankovních výpisů, pokladních, zálohových
a opravných dokladů a příloh sem zatím nepatří — jsou to další etapy
#185. Specifika konkrétního zdroje (profil
baliče, popis struktury, **konektor** starého Shipardu) žijí v privátním
modulu (D26) a napojují se bodem rozšíření `importConnectors`. Další druh
přenosu přidá modul bodem rozšíření `importTransports`, vlastní krok plánu
převodu polem `importPlanSteps` a formát oblasti záznamů polem
`importRecordFormats` (D125, D126 — `docs/import-converter.md` § 6a, § 6b).

## Závislosti

- `core.system`
- `core.exchange` — `ReferenceResolver`: cíl položky mapy je reference
  přirozeným klíčem
- `economy.codebooks` — fiskální měsíce: převodní můstek účtů z nich bere
  první a poslední den zvoleného období
- `base.places` — původ v detailu místa (#185 D122): rozšíření detailu
  smí mířit jen na tabulku modulu, na kterém doplněk závisí; z modulu
  bere i `PlaceKindsProvisioner` (plnič `placeKinds`)

Jádro o doplňku neví (`ModuleKindRules`). Surové databáze zná jen podle
vzoru názvu `<db zdroje dat>__raw_<n>` (`Core\Database\RawDatabaseNames`) —
tak je najde `ds-delete` i `ds-list`, i když evidence už neexistuje.

## Tabulky

| Tabulka | Popis |
|---------|-------|
| `imports_core_sources` | Zdroj převodu — kód `<kind>-<id>`, stav `open` / `locked`, první převáděný rok, rozsah převodu `scope` a začátek používaného období `usage_from` (#225 D6), oblasti přidané změnou rozsahu `scope_added` (D14 — jen pro hlášku stránky) |
| `imports_core_snapshots` | Snímek — surová databáze, stav, změřené počty řádků, vymazaná tajemství a podezřelé sloupce, stav příloh |
| `imports_core_maps` | Mapa zdroje — cílová tabulka, politika, výchozí cíl, období statistiky |
| `imports_core_map_entries` | Položka mapy — hodnota zdroje, statistika, akce, cíl `@klíč`, stav, kdo navrhl, potřeba `need` (odvozená — #225 D4), klíč od člověka `create_key` (řešení konfliktu, D12) |
| `imports_core_jobs` | Úloha převodu na pozadí — druh, zdroj, režim, stav, kdo a odkud, fáze, průběh, výsledek |
| `imports_core_areas` | Oblast plánu převodu — způsob plnění, zámek Hotovo, kdy byla převedená (#185 D67), způsob navržený zdrojem (D82) a nálezy posledního Převést |
| `imports_core_records` | Výsledek převodu jednoho záznamu oblasti záznamů (dokladu) — klíč ve zdroji, skupina, popis, datum, stav, záznam v cíli, otisk pokynu, nálezy a poznámky, čas kontroly a převodu (#185 D117) |

Všechny jsou `adminOnly` a `systemManaged`. Kromě `imports_core_records`
jsou v `keepOnReset`: evidence
přežívá `ds-reset` stejně jako surové databáze a adresář `raw/`, mapy
a položky nesou rozhodnutí člověka (D23, D29). **Výsledky po záznamech
reset nepřežijí** — doklady po přestavbě vznikají znovu a výsledky
s nimi. Zdroje a snímky zapisuje jen
`Raw\RawRegistry`, mapy a položky `Maps\MapStore`, oblasti
`Areas\AreaStore`, výsledky záznamů `Areas\Records\RecordStore`; z formuláře se mění jen
první převáděný rok zdroje, politika a výchozí cíl mapy a akce s cílem
položky (dokumenty `Maps\SourceDocument`, `MapDocument`, `MapEntryDocument`).
Řádky oblastí zakládá provisioner `Areas\AreasProvisioner` s každým
`ds-upgrade`.

**Zdroj dat má nejvýš jeden otevřený zdroj převodu** (#185 D75) — plán
kroků a evidence oblastí jsou jedny na zdroj dat. Druhý otevřený zdroj
odmítne `RawRegistry::createSource()` (`Raw\SourceLimitReached`).

**Tabulky nastavení při přestavbě.** Záznam, který založila akce
**Převést**, nese původ (`source_kind`, `source_ref`) a patří převodníku;
záznam bez původu patří lidem. Přestavět z rozhodnutí cílové tabulky
smaže a svou poslední fází je podle rozhodnutí map postaví znovu —
i v oblastech označených Hotovo. **Začít od začátku** (#196 D146–D150)
zahodí i rozhodnutí — mapy s položkami a návrhy, způsoby a Hotovo oblastí,
první převáděný rok, rozsah převodu s používaným obdobím a parametry
Nastavení z plánu (jediné místo `Areas\ConversionDiscard`) — a po resetu začíná převod Úvodním
nastavením; snímky, párování a historie úloh zůstávají.

## Příkazy

Všechny v `shpd-ds`, jen se zapnutým doplňkem. Popis v
[docs/cli.md](../../../docs/cli.md).

| Příkaz | Popis |
|--------|-------|
| `raw-load <balík> [--dry-run]` | Načte snímek do samostatné databáze jen ke čtení, vymaže sloupce s tajemstvím a přepne ho jako aktivní |
| `raw-list [--json]` | Zdroje převodu, aktivní snímky, stav vymazání tajemství, stav příloh, neúspěšné pokusy |
| `raw-att-check <kód> [--json] [--show=<N>]` | Úplnost příloh aktivního snímku proti seznamu (exit 0 / 1 / 2) |
| `raw-lock <kód>` | Zamkne zdroj — další snímek nepřijme |
| `raw-drop <kód> [--yes] [--force]` | Smaže surové databáze zdroje i `raw/<kód>/`; evidence zůstává |
| `raw-source list\|set\|unset` | Párování zdroje převodu se vzdáleným zdrojem v `main.json` — jen po kontrole proti nabídce konektoru |
| `raw-fetch <kód> [--att] [--dry-run] [--no-maps-refresh] [--job=<id>]` | Stáhne a načte snímek spárovaného zdroje, stáhne a zkontroluje přílohy a obnoví mapy; běh zapisuje do evidence úloh (exit 0 / 1) |
| `raw-ssh-key` | Veřejný SSH klíč serveru; když chybí, vyrobí ho — nikdy nepřepíše |
| `raw-remote-check <alias>` | `hello` na bráně zdrojového serveru: verze, jméno klienta, povolené zdroje a jejich povolené konfigurační soubory |
| `import-maps-refresh <kód> [--map=<id>] [--json]` | Obnoví mapy zdroje z aktivního snímku a konektoru — položky, statistika, návrhy |
| `import-convert <kód> [--area=<id>] [--dry-run] [--json]` | **Převést** — srovná cílové tabulky oblastí s rozhodnutími map (založit, aktualizovat, archivovat, obnovit); `--dry-run` jen plán (exit 0 / 1) |
| `import-convert <kód> --area=documents [--dry-run] [--job=<id>] [--group] [--from] [--to] [--key] [--limit]` | **Převést doklady** jako úloha v evidenci — pokyn po pokynu, každý ve vlastní transakci; `--dry-run` = **Zkontrolovat** bez zápisu do cíle, filtry zúží běh (exit 1 i při jediném záznamu s nálezem) |
| `import-scope <kód> [--choices=…] [--accounts=…] [--item-kinds=…] [--number-series=…] [--documents-from=…] [--usage-from=…] [--dry-run] [--json]` | **Rozsah převodu** — bez voleb vypíše rozsah, důvody a způsoby oblastí; s volbami ho nastaví nebo změní: uloží rozsah a období, nastaví způsoby oblastí a obnoví mapy (#225 D8) |
| `import-rebuild <kód> [--job=<id>] [--yes] [--no-convert]` | **Přestavět z rozhodnutí** — jen v režimu převodu: reset zdroje dat, `ds-upgrade`, obnova map, převod oblastí z rozhodnutí a převod dokladů jako úloha v evidenci; `--no-convert` převod vynechá (exit 0 / 1) |
| `import-start-over <kód> [--job=<id>] [--yes]` | **Začít od začátku** — jen v režimu převodu: zahození rozhodnutí převodu (mapy, způsoby a Hotovo oblastí, první rok, parametry plánu), reset zdroje dat a `ds-upgrade` jako úloha v evidenci; snímky, párování a úlohy zůstávají (exit 0 / 1) |

`raw-load`, `raw-drop` a `raw-fetch` (bez `--att` a `--dry-run`) potřebují
admin přístup k databázi (`server.json`) — jsou to první příkazy `shpd-ds`
s admin spojením. Admin SQL nepíše
doplněk sám; jde jen přes `Core\Database\DatabaseManager`.

## Třídy

| Třída | Role |
|-------|------|
| `Raw\SourceCode` | Jediné místo tvaru kódu zdroje `<kind>-<id>` |
| `Raw\Package\PackageManifest`, `AttachmentList`, `PackageValidator` | Balík `shpd.raw.package.v1`; `PackageValidator` je jediná validace pro `raw-load` i `--dry-run` |
| `Raw\RawRegistry` | Jediný zápis evidence, podmíněné přechody stavů |
| `Raw\SnapshotState`, `AttState`, `SourceState` | Stavy a povolené přechody snímku |
| `Raw\RawPaths` | Adresáře `raw/<kód>/{att,lists,config}`, vlastník zdroje dat, bezpečná cesta přílohy a konfiguračního souboru |
| `Raw\Package\ConfigFile` | Konfigurační soubor zdroje v manifestu balíku (`configFiles`, D74) — jediné čtení seznamu; chybějící položka nese důvod `reason` (`absent` = na zdroji není, `notProvided` = zdroj neposkytuje), třídí ho jen `missingByReason()` |
| `Raw\RawSourceLock` | Neblokující `flock` zdroje převodu, znovu vstupitelný v rámci procesu (`raw-fetch` ho drží přes načtení) |
| `Raw\Load\LoadPreflight` | Třída dat a stav zdroje — sdílí `raw-load` i `--dry-run` |
| `Raw\Load\RawLoader` | Kroky načtení: databáze, dočasný účet, vymazání tajemství, kontrola, práva, přepnutí, úklid po chybě |
| `Raw\Load\ColumnRedactor` | Vymazání sloupců s tajemstvím z manifestu před přidělením čtení, s kontrolou (#185 D39) |
| `Raw\SecretLikeColumns` | Jediné místo pravidla „sloupec podle názvu vypadá jako tajemství“ v PHP; stejné pravidlo má balič |
| `Raw\Load\DumpImporter` | Dump proudem do klienta `mariadb` / `mysql` (option file 0600, `--binary-mode`) |
| `Raw\AttachmentCheck` | Seznam snímku × soubory v `raw/<kód>/att/` |
| `Raw\RawDropper` | Smazání surové vrstvy zdroje |
| `Raw\RawSnapshotReader` | **Čtení pro převody**: spojení jen pro `SELECT`, cesty příloh, stav příloh, konfigurační soubory snímku (`configFile()` / `configJson()`) |
| `Addon\ActiveSnapshotDisableCheck` | Kontrola před vypnutím doplňku |
| `Connector\ImportConnector` | **Rozhraní konektoru**: fiskální roky, definice map, hodnoty map se statistikou |
| `Connector\ImportConnectors` | Registr konektorů z cfgItem `core.imports.connectors` (druh zdroje → konektor) |
| `Connector\MapDefinition`, `SourceValue`, `SourceStats`, `SourceFiscalYear`, `ImportPeriod` | Datové třídy rozhraní |
| `Connector\MapDefinitionRules` | Pravidla definic map — cílová tabulka s `exchangeKey` a původem záznamu, unikátní id, oblast mapy je v plánu a má stejnou tabulku (mapa pro oblast mimo plán zdroje dat pravidla oblasti ani chybějící tabulkou neporušuje, D125), nejvýš jedna mapa na oblast, mapa oblasti bez výchozí politiky `skip`, mapa účtů konektoru s obraty je jednou z jeho map |
| `Connector\AccountTurnoverSource`, `AccountTurnover` | **Volitelné rozhraní konektoru**: mapa účtů a obraty účtů zdroje v intervalu dat — podklad převodního můstku |
| `Connector\SettingsSource`, `SettingProposal`, `SettingsSourceRules` | **Volitelné rozhraní konektoru**: návrhy parametrů zdroje dat (vrstva C) z aktivního snímku a pro období dokladů (`ImportPeriod::ofRecords()`) pro oblasti `settings` plánu a jejich pravidla (D73) |
| `Connector\AreaModeSource`, `AreaModeProposal`, `AreaModeSourceRules` | **Volitelné rozhraní konektoru**: návrh způsobu volitelné oblasti („ze zdroje“ / „nepřevádí se“) s důvodem; počítá ho celá obnova map a ukládá do evidence oblastí (D82) |
| `Reports\AccountBridgeBuilder`, `BridgeContext` | Report **Převodní můstek účtů**: otevřené zdroje, obraty z konektoru, položky mapy a názvy cílů po jednom dotazu; zdroj, který nejde spočítat, přeskočí se zprávou |
| `Bridge\BridgeComposer`, `BridgeSection`, `BridgeTexts` | Čisté složení můstku: seskupení podle nového účtu, skupiny „Nepřevádí se“ a „Nezmapováno“, kontroly, zobrazení `issues` |
| `Transport\ImportTransport` | **Rozhraní přenosu**: kontrola nabídky a nastavení, kontrola spojení, balík, úklid na zdroji, přílohy |
| `Transport\ImportTransports` | Registr přenosů z cfgItem `core.imports.transports` (druh přenosu → instance) |
| `Connector\TransportOffering`, `TransportOffer` | **Volitelné rozhraní konektoru**: přenosy, které zdroj podporuje, a jejich parametry |
| `Transport\ImportSourceSettings`, `ImportSourcePairing` | Jediný výklad sekce `importSources` v `main.json` a čisté transformace pro její zápis |
| `Transport\PairingResolver`, `ResolvedPairing` | Jediné místo, kde se párování ověřuje proti konektoru a registru přenosů — sdílí ho `raw-source`, `raw-fetch`, stránka Převod dat i detail zdroje |
| `Transport\RawFetcher`, `FetchResult` | Orchestrátor `raw-fetch`: párování → zámek → kontrola → balík → načtení → přílohy → kontrola příloh → obnova map |
| `Transport\FetchProgress`, `CallbackFetchProgress` | Průběh přenosu: řádky, fáze a stažené bajty — konzole vypisuje, úloha zapisuje do evidence |
| `Transport\FetchWorkspace` | Privátní `tmp/raw-fetch/<kód>/` staženého balíku — zbytky po zabitém běhu pryč, po běhu nic nezůstane |
| `Transport\FetchContext`, `TransportCheck`, `FetchedPackage`, `TransportFailed` | Datové třídy a chyba rozhraní přenosu |
| `Transport\Ssh\SshGatewayTransport` | Přenos `sshGateway` — klient brány `shpd-raw-export` |
| `Transport\Ssh\SshIdentity`, `SshCommand` | SSH identita serveru `/etc/shipard/ssh/` a jediné sestavení argv `ssh` (volby přebíjejí `config`, alias za `--`) |
| `Transport\Ssh\GatewayClient`, `GatewayHello` | Operace brány (`hello`, `pack`, `clean`) a argv `rsync` pro balík a přílohy; `hello` nese u zdroje `configFiles` — soubory, které zdroj smí poskytnout (`check()` z nich řekne, které soubory profilu zdroj neposkytne) |
| `Transport\Ssh\RelayedProcess` | Podproces s argv: stdin ze souboru, stdout zachycený (a po úsecích do callbacku), stderr po řádcích jako průběh |
| `Transport\Ssh\RsyncProgress` | Parser řádku `rsync --info=progress2` — přenesené bajty |
| `Jobs\JobLog`, `Job`, `JobConflict` | **Evidence úloh převodu** — jediný zápis `imports_core_jobs`; odvozený stav *Přerušeno*, nejvýš jedna běžící úloha na zdroj |
| `Jobs\JobRun`, `JobRunRefused` | Jeden běh úlohy (`raw-fetch`, `import-rebuild`, `import-start-over`, `import-convert --area`) v evidenci: převzetí nebo založení řádku, zámek zdroje od převzetí po výsledek |
| `Jobs\JobSpawner` | Odpojený `shpd-ds raw-fetch <kód> --job=<id>`, `import-rebuild <kód> --job=<id>`, `import-start-over <kód> --job=<id>` nebo `import-convert --area` z requestu, výpis do `imports-jobs.log` |
| `Jobs\JobsProvisioner` | Při `ds-upgrade` přejmenuje úlohy starého druhu `restart` na `rebuild` (`JobLog::renameKind()`, #196 D146) |
| `Command\ConversionResetCommand`, `Actions\ConversionResetActionBase` | Společný základ nevratných akcí převodu (#196 D146): kontroly, potvrzení, úloha v evidenci, fáze `reset` + `upgrade` pod zámkem upgradu; kdy se akce nabízí a spuštění úlohy |
| `Command\ImportRebuildCommand`, `Actions\RebuildAction` | **Přestavět z rozhodnutí** (#185 D72, #196 D146; do té doby „Začít znovu“): úloha `rebuild` — reset (`Core\DataSource\DataSourceReset`), `ds-upgrade`, obnova map, Převést vše (fáze `convert`) a převod záznamů; akce jen v režimu převodu, dialog nejdřív říká, co zůstane |
| `Command\ImportStartOverCommand`, `Actions\StartOverAction` | **Začít od začátku** (#196 D146–D150): úloha `startOver` — zahození rozhodnutí (`Areas\ConversionDiscard`, fáze `discard`), reset, `ds-upgrade`; dialog s počty toho, co se zahodí |
| `Maps\MapStore` | Jediný zápis map a položek mimo formulář; `targetMissingIds()` — položky mapy bez cíle (#195) |
| `Maps\MapRefresher` | Obnova map: položky, statistika v období, návrhy, závislé záznamy a blokace z konektoru; rozhodnutí nepřepisuje — kromě map, o jejichž položkách rozhoduje první převáděný rok; schválené „stejný kód“ bez cíle vrací k rozhodnutí (#195 D153, volba `revertStaleSameCode` — přestavba ve fázi `maps` nevrací) |
| `Maps\MapKeyCollisions`, `MapKeyCollision` | Společné klíče map nad jednou cílovou tabulkou (D93): čistý výpočet a výjimka obnovy, která kolize řekne jazykem správce |
| `Maps\FirstYearDecisions` | Rozhodnutí položek oblasti s `decisions: "firstYear"`: rok od začátku převáděného období se založí, dřívější a neznámý se nepřevádí (čistá funkce) |
| `Maps\ProposalRules` | Co je rozhodnutí a jaký návrh dostane položka bez něj; `isStaleSameCode()` — schválené „stejný kód“, jehož cíl zmizel (#195 D153) |
| `Maps\TargetTables` | Cílové tabulky nad `ReferenceResolver`: existence kandidáta, kontrola cíle, popisky, názvy a nabídka; **jediné pravidlo „cíl neexistuje“ v SQL** `targetMissingCondition()` — totéž co `refProblem()` (koš ne, archiv ano, dva řádky = neexistuje; #195 D151, D154), čte ho plán oblasti, obnova map i filtr vieweru |
| `Maps\EntryDecisions` | Schválit / nepřevádět / zrušit rozhodnutí — schválení „založit“ nic nezakládá (D68); položky mapy jen ke čtení (zamčená oblast, rozhodnutí odvozená plánem) odmítne |
| `Maps\MapEntryLockProvider` | Zámek formuláře položek mapy, jejíž oblast je Hotovo nebo o jejíchž položkách rozhoduje plán (`documentLockProviders`); důvod dává `MapStore::readOnlyReason()` |
| `Areas\ConversionPlan`, `PlanStep`, `PlanArea`, `PlanChild`, `ConversionPlanRules` | **Plán převodu** — jediné čtení cfgItemu `imports.core.conversionPlan`, kroky s oblastmi, závislé tabulky oblasti (`children`), oblasti, na které oblast odkazuje (`references`, D104), kdo rozhoduje o položkách (`decisions`) a jejich pravidla |
| `Connector\SourceChildrenRules` | Kontrakt závislých záznamů hodnoty (`SourceValue::$createChildren`) proti plánu a definicím tabulek |
| `Connector\PlanScope` | **Co z konektoru patří do plánu zdroje dat**: mapy, návrhy způsobu a záznamy oblastí mimo plán (vypnutý modul) přeskočí bez chyby (D125); závislé řádky tabulky, kterou plán zdroje dat kvůli modulu vypustil (`PlanArea::$hiddenChildren`), obnova map zahodí (D157) |
| `Connector\SourceArchiveRules` | **Založit v archivu** (D142, `SourceValue::$createArchived`): hodnota s příznakem smí být jen v mapě nad tabulkou se stavem archivu — Převést záznam založí V pořádku, přesune do archivu a drží ho tam |
| `Connector\ValueReference`, `SourceReferenceRules` | **Odkaz v hodnotě konektoru** (D102): tvar `{"ref": "@…"}` / `{"map", "key"}` místo skaláru v `createValues` a závislých řádcích; pravidla proti plánu (`references` oblasti) a definicím tabulek hlídá obnova map (D104) |
| `Areas\ValueReferences`, `UnresolvedReference` | **Vyhodnocení odkazů** při čtení plánu převodu oblasti: id záznamu cíle podle rozhodnutí odkazované mapy nebo přirozeného klíče, hromadně (dva dotazy na odkazovanou mapu); co vyřešit nejde, je nález s důvodem (D103). Id se neukládá. Jediné místo pravidla „odkaz do volitelné oblasti, která se nepřevádí, je prázdná hodnota“ (`emptiesValue()`, D159) — pro oblasti s tabulkou i záznamy |
| `Areas\AreaStore`, `AreasProvisioner` | Jediný zápis `imports_core_areas` — způsob, zámek, návrhy způsobu od zdroje (`setModeProposals()`) a nálezy posledního Převést (`setConvertFindings()`); řádky oblastí podle plánu při `ds-upgrade` |
| `Areas\AreaMode`, `AreaModes`, `AreaModeRules` | Způsob plnění oblasti (ze zdroje / ručně / výchozí Shipardu / nepřevádí se); `skip` drží politiku mapy a obnoví ji; vstup do způsobu „ručně“ vrací všechna schválená „založit“ (D86), vstup do „výchozí Shipardu“ jen ta s klíčem výchozích dat (D91) |
| `Areas\Standard\StandardFill`, `StandardFills`, `AccountChartFill`, `SystemAccountsFill`, `BalancesFill`, `VatGroupsFill`, `StandardContext`, `StandardMissing` | **Plniče výchozích dat Shipardu** (D84) — registr `id` → plnič nad provisionery modulů (`missing()` z jejich `plan()`, `fill()` z `provision()`); řádky bez původu, existující nemění. Jazyk výchozích dat a zemi zdroje dat nese `StandardContext` — jazyk z `ProvisioningLanguage` jako `ds-upgrade` (#223 U35) |
| `Areas\Standard\StandardPlan`, `StandardReader` | Co oblasti chybí mimo mapu: výchozí řádky plničů ve způsobu oblasti a parametry `modeParameters` proti nastavení; `keysOf()` = klíče výchozích dat vlastního plniče oblasti |
| `Areas\Standard\StandardKeys` | Volitelné rozhraní plniče (D91): všechny klíče, které výchozí data mají — má ho `AccountChartFill` |
| `Maps\PendingEntries` | **Která položka čeká na rozhodnutí** — jedno pravidlo jako predikát i podmínka SQL (stav oblasti, podklad záložek Položek map) |
| `Maps\EntryTabs` | **Záložky seznamu Položky map** (#225 D10) — do které záložky položka patří: predikát nad řádkem, podmínka dotazu a počty všech záložek jedním dotazem; konflikty přicházejí zvenku jako seznam id z plánu převodu mapy |
| `Areas\EntryColumns` | Názvy sloupců seznamu Položky map z plánu (`entryColumns` — „Starý účet“, „Účet v Shipardu“) |
| `Actions\ApproveProposedAction`, `ApprovesEntries` | **Schválit návrhy (N)** (#225 D11) — jedna třída pod třemi id (oblast `approveProposed`, mapa `approveMapProposed`, zdroj `approveAllProposed`): schválí přesně záložku „S návrhem“, potvrzení říká po druzích návrhu, co se stane; schvalovací smyčku sdílí s akcemi podle druhu |
| `Maps\MergedTargets`, `Actions\SplitMergedAction`, `KeepMergedAction` | **Sloučené cíle** (`warnMerge` v plánu, #225 D13) — skupiny položek mířících na týž cíl, upozornění nad seznamem a akce pro celou skupinu: Založit je zvlášť (`EntryDecisions::create()`), Nechat sloučené (`merge_ok` mapy) |
| `Maps\ColumnProposals` | Návrh „zmapovat“ na **jediný záznam se stejnou hodnotou sloupce** (`proposeByColumn` v plánu, #225 D18 — starému typu položek výchozí druh téhož typu; navrhovatel `sameType`) |
| `Ui\Page\AreaChanges` | **Co Převést změní** (#225 D16) — věta o změnách převedené oblasti a počet do tlačítka Převést změny (N); jmenuje sloupce, nikdy hodnoty. Čte ji řádek oblasti, tlačítko i potvrzení akce Převést |
| `Areas\ConversionDiscard`, `DiscardPlan`, `DiscardResult` | **Zahození rozhodnutí převodu** (#196 D148, D149) — jediné místo, které ví, co rozhodnutí jsou: `plan()` jen čte počty, `execute()` v jedné transakci smaže mapy zdroje s položkami, vrátí oblasti na nerozhodnuto, zruší první rok a smaže parametry Nastavení z plánu; data zdroje dat nemaže |
| `Areas\AreaReset`, `AreaResetRules`, `Actions\ResetAreaAction` | **Reset oblasti** (D88) — oblast a zamčené oblasti navazujících kroků zpět na „nerozhodnuto“ a odemčené, v jedné transakci; rozhodnutí map a data nemění |
| `Areas\AreaDiff`, `AreaDiffReader`, `AreaDiffGroup`, `AreaDiffItem` | **Plán převodu oblasti** — čistý výpočet skupin (k rozhodnutí, založit, aktualizovat, archivovat, obnovit, konflikt, blokováno, nevyřešený odkaz, cíl neexistuje — #195 D151 — a závislé řádky: založit, aktualizovat, chybí ve zdroji, nevyřešený odkaz) nad položkami mapy a řádky cíle spárovanými podle původu; čtečka hodnoty ořízne na sloupce tabulky a odkazy nahradí id |
| `Areas\PendingReference`, `TreeOrder` | **Oblast se stromem** (D123, `treeColumn` v plánu): čekající odkaz na nadřazenou položku téže mapy, která se zakládá v tomtéž běhu, a pořadí zápisu — nadřazené před podřízenými, sourozenci v přirozeném pořadí klíče, archivace od listů |
| `Areas\PlanStatus`, `AreaStatus`, `StepStatus`, `AreaState`, `StepState`, `AreaFocus` | Dopočítaný stav oblastí a kroků jednoho zdroje; oblast, na které převod stojí; `AreaStatus::targetMissingToDecide()` — položky bez cíle, které vedou k rozhodování (nejdřív Převést, #195 D152), `PlanStatus::lockedToConvert()` oblasti držené jen jimi nepočítá |
| `Areas\AreaConverter`, `AreaConvertRules`, `AreaConvertResult`, `StatePath`, `ConvertTelling` | **Převést** — jediný zápis převodníku do tabulek nastavení, cestou dokumentu cílové i závislé tabulky, oblast v jedné transakci; výsledek slovy |
| `Areas\SettingsDiff`, `SettingsDiffRow`, `SettingsDiffReader`, `SettingsRead` | **Plán převodu oblasti `settings`** po parametrech: nastavit, beze změny, konflikt (rozhodnutý parametr se nepřepisuje), chybí, neplatný návrh; ve způsobu „ručně“ k rozhodnutí. Vrací týž `AreaDiff` jako tabulková oblast |
| `Areas\SetupFromSource`, `SetupFromSourceResult`, `Actions\TakeSetupFromSourceAction` | **Převzít úvodní nastavení ze zdroje**: nerozhodnuté oblasti kroku `setup`, které zdroj umí dodat, dostanou způsob „ze zdroje“, návrhy jejich map se schválí (D81) a krok se převede |
| `Areas\AreaLocks`, `AreaLockRules` | **Hotovo** a **Odemknout** — zámek oblasti, odemykání odzadu (akce Odemknout odemkne oblast i s navazujícími v jedné transakci, #225 D14); první převáděný rok nejde změnit, dokud je zamčená oblast, o které rozhoduje |
| `Command\ImportConvertCommand`, `Actions\ConvertAreaAction`, `ConvertAllAction`, `AreaModeAction`, `LockAreaAction`, `UnlockAreaAction` | Příkaz `import-convert` a akce oblasti a zdroje nad společným `Actions\PlanActionBase` |
| `Connector\RecordSource`, `RecordDefinition`, `RecordGroup`, `RecordKey`, `SourceRecord`, `RecordFilter`, `RecordSourceRules` | **Záznamy konektoru pro oblast záznamů** (D113): skupiny s počty (i ty, které se nepřevádějí, s důvodem), klíče a záznamy — pokyn formátu s odkazy `{map, key}`, nebo věta blokace; vadný záznam je nález, běh nezastaví |
| `Areas\Records\RecordReferences`, `RecordResolver`, `ResolvedRecord` | **Vyhodnocení pokynu**: odkazy `{map, key}` na id podle rozhodnutí map (nepřevedená volitelná oblast `null` — s výjimkou oblasti z `requiredReferences`, kde je to nevyřešený odkaz, D144; oblast ze `skipWhenNotConverted` = záznam se nepřevádí), původ, dokončení formátem a otisk |
| `Areas\Records\Format\RecordFormat`, `DocumentRecordFormat`, `RecordFormats` | Co o ukládání záznamu ví jen jeho formát: existující záznam v cíli, pořadí čísla podle vzorce řady (D111), uložení a kontrola `DocumentApplier`em v importním módu, nález účtování |
| `Areas\Records\RecordConverter`, `RecordRunOptions`, `RecordRunResult` | **Převést a Zkontrolovat** oblasti záznamů — záznam za záznamem, každý ve vlastní transakci, zmizelé a změněné záznamy jako nálezy; jen zakládá |
| `Areas\Records\RecordStore`, `RecordResult`, `RecordState`, `RecordCounts` | Jediný zápis `imports_core_records`; stavy výsledku, počty po stavech a skupinách jedním dotazem, souhrn nálezů |
| `Areas\Records\RecordsReader`, `RecordsRead` | Podklad stavu oblasti záznamů bez stavby pokynů — skupiny z konektoru, počty a časy z evidence |
| `Actions\CheckRecordsAction` | Akce **Zkontrolovat** — založí úlohu převodu záznamů v režimu kontroly |
| `Areas\Scope\AreaScope`, `ScopeResolver`, `ScopePlan`, `ScopeArea` | **Rozsah převodu** (#225 D2): role oblasti z klíče `scope` plánu; čistý výpočet oblastí v rozsahu z voleb uživatele s důvody a jediné místo pravidla „oblast potřebuje oblast“ (`needs()`, `neededBy()`) |
| `Areas\Scope\SourceScope` | Jediné čtení rozsahu a obou období z řádku zdroje (`scope`, `convert_from`, `usage_from`); `scope = NULL` = celý plán jako dřív |
| `Areas\Scope\ScopeSetup`, `ScopeInput`, `ScopeChange`, `ScopeRefused`, `ScopeTexts` | **Jediný zápis rozsahu** (D8): `plan()` / `apply()` — rozsah a období, způsoby oblastí proti cílovému stavu, obnova map; co se změní, odmítnutí a jejich věty |
| `Maps\NeededEntries` | Jediný výpočet a zápis **potřeby položek** `need` (D4) — z rozsahu, způsobů oblastí a odkazů v hodnotách položek |
| `Maps\PrefixProposals`, `Areas\PrefixRule` | Návrh „zmapovat“ na **jediný záznam pod předponou klíče** (`proposeByPrefix`, D5 — jediný účet pod syntetikou) |
| `Areas\EmptyReferences` | Odkaz oblasti, který **smí zůstat prázdný**, dokud se nepřevádí jiná oblast (`emptyReferences`, D7 — položka bez účtu bez Dokladů) |
| `Maps\SourceYears` | Roky zdroje z konektoru a snímku pro výběr prvního převáděného roku |
| `Areas\Scope\ScopeWizard`, `ScopeWizardView` | **Průvodce Co chci převést** (#225 D1): z rozepsaných hodnot dialogu volby a doplňky, podklady, období a změna spočítaná `ScopeSetup::plan()`; nic nezapisuje, ze surové vrstvy čte jen roky zdroje |
| `Actions\ScopeAction` | Akce zdroje `scope` — živý dialog průvodce (pole, souhrn „Co se stane“, potvrzení změny, která něco zahodí); odeslání volá `ScopeSetup::apply()`. Nahradila dialog Úvodní nastavení |
| `Areas\TargetChoice`, `Maps\TargetChoices`, `Actions\ChooseTargetAction` | **Výběr cíle položky mapy v řádku** (`targetChoice` v plánu, #225 D9): která položka výběr má a jak vypadá jeho lookup; akce `chooseTarget` převede id na `@klíč` a položku schválí jako „zmapovat“ (`EntryDecisions::mapTo()`) |
| `Maps\KeyConflicts`, `Actions\ResolveConflictAction` | **Řešení konfliktu klíče** (#225 D12): konflikty říká plán převodu mapy (jedno čtení na mapu), návrh a kontrola volného klíče; akce `resolveConflict` na položce je **živý dialog** (volby řádky s větou, co udělají, tlačítko podle volby, odkaz s náhledem záznamu, který kód drží; nabízí ji i tlačítko Vyřešit v řádku záložky Konflikty) — jiný klíč (`EntryDecisions::renameKey()` → `create_key`, jen s `renameKey` oblasti), sloučit (`mapTo()`), nepřevádět (`skip()`) |
| `Maps\FilledInProposals` | Návrh „zmapovat“ na hodnotu **doplněnou ručně u odkazujících záznamů** (#225 D15 — účet položky jako návrh pro starý účet, jakmile prázdný odkaz přestane platit; navrhovatel `filledIn`, hromadné schválení `Actions\ApproveFilledInAction`) |
| `Overview\ScopeAdded` | Co **přibylo změnou rozsahu** a ještě není hotové (`scope_added`, #225 D14) — podklad hlášky stránky Převod dat a detailu oblasti |
| `Overview\NextStep`, `ConversionState` | **Další krok převodu** — první nesplněná podmínka, nakonec oblast plánu, na které převod stojí; čisté rozhodování bez databáze |
| `Overview\AreaAdvice` | **Rada pro oblast** podle jejího stavu a akce záznamu, která ji provede — jediné místo rozhodnutí pro Další krok, kartu kroku i položku oblasti |
| `Overview\ConversionStatus`, `MapCounts` | Stav převodu zdroje z evidence: aktivní snímek, mapy, neaktuální mapy a počty položek jedním agregačním dotazem |
| `Status\ConversionStatusProvider` | Položka stavového řádku **Převod dat** (`statusItems`): otevřený zdroj s aktivním snímkem, vidí ji každý přihlášený, akci `open_page` na stránku Převod dat jen správce |
| `Status\ImportJobsStatusProvider` | Položka stavového řádku s **běžící úlohou** (skupina `jobs`): zdroj, fáze, kdo a kdy, průběh stahování; jen správce |
| `Actions\*` | Akce záznamu na položce, mapě a zdroji (`recordActions`, jen správce) |
| `Actions\FetchSnapshotAction`, `CheckConnectionAction` | **Načíst nový snímek** (úloha na pozadí) a **Ověřit spojení** (synchronně) u spárovaného zdroje |
| `Ui\ConversionPage` | **Stránka Převod dat** (`pages`, #194): hlavička zdroje, Další krok s hlavní akcí, akce zdroje, karty kroků a v jejich líných tělech oblasti s akcemi a náhledy — jen čte, nemá komponentu frontendu ani endpoint |
| `Areas\PlanShare` | Stav plánu a definice tabulek **sdílené po dobu jednoho čtení** stránky Převod dat — akce záznamu, kterých se stránka ptá, si je nenačítají každá znovu; jen uvnitř `during()`, čtení nesmí zapisovat |
| `Ui\Page\NextStepNotice`, `StepCards`, `PageActions` | Hláška Další krok; karty kroků a položky oblastí nad stavem plánu (bez databáze); výběr akce z akcí záznamu zdroje a oblasti — jediné místo, kde se rada mění na tlačítko |
| `Ui\Page\PageScope` | Co stránka Převod dat u zdroje s vybraným rozsahem vynechá (oblast mimo rozsah, která se nepřevádí) a které volby jmenuje v hlavičce; karta **Mimo rozsah** |
| `Ui\Page\ItemAccountsCard` | Karta **Doplnit účty položek** (#225 D9): účetní položky bez účtu s výběrem účtu v řádku a účtem ve starém systému; není to krok plánu |
| `Areas\Preview\PlanPreview`, `PreviewColumn`, `PreviewKinds` | Deklarace **náhledu oblasti** v plánu převodu (`preview`) a registr druhů |
| `Ui\Preview\AreaPreviews`, `PreviewSentence`, `*Preview`, `AccountTree` | Obsah náhledů: úvodní věta z plánu převodu oblasti a bloky druhu — tabulka, vlastnosti vlastní firmy, souhrn osob, parametry, **strom účtů** se starými účty zdroje; čte cíl hromadně |
| `Ui\AreaTelling` | Texty a obsah oblastí, které říká stejně stránka i viewery (počty, štítky, tabulka parametrů, název oblasti s hodnotou parametru, akce Rozhodnout položky / Rozhodnout / Konflikty) |
| `Ui\*Viewer`, `Ui\*Form` | Viewery a formuláře sekce Import dat |
| `Texts` | Texty mimo viewer a formulář z katalogu `imports.core.texts` |

Převody z jiných modulů čtou surovou vrstvu jen přes `RawSnapshotReader`
(modul převodu na `imports.core` závisí).

## Konektor

Konektor cizího systému je třída s rozhraním `Connector\ImportConnector`
registrovaná polem `importConnectors` v `module.jsonc` svého modulu
(`{id, class}`, `id` = druh zdroje z manifestu balíku):

```jsonc
"dependencies": ["imports.core"],
"importConnectors": [
    {"id": "oldShipard", "class": "Shipard\\Module\\Custacme\\Legacy\\LegacyConnector"}
]
```

Modul s konektorem musí být ve zdroji dat zapnutý — `ConfigCompiler` skládá
cfgItem `core.imports.connectors` jen z aktivních modulů. Kontrakt metod
a datových tříd: [docs/import-converter.md](../../../docs/import-converter.md) § 2.
Vzor konektoru je testovací `TestSystemConnector`
(`tests/Fixtures/modules/test/importConnector`).

## Sekce Import dat

Vlastní sekce postranního panelu (`navSections`), jen pro správce zdroje dat.
První je stránka **Převod dat**, pod ní agendy s podrobnostmi:

| Viewer | Akce záznamu |
|--------|--------------|
| Zdroje převodu | Načíst nový snímek, Přestavět z rozhodnutí a Začít od začátku (jen v režimu převodu), Ověřit spojení, Co chci převést / Změnit výběr (průvodce rozsahem), Převzít úvodní nastavení ze zdroje, Obnovit mapy, Převést vše, Schválit návrhy (N) napříč mapami, Schválit návrhy „stejný kód“ / „nepoužito“ / „založit“ napříč mapami |
| Oblasti převodu | Způsob (dialog), Schválit návrhy (N), Převést / Převést změny (N) / Převést znovu, Zkontrolovat (oblast záznamů), Hotovo, Odemknout, Reset oblasti |
| Doklady převodu | — (jen ke čtení: výsledky převodu po záznamech, filtry stavu, skupiny a nálezů, odkaz na doklad) |
| Mapy | Schválit návrhy (N), Schválit návrhy „stejný kód“ / „nepoužito“ / „založit“ |
| Položky map | Schválit, Nepřevádět, Zrušit rozhodnutí, Vybrat cíl (i výběrem ve sloupci Cíl), Vyřešit konflikt (i tlačítkem v řádku), Založit je zvlášť / Nechat sloučené |

**Položky map mají záložky nad seznamem** (#225 D10): Konflikty (jen když
nějaké jsou), S návrhem, K výběru, Vybrané, Nepřevádí se a Ostatní — každá
s počtem, seznam se otevře na první neprázdné. Pod záložkami je věta, co
s položkami, se zvolenou mapou tlačítko **Schválit návrhy (N)** a případné
upozornění na sloučené cíle. Filtry Potřeba, Stav a K rozhodnutí zanikly.

**Stránka Převod dat** (#185 D95–D101) je první položka sekce a hlavní
vstup do převodu: hlavička zdroje, hláška **Další krok** s hlavním
tlačítkem, které krok provede, akce zdroje a **karta na každý krok** plánu
— čekající kroky tlumeně s „Čeká na: …“, hotové sbalené, rozbalený krok,
na kterém převod stojí. Po rozbalení jsou v kartě **oblasti** se stavem,
počty, akcemi a **náhledem** toho, co převod v cíli postavil (druh náhledu
deklaruje plán převodu; Účty jsou strom osnovy se starými účty zdroje).
Stránku skládá server třídou `Ui\ConversionPage` — akce jsou akce záznamu
zdroje a oblasti, po akci se stránka načte znovu a při běžící úloze se
obnovuje sama. Týká se jediného otevřeného zdroje převodu; bez něj ukáže
jen hlášku. U zdroje s vybraným rozsahem říká podtitul, co se převádí,
kroky jen z vynechaných oblastí se nekreslí a za kroky jsou karty
**Doplnit účty položek** (když se Položky převádějí bez Dokladů) a **Mimo
rozsah** s akcí Přidat do převodu. Detail zdroje převodu popisuje zdroj (taby Přehled, Roky,
Mapy, Snímky a Úlohy) a na stránku odkazuje tlačítkem **Otevřít Převod
dat** — `docs/import-converter.md` § 7.

**Kroky a oblasti** (#185 D66–D68, D72). Převod jde po krocích plánu
(Úvodní nastavení → Účetní rozvrh → Číselníky), každý má oblasti. Oblast
dostane **způsob** (ze zdroje / ručně / nepřevádí se), položky její mapy
se rozhodnou, **Převést** srovná cílovou tabulku s rozhodnutími — zakládá,
aktualizuje, archivuje a obnovuje řádky spárované podle původu záznamu —
a **Hotovo** zamkne její rozhodnutí; další krok se otevře, až jsou hotové
oblasti kroků před ním. **Hotovo zamyká rozhodnutí, ne převod**: zamčená
oblast, jejíž cíl rozhodnutím neodpovídá (po přestavbě bez převodu), je
„Hotovo, k převedení“ (`lockedToConvert`), jde převést a **Převést vše**
postaví celý plán krok za krokem. Schválení návrhu „založit“ samo nic
nezakládá. Viewer
**Oblasti převodu** ukazuje plán převodu oblasti po skupinách —
`docs/import-converter.md` § 6a.

**Výchozí data Shipardu a krok Účetní rozvrh** (etapa 3d, D84–D89).
Cílový zdroj dat v režimu převodu výchozí data od `ds-upgrade` nemá —
doplňují je **plniče** nad provisionery modulů. Oblast s plničem
(`standard` v plánu) smí mít způsob **Výchozí Shipardu**: Převést doplní,
co z výchozích dat chybí (řádky bez původu). Krok Účetní rozvrh má oblasti
**Parametry osnovy** (druh osnovy), **Účty** (ze zdroje = rozvrh starého
systému, výchozí Shipardu = výchozí osnova druhu; systémové účty doplní
obojí a způsob nastaví `economy.accountChartSeed`) a **Saldokonta** (zdroj
je neplní — výchozí, nebo ručně). V oblasti plněné ručně se z mapy
**nezakládá** (D86): mapa jen převádí staré hodnoty na záznamy v cíli.
Ve způsobu Výchozí Shipardu jde položce mapy **schválit „založit“**
(D91) — vlastní záznam navíc k výchozím datům (analytický účet mimo
výchozí osnovu): Převést ho založí s původem po výchozích řádcích, takže
přežije přestavbu; návrh „založit“ se tam nedělá a „založit“ na klíč
výchozích dat je konflikt. **Reset oblasti** vrátí oblast i hotové oblasti
navazujících kroků na „nerozhodnuto“. Oblast, která se ze zdroje neplní
a má záznamy převedené z mapy, je ve stavu **Data z jiného způsobu**
(`mismatch`) — Převést ani Hotovo nejdou, srovná ji Přestavět z rozhodnutí; ve
způsobu Výchozí Shipardu se nepočítají řádky schválených „založit“.

**Rozhodnout položky** (D91). Detail oblasti s položkami mapy, které
čekají na rozhodnutí, má první akci **Rozhodnout položky (N)** — otevře
Položky map s mapou oblasti na první neprázdné záložce. Tamtéž vede hlavní
tlačítko stránky Převod dat a karty kroku, když rada říká rozhodnout
položky; od #225 D11 rada nejdřív nabízí **Schválit návrhy (N)** a pak
**Rozhodnout** položky bez návrhu (záložka K výběru), a kde převod na
položky nečeká, má řádek vedle toho tlačítko Převést nebo Hotovo i bez
nich.

**Parametry zdroje dat** (etapa 3c-1, D73). První oblast kroku Úvodní
nastavení nemá tabulku ani mapu: nese parametry vrstvy C
(`economy.fiscalYearStartMonth`, `economy.homeCurrency`,
`economy.vatAgenda`). Konektor je navrhuje z konfiguračního souboru snímku
(`Connector\SettingsSource`), Převést zapíše jen ty, které nikdo
nerozhodl — týmž `Core\Settings\LayerCParameterWriter` jako Nastavení —
a rozhodnutý parametr nikdy nepřepíše (konflikt je nález). Detail oblasti
a náhled na stránce Převod dat ukazují tabulku parametrů s důvodem konektoru; návrhy jsou
vidět i před volbou způsobu. Akce **Převzít úvodní nastavení ze zdroje**
dá nerozhodnutým oblastem kroku způsob „ze zdroje“, schválí návrhy jejich
map a krok převede.

**Vlastní firma a registrace DPH** (etapa 3c-2, D78–D81). Vlastní Osoba
(`base_persons_persons` s adresami jako závislými záznamy) v kroku Úvodní
nastavení a registrace DPH (od D112 v kroku Příprava dokladů, níže). Jsou to běžné oblasti
s tabulkou — konektor k nim dává mapy, mapa vlastní firmy nemá návrh
„nepoužito“ (`proposeUnused: false`). Oblast páruje jen řádky, jejichž
původ je položkou **její** mapy (D79), takže oblast osob vlastní
firmu nevidí. Zdroj dat, který vlastní firmu už má, založení druhé
odmítne: nález posledního Převést se ukládá u oblasti a detail radí zvolit
způsob Ručně, nebo položku zmapovat na existující záznam.

**Osoby** (D92–D94). Krok po Účetním rozvrhu, souběžný s Číselníky:
oblast `persons` nad `base_persons_persons` s adresami a bankovními účty
osob jako závislými záznamy (vlastní firma dostává bankovní účty týmž
převodem). Mapa osob nenese vlastní firmu ani roboty a nemá kandidáta
„stejný kód“ — kód, který v cíli drží jiná osoba, je konflikt a člověk
položku zmapuje ručně. Návrh „založit“ dostane osoba použitá
v převáděném období, ostatní „nepoužito“; osobu s neplatným kódem dodá
konektor jako blokovanou. **Stejný klíč ve dvou mapách nad jednou
tabulkou** (`Maps\MapKeyCollisions`, D93) je chyba obnovy map — nic se
nezapíše a akce ji řekne správci. Řádky s původem položek mapy vybírá
`AreaDiffReader` poddotazem nad tabulkou položek, ne seznamem klíčů.
Původ se zapisuje jen při založení (D92), takže osoba později
aktualizovaná výměnným formátem zůstává oblasti.

**Položky** (D105, D106). Krok po Účetním rozvrhu, souběžný s Číselníky
a Osobami, se čtyřmi oblastmi. **Jednotky** (`core_units`) nemají způsob
„ze zdroje“ (`sourceMode: false`, D137) — způsob „výchozí Shipardu“
doplní systémové jednotky plničem `units` a **vlastní jednotky zdroje
jsou mapa oblasti**: zmapovat na existující jednotku, nepřevádět, nebo
„založit“ jako jednotku navíc s kódem (přirozený klíč jednotky, D138)
a původem; „založit“ na kód výchozí jednotky je konflikt. **Druhy položek** (`economy_items_kinds`) mají
plnič `itemKinds` (čtyři systémové druhy) a mapu typů položek zdroje:
typ se zmapuje na systémový druh, nebo se schválí „založit“ a vznikne
vlastní druh s kódem (přirozený klíč druhu) a původem; „založit“ na kód
systémového druhu je konflikt. **Daňové skupiny**
(`economy_items_vat_groups`, #223 U34) zdroj neplní (`fromSource: false`)
— starý systém vede jen sazbu na položce: plnič `vatGroups` doplní
základní skupiny Shipardu (`VatGroupsFill` nad `VatGroupsProvisioner`,
v jazyce výchozích dat a pro zemi zdroje dat), protože `ds-upgrade` je
v režimu převodu nezakládá; vlastní skupiny převod nezakládá.
**Položky** (`economy_items`) odkazují na
jednotku (`@system_code:…`, nebo položka mapy jednotek), druh (položka mapy druhů), daňovou
skupinu (`@system_code:reduced`) a u účetní
položky na účet (položka mapy účtů) — oblast proto jmenuje
`references: ["units", "itemKinds", "vatGroups", "accounts"]` a položka, jejíž odkaz
vyřešit nejde, je nález, ne zápis. Mapa položek nemá kandidáta „stejný
kód“; návrh „založit“ dostane položka použitá v převáděném období,
ostatní „nepoužito“, a dvě položky se stejným kódem jsou konflikt
`keyTaken`, dokud člověk jednu nezmapuje. Náhled oblasti (`items`) je
souhrn podle typu položky s počtem účetních položek bez účtu.

**Příprava dokladů** (D109, D110, D112, D159, D160). Krok po Číselnících
a Osobách se třemi oblastmi. **Druhy dokladů** (`docs_core_kinds`,
volitelná) převádějí druhy zdroje 1:1 — druh v archivu vzniká v archivu —
s pravidly účtování jako závislými záznamy (níže). **Číselné řady** (`docs_core_number_series`) mají
původ záznamu a mapu řad zdroje: „ze zdroje“ se řady zakládají cestou
dokumentu řady (návrh „založit“ dostane řada použitá v převáděném období,
řadu typu dokladu, který Nový Shipard nemá, dodá konektor jako
blokovanou), „výchozí Shipardu“ doplní plnič `numberSeries` výchozí řadu
každému nevázanému typu dokladu bez řady a řady zdroje se na ně mapují;
„založit“ na kód výchozí řady je konflikt. Řady vázané na pokladnu nebo
sklad oblast nepřevádí. Po skončení režimu převodu doplní `ds-upgrade`
řadu jen typu, který žádnou nemá. **Registrace DPH**
(`economy_codebooks_vat_registrations`) berou správce daně odkazem na
položku mapy osob — oblast jmenuje `references: ["persons"]`; osoba bez
rozhodnutí nebo nepřeváděná je nález, který řeší rozhodnutí v mapě osob.
Převzít úvodní nastavení ze zdroje registrace nepřebírá. Řady (D160)
a doklady (D161) berou druh odkazem na položku mapy druhů; nepřevedený
druh je prázdná hodnota (`ValueReferences::emptiesValue()`) a řadu
s pevným druhem pak odmítne její dokument.

**Pravidla účtování** (D157). Oblasti Druhy položek a Druhy dokladů mají
závislou tabulku `economy_accounting_rules` s `requiresModules:
["economy.accounting"]` — bez účetnictví ji plán zdroje dat vypustí
a obnova map její řádky zahodí (`Connector\PlanScope`). Pravidlo dostane
jen druh, který převod zakládá; cíl odkazem na položku mapy účtů, zápis
cestou `AccountingRuleDocument`. Povahu účtu převod neodvozuje — pošle ji
konektor u účtů z mapy, jinak pravidlo neprojde (`account_kind_mismatch`).

**Místa** (D121–D123). Krok hned po Úvodním nastavení, na účetní rozvrh
nečeká a nic nečeká na něj. **Druhy míst** (`base_places_kinds`) zdroj
neplní: seedové druhy (jeden na typ místa) zakládá `ds-upgrade` i v režimu
převodu, plnič `placeKinds` doplní jen druh, který chybí. **Místa**
(`base_places_places`, volitelná oblast) jsou první **oblast se stromem**
(`treeColumn: "parent"`): konektor posílá druh odkazem
`@system_code:<typ>` a nadřazené místo odkazem na položku **téže** mapy.
Plán převodu takový odkaz nechá čekat, dokud nadřazené místo nevznikne,
a Převést zapisuje nadřazené před podřízenými (sourozenci v přirozeném
pořadí kódu, takže pořadí ve stromu odpovídá kódům) a archivuje od listů.
Nadřazené místo, které nevznikne (nepřevádí se, konflikt, blokace), dělá
z celého podstromu nález; cyklus ve zdroji také. Kód místa je pro převod
klíč celé tabulky — druhé místo se stejným kódem je konflikt. Kvůli
štítku původu v detailu místa doplněk závisí na `base.places`.

**Doklady** (D111, D113–D119). Poslední krok plánu má jedinou **oblast
záznamů**: nemá mapu ani položky k rozhodnutí, jen způsob „ze zdroje“.
Akce **Zkontrolovat** projde všechny doklady zdroje bez zápisu a řekne,
co **Převést** založí a co má nález; obě běží jako úloha na pozadí
s průběhem počtem dokladů ve stavovém řádku a u oblasti na stránce Převod
dat. Náhled oblasti je tabulka skupin dokladů (v období, převedeno,
nálezy) a skupin, které se nepřevádějí, s důvodem. Doklad odkazující na
řadu „nepřevádět“ se nepřevádí, odkaz na nepřevedené středisko zůstane
prázdný, nerozhodnutá osoba je nález — řeší ho rozhodnutí v mapě osob.
Převedený doklad se nepřepisuje: změna ve zdroji nebo v rozhodnutí je
nález „Změněno ve zdroji“, zmizelý doklad „Zmizelo ze zdroje“. **Hotovo**
jde až po úplném běhu Převést bez nálezů. Výsledky po záznamech ukazuje
agenda **Doklady převodu**, nálezy seskupené podle příčiny záložka Nálezy
v detailu oblasti — `docs/import-converter.md` § 6b.

**Čas a paměť převodu dokladů.** Změřeno 2026-12-04 na vývojovém serveru
nad testovacím konektorem: 601 generovaných dokladů za 8–10 s (14–17 ms na
doklad včetně zaúčtování), paměť procesu po první dávce 48,4 MB, po
poslední 48,5 MB (aplikátor se po dávce 200 záznamů zahazuje). Na
skutečném zdroji rozhoduje čtení konektoru v `records()`.

**Návrh způsobu** (D82). Konektor s `Connector\AreaModeSource` řekne
u volitelné oblasti, jestli se ve zdroji používá („nepřevádí se“
u středisek bez dokladů). Návrh ukládá celá obnova map; ukazuje ho řádek
oblasti na stránce Převod dat, detail oblasti a rada Další krok a dialog Způsob ho má jako výchozí
hodnotu. Sám se nezapíše nikdy.

**Fiskální roky s měsíci** (etapa 3b). Které roky se převedou, říká
**první převáděný rok** z Úvodního nastavení — položky mapy roků jdou jen
číst. Rok se zakládá i s měsíci ze zdroje (závislé záznamy oblasti)
a Převést znovu je srovná podle původu. Měsíc, který ve zdroji zmizel,
a rok, který konektor založit neumí (neúplné měsíce), jsou **nálezy**:
převod je nevyřeší a oblast s nimi nejde označit Hotovo.

**Stavový řádek.** Dokud má zdroj dat otevřený zdroj převodu s aktivním
snímkem, vidí každý přihlášený položku **Převod dat** (#185 D36, D42, D71):
data zdroje dat se při převodu přestavují a ruční změny v nich se ztratí;
v režimu převodu navíc, že správce může převod přestavět z rozhodnutí,
nebo začít od začátku — data zdroje dat se tím smažou. Akci
**Otevřít Převod dat** (stránka) má jen správce. Zamčený zdroj a zdroj po `raw-drop` položku nedrží
— `docs/import-converter.md` § 7 → Stavový řádek.

**Režim převodu, Přestavět z rozhodnutí a Začít od začátku** (#185 D65,
D72, #196 D146–D150). Cílový zdroj dat převodu běží v režimu převodu
(`operatingMode: conversion` v `main.json` — `shpd-server ds-create
--conversion`, `shpd-ds ds-mode conversion`; `docs/ds-mode.md`): `ds-upgrade` v něm zakládá jen schéma
a systémové věci. Akce **Přestavět z rozhodnutí** na zdroji převodu
spustí úlohu `rebuild` — reset zdroje dat, `ds-upgrade`, obnovu map
a převod oblastí i záznamů z rozhodnutí; zůstanou uživatelé, nastavení,
AI a evidence převodu včetně rozhodnutí. Akce **Začít od začátku** spustí
úlohu `startOver` — zahození rozhodnutí převodu (`Areas\ConversionDiscard`:
mapy, způsoby a Hotovo oblastí, první rok, parametry plánu), reset
a `ds-upgrade`; zůstanou snímky, párování, historie úloh, uživatelé,
ostatní nastavení a AI a převod začne Úvodním nastavením. Doplněk režim
jen čte (`DataSourceConfig::isConversion()`), reset dělá služba jádra —
`docs/import-converter.md` § 8.

**Čas obnovy map.** Obnova běží synchronně (příkaz, akce i uložení prvního
převáděného roku); úloha na pozadí přijde s přestavbou (D37). Změřeno
2026-11-29 na vývojovém serveru nad syntetickým zdrojem s konektorem
`testSystem`: mapa s 5 000 hodnotami a 200 000 doklady — první obnova 1,5 s,
druhá 1,0 s, po změně prvního roku 1,2 s. Na skutečném zdroji rozhoduje
hlavně dotaz konektoru v `sourceValues()`.

**Původ záznamu v detailu.** `Ui\LineageDetailExtension` (`detailExtensions`)
přidává do detailu fiskálních roků, středisek, vlastních účtů, účtů, osob,
registrací DPH, položek, míst, dokladů, druhů dokladů a pravidel účtování štítek **Převzato převodem** a záložku **Převod** (zdroj
převodu, klíč ve zdroji, odkaz na položku mapy) — jen u záznamu, jehož
`source_kind` je `import.<druh>` některého zdroje převodu ve zdroji dat.
Původ zapisuje akce Převést (`Areas\AreaConverter`); cílová tabulka
mapy i oblasti ho musí umět nést (`MapDefinitionRules`,
`ConversionPlanRules`). Kontrakt sloupců:
`docs/table-definitions.md` → Původ záznamu, chování:
`docs/import-converter.md` § 6.

**Převodní můstek účtů.** Report `imports.core.accountBridge` ve skupině
Reporty sekce Import dat, jen pro správce (`adminOnly`): obraty starých
účtů v období seskupené podle nového účtu, se stavem položky mapy a druhem
návrhu, parametr **Zobrazit** (Všechny účty / Jen k řešení), export do XLSX
a CSV, řádek starého účtu vede na položku mapy. Čte surovou vrstvu a mapy,
ne deník — `docs/import-converter.md` § 7 → Převodní můstek účtů. Potřebuje
konektor s rozhraním `AccountTurnoverSource`.

**Čas převodního můstku.** Změřeno 2026-11-30 na vývojovém serveru nad
syntetickým zdrojem s konektorem `testSystem`: 1 500 účtů a 900 000 řádků
deníku, z toho 300 000 ve zvoleném roce — rok 0,7 s, čtvrtletí 0,4 s, měsíc
0,2 s. Na skutečném zdroji rozhoduje dotaz konektoru v `accountTurnovers()`
(jeden agregační dotaz na interval, s indexem podle data).

## Adresáře ve zdroji dat

```
raw/<kód>/att/            přílohy zdroje ve struktuře zdroje (plní rsync)
raw/<kód>/lists/<n>.tsv   seznam příloh snímku n
raw/<kód>/.lock           zámek zdroje převodu
tmp/raw-fetch/<kód>/<id>/ balík stahovaný `raw-fetch` — jen po dobu běhu
```

`raw/` leží vedle `att/` na stejném filesystému (převzetí přílohy může být
hardlink) a hlídá ho `doctor` i `fix-permissions` (`PermissionSpec`).
Stažený balík nese tajemství, proto leží v privátním `tmp/` zdroje dat
a `raw-fetch` ho maže vždy.

Mimo zdroj dat má doplněk **SSH identitu serveru** `/etc/shipard/ssh/`
(klíč, `config`, `known_hosts`) — jednu pro všechny zdroje dat, v kontraktu
`PermissionSpec::getGlobalEntries()`.

## Konfigurace

| cfgItem | Obsah |
|---------|-------|
| `imports.core.sourceStates` | Stav zdroje převodu (`Raw\SourceState`) |
| `imports.core.snapshotStates` | Stav snímku a jeho přechody (`Raw\SnapshotState`) |
| `imports.core.attStates` | Stav příloh snímku (`Raw\AttState`) |
| `imports.core.mapPolicies` | Politika mapy (`Maps\MapPolicy`) |
| `imports.core.entryActions` | Akce položky mapy (`Maps\EntryAction`) |
| `imports.core.entryStates` | Stav položky mapy a jeho barva (`Maps\EntryState`) |
| `imports.core.entryProposers` | Kdo položce navrhl akci (`Maps\EntryProposer`) |
| `imports.core.viewerLabels` | Popisky viewerů sekce Import dat a texty o oblasti sdílené se stránkou Převod dat (`Ui\AreaTelling`) |
| `imports.core.pageTexts` | Texty stránky Převod dat (ICU jako texty feedu — Další krok, karty, položky, náhledy) |
| `imports.core.formTexts` | Texty prvků formulářů |
| `imports.core.texts` | Texty mimo viewer a formulář (akce záznamu, kontrola před vypnutím, převodní můstek účtů — klíče `bridge.*`) |
| `imports.core.statusTexts` | Texty položky stavového řádku „Převod dat“ |

Konektory čte doplněk z cfgItem `core.imports.connectors`, který skládá
jádro z pole `importConnectors` aktivních modulů; druhy přenosu stejně
z cfgItem `core.imports.transports` (pole `importTransports`), kroky plánu
z modulů z `core.imports.planSteps` (pole `importPlanSteps`) a formáty
oblastí záznamů z `core.imports.recordFormats` (pole `importRecordFormats`).

Párování zdroje převodu se vzdáleným zdrojem je v sekci `importSources`
v `config/main.json` zdroje dat (zapisuje jen `shpd-ds raw-source`).

## Testy

- `tests/Unit/Module/Imports/Core/` — deklarace doplňku, kód zdroje,
  manifest, seznam příloh, validace balíku, přechody stavů, cesty a kontrola
  příloh, pravidlo podezřelých sloupců (nad sadou názvů sdílenou s testem
  baliče) a rozhodování kroku vymazání tajemství.
- `tests/Unit/Module/Imports/Core/Connector/`, `Maps/`, `Overview/` —
  registr konektorů z dalšího kořene modulů, pravidla definic map, pravidla
  návrhů, pořadí dalšího kroku převodu; `Areas/` — pravidla plánu převodu,
  způsobů, stavů, plánu převodu oblasti (`AreaDiffTest`), cesty stavů
  a zámků, rozsah Resetu oblasti, plniče výchozích dat (`Areas/Standard/`);
  kontrakt závislých záznamů (`SourceValueTest`,
  `SourceChildrenRulesTest`), tvar a pravidla odkazů v hodnotách
  (`ValueReferenceTest`, `SourceReferenceRulesTest`), pravidla návrhů způsobu oblasti
  (`AreaModeSourceRulesTest`) a rozhodnutí z prvního roku
  (`FirstYearDecisionsTest`); `Areas/Scope/` — výpočet rozsahu z voleb,
  rozsah na řádku zdroje a vstup nastavení rozsahu; `Status/` — položky
  stavového řádku;
  `Bridge/` — složení převodního můstku účtů.
- `tests/Unit/Module/Imports/Core/Jobs/`, `Actions/` — evidence úloh
  (životní cyklus, *Přerušeno*, souběh, řídký zápis průběhu) nad
  in-memory databází, dostupnost akcí Načíst nový snímek a Ověřit spojení
  a volba „jen přílohy“; `Transport/Ssh/RsyncProgressTest` — parser
  průběhu `rsync`.
- `tests/Unit/Module/Imports/Core/Transport/`, `Command/` — registr
  přenosů, sekce `importSources`, ověření párování, argv `ssh` a `rsync`
  (včetně výsledné konfigurace skutečného `ssh -G`), klient brány proti
  náhradě `ssh`, pracovní adresář balíku, příkazy `raw-ssh-key`
  a `raw-remote-check`; `Raw/RawSourceLockTest` — znovuvstupitelnost zámku
  a odmítnutí z jiného procesu.
- `tests/Integration/Imports/` — balič proti skutečné databázi, `raw-load`
  a ostatní příkazy, vymazání tajemství včetně pořadí proti přidělení čtení
  (`RawRedactColumnsTest`); převodník nad syntetickým snímkem a konektorem
  `testSystem` (`MapRefreshTest`, `MapDecisionsTest`, `ImportUiTest`,
  `ImportOverviewTest`, `ScopeActionTest`), oblasti převodu
  (`AreaModesTest`, `PlanStatusTest`, `AreaConverterTest`, `AreaLocksTest`
  — průchod plánem, Převést znovu, konflikt, zámky, zamčený plán postavený
  jedním Převést vše, Reset oblasti a data z jiného způsobu; cíl, který
  neexistuje — nález plánu, stav, zámek, obnova map a scénář přestavby:
  `TargetTablesTest`, `MapRefreshTest`, `RebuildJobTest`,
  `StandardModeTest`, `ImportUiTest`, #195), výchozí data
  Shipardu nad plniči s vlastním seedem (`StandardModeTest`), závislé záznamy a rozhodnutí z prvního roku
  (`AreaChildrenTest`, `FirstYearDecisionsTest`), vlastní firma, registrace
  DPH a návrh způsobu (`OwnPersonAreaTest`, `VatRegistrationsAreaTest`,
  `AreaModeProposalTest`, `TakeSetupFromSourceTest`), krok Osoby a kolize
  klíčů mezi mapami (`PersonsAreaTest`, `MapRefreshTest`), odkazy v hodnotách
  konektoru (`ValueReferencesTest`, `MapReferencesTest` — bankovní účet
  s účtem z mapy účtů), krok Položky (`ItemsAreaTest` — jednotky a druhy
  z výchozích dat, vlastní druh z typu zdroje, položky s odkazy, nálezy
  a konflikty kódu), krok Příprava dokladů (`NumberSeriesAreaTest` — řady
  ze zdroje a výchozí řady Shipardu, doplnění řad po režimu převodu;
  `VatRegistrationsAreaTest` — správce daně z mapy osob), oblast Pokladny
  (`CashDesksAreaTest` — pokladna platná a v archivu, řady pokladen,
  pokladna držená v archivu; faktura hotově v `RecordConverterTest`),
  krok Místa
  (`PlacesAreaTest` — druhy míst výchozími daty, strom postavený jedním
  Převést, přesun pod místo založené v tomtéž běhu, podstrom místa, které
  se nepřevádí, archivace od listů, cyklus a konflikt kódu), položka stavového řádku nad
  skutečnou evidencí (`ConversionStatusItemTest`) a převodní můstek účtů
  přes `ReportRunner` včetně exportu (`AccountBridgeReportTest`), rozsah
  převodu (`ScopeSetupTest` — nastavení a změna rozsahu a příkaz
  `import-scope`; `ScopeActionTest` — průvodce Co chci převést;
  `NeededEntriesTest` — potřeba položek; položka bez účtu a karta Doplnit
  účty položek v `ItemsAreaTest`, návrh podle syntetiky a výběr cíle
  v řádku v `MapDecisionsTest`), řešení konfliktu klíče a stav Konflikt
  (`ItemsAreaTest` — jiný kód, sloučení, nepřevádět; `StandardModeTest` —
  účet jiný kód nedostane), odemčení s navazujícími (`AreaLocksTest`),
  rozhodování se záložkami (`ImportUiTest` — záložky, počty a obsah nad
  seznamem; `MapDecisionsTest` — Schválit návrhy a sloučené cíle;
  `ItemsAreaTest` — návrh druhu téhož typu, dialog konfliktu a věta
  o změnách; `ConversionPageTest` a `ImportOverviewTest` — tlačítka
  a štítky řádku oblasti).
  `RawSourceCommandTest` a `RawFetchCommandTest` běží nad kopií
  konfigurace v dočasném adresáři; `raw-fetch` jde celou cestou bez sshd —
  obal místo `ssh` pouští **skutečnou bránu** se syntetickou databází
  (přeskočí se bez `rsync` nebo `rrsync`). `FetchJobTest` pouští akci
  **Načíst nový snímek** se **skutečným odpojeným procesem**
  `raw-fetch --job` (spouštěč `tests/Fixtures/raw/raw-fetch-job.php`
  místo `shpd-ds`) a čeká na konec úlohy v evidenci; zabitý proces musí
  dát *Přerušeno*. Akce v něm běží **bez `PATH`** jako v requestu PHP-FPM
  (D64) — s `PATH` konzole by test chybějící klient databáze neodhalil.
  `RebuildJobTest` pouští `import-rebuild` i akci **Přestavět z rozhodnutí**
  s odpojeným procesem (spouštěč `tests/Fixtures/raw/import-rebuild-job.php`)
  a `StartOverJobTest` totéž pro `import-start-over` a **Začít od začátku**
  (`tests/Fixtures/raw/import-start-over-job.php`; zahození rozhodnutí je
  skutečné, co dělá po řádcích, hlídá `ConversionDiscardTest`)
  — **skutečný reset v testech neběží**, smazal by sdílený zdroj dat:
  příkaz dostává švem `DataSourceReset` nad falešnou databází
  (`RecordingResetConnection`) a `ds-upgrade` jen zaznamená; fáze `convert`
  běží nad skutečným `AreaConverter` a cíl „po resetu“ test vyprázdní sám.
  Oblast záznamů: `RecordConverterTest` (převod dokladů testovacího
  konektoru s produkčním zapojením účtování — základ `RecordsTestCase`
  projde plán až ke kroku Doklady), `RecordStoreTest`, `RecordsJobTest`
  (úloha s odpojeným procesem, spouštěč
  `tests/Fixtures/raw/import-records-job.php`) a `RecordsUiTest` (stránka,
  viewer Doklady převodu, detail oblasti).
  Potřebují zdroj dat třídy `free` se zapnutým doplňkem a admin přístup
  k databázi (`tests/Integration/README.md`).
- `scripts/raw-pack/tests/` — čisté funkce baliče a brána
  `shpd-raw-export` včetně stažení přes skutečný `rsync` a `rrsync`
  (`python3 -m unittest discover -s tests`).

## Co přijde

Doklady v konektoru starého Shipardu (privátní modul), počáteční stavy,
bankovní výpisy, pokladní, zálohové a opravné doklady, přílohy a autor
dokladu (D120), rozdílový převod dokladů — oprava a mazání převedených
(D116), migrační protokol a přijetí odchylky (D119), kontaktní
osoby partnerů, položky v konektoru starého Shipardu (privátní modul),
ověření vlastní firmy v registru (D83), návrh druhu osnovy konektorem
starého Shipardu (privátní modul), Dokončit převod, obraty účtů v konektoru starého Shipardu
(privátní modul), AI návrhy do map, pravidla
a výjimky map, grafy a diagnostika převodu, převzetí příloh hardlinkem do
`att/`, stažení snímku podle plánu (etapa C z D56), zrušení běžící úlohy
(D63), další druhy přenosu, odemčení zamčeného zdroje —
další etapy #185.
