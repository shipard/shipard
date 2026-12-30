# Převodník importu — konektor, mapy a jejich položky

Jádro převodníku nad [surovou vrstvou](raw-layer.md) (#185 D5, D23, D29–D35,
D38; zadání `tasks/import-maps-core.md`) a detail zdroje převodu s úvodním
nastavením (D40, D41; zadání `tasks/import-overview.md`), položka stavového
řádku „Převod dat“ (D36, D42; zadání `tasks/import-status-item.md`)
a převodní můstek účtů jako report (D43; zadání
`tasks/import-account-bridge.md`), režim převodu zdroje dat a akce
Přestavět z rozhodnutí a Začít od začátku (D65, D71, D72, #196 D146–D150;
zadání `tasks/import-conversion-mode.md`, `tasks/import-rebuild-start-over.md`,
§ 8), plán
kroků s oblastmi a akce Převést (D66–D68, D72, D75; zadání
`tasks/import-areas.md`, § 6a), závislé záznamy oblasti a rozhodnutí
fiskálních roků z prvního převáděného roku (D67, D72; zadání
`tasks/import-area-children.md`, § 2, § 5, § 6a), oblast plánu bez
tabulky — **Parametry zdroje dat** — a akce Převzít úvodní nastavení ze
zdroje (D73, D74; zadání `tasks/import-setup-params.md`, § 2, § 6a, § 7),
krok **Osoby** s adresami a bankovními účty a kolize klíčů mezi mapami
(D92–D94; zadání `tasks/import-persons.md`, § 5, § 6a), stránka **Převod
dat** s kartami kroků a náhledy oblastí (D95–D101; zadání
`tasks/import-conversion-page.md`, § 6a, § 7), krok **Položky**
s jednotkami, druhy položek a položkami (D105, D106; zadání
`tasks/import-items.md`, § 6a), **vlastní jednotky zdroje** — mapa
v oblasti Jednotky bez způsobu „ze zdroje“ a jednotka z mapy v pokynech
(D137–D139; zadání `tasks/import-units.md`, § 6a, § 6b), druhy položek „ze zdroje“ bez systémových
druhů a výchozí druh typu položky (D108; zadání
`tasks/item-kinds-default.md`, § 6a, § 8), krok **Příprava dokladů**
s číselnými řadami a registracemi DPH se správcem daně (D109, D110, D112;
zadání `tasks/import-docs-prep.md`, § 6a, § 8), **oblast záznamů** a krok
**Doklady** — převod dokladů pokynem výměnného formátu, výsledky po
záznamech, Zkontrolovat a úloha na pozadí (D111, D113–D119; zadání
`tasks/import-records.md`, § 6b, § 7, § 8), krok **Místa** s druhy míst
a **oblast se stromem** — nadřazený záznam jako položka téže mapy
(D121–D123; zadání `tasks/import-places.md`, § 2, § 5, § 6a), oblast
**Pokladny**, **záznam založený v archivu** a faktura hotově s pokladnou
z mapy (D141–D144; zadání `tasks/import-cash-desks.md`, § 2, § 5, § 6a,
§ 6b) a **cíl, který neexistuje** — schválené „zmapovat“ na záznam, který
v cílové tabulce není, jako nález plánu oblasti, stav a rada, obnova map
a filtr položek (#195 D151–D155; zadání
`tasks/import-map-target-missing.md`, § 5, § 6a, § 7) a **rozsah
převodu** — role oblastí, potřebné položky map, návrh účtu podle
syntetiky, položka bez účtu, dvě období a příkaz `import-scope`
(#225 D2–D8; zadání `tasks/import-scope-rules.md`, § 3, § 4, § 5, § 6a).
Žije v doplňku `imports.core` ([README](../modules/imports/core/README.md)).

Surová vrstva drží snímek cizího systému. Převodník říká, **kam která hodnota
zdroje patří**: konektor popíše, co zdroj má, obnova z toho založí mapy
a jejich položky s návrhy a člověk návrhy schválí nebo rozhodne jinak.
Převod jde po **krocích s oblastmi** (§ 6a): oblast má způsob plnění, akce
**Převést** srovná její cílovou tabulku s rozhodnutími mapy a zámek
**Hotovo** ji uzavře. Převod se řídí ze stránky **Převod dat** (§ 7): říká
další krok, ukazuje kroky plánu a po rozbalení oblasti s náhledem toho, co
převod v cíli postavil. Plán končí krokem **Doklady** (§ 6b): doklady se
nepřevádějí po položkách mapy, ale po záznamech — pokynem výměnného
formátu, úlohou na pozadí. Počáteční stavy, bankovní výpisy, pokladní,
zálohové a opravné doklady a přílohy přijdou v dalších etapách.

## 1. Principy

- **Co člověk rozhodne, žije v převodníku, ne v převedených datech** (D23).
  Opakovaný převod je přestavba zdroje dat přes `ds-reset` (D29); mapy
  a položky jsou v `keepOnReset` a přestavbu přežijí.
- **Cíl se ukládá přirozeným klíčem, nikdy id.** `target_ref` a
  `default_target` jsou reference `@klíč` do cílové tabulky
  ([table-definitions.md](table-definitions.md) § 4) — id se po přestavbě
  mění. Hledá je jediný `ReferenceResolver`.
- **Heuristiky a AI jen navrhují** (D5) a **schválení jen rozhoduje**
  (D68). Do zdroje dat zapisuje jen akce **Převést** (§ 6a), a to cestou
  dokumentu cílové tabulky.
- **Řádek s původem patří převodníku, řádek bez původu lidem** (D70, D71).
  Převést páruje řádky cíle s položkami mapy podle původu záznamu, nikdy
  podle přirozeného klíče, a řádek bez původu nemění.
- **Nic se nevyřazuje potichu** (D34). Nepoužitá hodnota dostane návrh
  „nepřevádět“ s důvodem; hodnota, která ze snímku zmizí, zůstává v evidenci.
- **UI je celé v doplňku** (D38). Konektor dodává jen definice a hodnoty.

## 2. Konektor

Konektor je třída s rozhraním
`Shipard\Module\Imports\Core\Connector\ImportConnector`. Registruje se polem
`importConnectors` v `module.jsonc` ([modules.md](modules.md) kap. 5):

```jsonc
"dependencies": ["imports.core"],
"importConnectors": [
    {"id": "oldShipard", "class": "Shipard\\Module\\Custacme\\Legacy\\LegacyConnector"}
]
```

- `id` je **druh zdroje** — `source.kind` z manifestu balíku surové vrstvy.
  Jeden druh má jeden konektor; dvě registrace jsou chyba kompilace.
- Podle `id` se zapisuje **původ záznamu** (D70): řádek, který převodník
  založí, nese `source_kind` = `import.<id>` (`import.oldShipard`)
  a `source_ref` = klíč hodnoty ve zdroji (`SourceValue::$key`). Kontrakt
  sloupců: [table-definitions.md](table-definitions.md) → Původ záznamu.
- `ConfigCompiler` skládá registrace aktivních modulů do cfgItem
  `core.imports.connectors`. Id je neutrální schválně: jádro doplněk
  nejmenuje. Instance staví `ImportConnectors::fromConfig()`.
- Konektor typicky leží v **privátním modulu** (`extraModulesPath`) a ve
  zdroji dat musí být povolený politikou serveru (`shpd-server module-policy
  allow <id> <ds>`, [modules.md](modules.md) 10.10) a zapnutý (`shpd-ds
  ds-module enable <id>`) — kompilátor čte jen aktivní moduly.
- Zdroj převodu, jehož druh konektor nemá, to ukáže v seznamu i v detailu
  a mapy u něj obnovit nejdou (`ConnectorMissing`).

### Rozhraní

Třída vzniká bez argumentů konstruktoru, surovou vrstvu **jen čte** přes
`RawSnapshotReader` a nic nezapisuje.

| Metoda | Vrací |
|--------|-------|
| `fiscalYears(RawSnapshotReader)` | `list<SourceFiscalYear>` — klíč roku ve zdroji, název, začátek, konec, počet dokladů. Podklad pro první převáděný rok |
| `maps()` | `list<MapDefinition>` — mapy, které zdroj má. Nesmí záviset na snímku |
| `sourceValues(mapId, RawSnapshotReader, ImportPeriod)` | `iterable<SourceValue>` — hodnoty mapy se statistikou v období |

**`MapDefinition`**: `id` (`[a-z][a-zA-Z0-9]*`), `name` + `names` (cs / en),
`order`, `targetTable`, `defaultPolicy`, `canCreate`, `proposeCreate`
(vyžaduje `canCreate`), `area`, `proposeUnused` (výchozí `true`; `false`
u mapy, jejíž hodnoty jsou „použité“ vždy — vlastní firma, D78: návrh
„nepoužito“ z ní nevzniká, § 5), `createInputs` (vstupy založení, D127 —
níže). Cílová tabulka musí existovat, mít
`exchangeKey` a **umět nést původ záznamu** (`source_kind` + `source_ref`
v kontraktním tvaru, D70 — `RecordLineage::has()`) — hlídá
`MapDefinitionRules::violations()`, bez splnění obnova neproběhne. Totéž má
volat test konektoru. Původ dnes nesou fiskální roky a měsíce, účty,
střediska, vlastní bankovní účty, osoby a jejich adresy, registrace DPH,
položky a doklady; další tabulka ho dostane s oblastí, která ji začne
plnit.

**Oblast mapy** (`area`, D67): id oblasti plánu převodu, kterou mapa plní
(§ 6a); `null` = id mapy (`MapDefinition::areaId()`). `MapDefinitionRules`
dostávají plán a hlídají, že oblast v plánu je, že má stejnou cílovou
tabulku jako mapa a že na jednu oblast připadá **nejvýš jedna mapa**
konektoru. Dvě oblasti smějí mít tutéž cílovou tabulku (vlastní firma
a později osoby): každá vidí jen řádky s původem položek **své** mapy
(D79, § 6a). Mapa oblasti nesmí mít `skip` jako výchozí politiku — vynechání
je rozhodnutí člověka (způsob oblasti „nepřevádí se“), ne výchozí stav.
Příznak `optional` na mapě zanikl: volitelnost je vlastnost oblasti v plánu.

**Mapa pro oblast, kterou plán zdroje dat nemá** (D125): konektor neví,
které moduly zdroj dat má — krok plánu může přidávat modul, který je
vypnutý (§ 6a → Kroky z modulů). Taková mapa **není chyba konektoru**:
pravidlo „oblast v plánu je“ se na ni nevztahuje a obnova ji přeskočí se
řádkem v souhrnu (§ 5). **Cílovou tabulku takové mapy zdroj dat mít
nemusí** — typicky ji nese týž vypnutý modul jako krok plánu, takže
„neznámá tabulka“ je porušení jen u mapy, jejíž oblast plán má. Ostatní
pravidla mapy platí dál: jedinečné id, a pokud tabulka ve zdroji dat je,
i přirozený klíč a původ záznamu. Totéž platí pro
záznamy (`RecordSource`, § 6b) a návrh způsobu oblasti (`AreaModeSource`).
Co do plánu zdroje dat patří, říká jen `Connector\PlanScope`. Překlep v id
oblasti tak chybou není — hlídá ho test konektoru proti plánu se zapnutými
moduly a řádek souhrnu obnovy.

**Vstupy založení** (`createInputs`, D127): sloupce cílové tabulky, které
zdroj **nemá** a při rozhodnutí „založit“ je doplní člověk — seznam
`Connector\CreateInput(column, required)`. Hodnoty jsou součást rozhodnutí
položky (§ 6 → Vstupy založení), ne hodnot konektoru. Pravidla
(`Connector\CreateInputRules`, volá je `MapDefinitionRules`; porušení je
chyba konektoru):

- vstupy smí mít jen mapa s `canCreate`,
- sloupec v cílové tabulce existuje, je vyjmenovaný nejvýš jednou a není
  `id`, přirozený klíč, sloupec původu ani sloupec stromu oblasti,
- sloupec je **enum** (`enumString` / `enumInt` s `cfgItem`), nebo
  **odkaz** (`reference` na tabulku s `exchangeKey`); jiný typ je chyba,
- tabulka odkazu patří oblasti z `references` oblasti mapy (D104) — stejné
  pravidlo jako u odkazů v hodnotách.

Sloupec vstupu konektor **dodat nesmí**: `createValues` s takovým sloupcem
je porušení pravidel obnovy (`CreateInputRules::valueViolations()`, § 5).
Návrh hodnoty vstupu konektorem zatím není.

**`SourceValue`**:

| Pole | Význam |
|------|--------|
| `key` | klíč hodnoty ve zdroji, do 100 znaků, v mapě unikátní (porovnává se binárně). U hodnoty, kterou jde založit v cíli, **nejvýš 60 znaků** — klíč se zapisuje jako `source_ref` založeného záznamu |
| `label` | popis pro člověka, např. `518100 — Ostatní služby` |
| `stats` | `SourceStats`: `count`, `amount`, `firstUse`, `lastUse` **v období**; `countTotal`, `lastUseTotal` za celou historii |
| `sameCodeCandidate` | hodnota přirozeného klíče cíle, kterou by měl stejný kód, nebo `null` |
| `createValues` | hodnoty sloupců cílové tabulky pro „založit v cíli“ včetně sloupce přirozeného klíče; jen u map s `canCreate` |
| `createChildren` | **závislé záznamy** hodnoty (etapa 3b): `tabulka → [{key, values}]` — řádky závislých tabulek oblasti, které se zakládají a srovnávají s nadřazeným záznamem (měsíce fiskálního roku). Jen s `createValues` |
| `createBlocked` | text pro člověka, **proč hodnotu založit nejde**, přestože by měla (rok s neúplnými měsíci). Pak jsou `createValues` i `createChildren` `null` |
| `createArchived` | **založit v archivu** (D142): zdroj hodnotu vede v archivu — Převést záznam založí, přesune do archivu a drží ho tam (§ 6a). Jen s `createValues`; s `createBlocked` je to `InvalidArgumentException`. Cílová tabulka mapy musí mít stav archivu (§ 5) |

**Závislé záznamy** (`createChildren`, § 6a). Konstruktor `SourceValue`
hlídá tvar, `Connector\SourceChildrenRules` proti plánu a definicím tabulek
a obnova map jedinečnost klíčů; porušení je `LogicException` obnovy:

- tabulka musí být závislou tabulkou oblasti mapy (`children` v plánu),
- `key` řádku má 1–60 znaků a je **jedinečný v tabulce přes celou mapu** —
  stane se `source_ref` řádku,
- `values` jsou sloupce závislé tabulky **bez** `id`, sloupce vazby na
  nadřazený záznam (`foreignKey`) a sloupců původu — ty doplní převodník,
- hodnoty v kanonickém tvaru, jak je uloží Document třída tabulky (datum
  `Y-m-d`), jinak Převést skončí nálezem `convert.unsettled`,
- pořadí řádků je pořadí založení.

**Odkaz na jiný záznam** (D102, `Connector\ValueReference`). Hodnota
sloupce v `createValues` i ve `values` závislého řádku smí být místo
skaláru **odkaz** — pole v jednom ze dvou tvarů:

| Tvar | Význam |
|------|--------|
| `{"ref": "@klíč"}` / `{"ref": "@sloupec:hodnota"}` | záznam podle přirozeného klíče cílové tabulky sloupce — gramatika `ReferenceValue`, hledá `ReferenceResolver` |
| `{"map": "<id mapy>", "key": "<klíč položky>"}` | záznam, na který se **převedla položka jiné mapy** téhož zdroje převodu — podle rozhodnutí člověka v té mapě |

Id v cíli konektor neposílá nikdy — nezná ho a přestavba ho změní.
Odkaz se na id vyhodnotí až při čtení plánu převodu (§ 6a) a **nikam se
neukládá**: změna rozhodnutí v odkazované mapě je při dalším Převést
aktualizace řádku. Tvar hlídá konstruktor `SourceValue` — pole v jiném
tvaru je `InvalidArgumentException` (jiné klíče, `ref` bez `@`, mapa mimo
vzor id, prázdný nebo příliš dlouhý klíč). Co bez plánu a definic tabulek
říct nejde, hlídá obnova map (`Connector\SourceReferenceRules`, § 5).

**Nadřazený záznam téže mapy** (D123). Ve **sloupci stromu** oblasti
(`treeColumn` v plánu, § 6a → Oblast se stromem) smí odkaz mířit do
**vlastní** mapy — `{"map": "places", "key": "<klíč nadřazené položky>"}` —
nebo `{"ref": "@…"}` do vlastní tabulky. Kořen sloupec nenese. Klíče
konektor dodává jedinečné v celé mapě, i když je v cíli kód jedinečný jen
mezi sourozenci: přirozený klíč tabulky je pro převod klíč celé tabulky
(místa — D122). Pořadí hodnot na stromu nezáleží, nadřazené před
podřízenými seřadí Převést.

**`ImportPeriod`** = od začátku prvního převáděného roku do data snímku;
bez zvoleného roku celá historie (`from === null`).

### Volitelné rozhraní — obraty účtů (D43)

Konektor, který umí dodat obraty účtů zdroje, implementuje vedle
`ImportConnector` rozhraní `Connector\AccountTurnoverSource`. Podporuje tím
[převodní můstek účtů](#převodní-můstek-účtů-d43) (§ 7); konektor bez
rozhraní se v můstku jen ohlásí.

| Metoda | Vrací |
|--------|-------|
| `accountsMapId()` | id mapy konektoru, jejíž klíče jsou účty obratů. Nesmí záviset na snímku |
| `accountTurnovers(RawSnapshotReader, dateFrom, dateTo)` | `iterable<AccountTurnover>` — obraty účtů v intervalu dat včetně obou krajů |

**`AccountTurnover`**: `key` (klíč účtu ve zdroji — **tentýž**, jaký
konektor dává `SourceValue::$key` hodnotám mapy účtů), `debit`, `credit`
a `count` (počet řádků deníku).

- Nejvýš jeden záznam na účet; účet bez pohybu v intervalu se nevrací.
- **Sčítá databáze**, ne PHP — jeden agregační dotaz na interval.
- Interval nesouvisí s převáděným obdobím (`ImportPeriod`): dává ho období
  zvolené v reportu.
- `accountsMapId()` musí jmenovat některou z map konektoru — hlídá
  `MapDefinitionRules::violations()`, bez splnění neproběhne ani obnova map.

### Volitelné rozhraní — nabídka přenosů (D51)

Konektor, jehož zdroj umí snímek dodat automaticky, implementuje vedle
`ImportConnector` rozhraní `Connector\TransportOffering`
([raw-layer.md](raw-layer.md) kap. 13):

| Metoda | Vrací |
|--------|-------|
| `transports()` | `list<TransportOffer>` — přenosy, které zdroj podporuje. Nesmí záviset na snímku ani na zdroji dat |

**`TransportOffer`**: `type` (druh přenosu z registru `importTransports`,
`[a-z][a-zA-Z0-9]*`) a `params` (parametry, které vykládá přenos).

- Pro `sshGateway` je parametrem `profile` — absolutní cesta k profilu
  baliče. Konektor ji staví ze svého adresáře (`__DIR__`), profil tak žije
  u konektoru v privátním modulu.
- Zdroj dat si při párování (`shpd-ds raw-source set`) vybírá **jen
  z nabídky**. Přenos mimo ni neprojde, ani když je registrovaný.
- Konektor bez rozhraní podporuje jen ruční načtení (`shpd-ds raw-load`).
- Nejvýš jedna položka na druh přenosu; platí první.

### Volitelné rozhraní — návrhy parametrů zdroje dat (D73)

Konektor, který umí ze zdroje vyčíst parametry zdroje dat (vrstva C —
začátek fiskálního roku, domácí měna, agenda DPH), implementuje vedle
`ImportConnector` rozhraní `Connector\SettingsSource`. Bez něj jde oblast
**Parametry zdroje dat** (§ 6a) plnit jen ručně.

| Metoda | Vrací |
|--------|-------|
| `settingProposals(RawSnapshotReader, ImportPeriod)` | `list<SettingProposal>` — návrhy hodnot parametrů z aktivního snímku pro převáděné období |

**`SettingProposal`**: `key` (klíč vrstvy C), `value` (skalár, jak ho zdroj
dává) a `reason` (věta pro člověka, odkud hodnota je — „appOptions:
accountingFirstMonth = 4“).

- **Návrh se nikam neukládá** — počítá se při každém čtení stavu plánu,
  metoda proto musí být levná: konfigurační soubor snímku
  (`RawSnapshotReader::configJson()`, [raw-layer.md](raw-layer.md) kap. 3),
  nejvýš pár dotazů do surové vrstvy.
- **Období** dostává konektor to, které platí pro doklady
  (`ImportPeriod::ofRecords()` — od začátku prvního převáděného roku do
  konce snímku; když se doklady nepřevádějí, používané období, § 4).
  Hodnota, která se ve zdroji v čase mění (měna fiskálního
  roku, plátcovství DPH), se navrhuje podle prvního převáděného roku, ne
  podle celé historie. Bez zvoleného roku je období celá historie a co na
  prvním roce stojí, konektor nenavrhne.
- Parametr, pro který zdroj nic nemá, konektor **nenavrhne**. Hodnotu,
  která neprojde validací Nastavení, nevyhazuje — plán převodu ji ukáže
  jako blokovanou s hláškou validace.
- Pravidla `Connector\SettingsSourceRules`: klíč jen z oblastí `settings`
  plánu (i těch, které zdroj dat kvůli modulům nevidí), nejvýš jednou,
  neprázdný důvod. Porušení je chyba konektoru (`LogicException` při čtení
  návrhů), ne nález.
- Konfigurační soubor, který nejde přečíst (`RawSnapshotUnavailable` —
  neplatný JSON, soubor z manifestu na disku chybí), nechá oblast
  neaktuální; jiná výjimka konektoru se zaloguje a dopadne stejně.
- Které soubory snímek nese, říká profil baliče (`configFiles`), tedy
  konektor sám — a odpovídá za to, že v nich není tajemství.

### Volitelné rozhraní — návrh způsobu oblasti (D82)

Konektor, který ze zdroje pozná, jestli se **volitelná** oblast vůbec
používá (střediska bez jediného dokladu), implementuje vedle
`ImportConnector` rozhraní `Connector\AreaModeSource`:

| Metoda | Vrací |
|--------|-------|
| `areaModeProposals(RawSnapshotReader, ImportPeriod)` | `list<AreaModeProposal>` — navržený způsob oblastí pro převáděné období |

**`AreaModeProposal`**: `area` (id oblasti plánu), `mode`
(`AreaMode::Source`, nebo `AreaMode::Skip`) a `reason` (věta pro člověka,
o co se návrh opírá — „V převáděném období nemá středisko žádný doklad.“).

- Návrh se opírá o použití, a to je drahé počítat při každém čtení stavu
  plánu. Počítá se proto jen při **celé obnově map** (§ 5) z téhož snímku
  a období jako statistiky položek a **ukládá se** do evidence oblastí
  (`proposed_mode`, `proposed_reason`, § 6a) — na rozdíl od návrhů
  parametrů.
- Pravidla `Connector\AreaModeSourceRules`: oblast je v plánu zdroje dat
  a je **volitelná**; způsob je `source`, nebo `skip`, a `source` jen
  tehdy, když oblast způsob „ze zdroje“ má (`PlanArea::allowsSourceMode()`,
  D137) a konektor má její mapu; každá oblast nejvýš jednou; důvod
  neprázdný, nejvýš 250 znaků. Porušení je `LogicException` obnovy map —
  dřív, než se cokoli zapíše.
- Oblast, ke které zdroj nic říct neumí, konektor **nenavrhne**. Konektor
  bez rozhraní nenavrhuje nic a dřívější návrhy obnova vymaže.
- **Návrh se nikdy nezapíše sám.** Způsob volí člověk akcí Způsob, kde je
  návrh výchozí hodnotou; Převzít úvodní nastavení ani Převést vše ho
  nepoužijí.

## 3. Tabulky

Všechny `adminOnly`, `systemManaged` a v `keepOnReset`. Mapy a položky mimo
formulář zapisuje jen `Maps\MapStore`, evidenci oblastí
(`imports_core_areas`, § 6a) jen `Areas\AreaStore`.

**`imports_core_maps`** — unikátní (`source`, `map_id`):

| Sloupec | Obsah |
|---------|-------|
| `source`, `map_id`, `target_table` | zdroj převodu, id mapy v konektoru, cílová tabulka |
| `area` | id oblasti plánu, kterou mapa plní (systémový; plní `MapStore::ensureMap()` z definice konektoru). Vazba mapa ↔ oblast je tak čisté SQL — zámek položek ani hromadná schválení konektor nepotřebují |
| `policy` | politika pro hodnoty bez schváleného cíle (níže); **volí člověk** |
| `default_target` | výchozí cíl politiky `default`, reference `@klíč`; **volí člověk** |
| `period_from` | začátek období, za které je spočítaná statistika (`NULL` = celá historie) |
| `refreshed_at` | čas poslední obnovy |
| `merge_ok` | JSON `{cíl: [klíče položek]}` — skupiny položek mířících na jeden cíl, které člověk nechal sloučené (#225 D13, § 6 → Sloučené cíle). **Rozhodnutí člověka**: obnova map sloupec nemění, Začít od začátku ho smaže s mapou. Klíče položek jsou v něm proto, aby se upozornění vrátilo, až do skupiny přibude další |

**`imports_core_map_entries`** — unikátní (`map`, `source_key`):

| Sloupec | Obsah |
|---------|-------|
| `source_key`, `source_label` | klíč a popis hodnoty ve zdroji |
| `stats` | JSON `SourceStats::toArray()` |
| `used_in_period`, `present` | použito v používaném období (§ 4); je v aktivním snímku |
| `need_count` | „Použito u“ — kolik položek převáděných oblastí na položku odkazuje (#225 D9). Odvozená hodnota, počítá ji `NeededEntries` spolu s `need`; `NULL`, kde se potřeba z odkazů nepočítá (zdroj bez rozsahu, mapa potřebná celá) |
| `need` | potřebuje převod rozhodnutí položky? 0 = vybraný rozsah ji nepotřebuje, 1 = odkazuje na ni jen něco, co smí vzniknout i bez ní, 2 = potřebná (výchozí). **Odvozená hodnota** — počítá a zapisuje ji jen `Maps\NeededEntries` (§ 6a → Rozsah převodu); nikdy se podle ní nemaže ani nemění rozhodnutí |
| `action` | `map` / `create` / `skip`; `NULL` u nezmapované položky. Schválené „založit“ zůstává `create` (D68) |
| `target_ref` | cíl akce `map`, reference `@klíč`; u `create` prázdný — záznam se dohledá podle původu |
| `state` | `unmapped` / `proposed` / `approved` |
| `proposed_by` | `sameCode` / `filledIn` (hodnota doplněná u odkazujících záznamů, #225 D15) / `sameType` (jediný záznam se stejnou hodnotou sloupce, #225 D18) / `samePrefix` (jediný záznam pod předponou klíče, #225 D5) / `unused` / `create` / `ai` / `user` / `firstYear` (rozhodnutí odvozené z prvního převáděného roku, § 5) |
| `reason` | volný text důvodu (AI); heuristiky ho nechávají prázdný |
| `same_code_candidate`, `create_values` | podklady návrhů z poslední obnovy |
| `create_children` | JSON závislých záznamů z poslední obnovy (`tabulka → [{key, values}]`); jen s `create_values`, tabulka bez řádků se neukládá |
| `create_blocked` | text konektoru, proč hodnotu založit nejde (do 200 znaků) |
| `create_archived` | příznak „založit v archivu“ z poslední obnovy (D142, `SourceValue::$createArchived`); výchozí 0 |
| `create_inputs` | JSON vstupů založení (D127): objekt sloupec → hodnota, jen vyplněné — enum klíčem cfgItem sloupce, odkaz řetězcem `"@klíč"`. **Rozhodnutí člověka**: obnova map sloupec nečte ani nepíše; čte a skládá ho jen `Maps\CreateInputs` |
| `create_key` | klíč, pod kterým se má záznam založit, když ho člověk při řešení konfliktu změnil (#225 D12, § 6 → Řešení konfliktu klíče); `NULL` = klíč z `create_values`. **Rozhodnutí člověka**: obnova map ho nečte ani nepíše, přežije přestavbu, maže ho každé jiné rozhodnutí položky. Do hodnot pro založení ho dosazuje jen `AreaDiffReader::read()` |
| `approved_by`, `approved_at` | kdo a kdy schválil |

Na zdroji převodu (`imports_core_sources`) přibyly `first_fiscal_year` (klíč
roku ve zdroji) a `convert_from` (začátek toho roku, dopočítává se) a s
rozsahem převodu (#225 D6) `scope` (JSON seznam vybraných voleb a doplňků
plánu; `NULL` = rozsah nikdo nevybral a převádí se celý plán) a
`usage_from` (začátek roku, od kterého se osoby a položky berou jako
používané; `NULL` = celá historie). Rozsah a obě data čte jen
`Areas\Scope\SourceScope`, zapisuje `RawRegistry` a o hodnotách rozhoduje
jen `Areas\Scope\ScopeSetup` (§ 6a → Rozsah převodu). Sloupec
`scope_added` (JSON seznam id oblastí, #225 D14) drží oblasti, které
změna rozsahu přidala a ještě nejsou hotové — jen pro hlášku stránky
(§ 6a → Po změně rozsahu), na převod vliv nemá.

Stavy, akce, politiky a navrhovatelé jsou enumy `Maps\MapPolicy`,
`EntryAction`, `EntryState`, `EntryProposer` s texty v cfgItemech
`imports.core.mapPolicies` / `entryActions` / `entryStates` /
`entryProposers`.

### Politika mapy

| Hodnota | Význam |
|---------|--------|
| `block` | nezmapovaná hodnota se nepřevede a jde do protokolu |
| `skip` | mapa se nepřevádí vůbec („dimenzi nepoužívat“, D33). U mapy oblasti ji drží **způsob oblasti** „nepřevádí se“ (§ 6a): formulář mapy ji nenabízí a `MapDocument` změnu na `skip` i ze `skip` odmítne |
| `default` | nezmapovaná hodnota jde na výchozí cíl |
| `same` | stejný kód, pokud v cíli existuje |

Řádek mapy dostane při založení `defaultPolicy` konektoru — mapa oblasti
se způsobem „nepřevádí se“ rovnou `skip`. Pak ji obnova **nemění**.

## 4. Převáděné období

První převáděný rok se volí akcí **Úvodní nastavení** na zdroji převodu
(§ 7) z roků, které vrátí `fiscalYears()` konektoru, každý s počtem dokladů.
Akce rok uloží, dopočte `convert_from` a ve stejné transakci obnoví mapy —
statistika a návrhy se přepočítají na nové období.

Pro ruční úpravu zůstává formulář zdroje: `Maps\SourceDocument` rok ověří,
dopočte `convert_from` a obnovu map spustí po uložení. Když se ta nepovede
(zdroj bez snímku), uložení platí a Další krok řekne „Obnovit mapy“
(`period_from` mapy ≠ `convert_from` zdroje).

Dokud rok zvolený není, počítá se za celou historii a dalším krokem přehledu
je úvodní nastavení.

### Dvě období (#225 D6)

Zdroj s **vybraným rozsahem** (§ 6a → Rozsah převodu) má dvě data, každé
pro něco jiného:

| Sloupec | Platí pro | Období |
|---------|-----------|--------|
| `convert_from` | doklady a fiskální roky — první převáděný rok | `ImportPeriod::ofRecords()`: záznamy oblasti záznamů, návrhy parametrů zdroje dat; rozhodnutí oblasti fiskálních roků |
| `usage_from` | osoby a položky — od kdy jsou „používané“ | `ImportPeriod::ofUsage()`: statistika a návrhy map (`used_in_period`, návrh „nepoužito“ a „založit“), návrhy způsobu oblastí, aktuálnost mapy (`period_from`) |

Bez Dokladů v rozsahu zdroj **první rok nemá** (průvodce Co chci převést
pole prvního roku neukazuje, formulář zdroje rok odmítne) a období záznamů je používané
období. S Doklady nesmí používané období začínat **po** prvním roce —
osobě z převáděného dokladu by chyběl návrh; výslovnou volbu služba
odmítne (`SourceScope::usageStartsTooLate()`), dosavadní začátek se
s dřívějším prvním rokem posune. Z řádku zdroje období skládají jen ty
dvě metody `ImportPeriod`.

**`$period->from` není první převáděný rok.** Konektor dostává
v `sourceValues()` používané období; o položkách fiskálních roků rozhoduje
první rok, který obnova map předává pravidlu `FirstYearDecisions` zvlášť.

Zdroj, kterému rozsah **nikdo nevybral** (`scope = NULL`, převod
rozpracovaný před #225), se chová jako dřív: v rozsahu je celý plán
a používané období začíná prvním převáděným rokem (`usage_from` se nečte).

## 5. Obnova map

Služba `Maps\MapRefresher`, příkaz `shpd-ds import-maps-refresh <kód>
[--map=<id>] [--json]` ([cli.md](cli.md)) a akce záznamu **Obnovit mapy** na
zdroji převodu. Běží synchronně.

1. Bez aktivního snímku skončí `RawSnapshotUnavailable`, bez konektoru
   `ConnectorMissing`, s porušenými pravidly definic map nebo návrhů
   způsobu oblastí `LogicException` a se společným klíčem dvou map nad
   jednou tabulkou `MapKeyCollision` (níže) — dřív, než se cokoli zapíše.
2. Pro každou mapu konektoru, jejíž oblast plán zdroje dat má, založí nebo
   srovná řádek mapy. **Mapu pro oblast mimo plán přeskočí** (D125,
   `Connector\PlanScope`) — dřív než kontrolu společných klíčů a než by jí
   založila řádek; uložené položky dříve obnovené mapy (modul se vypnul)
   nemění ani nemaže. `--map <přeskočená>` skončí výsledkem jen
   s přeskočením, ne chybou.
3. Projde `sourceValues()`:
   - nová hodnota → nová položka s návrhem,
   - existující → aktualizuje popis, statistiku, `used_in_period`,
     podklady návrhů a `present = 1`,
   - **rozhodnutí se nepřepisuje** (`ProposalRules::isDecided()`): položka
     ve stavu `approved` a položka s `proposed_by` `user` nebo `ai` —
     s výjimkou map, o jejichž položkách rozhoduje první převáděný rok
     (níže),
   - **schválené „stejný kód“ bez cíle se vrací** (#195 D153,
     `ProposalRules::isStaleSameCode()`): položka `approved` / `map`
     s `proposed_by` `sameCode`, jejíž cíl v cílové tabulce není —
     jediné pravidlo `TargetTables::targetMissingCondition()` (§ 6a),
     jeden dotaz na mapu (`MapStore::targetMissingIds()`) —, dostane
     návrh znovu jako nerozhodnutá (`approved_by` a `approved_at` se
     vymažou; „stejný kód“ na zmizelý cíl znovu nevznikne, kandidát se
     hledá týmž pravidlem). **Čtyři výjimky:** mapa zamčené oblasti,
     oblast ve způsobu „výchozí Shipardu“ (výchozí řádky vznikají až
     Převést), mapa s rozhodnutími z prvního roku a fáze `maps`
     přestavby (`MapRefresher::refresh(…, revertStaleSameCode: false)`
     v `ImportRebuildCommand` — po resetu by cíl chyběl každé položce,
     nález ukáže fáze `convert`, § 8). Rozhodnutí člověka (`user`) a AI
     se bez cíle nevrací — hlásí je plán oblasti (§ 6a). Položka mimo
     snímek se nepřepočítává, tedy ani nevrací. Počet nese výsledek
     (`revertedSameCode`) a souhrn obnovy větou `refresh.revertedSameCode`
     („Schválených „stejný kód“ vrácených k rozhodnutí: N — jejich cíl
     v datech není.“, `RefreshResult::revertedLines()`) všude, kde je
     `skippedLines()`,
   - položka, která ve snímku chybí → `present = 0`. Nemaže se.
4. Mapa s politikou `skip` se obnovuje také, jen bez návrhů.
5. **Celá** obnova (bez `--map`) uloží návrhy způsobu volitelných oblastí
   od konektoru (`AreaModeSource`, § 2) přes `AreaStore::setModeProposals()`:
   navržené oblasti dostanou způsob a důvod, ostatním se návrh vymaže;
   zapisují se jen řádky, které se mění. Způsob oblasti se nemění. Obnova
   jedné mapy návrhy nepočítá ani nemaže.
6. Výsledek (`RefreshResult`) nese po mapách počty nových, aktualizovaných
   a zmizelých položek a rozpad všech položek podle stavu a akce, u celé
   obnovy i počet oblastí s návrhem způsobu (`areaModeProposals`),
   a přeskočené mapy (`skipped`: `{map, area}`). Souhrn obnovy je vypíše
   všude stejnou větou (`RefreshResult::skippedLines()`, text
   `refresh.skipped`: „Přeskočeno: mapa … — oblast … plán zdroje dat
   nemá.“) — příkaz `import-maps-refresh`, akce Obnovit mapy, průvodce
   Co chci převést a `import-scope`, `raw-fetch` i `import-rebuild`.

**Plán je povinný.** `MapRefresher` i služba rozsahu `ScopeSetup` dostávají plán převodu
zdroje dat (`ConversionPlan::forDataSource()`, továrna
`MapRefresher::forDataSource()`), nikdy záložní soubor doplňku — v něm
kroky modulů nejsou a jejich mapy by se tiše přeskakovaly.

**Pravidla odkazů** (D104, `Connector\SourceReferenceRules`, čistá
funkce): každou hodnotu mapy obnova zkontroluje proti plánu a definicím
tabulek — pro `createValues` i řádky `createChildren`. Porušení je chyba
konektoru: `LogicException` se jménem mapy a prvními pěti porušeními,
zápis **té mapy** se vrátí (mapy obnovené před ní zůstávají, jako
u `SourceChildrenRules`).

- sloupec s odkazem má v definici tabulky `reference` a není to sloupec
  přirozeného klíče,
- tvar `ref`: tabulka, na kterou sloupec odkazuje, je tabulkou některé
  oblasti z `references` oblasti mapy (§ 6a),
- tvar `map`: mapa je mapou konektoru, její oblast je v `references`
  oblasti mapy a její cílová tabulka je tabulkou, na kterou sloupec
  odkazuje,
- **sloupec stromu** oblasti (`treeColumn`, D123) smí v `createValues`
  odkazovat i do mapy a tabulky **vlastní** oblasti; v jiném sloupci a
  v závislých řádcích je odkaz do vlastní oblasti porušení jako dřív,
- odkaz v hodnotě mapy, která do plánu nepatří, je porušení (obnova
  takovou mapu přeskakuje dřív, D125 — pravidlo platí pro test konektoru),
- **sloupec vstupu založení** (`createInputs`, D127) hodnota nést nesmí
  — doplňuje ho člověk (`CreateInputRules::valueViolations()`),
- **sloupec, který tabulka ve zdroji dat nemá** (rozšíření vypnutého
  modulu), porušení není — hodnota i s odkazem se při čtení plánu převodu
  vynechá.

**Pravidlo archivu** (D142, `Connector\SourceArchiveRules`): hodnota
s `createArchived` smí být jen v mapě nad tabulkou, jejíž sada stavů má
skupinu pohledů `archive` — jinak by ji Převést nemělo kam přesunout.
Porušení je stejná chyba konektoru jako u odkazů (`LogicException`, zápis
té mapy se vrátí). Sadu stavů čte obnova z konfigurace zdroje dat, a jen
když mapa takovou hodnotu má. Změna příznaku mezi obnovami je změna
hodnoty jako změna `create_values` — položku aktualizuje, rozhodnutí
nemění.

Každá mapa se zapisuje ve vlastní transakci. Druhá obnova nad stejným
snímkem nic nezapisuje (ani čas změny položek). Obnova běží i nad mapou
zamčené oblasti (§ 6a) — zapisuje mimo dokument a smí přinést nové položky.

Jednorázově obnova vrací položky, které schválení „založit“ před D68
přepsalo na `map` s cílem (`MapStore::revertLegacyCreates()`), zpět na
schválené `create` bez cíle. Po etapě 3a se volání smaže.

### Stejný klíč ve dvou mapách (D93)

Oblast páruje řádky cíle podle původu položek **své** mapy (§ 6a, D79).
Stejný klíč ve dvou mapách nad jednou cílovou tabulkou by týž řádek
přisoudil dvěma oblastem — konektor ho proto dodat nesmí (mapa osob nenese
vlastní firmu) a obnova s takovou kolizí **nic nezapíše**:

- **Celá obnova** načte hodnoty map, které sdílejí cílovou tabulku,
  předem a porovná jejich klíče mezi sebou. Porovnávají se **hodnoty, které
  konektor právě dodal** — uložené položky ne.
- **Obnova jedné mapy** (`--map`) porovná její nové klíče s **uloženými
  položkami** ostatních map nad stejnou tabulkou, včetně položek mimo
  snímek (`present = 0` — mapa položky nemaže;
  `MapStore::keysOfOtherMaps()`). Ostatní mapy se mezi sebou neporovnávají.
  Rozdíl proti celé obnově: klíč, který v jiné mapě zůstal jen jako
  zmizelá položka, celá obnova projde, obnova jedné mapy odmítne.
- Mapy nad **různými** tabulkami stejný klíč mít smějí (středisko
  i osoba se stejným kódem).
- Klíče se porovnávají přesně jako sloupec `source_key` (binární
  collation).

Čistý výpočet je `Maps\MapKeyCollisions::find()` (dvojice map nad tabulkou,
nejvýš pět klíčů a jejich počet), výjimka `Maps\MapKeyCollision`
(`\LogicException`) nese kolize a umí je říct jazykem správce
(`describe()`, text `refresh.keyCollision`): „Konektor dodal hodnotu … do
map A i B nad stejnou tabulkou … — to je chyba konektoru.“ Akce **Obnovit
mapy** a **Úvodní nastavení** ji ukážou jako chybu formuláře, příkaz
skončí chybou.

### Rozhodnutí z prvního převáděného roku

Oblast s `"decisions": "firstYear"` v plánu (§ 6a — dnes fiskální roky)
člověk po položkách neschvaluje. Položkám její mapy **zapisuje rozhodnutí
obnova** podle `Maps\FirstYearDecisions` — čistá funkce nad klíčem položky,
`fiscalYears()` konektoru a `convert_from` zdroje:

| Položka | Rozhodnutí |
|---------|------------|
| rok, jehož začátek ≥ `convert_from` | schválené `create` |
| dřívější rok | schválené `skip` |
| klíč, který `fiscalYears()` nezná | schválené `skip` |
| první rok není zvolený | `unmapped` — oblast je `toDecide`, Další krok radí Úvodní nastavení |

- Navrhovatel je `firstYear`; `approved_by` a `approved_at` zůstávají
  prázdné — nikdo je neschválil.
- Platí i pro položku, která ve snímku chybí, a **přepíše dřívější
  rozhodnutí člověka**.
- Rok se schváleným `create`, kterému konektor dal `createBlocked`, je
  **nález** plánu převodu (§ 6a), ne tiché vynechání.
- **U zamčené oblasti se rozhodnutí nemění**; nová položka zůstane bez
  rozhodnutí.
- Počítá se při každé obnově — tedy i se změnou prvního roku (Úvodní
  nastavení, formulář zdroje), která obnovu spouští.

### Návrhy

Počítá `ProposalRules::propose()` pro položky bez rozhodnutí, při každé
obnově znovu a v tomto pořadí:

| Pořadí | Podmínka | Návrh |
|--------|----------|-------|
| 1 | hodnota není použitá v používaném období (§ 4) a mapa má `proposeUnused` | `skip`, navrhl `unused` |
| 2 | `sameCodeCandidate` v cílové tabulce existuje | `map` na `@kandidát`, navrhl `sameCode` |
| 3 | záznamy, které na položku odkazují, mají v cíli vyplněnou **stejnou** hodnotu a prázdný odkaz už neplatí (#225 D15, níže) | `map` na `@tu hodnotu`, navrhl `filledIn` |
| 4 | oblast mapy má `proposeByColumn`, „založit“ se v jejím způsobu nenavrhuje a hodnotu sloupce z hodnot založení má v cílové tabulce **právě jeden** živý záznam s vyplněnými sloupci `filled` (#225 D18, níže) | `map` na `@ten záznam`, navrhl `sameType` |
| 5 | oblast mapy má `proposeByPrefix`, „založit“ se v jejím způsobu nenavrhuje a pod předponou kandidáta je v cílové tabulce **právě jeden** živý záznam (#225 D5, níže) | `map` na `@ten záznam`, navrhl `samePrefix` |
| 6 | mapa má `proposeCreate`, konektor dodal `createValues` a oblast mapy „založit“ navrhuje (`PlanArea::proposesCreate()` — ne způsob „ručně“ ani „výchozí Shipardu“, § 6a, D86, D91) | `create`, navrhl `create` |
| 7 | jinak | `unmapped` |

**Návrh podle sloupce** (#225 D18, `Maps\ColumnProposals`). Oblast plánu
smí mít pravidlo `proposeByColumn` — jméno sloupce, nebo `{column,
filled?}`; dnes Druhy položek — `{column: "item_type", filled:
["system_code"]}`: starému typu položek, který nemá cíl „stejný kód“, se
navrhne **jediný výchozí druh téhož typu** (služba → druh Služby). Hodnotu
sloupce bere pravidlo z hodnot založení, které poslal konektor; kandidát je
živý záznam cílové tabulky (ne archiv, ne koš) se stejnou hodnotou, který
má vyplněné sloupce `filled` — „výchozí druh“ tak říká plán sloupcem
systémového kódu a doplněk o něm neví. Řádek s původem téže položky se
nepočítá a návrh vznikne **jen při jediném kandidátu**. Platí jen ve
způsobu, kde se „založit“ nenavrhuje (výchozí Shipardu, ručně) — ve
způsobu „ze zdroje“ má druh vzniknout. Kandidáty čte jeden dotaz na mapu
(`TargetTables::columnCandidates()`), totéž pravidlo používá zrušení
rozhodnutí položky; pravidla plánu hlídají, že oba sloupce tabulka má.
Důvod ve vieweru je „Jediný výchozí záznam téhož typu“.

**Návrh podle předpony klíče** (#225 D5, `Maps\PrefixProposals`). Oblast
plánu smí mít pravidlo `proposeByPrefix: {length, where?}`
(`Areas\PrefixRule`); dnes Účty — `{length: 3, where: {account_level:
4}}`: starému účtu, který pod stejným číslem ve výchozí osnově není, se
navrhne **jediný analytický účet pod jeho syntetikou** („Jediný účet pod
518“). Kandidát musí být delší než předpona (syntetický účet zdroje se
nenavrhuje), počítají se jen živé záznamy (ne archiv, ne koš) a řádek
s původem téže položky ne. Platí jen ve způsobu, kde se „založit“
nenavrhuje (výchozí Shipardu, ručně) — ve způsobu „ze zdroje“ má účet
vzniknout, ne splynout s jiným. Kandidáty čte jeden dotaz na mapu
(`TargetTables::prefixCandidates()`), totéž pravidlo používá zrušení
rozhodnutí položky. `samePrefix` je heuristika jako ostatní: obnova ho
přepočítává, dokud není schválený; schválený, jehož cíl zmizel, hlásí
nález „cíl neexistuje“ (pravidlo D153 pro „stejný kód“ se na něj
nevztahuje). Hromadné schválení: **Schválit návrhy** (§ 6) nebo po
druzích akce **Schválit návrhy „jediný účet pod syntetikou“** na mapě i na
zdroji (`ApproveSamePrefixAction`); filtr Navrhl ve vieweru Položky map.

**Návrh z hodnoty doplněné ručně** (#225 D15, `Maps\FilledInProposals`).
Bez Dokladů smí účet položky zůstat prázdný (`emptyReferences`, § 6a)
a člověk ho doplní na kartě Doplnit účty položek. Jakmile Doklady
přibudou, pravidlo přestane platit a rozhodnutí v mapě účtů by ručně
doplněný účet přepsalo. Obnova map proto u nerozhodnuté položky mapy
oblasti, na kterou míří `emptyReferences.to` jiné oblasti, zjistí hodnotu,
kterou mají záznamy odkazující oblasti v cíli:

- bere se jen oblast, jejíž pravidlo prázdného odkazu **už neplatí**
  (`FilledInProposals::referringAreas()` — `softReferences()` oblast
  neobsahuje); bez Dokladů se nenavrhuje nic a ruční hodnota zůstává;
- z položek map odkazující oblasti se vezmou odkazy `{map, key}` na tuto
  mapu ve sloupcích hlavního řádku (závislé řádky ne) a hodnota téhož
  sloupce u **živých** řádků cíle s původem položky; id se převede na
  přirozený klíč (`TargetTables::refOf()`);
- mají-li ji všechny vyplněné řádky **stejnou**, je to návrh
  (`targetFor()`); různé hodnoty návrh nedají a viewer řekne důvod
  „U položek jsou různé účty: …“ (`keysFor()` — počítá viewer, neukládá se);
- přesná shoda kódu má přednost, odhad z předpony ne — co člověk doplnil,
  je lepší podklad než jediný účet pod syntetikou.

`filledIn` je heuristika jako ostatní: obnova ho přepočítává, dokud není
schválený — tedy i po změně rozsahu, která obnovu spouští, ne po každém
výběru na kartě. Totéž pravidlo používá zrušení rozhodnutí položky.
Hromadné schválení: akce **Schválit návrhy „doplněno u položek“** na mapě
i na zdroji (`ApproveFilledInAction`).

Mapa s `proposeUnused: false` (vlastní firma, D78) krok 1 přeskakuje:
statistika se ukládá dál, jen z ní návrh nevzniká, a kandidát stejného
kódu se v cíli hledá i u nepoužité hodnoty.

Existenci kandidáta zjišťuje `ReferenceResolver`: právě jeden živý záznam;
nenalezený i nejednoznačný klíč znamená „neexistuje“. Kandidát, který je
řádkem s původem **téže položky** (záznam, který z ní převod sám založil),
se nepočítá — jinak by Zrušit rozhodnutí navrhlo převod na vlastní řádek,
který by Převést vzápětí archivovalo.

Důvod návrhu se **neukládá**. Viewer ho skládá z `proposed_by` a statistiky
v jazyce uživatele („Nepoužito v převáděném období (naposledy 05.11.2022)“).
Sloupec `reason` je pro volný text AI návrhů, které jsou zatím mimo rozsah.

## 6. Rozhodnutí člověka

Akce záznamu (`recordActions`, `admin: true`), služba `Maps\EntryDecisions`:

| Kde | Akce | Co udělá |
|-----|------|----------|
| položka | **Schválit** | návrh → `approved`, `approved_by`, `approved_at`. U `create` jen ověří, že založit půjde (níže) — nic nezakládá |
| položka | **Nepřevádět** | `action = skip`, `approved`, `proposed_by = user` |
| položka | **Zrušit rozhodnutí** | položka dostane návrh, jaký by jí dala obnova |
| položka | **Vyřešit konflikt** | jen u schváleného „založit“ s konfliktem klíče: jiný klíč / sloučit / nepřevádět (níže → Řešení konfliktu klíče, #225 D12) |
| položka | **Vybrat cíl** (`chooseTarget`) | výběr v řádku seznamu nebo dialog v detailu: „zmapovat“ na vybraný záznam, rovnou schválené (§ 7 → Výběr cíle v řádku) |
| položka | **Založit je zvlášť**, **Nechat sloučené** | pro celou skupinu položek mířících na týž cíl (níže → Sloučené cíle, #225 D13) |
| oblast, mapa, zdroj | **Schválit návrhy (N)** | všechny návrhy záložky „S návrhem“ najednou, potvrzení řekne po druzích, co se stane (níže → Schválit návrhy jedním tlačítkem, #225 D11) |
| mapa | **Schválit návrhy „stejný kód“ / „jediný účet pod syntetikou“ / „doplněno u položek“ / „nepoužito“ / „založit“** | hromadně; potvrzení ukáže počet. Jedna po druhé, chyba jedné ostatní nezastaví, souhrn chyb je ve výsledku |
| zdroj | **Schválit návrhy „stejný kód“ / „jediný účet pod syntetikou“ / „doplněno u položek“ / „nepoužito“ / „založit“** | totéž **napříč všemi mapami zdroje** (D40); potvrzení ukáže počet podle map, chyba nese i název mapy |
| zdroj | **Úvodní nastavení** | první převáděný rok a obnova map (§ 7) |
| zdroj | **Obnovit mapy** | `MapRefresher`; jen s konektorem a aktivním snímkem |
| zdroj | **Převést vše** | Převést pro všechny oblasti, které převést jdou (§ 6a) |
| oblast | **Způsob**, **Převést**, **Hotovo**, **Odemknout** | § 6a |

Hromadná schválení na mapě i na zdroji jsou **tytéž třídy**
(`Actions\ApproveProposalsAction` a potomci) deklarované nad oběma
tabulkami; rozsah říká tabulka záznamu. Na zdroji se vynechají mapy
s politikou `skip`, mapy s položkami jen ke čtení a položky, které
v aktivním snímku chybí (`MapStore::pendingBySource()`). Akce se nabízí,
jen když má co dělat.

**Položky jen ke čtení** má mapa ze dvou důvodů (`MapStore::readOnlyMaps()`
/ `readOnlyReason()` — jeden dotaz a plán převodu; zámek má přednost):

| Důvod | Kdy | Text |
|-------|-----|------|
| `locked` | oblast mapy je označená Hotovo (§ 6a) | `entry.locked` |
| `derived` | o položkách rozhoduje plán (`decisions`, § 5) — fiskální roky | `entry.derived`: „O převodu roků rozhoduje první převáděný rok (Úvodní nastavení).“ |

U takové mapy se akce položek nenabízejí a `EntryDecisions` je odmítne,
formulář položky zamyká `Maps\MapEntryLockProvider`
(`documentLockProviders` — chyba `_form` s kódem `locked`, formulář jde jen
zobrazit) a hromadná schválení mapu vynechají. Detail mapy i položky to
řekne upozorněním.

**Ruční cíl** se zadává ve formuláři položky (`Maps\MapEntryDocument`).
Změna akce nebo cíle položku rovnou schválí (`proposed_by = user`) — i akce
„založit“. Uložení beze změny rozhodnutí nemění. Reference se ověřuje
resolverem a **id se nepřijímá**.

Pole cíle je `select` s `allowCustom` — nabídka záznamů cílové tabulky jako
`@klíč` s popiskem, hledání psaním, klíč jde napsat i ručně. Lookup jádra
ukládá jen číselné id, proto tu není.

### Vstupy založení (D127)

Mapa smí jmenovat sloupce cílové tabulky, které zdroj nemá a při „založit“
je doplní člověk (`MapDefinition::$createInputs`, § 2). Hodnoty jsou
**součást rozhodnutí položky** — sloupec `create_inputs` (§ 3). Jediné
místo, které ví, jak se ukládají, kontrolují a jak z nich vznikají hodnoty
založení, je `Maps\CreateInputs`.

- **Formulář položky** má pod cílem pole na každý vstup mapy — enum jako
  výběr z číselníku sloupce, odkaz jako výběr záznamu odkazované tabulky
  s `allowCustom` (hodnota `@klíč`, jako cíl). Popisek je popisek sloupce
  cílové tabulky. Pole jsou **virtuální** (`_input_<sloupec>`,
  `MapEntryForm::virtualFields()` — [edit-forms.md](edit-forms.md)
  kap. 28): načtení formuláře sloupec rozloží, `MapEntryDocument` je
  v `beforeSave()` z dat vyjme a složí zpět. Pole se nabízejí, jen když jde
  položce „založit“ vybrat.
- **Validace** (`MapEntryDocument`, u akce „založit“): chybějící povinný
  vstup je chyba na jeho poli s kódem `input_required`, hodnota enumu mimo
  cfgItem `input_invalid`, vstup, který mapa nemá, `input_unknown`; odkaz
  se ověřuje resolverem jako cíl (`reference_not_found` …). Neposlané pole
  zůstává, prázdné nepovinný vstup maže. **Změna vstupu je rozhodnutí**
  (položku schválí, `proposed_by = user`). Jiná akce než „založit“ vstupy
  zahodí.
- **„Založit“ potřebuje definici mapy od konektoru**: bez konektoru vstupy
  ověřit nejdou a schválení i uložení se odmítne (`create.noConnector`,
  kód `create_unavailable`).
- **Schválení** (`EntryDecisions::approve()`): chybějící povinný vstup
  odmítne výjimkou `Maps\InputsMissing` (podtyp `DecisionRefused` se
  sloupci; text `create.inputMissing` — „Doplň u položky Měna — bez toho
  záznam založit nejde.“), hodnota, která přestala platit,
  `create.inputInvalid`.
- **Hromadná schválení** (na mapě, na zdroji i Převzít úvodní nastavení)
  položku bez povinného vstupu **přeskočí** a souhrn řekne kolik a proč
  (`Maps\SkippedInputs`, text `bulk.skippedInputs`: „Přeskočeno 1 — chybí
  Měna.“). Výsledek akce je pak varování.
- **Nepřevádět** a **Zrušit rozhodnutí** vstupy mažou. Změna způsobu
  oblasti, která schválená „založit“ vrací na návrh
  (`MapStore::revertApprovedCreates()`), je nechává.
- **Obnova map** sloupec nečte ani nepíše. Položky map jsou v
  `keepOnReset` — vstupy přežijí Přestavět z rozhodnutí a Převést pak záznam založí
  se stejnými hodnotami.
- **Schválené „založit“ bez povinného vstupu** (definice mapy vstup
  přidala později) **čeká na rozhodnutí** — pravidlo `Maps\PendingEntries`
  (predikát s příznakem `INPUT_MISSING`, podmínka SQL s povinnými vstupy
  podle map z `MapStore::requiredCreateInputs()`). Převést takový záznam
  nezaloží (§ 6a → Plán převodu oblasti).

### Založit v cíli (D35, D68)

Schválení návrhu `create` **nic nezakládá** — je to rozhodnutí. Položka
zůstává `action = create`, `state = approved`, bez `target_ref`. Záznam
založí až akce **Převést** nad oblastí mapy (§ 6a) a s položkou ho spojuje
**původ záznamu** (D70): `source_kind` = `import.<druh zdroje>`,
`source_ref` = klíč položky (`source_key`).

- V oblasti plněné ručně schválení „založit“ odmítne (`create.notBuilt`,
  § 6a, D86) — tam se z mapy nezakládá. Ve způsobu „výchozí Shipardu“
  schválit jde (D91): vlastní záznam navíc k výchozím datům.
- Schválení ověří jen, že založit půjde (`EntryDecisions::createProblem()`):
  konektor dodal `create_values` a klíč položky se vejde do `source_ref`
  (nejvýš 60 znaků, `create.keyTooLong`). Jinak schválení odmítne.
- Hodnoty původu dává převodník, ne `createValues` konektoru.
- Záznam, který v cíli už existoval, původ nedostává — patří dál lidem
  (D71). Schválené „založit“ na jeho klíč je **konflikt** plánu převodu;
  co s ním, nabídne akce Vyřešit konflikt (níže → Řešení konfliktu klíče).
- Dokud záznam nevznikl, ukazují ho čtenáři podle hodnot konektoru:
  seznam položek „<klíč> (založí se)“, převodní můstek název z
  `create_values` s dovětkem „(založí se)“. Po Převést berou popisek
  z řádku s původem (`TargetTables::lineageRows()` — jeden dotaz na
  stránku).
- Po přestavbě (§ 8) záznamy zmizí, rozhodnutí zůstanou — Převést je
  založí znovu se stejnými klíči.

### Schválit návrhy jedním tlačítkem (#225 D11)

Akce `Actions\ApproveProposedAction` schválí **přesně to, co je v záložce
„S návrhem“** (§ 7): položky ve snímku s návrhem a `need > 0` v mapách,
které jdou měnit. Počet v popisku tlačítka **Schválit návrhy (N)** je počet
té záložky. Jedna třída je deklarovaná pod třemi id — id akce záznamu musí
být v modulu jedinečné:

| Id | Tabulka | Rozsah |
|----|---------|--------|
| `approveProposed` | oblast | mapa oblasti |
| `approveMapProposed` | mapa | jedna mapa — tlačítko nad seznamem Položky map se zvolenou mapou |
| `approveAllProposed` | zdroj | všechny mapy zdroje |

- **Potvrzení říká, co se stane, po druzích návrhu** — „Převést na záznam
  se stejným kódem: 412. Na jediný účet pod stejnou syntetikou: 38.
  Nepřevádět, protože se od roku 2024 nepoužily: 96. Založit: 3.“ Texty
  jsou obecné (záznam, kód); text o účtech má jen návrh podle syntetiky,
  který jinde než u účtů není. Rok ve větě o nepoužitých je rok, od
  kterého mapa měří použití (`period_from`); bez něj věta rok nemá. Na
  zdroji je každá mapa na svém řádku („Střediska (4) — …“).
- **Co schválením zanikne** (#225 D20): závislé záznamy vznikají jen se
  záznamem, který převod zakládá — návrh „zmapovat“ hodnotě, která je ve
  zdroji má (pravidla účtování druhu položek), je nepřevede. Potvrzení to
  řekne za rozpisem větou z plánu oblasti (`warnLostChildren`,
  `Areas\LostChildrenWarning` — ICU s `{count}`, `{mode}` = název volby
  „ze zdroje“ a `{wizard}` = název průvodce): „U 3 druhů se nepřevedou
  jejich pravidla účtování. Zachováš je volbou Ze starého systému v Co
  chci převést.“ Počítají se jen položky, které se schválí
  (`MapStore::proposedMapsWithChildren()` — podmínka záložky „S návrhem“,
  akce „zmapovat“, neprázdné `create_children`); ve způsobu „ze zdroje“
  se věta neříká. Stejně nad oblastí, mapou i zdrojem. Dnes ji má oblast
  Druhy položek.
- Schvalovací smyčku sdílí s akcemi podle druhu návrhu (trait
  `ApprovesEntries`): položky jedna po druhé, chyba jedné ostatní
  nezastaví, položky bez povinného vstupu založení se přeskočí s počtem.
- **Rada pro oblast** má pro to dva případy
  (`AreaAdvice::ApproveProposals`, `Choose`; § 7 → Další krok) a počty
  dává `AreaStatus::proposalsToApprove()` a `offeredToChoose()` — nulové
  u zamčené oblasti, u odvozených rozhodnutí a dokud výchozí data nejsou
  doplněná (tam je první Převést).

Akce podle druhu návrhu (níže) zůstávají pro případ, že člověk chce
schválit jen jeden druh.

### Sloučené cíle (#225 D13)

Když víc starých hodnot míří na **týž cíl** (tři staré tržbové účty na
jeden účet výchozí osnovy), v cíli je po převodu nerozlišíš. Oblast plánu
s vlastností `warnMerge` na to nad seznamem Položky map upozorní:

- **Která položka do skupiny patří**, říká jen `Maps\MergedTargets` —
  položka ve snímku zmapovaná na cíl: schválená, nebo navržená a nabízená
  (`need > 0`). Tedy přesně to, co je v záložkách S návrhem a Vybrané;
  upozornění je v obou stejné, jen se zvolenou mapou a jen u odemčené
  oblasti. Skupina jsou aspoň dvě položky na jeden cíl.
- **`warnMerge`** je `true`, nebo `{notice}` s větou ve tvaru ICU
  (`{count}`, `{target}`) — věta o účtech („3 účty se sloučí do 602000
  Tržby z prodeje služeb. V účetnictví je pak nerozlišíš.“) je tak v plánu
  u Účtů a doplněk má jen obecnou větu o položkách. Cíl ve větě je „číslo
  název“ (`MergedTargets::targetTexts()`). Další skupiny shrne jedna věta
  s počtem.
- **Akce jsou akce záznamu položky a platí pro celou její skupinu**; nad
  seznamem jsou to akce první položky skupiny, totéž nabízí detail
  kterékoli položky skupiny:
  - **Založit je zvlášť** (`splitMerged`, `Actions\SplitMergedAction`) —
    každá položka skupiny dostane schválené „založit“ cestou
    `EntryDecisions::create()` (rozhodnutí od člověka, kontroly jako
    schválení návrhu); položka, která je cílem sama, zůstává. Nabízí se,
    jen kde se z mapy smí zakládat — ve způsobu „ručně“ zbývá jen Nechat
    sloučené. Záznamy vzniknou až Převést.
  - **Nechat sloučené** (`keepMerged`, `Actions\KeepMergedAction`) —
    zapíše skupinu do `merge_ok` mapy a upozornění zmizí. Vrátí se, až do
    skupiny přibude další položka (proto sloupec nese klíče položek, ne
    jen cíl).
- Je to **jen upozornění** (D13): převod sloučení nebrání a Hotovo na něm
  nestojí.

### Nepřevádět použitou hodnotu (#225 D22)

Akce **Nepřevádět** (`Actions\SkipEntryAction`) u hodnoty, kterou něco
používá, nejdřív řekne co a zeptá se: „Hodnotu {název} používají jiné
převáděné záznamy (3) a doklady (120×). Bez ní se nepřevedou. Opravdu
nepřevádět?“ **Kdo hodnotu používá, říká jen `Maps\EntryUsage`:**

| Část | Odkud |
|------|-------|
| jiné převáděné záznamy | `need_count` položky — kolik položek převáděných oblastí na ni odkazuje (`NeededEntries`) |
| doklady | `stats.count` položky (použití v období podle konektoru — podle hodnoty řádky nebo doklady, proto „N×“), **jen když se převádí oblast záznamů, která na oblast mapy odkazuje** (`EntryUsage::recordsWait()`) |
| co se s nimi stane | potřeba `need = 1` (odkaz smí zůstat prázdný, `emptyReferences`) → „Převedou se bez ní.“, jinak „Bez ní se nepřevedou.“ |

Nulová část se vynechá; hodnota, kterou nikdo nepoužívá, se neptá. Táž
věta bez otázky stojí u volby Nepřevádět v okně konfliktu. Texty jsou
v katalogu bez skloňování (počty v závorce). Návrhy „nepoužito“
a hromadná schválení se neptají — potvrzení Schválit návrhy je rozepisuje
samo. Sloupec **Použito u** seznamu Položky map (§ 7) čte totéž.

### Řešení konfliktu klíče (#225 D12)

Schválené „založit“, jehož klíč už drží jiný záznam cíle — řádek lidí,
řádek převedený z jiné položky, nebo ho v témže běhu zakládá jiná položka
mapy (dvě položky zdroje se stejným kódem) —, je konflikt plánu `keyTaken`
(§ 6a). Řeší ho akce záznamu **Vyřešit konflikt** na položce mapy
(`Actions\ResolveConflictAction`, id `resolveConflict`):

| Volba | Co udělá | Kdy se nabízí |
|-------|----------|---------------|
| Převést pod jiným kódem | uloží položce `create_key`; zůstává schválené „založit“ | oblast to dovoluje (`renameKey`) a klíč cílové tabulky je text |
| Sloučit s „…“ | `EntryDecisions::mapTo()` na záznam, který klíč drží | záznam v cíli je a jde na něj zmapovat (ne koš, klíč jednoznačný) |
| Nepřevádět | `EntryDecisions::skip()` | vždy |

- **Co je konflikt, říká plán převodu mapy**, ne vlastní pravidlo:
  `Maps\KeyConflicts` čte plán (`AreaDiffReader`) jednou na mapu a instanci
  — `ofMap()` všechny konflikty (filtr a štítek vieweru), `keyTaken()`
  konflikt klíče položky (dostupnost akce), `creator()` položku téhož
  běhu, která klíč zakládá (věta dialogu). Plán se čte ve způsobu „ze
  zdroje“ a „výchozí Shipardu“ bez dat z jiného způsobu.
- **Klíč od člověka** (`create_key`) dosazuje do hodnot pro založení
  **jediné místo** — `AreaDiffReader::read()`, hned po ořezu hodnot na
  sloupce tabulky. Plán, konflikt i zápis (`AreaConverter`) pak vidí nový
  klíč, takže další Převést nehlásí `keyChanged` a opakovaný běh nic
  nezapisuje. Odkazy z jiných map na něm nestojí: vedou přes položku na
  živý řádek s jejím původem (`ValueReferences`), ne přes klíč.
- `EntryDecisions::renameKey()` klíč přijme jen položce se schváleným
  „založit“ v nezamčené mapě a jen **volný** (`KeyConflicts::problem()`):
  neprázdný, bez `@` na začátku, dvojtečky a řídicích znaků, do délky
  sloupce, v cílové tabulce ho nedrží žádný řádek (ani v koši) a nezakládá
  ho jiná položka map zdroje nad touž tabulkou (její `create_key`, jinak
  klíč z `create_values`). Návrh `klíč-2`, `-3`… dává
  `KeyConflicts::suggest()` (první volný, zkrácený na délku sloupce).
- **`renameKey: false`** v plánu (`PlanArea::allowsRenameKey()`) jiný klíč
  zakáže — Účty (číslo je identita v osnově a kandidát „stejný kód“)
  a Fiskální roky. Akce pak nabízí jen sloučit a nepřevádět.
- `create_key` maže každé jiné rozhodnutí položky (`mapTo()`, `skip()`,
  `reset()`, formulář položky s jinou akcí než „založit“) a návrat
  schválených „založit“ při změně způsobu
  (`MapStore::revertApprovedCreates()`); obnova map ho nechává.
- Ostatní konflikty (`keyChanged`, `inputMissing`, `noValues`) akci
  nemají — řeší je rozhodnutí nebo vstupy položky; na stránce jdou do
  „Nejde převést“, ne do Vyřešit konflikt (#225 D19).
- **Věty voleb říkají, co bude se záznamy** (#225 D21): „Zůstanou oba
  záznamy. Kód {kód} si nechá ten, který ho už má.“ / „Nový záznam
  nevznikne. Co na starý odkazovalo, povede na {záznam}.“ / „Záznam
  v Shipardu nebude.“ — k poslední se u použité hodnoty připojí věta
  o tom, kdo ji používá (`Maps\EntryUsage`, níže).
- **Dialog je živý** (`LiveRecordAction`, [modules.md](modules.md) kap. 5
  → Živý dialog): volby jsou řádky s větou, co udělají
  (`RecordActionField::radio()` + `description`), pole **Nový kód** je
  vidět jen u přejmenování a potvrzovací tlačítko říká, co se stane —
  „Převést pod kódem 501-2“, „Sloučit“, „Nepřevádět“. Úvod říká, kdo kód
  drží; záznam, který ho drží, je pod poli v tabulce jako **odkaz
  s náhledem** (`_action` druhu `open_detail`) — jen u oblasti, jejíž
  náhled v plánu jmenuje viewer (`preview.viewer` — Účty ho jmenují jen
  kvůli tomuhle odkazu, strom účtů viewer nečte), a jen když sloučit jde. Konflikt, který mezitím zmizel, dá dialog s větou a zakázaným
  tlačítkem. Texty říkají „kód“, ne „klíč“.
- **Kde se akce nabízí:** detail položky, tlačítko **Vyřešit** v řádku
  záložky Konflikty (`MapEntriesViewer::resolveConflictAction()` nad
  `TableViewer::rowRecordAction()` — zástupný popis, plán mapy se dál čte
  jednou na požadavek) a tlačítko stránky Převod dat, když má oblast
  **jediný** konflikt (`ConversionPage::singleConflict()`); víc konfliktů
  vede na záložku Konflikty.

### Původ v detailu záznamu (D70)

`Ui\LineageDetailExtension` (`detailExtensions` nad fiskálními roky,
středisky, vlastními účty, registracemi DPH, účty, osobami, položkami,
druhy položek, číselnými řadami, místy a doklady — fiskální
měsíce detail nemají, Odeslaná pošta štítek nenese): záznam, jehož
`source_kind` je `import.<druh>` některého zdroje převodu tohoto zdroje
dat, má v hlavičce štítek **Převzato převodem** a záložku **Převod** se
zdrojem převodu, klíčem ve zdroji a odkazem na položku mapy (`open_viewer`
na `imports.core.mapEntries`). Položka se hledá podle mapy s cílovou
tabulkou a klíče; bez ní záložka odkaz nemá. Původ z jiné cesty
(`import.ares`, `aiExtraction`, `api`…) ani záznam bez původu štítek nemá.
Odkaz vede do sekce jen pro správce — kontext rozšíření přihlášeného
uživatele nezná, takže ho vidí každý, kdo vidí detail. Jádro sloupce jen
nese.

## 6a. Plán kroků, oblasti a Převést (D66–D68, D72, D75, D84–D89, D91)

Zadání `tasks/import-areas.md`, výchozí data Shipardu, krok Účetní rozvrh
a Reset oblasti `tasks/import-standard-mode.md`, rozsah převodu
`tasks/import-scope-rules.md` (#225). Kód v
`modules/imports/core/src/Areas/`.

### Plán převodu (D66)

CfgItem `imports.core.conversionPlan` (`config/conversionPlan.jsonc`), čte
ho jen `Areas\ConversionPlan`. **Kroky** jdou v pořadí `order`; krok se
odemkne, až jsou hotové všechny kroky z `requires`. Každý krok má
**oblasti** — jednotky převodu: jedna cílová tabulka a nejvýš jedna mapa
konektoru, nebo (druh `settings`, D73) vyjmenované parametry zdroje dat.

| Krok | Oblasti (tabulka) |
|------|-------------------|
| `setup` Úvodní nastavení | `parameters` (bez tabulky — parametry `economy.fiscalYearStartMonth`, `economy.homeCurrency`, `economy.vatAgenda`), `fiscalYears` (`economy_codebooks_fiscal_years`), `ownPerson` (`base_persons_persons` s adresami a bankovními účty, D78, D94) |
| `chart` Účetní rozvrh | `chartParameters` (bez tabulky — parametr `economy.accountChart`, D88), `accounts` (`economy_accounting_accounts`; výchozí osnova, systémové účty a parametr `economy.accountChartSeed` podle způsobu), `balances` (`economy_accbal_balances` — zdroj ji neplní, D85) |
| `codebooks` Číselníky | `bankAccounts` (`economy_codebooks_bank_accounts`), `cashDesks` (`economy_codebooks_cash_desks`, `optional`; odkazuje na účty, řady pokladny vznikají s ní — D141, D143), `costCenters` (`economy_codebooks_cost_centers`, `optional`) |
| `persons` Osoby | `persons` (`base_persons_persons` s adresami a bankovními účty, D94) |
| `items` Položky | `units` (`core_units`; výchozí jednotky plničem, vlastní jednotky zdroje jako mapa — bez způsobu „ze zdroje“, D137), `itemKinds` (`economy_items_kinds`; systémové druhy jako výchozí data, typy položek zdroje jako mapa, pravidla účtování jako závislé záznamy — D157), `vatGroups` (`economy_items_vat_groups` — zdroj ji neplní, základní daňové skupiny jako výchozí data, #223 U34), `items` (`economy_items`; odkazuje na jednotky, druhy, daňové skupiny a účty) — D105 |
| `places` Místa | `placeKinds` (`base_places_kinds` — zdroj ji neplní, seedové druhy jako výchozí data), `places` (`base_places_places`, `optional`; **oblast se stromem** — `treeColumn: "parent"`, odkazuje na druhy míst) — D121 |
| `docsPrep` Příprava dokladů | `docKinds` (`docs_core_kinds`, `optional`; druhy dokladů zdroje s pravidly účtování jako závislými záznamy — D159), `numberSeries` (`docs_core_number_series`; řady zdroje, nebo výchozí řady Shipardu — D110; výchozí druh odkazem na druhy dokladů — D160), `vatRegistrations` (`economy_codebooks_vat_registrations`; odkazuje na osoby — správce daně, D80, D112) — D109 |
| `documents` Doklady | `documents` (`docs_core_heads`; **oblast záznamů** — bez mapy, pokyny výměnného formátu, § 6b) — D113 |

Kroky `codebooks` a `items` stojí na kroku `chart` a jsou **souběžné**:
po hotovém účetním rozvrhu se otevřou oba, na sebe nečekají a oba drží
oblasti rozvrhu zamčené (Odemknout jde odzadu, Reset oblasti vrací hotové
oblasti obou). Krok `persons` stojí jen na kroku `setup` (#225 D3): Osoby
jdou rozhodnout a převést hned po Úvodním nastavení, na účetní rozvrh
nečekají a Reset ani odemknutí Účtů je nezasahují. Rada „Další krok“ vede
po pořadí plánu — číselníky, osoby, položky. Krok `docsPrep` stojí na krocích
`codebooks` a `persons` (D109): otevře se, až jsou oba hotové, a jeho
hotové oblasti drží zamčené oblasti obou i všeho před nimi. Krok
`documents` stojí na krocích `docsPrep` a `items` (D113). Krok `places`
stojí jen na kroku `setup` (D121): otevře se hned po Úvodním nastavení,
na účetní rozvrh nečeká a žádný krok nečeká na něj — doklady na místa
neodkazují.

- Oblast: `id`, `name` (+ `:cs`, `:en`), `table`, `optional` (odkaz do
  oblasti smí zůstat prázdný, D115 — oblast proto nikdo nepotřebuje a jde
  nepřevádět vždy; jestli jde nepřevádět oblast bez `optional`, říká
  potřeba, níže Rozsah převodu), `scope` (role oblasti v rozsahu převodu),
  `requiresModules` (bez těchto modulů se oblast
  nezobrazí; krok bez zobrazených oblastí také ne —
  `ConversionPlan::forDataSource()` nad aktivními moduly zdroje dat).
- **Oblast bez tabulky** (`kind: "settings"`, `PlanArea::isSettings()`,
  D73): místo `table` má `parameters` — klíče vrstvy C
  (`LayerCParameters::SPECS`). Nemá mapu, závislé tabulky ani `decisions`
  a není volitelná. Hodnoty navrhuje konektor (`SettingsSource`, § 2),
  zapisuje je Převést cestou Nastavení (níže). Parametry jdou v plánu před
  fiskálními roky, které se podle nich zakládají.
- **Závislé tabulky** oblasti (`children: [{table, foreignKey}]`,
  `Areas\PlanChild`, etapa 3b): řádky, které patří nadřazenému záznamu
  oblasti a zakládají se s ním. Dnes měsíce fiskálního roku
  (`economy_codebooks_fiscal_months`, `fiscal_year`) a u obou oblastí nad
  osobami adresy (`base_persons_addresses`, `person`) a bankovní účty osob
  (`base_persons_bank_accounts`, `person`) a u druhů položek a druhů
  dokladů pravidla účtování (`economy_accounting_rules`, `item_kind` /
  `doc_kind`, D157 — níže Krok Položky a Krok Příprava dokladů). Řádky
  dodává konektor (`SourceValue::$createChildren`, § 2).
- **Závislá tabulka s moduly** (`children[].requiresModules`,
  `PlanChild::$requiresModules`, D157): bez těchto modulů se tabulka
  nepoužije. `ConversionPlan::visibleFor()` ji z oblasti vypustí — oblast
  zůstává — spolu se sloupci náhledu `count` / `list` nad ní a vypuštěné
  tabulky si oblast pamatuje v `PlanArea::$hiddenChildren`. Konektor
  moduly zdroje dat nezná (vzor `PlanScope`, D125): závislé řádky
  vypuštěné tabulky obnova map **zahodí** (`Connector\PlanScope`, volá ho
  `MapRefresher` před kontrolou závislých řádků) — není to chyba
  konektoru; tabulka, kterou oblast nezná ani s moduly, je dál porušení
  `SourceChildrenRules`. Dnes pravidla účtování (`economy.accounting`).
- **Vlastní firma a registrace DPH** (etapa 3c-2, D78, D80) jsou běžné
  oblasti s tabulkou — zvláštní kód v převodníku nemají. Registrace DPH
  jsou od D112 v kroku Příprava dokladů (níže). Vlastní firmu
  dodává konektor jako osobu s `is_own` a adresami v závislých záznamech;
  její mapa má `proposeUnused: false`. Má-li zdroj dat vlastní firmu
  založenou ručně, založení druhé odmítne dokument osoby — Převést skončí
  uloženým nálezem s radou (níže). Registrace DPH založená převodem projde
  stejnými obsluhami jako uložení formuláře, včetně založení instancí
  daňových tvrzení k dnešku (`VatRegistrationSeedHandler`).
- **Osoby** (D94) jsou druhá oblast nad tabulkou osob a také běžná oblast
  s tabulkou: převod osoby je **jeden** pro partnery i vlastní firmu — osoba
  rovnou V pořádku, adresy a bankovní účty jako závislé záznamy cestou
  svých dokumentů. Mapa osob nenese vlastní firmu (D79, D93 — § 5) ani
  roboty; „založit“ navrhuje obnova osobám použitým v převáděném období,
  ostatním „nepoužito“ (co je použití, určuje konektor). Kandidáta „stejný
  kód“ mapa nemá — shoda kódu neříká, že jde o tutéž osobu; kód, který
  v cíli drží jiná osoba (i vlastní firma), ohlásí Převést jako `keyTaken`
  a člověk položku zmapuje ručně. Osobu, kterou konektor založit neumí
  (neplatný kód), dodá jako blokovanou (`createBlocked`) — bez návrhu,
  k rozhodnutí. Neplatné IČO, DIČ, PSČ nebo číslo účtu partnera převod
  nezastaví: dokument cíle u partnera jen varuje, chyba je to u vlastní
  firmy. Hodnoty závislých řádků posílá konektor **v kanonickém tvaru**,
  v jakém je dokument uloží — jinak se řádek při každém Převést liší
  a oblast se nesrovná (`convert.unsettled`).
- **Na které oblasti oblast odkazuje** (`references: [id oblasti]`,
  D104): odkazy v hodnotách konektoru (§ 2) smějí mířit jen do tabulek
  a map těchto oblastí. Odkazovaná oblast musí být **převedená dřív** —
  v kroku dosažitelném přes `requires` (i tranzitivně), nebo ve stejném
  kroku na dřívější pozici; oblast `settings` odkazovat nejde ani na ni.
  Dnes Bankovní účty a Pokladny → Účty (D107, D141: účet v účetnictví
  bankovního účtu a pokladny jde z mapy účtů), Položky → Jednotky, Druhy položek a Účty (D106), Doklady
  a Smlouvy doplňku Budovy → Jednotky (D139: jednotka řádku z mapy
  jednotek), Doklady → Pokladny (D144: pokladna faktury hotově),
  Registrace DPH → Osoby (D112: správce daně), Místa → Druhy míst
  (D121), Druhy položek a Druhy dokladů → Účty (D157: cíl pravidla
  účtování), Číselné řady → Druhy dokladů (D160: výchozí druh řady)
  a Doklady → Druhy dokladů (D161: druh dokladu). `ConversionPlan::visibleFor()` z `references` vypouští
  oblasti, které zdroj dat nemá.
- **Oblast se stromem** (`treeColumn: "<sloupec>"`, `PlanArea::$treeColumn`,
  D123): sloupec cílové tabulky, který nese nadřazený řádek **téže**
  tabulky. Je to jediný odkaz, který smí mířit do vlastní oblasti — do
  `references` se oblast sama nepíše. Dnes Místa (`parent`). Podrobně níže
  → Oblast se stromem.
- **Kdo rozhoduje o položkách** (`decisions`): `"firstYear"` = první
  převáděný rok místo člověka (§ 5); bez pole člověk. Nejvýš jedna oblast
  plánu.
- **Výchozí data Shipardu** (D84, níže): `standard` = `id` plniče, kterým
  jde oblast naplnit místo zdroje (oblast pak smí mít způsob „výchozí
  Shipardu“); `ensure` = plniče, které Převést spustí po zápisu oblasti
  ve způsobu „ze zdroje“ i „výchozí Shipardu“ (systémové účty).
- **Oblast, kterou zdroj neplní** (`fromSource: false`, D85): nemá způsob
  „ze zdroje“ ani mapu a její tabulka nemusí mít `exchangeKey` ani původ
  záznamu. Dnes Saldokonta, Druhy míst a Daňové skupiny.
- **Oblast bez způsobu „ze zdroje“** (`sourceMode: false`, D137): mapu
  mít smí, ale **zdroj do ní dodává jen hodnoty navíc k výchozím datům** —
  způsob „ze zdroje“ nejde zvolit (pravidlo `noSourceMode`) ani navrhnout
  konektorem. Mapa žije ve způsobu „výchozí Shipardu“ (zmapovat,
  nepřevádět a „založit“ podle D91) a „ručně“ (zmapovat, nepřevádět).
  Jediné čtení je `PlanArea::allowsSourceMode()` (`fromSource`
  a `sourceMode` zároveň). Dnes Jednotky.
- **Jiný klíč při řešení konfliktu** (`renameKey`, výchozí `true`, #225
  D12): `false` zakáže založit záznam oblasti pod jiným klíčem, než má ve
  zdroji (§ 6 → Řešení konfliktu klíče). Smí ji mít jen oblast s tabulkou
  a mapou; čte `PlanArea::allowsRenameKey()`. Dnes Účty a Fiskální roky.
- **Texty a pravidla rozhodování** (#225 D10, D13, D16, D18):
  `entryColumns` `{source, target}` — názvy sloupců seznamu Položky map,
  když je mapa oblasti zvolená („Starý účet“, „Účet v Shipardu“; bez
  vlastnosti „Starý údaj“ a „Cíl“ — `Areas\EntryColumns`); `warnMerge`
  (`true` | `{notice}`) — upozornění na víc položek mířících na jeden cíl
  (§ 6 → Sloučené cíle); `proposeByColumn` — návrh podle sloupce (§ 5);
  `modeHint` — věta, co volba způsobu znamená, kterou průvodce Co chci
  převést píše pod volbu podkladu (Druhy položek; `scope.description`
  zůstává volbám a doplňkům). Všechno jsou vlastnosti oblasti s mapou
  a tabulkou; `modeHint` musí být neprázdný text.
- **Texty po průchodu rozhodováním** (#225 D20, D21): `entryNoun` — jak
  rady a Další krok jmenují, co se v oblasti rozhoduje (text ICU
  s plurálem nad `{count}`: „14 účtů“; `Areas\EntryNoun`, bez vlastnosti
  obecné „hodnoty“ — má ji každá oblast s mapou, o které rozhoduje
  člověk); `chooseHint` `{optional, required}` — věta záložky K výběru
  (`Areas\ChooseHint`, § 7; dnes Účty); `warnLostChildren` `{notice}` —
  co potvrzení Schválit návrhy řekne o závislých záznamech, které se
  „zmapováním“ nepřevedou (`Areas\LostChildrenWarning`, § 6; jen oblast
  s `children`, dnes Druhy položek). Vlastnosti oblasti s mapou
  a tabulkou; porušení hlásí `ConversionPlanRules`.
- **Parametry podle způsobu** (`modeParameters`: `{způsob: {klíč vrstvy C:
  hodnota}}`): co Převést v daném způsobu nastaví cestou Nastavení. Účty:
  „ze zdroje“ `economy.accountChartSeed = false` (výchozí osnova se k
  převedenému rozvrhu nedoplňuje), „výchozí Shipardu“ `true`.
  `PlanArea::fills()` a `modeParametersOf()` říkají, co platí ve způsobu.
- **Náhled oblasti** (`preview`, D99): co stránka Převod dat ukáže pod
  oblastí — `kind` z registru `Areas\Preview\PreviewKinds`, nepovinně
  `viewer` (viewer cílové tabulky pro odkazy) a u druhu `table` sloupce
  `columns`. Oblast bez `preview` náhled nemá. Podrobně níže → Náhled
  oblasti.
- **Plán deklaruje jádro převodníku a moduly** (D125): vlastní kroky
  převodníku jsou v jeho cfgItemu, další krok smí přidat modul bodem
  rozšíření `importPlanSteps` (níže → Kroky z modulů). **Konektory kroky
  nepřidávají.**
- Pravidla `Areas\ConversionPlanRules`: jedinečná id kroků a oblastí,
  `requires` jen na existující kroky a bez cyklu, cílová tabulka existuje,
  má `exchangeKey` a **umí nést původ záznamu** (D70). `references` jmenují
  existující oblast s tabulkou, ne sebe, každou nejvýš jednou, a jen
  oblast převedenou dřív (krok z `requires`, nebo dřívější oblast téhož
  kroku). Sloupec stromu (`treeColumn`) smí mít jen oblast s tabulkou
  plněná ze zdroje (ne `settings`, `records`, `fromSource: false` ani
  `sourceMode: false`):
  sloupec je v **základní** definici tabulky, má `reference` na tutéž
  tabulku, není přirozený klíč a je nullable (kořen nadřazený řádek
  nemá). Závislá tabulka
  je v oblasti nejvýš jednou a není tabulkou oblasti, existuje, **umí nést
  původ**, má Document třídu a její `foreignKey` je sloupec s referencí na
  tabulku oblasti; její `requiresModules` jsou id modulů (kontroly tabulky
  běží nad plánem se všemi moduly). Oblast `settings` má aspoň jeden parametr, každý je klíč
  vrstvy C, je v plánu nejvýš jednou a jeho modul je v `requiresModules`
  oblasti; `parameters` u oblasti s tabulkou je chyba. Mapa konektoru
  oblasti `settings` patřit nesmí (`MapDefinitionRules`). Plnič v
  `standard` / `ensure` existuje (`StandardFills::IDS`), oblast ho jmenuje
  nejvýš jednou a má jeho modul v `requiresModules`; oblast
  `fromSource: false` má tabulku, není `settings` a mapa konektoru jí
  patřit nesmí; `sourceMode: false` smí mít jen oblast s tabulkou, kterou
  zdroj plní (`fromSource` zůstává `true`) a která má plnič `standard` —
  oblast `settings` ani `records` ho mít nesmí; `modeParameters` jen pro způsob, který oblast smí mít,
  s klíčem vrstvy C, jehož modul je v `requiresModules`, s hodnotou,
  která projde validací Nastavení, a klíč nesmí být parametrem oblasti
  `settings` ani jiné oblasti. Oblast `settings` nic z toho nemá. Náhled:
  druh je v registru; `parameters` má právě oblast `settings` (a bez
  `viewer`); druh psaný pro jednu tabulku (`PreviewKinds::TABLES`) smí mít
  jen oblast nad ní; sloupce má jen druh `table` — aspoň jeden, žádný
  dvakrát, sloupec tabulky existuje (ne-`optional`), závislá tabulka
  sloupců `count` / `list` existuje i se svým `foreignKey` a sloupcem,
  popisek `label` je u nich povinný a sloupec `origin` chce tabulku
  s původem záznamu. Plán
  s porušeným pravidlem se nenačte; všechna pravidla hlídá test nad
  cfgItemem.

### Rozsah převodu (#225 D2–D8)

Zadání `tasks/import-scope-rules.md`. Převod nemusí být celý: uživatel
vybere, **co chce převést**, a plán z toho odvodí, které oblasti se
převádějí, které jen jako podklad a které vůbec. Kód v
`modules/imports/core/src/Areas/Scope/`.

**Role oblasti** říká klíč `scope` oblasti plánu (`Scope\AreaScope`):

| Role | Zápis | Oblasti |
|------|-------|---------|
| volba | `{choice: true}` | Osoby, Položky, Místa, Doklady; Smlouvy doplňku Budovy |
| doplněk volby | `{extraOf: "documents"}` — oblast je `optional` | Střediska, Pokladny, Druhy dokladů |
| vždy | `{always: true}` — nejde nepřevádět | Parametry zdroje dat, Vlastní firma |
| podklad | bez klíče — převádí se, jen když ho něco potřebuje | Účty, Bankovní účty, Jednotky, Druhy položek, Číselné řady… |

Volba a doplněk nesou nepovinně `description` — větu, kterou průvodce
ukáže pod názvem volby („Firmy a lidé s adresami a bankovními účty.“) —
a doplněk `preselected: true`: u nového zdroje je zaškrtnutý, pokud zdroj
nenavrhuje jinak (Střediska, Pokladny).

K roli (i k podkladu) smí být `with: [oblasti]` — co oblast potřebuje a na
co neodkazuje: Doklady fiskální roky a saldokonta, Účty parametry osnovy,
Smlouvy své druhy a místa. Pravidla zápisu hlídá `ConversionPlanRules`,
`visibleFor()` z `with` vypouští oblasti vypnutých modulů.

**Co oblast potřebuje** je na jednom místě — `ScopeResolver::needs()`:
svoje `with` a z `references` oblasti, které nejsou `optional`, nebo jsou
ve `skipWhenNotConverted`. Totéž pravidlo čtou obě otázky:

- `ScopeResolver::resolve(plán, volby)` → `ScopePlan`: z voleb uživatele
  oblasti v rozsahu (volby, doplňky, oblasti `always` a všechno, co oblast
  v rozsahu potřebuje — do ustálení), u každé **důvody** (id voleb, kvůli
  kterým v rozsahu je) a **vynucené volby** (Osoby, Položky a Místa jdou
  se Smlouvami, ať je uživatel vybral, nebo ne). Čistá funkce bez
  databáze; volba mimo plán, podklad jako volba a doplněk bez své volby
  jsou výjimka.
- `ScopeResolver::neededBy(plán, oblast, způsoby)` → kdo oblast potřebuje
  nad **skutečnými způsoby** — způsob „nepřevádí se“ smí dostat jen
  oblast, kterou nepotřebuje žádná převáděná oblast (níže Evidence oblastí
  a způsob).

**Rozsah na zdroji** (`scope`, `usage_from` — § 3, § 4) čte jen
`Scope\SourceScope`. Zdroj se `scope = NULL` se chová jako před #225:
v rozsahu je celý plán, nic se nemigruje.

**Potřebné položky map** (`need`, D4 — `Maps\NeededEntries`, jediný zápis
sloupce). V podkladu se nerozhoduje o všem, co zdroj má, jen o tom, na co
vybrané záznamy odkazují:

| `need` | Význam | Chování |
|--------|--------|---------|
| 2 | potřebná | čeká se na ni — počítá se k rozhodnutí, drží stav oblasti |
| 1 | nabízená — odkazuje na ni jen něco, co smí vzniknout i bez ní | nabízí se k výběru, neblokuje; hromadná schválení ji berou |
| 0 | výběr ji nepotřebuje | neblokuje, nepočítá se, hromadná schválení ji vynechají |

Zdroj bez vybraného rozsahu má všude 2. Mapa volby, doplňku, oblasti
`always` a mapa s odvozenými rozhodnutími má 2 celá. Mapa podkladu, na
který odkazuje převáděná oblast **záznamů** (odkazy dokladů dopředu
neznáme), se řídí statistikou (#225 D14): má-li její definice statistiku
použití (`proposeUnused`), je potřebná jen položka **použitá
v převáděném období** (`used_in_period`) nebo ta, na kterou vede povinný
odkaz z jiné převáděné oblasti — po přidání Dokladů se tak nerozhoduje
celý účtový rozvrh zdroje, jen účty, na které se účtovalo. Mapa bez
statistiky a mapa, jejíž definici konektor nedává, zůstává potřebná celá.
`NeededEntries` proto bere konektory povinně — dvě cesty nesmějí dávat
různou potřebu. Jinak rozhodují odkazy v uložených hodnotách položek map
převáděných oblastí (`create_values`, `create_children`) — odkazy dává jen
položka ve snímku, kterou výběr sám potřebuje, s hodnotami pro založení,
která není „zmapovat“ ani „nepřevádět“. Jeden průchod od konce plánu, mapa
bez odkazů se nečte, zapisují se jen změněné řádky. Přepočet běží na konci
obnovy map, po změně způsobu oblasti a po rozhodnutí položky mapy, jejíž
oblast má odkazy (hromadná schválení jednou na konci —
`EntryDecisions::deferNeed()`).

**Čeká × nabízí se** (#225 D9). „Čeká na to převod?“ je `need = 2`
(`PendingEntries::isPending()` / `condition()` — stav oblasti, filtr
„K rozhodnutí“); „má se to nabídnout?“ je `need > 0`
(`isOffered()` / `offeredCondition()`, počet `MapCounts::$offeredUnmapped`
— odkaz Rozhodnout účty a volby filtru Potřeba „K výběru“ a „S návrhem“).
Bez Dokladů mají účty položek `need = 1`: převod na ně nečeká, ale
k výběru se nabízejí.

**`need` je odvozená hodnota**: nikdy se podle ní nemaže ani nemění
rozhodnutí; rozhodnutá položka s `need = 0` se převádí dál podle
rozhodnutí. Čtou ji `PendingEntries` (na rozhodnutí čeká jen `need = 2`),
`MapCounts` (čekající, nabízené, nepotřebné), plán převodu oblasti
a hromadná schválení; viewer Položky map má filtr Potřeba a štítek
u položky, řádek oblasti počty říká a detail oblasti před Hotovo
upozorní, že nabízené položky půjdou po zamčení jen číst.

**Odkaz, který smí zůstat prázdný** (`emptyReferences`, D7 —
`Areas\EmptyReferences`, `PlanArea::softReferences()`). Oblast plánu smí
říct `{to: [oblasti], unless: "<oblast>"}`: dokud se oblast `unless`
nepřevádí, odkaz do oblasti z `to` být vyřešený nemusí. Dnes Druhy položek
a Položky → Účty, dokud nejsou v rozsahu Doklady — položka se převede
**bez účtu** a účty se vybírají, jen pokud je uživatel chce.

- `ValueReferences`: odkaz s výsledkem „nerozhodnuto“ nebo „nepřevádí se“
  není nález — vlastní sloupec se z hodnot **vynechá** (ne vynuluje),
  závislý řádek (pravidlo účtování druhu položky) se **nezakládá**.
  Ostatní výsledky (mimo snímek, cíl neexistuje) nálezem zůstávají.
- `AreaDiff`: vyřešený odkaz se zapíše při založení a do řádku, kde je
  sloupec prázdný; **vyplněný sloupec převod nepřepisuje** — ručně
  doplněný účet položky přežije další Převést. Přeskočený závislý řádek
  není „zmizel ve zdroji“. Počty nesou `skippedChildren()` (souhrn Převést
  a řádek oblasti říkají, kolik závislých záznamů čeká na rozhodnutí
  v jiné mapě) a `keptValues()` (dialog Přestavět z rozhodnutí upozorní
  na ručně doplněné hodnoty, které přestavba nezachová).
- `NeededEntries`: položka, na kterou vede jen takový odkaz, má `need = 1`
  — Účty jdou označit Hotovo, i když zbývají účty k výběru.
- Pravidla plánu: `to` je podmnožina `references`, sloupec odkazu musí být
  nullable, `unless` je jiná oblast plánu. Oblast `unless`, kterou plán
  zdroje dat nemá (vypnutý modul), znamená, že pravidlo platí vždy.

S Doklady v rozsahu je všechno jako dřív: účet položky je povinný
(`need = 2`) a nerozhodnutý odkaz je nález.

**Nastavení a změna rozsahu** (D8) — jediná cesta zápisu je
`Scope\ScopeSetup`: `plan(zdroj, ScopeInput)` nic nezapíše a vrátí
`ScopeChange`, `apply(…, userId)` totéž provede v jedné transakci.
`ScopeInput` nese volby a doplňky, odpovědi **odkud vzít podklady**
(`accounts`, `itemKinds`, `numberSeries` → „ze zdroje“ / „výchozí
Shipardu“), první rok dokladů a rok používaných (nebo celou historii).

1. Uloží `scope` a `usage_from`; s Doklady první převáděný rok (povinný,
   změnu hlídá `AreaLocks::guardFirstYearChange()`), bez nich ho vyprázdní.
2. Nastaví způsoby oblastí:

   | Oblast | Způsob po změně |
   |--------|-----------------|
   | mimo rozsah | „nepřevádí se“ — i zamčená, Hotovo se sundá |
   | v rozsahu, dnes „nepřevádí se“ nebo nerozhodnutá | odpověď uživatele; jinak „ze zdroje“, když ji zdroj plní, jinak „výchozí Shipardu“, jinak „ručně“ (`ScopeSetup::defaultMode()`) |
   | nerozhodnutá oblast kroku Úvodní nastavení | beze změny — řeší ji ten krok (Převzít úvodní nastavení ze zdroje) |
   | v rozsahu s jiným způsobem | beze změny; **jiná odpověď** uživatele = Reset oblasti (Hotovo oblasti a navazujících kroků se sundá, D88) a nový způsob |

   Způsoby se ověřují proti **cílovému stavu všech oblastí najednou**
   (`AreaModeRules`), takže pořadí zápisu nerozhoduje;
   `AreaModes::change()` k tomu bere cílové způsoby a obnovu map nechává
   volajícímu.
3. Obnoví mapy — a s nimi přepočítá `need`.

`ScopeChange` vyjmenuje oblasti přidané, odebrané, se změněným způsobem,
ty, kterým se sundalo Hotovo, ignorované odpovědi (podklad mimo rozsah)
a oblasti, které po změně **zůstanou s daty z jiného způsobu** (stav
`mismatch`, D89 — oblast vyřazená z rozsahu, do které už převod
zapisoval, i převedené doklady). Data převod nemaže, srovná je Přestavět
z rozhodnutí; ta jde jen v režimu převodu, proto mimo něj služba změnu,
která by takovou oblast vyrobila, **odmítne** (`ScopeRefused`
`keepsConvertedData`). Přidat oblast jde vždy. Další odmítnutí: běžící
úloha zdroje, volba mimo plán, chybějící konektor nebo snímek, Doklady
bez prvního roku, rok, který zdroj nemá, a používané období po prvním
roce dokladů — věty pro aplikaci skládá `Scope\ScopeTexts`.

**Po změně rozsahu** (`scope_added`, #225 D14). Změna rozsahu zdroje,
který rozsah už měl, zapíše na zdroj oblasti, které přibyly — sloučené
s těmi z dřívější změny, které ještě nejsou hotové, bez odebraných
(`ScopeSetup::apply()`, `RawRegistry::setScopeAdded()`; první nastavení
rozsahu nezapisuje nic). Oblast ze seznamu vypadne s Hotovo
(`AreaLocks::lock()`), celý ho nuluje Začít od začátku
(`RawRegistry::clearScope()` z `ConversionDiscard`). Čte ho jen `Overview\ScopeAdded::of()` → co přibylo, co
z převedeného zůstává a které hotové oblasti mají kvůli tomu hodnoty
k rozhodnutí. Dokud je seznam neprázdný, říká stránka Převod dat **jednu**
hlášku místo hlášek o nových hodnotách snímku — „Přibyly: Doklady.
Převedené osoby a položky zůstávají. U hotových oblastí je potřeba
dorozhodnout: Účty (12).“ — a detail hotové oblasti totéž vlastní větou
(`notice.scopeValues`); bez seznamu platí text o snímku. Na převod,
potřebu ani rozhodnutí sloupec vliv nemá.

Rozsah se nastavuje v aplikaci průvodcem **Co chci převést** (§ 7 →
Průvodce Co chci převést, `tasks/import-scope-wizard.md`) a z konzole
příkazem [`shpd-ds import-scope`](cli.md) (výpis rozsahu s důvody
a způsoby, změna, `--dry-run`, `--json`) — obojí volá `ScopeSetup`.
Dialog Úvodní nastavení (`SetupAction`, `Maps\SourceSetup`) zanikl: první
rok je pole průvodce. Detail zdroje převodu ukazuje rozsah a „Používané
od“ ve skupině Období.

**Bez Dokladů fiskální roky převodem nevzniknou** — oblast je mimo
rozsah. V režimu převodu je nezakládá ani `ds-upgrade`; doplní je po
přechodu do ostrého provozu (`FiscalYearsProvisioning`, příkaz
`fiscal-years-ensure`). Převod Osob, Položek, Míst, Číselných řad ani
Smluv na nich nestojí.

### Kroky z modulů (`importPlanSteps`, D125)

Modul přidá do plánu krok polem `importPlanSteps` v `module.jsonc`
([modules.md](modules.md) kap. 5) — krok ve **stejném tvaru** jako kroky
`conversionPlan.jsonc` (`id`, `order`, `name` s jazykovými variantami,
`requires`, `areas`). Jádro zná jen obálku; kroky aktivních modulů složí
`ConfigCompiler` do cfgItem `core.imports.planSteps` (neutrální id — jádro
doplněk nejmenuje), každý krok s polem `module`.

- `ConversionPlan::fromConfig()` připojí kroky modulů ke krokům převodníku
  a **všechna pravidla plánu běží nad složeným plánem**. Porušení u kroku
  nebo oblasti z modulu jmenuje modul („… [step 'contracts' of module
  'x.y']“); kolize id kroku nebo oblasti s plánem převodníku je porušení
  jako jakákoli jiná duplicita. `PlanStep::$module` je `null` u kroku
  převodníku.
- Krok z modulu smí v `requires` a `references` jmenovat kroky a oblasti
  plánu převodníku; převodník kroky modulů nejmenuje. `requiresModules`
  oblast kroku z modulu nepotřebuje — cfgItem nese jen kroky **aktivních**
  modulů.
- Plniče výchozích dat (`standard`, `ensure`) zůstávají registrem
  převodníku (`StandardFills::IDS`); plnič z modulu zatím není.
- **Záložní soubor** doplňku (plán bez zkompilované konfigurace) kroky
  modulů nemá. Kód, který plán potřebuje ke čtení a zápisu map (obnova,
  úvodní nastavení, formulář položky), proto plán bere z konfigurace
  zdroje dat — § 5.
- Zdroj dat před `ds-upgrade` cfgItem nemá: plán je pak jen plán
  převodníku.
- Mapy a záznamy konektoru pro oblast kroku, jehož modul je vypnutý, se
  přeskakují (§ 2, § 5); `Overview\ConversionStatus` je do aktuálnosti map
  ani do počtů k rozhodnutí nepočítá.

**První krok z modulu — Smlouvy doplňku Budovy (D128).** Tabulka kroků
výše je plán převodníku; ve zdroji dat se zapnutým doplňkem Budovy má plán
navíc krok z jeho `module.jsonc`:

| Krok | Oblasti (tabulka) |
|------|-------------------|
| `contracts` Smlouvy (pořadí 80, modul Budovy) | `contractKinds` (`facility_buildings_contract_kinds`, `optional`; klíč `number_code`; odkazuje na řady dokladů, bankovní účty a místa), `contracts` (`facility_buildings_contracts`; **oblast záznamů** s formátem `shpd.buildings.contract.v1`; smlouva druhu, který se nepřevádí, se přeskočí) |

Krok stojí na krocích `docsPrep`, `items` a `places` — osoby, střediska
a bankovní účty dosáhne přes `docsPrep`; na `documents` nečeká. Místo,
které se nepřevádí (volitelná oblast Místa), ze smlouvy vypadne
s poznámkou — dělá to formát záznamů doplňku. Že složený plán projde
pravidly, hlídá test doplňku (`BuildingsImportPlanTest`), ne převodník.
Podrobnosti: `modules/facility/buildings/README.md` → Import smluv a krok
převodu.

### Pokladny a záznam založený v archivu (D141–D143)

Oblast **Pokladny** (`cashDesks`) je v kroku Číselníky za Bankovními účty,
volitelná, a je to běžná oblast s tabulkou — zvláštní kód v převodníku
nemá. Pokladna má přirozený klíč `code` a původ záznamu
(`modules/economy/codebooks/tables/economy_codebooks_cash_desks.md`).

- **Účet v účetnictví** nese konektor odkazem do mapy účtů
  (`references: ["accounts"]`, jako bankovní účty — D107). Dokument
  pokladny hlídá totéž co formulář: měnu, účet v řadě 211 a jedinou
  výchozí pokladnu měny.
- **Pokladna v archivu** (D142). Zdroj vede vedle platných pokladen i ty,
  které už nepoužívá, a doklady z historie na ně odkazují. Hodnota
  konektoru nese příznak `createArchived` (§ 2) a položka mapy
  `create_archived` — Převést takový záznam **založí V pořádku a hned
  přesune do archivu** a dál ho tam **drží** (skupiny rozdílu níže →
  Plán převodu oblasti). Je to obecná vlastnost hodnoty konektoru, dnes
  ji používají jen Pokladny. Odkaz z jiné oblasti na položku drženou
  v archivu se vyřeší i na řádek v archivu (ne v koši) — faktura hotově
  ze staré pokladny se převede.
- **Řady pokladny** (D143). Řady vázané na pokladnu se nepřevádějí mapou
  řad: pokladna při založení dostane řadu pokladního dokladu a prodejky
  stejnou obsluhou jako z formuláře (`CashDeskSeriesEventHandler` →
  `BoundNumberSeriesProvisioner`; `AreaConverter` k tomu potřebuje
  dispatcher událostí — má ho `import-convert`, akce Převést i fáze
  `convert` přestavby). Řada má kód `<typ>-<kód pokladny>`, kód v čísle
  = kód pokladny a výchozí vzorec typu dokladu `%D%C%y%5`; původ nemá
  a oblast Číselné řady ji nepočítá (žádný rozdíl ani stav Data z jiného
  způsobu). Řady vznikají i pokladně zakládané v archivu — založení jde
  přes stav V pořádku — a zůstávají aktivní, jako když pokladnu
  archivuje člověk v aplikaci.
- **Zdroj dat, kde je krok Číselníky už hotový:** po `ds-upgrade` je
  nová oblast nerozhodnutá, nic se nemigruje. Krok Číselníky tím přestane
  být hotový — navazující kroky, které ještě hotové nejsou, čekají, až
  oblast dostane způsob a Hotovo. Rozhodnout, převést a označit Hotovo ji
  jde i při zamčených oblastech navazujících kroků (zamyká se rozhodnutí,
  ne krok — `AreaLockRules`).

Pokladní doklady a prodejky převod zatím nenese (D145).

### Krok Položky (D105, D106)

Cílový zdroj převodu jednotky ani druhy položek nemá — výchozí data
v režimu převodu `ds-upgrade` nezakládá — a položka bez nich založit
nejde. Proto mají v kroku vlastní oblasti **před** Položkami. Zvláštní kód
v převodníku krok nemá: jsou to běžné oblasti s tabulkou, výchozí data
doplňují plniče a odkazy řeší převodník (níže „Odkazy v hodnotách“).

- **Jednotky** (`units`) — `sourceMode: false` (D137): způsob „výchozí
  Shipardu“ doplní systémové jednotky (plnič `units`), nebo si je člověk
  založí ručně; způsob „ze zdroje“ oblast nemá. **Vlastní jednotky zdroje
  jsou mapa oblasti** — konektor do ní dává jen jednotky, které mezi
  výchozími nemají protějšek; pevný překlad jednotek shodných s výchozími
  (`ks` → `pcs`) je věc konektoru a do mapy nepatří. Položka mapy se
  zmapuje na existující jednotku, nepřevádí, nebo ve způsobu „výchozí
  Shipardu“ dostane **„založit“** (D91: dovolené, ne navrhované) —
  vznikne jednotka navíc s kódem a původem záznamu. Jednotka má přirozený
  klíč `code` (D138 — systémová jednotka ho má rovný systémovému kódu,
  [table-definitions.md](table-definitions.md) § 4) a původ; plnič dává
  klíče výchozích dat (`Standard\StandardKeys` — kódy systémových
  jednotek), takže „založit“ na kód výchozí jednotky je konflikt
  `keyTaken` a vstup do způsobu takové rozhodnutí vrací na návrh. Na
  jednotku se odkazuje přirozeným klíčem (`{"ref": "@pcs"}`, dál i
  `{"ref": "@system_code:pcs"}`), nebo položkou mapy jednotek
  (`{"map": "units", "key": …}`). **Oblast převedená dřív, než zdroj mapu
  jednotek dostal**, se nemění: po obnově map má položky k rozhodnutí,
  zamčená zůstává hotová a Převést z nich nic nezakládá, dokud je člověk
  nerozhodne (zamčenou oblast odemkne) — migrace stavu není potřeba.
- **Druhy položek** (`itemKinds`) — hlavní scénář je „výchozí Shipardu“:
  plnič `itemKinds` doplní systémové druhy (služba, zásoba, účetní
  položka, ostatní) a **typy položek zdroje jsou mapa**. Po doplnění dá
  obnova map typu se stejným kódem návrh „stejný kód“; typ, který systémový
  druh nemá, jde k rozhodnutí — zmapovat na existující druh, nepřevádět,
  nebo **založit** jako druh navíc (D91; „založit“ je tu dovolené, ne
  navrhované). Založený druh má kód (přirozený klíč `code`,
  [table-definitions.md](table-definitions.md) § 4) a původ záznamu,
  systémové druhy původ nemají. „Založit“ na kód systémového druhu je
  konflikt `keyTaken` (plnič dává klíče výchozích dat —
  `Standard\StandardKeys`). Způsob **„ze zdroje“ je platný způsob**
  (D108): zakládá druhy jen z typů zdroje — řada zdrojů má druhy na míru.
  Zdroj dat pak systémové druhy nemá a mít nemusí: **po skončení režimu
  převodu doplní `ds-upgrade` systémový druh jen typu položky, který
  žádný druh mimo koš nemá** (`ItemKindsProvisioner`, režim podle typu),
  takže se druhy stejného významu nezdvojí. Kód, který potřebuje „druh
  pro typ“ — druh podle typu ve výměnném formátu, druh účetních položek
  z nabídek —, se ptá na výchozí druh typu (`ItemKinds::defaultFor()`:
  živý systémový druh typu, jinak živý druh typu s nejnižším id), ne na
  systémový kód (`modules/economy/items/tables/economy_items_kinds.md`).

  **Pravidla účtování druhu** (D157) jsou závislé záznamy oblasti
  (`economy_accounting_rules`, `foreignKey: "item_kind"`, jen s modulem
  `economy.accounting`; `references: ["accounts"]`). Konektor je dává
  k hodnotě mapy v `createChildren` — klíč řádku (unikátní v tabulce, např.
  `<druh>-<syntetika>`), syntetika a cíl odkazem na položku mapy účtů
  (`{"map": "accounts", "key": …}`); **co je dvojice syntetika → analytika,
  říká konektor**. Pravidlo dostane jen druh, který převod **zakládá**
  — zmapovaný druh pravidla nemá (závislé řádky patří jen ke schválenému
  „založit“). Převodník pro pravidla nic zvláštního nemá: zakládají se
  cestou `AccountingRuleDocument` (syntetika, cíl stejné povahy účtu,
  podmínky, duplicita — jako uložení formuláře) s původem záznamu.
  Nevyřešený účet je nález `ChildUnresolved` a druh vznikne bez pravidla;
  pravidlo, které odmítne jeho dokument, je nález `failed` a oblast se
  v transakci nezapíše. **Povahu účtu (`account_kind`) převod
  neodvozuje** — analytika založená z mapy účtů ji má jen, když ji konektor
  pošle; bez ní pravidlo neprojde (`account_kind_mismatch`). Náhled oblasti
  ukazuje cíle pravidel sloupcem `list` nad `account` — sloupec s referencí
  vypisuje odkazovaný záznam podle `displayPattern`, ne id.
- **Daňové skupiny** (`vatGroups`, #223 U34) — `fromSource: false`, plnič
  `vatGroups`, oblast před Položkami. Zdroj převodu daňové skupiny nemá
  (starý systém vede jen sazbu na položce), takže oblast mapu nemá
  a **vlastní skupiny převod nezakládá**. Základní skupiny Shipardu
  (`standard`, `reduced`, `exemptWithCredit`, `exempt`, `outOfScope`)
  `ds-upgrade` v režimu převodu nezakládá — na rozdíl od druhů míst —
  takže je doplní až Převést ve způsobu „výchozí Shipardu“. Oblast je
  v plánu i kvůli pravidlu odkazů: položka smí odkazovat jen do tabulky
  oblasti z `references`. Skupinu jde hledat systémovým kódem
  (`exchangeLookupColumns` tabulky). **Rozpracovaný převod** dostane
  oblast po `ds-upgrade` jako nerozhodnutou — krok Položky není hotový,
  dokud u ní nezazní způsob, Převést a Hotovo.
- **Položky** (`items`) — `references: ["units", "itemKinds",
  "vatGroups", "accounts"]`.
  Konektor posílá druh odkazem na položku mapy druhů, jednotku odkazem
  `@system_code:…` (jednotka shodná s výchozí), nebo položkou mapy
  jednotek (vlastní jednotka zdroje, D139), daňovou skupinu odkazem na
  systémový kód základní skupiny (`{"ref": "@system_code:reduced"}`;
  položka bez skupiny sloupec nenese) a účet účetní položky odkazem
  na položku mapy účtů;
  **typ položky neposílá** — určuje ho druh (`ItemDocument::beforeSave`).
  Mapa položek (D106): použitá v převáděném období = návrh „založit“,
  ostatní „nepoužito“; kandidáta „stejný kód“ nemá. Dvě hodnoty zdroje se
  stejným kódem, obě „založit“: druhá je konflikt `keyTaken` — člověk ji
  převede pod jiným kódem, sloučí s první, nebo nepřevede (§ 6 → Řešení
  konfliktu klíče). Dokud Jednotky nejsou převedené, je odkaz na jednotku
  nález `notFound`; vlastní jednotka bez rozhodnutí v mapě jednotek
  `undecided`, se schváleným „založit“ před převodem Jednotek
  `notCreated`; typ bez rozhodnutí `undecided`; účet, který mapa účtů
  nepřevádí, `notConverted`; daňová skupina, která v cíli není (oblast
  Daňové skupiny ještě nepřevedená), `notFound`. Nálezy řeší rozhodnutí v odkazované oblasti,
  mapa položek se nemění.

### Krok Příprava dokladů (D109, D110, D112)

Co doklady potřebují mít připravené, než se začnou převádět. Krok stojí
na Číselnících a Osobách; zvláštní kód v převodníku nemá — všechny tři
oblasti jsou běžné oblasti s tabulkou.

- **Druhy dokladů** (`docKinds`, D159) — první oblast kroku, `optional`,
  bez výchozích dat (Nový Shipard výchozí druhy nemá), `requiresModules:
  ["docs.core"]`. Mapa druhů zdroje 1:1: druh se zakládá s kódem
  (přirozený klíč `code`), názvem a typem dokladu a s původem záznamu;
  druh, který zdroj vede v archivu, konektor dodá s `createArchived` a
  vznikne v archivu (D142 — tabulka má stavy s archivem). **Pravidla
  účtování** druhu jsou závislé záznamy jako u druhů položek (výše, D157;
  `foreignKey: "doc_kind"`, `references: ["accounts"]`). Náhled: tabulka
  s viewerem `docs.core.kinds` — kód, název, typ dokladu, účty
  z pravidel, původ.

- **Číselné řady** (`numberSeries`) — řada dokladů má od D110 původ
  záznamu a přirozený klíč `code`
  (`modules/docs/core/tables/docs_core_number_series.md`), takže jde
  převést jako každý jiný číselník. Oblast má dva způsoby plnění ze dvou
  stran:
  - **„ze zdroje“** — řady zdroje se zakládají cestou dokumentu řady
    (kód, typ dokladu, název, kód v čísle, vzorec čísla, restart)
    s původem — řady i vzorce čísel zůstávají, jak je firma zná; doklady
    kroku Doklady na ně navazují (pořadí čísla podle vzorce řady, D111,
    § 6b). Obnova map dá
    návrh „založit“ řadě použité v převáděném období, „nepoužito“
    ostatním. Řadu typu dokladu, který Nový Shipard nemá, dodá konektor
    jako blokovanou (`createBlocked`): „založit“ u ní nejde, a je-li
    v období použitá, zůstane bez návrhu k rozhodnutí (typicky
    „nepřevádět“),
  - **„výchozí Shipardu“** — plnič `numberSeries` založí výchozí řadu
    každému typu dokladu, který řadu nemá a jehož řada se neváže na
    pokladnu ani sklad; **řady zdroje se na ně mapují** (D86). Vlastní
    řadu navíc jde schválit jako „založit“ (D91); „založit“ na kód výchozí
    řady je konflikt `keyTaken` (plnič dává klíče výchozích dat,
    `Standard\StandardKeys`).

  **Druh dokladu na řadě** (D160): `references: ["docKinds"]` — konektor
  posílá `doc_kind_mode` a výchozí druh `doc_kind` odkazem na položku mapy
  druhů. Když se druh nepřevádí (oblast „nepřevádí se“ nebo položka
  „Nepřevádět“), je odkaz **prázdná hodnota** (U5, níže Odkazy
  v hodnotách): řada s výběrem druhu vznikne bez výchozího druhu, řadu
  s pevným druhem odmítne `NumberSeriesDocument` (pevný režim chce výchozí
  druh) — nález `failed`, řeší ho převod druhu nebo „Nepřevádět“ u řady.

  **Zdroj dat s hotovou Přípravou dokladů** (převedenou před D159): nic se
  nemigruje. Oblast Druhy dokladů přibude nerozhodnutá a jde rozhodnout,
  převést a zamknout při zamčených řadách — zamyká se rozhodnutí, ne krok.
  Po obnově map nesou Druhy položek, Číselné řady a Doklady nové hodnoty;
  zamčené oblasti jsou `lockedToConvert` a Převést je doplní.

  Řady vázané na pokladnu oblast nepřevádí ani nedoplňuje — vznikají
  s pokladnou v oblasti Pokladny (D143, výše), původ nemají a oblast je
  nevidí. Řady vázané na sklad převod zatím nenese. Odesílatele e-mailu,
  autora dokladů a platnost řady převod neplní.
- **Registrace DPH** (`vatRegistrations`) — přesunuté z Úvodního
  nastavení, protože **správce daně je osoba**: `references: ["persons"]`
  a konektor posílá `tax_office_person` odkazem `{"map": "persons",
  "key": …}` (§ 2 „Odkazy v hodnotách“). Převodník pro to nic zvláštního
  nemá:
  - osoba „založit“ → správce daně je osoba, kterou oblast Osoby
    převedla; „zmapovat“ → osoba, na kterou položka mapy osob ukazuje,
  - osoba bez rozhodnutí je nález `undecided`, osoba „nepřevádět“ nález
    `notConverted` — registrace se nezaloží, už založená zůstane beze
    změny a oblast není vyrovnaná. Řeší to rozhodnutí v **mapě osob**,
    mapa registrací se nemění,
  - registrace bez správce daně ve zdroji sloupec nenese — bez nálezu,
  - sloupec je editovatelný i V pořádku, takže doplnění nebo změna
    správce daně u registrace, kterou převod už založil, je běžná
    aktualizace.

  **Zdroj dat s registracemi převedenými ještě v Úvodním nastavení**:
  evidence oblastí je po `id` oblasti, krok je jen v plánu — nic se
  nemigruje. Po `ds-upgrade` jsou registrace vidět v Přípravě dokladů,
  dál zamčené; nese-li konektor nově správce daně, je oblast
  `lockedToConvert` a Převést ho doplní. Zamčená oblast teď patří
  poslednímu kroku, takže podle pravidla „odemyká se odzadu“ drží
  oblasti Číselníků, Osob a všeho před nimi.

### Krok Místa (D121–D123)

Číselník míst ([places.md](places.md)) se převádí jako každý jiný
číselník — s jedním rozdílem: místa tvoří **strom** a nadřazené místo je
položka téže mapy. Krok stojí jen na Úvodním nastavení a nic na něj
nečeká.

- **Druhy míst** (`placeKinds`) — `fromSource: false`, plnič `placeKinds`.
  Seed druhů (jeden na typ místa) zakládá `ds-upgrade` **bezpodmínečně**,
  i v režimu převodu (`PlaceKindsProvisioner`, [places.md](places.md)
  § 6), takže způsob „výchozí Shipardu“ typicky nic nedoplní a oblast je
  hned vyrovnaná. Oblast je v plánu kvůli pravidlu odkazů — odkaz smí
  mířit jen do tabulky oblasti z `references` — a aby zdroj dat se
  smazaným seedovým druhem šel doplnit. Mapu oblast nemá; druhy nemají
  přirozený klíč ani původ, jen hledání podle systémového kódu
  (`exchangeLookupColumns`).
- **Místa** (`places`) — volitelná oblast (`optional`: zdroj bez míst ji
  nepřevádí; způsob smí navrhnout konektor, `AreaModeSource`),
  `references: ["placeKinds"]`, `treeColumn: "parent"`. Konektor posílá
  kód, název, druh odkazem `{"ref": "@system_code:<typ>"}` a nadřazené
  místo odkazem `{"map": "places", "key": …}`; pořadí mezi sourozenci
  neposílá — dá ho dokument místa v pořadí zápisu. Místo má od D122
  přirozený klíč `code` **bez unikátního indexu** a původ záznamu. Kód je
  v cíli jedinečný jen mezi sourozenci, pro převod ale klíč celé tabulky:
  konektor dodává kódy jedinečné v celé mapě a druhé místo se stejným
  kódem, i pod jiným nadřazeným, je konflikt `keyTaken`. Kandidáta
  „stejný kód“ mapa nemá. Co je „použité“ místo, říká konektor —
  typicky místo, které zdroj nemá v archivu (archivované dostane návrh
  „nepoužito“).
- **Jemnější druhy** (Kancelář, Byt, Sklad…) převod nezná — místa
  dostávají seedový druh svého typu. Druh místa převedeného ze zdroje se
  mění ručně **až po skončení převodu**: dřív ho další Převést vrátí na
  hodnotu konektoru (řádek s původem patří převodníku, D71).

### Náhled oblasti (D99, D101)

Deklarace `preview` jsou čistá data (`Areas\Preview\PlanPreview`,
`PreviewColumn`); obsah skládají třídy v `Ui\Preview\` — registr
`AreaPreviews::CLASSES` (druh → třída s rozhraním `AreaPreview`), kontext
`PreviewContext`, výsledek `PreviewResult` (počty řádků v cíli a bloky
sdílených typů obsahu).

| Druh | Oblasti | Co ukáže |
|------|---------|----------|
| `parameters` | Parametry zdroje dat, Parametry osnovy | tabulka parametrů jako v detailu oblasti (`AreaTelling::settingsTable()`); nejde-li plán parametrů spočítat, důvod |
| `table` | Fiskální roky, Saldokonta, Bankovní účty, Střediska, Jednotky, Druhy položek, Číselné řady, Registrace DPH | živé řádky cílové tabulky ve sloupcích z deklarace, nejvýš 20 (`PreviewContext::ROWS_SHOWN`), pak „a dalších N“ |
| `ownPerson` | Vlastní firma | vlastnosti osoby s příznakem vlastní firmy: název, kód, IČO, DIČ, sídlo, počet adres a bankovních účtů, původ |
| `persons` | Osoby | souhrn místo řádků: počty podle typu, z toho s původem převodu, adresy a bankovní účty; vlastní firma se nepočítá; odkaz do agendy Osoby |
| `accounts` | Účty | strom osnovy se starými účty (níže) |
| `items` | Položky | souhrn místo řádků (`ItemsPreview`, jeden agregační dotaz): počty podle typu položky, z toho s původem převodu; počet účetních položek bez účtu v účetnictví, jen když nějaké jsou (sloupec účtu přidává rozšíření účetnictví — bez něj řádek chybí); odkaz do agendy Položky |

- **Sloupec náhledu `table`** je jeden ze čtyř druhů: `{column}` — sloupec
  cílové tabulky vypsaný podle své definice (datum, číselník, odkaz na
  záznam), `fallback` = sloupec, který se vypíše, když je první prázdný,
  `optional` = sloupec z rozšíření jiného modulu, který ve zdroji dat být
  nemusí (účet v účetnictví u bankovních účtů — bez něj se sloupec náhledu
  vynechá); `{count: <tabulka>, foreignKey}` — počet řádků závislé
  tabulky; `{list: <tabulka>, foreignKey, column}` — hodnoty sloupce
  závislé tabulky, nejvýš tři a „+N“; `{origin: true}` — „ze zdroje“
  u řádku s původem převodu. Popisek `label` (+ `:cs`, `:en`) je nepovinný
  u `column` (jinak název sloupce z definice tabulky).
- **Řádek s původem převodu je odkaz** `open_detail` na záznam, má-li
  náhled `viewer`.
- **Úvodní věta** (`Ui\Preview\PreviewSentence`, čistá funkce): kolik
  řádků oblasti je v cíli a kolik z nich má původ převodu, a co udělá
  Převést podle plánu převodu oblasti („Převést založí 11, aktualizuje 2“ /
  „Převést nic nezapíše“; u výchozích dat kolik výchozích řádků chybí).
  Nerozhodnutá oblast: „Oblast zatím nemá způsob.“ a náhled cíle.
- **Náhled čte cíl hromadně** — počty agregací, řádky jedním dotazem a pro
  každý sloupec `count`, `list` a odkaz na záznam jeden dotaz nad
  zobrazenými řádky; žádný dotaz na řádek.
- **Účty jako strom** (D101, `AccountsPreview` + čisté `AccountTree`): blok
  typu `tree` ([viewer-tree.md](viewer-tree.md) § 5.5) se všemi živými
  účty cílové osnovy. Rodič se hledá podle úrovně — skupina pod třídou
  (`g1`), syntetika pod skupinou (`g2`), analytika pod syntetikou (`g3`);
  účet, jehož rodič v osnově chybí, je kořen. Sourozenci jdou podle čísla
  účtu, třídy jsou rozbalené (`expandDepth: 1`). Sloupce: **Účet** (číslo
  a název), **Povaha účtu** (`account_kind`), **Původ** („ze zdroje“
  u řádku s původem převodu, „systémový“ u `is_system`) a **Staré účty** —
  klíče zdroje, které na účet vedou: položky mapy účtů se schváleným
  „zmapovat“ na `@<číslo>` a řádek s původem (založit); nejvýš tři
  (`AccountsPreview::OLD_SHOWN`), pak „+N“. Čte třemi dotazy (počty, účty,
  položky mapy). Strom se neořezává: nad strop `TreeContent::MAX_ROWS`
  (5 000) vyjde místo něj hláška s počtem a účty se nečtou.
- **Nový druh náhledu** = konstanta v `PreviewKinds` (u druhu pro jednu
  tabulku i v `TABLES`), třída v `Ui\Preview\` a řádek v
  `AreaPreviews::CLASSES`; registr a třídy drží pohromadě test.

### Evidence oblastí a způsob (D67)

Tabulka **`imports_core_areas`** — řádek na oblast plánu, unikátní `area`.
Evidence je jedna na zdroj dat: plán se týká jediného otevřeného zdroje
převodu (D75, níže).

| Sloupec | Obsah |
|---------|-------|
| `area` | id oblasti plánu |
| `mode`, `mode_by`, `mode_at` | způsob plnění, kdo a kdy ho zvolil |
| `locked`, `locked_by`, `locked_at` | zámek Hotovo |
| `converted_at` | poslední potvrzený běh Převést |
| `proposed_mode`, `proposed_reason` | způsob, který navrhuje zdroj, a o co se opírá (D82); zapisuje celá obnova map, `NULL` = zdroj nic nenavrhuje |
| `convert_findings` | JSON nálezů posledního běhu Převést, které plán převodu nezná (níže) — `[{kind, sourceKey, label, message}]`; `NULL` = žádné |

Řádky zakládá `Areas\AreasProvisioner` (`provisioners`, s každým
`ds-upgrade`, i v režimu převodu) a zápisové cesty; čtení bere chybějící
řádek jako nerozhodnutou, nezamčenou oblast. Jediný zápis je
`Areas\AreaStore`.

**Způsob** (`Areas\AreaMode`, texty `imports.core.areaModes`):

| Způsob | Význam | Kdy jde zvolit (`AreaModeRules`) |
|--------|--------|----------------------------------|
| `undecided` | nikdo nerozhodl | výchozí; zvolit nejde — vrací ho jen Reset oblasti (níže) |
| `source` | tabulku plní Převést podle mapy; parametry oblasti `settings` nastaví Převést podle návrhů zdroje | otevřený zdroj má mapu oblasti; u oblasti `settings` jeho konektor navrhuje parametry (`SettingsSource`, jinak pravidlo `noSettingsSource`); ne u oblasti `fromSource: false` (pravidlo `notFromSource`) ani `sourceMode: false` (pravidlo `noSourceMode`, D137) |
| `manual` | tabulku plní lidé, převodník do ní nezapisuje; parametry rozhoduje člověk v Nastavení | vždy |
| `standard` | tabulku plní **výchozí data Shipardu** — Převést doplní, co z nich chybí (D84), a založí **vlastní záznamy** položek se schváleným „založit“ (D91) | jen oblast s plničem `standard` (jinak pravidlo `noStandard`) |
| `skip` | oblast se vynechá — je hotová bez zámku | oblast `optional`, nebo oblast, kterou **nepotřebuje žádná převáděná oblast** (`ScopeResolver::neededBy()` nad skutečnými způsoby, nerozhodnutá se počítá; jinak pravidlo `neededBy` jmenuje, kdo ji potřebuje); nikdy oblast `scope.always` (pravidlo `notOptional`) — #225 D3 |

Způsob jde měnit jen u nezamčené oblasti. `Areas\AreaModes::change()` drží
se způsobem `skip` **politiku mapy**: přechod na `skip` ji nastaví na
`skip`, jiný způsob vrátí mapě se `skip` výchozí politiku konektoru; mapa
se změněnou politikou hned projde obnovou (návrhy na politice závisí).
Všechno v jedné transakci. Akce záznamu **Způsob**
(`Actions\AreaModeAction`, dialog se selectem nabízených způsobů; u oblasti
s výchozími daty pod výběrem říká, co způsob „výchozí Shipardu“ doplní
a co se doplní v každém způsobu).

**Mapa v oblasti, kterou neplní zdroj** (D86, D91). Ve způsobech `manual`
a `standard` mapa převádí hodnoty zdroje na záznamy, které v cíli už jsou.
„Založit“ řídí dvě pravidla oblasti (pro mapu `MapStore::allowsCreate()` /
`proposesCreate()` nad `MapStore::areaOf()`):

| Pravidlo | `source` | `standard` | `manual` | Kdo se ptá |
|----------|----------|------------|----------|------------|
| `PlanArea::allowsCreate(mode)` — smí položka dostat **schválené** „založit“ | ano | **ano** | ne | `EntryDecisions::approve()`, `MapEntryDocument::validate()`, `MapEntryForm` (nabídka akcí), `PlanStatus` (`mapPending`), filtr „K rozhodnutí“ |
| `PlanArea::proposesCreate(mode)` — **navrhuje** obnova map „založit“ | ano | ne | ne | `MapRefresher`, `EntryDecisions::reset()`, `AreaModes` (kdy mapu obnovit) |

- **„ručně“** (D86): schválení „založit“ odmítne
  `EntryDecisions::approve()` i formulář položky
  (`MapEntryDocument::validate()`, jeden text
  `EntryDecisions::notBuiltText()`); formulář volbu ani nenabídne. Oblast
  je `toDecide`, dokud má ve snímku položku bez platného rozhodnutí
  (`AreaStatus::$mapPending` z `MapCounts::toDecide(false)`),
- **„výchozí Shipardu“** (D91): „založit“ se **nenavrhuje** — o vlastním
  záznamu navíc k výchozím datům (analytický účet, který výchozí osnova
  nemá) rozhoduje člověk ve formuláři položky. Schválené „založit“ je
  rozhodnutí jako každé jiné: Převést záznam založí **s původem** a Začít
  znovu ho postaví znovu (níže). Formulář u položky, jejíž klíč výchozí
  data mají, radí ji zmapovat (`formTexts` → `entry.defaultKeyHint`),
- **změna způsobu** (`AreaModes::change()`): vstup do `manual` vrací
  **všechna** schválená „založit“ mezi nerozhodnuté; vstup do `standard`
  jen ta, jejichž klíč (`create_values` sloupce `exchangeKey`) **mají
  výchozí data** — po Převést by na ně byl konflikt a obnova map je
  navrhne jako „stejný kód“. Ostatní „založit“ zůstávají, i po Resetu
  oblasti a novém vstupu (`MapStore::revertApprovedCreates()` s klíči).
  Mapa se obnoví při změně politiky, při změně `proposesCreate` a po
  vrácení,
- **klíče výchozích dat** dává **vlastní plnič oblasti** přes volitelné
  rozhraní `Standard\StandardKeys` (`keys()` — všechny klíče seedu bez
  ohledu na cíl; má ho `AccountChartFill` nad
  `AccountChartProvisioner::numbers()`), čte je
  `StandardReader::keysOf(PlanArea)`. Plnič, který doplnit nemůže (chybí
  druh osnovy), vrací prázdný seznam — „založit“ zůstanou a kolizi ukáže
  až Převést. Plniče `ensure` se neptá: běží až po plánu z mapy, záznam
  ze zdroje má před nimi přednost.

**Která položka čeká na rozhodnutí**, říká jediné pravidlo
`Maps\PendingEntries` — predikát nad řádkem (`isPending()`: položka je ve
snímku a nemá schválené rozhodnutí, nebo má schválené „založit“ tam, kde
neplatí) a totéž jako podmínka SQL (`condition()`). Predikátem počítá
`MapCounts::toDecide()` a skupina `ToDecide` plánu převodu, podmínkou
filtruje agenda Položky map (filtr „K rozhodnutí“, § 7); shodu hlídá
`StandardModeTest`.

Oblast s odvozenými rozhodnutími (`decisions`, fiskální roky) je výjimka
z obou pravidel — o jejích položkách člověk nerozhoduje. Nerozhodnutá
oblast návrhy „založit“ dostává dál, takže Převzít úvodní nastavení se
nemění.

**Návrh způsobu od zdroje** (D82, `AreaStore::proposedModeOf()`,
`AreaStatus::proposedMode()`): dokud o oblasti nikdo nerozhodl, je návrh
**výchozí hodnotou** dialogu a pod výběrem je jeho důvod; zapíše se až
uložením dialogu. Zvolení jiného způsobu návrh nemaže — zůstává v evidenci
a detail oblasti ho ukazuje jako informaci, dokud se od zvoleného způsobu
liší. Stav oblasti ani kroku návrh nemění.

### Stav oblasti a kroku

Stav se **neukládá** — dopočítává ho `Areas\PlanStatus` nad
`Overview\ConversionStatus` (mapy a jejich aktuálnost se nečtou dvakrát);
navíc jeden dotaz na evidenci oblastí a dva na každou oblast ve způsobu
`source` a `standard` s mapou. Oblast `settings` stojí jeden dotaz na nastavení a ve způsobu
`source` čtení návrhů konektoru ze snímku (`Areas\SettingsDiffReader`).
Oblast s výchozími daty stojí jeden dotaz na tabulku za plnič
(`Standard\StandardReader`), oblast s mapou mimo způsob `source` dva
dotazy na řádky s původem (`AreaDiffReader::lineageRows()`).

| Stav oblasti (`AreaState`) | Kdy |
|----------------------------|-----|
| `undecided` | způsob není zvolený |
| `ready` | `manual` bez položek mapy k rozhodnutí; `source` — plán převodu nemá co zapsat ani žádný nález a nic nechybí z výchozích dat a parametrů způsobu; `standard` — nic nechybí, položky mapy jsou rozhodnuté a plán vlastních záznamů nemá co zapsat ani žádný nález |
| `stale` | `source` a mapa chybí nebo není aktuální (§ 7) — i u zamčené oblasti. Oblast `settings`: návrhy zdroje nejdou přečíst — konektor nemá `SettingsSource`, zdroj nemá aktivní snímek, konfigurační soubor není platný JSON |
| `mismatch` | „Data z jiného způsobu“ (D89): oblast ve způsobu `skip`, `manual` nebo `standard` má v cílové tabulce řádky s původem z položek své mapy — ve způsobu `standard` mimo řádky schválených „založit“ (D91) — i zamčená (níže) |
| `toDecide` | položky mapy čekají na rozhodnutí — ve způsobech `source` a `standard` (po doplnění výchozích řádků), ve způsobu `manual` včetně schválených „založit“, která tam neplatí (D86); **schválené „zmapovat“ na cíl, který v cílové tabulce není** (#195 D152, nález `targetMissing` níže) — ve všech třech způsobech s mapou, ve způsobech `source` a `standard` až když Převést nemá co zapsat; oblast `settings` ve způsobu `manual` s parametrem, který nikdo nerozhodl |
| `conflict` | „Konflikt“ (#225 D12, D19): odemčená oblast s mapou ve způsobu `source` nebo `standard`, kde Převést **nemá co zapsat**, výchozí data jsou doplněná a plán hlásí aspoň jeden **konflikt kódu** položky mapy (`AreaDiff::keyConflicts()`, důvod `keyTaken`) — bez ohledu na ostatní nálezy; Převést je nezmění, řeší se u položek (níže) |
| `findings` | „Nejde převést“ (#225 D19): odemčená oblast ve způsobu `source` nebo `standard`, kde Převést **nemá co zapsat**, konflikt kódu není a zbývají **jiné nálezy** — blokovaný záznam, nevyřešený odkaz, závislý záznam, který ve zdroji zmizel, konflikt `keyChanged` / `noValues` / `inputMissing`, konflikt parametru, výchozí data, která plnič doplnit nemůže. Převést je nezmění; důvody říká plán převodu oblasti (níže) |
| `toConvert` | `source` nebo `standard`, rozhodnuto a **Převést má co zapsat** (#225 D19) — plán mapy má operace, chybí výchozí řádky `ensure` / `standard`, které doplnit jdou, nebo parametr způsobu. Nález vedle zápisů stav nemění — o konfliktech a nálezech pak mluví řádek oblasti a vedlejší tlačítko (§ 7) |
| `lockedToConvert` | zamčená oblast ve způsobu `source` nebo `standard`, jejíž cíl neodpovídá — „Hotovo, k převedení“; i zamčená oblast kteréhokoli způsobu s mapou, jejíž schválené položky míří na cíl, který neexistuje (#195 — Převést ji nezmění, řeší se odemčením a novým rozhodnutím) |
| `done` | oblast ve způsobu `skip` — **i bez zámku** (#225 D3; nezamčená nedrží zámky dřívějších kroků a Reset oblasti dřívějšího kroku ji nevrací); zamčená oblast (Hotovo): způsob `manual`, u `source` a `standard` cíl odpovídá — u `standard` výchozí data i vlastní záznamy — a žádná schválená položka mapy nemíří na cíl, který neexistuje |

Ve způsobu `standard` jde **nejdřív Převést, pak rozhodovat**: dokud
chybí výchozí řádky, je oblast `toConvert` i s nerozhodnutými položkami
mapy — návrh „stejný kód“ má smysl až nad doplněnou tabulkou. Pak jde
`toDecide` → (schválená „založit“) `toConvert` → `ready`. **Plán převodu
oblasti** se ve způsobu `standard` čte týž jako ve způsobu `source`
(`AreaStatus::$diff`); neaktuální mapa ho nezastaví — stav `stale` patří
jen způsobu `source`. Zamčená oblast s novými hodnotami snímku je hlásí
jako oblast ze zdroje (`AreaStatus::hasNewValues()`).

**Cíl, který neexistuje** (#195 D151, D152). Schválené „zmapovat“, jehož
cíl v cílové tabulce není — smazaný řádek, řádek v koši, nebo klíč, který
drží dva záznamy; totéž pravidlo jako `ReferenceResolver::findByColumn()`
a `TargetTables::refProblem()`, v SQL `TargetTables::targetMissingCondition()`
—, je nález plánu `targetMissing` (níže). Odemčená oblast s ním je
`toDecide` ve všech třech způsobech s mapou — ve způsobu `manual`, který
plán převodu nemá, dává počet jeden dotaz
(`AreaDiffReader::targetMissingCount()`); zamčená je `lockedToConvert`
i ve způsobu `manual`. **Nejdřív Převést** platí i tady: dokud má plán
operace nebo chybí výchozí řádky či parametr způsobu, je oblast
`toConvert` a nález k rozhodování nevede — po přestavbě by jinak Účty
hlásily K rozhodnutí kvůli systémovým účtům, které fáze `convert`
vzápětí založí. Jediné místo pravidla je
`AreaStatus::targetMissingToDecide()` (`AreaState::of()` bere počet
z plánu, bez plánu z parametru); čte ho rada (§ 7) a
`PlanStatus::lockedToConvert()`, které zamčenou oblast drženou jen tímto
nálezem nepočítá — Převést vše by ji neměnilo. Položka mimo snímek
(`present = 0`) nález nedává.

**Konflikt a Nejde převést** (#225 D12, D19). Invariant: **`toConvert`
znamená, že Převést má co zapsat.** Oblast, které zbyly jen nálezy, dřív
hlásila „K převedení“ a radila Převést, které nic nezměnilo — a konflikt
vedle jiného nálezu zůstal úplně bez tlačítka. Pravidlo má stejný tvar
jako cíl, který neexistuje — **nejdřív Převést, pak řešit**: dokud má plán
operace nebo jdou doplnit výchozí řádky či parametr způsobu, je oblast
`toConvert`. Když už zapsat není co:

- aspoň jeden **konflikt kódu** (`keyTaken` — jediný, který umí akce
  Vyřešit konflikt, § 6) → `conflict`, i když vedle něj jsou jiné nálezy;
- jinak jakýkoli jiný nález → `findings`. Platí i pro oblast `settings`
  (konflikt parametru `settingDiffers`, chybějící nebo neplatný návrh)
  a pro způsob `standard`: výchozí data, která plnič doplnit nemůže, mají
  před konfliktem přednost (bez nich rozhodování nedává smysl) a konflikt
  je pak vedlejší tlačítko.

Počty jsou na jednom místě — `AreaStatus`: `conflicts()` (konflikty kódu
bez ohledu na cokoli), `conflictsToResolve()` (totéž, jen když Převést
nemá co zapsat a výchozí data jsou doplněná), `stuckFindings()` (ostatní
nálezy mapy mimo cíl, který neexistuje, + nálezy výchozích dat)
a `findingsToShow()` (totéž, jen když Převést nemá co zapsat). Čtou je
stav, rada (§ 7: `ResolveConflicts` / `ShowFindings`, u zamčené oblasti
`…Locked` → Odemknout), štítky a tlačítka řádku
a `PlanStatus::lockedToConvert()`, které zamčenou oblast drženou jen
konflikty nebo nálezy nepočítá (Převést vše by ji neměnilo). Zamčená
oblast zůstává `lockedToConvert`.

Pravidlo „**odemčená nehotová oblast otevřeného kroku má vždy hlavní
tlačítko**“ hlídá `AreaButtonInvariantTest` tabulkou způsob × nálezy ×
zápisy × zámek.

**Hotovo zamyká rozhodnutí, ne převod** (D67, D72). Zamčená oblast ve
způsobu `source` je `done`, jen dokud plán převodu oblasti nemá co založit,
aktualizovat, archivovat ani obnovit — u záznamů oblasti ani u závislých —
a nemá nález (`AreaDiff::isSettled()`). Po přestavbě je cíl prázdný, takže zamčené
oblasti jsou `lockedToConvert`, dokud je Převést nepostaví znovu. Položky
k rozhodnutí, které přinesl nový snímek, zamčenou oblast z `done`
nevyhodí — o nich se rozhoduje až po odemčení.

Krok (`StepState`) je `locked`, dokud není hotový některý krok z
`requires`; jinak má **nejhorší** stav svých oblastí v pořadí `undecided` >
`stale` > `mismatch` > `toDecide` > `conflict` > `findings` > `toConvert` >
`lockedToConvert` > `ready` > `done`.
Krok je tedy hotový, až jsou jeho oblasti zamčené **a** převedené — po
přestavbě navazující kroky čekají, dokud předchozí krok není znovu
převedený. Názvy a styly stavů dávají cfgItemy `imports.core.areaStates`
a `stepStates` (hlídané proti enumům).

### Plán převodu oblasti

`Areas\AreaDiff` — čistý výpočet nad položkami mapy a řádky cílové tabulky
(`AreaDiffReader`: jeden dotaz na položky — s existencí cíle schválených
„zmapovat“ jako sloupcem `target_missing` z `TargetTables::targetMissingCondition()`,
poddotaz přes index klíče cílové tabulky (#195) —, jeden na cíl — řádky s původem
**položek mapy oblasti** a řádky, které drží klíč některého schváleného
„založit“ — a jeden na každou závislou tabulku oblasti). Řádky s původem
položek mapy vybírá **poddotaz nad tabulkou položek** (`source_ref IN
(SELECT source_key FROM imports_core_map_entries WHERE map = …)`), ne
seznam klíčů v dotazu — mapa osob má tisíce položek. Stejně se vybírají
nadřazené řádky závislých tabulek a počet řádků z jiného způsobu
(`lineageRows()`, `COUNT(*)` v SQL). Seznamem zůstávají jen klíče
schválených „založit“.

**Před výpočtem** čtečka k hodnotám konektoru přidá **vstupy založení**
položky (D127, `CreateInputs::values()` — enum skalárem, odkaz jako
`{"ref": "@klíč"}`; čtečka k tomu dostává definici mapy od konektoru),
takže se dál chovají jako ostatní hodnoty: změněný vstup u převedeného
záznamu je aktualizace, odkaz, který vyřešit nejde, nález `unresolved`.
**Nevyplněný nepovinný vstup nullable sloupce je `null`** — prázdné pole je
záměr člověka a hodnotu v cíli smaže; u sloupce, který `null` nést nemůže,
se nevyplněný vstup vynechá. Pak hodnoty ořízne na sloupce, které
tabulka (i závislá) ve zdroji dat má — sloupec rozšíření vypnutého modulu
se vynechá, plán i zápis vidí totéž — a **vyhodnotí odkazy** (D102,
`Areas\ValueReferences`, níže → Odkazy v hodnotách): do výpočtu jdou
hodnoty s id místo odkazů a seznam odkazů, které vyřešit nejdou.

| Skupina (`AreaDiffGroup`) | Kdy |
|---------------------------|-----|
| `toDecide` | položka ve snímku bez schváleného rozhodnutí |
| `create` | schválené „založit“, řádek s původem položky neexistuje a klíč je volný |
| `update` | řádek s původem existuje a liší se od hodnot konektoru (porovnání je volné: mezery, čísla, data, boolean) |
| `archive` | řádek s původem, jehož položka už „založit“ není (nepřevádět, jiný cíl, zmizela ze snímku) |
| `restore` | schválené „založit“, řádek s původem je v archivu nebo v koši |
| `conflict` | klíč drží řádek bez původu této položky (`keyTaken`), řádek s původem má jiný klíč (`keyChanged`), konektor nedal hodnoty (`noValues`), schválenému „založit“ chybí povinný vstup založení (`inputMissing`, D127 — položka zároveň čeká na rozhodnutí; řádek se nezakládá ani neaktualizuje, text `create.inputMissing`) |
| `unchanged` | řádek odpovídá |
| `blocked` | schválené „založit“, kterému konektor dal `create_blocked` — nález s textem konektoru; existující řádek s původem se nemění |
| `childCreate` | závislý řádek zdroje, který pod nadřazeným záznamem v cíli není |
| `childUpdate` | závislý řádek v cíli je a liší se od hodnot konektoru |
| `childGone` | závislý řádek v cíli s původem, který zdroj už nedodává — **nález**, převod ho nemaže; text nálezu říká cestu (smazat ho ve zdroji dat ručně). **Řádek v koši nález není** — člověk ho smazal (tabulka se stavy; koš závislé tabulky dává čtečka v `childTrash`, archiv koš není). Řádek v koši, který zdroj dodává, se páruje dál: převod ho nezakládá znovu ani nevrací z koše |
| `unresolved` | schválené „založit“ s odkazem, který nejde vyřešit na záznam cíle (D103) — **nález**; řádek se nezakládá ani neaktualizuje, existující zůstává, jak je, a jeho závislé řádky se nesrovnávají |
| `childUnresolved` | závislý řádek zdroje s odkazem, který vyřešit nejde — **nález**; řádek se přeskočí (ten v cíli není „zmizelý“), ostatní řádky téže položky se srovnají |
| `targetMissing` | schválené „zmapovat“ (`approved` / `map`) ve snímku, jehož cíl v cílové tabulce není (#195 D151) — **nález**; nic se nezapisuje, oblast není vyrovnaná a nejde zamknout, řeší ji nové rozhodnutí položky (`key` = klíč cíle bez `@`, u prázdného nebo neplatného `target_ref` `null`; text `convert.targetMissing` jmenuje cíl) |

**Záznam držený v archivu** (D142, položka s `create_archived` a schváleným
„založit“, kterému nic nebrání) má cílový stav archiv, ne V pořádku —
`AreaDiffItem::$archived`:

| Řádek s původem položky | Skupina |
|-------------------------|---------|
| není | `create` — Převést ho založí V pořádku a hned přesune do archivu |
| v archivu | `update` / `unchanged` (**ne** `restore`) |
| živý | `archive` — i se změnami hodnot |
| v koši | `restore` — zpět do archivu |

Archivovaný řádek s příznakem je tedy vyrovnaný: oblast jde označit
Hotovo a přestavba ji postaví stejně. Bez příznaku beze změny —
archivovaný řádek i řádek v koši se obnovuje do stavu V pořádku. Zmizí-li
příznak ve zdroji, další Převést řádek obnoví; přibude-li, archivuje ho.

- Páruje se **podle původu**, nikdy podle klíče — řádek bez původu patří
  lidem a převodník ho nemění.
- **Oblast vidí jen řádky své mapy** (D79): řádek je „její“, když má původ
  druhu zdroje **a** jeho `source_ref` je klíč položky mapy oblasti. Řádek
  s původem z jiné mapy nad stejnou tabulkou (vlastní firma × osoby) pro
  ni není k archivaci — nanejvýš drží klíč (`keyTaken`). Stejně se filtrují
  nadřazené řádky závislých tabulek.
- **Původ se po založení nemění** (D92, `docs/table-definitions.md` § 9):
  řádek, který převod založil, zůstává oblasti, i když ho později
  aktualizuje výměnný formát s jiným druhem zdroje.
- **Klíč se nikdy nemění.** Řádek s původem a jiným klíčem je konflikt
  (`keyChanged`). Klíč od člověka (`create_key`, § 6) je součást hodnot
  pro založení už při čtení plánu, takže řádek založený pod ním konflikt
  není.
- Řádek s původem **v koši** se bere jako archivovaný: jeho klíč dál drží
  unikátní index, takže se obnovuje, nezakládá znovu.
- **Závislé řádky** se srovnávají u nadřazeného záznamu, který se zakládá,
  aktualizuje, obnovuje nebo je beze změny. Párují se podle `source_ref`
  **jen pod svým nadřazeným záznamem**: řádek s tímtéž klíčem pod jiným
  záznamem je pod novým „založit“ a pod starým „chybí ve zdroji“. Závislý
  řádek bez původu (založený ručně) převod nevidí. Položka plánu nese klíč
  a název nadřazené hodnoty a k nim tabulku a klíč závislého řádku.
- **Nálezy** (`AreaDiffGroup::findings()`): `conflict`, `blocked`,
  `childGone`, `unresolved`, `childUnresolved`, `targetMissing`. Oblast
  nevracejí — zbytek se zapíše — ale drží ji mimo `ready` / `done`.
  Blokace konektoru má před nevyřešeným odkazem přednost.
- `AreaDiff::isSettled()` = žádná operace ani nález;
  `AreaDiff::childCounts()` dává počty závislých skupin po tabulkách.

#### Odkazy v hodnotách (D102, D103)

`Areas\ValueReferences` z odkazu konektoru (§ 2) udělá id záznamu cíle,
nebo řekne proč to nejde (`Areas\UnresolvedReference`: sloupec, odkaz,
důvod). Vyhodnocují se jen položky se schváleným „založit“ ve snímku —
nic jiného plán nezapisuje.

**Tvar `map`** — podle položky `key` mapy `map` téhož zdroje převodu:

| Stav odkazované položky | Výsledek |
|---|---|
| v mapě není (nebo mapa neexistuje) | `missing` |
| už není ve snímku | `notInSnapshot` |
| mapa oblasti, která se nepřevádí (politika `skip`) | `notConverted` |
| bez schváleného rozhodnutí | `undecided` |
| schválené „zmapovat“ | záznam podle `target_ref` v cílové tabulce mapy; nenalezený nebo nejednoznačný = `targetMissing` |
| schválené „založit“ | živý řádek cílové tabulky mapy s původem položky; žádný, archivovaný nebo v koši = `notCreated`. U položky **držené v archivu** (`create_archived`, D142) platí i řádek v archivu — jen ne v koši; živý řádek má přednost |
| schválené „Nepřevádět“ | `notConverted` |

**Odkaz do volitelné oblasti, která se nepřevádí, je prázdná hodnota**
(D159, D160): výsledek `notConverted` u oblasti s `optional` — oblast ve
způsobu „nepřevádí se“, nebo položka „Nepřevádět“ — dá sloupci `null`,
ne nález. Jediné místo pravidla je `ValueReferences::emptiesValue()`;
používá ho plán oblasti s tabulkou i oblast záznamů (`RecordReferences`,
§ 6b — tam navíc platí `requiredReferences` a `skipWhenNotConverted`).
Výjimka je sloupec stromu do vlastní mapy (místo s nadřazeným
„Nepřevádět“ je dál nález, D123). Ostatní výsledky (`undecided`,
`notCreated`, `missing`, …) zůstávají nálezem i u volitelné oblasti. Co
prázdná hodnota znamená pro cíl, hlídá dál jeho dokument (řada s pevným
druhem). Detail položky mapy u takového odkazu píše „nepřevádí se,
hodnota zůstane prázdná“ (`target.emptyNotConverted` ve
`viewerLabels`).

**Tvar `ref`** — `ReferenceResolver` nad tabulkou, na kterou sloupec
odkazuje: `notFound`, `ambiguous`; jiná chyba reference je `notFound`
s textem resolveru.

- **Hromadně.** Na odkazovanou mapu dva dotazy — její položky s použitými
  klíči a živé řádky s původem jejích schválených „založit“ (poddotazem
  nad položkami mapy) — a jedno hledání na rozlišnou referenci. Počet
  dotazů nezávisí na počtu položek oblasti.
- **Instance služby žije jedno čtení plánu oblasti.** Převést čte plán
  znovu uvnitř transakce oblasti a v jednom kroku jde oblast za oblastí —
  výsledek „ještě nevznikl“ nesmí přežít do zápisu navazující oblasti.
  `PlanShare` vyhodnocení nesdílí.
- **Nález nepotřebuje rozhodnutí v odkazující mapě**: vyřeší ho rozhodnutí
  v odkazované mapě (případně Odemknout její oblasti) a nové Převést.
  Slovy ho říká `ConvertTelling::unresolved()` / `unresolvedReason()`
  (texty `convert.unresolved`, `unresolved.<důvod>` v `imports.core.texts`)
  — odkazovanou mapu jmenuje její oblast plánu a odkazovanou hodnotu její
  **popisek** („Stránka se podle mapy Jednotky nepřevádí“; klíč jen když
  popisek chybí — `ValueReferences` ho nese v `UnresolvedReference` vždy,
  #225 D19). U důvodů `notConverted` a `undecided` věta řekne obě cesty
  (`unresolvedWay()`): rozhodnout jinak tuhle položku, nebo v odkazované
  oblasti rozhodnout jinak odkazovanou hodnotu — a je-li ta oblast
  hotová, že ji je nejdřív třeba odemknout. V plánu převodu oblasti
  (záložka detailu) je řádek nálezu **odkaz na položku mapy**, takže od
  důvodu vede cesta rovnou k rozhodnutí. Odkaz je `open_viewer` na
  **Položky map** (#225 D24, `AreasViewer::entryLinks()`): mapa položky ve
  filtru, záznam otevřený a seznam na záložce, kde položka je — ne čtecí
  náhled položky, ve kterém se rozhodnout nedá. Záložku říká
  `EntryTabs::tabSql()` (`CASE` nad týmiž podmínkami jako seznam a jeho
  počty) jedním dotazem pro všechny zobrazené nálezy, s konflikty klíče
  z téhož plánu. Odkaz funguje v detailu oblasti v agendě Oblasti převodu
  i v náhledu otevřeném ze stránky (**Ukázat, co nejde převést**, **Ukázat
  rozdíly**) — náhled se zavře a otevře Položky map
  (`docs/frontend.md` → Odkaz z náhledu).
- Co cíl odkazu **smí** být, hlídá dál dokument cílové tabulky: bankovní
  účet chce živý analytický účet řady 221 — odkaz vyřešený na jiný účet
  skončí nálezem `failed` z validace cíle, ne nevyřešeným odkazem.

#### Oblast se stromem (D123)

Oblast s `treeColumn` převádí tabulku, jejíž řádek odkazuje na nadřazený
řádek téže tabulky. Nadřazená položka se zakládá **v tomtéž běhu**, takže
její id při čtení plánu ještě není — a obyčejný odkaz by skončil jako
`notCreated`. Kód je obecný; dnes ho používají Místa.

- **Čekající odkaz** (`Areas\PendingReference`). `ValueReferences::resolve()`
  dostane sloupec stromu a id vlastní mapy. Odkaz **sloupce stromu do
  vlastní mapy**, jehož položka má schválené „založit“, je ve snímku
  a živý řádek s jejím původem zatím nemá, není nevyřešený: do hodnot jde
  značka s klíčem a popiskem nadřazené položky, ne id. Ostatní výsledky
  jsou beze změny (`undecided`, `notConverted`, `missing`… jsou
  nevyřešené hned); čtení mimo oblast (detail položky mapy) čekající
  odkaz nepočítá a ukazuje „založí se převodem“.
- **Dořešení v plánu** (`AreaDiff::compute()` se sloupcem stromu). Po
  běžném výpočtu skupin se čekající odkazy dořeší — opakovaně, dokud se
  něco mění, takže nález projde celým podstromem:

  | Nadřazená položka je ve skupině | Podřízená položka |
  |---|---|
  | `create` | zůstává ve své skupině s čekajícím odkazem; u existujícího řádku je čekající odkaz vždy změna (`update`) |
  | `restore`, `update`, `unchanged` (řádek má id) | dostane id řádku a dál se počítá jako běžná hodnota (`update` / `unchanged`) |
  | `unresolved`, `blocked`, `conflict` | `unresolved` s důvodem **`parentNotCreated`** — „nadřazený záznam v tomto převodu nevznikne“ |
  | řetěz čekajících odkazů se vrací do sebe (i záznam sám sobě) | `unresolved` s důvodem **`cycle`** u záznamů cyklu; záznamy pod nimi `parentNotCreated` |

  Položka plánu nese nadřazený řádek v `AreaDiffItem::$treeParent` (id,
  čekající odkaz, nebo `null`; u archivace uložený) — podle něj se řadí
  zápis. Sloupec stromu čtečka čte z cíle vždy, i když ho konektor
  u položky neposlal.
- **Pořadí zápisu** (`Areas\TreeOrder`, čistá funkce): **nadřazené před
  podřízenými** napříč obnovou, založením i aktualizací — mezi záznamy,
  které jsou na řadě současně, rozhoduje fáze (obnova → založení →
  aktualizace) a pak **přirozené pořadí klíče** (`strnatcasecmp`, `9`
  před `10`); **archivace jde nakonec a od listů**. Místa tak dostanou
  pořadí mezi sourozenci v pořadí kódů. Čekající odkaz se při zápisu
  dosadí z id právě založeného řádku; chybí-li (nadřazený zápis selhal),
  řádek se přeskočí. Obnova posílá sloupec stromu **už s prvním přechodem
  stavu** — dokument cíle validuje nadřazený řádek při každém uložení.
- **Co plán nepředvídá**, odmítne dokument cílové tabulky a je to nález
  `failed` s vrácenou oblastí jako každá jiná chyba validace: archivace
  nadřazeného místa, jehož podřízená místa zůstávají „založit“ (podřízená
  jsou `unresolved` a zůstávají, jak jsou, takže nadřazené archivovat
  nejde), nebo cyklus mezi místy, která už v cíli jsou. Cesta je
  **rozhodnout celý podstrom** — „nepřevádět“ nadřazené i podřízené, pak
  se archivuje od listů.
- Texty `unresolved.parentNotCreated` a `unresolved.cycle`
  v `imports.core.texts`; `ConvertTelling` jmenuje nadřazenou položku
  jejím popiskem. Nález řeší rozhodnutí u **nadřazené** položky téže mapy.

**Oblast `settings`** (D73) má plán po parametrech — `Areas\SettingsDiff`,
čistý výpočet nad návrhy konektoru a hodnotami v `core_system_settings`
(čte `SettingsDiffReader`; výsledek nebo důvod, proč plán spočítat nejde,
nese `SettingsRead`). „Rozhodnutý“ parametr = klíč v nastavení existuje.
`SettingsDiff::diff()` vrací **tentýž `AreaDiff`**, takže stav oblasti,
počty, Převést vše i stránka Převod dat fungují beze změny.

| Parametr (způsob `source`) | Skupina |
|----------------------------|---------|
| nerozhodnutý, zdroj navrhuje platnou hodnotu | `create` — nastavit |
| rozhodnutý a stejný jako návrh (po normalizaci Nastavení) | `unchanged` |
| rozhodnutý a jiný než návrh | `conflict` (`settingDiffers`) — **nepřepisuje se** (D71) |
| rozhodnutý, zdroj nic nenavrhuje | `unchanged` |
| nerozhodnutý, zdroj nic nenavrhuje | `blocked` (`settingMissing`) |
| návrh neprojde validací Nastavení | `blocked` (`settingInvalid`) s hláškou validace — i u rozhodnutého parametru |

Ve způsobu `manual` se návrhy nečtou: rozhodnutý parametr je `unchanged`,
nerozhodnutý `toDecide` — oblast je `ready`, až jsou rozhodnuté všechny.
Cesta z konfliktu nebo neplatného návrhu je změnit parametr v Nastavení,
nebo oblast plnit ručně.

### Výchozí data Shipardu (D84, D85)

Cílový zdroj dat v režimu převodu `ds-upgrade` výchozími daty neplní
(§ 8). Co z nich převod potřebuje, doplňují **plniče** —
`Areas\Standard\StandardFill` (`missing()` jen čte, `fill()` doplní)
v registru `StandardFills` (`id` → plnič; `StandardFills::IDS` hlídají
pravidla plánu).

| Plnič | Co doplňuje | Čím |
|-------|-------------|-----|
| `accountChart` | výchozí osnovu druhu z `economy.accountChart` | `AccountChartProvisioner::forKind()`; bez rozhodnutého druhu nebo bez seedu doplnit nemůže (`StandardMissing::$blocked`) |
| `systemAccounts` | účty, bez kterých Shipard neúčtuje — převodové, podrozvahové a se zapnutými saldokonty clearingové | `TransitAccountsProvisioner`, `OffBalanceAccountsProvisioner` (povahu existujících účtů neopravuje), `ClearingInfrastructureProvisioner::provisionAccounts()` |
| `balances` | výchozí saldokonta a skupinu clearingu | `BalancesProvisioner::forDefaultSeed()`, `ClearingInfrastructureProvisioner::provisionGroup()` |
| `units` | systémové jednotky (D105) | `UnitsProvisioner::forDefaultSeed()` — chybí ta, jejíž systémový kód v tabulce není jako systémový kód ani jako kód jiné jednotky; dává klíče výchozích dat (`StandardKeys` — kódy systémových jednotek, D137) |
| `itemKinds` | systémové druhy položek (D105) | `ItemKindsProvisioner::forDefaultSeed()` v režimu **podle kódu** (`ItemKindsRule::ByCode`, D108) — druh chybí, když v tabulce není řádek se stejným systémovým kódem **ani** kódem, i když jeho typ položky už druh má (`ds-upgrade` volá režim podle typu); dává klíče výchozích dat (`StandardKeys`) |
| `placeKinds` | seedové druhy míst — jeden na typ místa (D121) | `PlaceKindsProvisioner` — druh chybí, když řádek se systémovým kódem typu v tabulce není v žádném stavu; typy míst čte ze zkompilované konfigurace **v jazyce výchozích dat** (`StandardContext::$dataSourceLanguage` — druh nese název typu a `ds-upgrade` ho zakládá v témže jazyce), bez ní doplnit nemůže; klíče výchozích dat nedává (oblast mapu nemá) |
| `vatGroups` | základní daňové skupiny položek — jedna na položku `itemVatGroups` konfigurace země zdroje dat (#223 U34) | `VatGroupsProvisioner::plan()` / `create()` — skupina chybí, když její klíč nenese žádný řádek jako systémový kód ani jako kód, v žádném stavu (archivovaná ani smazaná se nevrací, vlastní skupina se stejným kódem se nepřepisuje); konfiguraci DPH čte **v jazyce výchozích dat** a pro zemi z `StandardContext::$country`, bez konfigurace nebo země doplnit nemůže; země bez konfigurace DPH skupiny nemá a oblast je vyrovnaná; klíče výchozích dat nedává (oblast mapu nemá) |
| `numberSeries` | výchozí číselné řady (D110) | `NumberSeriesProvisioner` — řada chybí nevázanému typu dokladu, který žádnou řadu mimo Smazáno nemá; typy dokladů čte ze zkompilované konfigurace zdroje dat (`StandardContext::configuration()`), bez ní doplnit nemůže; dává klíče výchozích dat (`StandardKeys` — kódy výchozích řad) |

- **Plnič volá provisioner modulu**, vlastní kopii jeho pravidel nemá:
  `missing()` stojí na čtecím `plan()` provisioneru, `fill()` na jeho
  `provision()` — co `plan()` vypíše, to `provision()` založí (hlídají
  unit testy provisionerů). Stejný kód tak plní běžný zdroj dat
  (`ds-upgrade`, [ds-setup.md](ds-setup.md) § 2) i převod.
- **Jazyk výchozích dat** plniče dává `StandardContext::forDataSource()`
  z téhož pravidla jako `ds-upgrade` — `Core\Config\ProvisioningLanguage`
  (#223 U35): `defaultLanguage`, bez klíče hlavní jazyk země. Plnič tak
  založí řádek se stejným názvem, jaký by mimo režim převodu založil
  `ds-upgrade`; jazyk rozhraní (`getDefaultLanguage()`) se pro výchozí
  data nečte.
- Řádky plniče **nemají původ** — patří lidem (D71) — a existující řádek
  plnič nemění ani nemaže. Opakovaný běh nic nezapíše.
- Co oblasti chybí mimo mapu, čte `Standard\StandardReader` do
  `StandardPlan` (`AreaStatus::$standard`): chybějící řádky plničů
  oblasti v jejím způsobu (řádek, který chtějí dva plniče, jednou)
  a rozdíl `modeParameters` proti nastavení — týmiž skupinami jako
  oblast `settings` (nastavit / beze změny / konflikt; rozhodnutý
  parametr se nepřepisuje). Plnič, který doplnit nemůže, a konflikt
  parametru jsou **nálezy**: Převést je nevyřeší a oblast s nimi není
  vyrovnaná. Cesta z nálezu: rozhodnout druh osnovy (oblast Parametry
  osnovy), nebo parametr změnit v Nastavení.
- `AreaStatus::operations()` a `findings()` sčítají plán mapy s výchozími
  daty — akce, seznam i stránka Převod dat čtou je, ne přímo `AreaDiff`.

### Převést (D68, D72)

`Areas\AreaConverter` srovná cílovou tabulku oblasti s plánem převodu.
Je to **jediné místo, kde převodník zapisuje do tabulek nastavení**
(`Maps\TargetCreator` zanikl).

- Každý zápis jde **cestou Document třídy cílové tabulky**
  (`TransactionlessTableGateway`) — validace a hooky jako uložení formuláře:
  založení rovnou V pořádku s původem záznamu, aktualizace jen lišících se
  sloupců, archivace a obnova přechodem stavu.
- **Přechody stavů si konvertor hlídá sám** — gateway je nehlídá. Cestu
  hledá `Areas\StatePath` v sadě stavů tabulky
  (`DocStateConfig::isTransitionAllowed()`): archivace do stavu archivu,
  obnova typicky `70 → 80 → 40` (dvě uložení v téže transakci) a zároveň
  srovná hodnoty. Tabulka bez stavu archivu nebo bez cesty = nález.
- **Záznam držený v archivu** (D142, položka plánu s `archived`):
  „založit“ ho uloží V pořádku — obsluhy cílové tabulky běží jako u každého
  založení (pokladna dostane řady) — a hned ho přesune do prvního stavu
  skupiny `archive`; „archivovat“ zapíše s přechodem i změny hodnot
  a „obnovit“ vrací řádek z koše do archivu. Nepovedený přesun je selhaný
  zápis jako každý jiný: oblast se vrací a nic z ní v cíli nezůstane.
- **Závislé záznamy** (etapa 3b) se zapisují po nadřazených, v téže
  transakci a cestou Document třídy závislé tabulky: nejdřív aktualizace,
  pak nové řádky v pořadí konektoru — sloupec vazby = id nadřazeného
  záznamu (u nově založeného z výsledku uložení), původ `import.<druh>`
  + klíč řádku; tabulka se stavy dostane řádek rovnou V pořádku. Co
  hodnoty konektoru nenesou, převod nenastavuje ani nemění (zámek měsíce).
  Závislý řádek, který ve zdroji zmizel, převod **nemaže** — je to nález
  a smaže ho člověk; u tabulky se stavy stačí koš (řádek v koši nález
  není, `AreaDiff::compute()` → `childTrash`).
- **Oblast se stromem** (D123) se zapisuje v pořadí `Areas\TreeOrder`
  místo po skupinách: nadřazené před podřízenými, archivace od listů
  (výše → Oblast se stromem). Ostatní oblasti jdou dál založení →
  aktualizace → archivace → obnova.
- **Oblast je jedna transakce.** Selže-li zápis kteréhokoli řádku —
  i závislého —, vrátí se celá oblast a výsledek nese nálezy všech řádků,
  které selhaly. Nález plánu (konflikt, blokovaný záznam, zmizelý závislý
  řádek, nevyřešený odkaz — nález druhu `unresolved`, D103) oblast
  nevrací — zapíše se zbytek a oblast zůstane `toConvert`.
- **Odkazy se vyhodnocují v okamžiku zápisu**: plán se čte znovu uvnitř
  transakce oblasti, takže řádek odkazované oblasti založený v témže běhu
  Převést vše (dřívější krok, dřívější oblast kroku) už id má.
- Po zápisu konvertor ověří, že je plán oblasti prázdný. Zbytek znamená, že
  Document třída hodnotu při uložení přepsala (normalizace): nález
  `convert.unsettled` — konektor má dodat hodnoty v kanonickém tvaru.
- `converted_at` se zapíše při každém potvrzeném běhu. Opakované spuštění
  nad srovnaným cílem nic nezapisuje.
- **Nálezy, které plán převodu nezná, se ukládají** (etapa 3c-2): zápis,
  který selhal (`failed` — celá oblast se vrátila), a řádek, který se po
  zápisu stále liší (`unsettled`). Každý ostrý běh je zapíše do
  `convert_findings` oblasti (`AreaStore::setConvertFindings()`, mimo
  vrácenou transakci); čistý běh a změna způsobu je mažou. Platí, jen dokud
  má oblast co převádět (`AreaStatus::convertFindings()` ve stavu
  `toConvert` / `lockedToConvert`) — detail oblasti je ukáže i po zavření
  výsledku akce a počty oblasti je přičtou k nálezům. Stav oblasti se
  dál počítá jen z plánu. U založení, které selhalo, detail radí: záznam
  nevznikne ani dalším Převést — zvolit způsob Ručně, nebo položku zmapovat
  na existující záznam (typicky vlastní firma, kterou zdroj dat už má).
- **Nálezy zápisu jmenují položku** (`tasks/import-convert-finding-labels.md`):
  zpráva nálezu `failed` a `unsettled` nese **popisek a klíč zdroje**
  položky mapy — „Položka „<popisek>“ (zdroj <klíč zdroje>) nejde založit:
  …“ —, klíč v cíli přidá, jen když se od klíče zdroje liší („…, klíč
  v cíli <klíč>“; cíl kód přiděluje jinak než zdroj). Závislý řádek jmenuje
  svůj klíč a nadřazenou položku („Závislý záznam <klíč řádku> položky
  „<popisek>“ (zdroj <klíč zdroje>) …“). Jméno skládá
  `ConvertTelling::itemName()` ze dvou textů katalogu (`convert.itemName`,
  `convert.itemNameKey`), zprávy `ConvertTelling::writeFailed()`
  a `unsettled()`. **Problémy validace nesou název sloupce**, ne jeho id
  (`ConvertTelling::problems()` nad `columnName()`, jazyk definic tabulek
  zdroje dat); chyba bez sloupce (`_form`) jde jen hláškou a sloupec, který
  definice tabulky nezná, zůstává svým id. Stejně jmenuje sloupce i nález
  `unsettled`.
- **Výpis nálezu** (zpráva akce i `import-convert`) skládá jen
  `ConvertTelling::findingLine()`: nález, jehož zpráva položku jmenuje sama
  (`AreaConvertFinding::namesItem()` — druhy `failed` a `unsettled`), jde
  bez předřazeného klíče zdroje; nálezy plánu (konflikt, blokace, zmizelý
  závislý řádek, nevyřešený odkaz) klíč zdroje před zprávou mají — jejich
  texty stojí i v tabulce plánu vedle položky a samy ji nejmenují. Detail
  oblasti ukazuje uložené zprávy, jak jsou. Nálezy uložené dřívějším během
  se nepřepisují — nový text dostanou dalším Převést.
- **Kdy jde převést** (`AreaConvertRules`): způsob `source` nebo
  `standard`, krok není `locked`, u způsobu `source` je mapa aktuální
  (u oblasti `settings` jdou přečíst návrhy zdroje) a oblast není ve stavu
  `mismatch` (pravidlo `mismatch`). Neschválené položky převod nezastaví —
  jen se nepřevádějí. Na zdroji nesmí běžet úloha.
- **Výchozí data, vlastní záznamy a parametry způsobu** (D84, D91)
  zapisuje `AreaConverter::convertTable()` **v transakci oblasti** ve
  třech krocích:
  1. **vlastní plnič** oblasti (`PlanArea::ownFills()` — jen způsob
     `standard`),
  2. **plán převodu z mapy** — ve způsobu `source` celý cíl, ve způsobu
     `standard` vlastní záznamy položek se schváleným „založit“: týž
     `AreaDiff` a týž zápis cestou Document třídy s původem záznamu;
     položky „zmapovat“ a „nepřevádět“ se jen počítají jako rozhodnuté,
  3. plniče **`ensure`** (`PlanArea::ensureFills()`) a parametry
     `modeParameters` přes `LayerCParameterWriter` — jen nerozhodnuté;
     rozhodnutý s jinou hodnotou je nález (`settleStandard()`).

  Pořadí je podstatné: výchozí řádky vzniknou dřív, takže „založit“ na
  klíč, který mají výchozí data, je **konflikt `keyTaken`** (řádek bez
  původu této položky se nepřepisuje) — nález radí položku zmapovat.
  Plniče `ensure` naopak běží po mapě: účet, který přišel ze zdroje nebo
  ze „založit“, se nedoplňuje. Stav se čte znovu uvnitř transakce. Výsledek
  nese `standardRows` (rozdíl `StandardPlan::missingRows()` kolem každé
  fáze — řádek založený z mapy se do výchozích nepočítá)
  a `parametersSet`, věta výsledku „doplněno N výchozích řádků“. Po
  doplnění řádků se mapa oblasti **obnoví** (po commitu) — nové řádky jsou
  kandidáti návrhu „stejný kód“. Suchý běh vypíše, co chybí. Přestavět z rozhodnutí
  a Převést vše tak postaví výchozí data i vlastní záznamy.
- **Oblast `settings`** (D73) zapisuje `AreaConverter::convertSettings()`:
  v transakci znovu přečte plán a parametry skupiny „nastavit“ zapíše
  **týmž kódem jako Nastavení** — `Core\Settings\LayerCParameterWriter`
  (`normalize()` / `check()` / `write()`, volá ho i
  `SetupController::saveParameters()`). Rozhodnutý parametr nikdy
  nepřepíše; konflikt, chybějící a neplatný návrh jsou nálezy výsledku
  (`ConvertTelling::setting()`). Provisionery nespouští — v režimu převodu
  referenční data zakládá převod. Po zápisu ověří, že nic nezbylo
  (`convert.settingUnsettled`).
- **Zamčenou oblast převést jde** (D72): Převést aplikuje jen zamrzlá
  rozhodnutí, sama rozhodnutí se nemění. Nabízí se u ní jen ve stavu
  `lockedToConvert` s něčím k zápisu. **Konflikt zamčené oblasti** Převést
  nevyřeší — výsledek (`AreaConvertResult::hasLockedConflict()`) i detail
  oblasti poradí odemknout ji a změnit rozhodnutí. U oblasti `settings`
  ta rada neplatí (rozhodnutí parametru se mění v Nastavení).
- **Převést vše jde po krocích** (`AreaConverter::convertAll()` nad
  `convertStep()`): převede
  oblasti kroku, které převést jdou, **přepočítá stav plánu** a pokračuje
  dalším krokem. Hotový krok tak otevře navazující a jedno volání postaví
  celý zamčený plán. Oblast s nálezem není `done`, takže kroky za ní
  zůstanou `locked` a nepřevedou se. `--dry-run` nic nezapisuje, proto
  ukáže jen kroky otevřené teď.

| Kde | Akce | |
|-----|------|-|
| oblast | **Převést** / **Převést znovu** (`Actions\ConvertAreaAction`) | nabízí se, jen když je co zapsat — podle mapy nebo z výchozích dat a parametrů způsobu; potvrzení ukáže plán (založit, aktualizovat, archivovat, obnovit, doplnit výchozí řádky) |
| zdroj | **Převzít úvodní nastavení ze zdroje** (`Actions\TakeSetupFromSourceAction`, níže) | způsob „ze zdroje“ nerozhodnutým oblastem kroku `setup` a převod kroku jedním voláním |
| zdroj | **Převést vše** (`Actions\ConvertAllAction`) | oblasti, které převést jdou, po krocích v pořadí plánu; každá ve vlastní transakci, chyba jedné ostatní oblasti kroku nezastaví. Potvrzení vyjmenuje i oblasti navazujících kroků, které se převedou, až se jejich krok otevře |
| konzole | `shpd-ds import-convert <kód> [--area=<id>] [--dry-run] [--json]` | totéž; `--dry-run` jen vypíše plán ([cli.md](cli.md)) |
| Přestavět z rozhodnutí | fáze `convert` úlohy `rebuild` (§ 8) | totéž jako Převést vše |

Výsledek skládá `Areas\ConvertTelling` (souhrn, prvních pět nálezů,
konflikt slovy — tentýž text ukazuje detail oblasti; oblast `settings` má
věty „nastaveno N, beze změny M“). Akce potřebují
`documents` a `tables` z kontextu akce záznamu (jen při provedení).

### Převzít úvodní nastavení ze zdroje (D73)

Krok Úvodní nastavení jde převzít jedním voláním. Služba
`Areas\SetupFromSource`:

1. **kandidáti** (`candidates()`) = oblasti kroku `setup`, které nikdo
   nerozhodl, nejsou zamčené a zdroj je umí dodat (mapa konektoru, u oblasti
   `settings` návrhy parametrů),
2. každý dostane způsob `source` přes `AreaModes::change()` — stejná
   pravidla jako ruční volba,
3. **schválí se návrhy map převzatých oblastí** (D81): každá položka ve
   stavu `proposed`, která je ve snímku, přes `EntryDecisions::approve()` —
   schválil ten, kdo akci spustil. Mapy jen ke čtení se přeskakují
   (`SetupFromSource::mapsToApprove()` — roky, o kterých rozhoduje první
   převáděný rok); odmítnuté schválení je varování výsledku. Položka bez
   návrhu zůstává k rozhodnutí,
4. krok se převede (`AreaConverter::convertStep()`).

Oblasti s jiným způsobem a zamčené oblasti nechává být — ani jejich
návrhy neschvaluje. Pracuje jen nad krokem `setup`: registrace DPH, které
jsou od D112 v Přípravě dokladů, nepřebírá a návrhy jejich mapy
neschvaluje (D81 se tím zúžilo na vlastní firmu). Potvrzení akce říká, kolik návrhů schválí
(`MapCounts::pendingProposed`), výsledek počet schválených. Akce záznamu
`takeSetupFromSource` na zdroji převodu (jen správce) se nabízí
u otevřeného zdroje bez běžící úlohy s aspoň jedním kandidátem; potvrzení
oblasti vyjmenuje. Bez zvoleného prvního převáděného roku provedení
odmítne s odkazem na průvodce Co chci převést (roky se z něj odvozují).
Výsledek = oblasti, které dostaly způsob, a věty převodu; nález je
varování. Označit Hotovo zůstává na člověku.

### Hotovo a Odemknout (D67)

Pravidla `Areas\AreaLockRules`, služba `Areas\AreaLocks`, akce
`Actions\LockAreaAction` a `UnlockAreaAction`.

- **Hotovo** jde jen u oblasti ve stavu `ready` v odemčeném kroku. Zapíše
  `locked`, kdo a kdy. Oblast s nálezem `ready` není — blokovaný rok nebo
  měsíc, který ve zdroji zmizel, nebo položku, jejíž cíl neexistuje (#195),
  je třeba nejdřív vyřešit. Oblast ve stavu
  `mismatch` odmítne vlastním pravidlem (`mismatch`).
- **První převáděný rok** nejde změnit, dokud je zamčená oblast, o jejíchž
  položkách rozhoduje (`AreaLocks::guardFirstYearChange()`, pravidlo
  `firstYearLocked`) — Úvodní nastavení i formulář zdroje změnu odmítnou
  s radou oblast odemknout.
- **Zamčená oblast** nemění způsob a položky její mapy jdou jen číst
  (§ 6). Převést ji jde — zámek drží rozhodnutí, ne cíl (výše). Položky,
  jejichž cíl neexistuje, Převést nevyřeší: oblast je `lockedToConvert`
  a rada vede na Odemknout a nové rozhodnutí (§ 7).
- **Odemknout** oblast, na jejímž kroku přímo nebo nepřímo závisí kroky se
  zamčenými oblastmi, jde jen **s nimi** (#225 D14):
  `AreaLocks::unlock(…, withDependents: true)` odemkne v jedné transakci
  nejdřív navazující oblasti v obráceném pořadí plánu a pak oblast samu —
  všechno, nebo nic — a vrátí, co odemkl. Bez příznaku platí dřívější
  odmítnutí s výčtem (`DEPENDENT_LOCKED`). Akce **Odemknout** navazující
  oblasti v potvrzení vyjmenuje a odemyká je s oblastí; rozhodnutí ani
  data se odemčením nemění.
- **Nový snímek u zamčené oblasti:** obnova map smí přinést nové položky.
  Oblast zůstává `done` (`AreaStatus::hasNewValues()`), stránka Převod
  dat i viewer oblastí na ně upozorní: odemknout a rozhodnout.

### Reset oblasti (D88)

Akce záznamu **Reset oblasti** (`Actions\ResetAreaAction`, id
`resetArea`, jen správce) vrátí oblast do stavu „nikdo nerozhodl“ —
cesta, jak způsob oblasti změnit, i když je ona nebo navazující kroky
Hotovo. Služba `Areas\AreaReset`, pravidla `AreaResetRules`.

- **Rozsah** (`AreaResetRules::scope()`): oblast sama a zamčené oblasti
  kroků, které na jejím kroku přímo nebo nepřímo závisí — tytéž, které by
  bránily Odemknout. Potvrzení akce je vyjmenuje.
- V **jedné transakci** se každá oblast rozsahu odemkne a dostane způsob
  `undecided` (`AreaModes::change()` — jediná cesta, kterou způsob
  `undecided` vzniká; dialog Způsob ho nenabízí).
- **Rozhodnutí map ani data se nemění.** Mapa oblasti, kterou převod
  předtím nestavěl, se jen obnoví — nerozhodnuté oblasti se „založit“
  znovu navrhuje. Co s daty udělá nový způsob, řeší až jeho volba
  a stav `mismatch`.
- Nabízí se u oblasti, která má zvolený způsob nebo je zamčená, a jen
  když na otevřeném zdroji neběží úloha.

### Data z jiného způsobu (D89)

Oblast, která se ze zdroje neplní (způsob `skip`, `manual`, `standard`),
nemá mít v cíli záznamy převedené z mapy. Má-li je — typicky po změně
způsobu z „ze zdroje“ — je ve stavu **`mismatch`**. Ve způsobu `standard`
se nepočítají řádky položek se **schváleným „založit“** (D91,
`lineageRows(…, exceptApprovedCreates: true)`) — to jsou vlastní záznamy
oblasti. „Založit“ zrušené po Převést (položka přepnutá na zmapovat nebo
nepřevádět) tak řádek vrací mezi data z jiného způsobu; archivace ve
způsobu `standard` zbývá jen pro schválené „založit“ položky, která
zmizela ze snímku. S daty z jiného způsobu se plán převodu oblasti nečte
(`AreaStatus::$diff` je `null`):

- počítají se řádky cílové tabulky s původem druhu zdroje, jejichž
  `source_ref` je klíč položky mapy oblasti
  (`AreaDiffReader::lineageRows()`), **v jakémkoli stavu** — archivovaný
  účet dál drží číslo a výchozí osnova by ho nedoplnila. Počet nese
  `AreaStatus::$lineageRows`. Nerozhodnutá oblast se nehlídá — nejdřív
  volba způsobu,
- převod takové řádky **sám nemaže ani nearchivuje** — data, na která
  mohou vést doklady, nemizí změnou způsobu. Převést i Hotovo oblast
  odmítnou (pravidlo `mismatch`), Převést vše ji vynechá,
- stav platí i pro zamčenou oblast a je horší než `toDecide` — krok s ní
  není hotový,
- cesta ven je **Přestavět z rozhodnutí** (§ 8): po resetu zdroje dat řádky zmizí
  a fáze `convert` oblast postaví v novém způsobu. Další krok to radí
  (`NextStep::RebuildForMode`), detail oblasti a karta kroku upozorní.

### Jeden otevřený zdroj převodu (D75)

Zdroj dat má **nejvýš jeden otevřený** (nezamčený) zdroj převodu — plán
kroků a evidence oblastí jsou jedny na zdroj dat. Hlídá
`RawRegistry::createSource()` (`Raw\SourceLimitReached` s kódem otevřeného
zdroje); `raw-load`, `raw-fetch` a `raw-source set` to ověří předem — před
zápisem `main.json` i před spojením se zdrojem
([raw-layer.md](raw-layer.md)). Další zdroj jde přidat po `raw-lock`
předchozího. Plán čte otevřený zdroj přes
`RawRegistry::singleOpenSource()`; víc otevřených zdrojů z dřívějška =
žádný plán (akce oblastí to řeknou).

## 6b. Oblast záznamů a krok Doklady (D111, D113–D119)

Zadání `tasks/import-records.md`. Kód v
`modules/imports/core/src/Areas/Records/` a `Connector/Record*`.

Doklady nejsou mapa: o jednotlivém dokladu nikdo nerozhoduje, rozhoduje se
o tom, **na co odkazuje** (osoba, řada, účet, položka). Konektor dodá
doklad jako **pokyn výměnného formátu s odkazy** na položky svých map,
převodník odkazy vyhodnotí podle rozhodnutí v těch mapách a pokyn uloží
aplikátor formátu v importním módu — stejnou cestou jako `dataset-seed`
a REST ([exchange-format.md](exchange-format.md) § 10). Výsledek se eviduje
**po záznamech**, běh je **úloha na pozadí** a jde nejdřív **zkontrolovat
bez zápisu**.

### Druh oblasti `records` v plánu

Oblast plánu s `kind: "records"` (`PlanArea::isRecords()`):

| Klíč | Význam |
|------|--------|
| `format` | výměnný formát pokynů — id registrované bodem rozšíření `importRecordFormats` (níže → Registr formátů; převodník registruje `shpd.docs.document.v1`) |
| `table` | cílová tabulka záznamů (`docs_core_heads`); **musí nést původ záznamu**, přirozený klíč mít nemusí — záznam se páruje podle `source_ref` |
| `references` | oblasti, na jejichž mapy smí pokyn odkazovat (D104) — jako u oblasti s tabulkou |
| `skipWhenNotConverted` | podmnožina `references`: odkaz na položku „nepřevádět“ takové oblasti znamená, že se **nepřevádí ani záznam** (doklad řady, která se nepřevádí — D114) |
| `requiredReferences` | podmnožina `references`, jiná než `skipWhenNotConverted`: odkaz do takové oblasti je **povinný, i když je oblast volitelná** — položka „nepřevádět“ (i celá oblast ve způsobu „nepřevádí se“) je nevyřešený odkaz, ne prázdná hodnota (D144). Jen oblast záznamů (`PlanArea::$requiredReferences`) |
| `preview` | druh náhledu `records` (jiný oblast záznamů mít nesmí a jiná oblast ho nesmí mít); `viewer` = viewer, kam vede odkaz ze záznamu založeného v cíli |

Oblast záznamů nemá mapu, závislé tabulky, `decisions`, výchozí data ani
parametry a není volitelná (`ConversionPlanRules::recordsViolations()`);
mapa konektoru na ni cílit nesmí (`MapDefinitionRules`). **Způsob** má jen
nerozhodnuto a „ze zdroje“ (`AreaModeRules`).

Krok **Doklady** (`documents`, pořadí 70) stojí na krocích Příprava dokladů
a Položky a má jedinou oblast `documents`: odkazuje na osoby, vlastní
firmu, položky, jednotky, účty, číselné řady, registrace DPH, bankovní
účty, pokladny a střediska; `skipWhenNotConverted` jsou číselné řady,
`requiredReferences` pokladny. **Vlastní firma**
je osoba mimo mapu osob (D94) a doklad ji nést může — starý systém ji
dává jako partnera na otevírací a uzávěrkové účetní doklady. Konektor na
ni odkazuje mapou oblasti `ownPerson`; odkaz do mapy osob by nikam nevedl.

**Faktura hotově** (D144). Fakturu zaplacenou hotově pošle konektor
s `payment.method: "cash"` a pokladnou odkazem `cashDesk: {"map": <mapa
pokladen>, "key": …}`; formát ani aplikátor pro převod nic zvláštního
nemají. Doklad se zaúčtuje na účet pokladny místo saldokontního účtu
a saldokonto nevzniká. Pokladna držená v archivu odkaz vyřeší (§ 6a →
Pokladny), aplikátor ji v importním módu přijme. Pokladna „nepřevádět“,
bez rozhodnutí nebo celá oblast Pokladny ve způsobu „nepřevádí se“ je
**nevyřešený odkaz** — proto jsou Pokladny v `requiredReferences`: bez
pokladny by doklad vznikl s chybou účtování. Faktura vydaná chce vlastní
bankovní účet i při hotovosti (`IssuedInvoiceDocument::validate()`,
importní mód výjimky z validace nemá) — konektor ho v pokynu nechává.

### Registr formátů (`importRecordFormats`, D126)

Rozhraní formátu oblasti záznamů žije v jádře — `core.exchange`,
`Shipard\Module\Core\Exchange\Records\` (`RecordFormat`,
`RecordOutcome`, `RecordFormatContext`) — takže formát smí napsat modul,
který převodník nejmenuje. Modul ho registruje polem `importRecordFormats`
(`{id, class}`, [modules.md](modules.md) kap. 5); `ConfigCompiler` skládá
registrace aktivních modulů do cfgItem `core.imports.recordFormats`.

- `Records\RecordFormats::fromConfig()` (`null` = zdroj dat cfgItem nemá),
  `has(format)`, `create(format, context)` — třída vzniká s jediným
  argumentem `RecordFormatContext`; neznámé id je
  `InvalidArgumentException`, chybějící třída nebo třída bez rozhraní
  `LogicException`.
- Formát dokladů `DocumentRecordFormat` zůstává v převodníku a registruje
  se stejnou cestou (`module.jsonc` doplňku).
- První formát mimo převodník je smlouva doplňku Budovy
  (`shpd.buildings.contract.v1`, D130): existující záznam pozná podle
  původu, `finish()` vypouští nepřeváděná místa a pokyn ukládá aplikátor
  doplňku — vzor pro formát vlastní tabulky modulu.
- Pravidlo plánu „neznámý formát“ čte registr zdroje dat
  (`ConversionPlanRules::structure($plan, $formats)`); plán bez
  konfigurace formáty nekontroluje.
- Kontrakt pro autora formátu (`existing()` podle původu, `finish()`,
  `apply()` ve vlastní transakci, `check()` bez zápisu, `release()`, nálezy
  a poznámky `{code, path, message}`) je v docblocku rozhraní.

### Konektor — `Connector\RecordSource`

Volitelné rozhraní konektoru (detekce `instanceof`, jako `SettingsSource`):

| Metoda | Co dává | Kdy se volá |
|--------|---------|-------------|
| `recordDefinitions()` | oblasti záznamů, které konektor plní (`RecordDefinition {area, format}`) — nezávisí na snímku | obnova map (pravidla), stav plánu |
| `recordGroups()` | skupiny záznamů v převáděném období s počty (`RecordGroup`) — i ty, které se **nepřevádějí**, s důvodem | **každé čtení stavu plánu** — jen agregační dotazy |
| `recordKeys()` | klíče všech převoditelných záznamů (`RecordKey`) | jednou na běh — podklad pro „zmizelé“ a pro průběh úlohy |
| `records()` | záznamy v pořadí převodu (`SourceRecord`), zúžené filtrem `RecordFilter` | běh; **generátor** — konektor čte po dávkách, převodník seznam v paměti nedrží |

`SourceRecord` nese klíč ve zdroji (1–60 znaků — stane se `source_ref`),
skupinu, popis pro člověka (číslo dokladu, do 100 znaků), datum (u dokladu
účetní) a **buď** pokyn formátu (`payload`), **nebo** větu, proč záznam
převést nejde (`blocked`). Skupina, která se nepřevádí (typ dokladu bez
protějšku, smazané doklady), není nález — stránka ji ukáže pod „Nepřevádí
se“ s důvodem.

**Druh dokladu** (D161): pokyn nese pole `kind` odkazem na položku mapy
druhů dokladů (`{"map": "docKinds", "key": …}`; oblast Doklady má
`docKinds` v `references`). Nepřevedený druh je `null` — doklad vznikne
bez druhu; pokyn bez pole `kind` dostane druh z řady (výchozí hodnota
formátu, `_resolve.defaults`).

Pravidla hlídá `Connector\RecordSourceRules`: definice (oblast druhu
`records`, nejvýš jednou, formát podle plánu) při obnově map jako u map —
porušení je chyba konektoru. Pravidla **záznamu** (délky, pokyn nebo
blokace, pokyn bez `source`, odkaz jen na mapu z `references` oblasti) běh
**nezastaví**: vadný záznam skončí nálezem `records.connectorError`
a řádkem v logu — u tisíců dokladů by jedna vada zastavila vše.

Konektor bez rozhraní oblast neplní: oblast je `stale` s hláškou a běh ji
odmítne (`records.notSupported`).

### Vyhodnocení pokynu (`RecordResolver`)

1. **Odkazy** (`RecordReferences`): každý uzel `{"map": …, "key": …}`
   kdekoli ve stromu pokynu se nahradí id záznamu v cíli podle rozhodnutí
   odkazované mapy. Mapa se čte jednou a celá
   (`ValueReferences::mapOutcomes()`) — počet dotazů nezávisí na počtu
   záznamů.

   | Odkaz vede na | Výsledek |
   |---|---|
   | záznam v cíli (schválené „zmapovat“, převedené „založit“) | id |
   | položku „nepřevádět“ oblasti ze `skipWhenNotConverted` | záznam se nepřevádí (`skipped`, poznámka `records.notConverted`) |
   | položku „nepřevádět“ volitelné oblasti, i celé oblasti ve způsobu „nepřevádí se“ (D115; jedno pravidlo s oblastmi s tabulkou — `ValueReferences::emptiesValue()`) | `null` — doklad vznikne bez střediska nebo bez druhu dokladu (D161) |
   | totéž u volitelné oblasti z `requiredReferences` (D144) | nevyřešený odkaz — faktura hotově bez pokladny nevznikne |
   | cokoli jiného (nerozhodnuto, nepřevedeno, mimo snímek, mimo mapu) | nevyřešený odkaz — záznam nevznikne (`unresolved`) |

   **Jen forma `{map, key}` je odkaz převodu.** Reference výměnného
   formátu (`"@klíč"`, objekt s `ref`) jsou věc formátu a vyhodnotí je až
   aplikátor — nenalezená je nález aplikátoru (`failed`), ne nevyřešený
   odkaz.
2. **Původ**: `source.kind` = `import.<druh zdroje>`, `source.ref` = klíč
   záznamu — zároveň klíč idempotence pokynu.
3. **Dokončení formátem** (`RecordFormat::finish()` — rozhraní z
   `core.exchange`). U
   dokladů **pořadí čísla (D111)**: `applyOptions.importNumber.sequenceNumber`
   zůstane, jen když vzorec cílové řady s kódem řady, kódem typu dokladu,
   popiskem roku podle účetního data a tímto pořadím dá přesně
   `importNumber.docNumber` (`docs.core` `Numbering\DocNumberFormula`).
   Jinak je číslo mimo vzorec: doklad si číslo zdroje nechá, pořadí je
   `null` (čítač řady se neposune) a záznam nese poznámku
   `records.numberOutsidePattern`.
4. **Otisk**: SHA-256 kanonického JSON vyhodnoceného pokynu
   (`Schema\SchemaFingerprint`). Počítá se **po** vyhodnocení odkazů —
   změna rozhodnutí v odkazované mapě změní id v pokynu, a tím i otisk.

### Výsledky po záznamech (D117)

Tabulka `imports_core_records` (`adminOnly`, `systemManaged`; **mimo
`keepOnReset`** — po přestavbě se výsledky staví znovu s doklady), jediný
zápis `Records\RecordStore`. Řádek na záznam zdroje a oblast (unikát
`source, area, source_key`): skupina, popis, datum, stav, `target_id`,
otisk, nálezy a poznámky (JSON `[{code, message, path?}]`), časy kontroly
a převodu.

| Stav (`RecordState`) | Význam | Nález |
|---|---|---|
| `ready` | kontrola prošla, Převést záznam založí | ne |
| `converted` | záznam je v cíli | jen s nálezem `records.accountingError` (doklad se nezaúčtoval) |
| `skipped` | nepřevádí se (odkaz na „nepřevádět“ oblasti ze `skipWhenNotConverted`) | ne |
| `failed` | aplikátor pokyn odmítl (nálezy aplikátoru), výjimka (`records.exception`), vada konektoru (`records.connectorError`) | ano |
| `blocked` | konektor záznam převést neumí (věta konektoru) | ano |
| `unresolved` | odkaz nejde vyřešit — řeší rozhodnutí v odkazované mapě | ano |
| `changed` | záznam je v cíli, ale zdroj nebo rozhodnutí by dnes dalo jiný pokyn (jiný otisk), nebo by ho nepřevedlo | ano |
| `gone` | záznam je v cíli, zdroj ho už nedodává | ano |

Texty a styly stavů: cfgItem `imports.core.recordStates`. Počty pro stav
oblasti jsou jedna agregace (`RecordStore::counts()` → `RecordCounts`),
nálezy seskupené podle stavu, skupiny a kódu prvního nálezu druhá
(`findingSummary()`).

### Převést a Zkontrolovat (`RecordConverter`)

Jeden běh nad oblastí, obojí:

1. **Předpoklady** jako u Převést (`AreaConvertRules`): způsob „ze zdroje“,
   otevřený krok, aktuální mapy odkazovaných oblastí, konektor
   s `RecordSource`.
2. **Zmizelé** — jen úplný běh: řádek cíle s původem z převodu, jehož klíč
   zdroj nedodává, je `gone`. Převod ho nemaže.
3. **Záznam za záznamem**: vada konektoru → `failed`; blokace → `blocked`;
   vyhodnocení → `skipped` / `unresolved`; **záznam, který v cíli už je**
   (živý řádek s původem — koš se nepočítá, stejně jako idempotence
   pokynu): stejný otisk = `converted` beze změny, jiný = `changed`; jinak
   **uložení** aplikátorem ve vlastní transakci → `converted`, odmítnutí →
   `failed` s nálezy aplikátoru, výjimka → `failed`. **Jeden záznam běh
   nezastaví.**
4. Po úplném běhu Převést se oblasti zapíše čas převodu.

**Převést jen zakládá** (D116): převedený záznam se nepřepisuje ani
nemaže. `changed` a `gone` jsou nálezy pro člověka — oprava ručně v cíli,
nebo Přestavět z rozhodnutí.

**Zkontrolovat** je tentýž běh s náhledem aplikátoru místo uložení: do cíle
nic nezapíše (doklady, čítače řad, instance tvrzení), výsledky kontroly
ano. Záznam, který v cíli není, skončí `ready` nebo nálezem; záznamů
v cíli se kontrola nedotkne, jen jim zapíše čas kontroly.

Výsledky se zapisují po dávkách (200 záznamů) a jen změněné — druhý běh
nad nezměněným zdrojem a cílem nezapíše nic. Po dávce se aplikátor zahodí
(drží cache dohledaných záznamů, i nenalezených), takže paměť neroste
s počtem záznamů: 601 dokladů testovacího konektoru za 8–10 s (14–17 ms na
doklad), paměť po první dávce 48,4 MB, po poslední 48,5 MB.

Aplikátor běží s **produkčním zapojením událostí** — doklady se účtují
a zakládají saldokonto jako při `dataset-seed`
(`RawCommand::createRecordConverter()`).

**Běh zúžený filtrem** (`RecordFilter`: skupiny, datum od–do, klíče, limit
— jen z konzole) zapisuje výsledky vybraných záznamů a zmizelé nehledá.

### Stav oblasti a Hotovo (D119)

Podklad čte `Records\RecordsReader` → `RecordsRead` **bez stavby pokynů**:
skupiny s počty z konektoru, počty výsledků a časy z evidence. Stav dává
`AreaState::ofRecords()`:

| Stav | Kdy |
|---|---|
| `undecided` | způsob není „ze zdroje“ |
| `stale` | konektor záznamy nedodává, mapy odkazovaných oblastí nejsou aktuální, nebo podklad nejde přečíst |
| `toConvert` | převoditelné záznamy čekají na převod, nebo mají nález |
| `ready` | všechny převoditelné záznamy jsou `converted` nebo `skipped`, žádný nemá nález a výsledky jsou z **úplného běhu Převést nad aktivním snímkem** |
| `done` / `lockedToConvert` | totéž u oblasti označené Hotovo |

**Hotovo jde jen bez nálezů** — záznam s nálezem oblast drží v `toConvert`.
Výsledky z doby před novým snímkem nebo z běhu s filtrem jsou **zastaralé**
(`RecordsRead::$outdated`): nový snímek mohl záznamy přidat i ubrat, vyrovná
je až úplný běh Převést. Zamčená oblast, jejíž doklady v cíli chybí (po
přestavbě bez fáze převodu), je `lockedToConvert` a převést ji jde.

### Úloha na pozadí (D113, D118)

Záznamy se **nikdy nepřevádějí v požadavku**. Druh úlohy `records` (režim
`convert` nebo `check`, fáze `records` / `recordsCheck`) v evidenci úloh
([raw-layer.md](raw-layer.md) kap. 13.7) nese oblast (`area`) a průběh
**počtem záznamů** (`Job::progress()` s jednotkou `count`;
`JobRun::count()` — první a poslední hlášení se zapíše vždy).

- Akce záznamu oblasti **Převést** (`ConvertAreaAction`) a **Zkontrolovat**
  (`CheckRecordsAction`, `imports.core.checkRecords`) úlohu založí a spustí
  odpojený `shpd-ds import-convert <kód> --area=<id> --job=<id>
  [--dry-run]` (`JobSpawner::spawnRecords()`); potvrzení jmenuje počty
  skupin.
- **Převést vše** převede tabulkové oblasti synchronně a pro oblast
  záznamů, která je na řadě, úlohu založí — výsledek akce to řekne.
  `AreaConverter` sám oblast záznamů nepřevádí nikdy
  (`AreaRuleException::RECORDS_BY_JOB`).
- **Konzole** `import-convert --area=documents` ([cli.md](cli.md)) si úlohu
  zakládá sama s původem `cli`; `--dry-run` = Zkontrolovat, `--group`,
  `--from`, `--to`, `--key`, `--limit` = běh s filtrem.
- **Přestavět z rozhodnutí** převádí záznamy jako svou poslední fázi `records` v témže
  procesu (§ 8). Začít od začátku záznamy nepřevádí — převod začíná znovu Úvodním nastavením.

Úloha drží zámek zdroje převodu — načtení snímku a mazání zdroje během ní
neprojde — a končí `done` i s nálezy (souhrn začíná „Warning:“); `failed`
je běh odmítnutý pravidly nebo spadlý.

## 7. Obrazovky

Sekce **Import dat** (`navSections`, id `imports`) — jen se zapnutým
doplňkem a jen pro správce zdroje dat (stránka, tabulky i viewery jsou
`adminOnly`). První v sekci je stránka **Převod dat**, agendy pod ní jsou
podrobnosti.

| Položka | Obsah |
|---------|-------|
| stránka `imports.core.conversion` Převod dat | hlavní vstup do převodu: Další krok, karty kroků, oblasti s náhledy (níže) |
| `imports.core.sources` Zdroje převodu | detail = snímek, období, mapy a úlohy zdroje (níže) |
| `imports.core.areas` Oblasti převodu | oblasti plánu v pořadí plánu se způsobem a stavem; detail s plánem převodu oblasti (níže) |
| `imports.core.maps` Mapy | počty položek podle stavu, barva podle nejhoršího stavu, oblast mapy a její zámek, akce Otevřít položky |
| `imports.core.mapEntries` Položky map | výchozí layout tabulka se **záložkami nad seznamem** podle toho, co s položkami udělat (níže → Záložky položek map): sloupce starý údaj, mapa (bez zvolené mapy), **použito u**, cíl (u oblasti s `targetChoice` **výběr v řádku**) a proč; filtry mapa / akce / **cíl neexistuje** / navrhl / použito v období / ve snímku |

Formuláře: zdroj (první převáděný rok), mapa (politika, výchozí cíl),
položka (akce, cíl a vstupy založení — § 6). Řádky se z formuláře
nezakládají — dokumenty to odmítnou. Oblast formulář nemá, pracuje se s ní akcemi.

Detail mapy i položky vypisuje **oblast** a u zamčené oblasti upozornění,
že položky jdou jen číst (`ImportsViewerBase::mapLocked()`).

**Odkazy v detailu položky** (D103): skupina „Založení ve zdroji dat“ má
řádek za každý sloupec `create_values` s odkazem (§ 2) — vyřešený popiskem
cílového záznamu (u účtu číslo a název), nevyřešený důvodem
(`ConvertTelling::unresolvedReason()`), a „založit“ odkazované položky,
jejíž řádek ještě nevznikl, klíčem s dovětkem „(založí se)“. Vyhodnocuje
je táž služba jako plán převodu (`Areas\ValueReferences`, bez ohledu na
rozhodnutí položky). Seznam položek ani závislé řádky odkazy nevypisují.

**Vstupy založení v položkách** (D127): táž skupina detailu vypisuje před
odkazy vstupy mapy — enum názvem z číselníku sloupce, odkaz popiskem
záznamu (zmizelý záznam „… — ve zdroji dat není“), nevyplněný povinný
vstup u akce „založit“ slovem „nevyplněno“. Seznam položek je ukazuje
u cíle („Měna: Euro · Účet: 221 …“ — popisky odkazů jedním dotazem na
odkazovanou tabulku a stránku). Položka s akcí „založit“, které povinný
vstup chybí (navržená i schválená), nese v seznamu štítek **chybí vstup**
a v hlavičce detailu štítek **Chybí vstup**; schválenou ukáže i filtr
**k rozhodnutí** (`PendingEntries::condition()` s povinnými vstupy podle
map — tytéž položky počítá stav oblasti z plánu převodu). Bez konektoru
vstupy známé nejsou a nevypisují se.

**Záložky položek map** (#225 D10, `tasks/import-decisions-ui.md`).
Seznam Položky map dělí položky do záložek **nad seznamem**
([frontend.md](frontend.md) → Záložky vieweru) podle toho, co s nimi
udělat; každá položka je právě v jedné:

| Záložka | Co v ní je |
|---------|------------|
| **Konflikty** | položky, kterým plán převodu mapy hlásí konflikt klíče (`keyTaken`); bez záznamů se neukazuje (`hideEmpty`) |
| **S návrhem** | nabízené (`need > 0`) bez rozhodnutí, které návrh mají — i návrh „nepřevádět“ |
| **K výběru** | nabízené bez rozhodnutí a bez návrhu, a schválené „založit“, které neplatí (chybí povinný vstup, v oblasti se nezakládá) |
| **Vybrané** | schválené „zmapovat“ a „založit“ |
| **Nepřevádí se** | schválené „nepřevádět“ |
| **Ostatní** | bez rozhodnutí a převod je nepotřebuje (`need = 0`), a co ve snímku není |

- **Pravidlo je na jednom místě** — `Maps\EntryTabs`: predikát nad řádkem
  (`of()`), podmínka dotazu (`condition()`) a počty všech záložek jedním
  dotazem (`countsSql()`). Řádky záložky i její počet jdou z téže
  podmínky; pořadí pravidel je konflikt → mimo snímek → bez platného
  rozhodnutí (`PendingEntries::isOpen()`) podle potřeby a návrhu → platné
  rozhodnutí podle akce. **Platné rozhodnutí je vidět jako rozhodnutí
  i s `need = 0`** — převod ho provede bez ohledu na potřebu.
- **Konflikt není pravidlo záložky**: říká ho plán převodu mapy
  (`KeyConflicts::ofMap()`) a do záložky přichází jako seznam id — jen
  s **jednou mapou zvolenou filtrem**, jednou na odpověď, a jen když mapa
  má schválené „založit“ ve snímku. Ostatní důvody konfliktu plánu záložku
  nemají: chybějící vstup založení je „K výběru“, zbylé jsou vidět ve
  sloupci Proč u položky ve „Vybraných“.
- Seznam se **otevírá na první neprázdné záložce** zleva
  (`opensOnFirstNonEmptyTab()`); odkaz ze stránky smí záložku určit
  (`target.tab` — Rozhodnout, Rozhodnout účty, Konflikty).
- **Pod záložkami je obsah nad seznamem** (`getListHeader()`): věta, co
  s položkami záložky (`tab.<id>.hint` ve `viewerLabels.jsonc`), se
  zvolenou mapou v záložce S návrhem tlačítko **Schválit návrhy (N)**
  (akce záznamu mapy přes `recordActionsOf()`, jen pro toho, kdo ji smí)
  a v záložkách S návrhem a Vybrané upozornění na sloučené cíle s akcemi
  (§ 6).
- **Sloupce podle mapy** (`getGridColumnsFor()`): se zvolenou mapou nese
  seznam názvy z plánu (`entryColumns` — „Starý účet“, „Účet v Shipardu“)
  a sloupec Mapa mizí. Sloupec Akce není — co se s položkou stane, říká
  **Cíl**: popisek cíle, „… (založí se)“ nebo „Nepřevádí se“ (u výběru
  v buňce zástupným textem). Počet použití v období, obrat, poslední
  použití a kdo navrhl jsou v detailu položky.
- **V záložce Konflikty má řádek tlačítko Vyřešit** (akce řádku gridu,
  § 6 → Řešení konfliktu klíče).
- Filtry **Potřeba**, **Stav**, **K rozhodnutí** a skrytý **Konflikt**
  zanikly — nahradily je záložky.

**Výběr cíle v řádku** (#225 D9, `tasks/import-scope-wizard.md` U5).
Oblast plánu s vlastností `targetChoice` (`true`, nebo `{label}` —
`Areas\TargetChoice`; smí ji mít jen oblast s mapou, jejíž cílová tabulka
má registrovaný lookup, hlídá test nad stromem) má ve sloupci Cíl seznamu
Položky map **výběr z cílové tabulky** (buňka `choice`,
[modules.md](modules.md) kap. 5 → Výběr v buňce):

- **Která položka výběr má a jak vypadá jeho lookup**, říká jen
  `Maps\TargetChoices` — sdílí ho seznam i akce. Výběr mají položky
  nerozhodnuté, s návrhem i schválené „zmapovat“ (cíl jde změnit) v mapě,
  kterou jde měnit (ne zamčená oblast, ne mapa jen ke čtení); schválené
  „založit“ a „nepřevádět“ se nejdřív ruší. Oblast s `proposeByPrefix`
  omezuje lookup podmínkou svého pravidla a nabídce po otevření dává
  přednost záznamům pod předponou kandidáta (`prefer` — po otevření účty
  pod 518, psaním celý rozvrh).
- Výběr volá akci záznamu **`chooseTarget`** (`Actions\ChooseTargetAction`,
  jen správce; z detailu položky má dialog s týmž lookupem):
  `EntryDecisions::mapTo()` převede id z lookupu na referenci **`@klíč`**
  (`TargetTables` — do mapy se id nikdy neukládá, rozhodnutí musí přežít
  přestavbu), položku rovnou **schválí** jako „zmapovat“ a přepočítá
  potřebu. Výběr téhož cíle, jaký dal návrh, je schválení návrhu
  (navrhovatel zůstává). Cíl akce neomezuje podmínkou lookupu — pravidlo
  je jako u ručního cíle existence jednoho živého záznamu.
- Řádek po výběru **zůstává na místě** (`MapEntriesViewer::gridRecord()`),
  i když už do záložky nepatří; mění se jen počty záložek a obsah nad
  seznamem. Do buňky jde **rovnou psát** — znak na buňce s fokusem otevře
  nabídku a je začátkem hledání ([frontend.md](frontend.md) → Výběr
  v buňce).
- Sloupec **Použito u** říká, kolik položek převáděných oblastí na
  položku odkazuje (`need_count`, § 3) a — když se převádějí doklady, které
  na oblast odkazují — kolikrát je v dokladech („3 · doklady 120×“; #225
  D22, `Maps\EntryUsage`, § 6). Hodnota používaná jen doklady tak nemá
  nulu.
- **Věta záložky K výběru** (#225 D21, `MapEntriesViewer::chooseHint()`):
  se zvolenou mapou větu oblasti z plánu (`chooseHint: {optional,
  required}` — Účty: „Vyber účet, nebo nech na později. Položky se
  převedou i bez něj a účet jim doplníš potom.“ / „Vyber účet. Doklady na
  něj čekají.“), jinak obecnou „Shipard k nim návrh nemá. U každé vyber
  cíl, nebo zvol Nepřevádět.“ s dovětkem „Nemusíš hned.“ Která věta
  platí, říká potřeba: `optional` / dovětek jen když **žádná** položka
  záložky mapy nemá `need = 2` (hledání a filtry se do toho nepočítají). Položka bez návrhu v oblasti
  s `proposeByPrefix` má důvod „Vyber z {count} účtů pod {prefix}“.
- **Rozhodnout** má na stránce Převod dat každá oblast s mapou: odkaz na
  záložku K výběru s popiskem z `targetChoice` (Účty: „Rozhodnout účty“,
  Druhy položek: „Rozhodnout druhy položek“), jinak obecným
  (`AreaTelling::chooseTargetsAction()`). Lišta seznamu Položky map má
  navigační akci **Převod dat** zpět na stránku.

### Stránka Převod dat (D95–D101)

Zadání `tasks/import-conversion-page.md`. Stránka říká, v jakém stavu
převod je a **co udělat dál**, a dá to udělat: je to třída doplňku
`Ui\ConversionPage` nad mechanismem stránek jádra
([modules.md](modules.md) kap. 5 → Pole `pages`, #194) — deklarace v
`module.jsonc` (`pages`: `conversion`, sekce `imports`, `navOrder` 5,
`adminOnly`), **bez komponenty frontendu a bez vlastního endpointu**.
Stránka jen čte; co se má stát, provedou akce záznamu zdroje převodu
a oblasti (`recordActions`) a navigace. Po akci se stránka načte znovu.

Týká se **jediného otevřeného zdroje převodu** (D75). Bez něj má jen hlášku
a akci Zdroje převodu, karty se neukazují:

| Situace | Hláška |
|---------|--------|
| zdroj převodu ještě není | napojí ho správce serveru (`shpd-ds raw-source set`), ručně `shpd-ds raw-load` |
| všechny zdroje jsou zamčené | převod je ukončený; štítek „Zdroj zamčený“, u jediného zdroje jeho kód v podtitulu |
| otevřených zdrojů je víc (z doby před D75) | není jasné, ze kterého převod běží — zamknout dokončené |

**Co stránka vrací** (`ConversionPage::build()`):

| Část | Obsah |
|------|-------|
| titulek, podtitul | „Převod dat“; kód zdroje · čas aktivního snímku · převáděné období (`convert_from` → konec snímku) — bez snímku nebo prvního roku jen to, co je. U zdroje s vybraným rozsahem navíc **co se převádí**: „převádí se: Osoby, Položky · používané od roku 2024, s výchozím účtovým rozvrhem Shipardu“ (#225 D2) |
| štítek | „Režim převodu“ u zdroje dat v režimu převodu (D65) |
| hlášky | první je **Další krok** (`Ui\Page\NextStepNotice`), za ní hlášky plánu (níže) |
| akce | první = hlavní tlačítko: akce dalšího kroku; za ní ostatní akce záznamu zdroje (menu) a odkaz **Zdroj převodu <kód>** (`open_viewer` na detail zdroje). Bez hlavní akce je první odkaz na zdroj |
| karty | karta na krok plánu v pořadí plánu, těla vždy líná; u zdroje s vybraným rozsahem jen kroky s oblastí v rozsahu, za nimi karta **Doplnit účty položek** a **Mimo rozsah** (níže Stránka podle rozsahu) |
| `refreshSeconds` | 5, dokud pro zdroj běží úloha (`ConversionPage::REFRESH_SECONDS`) — stránka se obnovuje sama |

Kde se co rozhoduje: další krok `ConversionStatus::nextStep()`, rada pro
oblast `Overview\AreaAdvice`, karty a položky `Ui\Page\StepCards` (bez
databáze, nad stavem plánu), výběr akce `Ui\Page\PageActions`, náhledy
`Ui\Preview\AreaPreviews` (§ 6a → Náhled oblasti), texty o oblasti, které
říká stejně stránka i viewery, `Ui\AreaTelling`. Texty stránky jsou
v katalogu `imports.core.pageTexts` (`config/pageTexts.jsonc`, ICU jako
texty feedu; úplnost hlídá `PageTextsCatalogTest`), texty sdílené s viewery
v `imports.core.viewerLabels`.

#### Další krok

**Další krok** je první nesplněná podmínka v tomto pořadí
(`Overview\NextStep`, rozhodování `Overview\ConversionState::nextStep()`):

| Pořadí | Podmínka | Krok | Úroveň |
|--------|----------|------|--------|
| 1 | pro zdroj běží úloha na pozadí (načtení snímku, Přestavět z rozhodnutí, Začít od začátku, převod záznamů) | „Běží úloha: <druh>“ s fází, u převodu záznamů i „N z M“; průběh je ve stavovém řádku | `info` |
| 2 | poslední Přestavět z rozhodnutí nebo Začít od začátku selhalo nebo bylo přerušeno — z obou ta, která běžela naposled (`NextStep::RebuildFailed` / `StartOverFailed`, #196 D146) | „Přestavět z rozhodnutí se nedokončilo — zdroj dat může být neúplný. Spusť akci Přestavět z rozhodnutí ještě jednou.“ / „Začít od začátku se nedokončilo — …“ | `warning` |
| 3 | poslední načtení snímku selhalo nebo bylo přerušeno | hláška chyby a „spusť znovu akci **Načíst nový snímek**“ | `warning` |
| 4 | zdroj je zamčený | „Zdroj převodu je zamčený“ — další snímek nepřijme a nic se z něj nepřevádí | `info` |
| 5 | zdroj nemá aktivní snímek | spárovaný zdroj: akce **Načíst nový snímek**; nespárovaný: napojení nastavuje správce serveru (`raw-source set`), do té doby ručně `shpd-ds raw-load`; nepoužitelné párování: důvod vypíše `raw-source list` | `warning` |
| 6 | druh zdroje nemá konektor | zapnout modul konektoru | `warning` |
| 7 | snímek neprošel vymazáním tajemství (`redacted` je `NULL`, D39) | načíst nový balík | `warning` |
| 8 | není vybráno, co se převádí — zdroj nemá rozsah ani první rok (`SourceScope::isSet()`) | „vyber, co chceš převést“: průvodce **Co chci převést** | `info` |
| 9 | mapy nejsou aktuální | akce **Obnovit mapy** | `info` |
| 10 | krok Úvodní nastavení má nerozhodnuté oblasti, které zdroj umí dodat | „<krok> — převzít ze zdroje“: akce **Převzít úvodní nastavení ze zdroje** (`NextStep::TakeSetup`) | `info` |
| 11 | plán má nedokončenou oblast | „<krok> — <oblast>: zvolit způsob / schválit návrhy (N) / 14 účtů bez návrhu / rozhodnout 14 účtů / vyřešit konflikty (N) / podívej se, co nejde převést (N) / Převést / označit Hotovo“ podle stavu oblasti (níže; co se rozhoduje, jmenuje plán oblasti — `entryNoun`, #225 D21); oblast s daty z jiného způsobu „<krok> — <oblast>: Přestavět z rozhodnutí“ jako varování; **oblast záznamů** „<krok> — zkontrolovat doklady / převést doklady / vyřešit nálezy dokladů (N)“ (poslední jako varování, níže); oblast, jejíž schválené položky míří na cíl, který neexistuje, „<krok> — <oblast>: 2 účty míří na cíl, který neexistuje“ jako varování — `NextStep::TargetMissing` u odemčené, `TargetMissingLocked` u zamčené (#195 D152) | `info` |
| 12 | nic z toho | „Převod je hotový“ — všechny oblasti, které se převádějí, jsou označené jako hotové; zbývají-li účetní položky bez účtu, i „Zbývá doplnit účet u N účetních položek. Můžeš to udělat kdykoli.“ (karta Doplnit účty položek, níže) | `success` |

- **Hlavní tlačítko stránky** je akce dalšího kroku
  (`ConversionPage::mainAction()`): kroky 2 až 9 akce záznamu zdroje
  (Přestavět z rozhodnutí, Začít od začátku, Načíst nový snímek, Co chci
  převést, Obnovit mapy), rada
  Převést vše akce `convertAll`, krok 10 Převzít úvodní nastavení ze
  zdroje a krok 11 **akce, která radu provede** — akce záznamu oblasti
  (Způsob, **Schválit návrhy (N)**, Převést, Hotovo) s názvem oblasti
  v popisku („Účty: Převést“),
  u položek bez návrhu **Rozhodnout** (popisek z `targetChoice` — Rozhodnout
  účty) na záložku K výběru, u rozhodování **Rozhodnout položky** na mapu
  oblasti (otevře se na první neprázdné záložce), u konfliktů **Vyřešit
  konflikt (N)** — jediný konflikt rovnou jeho dialogem, víc na záložku
  Konflikty —, u položek bez cíle **Položky bez cíle** s filtrem „Cíl
  neexistuje“ a u zamčené oblasti s nimi **Odemknout**, u oblasti
  `settings` Otevřít oblast (parametry se rozhodují v Nastavení). Akce, kterou uživatel spustit nesmí nebo která
  není dostupná, hlavním tlačítkem není. Kroky 1, 4, 6 a 12 akci nemají.
- **Rada pro oblast je na jednom místě** — `Overview\AreaAdvice::of(stav
  oblasti, kandidáti převzetí)`: `undecided` → zvolit způsob (`ChooseMode`,
  v kroku Úvodní nastavení s kandidáty převzetí `TakeSetup`), `stale` →
  obnovit mapy, `mismatch` → Přestavět z rozhodnutí (D89), `toDecide` → rozhodnout,
  `toConvert` / `lockedToConvert` → Převést, `ready` → Hotovo, `done` nic.
  **Položky bez cíle** (`AreaStatus::targetMissingToDecide()` > 0, #195
  D152) mají přednost: `toDecide` → `TargetMissing` (rozhodnout je znovu;
  akce **Položky bez cíle (N)** = `open_viewer` na Položky map s filtry
  mapy a „Cíl neexistuje“, `AreaTelling::targetMissingEntriesAction()`,
  i v menu oblasti a v detailu oblasti), `lockedToConvert` →
  `TargetMissingLocked` (akce **Odemknout**, `AreaAdvice::ACTION_UNLOCK`)
  — u zamčené oblasti až když Převést nemá co dělat (nejdřív Převést,
  § 6a). Převést vše má před oběma přednost, oblasti držené jen tímto
  nálezem ale nepočítá (`PlanStatus::lockedToConvert()`).
  **Konflikty** (#225 D12, D19): stav `conflict` → `ResolveConflicts`
  („<krok> — <oblast>: vyřešit konflikty (N)“, varování; akce **Vyřešit
  konflikt (N)** = `open_viewer` na Položky map s mapou oblasti a záložkou
  Konflikty, `AreaTelling::conflictEntriesAction()` s popiskem
  `PageActions::resolveConflictsLabel()`; v menu a detailu oblasti
  **Konflikty (N)**), zamčená oblast držená jen konflikty
  (`AreaStatus::conflictsToResolve()`
  > 0) → `ResolveConflictsLocked` (akce **Odemknout**). Položky bez cíle
  mají přednost před konflikty.
  **Nejde převést** (#225 D19): stav `findings` → `ShowFindings`
  („<krok> — <oblast>: podívej se, co nejde převést (N)“, varování; akce
  **Ukázat, co nejde převést (N)** = `open_detail` oblasti na záložce Plán
  převodu, `PageActions::showFindings()`; řádky nálezů jsou v náhledu
  odkazy na Položky map — #225 D24, § 6a), zamčená oblast držená jen
  nálezy (`AreaStatus::findingsToShow()` > 0) → `ShowFindingsLocked` (akce
  **Odemknout**). Konflikt má před ostatními nálezy přednost; Další krok
  u konfliktu zmíní i je (`AreaFocus::$otherFindings`).
  **Návrhy a položky bez návrhu** (#225 D11): ve stavech `toDecide`,
  `toConvert` a `ready` jde před Převést i Hotovo to, co zbývá rozhodnout
  — nabízené návrhy (`AreaStatus::proposalsToApprove()` > 0) →
  `ApproveProposals` (akce oblasti **Schválit návrhy (N)**,
  `AreaAdvice::ACTION_APPROVE_PROPOSED`, § 6), pak nabízené položky bez
  návrhu (`offeredToChoose()` > 0) → `Choose` (odkaz na záložku K výběru).
  Jsou-li to jen položky, na které převod nečeká (`need = 1`), rada to
  řekne („— nemusíš, převod na ně nečeká“) a `AreaAdvice::besides()` dá
  **vedlejší radu**: u `toConvert` Převést, u `ready` Hotovo — řádek
  oblasti ji kreslí jako vedlejší tlačítko (**Převést**, **Hotovo i bez
  nich**), takže rozhodovat to, co rozhodovat nemusíš, není podmínka
  dalšího kroku.
  **Texty rad jmenují, co se rozhoduje** (#225 D21): „Účty: rozhodnout 14
  účtů“, „Druhy položek: 3 druhy položek bez návrhu — vyber cíl“ — jméno
  s počtem dává plán oblasti (`entryNoun`, ICU plurál nad `{count}`), bez
  něj obecné „hodnoty“ (`Ui\Page\EntryNouns`, jediné místo). „Položky
  mapy“ texty `next.*` ani `advice.*` neříkají.
  **Oblast záznamů** radí podle výsledků (`AreaAdvice::of()` s
  `RecordsRead`, níže → Oblast záznamů na stránce).
  `AreaAdvice::action()` říká akci záznamu, která radu provede (`null` =
  rozhoduje se v položkách mapy nebo v Nastavení), `onSource()`, jestli
  je to akce zdroje, a `nextStep()` krok, kterým se rada hlásí. Čte ji
  Další krok (pro oblast, na které převod stojí) i karta kroku (pro první
  nedokončenou oblast kroku) a položka oblasti. Co plyne z celého plánu
  (Převést vše), přidává volající.
- **Krok 10** (D73) platí, když převod stojí na nerozhodnuté oblasti
  kroku `setup` a `SetupFromSource::candidates()` něco vrací
  (`AreaFocus::$takeSetup`). Způsob jedné oblasti jde dál zvolit u ní
  v kartě kroku.
- **Krok 11 říká oblast, na které převod stojí** (`Areas\AreaFocus` z
  `PlanStatus::focus()`): první nedokončená oblast prvního odemčeného
  nedokončeného kroku. U nerozhodnuté oblasti s návrhem způsobu od zdroje
  rada návrh zmíní i s důvodem (`AreaFocus::$proposedMode`, D82);
  rozhodování hlásí počet (`ApproveProposals` počet návrhů,
  `ChooseEntries` počet položek bez návrhu, `DecideArea` — u oblasti
  plněné ručně z `AreaStatus::$mapPending`, jinak z plánu převodu).
  `lockedToConvert`
  (D72): je-li takových oblastí v celém plánu víc
  (`AreaFocus::$lockedToConvert`, počítají se i kroky, které na převod
  teprve čekají), radí **Převést vše** na zdroji (`ConvertAll`, „Další
  krok: Převést vše (oblastí: N)“); je-li jedna, radí Převést u ní a že
  konflikt chce oblast odemknout. Rozhodnutí je čisté
  (`ConversionState::withFocus()->nextStep()`), oblast do něj dodává
  `ConversionStatus::nextStep(?AreaFocus)`.
  U oblasti `settings` mluví rada o parametrech: `toDecide` →
  „rozhodnout parametry (N)“ v Nastavení → Nastavení zdroje dat,
  `toConvert` → Převést nastaví nerozhodnuté parametry a zbytek jsou
  nálezy plánu.
- **Načtení snímku** má dva texty: jde-li snímek načíst akcí (zdroj je
  spárovaný a párování jde použít), radí akci Načíst nový snímek; jinak
  říká, že napojení nastavuje správce serveru.
- **Hlášky plánu** za Dalším krokem (`ConversionPage::planNotices()`):
  hotové oblasti, jejichž cíl neodpovídá rozhodnutím, s radou Převést vše
  (`PlanStatus::lockedToConvert()`), oblasti s daty z jiného způsobu
  s radou Přestavět z rozhodnutí a **nové hodnoty v hotové oblasti** (§ 6a) — po
  jedné hlášce na oblast (řádek oblasti má k tomu štítek „Potřebuje
  dorozhodnout“ a akci Odemknout a rozhodnout, níže). Co už říká Další krok, se neopakuje (jedna
  oblast k převedení s radou Převést u ní, Převést vše, jedna oblast
  s daty z jiného způsobu). Oblast s neaktuální mapou plán převodu nemá
  (`AreaStatus::$stale`), takže po novém snímku nebo po přestavbě má
  stránka jen Další krok Obnovit mapy — hlášky plánu přijdou po obnově.

- **Kroky 1 až 3** čtou evidenci úloh (D61, D72, #196 D146). Krok 1 je
  úloha, která pro zdroj právě běží, ať je jakéhokoli druhu
  (`ConversionStatus::$runningJob`). Krok 3 čte poslední načtení snímku
  (`fetch`), krok 2 poslední z přestavby a Začít od začátku (`rebuild`,
  `startOver` — jedním dotazem `JobLog::lastOfKinds()`; o varování
  rozhoduje ta, která běžela naposled, starší selhaná úloha druhého druhu
  se nepočítá): selhaná nebo přerušená varuje jen do dalšího běhu — je to
  poslední úloha, takže po ní žádná úspěšná není. Nedokončená přestavba
  nebo Začít od začátku má přednost: zdroj dat může být napůl smazaný.
  Ve stavovém řádku chyba není: není to stav prostředí.

- **Mapy jsou aktuální**, když má řádek každá mapa konektoru a žádná není
  neaktuální. Neaktuální je mapa bez obnovy, se statistikou za jiné období
  (`period_from` ≠ `convert_from`), nebo obnovená dřív, než se načetl
  dnešní aktivní snímek (`refreshed_at` < `loaded_at`). Bez obnovy jsou
  i mapy po resetu zdroje dat — přestavba jim čas obnovy smaže
  (`MapStore::markStale()`, § 8). Mapa, kterou
  konektor už nedefinuje, krok neblokuje.
- **Do rozhodnutí se nepočítají** položky map oblastí, které se
  nepřevádějí (způsob `skip`), ani položky s `present = 0`
  (hodnota ve snímku není, nepřevádí se). Tab Mapy je dál ukazuje ve
  sloupci „Chybí ve snímku“. Položky map oblastí plněných ručně nebo
  výchozími daty se rozhodují — mapa tam převádí staré hodnoty na záznamy
  v cíli (D86), ve výchozích datech i zakládá vlastní záznamy (D91).
- **Rozhodnout položky** (`AreaTelling::decideEntriesAction()`, detail
  oblasti a Další krok `DecideArea`) otevře Položky map s mapou oblasti na
  první neprázdné záložce (S návrhem, pak K výběru) — od #225 D10 tedy
  neukazuje přesně položky, na které převod čeká: v záložkách jsou
  i nabízené položky s `need = 1`. Které položky drží stav oblasti, říká
  dál jen `Maps\PendingEntries` (predikát a podmínka SQL nad mapami, kde
  schválené „založit“ neplatí — `MapStore::mapsWithoutCreate()` —, bez map
  s politikou `skip`); filtr „K rozhodnutí“ zanikl se záložkami.
- **Filtr „Cíl neexistuje“** (`targetMissing`, ano / ne, #195 D154):
  schválené „zmapovat“, jejichž cíl v cílové tabulce není — podmínka
  `TargetTables::targetMissingCondition()` pro každou cílovou tabulku map
  ve výběru (s filtrem Mapa jen její), poddotaz přes index klíče. Řádek
  seznamu i mřížky má za stavem štítek **Cíl neexistuje** a cíl červeně,
  detail položky odznak; příznak počítá `MapEntriesViewer::withTargetLabels()`
  týmž fragmentem jedním dotazem na cílovou tabulku a stránku — ne
  `refProblem()` po položkách, a ne z chybějícího popisku cíle (ten
  nejednoznačný klíč neodhalí). Otevírá ho akce **Položky bez cíle** (výše).

#### Karty kroků (D97)

Karta na krok plánu, `id` = id kroku, titulek „<pořadí> · <název>“
(`StepCards::card()`).

| Stav kroku | Karta |
|------------|-------|
| čeká na předchozí (`Locked`) | tlumená (`muted`), štítek „Čeká na: <kroky z `requires`, které nejsou hotové>“ (`StepCards::waitingFor()`), bez podtitulu a akce; rozbalit jde — oblasti bez akcí, náhledy ano |
| otevřený | štítek stavu kroku (číselník `imports.core.stepStates`), podtitul = rada pro první nedokončenou oblast („Střediska: rozhodnout položky (5)“), hlavní akce = akce té rady |
| data z jiného způsobu (`Mismatch`) | tón `warning`, podtitul „<oblast>: data z jiného způsobu — Přestavět z rozhodnutí“ |
| hotový (`Done`) | tón `success`, sbalený, podtitul „Dokončeno <čas> — <kdo>“ podle posledního Hotovo v kroku (bez jména jen čas), bez akce |

- **Rozbalený** (`open`) je krok, na kterém převod stojí
  (`PlanStatus::currentStep()`); rozbalení dál drží klient.
- **Karty radí jen v plánu.** Dokud převod stojí na něčem před plánem
  (běžící úloha, snímek, konektor, mapy), karty podtitul s radou ani akci
  nemají — říká to Další krok. Dokud není vybráno, co se převádí, radí
  karta Úvodního nastavení průvodce Co chci převést.
- Krok Úvodní nastavení s kandidáty převzetí radí **Převzít úvodní
  nastavení ze zdroje** (akce zdroje); položky oblastí radí vždy akci nad
  oblastí samotnou.

#### Oblasti v těle karty (D98)

Tělo karty (`ConversionPage::cardBody()`, líné — čte cílová data) má
položku na oblast kroku v pořadí plánu (`StepCards::item()`):

- **název** s odkazem `open_viewer` do detailu oblasti,
- **název** oblasti `settings` s jediným parametrem je jméno parametru
  a jeho hodnota („Druh osnovy: pro podnikatele“ —
  `AreaTelling::areaTitle()`, hodnotu slovy dává `parameterValue()`):
  rozhodnutá, před převodem navržená zdrojem, bez obojího jen jméno
  (#225 D21); název oblasti v plánu se nemění. Tabulka parametrů
  (`settingsTable()`) píše hodnoty stejně slovy — ne kód `default`,
- **štítky** (`StepCards::areaBadge()`, #225 D12, D16): stav oblasti
  (číselník `imports.core.areaStates`; hotová oblast k převedení varovně);
  stav `conflict` s počtem „Konflikt (N)“ a stav `findings` s počtem
  „Nejde převést (N)“ (#225 D19); hotová oblast, do které přibyly
  hodnoty k rozhodnutí (`AreaStatus::hasNewValues()`), místo „Hotovo“
  varovně **„Potřebuje dorozhodnout“**; oblast, kterou přidala změna
  výběru a ještě není hotová (`SourceScope::$added`), navíc **„Nové“**,
- **řádek pod názvem:** u oblasti k dorozhodnutí začíná „Bylo hotovo“;
  způsob (nerozhodnutý se neopakuje — říká ho
  štítek; návrh zdroje „zdroj navrhuje: <způsob>“ zůstává), počty
  „k rozhodnutí • k zápisu • nálezy“ (`AreaTelling::areaCounts()` — tytéž
  jako seznam oblastí, nálezy včetně uložených nálezů posledního Převést,
  D80), kdy byla oblast převedená, **věta o změnách** (níže) a u Položek
  poznámka, kolik účetních položek zůstalo bez účtu
  (`ItemAccountsCard::rowNote()`), a **věta o nálezech**
  (`Ui\Page\AreaFindings::sentence()`, #225 D19): má-li Převést co zapsat
  a zbývají konflikty, „Konflikty k vyřešení: N — Převést je nezmění.“;
  nemá-li co zapsat a zbývají jiné nálezy, jediný nález jménem a důvodem
  („1 položka nejde převést: Kopírování — jednotka: Stránka se podle mapy
  Jednotky nepřevádí.“), víc počtem. V oblasti s osobními údaji (náhled
  `persons` / `ownPerson`) a u odkazu na položku takové oblasti se jméno
  neříká,
- **hlavní akce** podle rady pro oblast, před ní nejvýš jedno **vedlejší
  tlačítko** (`PageItem::$secondary`, `PageActions::besides()`): Převést
  nebo „Hotovo i bez nich“ vedle rozhodování, na které převod nečeká;
  vedle Převést **Vyřešit konflikt (N)**, když plán hlásí konflikt kódu
  (i před prvním Převést — má přednost před „Ukázat rozdíly“, které pak
  jdou do menu), jinak „Ukázat rozdíly“ vedle „Převést změny“; vedle
  Vyřešit konflikt **Ukázat, co nejde převést (N)** a naopak (#225 D19); hotová oblast k dorozhodnutí má hlavní akci **Odemknout
  a rozhodnout** (`PageActions::reopen()` — akce Odemknout s jiným
  popiskem; po odemčení se řádek načte znovu a hlavní tlačítko vede na
  položky, jádro po akci záznamu samo nenaviguje); **menu:** ostatní akce
  záznamu oblasti (Způsob, Schválit návrhy, Převést, Hotovo, Odemknout,
  Reset oblasti), Rozhodnout, Rozhodnout položky, Otevřít položky
  a Otevřít oblast (`PageActions::areaMenu()`),
- **obsah** = náhled oblasti (§ 6a → Náhled oblasti).

Dostupnost a dialogy akcí řeší akce samy; stránka z nich jen vybírá
(`PageContext::recordActions()`). Oblast čekajícího kroku akce nemá.

**Co Převést změní** (#225 D16, `Ui\Page\AreaChanges`). U oblasti
s tabulkou, kterou Převést už jednou zapsal a teď má znovu co zapsat
(`AreaChanges::applies()` — ne `settings`, ne oblast záznamů, ne první
převod), říká stránka předem, co se stane, a všechna tři místa čtou tutéž
větu:

| Kde | Co |
|-----|-----|
| řádek oblasti | věta `sentence()`; zastoupí počty „k zápisu“, když kromě zápisů nic nezbývá |
| tlačítko | **Převést změny (N)** — `count()`: u oblasti, kde se jen mění existující záznamy, počet záznamů, jinak počet zápisů |
| potvrzení akce Převést | „Zdroj dat se změní. <věta> Pokračovat?“ (`ConvertAreaAction`) |

- Jen změny existujících záznamů: „3 záznamy se liší ve sloupcích:
  Telefon, E-mail.“ — názvy sloupců z definice tabulky (i závislé), nejvýš
  čtyři (`COLUMNS_SHOWN`), zbytek počtem; závislý řádek se počítá ke svému
  nadřazenému záznamu. Cokoli dalšího: „Přibude 5, změní se 2, do archivu
  1.“ (i obnovené, závislé záznamy a parametry podle způsobu).
- **Jmenují se sloupce, nikdy hodnoty** — ve větě ani v potvrzení nejsou
  osobní údaje. Čte se jen plán převodu, který stav oblasti už nese.
- **Ukázat rozdíly** (`PageActions::showChanges()`) otevře detail oblasti
  na záložce Plán převodu (`open_detail` s `tabId`
  `AreaTelling::PLAN_TAB`) jako náhled.
- První převod zůstává „Převést“ s potvrzením po skupinách; oblast, která
  už převedená byla a nemá zápis, o kterém by věta mluvila, „Převést
  znovu“.

#### Oblast záznamů na stránce (D117–D119)

Oblast záznamů (§ 6b) nemá položky k rozhodnutí — rada pro ni plyne
z **výsledků po záznamech** (`AreaAdvice::of(stav, 0, RecordsRead)`; jen ve
stavech `toConvert` a `lockedToConvert`, ostatní stavy radí jako jinde):

| Výsledky | Rada | Akce |
|----------|------|------|
| žádné (nic není zkontrolováno ani převedeno) | **Zkontrolovat** (`CheckRecords`) | akce záznamu `imports.core.checkRecords` |
| záznamy čekají na převod; hotová oblast, jejíž doklady v cíli chybí; výsledky nejsou z úplného běhu nad aktivním snímkem | **Převést** (`ConvertRecords`) | akce záznamu Převést — založí úlohu |
| Převést nemá co převést a zbývají záznamy s nálezem | **Vyřešit nálezy** (`ResolveRecords`, varování) | **Nálezy (N)** — `open_viewer` na Doklady převodu s filtry oblasti a „S nálezem“ (`AreaTelling::recordFindingsAction()`) |

- **Řádek pod názvem** počítá záznamy: „V období • převedeno • k převodu
  • nálezy“ (`AreaTelling::areaCounts()`; převedený doklad s nálezem
  účtování je nález, ne hotový doklad).
- **Běžící úloha oblasti** (`Job::isRecordsOf()`): položka nemá hlavní
  akci a řádek pod názvem začíná průběhem — „Převod dokladů: 120 / 1 216“,
  u kontroly „Kontrola dokladů: …“, před první fází „Převod dokladů…“, u
  běhu bez známého celku jen počet (`StepCards::jobProgress()`). Stránka
  se po dobu úlohy obnovuje sama.
- **Menu oblasti** přidává **Nálezy (N)** a **Otevřít záznamy** (všechny
  výsledky oblasti; až když nějaké jsou).
- **Náhled** (`Ui\Preview\RecordsPreview`, druh `records`): úvodní věta —
  řádky v cíli, z toho ze zdroje, a „Zatím nezkontrolováno.“ / „Převést
  založí N dokladů; s nálezem: M.“ / „Převést nic nezapíše.“
  (`PreviewSentence`) —, **tabulka skupin** (skupina, v období, převedeno,
  nálezy; sloupec „Nepřevádí se“ jen když takové záznamy jsou), pod ní
  skupiny, které se **nepřevádějí**, s počtem a důvodem konektoru, a čas
  poslední kontroly a posledního převedeného záznamu. Tabulku skupin sdílí
  s detailem oblasti (`AreaTelling::recordsBlocks()`). Bez podkladu
  (způsob není zvolený, mapy nejsou aktuální, snímek chybí) má náhled jen
  větu.

#### Stránka podle rozsahu (#225 D2, D9)

U zdroje s vybraným rozsahem ukazuje stránka jen to, co se převádí. Co
vynechá, říká `Ui\Page\PageScope`: oblast **mimo rozsah, která se
nepřevádí**. Oblast mimo rozsah, kterou někdo přepnul na jiný způsob nebo
která drží data z jiného způsobu, zůstává ve svém kroku — je na ní co
dělat. Zdroj bez vybraného rozsahu nevynechává nic; seznam Oblasti
převodu a detail oblasti jsou úplné vždy.

- **Krok jen z vynechaných oblastí se nekreslí** a karty se číslují bez
  mezer; v kartě kroku nejsou ani jednotlivé vynechané oblasti.
- **Karta Mimo rozsah** (`ConversionPage::CARD_OUT_OF_SCOPE`) je poslední:
  sbalená a tlumená, jmenuje vynechané oblasti a akcí **Přidat do
  převodu** v těle otevře průvodce (tlumená karta nemá tlačítko
  v hlavičce).
- **Karta Doplnit účty položek** (`Ui\Page\ItemAccountsCard`, id
  `itemAccounts`) je před ní. Ukáže se, když se Položky převádějí a jejich
  odkaz na Účty smí zůstat prázdný (`PlanArea::softReferences()` — bez
  Dokladů, § 6a → Odkaz, který smí zůstat prázdný) a tabulka položek
  sloupec účtu má:

  | Stav | Karta |
  |------|-------|
  | Položky ještě nejsou převedené | tlumená, štítek „Čeká na: Položky“ |
  | zbývají účetní položky bez účtu | podtitul „Doklad s takovou položkou se nezaúčtuje správně, dokud účet nedoplníš.“, štítek „Zbývá: N“; tělo = tabulka Kód, Název, Účet ve starém systému, **Účet (výběr v řádku)** — nejvýš 50 řádků seřazených podle starého účtu, aby šly stejné případy za sebou — a odkaz **Zobrazit všechny v Položkách** (seznam Položky jako tabulka s filtrem „Účetní bez účtu“) |
  | nezbývá žádná | tón `success`, „Všechny účetní položky mají účet.“ |

  **Není to krok plánu**: Další krok ani stav převodu ji nečtou, hotový
  převod jen řekne, u kolika položek účet zbývá
  (`NextStepNotice::of(…, $itemsWithoutAccount)`), a Ostrý provoz nedrží.
  Které položky to jsou, říká pravidlo modulu položek
  (`ItemsWithoutAccount`, jeden počet pro kartu i filtr v Položkách);
  výběr volá akci `economy.accounting.setAccount`, která ukládá přes
  dokument položky ([modules/economy/items/README.md](../modules/economy/items/README.md)).
  Sloupec se starým účtem je jen tady — čte ho z položky mapy položek
  (odkaz `accounting_account` v hodnotách založení) a popisku položky mapy
  účtů; Položky o převodu nevědí. Dokud oblast Účty není hotová, tělo
  upozorní, že **účet doplněný tady nepřežije Přestavět z rozhodnutí**
  (výběr v mapě účtů ano), a odkáže na Rozhodnout účty. V těle je i počet
  pravidel účtování přeskočených kvůli chybějícímu účtu
  (`AreaDiff::skippedChildren()` oblasti Druhy položek) s odkazem na Druhy
  položek. Po výběru se stránka nepřekresluje — počet „Zbývá“ se srovná
  při dalším načtení.

#### Sdílený stav plánu

Stránka se při jednom čtení ptá na akce záznamu zdroje i každé oblasti
a každá třída akce nad plánem potřebuje stav plánu (`PlanActionBase`),
některé i definice tabulek (`ImportActionBase::targets()` — kontext akce
nese při vykreslení jen definici své tabulky). Aby je nenačítala každá
znovu, stránka je po dobu čtení sdílí: `build()` i `cardBody()` skládají
obsah uvnitř `Areas\PlanShare::during()` se stavem plánu, který právě
načetly, a s definicemi tabulek z kontextu stránky; akce si je berou přes
`PlanShare::statusOf()` / `tablesOf()`.

- Sdílí se **jen uvnitř čtení** a jen pro totéž připojení (stav plánu i pro
  týž zdroj převodu) — po skončení čtení, i výjimkou, sdílení mizí.
- Čtení uvnitř **nesmí zapisovat** do evidence převodu ani do cíle: akce
  by četly stav, který už neplatí. Provedení akce (`execute()`) běží mimo
  sdílení a stav si čte samo.
- Detail záznamu (viewer Oblasti převodu, Zdroje převodu) nesdílí — tam si
  stav plánu načte každá třída akce jednou na požadavek
  (`PlanActionBase::$statusMemo`) a definice tabulek jednou na instanci.

Bez sdílení stálo tělo karty 0,5–0,75 s a 240–270 dotazů, se sdílením
65–80 ms a 85–110 dotazů (zdroj dat s hotovým plánem, deset oblastí).

### Detail zdroje převodu (D40, D100)

Detail zdroje (`Ui\SourcesViewer`) popisuje **zdroj**: snímek, období,
mapy a úlohy. Převod neřídí — Další krok ani kroky plánu v něm nejsou.
Celý ho skládá server ze sdílených typů obsahu detailu
([frontend.md](frontend.md) → Formát detail panelu) a z akcí záznamu.

| Tab | Obsah |
|-----|-------|
| Přehled | u otevřeného zdroje hláška, že převod řídí stránka Převod dat; souhrn: snímek (čas snímku, načtení, tabulky, řádky, velikost), přílohy (stav, čas kontroly), tajemství (vymazané sloupce a tabulky, nebo „neproběhlo“; počet podezřelých sloupců), konektor (druh, „chybí konektor“), přenos (druh přenosu a vzdálený server podle párování v `main.json`, nebo „ruční načtení“), **poslední úloha** (druh a režim, stav, kdo, začátek, trvání a výsledek nebo hláška chyby), období (první rok, `convert_from` → konec snímku), mapy (počet, poslední obnova) |
| Roky | roky zdroje z `fiscalYears()`: název, od–do, počet dokladů, „Převádí se“ (ano od prvního roku dál); první převáděný rok jako štítek nad tabulkou, nepřeváděné roky tlumeně |
| Mapy | řádek na mapu: název, cílová tabulka, politika, počty (celkem, nezmapováno, navrženo s rozpadem podle druhu návrhu, schváleno, nepřevádět, chybí ve snímku), čas obnovy |
| Snímky | historie načtení |
| Úlohy | posledních 50 úloh zdroje: začátek, druh a režim, stav (u běžící s fází), kdo, trvání, výsledek nebo chyba |

- **Hlavní tlačítko** otevřeného zdroje je **Otevřít Převod dat**
  (`open_page`); akce záznamu zdroje zůstávají vedle něj.
- **Párování** se vzdáleným zdrojem (#185 D54) čte detail z `main.json`
  a ověřuje ho týmž `Transport\PairingResolver` jako `raw-source`
  a `raw-fetch`. Zdroj spárovaný příkazem `raw-source set` je v evidenci už
  před prvním snímkem, takže ho stránka ukáže s krokem 5. Párování, které
  nejde použít, souhrn označí; důvod vypíše `shpd-ds raw-source list`.
  Zapsat párování z aplikace nejde.
- Stav čte `Overview\ConversionStatus` z evidence třemi dotazy a jedním
  na poslední úlohu; počty
  položek všech map jedním agregačním dotazem
  (`MapStore::entryCounts()` → `Overview\MapCounts`), ne dotazem na mapu.
- Do surové vrstvy sahá detail jednou — pro roky zdroje (tab Roky a název
  prvního roku v souhrnu). Bez snímku nebo konektoru ukáže tab Roky
  upozornění místo tabulky; výjimka konektoru se zaloguje a tab ji ukáže
  jako upozornění — detail kvůli ní nespadne.
- U mapy oblasti s politikou `skip` je politika vypsaná jako „vypnuto“
  (`ImportsViewerBase::policyLabel()`, i v seznamu a detailu map).

### Oblasti převodu (D67)

Viewer `imports.core.areas` (`Ui\AreasViewer`) nad `imports_core_areas`,
jen pro správce. Seznam jsou oblasti plánu zdroje dat **v pořadí plánu**
(jedna stránka, hledání podle názvu oblasti a kroku): krok, způsob, stav
(„Hotovo, k převedení“ a „Data z jiného způsobu“ varovně), počty
„k rozhodnutí • k zápisu • nálezy“ — mapy i výchozích dat — a štítek
nových hodnot.

| Část detailu | Obsah |
|--------------|-------|
| hlavička | název oblasti, podtitul krok, štítek = stav oblasti |
| Přehled | stav kroku, způsob a kdo a kdy ho zvolil, cílová tabulka, volitelnost, mapa a čas její obnovy, kdy byla oblast převedená, kdo a kdy ji označil Hotovo; upozornění (zdroj dat nemá právě jeden otevřený zdroj, krok čeká na předchozí, návrh způsobu od zdroje s důvodem — u nerozhodnuté oblasti s radou, u oblasti rozhodnuté jinak jen jako informace —, nové hodnoty v hotové oblasti, uložené nálezy posledního Převést s radou u založení, které selhalo, hotová oblast k převedení — s konfliktem rada odemknout —, nálezy, které Převést nevyřeší, o položkách rozhoduje první převáděný rok, neaktuální mapa i u zamčené oblasti, konektor nemá mapu — u oblasti s výchozími daty s radou zvolit Výchozí Shipardu nebo Ručně —, oblast zdroj neplní, **data z jiného způsobu** s počtem řádků a radou Přestavět z rozhodnutí, položky mapy k rozhodnutí v oblasti plněné ručně nebo výchozími daty — před doplněním výchozích řádků s radou nejdřív Převést) |
| Plán převodu | u oblasti ve způsobu `source` s aktuální mapou: souhrn počtů skupin, počty závislých záznamů po tabulkách a prvních 20 řádků každé neprázdné skupiny (klíč ve zdroji, název, poznámka — důvod konfliktu nebo blokace, sloupec a důvod nevyřešeného odkazu, měněné sloupce, klíč v cíli, u závislého řádku tabulka a klíč); řádky beze změny jen počtem, blokace a nevyřešené odkazy v souhrnu jen když nějaké jsou. U oblasti s výchozími daty nebo parametry způsobu pod tím (ve způsobu `standard` samostatně) **Výchozí data Shipardu** — tabulka plničů: co doplňují, kolik řádků chybí a prvních 20 klíčů, nebo proč doplnit nejde — a **Parametry, které nastavuje způsob oblasti** — tabulka jako u oblasti `settings` se sloupcem „Hodnota podle způsobu“ a nálezy slovy (`ImportsViewerBase::standardBlocks()`) |
| akce | **Rozhodnout položky (N)** — jen když položky mapy čekají na rozhodnutí: `open_viewer` na `imports.core.mapEntries` s filtry mapy a „K rozhodnutí“; hlavní akcí je ve stavu `toDecide`, jinak (zamčená oblast, výchozí data před doplněním) vedlejší —, **Otevřít položky** (celá mapa) a akce záznamu **Způsob**, **Převést**, **Hotovo**, **Odemknout**, **Reset oblasti** (§ 6a) |

**Oblast `settings`** (D73) má detail po parametrech:

- Přehled místo cílové tabulky a mapy vyjmenuje **parametry** oblasti;
  akci Otevřít položky nemá.
- Záložka **Plán převodu** je tabulka `ImportsViewerBase::settingsTable()`:
  parametr — hodnota ze zdroje — hodnota ve zdroji dat — důvod konektoru —
  co Převést udělá (Nastavit / Beze změny / Konflikt — zůstává, jak je /
  Chybí / Neplatný návrh / Rozhodnout v Nastavení). Pod ní nálezy slovy —
  týmiž větami jako výsledek Převést. Ve způsobu `manual` tabulka sloupce
  návrhu a důvodu nemá.
- **Návrhy jsou vidět dřív, než se zvolí způsob**: u nerozhodnuté oblasti
  detail přečte, co by oblast dostala ze zdroje
  (`SettingsDiffReader::fromSource()`), a řekne, že jde o náhled. Stav
  plánu (seznam, stránka Převod dat, další krok) návrhy nerozhodnuté
  oblasti nepočítá; náhled oblasti na stránce je ukáže stejně.
- **Proč návrhy nejdou přečíst**, říká upozornění Přehledu větou pravidla
  (`AreaRuleTexts`: zdroj parametry nenavrhuje / nejdou přečíst — načíst
  nový snímek) a pod ním hláška čtení (který soubor). U oblasti plněné ze
  zdroje je to varování, u nerozhodnuté informace.
- Způsob `manual` s nerozhodnutým parametrem připomene, že se parametry
  nastavují v Nastavení → Nastavení zdroje dat. Zamčená oblast s konfliktem
  neradí odemknout, ale odkáže na plán převodu.
- Názvy parametrů bere viewer z katalogu doplňku (`param.<klíč>`,
  `ImportsViewerBase::parameterName()`); parametr, který katalog nezná, se
  vypíše klíčem.

**Oblast záznamů** (§ 6b) má detail po záznamech:

- Přehled přidává čas poslední kontroly a posledního převedeného záznamu
  a upozornění: konektor záznamy nedodává, mapy odkazovaných oblastí
  nejsou aktuální, záznamy zdroje nejde přečíst, nic není zkontrolováno,
  počet záznamů s nálezem, výsledky nejsou z úplného běhu Převést.
- Záložka **Plán převodu** je tabulka skupin (táž jako v náhledu na
  stránce).
- Záložka **Nálezy** seskupuje záznamy s nálezem podle stavu, skupiny
  a kódu prvního nálezu — počet a příklad zprávy
  (`RecordStore::findingSummary()`); u tisíců dokladů je vidět, že jde
  o tři příčiny, ne o tři sta řádků.
- Akce: **Zkontrolovat**, **Převést**, **Hotovo** (akce záznamu), **Nálezy
  (N)** a **Otevřít záznamy**.

Stav plánu čte viewer jednou na odpověď nad jediným otevřeným zdrojem
(`ImportsViewerBase::planStatus()`); bez něj ukáže jen uložený způsob
a zámek. Viewer nemá formulář ani akce nástrojové lišty.

### Doklady převodu (D117)

Viewer `imports.core.records` (`Ui\RecordsViewer`) nad
`imports_core_records` — výsledky převodu po záznamech, jen pro správce,
jen ke čtení (bez formuláře a akcí nástrojové lišty). Výchozí je tabulka:
číslo (popis záznamu), datum, skupina, stav a první nález.

- **Filtry:** stav, skupina, „S nálezem“ (stavy s nálezem a převedené
  záznamy s nálezem účtování) a oblast; hledání podle klíče ve zdroji
  a popisu. Tlačítko **Nálezy (N)** otevírá viewer s filtry oblasti
  a „S nálezem“.
- **Detail:** záznam zdroje (datum, klíč, zdroj, oblast), převod (časy,
  záznam ve zdroji dat), tabulka **nálezů** a **poznámek** (zpráva, kde
  v pokynu, kód) a u záznamu s nálezem věta, **kde se nález řeší**:
  nevyřešený odkaz rozhodnutím v odkazované mapě, blokace a odmítnutí
  podle nálezu, „změněno“ a „zmizelo“ ručně nebo Přestavět z rozhodnutí, chyba
  účtování v dokladu.
- **Otevřít záznam ve zdroji dat** (`open_detail`) vede u záznamu
  s `target_id` do vieweru, který oblast jmenuje v plánu
  (`preview.viewer` — doklady `docs.core.heads`).
- Surová vrstva prohlížeč nemá — o záznamu zdroje je vidět jen jeho klíč
  a popis.

### Načtení snímku z aplikace (D57–D63)

Správce načte nový snímek spárovaného zdroje **tlačítkem na stránce
Převod dat nebo v detailu zdroje**, bez konzole. Jak úloha běží a co zapisuje, je v
[raw-layer.md](raw-layer.md) kap. 13.7; tady je, co dělá aplikace.

| Akce (`recordActions`) | Co dělá |
|------------------------|---------|
| `fetchSnapshot` **Načíst nový snímek** (`Actions\FetchSnapshotAction`) | dialog s volbou *celý snímek s přílohami* / *jen přílohy aktivního snímku* (druhá jen u aktivního snímku se seznamem příloh); založí úlohu a pustí na pozadí `shpd-ds raw-fetch <kód> --job=<id>` |
| `checkConnection` **Ověřit spojení** (`Actions\CheckConnectionAction`) | synchronně jako `raw-fetch --dry-run`: úspěch vrátí, co o sobě řekl přenos, neúspěch důvod; evidenci nezakládá |

- **Kdy se nabízejí** (`Actions\FetchActionBase`): zdroj je v
  `importSources`, párování projde `PairingResolver` (bez sítě), zdroj
  není zamčený a zdroj dat má tabulku úloh. **Načíst nový snímek** navíc
  jen, když pro zdroj úloha neběží (D59). Obě jsou jen pro správce.
- **Provedení** podmínky ověří znovu. Souběh skončí chybou formuláře
  „Pro tento zdroj už úloha běží“; nepovedený spawn úlohu uzavře jako
  selhanou a vrátí chybu.
- **Hlavní tlačítko stránky Převod dat** je akce, dokud zdroj nemá aktivní
  snímek nebo poslední načtení selhalo.
- **Po novém snímku se mapy obnoví samy** (D62) — neplatí pro „jen
  přílohy“.
- **Úlohu zatím nejde zrušit** (D63) a párování nejde nastavit z aplikace
  (D54).

### Průvodce Co chci převést (#225 D1, D8)

Zadání `tasks/import-scope-wizard.md`. Akce záznamu **`scope`** na zdroji
převodu (`Actions\ScopeAction`, `admin: true`) — **živý dialog**
([modules.md](modules.md) kap. 5 → Živý dialog): při každé změně pole ho
přepočítá server, takže uživatel vidí, co se stane, dřív, než cokoli
zapíše. U zdroje bez vybraného rozsahu se jmenuje **Co chci převést**,
potom **Změnit výběr**. Nahrazuje dialog Úvodní nastavení
(`SetupAction` a `Maps\SourceSetup` zanikly).

Široký dialog „Co chceš převést?“ má vlevo tři skupiny polí:

| Skupina | Pole |
|---------|------|
| **Co převést** | zaškrtávací pole na volbu plánu (Osoby, Položky, Místa, Doklady, volby modulů) s větou `description` a vpravo počtem z poslední obnovy map („používané: 240“); pod zapnutou volbou odsazené **doplňky** (Střediska, Pokladny, Druhy dokladů). Volbu, kterou potřebuje jiná vybraná volba, ukáže zapnutou a zakázanou s důvodem („Potřebují to Doklady“) |
| **Odkud vzít podklady** | přepínač u podkladu v rozsahu, u kterého je z čeho vybírat (Účtový rozvrh, Druhy položek, Číselné řady): Výchozí Shipardu / Ze starého systému; podklad, který je dnes plněný ručně, má i Ručně. Oblast s `modeHint` v plánu má pod přepínačem větu, co volba znamená (Druhy položek, #225 D16) |
| **Období** | „Doklady převést od roku“ (jen s Doklady) a „Osoby a položky používané od roku“ (nebo Všechny = celá historie) — roky zdroje s počtem dokladů |

Vpravo **Co se stane**: oblasti po skupinách „Převede se ze starého
systému“, „Doplní Shipard“, „Vyřešíš v průběhu převodu“ (oblasti plněné
ručně a nerozhodnuté oblasti kroku Úvodní nastavení) a „Vynechá se“ —
u každé oblasti důvod, proč v rozsahu je. Pod tím hlášky: položky se
převedou bez účtu (bez Dokladů), co změna zahodí (oblasti, kterým bere
rozhodnutý způsob nebo Hotovo, převedené záznamy, které zůstanou) a proč
rozsah nastavit nejde. Oblast `settings` s jediným parametrem se v souhrnu
jmenuje parametrem, ne oblastí, a ve způsobu „ze zdroje“ má důvod „zjistí
se ze starého systému“ („Druh osnovy — zjistí se ze starého systému“,
#225 D16).

**Dialog při klikání nemění velikost** (#225 D17): je široký a živý, takže
má pevnou výšku obsahových modalů — pole vlevo a souhrn vpravo rolují
každý zvlášť a tlačítka zůstávají na místě ([frontend.md](frontend.md) →
Živý dialog akce).

- **Co dialog ukáže, počítá `Areas\Scope\ScopeWizard`** z rozepsaných
  hodnot (`area_<id>`, `underlay_<id>`, roky) → `ScopeWizardView`: volby
  a doplňky, podklady, obě období a změnu spočítanou
  `ScopeSetup::plan()`. Závislosti počítá `ScopeResolver` a plán —
  průvodce vlastní pravidlo nemá a frontend žádné.
- **Výchozí hodnoty** podle toho, odkud zdroj začíná: s vybraným rozsahem
  uložený rozsah a skutečné způsoby; bez rozsahu s rozhodnutým způsobem
  (převod rozpracovaný před #225) oblasti, které se převádějí, a dosavadní
  první rok; nový zdroj nemá vybráno nic, podklady výchozí Shipardu
  (číselné řady ze starého systému), poslední rok zdroje a doplňky podle
  návrhu zdroje (#185 D82), jinak `preselected` z plánu.
- **Popis v detailu je jen zástupný** (`deferred`): skutečný si dialog
  vyžádá při otevření, takže detail zdroje ani stránka Převod dat při
  vykreslení nečtou surovou vrstvu. Ze surové vrstvy čte průvodce **jen
  roky zdroje** (`SourceYears`) — při každém přepočtu; počty u voleb jsou
  z poslední obnovy map (`MapStore::usageCounts()`) a jen pro rok, pro
  který statistika platí.
- **Odeslat nejde** (`submitDisabled`), dokud není nic vybráno, chybějí
  roky zdroje nebo službu rozsahu něco odmítá; akce týž stav odmítne i při
  provedení.
- **Odeslání** volá `ScopeSetup::apply()` — rozsah, období, způsoby oblastí
  a obnova map v jedné transakci (§ 6a → Rozsah převodu). Vynucená volba
  se uloží jako vybraná. Změnu, která zahodí rozhodnutí, sundá Hotovo nebo
  nechá převedené záznamy, **potvrzuje okno před odesláním** (#225 D23,
  `tasks/import-dialog-confirm.md`): dialog nese `confirm`
  (`RecordActionConfirm`) s titulkem „Změna něco zahodí“, tlačítkem
  **Uložit výběr** a týmiž větami jako hláška Změna rozsahu ve sloupci Co
  se stane — jeden zdroj `ScopeAction::changeLines()`. Jméno potvrzení
  `confirm_<otisk>` nese otisk změny (`ScopeWizardView::destructiveFingerprint()`),
  takže jiná změna chce nové potvrzení. **Pravidlo drží server**:
  `execute()` bez `RecordActionInput::confirmed()` toho jména končí chybou
  dialogu a nic nezapíše — i když se plán změny mezi otevřením okna
  a odesláním změnil (dialog si pak řekne o nový popis a zeptá se znovu).
  Zaškrtávací pole `confirm_<otisk>` zaniklo — na konci dlouhého okna ho
  nebylo vidět. Výsledek je souhrn změny a obnovy map.
- **Rok rozhoduje i o fiskálních rocích** (§ 5): dokud je oblast
  fiskálních roků označená Hotovo, jiný první rok zvolit nejde
  (`AreaLocks::guardFirstYearChange()`) — průvodce to řekne jako důvod,
  proč rozsah nastavit nejde, formulář zdroje změnu odmítne také.

Akce se nabízí zdroji s konektorem a aktivním snímkem — co chybí, říká
Další krok; při běžící úloze zdroje služba rozsahu změnu odmítne. Zdroj, kterému rozsah nikdo nevybral, jde
**dokončit i bez průvodce**: s prvním rokem z dřívějška Další krok průvodce
nevyžaduje a stránka vypadá jako před #225; první odeslání průvodce mu
rozsah dá. Hlavní tlačítko stránky Převod dat sleduje další krok: Co chci
převést, dokud není vybráno, potom Obnovit mapy, pak Převzít úvodní
nastavení ze zdroje (má-li krok nerozhodnuté oblasti, které zdroj dodá —
§ 6a) a potom akce oblasti, na které převod stojí.

### Stavový řádek — „Převod dat“ (D36, D42)

Dokud ve zdroji dat probíhá převod, ukazuje stavový řádek položku
**Převod dat**. Kdo zdroj dat testuje, z ní ví, že data zdroje dat nejsou
trvalá. Že „nastavení zůstává“, text neslibuje: přežití přestavby je
vlastnost řádku, ne druhu dat (D71). Doplněk ji dodává bodem rozšíření `statusItems`
([modules.md](modules.md) kap. 5 → Pole `statusItems`, #128) — poskytovatel
`Status\ConversionStatusProvider`, jádro se kvůli ní nemění.

| Vlastnost | Hodnota |
|-----------|---------|
| `id` | `imports.core.conversion` |
| skupina, tón, pořadí | `dataSource`, `info`, `order` 30 (za stavy jádra) |
| ikona | `cloud-download` (stejná jako sekce Import dat) |
| štítek | Převod dat / Data conversion |
| text v bublině | probíhá převod z jiného systému (kód zdroje, u více zdrojů jejich počet); data zdroje dat se při převodu přestavují a ruční změny v nich se ztratí. **V režimu převodu** navíc: správce může převod přestavět z rozhodnutí, nebo začít od začátku — data zdroje dat se tím smažou (`conversion.text.rebuild`, #196 D146). **V režimu převodu před prvním snímkem** jiný text: zdroj dat je v režimu převodu a čeká na první snímek původního systému; data se při převodu přestavují (`conversion.text.waiting`) |
| akce | jen správce: **Otevřít Převod dat** — `open_page` na stránku `imports.core.conversion`, u jednoho i více zdrojů (D95) |

- **Převod probíhá**, když má zdroj dat aspoň jeden **otevřený zdroj
  převodu s aktivním snímkem** (`RawRegistry::convertingSources()`, jeden
  dotaz — poskytovatel se volá s každým pollingem). Zamčený zdroj
  (`raw-lock`, po rozhodném dni) převod ukončil. Otevřený zdroj bez snímku
  — po `raw-drop` nebo po nepovedeném prvním načtení — položku nedrží:
  evidence zůstává a zdroj odemknout ani zavřít nejde, takže by položka
  svítila natrvalo.
- **Režim převodu před prvním snímkem** (upřesnění D42, 2026-12-18,
  `tasks/hosting-conversion-connect.md`): zdroj dat v režimu převodu
  (`DataSourceConfig::isConversion()`) má položku i bez zdroje s aktivním
  snímkem — zdroj dat založený pro převod (hosting, `ds-create
  --conversion`) má uživatele dřív než první snímek a ti mají vědět, že
  data nejsou trvalá. Stejné `id`, ikona, tón i akce správce, text
  `conversion.text.waiting`. Výjimka: **skončený převod** — zdroj dat má
  zdroje převodu a všechny jsou zamčené (`RawRegistry::conversionEnded()`,
  druhý dotaz jen v této větvi) — položku nemá jako dosud; „čeká na první
  snímek“ by tam nebyla pravda. Otevřený zdroj po `raw-drop` tu položku
  drží, dokud režim převodu trvá — končí ji přechod do ostrého provozu
  (`ds-mode live`). Mimo režim převodu se nic nemění.
- Položku vidí **každý přihlášený** — testují i uživatelé, kteří nejsou
  správci. Akci dostane jen správce, sekce Import dat je jen jeho.
- Je to **stav**, ne věc k vyřízení: počty položek map k rozhodnutí do ní
  nepatří, ukazuje je stránka Převod dat. Při více zdrojích je položka jedna.
- Název zdroje z manifestu v textu není, jen kód `<druh>-<id>`.
- Texty jsou v katalogu `imports.core.statusTexts`
  (`config/statusTexts.jsonc`, úplnost hlídá `StatusTextsCatalogTest`).
- Průběh přestavby (`progress`) přijde s přestavbou (D29, D37).

### Stavový řádek — běžící úloha (D60)

Po dobu běhu úlohy převodu ukazuje stavový řádek druhou položku —
poskytovatel `Status\ImportJobsStatusProvider`.

| Vlastnost | Hodnota |
|-----------|---------|
| `id` | `imports.core.jobs` |
| skupina, tón, pořadí | `jobs`, `info`, `order` 10 |
| štítek, ikona | podle druhu úlohy: Načítání snímku / Načítání příloh (`cloud-download`), Začíná se znovu (`refresh`); u více úloh „Úlohy převodu (N)“ |
| text v bublině | kód zdroje, fáze (číselník `imports.core.jobPhases`), kdo a kdy úlohu spustil; při stahování „Staženo X z Y“ |
| `progress` | `{done, total}` v bajtech — jen ve fázi `package` nebo `attachments` a jen se známým celkem |
| akce | `open_viewer` na detail zdroje, u více úloh na seznam zdrojů |

- Položku vidí **jen správce** a jen u úlohy, která opravdu běží
  (`JobLog::runningAll()` — přerušená se nepočítá). Výsledek ani chyba do
  stavového řádku nepatří, ty ukazuje detail zdroje a Další krok stránky
  Převod dat (D61). Stránka se po dobu úlohy obnovuje sama.
- Po úspěšné akci záznamu si frontend stavový řádek **obnoví hned**
  ([frontend.md](frontend.md) → Stavový řádek), takže položka přijde
  s oznámením akce. Dál se obnovuje jako ostatní položky.

### Převodní můstek účtů (D43)

Účetní schvaluje mapu účtů nad **převodním můstkem**: obraty starých účtů
ve zvoleném období seskupené podle **nového** účtu, na který je mapa
posílá. Je to report doplňku `imports.core.accountBridge` — dostal tím
panel s parametry, export do XLSX a CSV i čtení přes MCP bez vlastní
obrazovky. Nic nezapisuje (D23); do „Dalšího kroku“ stránky Převod dat
nepatří, je to nástroj nad mapou.

| Vlastnost | Hodnota |
|-----------|---------|
| deklarace | `config/reports.jsonc`, sekce `imports` (skupina Reporty v sekci Import dat), **`adminOnly`** ([reports.md](reports.md) §4) |
| období | fiskální období **nového** zdroje dat; granularity rok, čtvrtletí, měsíc |
| parametr `show` | `all` (výchozí) / `issues` — jen co není schválený převod na existující cíl |
| sloupce | `turnover` (peníze, MD / D / zůstatek), `state` (stav položky mapy), `proposedBy` (druh návrhu) |
| zdroj dat | surová vrstva a mapy, ne deník — výjimka „report nad vlastní evidencí“ ([reports.md](reports.md) §6) |

**Období.** Builder vezme první a poslední den zvoleného období a obraty
zdroje filtruje podle data. Bez fiskálních roků v novém zdroji dat období
zvolit nejde — fiskální roky jsou první mapa ke schválení.

**Výpočet** (`Reports\AccountBridgeBuilder`) — pro každý **otevřený** zdroj
převodu:

1. obraty účtů v období dodá konektor (`AccountTurnoverSource`, § 2) —
   jeden agregační dotaz,
2. položky mapy účtů (`accountsMapId()`) se načtou jedním dotazem
   (`MapStore::entriesOf()`), názvy cílů jedním dotazem
   (`TargetTables::names()`),
3. řádky a kontroly složí čistý `Bridge\BridgeComposer`.

Kam obrat patří, říká položka mapy:

| Položka | Skupina |
|---------|---------|
| akce `map` | nový účet z `target_ref` |
| akce `create` | přirozený klíč z `create_values` — účet se pod ním založí; název nese „(založí se)“ |
| akce `skip` | „Nepřevádí se“ |
| bez položky, stav `unmapped`, akce bez cíle | „Nezmapováno“ |

**Řádky.** Mezisoučet nového účtu (`subtotal`, úroveň 1: `account` = číslo
nového účtu, název z cílové tabulky) a pod ním staré účty (`detail`, úroveň
2: `account` = klíč ve zdroji, název z popisu ve zdroji bez opakovaného
čísla). Nové účty jdou podle čísla, za nimi skupiny „Nepřevádí se“
a „Nezmapováno“ a řádek celkem. Identitu řádků nese `key`
(`entry:<kód zdroje>:<klíč>`, `group:<kód zdroje>:…`), takže dva běhy jdou
porovnat `report-diff`. Řádek starého účtu vede na svou položku mapy
(`link` → `open_viewer` na `imports.core.mapEntries`).

Při **více otevřených zdrojích** začíná každý nadpisovým řádkem (kód
a název zdroje, bez hodnot), má vlastní řádek celkem a jeho zprávy nesou
kód zdroje.

**Zobrazení `issues`** skryje účty se schváleným převodem na existující
cíl; skupiny „Nepřevádí se“ a „Nezmapováno“ zůstávají celé a řádek celkem
sčítá, co je vidět. Kontroly se počítají vždy z úplných obratů.

**Kontroly a zprávy** (D8 — nic se neopravuje potichu):

| Kód | Závažnost | Kdy |
|-----|-----------|-----|
| `imports.bridge.unmapped` | varování | skupina „Nezmapováno“ má obrat — počet účtů a částky |
| `imports.bridge.skippedWithTurnover` | varování | účet s obratem v období je „nepřevádět“ — nejspíš chyba mapy |
| `imports.bridge.targetMissing` | varování | převod na cíl, který ve zdroji dat není |
| `imports.bridge.unbalanced` | varování | součet MD a D zdroje se v období liší — vada zdrojových dat, kterou bude chtít vidět protokol převodu |
| `imports.bridge.mapMissing` | info | mapa účtů ještě nebyla obnovena — všechny obraty jsou nezmapované |
| `imports.bridge.noSnapshot`, `noConnector`, `notSupported` | info | zdroj nemá aktivní snímek, konektor, nebo konektor nemá rozhraní obratů — zdroj se přeskočí |
| `imports.bridge.noSources` | info | žádný zdroj převodu není otevřený |
| `imports.bridge.sourceFailed` | chyba | čtení obratů jednoho zdroje spadlo — report běží dál, čísla nejsou úplná; výjimka je v logu |
| `imports.bridge.noDataSourceConfig` | chyba | runner nepředal konfiguraci zdroje dat |

Zamčený zdroj převod ukončil a do můstku nepatří. Texty jsou v katalogu
`imports.core.texts` (klíče `bridge.*`), názvy stavů a druhů návrhu
z cfgItemů `imports.core.entryStates` a `entryProposers`.

**Výkon.** Změřeno 2026-11-30 na vývojovém serveru nad syntetickým zdrojem
s konektorem `testSystem` (1 500 účtů, 900 000 řádků deníku, z toho
300 000 ve zvoleném roce): rok 0,7 s, čtvrtletí 0,4 s, měsíc 0,2 s. Na
skutečném zdroji rozhoduje dotaz konektoru v `accountTurnovers()`.

## 8. Režim převodu, Přestavět z rozhodnutí a Začít od začátku

### Režim převodu (D65)

Cílový zdroj dat převodu má být čistý výstup převodu. Proto běží
v **režimu převodu** — jeden ze tří režimů zdroje dat, `"operatingMode":
"conversion"` v `config/main.json` (#56 D11, [ds-mode.md](ds-mode.md);
`shpd-server ds-create --conversion`, `shpd-ds ds-mode conversion`,
[cli.md](cli.md)). Zdroj dat založený dřív nese starý klíč `conversion:
true` — platí dál a `ds-upgrade` ho přepíše na nový. V režimu převodu:

- `ds-upgrade` zakládá jen schéma a systémové věci (AI, pravidla pošty,
  druhy míst, provisionery modulů). Referenční data — jednotky, druhy
  položek, rozvrh **včetně systémových účtů**, saldokonta, fiskální roky,
  období DPH, číselné řady — nezakládá; založí je oblasti převodu (etapa 3,
  D67, D69) — ze zdroje, nebo plniči výchozích dat (způsob „výchozí
  Shipardu“ a systémové účty, § 6a, D84). Nevznikají ani výjimky importu 1:1, které pod
  `skipProvisioning` běží vždy.
- Nastavení zdroje dat provisionery nespouští; parametry vrstvy C se jen
  uloží.
- Zdroj dat jde resetovat i na produkčním serveru. Úlohy Přestavět
  z rozhodnutí a Začít od začátku režim po získání zámku zdroje dat
  ověřují znovu (#56 D11, U8): zdroj dat, který mezitím režim převodu
  opustil, se nesmaže a rozhodnutí převodu se nezahodí — úloha skončí
  chybou „no longer in the conversion mode“.
- **Zdroj dat v režimu převodu neposílá nic ven** (#191 D32–D34,
  `tasks/conversion-outbound-safety.md`): odchozí pošta se zachytává
  (`drop`), dokud zdroj dat nedostane vlastní sekci `mail.safety`
  (`shpd-ds ds-mail-safety set redirect | allowlist …` — třeba kvůli
  pozvánkám uživatelům převodu; [mail/outbound.md](mail/outbound.md)
  § Pojistka zdroje dat), a evidence tržeb neodešle žádnou zprávu — tržba
  převedeného dokladu skončí jako Zahozeno
  (`modules/economy/salesRegistration/docs/sales-registration.md` kap. 5).
  Převedené doklady, pozvánky ani tisky tak z rozpracovaného převodu
  neodejdou zákazníkům ani správci daně. Obojí platí i na produkčním
  serveru, kde je pojistka serveru vypnutá, a končí s režimem převodu —
  přechodem do ostrého provozu, který fronty z doby převodu nejdřív uzavře
  (níže).

Režim říká jádro (`DataSourceConfig::isConversion()`, `provisioningMode()`),
doplněk ho jen čte. `skipProvisioning` zůstává pro import 1:1 runnerem
starého Shipardu. Do zkušebního režimu se z převodu nejde — cíl převodu
nemá výchozí data Shipardu.

**Konec režimu převodu = přechod do ostrého provozu** (#56 D13,
[ds-mode.md](ds-mode.md) § 5): `shpd-ds ds-mode live`. Data vždy zůstávají
(`--empty` je chyba — na to je Začít od začátku). Příkaz nejdřív ukáže
plán (`--dry-run` u něj skončí) a pak pod zámkem zdroje dat:

- zavře zdroj dat údržbou a **uzavře fronty z doby převodu, dokud ještě
  platí jeho pojistka** — pošta se zahodí (nebo přesměruje vlastní sekcí
  `mail.safety`), tržby skončí Zahozeno. Z převodu tak ani po jeho konci
  nic neodejde; zbude-li cokoli nevyřízené, režim se nezmění,
- zapíše ostrý režim a pustí `ds-upgrade`, který doplní výchozí data
  (níže),
- zapne periodické úlohy a údržbu vypne.

Doplněk se do přechodu hlásí bodem rozšíření `goLiveHandlers`
(`GoLive\ConversionGoLiveHandler`): **běžící úloha převodu přechod
blokuje** (stejné „běží“ jako ve stavovém řádku — přerušená úloha ne)
a z režimu převodu přidá varování, že končí Přestavět z rozhodnutí
a Začít od začátku. **Převést funguje dál** i v ostrém provozu — rozhodnutí,
mapy a snímky zůstávají a akce nic neresetuje. Dřívější `ds-conversion off`
už nic nemění a končí chybou. Akce **Dokončit převod** v aplikaci přijde
nad stejnou službou (`Core\DataSource\GoLive`); do té doby převod končí
z konzole.

**Co doplní `ds-upgrade` po skončení režimu.** Provisionery referenčních
dat pak běží jako ve standardním zdroji dat a každý doplní jen to, co podle
svého pravidla chybí. U druhů položek je pravidlo **podle typu** (D108):
systémový druh vznikne jen typu položky, který žádný druh mimo koš nemá —
zdroj dat s druhy převedenými „ze zdroje“ nedostane „Službu“ podruhé
(§ 6a → Krok Položky). U číselných řad je pravidlo **podle typu dokladu**
(D110): výchozí řadu dostane jen nevázaný typ, který žádnou řadu mimo
Smazáno nemá — vedle řad převedených ze zdroje se doplní jen typy bez
řady (např. zálohová faktura přijatá) a nic se nezdvojí (§ 6a → Krok
Příprava dokladů).

**Otevřený bod — řada majetku.** `AssetPostingSeriesProvisioner` po
skončení režimu převodu založí řadu „Majetek“ (kód v čísle `MA`)
a nastaví ji v `economy.assets.accountingSeries`, pokud nastavení řadu
nemá — i když ze zdroje přišla řada majetku s jiným kódem v čísle.
Nastavení řady majetku patří k převodu majetku; do té doby je potřeba
řadu po skončení režimu zkontrolovat ručně.

### Co přežije přestavbu (D71)

Přežití přestavby je **vlastnost řádku**: řádek s původem patří převodníku,
řádek bez původu lidem. Původ záznamu (`source_kind`, `source_ref`, D70)
zapisuje Převést (§ 6a), které podle něj cíl i opakovaně srovnává (Převést
znovu, D72). Výchozí data doplněná plniči původ nemají — po přestavbě je
fáze `convert` doplní znovu. Reset oblasti (§ 6a, D88) vrací rozhodnutí
o způsobu, data nemění.
Dřívější rozdělení „nastavení × převedená data“ a `--keep` tabulek
nastavení (D29) neplatí.

### Přestavět z rozhodnutí (D72, #196 D146)

Akce **Přestavět z rozhodnutí** na zdroji převodu (`Actions\RebuildAction`,
id `rebuild`, jen správce; do #196 „Začít znovu“ — název sliboval návrat
na začátek, ale rozhodnutí převodu nechával) smaže data zdroje dat a cíl
z rozhodnutí postaví znovu. Spouští úlohu na pozadí druhu `rebuild` —
odpojený `shpd-ds import-rebuild <kód> --job=<id>` ([raw-layer.md](raw-layer.md)
kap. 13.7):

| Fáze | Co dělá |
|------|---------|
| `reset` | `Core\DataSource\DataSourceReset` — stejná pravidla jako `ds-reset`. Zůstane, co moduly drží v `keepOnReset`: uživatelé, nastavení, AI a evidence převodu (zdroje, snímky, mapy s položkami a rozhodnutími, oblasti se způsobem a zámkem, úlohy). Surové databáze a `raw/` nejsou tabulkami zdroje dat. Mapy všech zdrojů se označí jako neaktuální |
| `upgrade` | `ds-upgrade` ve stejném procesu — v režimu převodu jen schéma |
| `maps` | obnova map zdroje jako po novém snímku (D62); bez aktivního snímku nebo konektoru se přeskočí s poznámkou |
| `convert` | Převést vše (`AreaConverter::convertAll()`, § 6a) — z rozhodnutí oblastí znovu založí, co převod spravuje, a doplní výchozí data a parametry způsobu (D84), krok za krokem a i v oblastech označených Hotovo. Bez obnovených map se přeskočí s větou v souhrnu; z konzole ji vynechá `--no-convert` |
| `records` | převod záznamů (§ 6b) oblastí záznamů ve způsobu „ze zdroje“ — v témže procesu, s průběhem počtem záznamů; oblast, jejíž krok zůstal zavřený nálezem dřívější oblasti, běh odmítne a souhrn to řekne. Doklady vzniknou znovu z pokynů zdroje a z rozhodnutí map; výsledky po záznamech reset smazal (tabulka není v `keepOnReset`) a staví se s nimi. Nález záznamu ani výjimka úlohu neshodí — varování v souhrnu s radou `import-convert --area=<id>`. S `--no-convert` se vynechá také |

- **Nabízí se** jen v režimu převodu, u otevřeného (nezamčeného) zdroje,
  pro který neběží úloha, a kde zdroj dat má evidenci úloh. Třída dat
  (`realCopy`) ani režim serveru nerozhodují — mazat z aplikace dovoluje
  jen režim převodu, a proto to jde i na produkci.
- **Dialog** (varianta `danger`) začíná tím, co zůstane (D150): rozhodnutí
  v mapách a oblasti označené Hotovo s počty z plánu zahození
  (`Areas\ConversionDiscard::plan()`, níže — bez plánu totéž bez čísel),
  způsoby oblastí a první převáděný rok, a že se z nich cíl postaví znovu
  — i v oblastech označených Hotovo. Pak kolik tabulek a přibližně řádků
  se smaže (z `DataSourceReset::plan()` a `estimateRows()`) a že zůstanou
  uživatelé, nastavení zdroje dat, AI a snímky; odkaz „Chceš zahodit
  i rozhodnutí? Použij Začít od začátku.“; že akce běží na pozadí.
  Vyžaduje zaškrtnutí „Rozumím, že se data zdroje dat smažou“ — ověřuje
  ho provedení akce (dialog akcí povinný checkbox neumí).
- **Úloha drží zámek zdroje převodu** od převzetí po zápis výsledku, takže
  souběžně nejde načíst snímek. Fáze `reset` a `upgrade` běží navíc pod
  zámkem upgradu zdroje dat: cron rozpracovaný zdroj dat přeskočí a nepotká
  se s ním změna modulů. Údržbový režim zdroje dat úloha nezapíná — zdroj
  dat je během ní krátce nepoužitelný.
- **Výsledek** je v detailu zdroje (Poslední úloha, tab Úlohy): `done` se
  souhrnem (počet smazaných tabulek, výsledek obnovy map a převod po
  oblastech: založeno, aktualizováno, archivováno, obnoveno, nálezy).
  Selhání ve fázi `reset` nebo `upgrade` nechá zdroj dat neúplný — úloha
  končí `failed` a „Další krok“ říká spustit akci znovu. Nepovedená obnova
  map úlohu neshodí; mapy zůstanou neaktuální, oblasti se nepřevedou
  a „Další krok“ nabídne Obnovit mapy.
- **Nález převodu úlohu neshodí** (U4): oblast s nálezem (konflikt, chyba
  validace, vrácená oblast) nebo výjimka fáze `convert` končí `done`
  s varováním v souhrnu. Kroky za oblastí s nálezem zůstanou zamčené
  a „Další krok“ ukáže, kde to vázne.
- Evidence úloh je po zdrojích (D59), proto úloha patří zdroji převodu, ze
  kterého ji správce spustil — reset se ale týká celého zdroje dat.

Po resetu jsou cílové tabulky prázdné, rozhodnutí map a způsoby i zámky
oblastí zůstaly. Záznamy oblastí ve způsobu `source` založí znovu fáze
`convert` (se stejnými klíči a novými id — reference `@klíč` v mapách na
ně ukazují dál), i v zamčených oblastech: odemykat není třeba. Jedna
přestavba tak smaže cíl a postaví ho z rozhodnutí. Bez fáze `convert`
(`--no-convert`, přeskočená obnova map) zůstanou zamčené oblasti
`lockedToConvert`, navazující kroky zamčené a „Další krok“ radí Převést
vše.
Oblasti ve způsobu `standard` a plniče `ensure` doplní výchozí data stejně
— po resetu chybí všechna. **Oblast ve stavu `mismatch` se přestavbou
srovná**: řádky převedené ve starém způsobu reset smazal, fáze `convert`
oblast postaví v novém (výchozí osnova místo převedeného rozvrhu); položky
mapy pak čekají na rozhodnutí proti novým záznamům.
Záznamy, které převod nezaložil (ručně plněné oblasti, cíle akce `map` na
řádky lidí), zpátky nevzniknou a seznam položek je ukáže červeně.
**Parametry zdroje dat reset přežijí** (nastavení je v `keepOnReset`),
takže oblast `settings` zůstává po přestavbě vyrovnaná a fáze `convert`
u ní nic nezapisuje (souhrn „<oblast>: set 0, unchanged N“).

**Společný základ obou nevratných akcí.** Kontroly (režim převodu,
evidence úloh, otevřený zdroj, žádná běžící úloha), potvrzení z konzole,
úloha v evidenci (`Jobs\JobRun`) a fáze `reset` + `upgrade` pod zámkem
upgradu jsou v abstraktním `Command\ConversionResetCommand` (háčky
`prepare()` před výpisem plánu a `beforeReset()` už pod zámkem, běh
`runJob()`); `ImportRebuildCommand` přidává `--no-convert` a fáze `maps`
→ `convert` → `records`, `ImportStartOverCommand` fázi `discard`. Akce
sdílejí `Actions\ConversionResetActionBase` (kdy se nabízí, plán zahození
pro dialog, založení úlohy a spuštění odpojeného procesu; nepovedené
spuštění úlohu uzavře jako selhanou). Úlohy starého druhu `restart`
v evidenci přejmenuje `Jobs\JobsProvisioner` při `ds-upgrade`
(`JobLog::renameKind()`, idempotentně).

### Začít od začátku (#196 D146–D150)

Akce **Začít od začátku** na zdroji převodu (`Actions\StartOverAction`,
id `startOver`, jen správce) vrátí zdroj převodu do stavu **hned po
načtení snímku** — pro toho, kdo chce rozhodovat znovu. Spouští úlohu na
pozadí druhu `startOver` — odpojený `shpd-ds import-start-over <kód>
--job=<id>` ([raw-layer.md](raw-layer.md) kap. 13.7):

| Fáze | Co dělá |
|------|---------|
| `discard` | zahození rozhodnutí převodu — `Areas\ConversionDiscard::execute()` v jedné transakci (níže). Běží už pod zámkem upgradu; když selže, nic se nesmazalo a úloha končí `failed` s „Nothing was deleted — the decisions and the data stay.“ |
| `reset` | `Core\DataSource\DataSourceReset` — stejná pravidla jako u přestavby; z evidence převodu zůstanou zdroje, snímky, úlohy a prázdné řádky oblastí |
| `upgrade` | `ds-upgrade` ve stejném procesu — v režimu převodu jen schéma |

Pořadí `discard` → `reset` → `upgrade` je záměr: zahození je transakce nad
evidencí převodu a Nastavením — selže-li reset nebo upgrade po něm,
opakované Začít od začátku doběhne bez ztráty (rozhodnutí už jsou pryč,
nic dalšího se nezahazuje). Obnovu map, převod oblastí ani záznamy úloha
nemá: po ní není zvolený první rok, takže „Další krok“ vede na **Úvodní
nastavení**, které mapy založí znovu — bez dřívějších rozhodnutí
(`NextStep::Setup`).

| Zahodí se (D147) | Zůstane (D148) |
|------------------|----------------|
| mapy zdroje s položkami a návrhy — i návrhy AI (jejich vytvoření stálo peníze, dialog to říká zvlášť) | snímky a přílohy (nic se znovu nestahuje), mapy jiných, zamčených zdrojů |
| způsoby oblastí, návrhy způsobu od zdroje, označení Hotovo, čas převodu a uložené nálezy — řádky oblastí zůstanou, jen se vrátí na nerozhodnuto | párování zdroje (`importSources` v `main.json`), evidence zdrojů a historie úloh |
| první převáděný rok (`first_fiscal_year`, `convert_from`), rozsah převodu a používané období (`scope`, `usage_from` — #225; Přestavět z rozhodnutí je nechává) | uživatelé, AI, ostatní nastavení zdroje dat |
| parametry Nastavení z plánu převodu — klíče oblastí `settings` i `modeParameters` oblastí, jen ty s hodnotou | režim převodu, data zdroje dat mimo reset (`keepOnReset`) |
| data zdroje dat (reset, jako u přestavby) | |

**Jediné místo, které ví, co jsou rozhodnutí převodu, a které je maže,**
je `Areas\ConversionDiscard` (D149): `plan(sourceId)` jen čte a vrací
`DiscardPlan` (počty map, položek, schválených rozhodnutí a návrhů AI,
rozhodnutých a hotových oblastí, první rok, klíče Nastavení s hodnotou —
z něj bere počty dialog Začít od začátku, výpis příkazu i poznámka „co
zůstane“ dialogu přestavby), `execute(sourceId, plan)` v jedné transakci
smaže mapy zdroje s položkami (`MapStore::deleteMapsOf()`), vrátí všechny
řádky oblastí na nerozhodnuto (`AreaStore::resetAll()` — bez filtru, zdroj
dat má nejvýš jeden otevřený zdroj, D75), zruší první rok
(`RawRegistry::clearFirstYear()`) i rozsah a používané období
(`RawRegistry::clearScope()`) a smaže klíče Nastavení z plánu; zamčený
zdroj odmítne. Vrací `DiscardResult` s počty změřenými uvnitř transakce
(ne z dialogu) a souhrnem „Discarded: N map(s) with M entries (K AI
proposals), A area(s) reset, first year cleared, S setting(s) cleared.“,
který je spolu s počtem smazaných tabulek výsledkem úlohy. Data zdroje dat
třída nemaže — to je věc úlohy.

- **Nabízí se** stejně jako přestavba (základ `ConversionResetActionBase`):
  jen v režimu převodu, u otevřeného zdroje bez běžící úlohy, se evidencí
  úloh. Na stránce Převod dat je jen akcí zdroje v nabídce — žádná rada pro
  oblast na ni nevede (`PageActions::START_OVER`, ne `AreaAdvice`); hlavním
  tlačítkem je jen po nedokončeném běhu (`NextStep::StartOverFailed`).
- **Dialog** (varianta `danger`): co se zahodí s počty z plánu zahození
  („schválených položek map: N, návrhů AI: N, způsobů oblastí: N, označení
  Hotovo: N, první převáděný rok a parametrů Nastavení z oblastí nastavení:
  N“; bez plánu totéž bez čísel), věta o návrzích AI jen když nějaké jsou,
  co se smaže (tabulky a odhad řádků — bez věty o rozhodnutích, ta se
  zahazují), co zůstane, že převod pak začne Úvodním nastavením a akce běží
  na pozadí; zaškrtnutí „Rozumím, že se data zdroje dat i rozhodnutí
  převodu smažou“ ověřuje provedení.
- **Úloha drží zámek zdroje převodu** od převzetí po zápis výsledku; všechny
  tři fáze běží pod zámkem upgradu zdroje dat.
- **Výsledek** je v detailu zdroje (Poslední úloha, tab Úlohy); stavový
  řádek ukazuje „Začínám převod od začátku“ s fází (`jobs.label.startOver`,
  fáze `discard` = „Zahození rozhodnutí“ v `imports.core.jobPhases`).
  Selhání ve fázi `reset` nebo `upgrade` nechá zdroj dat neúplný — úloha
  končí `failed` a „Další krok“ říká spustit Začít od začátku ještě jednou.
- Z konzole se příkaz ptá („Discard the decisions of the conversion, drop
  N table(s) and start from the beginning? [y/N]“, `--yes` přeskočí),
  s `--job` převezme úlohu akce; mimo režim převodu končí exit 1 a úlohu
  nezaloží ani nepřevezme ([cli.md](cli.md)).

## 9. Testy

- `tests/Unit/Module/Imports/Core/` — registr konektorů z dalšího kořene
  modulů, pravidla definic map (i oblast mapy), pravidla plánu převodu
  nad syntetickými plány i nad cfgItemem (`Areas/ConversionPlanTest`),
  pravidla způsobů, stavy oblastí a kroků — i zamčené oblasti ve všech
  kombinacích (`Areas/AreaStateTest`) — a všechny skupiny plánu převodu
  včetně závislých řádků, blokace a nevyřešených odkazů
  (`Areas/AreaDiffTest` a další; záznam držený v archivu — D142 —
  v `AreaDiffTest`, `Connector/SourceValueTest`, `SourceArchiveRulesTest`
  a `ValueReferencesTest`, vlastnost `requiredReferences` v
  `Areas/ConversionPlanTest` a `Records/RecordReferencesTest`; závislá
  tabulka s moduly — D157 — v `Areas/ConversionPlanTest` a
  `Connector/PlanScopeTest`, odkaz do volitelné nepřevedené oblasti jako
  prázdná hodnota — D159 — v `ValueReferencesTest`) — i oblast se stromem (D123: čekající
  odkaz, přenos nálezu podstromem, cyklus, obnova pod zakládanou
  nadřazenou) a pořadí zápisu stromu (`Areas/TreeOrderTest`),
  kontrakt závislých záznamů (`Connector/SourceValueTest`,
  `SourceChildrenRulesTest`), tvar odkazu a pravidla odkazů proti plánu
  a tabulkám (`Connector/ValueReferenceTest`, `SourceReferenceRulesTest`),
  kolize klíčů mezi mapami
  (`Maps/MapKeyCollisionsTest` — stejná a různá tabulka, přesné porovnání,
  obnova jedné mapy, text výjimky), rozhodnutí z prvního roku
  (`Maps/FirstYearDecisionsTest`), pravidla Převést se zamčenou oblastí
  (`Areas/AreaConvertRulesTest`), pravidla Hotovo, Odemknout a rozsah
  Resetu oblasti (`Areas/AreaLockRulesTest`), plniče výchozích dat a jejich plán
  (`Areas/Standard/`; shodu `plan()` × `provision()` provisionerů hlídají
  testy v `tests/Unit/Module/Economy/Accounting` a `Accbal`), pravidla návrhů, pořadí
  dalšího kroku včetně oblasti plánu, jedné a více hotových oblastí
  k převedení a počty položek
  (`Overview/NextStepTest`), rada pro oblast v každém stavu
  (`Overview/AreaAdviceTest`), karty kroků, položky oblastí a výběr akcí
  stránky Převod dat nad stavem plánu bez databáze (`Ui/Page/StepCardsTest`,
  `PageActionsTest`, fixtura `PageFixture`), úvodní věta náhledu a shoda
  registru druhů s třídami (`Ui/Preview/PreviewSentenceTest`), strom účtů
  z pole řádků (`Ui/Preview/AccountTreeTest` — rodiče podle `g1`–`g3`,
  chybějící rodič, staré účty „+N“), pravidla deklarace `preview`
  (`Areas/ConversionPlanTest`), položka
  stavového řádku (`Status/ConversionStatusProviderTest` — bez tabulek,
  jeden a více zdrojů, akce `open_page` jen správci, režim převodu před
  prvním snímkem a skončený převod), plán oblasti `settings` ve všech
  situacích obou způsobů (`Areas/SettingsDiffTest`) a pravidla návrhů
  konektoru (`Connector/SettingsSourceRulesTest`), pravidla návrhů způsobu
  oblasti (`Connector/AreaModeSourceRulesTest`), sdílený zápis parametrů
  (`tests/Unit/Core/Settings/LayerCParameterWriterTest`), složení převodního můstku
  (`Bridge/BridgeComposerTest` — všechny akce a stavy, skupiny, kontroly,
  zobrazení `issues`), deklarace doplňku a shoda katalogů textů
  s fallbacky v PHP. K D125–D127: složení plánu z kroků modulů a porušení
  se jménem modulu (`Areas/ConversionPlanTest`), registr formátů záznamů
  (`Areas/Records/RecordFormatsTest`), pravidla vstupů založení a jejich
  hodnot (`Connector/CreateInputRulesTest`, `Maps/CreateInputsTest`),
  chybějící vstup v plánu převodu a v pravidle „k rozhodnutí“ jako
  predikát i podmínka SQL (`Areas/AreaDiffTest`, `AreaStateTest`); obálku
  polí `importPlanSteps` a `importRecordFormats` a jejich kompilaci hlídají
  `tests/Unit/Core/Module/ModuleDefinitionTest` a
  `tests/Unit/Core/Config/ConfigCompilerTest`.
- `tests/Integration/Imports/MapRefreshTest` (i D93: společný klíč map
  vlastní firmy a osob odmítne celou obnovu i obnovu jedné mapy a mapy
  nechá beze změny — konektor `WithOwnerAmongPersons`; D104: odkaz mimo
  `references` oblasti odmítne obnovu mapy — konektor `WithBadReferences`),
  `ValueReferencesTest` (vyhodnocení odkazů: každý stav položky odkazované
  mapy, reference přirozeným klíčem, závislé řádky a počet dotazů
  nezávislý na počtu položek), `MapReferencesTest` (bankovní účet s účtem
  z mapy účtů: založení s id účtu a druhý běh bez zápisu, změna cíle
  „zmapovat“ jako aktualizace, nepřeváděný účet jako nález vyřešený
  rozhodnutím v mapě účtů, odkaz v detailu položky, sloupec, který tabulka
  nemá — hodnoty i odkaz dává konektor testu: účet Y s měnou, IBAN
  a účtem 221, účet Z s účtem 799, který se nepřevádí; odkaz do volitelné
  oblasti, která se nepřevádí, jako prázdná hodnota s textem v detailu
  položky — D159; přestavba
  postaví bankovní účet i s id nově založeného účtu v `RebuildJobTest`),
  `MapDecisionsTest`
  (schválení „založit“ nic nezakládá, odmítnutý dlouhý klíč, štítek
  Převzato převodem v detailu a kolize klíčů jako chyba akce Obnovit mapy), `AreaModesTest` (způsob ↔ politika mapy
  a návrhy), `PlanStatusTest` (stavy oblastí a kroků nad skutečnými mapami), `AreaConverterTest` (celý průchod, Převést znovu po novém
  snímku — aktualizace, archivace a obnova se stejným id — konflikt,
  vrácení oblasti při chybě validace, `--dry-run`, celý zamčený plán
  s prázdným cílem postavený jedním Převést vše a oblast s chybou, která
  nechá navazující krok zamčený), `AreaChildrenTest` (roky s měsíci
  a původem, druhý snímek — změněný a přidaný měsíc se stejnými id,
  zmizelý jako nález —, blokovaný rok, vrácení oblasti při chybě měsíce,
  zamčené roky bez měsíců doplněné Převést vše; D157: závislá tabulka
  s modulem, který zdroj dat nemá — plán a náhled ji vynechají, obnova
  map její řádky zahodí bez chyby), `FirstYearDecisionsTest`
  (úvodní nastavení odvodí rozhodnutí, změna roku je přepočítá a přepíše
  rozhodnutí člověka, zamčená oblast rozhodnutí drží a jiný rok odmítne
  akce i formulář, položky roků jen ke čtení), `RebuildJobTest` (Přestavět z rozhodnutí s falešným
  resetem: fáze až po `convert`, počty po oblastech v souhrnu,
  `--no-convert`, nález převodu jako varování), `ConversionDiscardTest`
  (plán a provedení zahození rozhodnutí: mapy zdroje pryč, mapa zamčeného
  zdroje a klíč Nastavení mimo plán zůstávají, oblasti nerozhodnuté, rok
  zrušený, chyba uprostřed vrátí vše, zamčený zdroj odmítne),
  `StartOverJobTest` (Začít od začátku s falešným resetem: fáze `discard`
  → `reset` → `upgrade` pod zámkem zdroje, zdroj po běhu bez map, způsobů,
  roku a parametrů plánu se snímkem a historií úloh, Další krok Úvodní
  nastavení a obnova map bez dřívějších rozhodnutí; selhání zahození nic
  nesmaže, selhání resetu po zahození; akce z aplikace s odpojeným
  procesem `tests/Fixtures/raw/import-start-over-job.php`), `AreaLocksTest`
  (průchod plánem akcemi, odemykání odzadu, položky zamčené oblasti jen ke
  čtení), `ImportUiTest` (i viewer oblastí a zámek oblasti na mapě
  a položce, detail zdroje bez tabu Kroky s akcí `open_page`),
  `ConversionPageTest` (stránka bez zdroje, se zdrojem bez snímku,
  s plánem v průběhu — otevřený krok, čekající kroky tlumené —, hotový
  plán, těla karet s akcemi z `recordActions` a náhledy, hotové oblasti
  k převedení, běžící úloha → `refreshSeconds` a její selhání jako další
  krok, akce čtou stav plánu sdílený stránkou), `AreaPreviewsTest` (náhledy všech druhů nad cílovými daty,
  odkazy u řádků s původem, strop 20 řádků, pevný počet dotazů tabulky,
  strom účtů se starými účty), `ImportOverviewTest` (další krok
  v jednotlivých stavech
  a podle oblasti plánu — čtený ze stránky —, viewer oblastí s plánem převodu
  a konfliktem, nové hodnoty v hotové oblasti, hotové oblasti
  k převedení (rada u jedné a u více, varování ve vieweru oblastí),
  taby Roky a Mapy, detail bez snímku, bez konektoru a při chybě
  konektoru), `ScopeSetupTest` (služba rozsahu včetně vrácení transakce),
  `ScopeActionTest` (průvodce Co chci převést: zástupný popis v detailu,
  výchozí hodnoty nového zdroje, zdroje s rozsahem a bez něj, vynucené
  volby a doplňky, čtení jen roků zdroje, potvrzení změny, která zahodí
  rozhodnutí — okno před odesláním: bez potvrzení a s potvrzením jiné
  změny chyba dialogu, s potvrzením projde, změna beze ztrát potvrzení
  nemá), `ItemsAreaTest` (krok Položky; odkaz nálezu na Položky map se
  záložkou, kterou seznam položce opravdu dává; karta Doplnit účty položek
  ve stavech čeká / zbývá / hotovo a akce `setAccount`),
  `ConversionStatusItemTest` (položka stavového řádku: zamčený zdroj
  a zdroj po `raw-drop` ji nedrží), `AccountBridgeReportTest` (převodní
  můstek přes `ReportRunner`: součty roku a čtvrtletí, „založit“ po
  schválení, kontroly, přeskočené zdroje, chyba jednoho zdroje, export),
  `SettingsAreaTest` (oblast Parametry: návrhy z konfiguračního souboru
  snímku proti nastavení, nálezy, způsoby, konektor bez návrhů
  a nečitelný soubor), `SettingsConvertTest` (Převést nastaví nerozhodnuté
  parametry, konflikt a neplatný návrh nechá být, druhý běh nic nezapíše),
  `TakeSetupFromSourceTest` (krok jedním voláním včetně schválení návrhů
  mapy vlastní firmy — registrace DPH v Přípravě dokladů nepřebírá,
  D112 —, položka bez návrhu zůstává k rozhodnutí, zamčené a jinak rozhodnuté oblasti beze změny, odmítnutí
  bez prvního roku, nález jako varování), `ItemsAreaTest` (krok Položky,
  D105, D106: jednotky výchozími daty a oblast bez způsobu „ze zdroje“;
  D137–D139 s konektorem `WithUnits`: vlastní jednotka „založit“ s kódem
  a původem vedle výchozích, jednotka zdroje zmapovaná na výchozí,
  „založit“ na kód výchozí jednotky jako konflikt, položka s jednotkou
  z mapy jednotek a oblast převedená před mapou, která jen čeká na
  rozhodnutí;
  systémové druhy s typy zdroje zmapovanými návrhem „stejný kód“ a vlastní
  typ založený s kódem a původem, „založit“ na kód systémového druhu jako
  konflikt, druhy ze zdroje, návrhy položek podle použití v období, položky
  čekající na jednotku a druh a založené cestou svého dokumentu s typem
  podle druhu a účtem z mapy účtů, změněná položka v druhém snímku, účet,
  který se nepřevádí, jako nález, duplicitní kód jako konflikt do
  zmapování, kód držený ručně založenou položkou, postavení kroku znovu
  po resetu cíle; D108: po druzích „ze zdroje“ doplní provisioning podle
  typu jen systémový druh typu bez druhu a druhý běh nic, výchozí druh
  typu je druh převedený ze zdroje, výměnný formát najde druh podle jeho
  kódu a export položky kód vlastního druhu nese), `PersonsAreaTest` (krok Osoby,
  D92–D94: návrhy podle použití v období a blokovaná osoba bez návrhu,
  krok otevřený po rozvrhu souběžně s číselníky, osoby s adresami,
  bankovními účty a původem, druhý běh beze změny, změněný a zmizelý účet
  v druhém snímku — zmizelý v koši nález není a vrácený z koše zase je, partner s neplatnými údaji uložený, oblast osob
  a vlastní firma každá jen se svými řádky, osoba aktualizovaná výměnným
  formátem zůstává oblasti, kód obsazený ručně založenou osobou nebo
  vlastní firmou jako konflikt, blokovaná osoba jako nález),
  `OwnPersonAreaTest` (vlastní
  firma s adresami, bankovním účtem a původem, druhý běh beze změny, cizí řádek s původem
  se nearchivuje, změněná a zmizelá adresa, vlastní firma už v cíli jako
  uložený nález s radou), `VatRegistrationsAreaTest` (založení, návrhy
  podle platnosti v období, registrace bez začátku platnosti bez návrhu,
  instance tvrzení jako po uložení formuláře; D112 — správce daně odkazem
  na mapu osob: osoba bez rozhodnutí a nepřeváděná jako nález, zmapovaná
  a založená osoba v registraci, změna rozhodnutí jako aktualizace,
  zamčená registrace z doby před přesunem doplněná o správce daně),
  `NumberSeriesAreaTest` (krok Příprava dokladů, D109, D110: návrhy řad
  podle použití v období, řady ze zdroje založené cestou svého dokumentu
  s původem, blokovaná řada, výchozí řady Shipardu s řadami zdroje
  zmapovanými na ně a vlastní řadou navíc, „založit“ na kód výchozí řady
  jako konflikt, postavení řad znovu po resetu cíle, po skončení režimu
  převodu doplní provisioner řadu jen typu bez řady), `CashDesksAreaTest`
  (oblast Pokladny, D141–D143, konektor `WithCashDesks`: návrhy pokladen
  s příznakem archivu, pokladny založené V pořádku a v archivu s původem
  a účtem z mapy účtů, řady pokladního dokladu a prodejky obou pokladen,
  druhý běh beze změny, pokladna držená v archivu — obnovená člověkem
  archivovaná znovu, z koše zpět do archivu —, příznak změněný ve zdroji,
  postavení znovu po resetu cíle, řady pokladen mimo oblast Číselné řady
  v obou způsobech, nová oblast dokončená při zamčených navazujících
  krocích, oblast ve způsobu „nepřevádí se“), `DocKindsAreaTest`
  (oblast Druhy dokladů a pravidla účtování, D157, D159–D161, konektor
  `WithDocKinds`: druhy V pořádku a v archivu s původem a pravidly s cílem
  z mapy účtů, náhled s čísly účtů z pravidel, druhý běh beze změny,
  nevyřešený účet pravidla jako nález se založeným druhem, duplicitní
  pravidlo jako nález bez zápisu oblasti, pravidlo jen u založeného druhu
  položky, řady s režimem a výchozím druhem, nepřevedený druh — oblast
  i položka — jako prázdný druh řady a nález řady s pevným druhem, doklady
  s druhem z pokynu i z řady a bez druhu, nová oblast nad hotovou
  Přípravou dokladů převedená bez odemčení řad), `PlacesAreaTest`
  (krok Místa, D121–D123: druhy míst výchozími daty a smazaný seedový
  druh doplněný Převést, návrhy míst s druhem a nadřazeným místem jako
  odkazy, strom o třech úrovních postavený jedním Převést s pořadím
  podle kódů a původem v detailu, druhý běh beze změny, místnost
  přestěhovaná pod podlaží založené v tomtéž běhu, podstrom místa
  „nepřevádět“ jako nálezy `notConverted` a `parentNotCreated`, archivace
  od listů a obnova od kořene, archivace nadřazeného s živými podřízenými
  odmítnutá dokumentem a vrácená oblast, cyklus ve zdroji, druhé místo se
  stejným kódem jako konflikt, postavení druhů i stromu znovu po resetu
  cíle; plnič i dokument místa nad vlastními typy testu), `AreaModeProposalTest`
  (obnova uloží návrh způsobu a mění ho s obdobím, obnova jedné mapy ho
  nechává, konektor bez rozhraní ho vymaže, návrh proti pravidlům obnovu
  ukončí, dialog Způsob a detail oblasti), `SettingsUiTest` (tabulka parametrů v detailu oblasti
  a v náhledu na stránce Převod dat, náhled u nerozhodnuté oblasti, důvody nečitelných
  návrhů, rada dalšího kroku), `StandardModeTest` (Účty ze zdroje doplní
  systémové účty a vypnou doplňování osnovy, Účty výchozí Shipardu — bez
  druhu osnovy nález, s druhem doplnění a druhý běh nic —, Saldokonta,
  parametr rozhodnutý jinak jako nález, detail oblasti a stránka Převod
  dat s výchozími řádky a parametry způsobu, data z jiného způsobu v detailu
  a jako další krok; D91 — vlastní účet ze schváleného „založit“
  s původem a jeho přestavba, konflikt na klíči výchozích dat, vstup do
  způsobu, řádek schváleného „založit“ není `mismatch`, filtr
  „K rozhodnutí“ proti počtu ve stavu oblasti, akce Rozhodnout položky
  a nápověda formuláře položky; plniče nad vlastním seedem — sdílený
  zdroj dat výchozí osnovu má), `MapDecisionsTest` i pro D86 (v oblasti
  plněné ručně se nic nezakládá: návrhy, odmítnuté schválení, vrácená
  rozhodnutí při změně způsobu),
  `AreaLocksTest` i pro Reset oblasti a stav `mismatch`, `RebuildJobTest`
  i pro přestavbu, která srovná data z jiného způsobu a doplní výchozí
  osnovu i vlastní účty, pro přestavbu osob s adresami a bankovními účty
  a pro registraci DPH se správcem daně postavenou až po osobách
  — nad syntetickým snímkem (`tests/Fixtures/raw/converter*.sql`)
  a konektorem `testSystem` z fixture modulu
  `tests/Fixtures/modules/test/importConnector`. Potřebují zdroj dat třídy
  `free` se zapnutým doplňkem a admin přístup k databázi. Testy, které
  čtou Další krok nebo řádek oblasti, staví stránku přes trait
  `ConversionPageHarness` (`buildPage()`, `pageNextStep()`,
  `pageNotices()`, `pageItems()` — konfigurace s testovacím konektorem
  a přenosem, čerstvé `ModuleUiExtensions` na volání).
- Přežití `ds-reset` hlídá deklarace `keepOnReset` (`ImportsCoreModuleTest`)
  a `DsResetCommandTest` — skutečný reset by smazal sdílený zdroj dat testů.
- **Oblast záznamů a Doklady** (D111, D113–D119, § 6b). Unit: pravidla
  plánu pro `records` a tvar skutečného plánu (`Areas/ConversionPlanTest`),
  způsoby oblasti záznamů (`Areas/AreaModeRulesTest`), pravidla definic,
  skupin a záznamů konektoru (`Connector/RecordSourceRulesTest`), odkazy
  v hloubce stromu pokynu, `null` u nepřevedené volitelné oblasti,
  `skipWhenNotConverted` a nevyřešený odkaz
  (`Areas/Records/RecordReferencesTest`), výsledek záznamu a jeho délky
  (`RecordResultTest`), stav oblasti z počtů a výsledků
  (`RecordsStateTest`), pořadí čísla podle vzorce řady
  (`tests/Unit/Module/Docs/Core/Numbering/DocNumberFormulaTest`), druh
  úlohy a průběh počtem (`Jobs/JobLogTest`,
  `Status/ImportJobsStatusProviderTest`), rada pro oblast záznamů
  (`Overview/AreaAdviceTest`), položka oblasti s průběhem úlohy, akce
  Nálezy a věta náhledu (`Ui/Page/StepCardsTest`, `PageActionsTest`,
  `Ui/Preview/PreviewSentenceTest`) a tabulka skupin
  (`Ui/AreaTellingRecordsTest`). Integrační (`RecordsTestCase` projde plán
  nad fixturou až ke kroku Doklady a převod pouští s produkčním zapojením
  událostí): `RecordStoreTest`, `RecordConverterTest` — doklady s původem,
  číslem a pořadím ze zdroje, zaúčtované; druhý běh nic nezapíše; doklad
  řady „nepřevádět“ je `skipped`; středisko při Střediscích „nepřevádí se“
  je prázdné; faktura hotově s pokladnou z mapy pokladen (D144: vydaná
  i přijatá, pokladna platná i v archivu, deník na účet pokladny, bez
  saldokonta), pokladna „nepřevádět“, nerozhodnutá a oblast Pokladny ve
  způsobu „nepřevádí se“ jako `unresolved` jen u faktury hotově;
  nerozhodnutá osoba `unresolved` a po rozhodnutí `converted`;
  odmítnutý pokyn `failed` a ostatní doklady vzniknou; výjimka jednoho
  záznamu běh nezastaví; změna rozhodnutí a nový snímek jsou `changed`
  a `gone`, ne přepis; Zkontrolovat nic nezapíše do cíle; Hotovo až po
  úplném běhu bez nálezů; zamčená oblast bez dokladů jde převést; tisíce
  generovaných záznamů s plochou pamětí —, `RecordsJobTest` (úloha se
  skutečným odpojeným procesem `tests/Fixtures/raw/import-records-job.php`,
  průběh, zámek zdroje), `RebuildJobTest` (přestavba postaví doklady
  znovu) a `RecordsUiTest` (stránka vede přes Zkontrolovat a Převést
  k nálezům, průběh běžící úlohy místo akce, viewer Doklady převodu
  s filtry a odkazem na doklad, záložka Nálezy v detailu oblasti).
- **Kroky a formáty z modulů, vstupy založení** (D125–D127). Integrační:
  `MapRefreshTest` (mapa konektoru do oblasti mimo plán zdroje dat se
  přeskočí se řádkem souhrnu, bez řádku mapy a položek; dříve obnovené
  položky beze změny), `ModuleRecordFormatTest` (oblast záznamů s formátem
  a krokem z fixturního modulu `tests/Fixtures/modules/test/importPlanSteps`),
  `CreateInputsTest` nad konektorem `WithCreateInputs` (mapa bankovních
  účtů se vstupy měna — povinný enum — a účet v účetnictví — nepovinný
  odkaz): konektor sloupec vstupu dodat nesmí, obnova vstupy nemění,
  schválení a hromadné schválení bez povinného vstupu, validace a uložení
  formuláře položky cestou dokumentu i `FormController` (pole
  `_input_<sloupec>` v načtení, chybě i odpovědi), Převést se vstupy —
  založení, aktualizace, vymazání nepovinného vstupu, nevyřešený odkaz —,
  schválené „založit“ bez povinného vstupu jako konflikt a položka
  k rozhodnutí, a viewer položek (štítek, skupina detailu, shoda filtru
  „k rozhodnutí“ se stavem oblasti). Testy, které schvalují „založit“,
  dostávají konfiguraci s konektorem testu
  (`ImportMapsTestCase::connectorConfig()`) — bez definice mapy „založit“
  schválit nejde.
- **Cíl, který neexistuje** (#195 D151–D155). Unit: skupina plánu
  a klíč položky (`Areas/AreaDiffTest`), tabulka stavů ve třech
  způsobech, odemčená i zamčená, „nejdřív Převést“ (`AreaStateTest`),
  rada a Další krok s přednostmi (`Overview/AreaAdviceTest`,
  `NextStepTest`), karta kroku a hlavní tlačítko Položky bez cíle /
  Odemknout (`Ui/Page/StepCardsTest`, `PageActionsTest`), text nálezu
  (`Areas/ConvertTellingFindingsTest`), co je zastaralé „stejný kód“
  (`Maps/ProposalRulesTest`), tvar SQL fragmentu s kolací a košem
  (`Maps/TargetTablesConditionTest`). Integrační: fragment ⟺
  `refProblem()` na týchž datech včetně dvou řádků s jedním klíčem
  (`TargetTablesTest`), obnova vrací schválené „stejný kód“ bez cíle
  a výjimky — zamčená oblast, výchozí Shipardu, ruční cíl, volba
  `revertStaleSameCode: false`, druhá obnova nic (`MapRefreshTest`),
  nález v plánu a v souhrnu Převést, oblast nevrácená
  (`AreaConverterTest`), oblast s nálezem nejde zamknout, zamčená radí
  odemknout (`AreaLocksTest`), ruční způsob s počtem z dotazu
  (`PlanStatusTest`), scénář #195 — fáze `maps` přestavby schválení
  nevrací, fáze `convert` ho hlásí, Převést vše oblast nepočítá, po
  odemčení ji obnova vrátí (`RebuildJobTest`), schválené „stejný kód“
  na výchozí data přestavbu přežije (`StandardModeTest`), filtr, štítek
  a odznak ve vieweru položek napříč mapami (`ImportUiTest`).
- **Opravy po prokliku rozhodování** (#225 D19–D22). Unit: tabulka
  stavů s konfliktem vedle jiného nálezu, bez zápisů a u oblasti
  `settings` (`AreaStateTest`), **tabulka pravidla „oblast má vždy
  tlačítko“** — způsob × nálezy × zápisy × zámek
  (`Ui/Page/AreaButtonInvariantTest`), rady a Další krok
  (`Overview/AreaAdviceTest`, `NextStepTest`), tlačítka a věta řádku
  (`Ui/Page/PageActionsTest`, `StepCardsTest`, `AreaFindingsTest`,
  `NextStepNoticeTest`), důvod odkazu s popiskem a oběma cestami
  (`Areas/ConvertTellingFindingsTest`), pravidla vlastností
  `warnLostChildren`, `entryNoun` a `chooseHint`
  (`Areas/ConversionPlanTest`), kdo hodnotu používá
  (`Maps/EntryUsageTest`). Integrační: konflikt kódu vedle nevyřešeného
  odkazu na stránce (`ConversionPageTest`, `ItemsAreaTest`), potvrzení
  Schválit návrhy s počtem druhů, které ztratí pravidla
  (`DocKindsAreaTest`), věta záložky K výběru a potvrzení Nepřevádět
  včetně sloupce Použito u (`ImportUiTest`, `MapDecisionsTest`), věty
  voleb v okně konfliktu (`ItemsAreaTest`).
