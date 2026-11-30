# Převodník importu — konektor, mapy a jejich položky

Jádro převodníku nad [surovou vrstvou](raw-layer.md) (#185 D5, D23, D29–D35,
D38; zadání `tasks/import-maps-core.md`). Žije v doplňku `imports.core`
([README](../modules/imports/core/README.md)).

Surová vrstva drží snímek cizího systému. Převodník říká, **kam která hodnota
zdroje patří**: konektor popíše, co zdroj má, obnova z toho založí mapy
a jejich položky s návrhy a člověk návrhy schválí nebo rozhodne jinak.
Převod dat samotný (osoby, doklady, počáteční stavy), jeho náhled
a přestavba zdroje dat sem nepatří — přijdou v dalších taskách a mapy budou
číst.

## 1. Principy

- **Co člověk rozhodne, žije v převodníku, ne v převedených datech** (D23).
  Opakovaný převod je přestavba zdroje dat přes `ds-reset` (D29); mapy
  a položky jsou v `keepOnReset` a přestavbu přežijí.
- **Cíl se ukládá přirozeným klíčem, nikdy id.** `target_ref` a
  `default_target` jsou reference `@klíč` do cílové tabulky
  ([table-definitions.md](table-definitions.md) § 4) — id se po přestavbě
  mění. Hledá je jediný `ReferenceResolver`.
- **Heuristiky a AI jen navrhují** (D5). Do zdroje dat zapisuje jen
  schválení návrhu „založit v cíli“, a to cestou dokumentu cílové tabulky.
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
- `ConfigCompiler` skládá registrace aktivních modulů do cfgItem
  `core.imports.connectors`. Id je neutrální schválně: jádro doplněk
  nejmenuje. Instance staví `ImportConnectors::fromConfig()`.
- Konektor typicky leží v **privátním modulu** (`extraModulesPath`) a ve
  zdroji dat musí být zapnutý (`shpd-ds ds-module enable <id>`) —
  kompilátor čte jen aktivní moduly.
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
(vyžaduje `canCreate`), `optional`. Cílová tabulka musí existovat a mít
`exchangeKey` — hlídá `MapDefinitionRules::violations()`, bez splnění obnova
neproběhne. Totéž má volat test konektoru.

**Volitelná mapa** (`optional: true`, výchozí `false`, D41) je mapa, kterou
jde v úvodním nastavení zdroje vypnout — typicky dimenze: střediska, později
zakázky a projekty. Účty ani fiskální roky volitelné nejsou. Vypnutá mapa
má politiku `skip`. Volitelná mapa nesmí mít `skip` jako výchozí politiku:
vypnutí je rozhodnutí člověka, ne výchozí stav (hlídá `MapDefinitionRules`).

**`SourceValue`**:

| Pole | Význam |
|------|--------|
| `key` | klíč hodnoty ve zdroji, do 100 znaků, v mapě unikátní (porovnává se binárně) |
| `label` | popis pro člověka, např. `518100 — Ostatní služby` |
| `stats` | `SourceStats`: `count`, `amount`, `firstUse`, `lastUse` **v období**; `countTotal`, `lastUseTotal` za celou historii |
| `sameCodeCandidate` | hodnota přirozeného klíče cíle, kterou by měl stejný kód, nebo `null` |
| `createValues` | hodnoty sloupců cílové tabulky pro „založit v cíli“ včetně sloupce přirozeného klíče; jen u map s `canCreate` |

**`ImportPeriod`** = od začátku prvního převáděného roku do data snímku;
bez zvoleného roku celá historie (`from === null`).

## 3. Tabulky

Obě `adminOnly`, `systemManaged` a v `keepOnReset`. Mimo formulář je zapisuje
jen `Maps\MapStore`.

**`imports_core_maps`** — unikátní (`source`, `map_id`):

| Sloupec | Obsah |
|---------|-------|
| `source`, `map_id`, `target_table` | zdroj převodu, id mapy v konektoru, cílová tabulka |
| `policy` | politika pro hodnoty bez schváleného cíle (níže); **volí člověk** |
| `default_target` | výchozí cíl politiky `default`, reference `@klíč`; **volí člověk** |
| `period_from` | začátek období, za které je spočítaná statistika (`NULL` = celá historie) |
| `refreshed_at` | čas poslední obnovy |

**`imports_core_map_entries`** — unikátní (`map`, `source_key`):

| Sloupec | Obsah |
|---------|-------|
| `source_key`, `source_label` | klíč a popis hodnoty ve zdroji |
| `stats` | JSON `SourceStats::toArray()` |
| `used_in_period`, `present` | použito v převáděném období; je v aktivním snímku |
| `action` | `map` / `create` / `skip`; `NULL` u nezmapované položky |
| `target_ref` | cíl akce `map`, reference `@klíč` |
| `state` | `unmapped` / `proposed` / `approved` |
| `proposed_by` | `sameCode` / `unused` / `create` / `ai` / `user` |
| `reason` | volný text důvodu (AI); heuristiky ho nechávají prázdný |
| `same_code_candidate`, `create_values` | podklady návrhů z poslední obnovy |
| `approved_by`, `approved_at` | kdo a kdy schválil |

Na zdroji převodu (`imports_core_sources`) přibyly `first_fiscal_year` (klíč
roku ve zdroji) a `convert_from` (začátek toho roku, dopočítává se).

Stavy, akce, politiky a navrhovatelé jsou enumy `Maps\MapPolicy`,
`EntryAction`, `EntryState`, `EntryProposer` s texty v cfgItemech
`imports.core.mapPolicies` / `entryActions` / `entryStates` /
`entryProposers`.

### Politika mapy

| Hodnota | Význam |
|---------|--------|
| `block` | nezmapovaná hodnota se nepřevede a jde do protokolu |
| `skip` | mapa se nepřevádí vůbec („dimenzi nepoužívat“, D33) |
| `default` | nezmapovaná hodnota jde na výchozí cíl |
| `same` | stejný kód, pokud v cíli existuje |

Řádek mapy dostane při založení `defaultPolicy` konektoru. Pak ji obnova
**nemění**.

## 4. Převáděné období

První převáděný rok se volí ve formuláři zdroje převodu z roků, které vrátí
`fiscalYears()` konektoru, každý s počtem dokladů. `Maps\SourceDocument` rok
ověří, dopočte `convert_from` a po uložení spustí obnovu map — statistika
a návrhy se přepočítají na nové období.

Dokud rok zvolený není, počítá se za celou historii a detail zdroje na to
upozorní. Když se obnova po změně roku nepovede (zdroj bez snímku), uložení
platí; detail zdroje i mapy pak hlásí, že statistika je za jiné období
(`period_from` mapy ≠ `convert_from` zdroje).

## 5. Obnova map

Služba `Maps\MapRefresher`, příkaz `shpd-ds import-maps-refresh <kód>
[--map=<id>] [--json]` ([cli.md](cli.md)) a akce záznamu **Obnovit mapy** na
zdroji převodu. Běží synchronně.

1. Bez aktivního snímku skončí `RawSnapshotUnavailable`, bez konektoru
   `ConnectorMissing`, s porušenými pravidly definic map `LogicException`.
2. Pro každou mapu konektoru založí nebo srovná řádek mapy.
3. Projde `sourceValues()`:
   - nová hodnota → nová položka s návrhem,
   - existující → aktualizuje popis, statistiku, `used_in_period`,
     podklady návrhů a `present = 1`,
   - **rozhodnutí se nepřepisuje** (`ProposalRules::isDecided()`): položka
     ve stavu `approved` a položka s `proposed_by` `user` nebo `ai`,
   - položka, která ve snímku chybí → `present = 0`. Nemaže se.
4. Mapa s politikou `skip` se obnovuje také, jen bez návrhů.
5. Výsledek (`RefreshResult`) nese po mapách počty nových, aktualizovaných
   a zmizelých položek a rozpad všech položek podle stavu a akce.

Každá mapa se zapisuje ve vlastní transakci. Druhá obnova nad stejným
snímkem nic nezapisuje (ani čas změny položek).

### Návrhy

Počítá `ProposalRules::propose()` pro položky bez rozhodnutí, při každé
obnově znovu a v tomto pořadí:

| Pořadí | Podmínka | Návrh |
|--------|----------|-------|
| 1 | hodnota není použitá v období | `skip`, navrhl `unused` |
| 2 | `sameCodeCandidate` v cílové tabulce existuje | `map` na `@kandidát`, navrhl `sameCode` |
| 3 | mapa má `proposeCreate` a konektor dodal `createValues` | `create`, navrhl `create` |
| 4 | jinak | `unmapped` |

Existenci kandidáta zjišťuje `ReferenceResolver`: právě jeden živý záznam;
nenalezený i nejednoznačný klíč znamená „neexistuje“.

Důvod návrhu se **neukládá**. Viewer ho skládá z `proposed_by` a statistiky
v jazyce uživatele („Nepoužito v převáděném období (naposledy 05.11.2022)“).
Sloupec `reason` je pro volný text AI návrhů, které jsou zatím mimo rozsah.

## 6. Rozhodnutí člověka

Akce záznamu (`recordActions`, `admin: true`), služba `Maps\EntryDecisions`:

| Kde | Akce | Co udělá |
|-----|------|----------|
| položka | **Schválit** | návrh → `approved`, `approved_by`, `approved_at`. U `create` nejdřív založí cíl (níže) |
| položka | **Nepřevádět** | `action = skip`, `approved`, `proposed_by = user` |
| položka | **Zrušit rozhodnutí** | položka dostane návrh, jaký by jí dala obnova |
| mapa | **Schválit návrhy „stejný kód“ / „nepoužito“ / „založit“** | hromadně; potvrzení ukáže počet. Jedna po druhé, chyba jedné ostatní nezastaví, souhrn chyb je ve výsledku |
| zdroj | **Obnovit mapy** | `MapRefresher`; jen s konektorem a aktivním snímkem |

**Ruční cíl** se zadává ve formuláři položky (`Maps\MapEntryDocument`).
Změna akce nebo cíle položku rovnou schválí (`proposed_by = user`); výjimkou
je akce „založit“, která na Schválit teprve čeká. Uložení beze změny
rozhodnutí nemění. Reference se ověřuje resolverem a **id se nepřijímá**.

Pole cíle je `select` s `allowCustom` — nabídka záznamů cílové tabulky jako
`@klíč` s popiskem, hledání psaním, klíč jde napsat i ručně. Lookup jádra
ukládá jen číselné id, proto tu není.

### Založit v cíli (D35)

`Maps\TargetCreator`, volaný ze schválení návrhu `create`:

- Záznam cílové tabulky vzniká **stejnou cestou jako uložení formuláře** —
  `TransactionlessTableGateway` a Document třída tabulky, rovnou ve stavu
  V pořádku. Založení a změna položky jsou jedna transakce.
- Chyba validace = chyba akce s nálezy (`sloupec: zpráva`), položka se
  nezmění a nic nevznikne.
- Existuje-li už záznam se stejným přirozeným klíčem, nic se nezakládá, jen
  se namapuje, a akce to řekne.
- Po úspěchu má položka `action = map` a `target_ref = @nový klíč`.

Založený záznam je **nastavení** nového zdroje dat. Které tabulky nastavení
přestavba zachová, řeší task přestavby.

## 7. Obrazovky

Sekce **Import dat** (`navSections`, id `imports`) — jen se zapnutým
doplňkem a jen pro správce zdroje dat (tabulky i viewery jsou `adminOnly`).

| Viewer | Obsah |
|--------|-------|
| `imports.core.sources` Zdroje převodu | detail: upozornění (chybí konektor, nezvolený rok, statistika za jiné období), taby Snímky a Mapy |
| `imports.core.maps` Mapy | počty položek podle stavu, barva podle nejhoršího stavu, akce Otevřít položky |
| `imports.core.mapEntries` Položky map | výchozí layout tabulka: klíč, popis, použití, obrat, poslední použití, akce, cíl, stav, navrhl, důvod; filtry mapa / stav / akce / použito v období / ve snímku |

Formuláře: zdroj (první převáděný rok), mapa (politika, výchozí cíl),
položka (akce, cíl). Řádky se z formuláře nezakládají — dokumenty to
odmítnou.

## 8. Vztah k přestavbě

`ds-reset` maže tabulky mimo `keepOnReset`. Zůstává evidence surové vrstvy
i mapy s položkami; surové databáze a `raw/` nejsou tabulkami zdroje dat.
Po přestavbě se cílové záznamy založí znovu s jinými id — reference `@klíč`
v mapách na ně ukazují dál. Položka, jejíž cíl po přestavbě neexistuje, ho
v seznamu ukáže červeně.

## 9. Testy

- `tests/Unit/Module/Imports/Core/` — registr konektorů z dalšího kořene
  modulů, pravidla definic map, pravidla návrhů, deklarace doplňku.
- `tests/Integration/Imports/MapRefreshTest`, `MapDecisionsTest`,
  `ImportUiTest` — nad syntetickým snímkem (`tests/Fixtures/raw/converter*.sql`)
  a konektorem `testSystem` z fixture modulu
  `tests/Fixtures/modules/test/importConnector`. Potřebují zdroj dat třídy
  `free` se zapnutým doplňkem a admin přístup k databázi.
- Přežití `ds-reset` hlídá deklarace `keepOnReset` (`ImportsCoreModuleTest`)
  a `DsResetCommandTest` — skutečný reset by smazal sdílený zdroj dat testů.
