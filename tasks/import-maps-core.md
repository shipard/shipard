# Task: Převodník — konektor, mapy a jejich položky (`imports.core`)

**Stav:** hotovo — #185 etapa 2, část 1 (D5, D23, D29–D35, D38), 2026-11-29

**Issue:** #185

**Cíl:** Jádro převodníku nad surovou vrstvou. Obsahuje:

- bod rozšíření pro **konektory** (konektor řekne, jaké mapy zdroj má, a dodá jejich hodnoty ze surové vrstvy),
- **mapy a položky map** v evidenci, které přežijí přestavbu,
- **obnovu map** s návrhy (stejný kód, nepoužito v období, založit v cíli),
- **schvalování**, „nepřevádět“ a „založit v cíli“.

Všechno ve standardních viewerech, formulářích a akcích záznamu v nové sekci „Import dat“. Převod dat (osoby, doklady), přestavba, náhled s můstkem a vlastní obrazovky přijdou v dalších taskech.

## Před implementací přečti

- issue #185: komentáře s D23, D29–D38
- `tasks/raw-layer-core.md`, `docs/raw-layer.md`, `modules/imports/core/README.md`
- `docs/modules.md`:
  - kap. 5: pole `recordActions`, `navSections`, a `periodicInvoicingSources` jako vzor bodu rozšíření (ConfigCompiler → cfgItem, `ModuleDefinition`),
  - kap. 9 Doplňky,
  - kap. 10: konektor starého Shipardu bude privátní modul
- `docs/table-definitions.md`: `exchangeKey`
- `modules/core/exchange/src/Resolve/ReferenceResolver.php`: gramatika `@klíč`
- `modules/economy/periodicInvoicing/src/Source/PeriodicInvoicingSource.php`,
  `InvoicingSources.php`: vzor rozhraní a registru zdrojů
- `docs/viewer-grid.md`, `docs/edit-forms.md`: viewery, formuláře, lookup
- cílové tabulky: `economy_accounting_accounts` (`exchangeKey` `number`),
  `economy_codebooks_cost_centers` a `economy_codebooks_bank_accounts`
  (`code`), `economy_codebooks_fiscal_years` (zatím bez `exchangeKey`, U10)

## Rozhodnutí k designu (potvrzená, #185)

- ✓ **D5** — AI a heuristiky jen navrhují do map, převedená data nezapisují.
- ✓ **D23** — Co člověk rozhodne, žije v převodníku (mapy), ne v převedených
  datech.
- ✓ **D29** — Opakovaný převod = přestavba přes `ds-reset`. Převodník (mapy)
  ji musí přežít.
- ✓ **D30** — Převod smí běžet s neschválenými položkami.
- ✓ **D33** — Úvodní nastavení: první převáděný rok, politiky map („dimenzi
  nepoužívat“ = mapa „nepřevádět“).
- ✓ **D34** — Statistika ve zvoleném období. Nepoužité položky dostanou návrh
  „nepřevádět“, nic se nevyřazuje potichu.
- ✓ **D35** — Cíl „založit v cíli“: po schválení vznikne záznam v nastavení.
- ✓ **D38** — UI celé v jádru. Konektor dodává definice a hodnoty.

## Upřesnění pro implementaci

- **U1 — Bod rozšíření `importConnectors`** v `module.jsonc`: `{id, class}`.
  - `id` je druh zdroje, tedy `source.kind` balíku (`oldShipard`). Třída implementuje `ImportConnector`.
  - `ConfigCompiler` je skládá do cfgItem `imports.core.connectors`, podle vzoru `periodicInvoicingSources`.
  - Konektor smí ležet i v privátním modulu (`extraModulesPath`). Dvě registrace stejného `id` jsou chyba při načtení.
  - Zdroj převodu, jehož druh nemá konektor, se v seznamu ukáže s vysvětlením „chybí konektor“ a mapy u něj obnovit nejdou.
  - Nové pole popsat v `docs/modules.md` (tabulka polí + oddíl).

- **U2 — Rozhraní `ImportConnector`** (v1). Konektor jen čte surovou vrstvu
  přes `RawSnapshotReader` a nic nezapisuje (D5).
  - `fiscalYears(RawSnapshotReader $raw): list<SourceFiscalYear>`: klíč roku ve zdroji, název, začátek, konec, počet dokladů. Slouží k úvodnímu nastavení (U4) a k určení období.
  - `maps(): list<MapDefinition>`:
    - `id` (`[a-z][a-zA-Z0-9]*`, např. `accounts`), název (cs/en), `order`,
    - `targetTable` (tabulka s `exchangeKey`, jinak chyba při načtení),
    - `defaultPolicy` (U3),
    - `canCreate` (D35) a `proposeCreate` (navrhovat „založit“ u hodnot bez shody, U6).
  - `sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable<SourceValue>`:
    - `key`: text do 100 znaků, v mapě unikátní,
    - `label`: popis pro člověka, např. `518100 — Ostatní služby`,
    - `stats`: `count` a volitelně `amount`, `firstUse`, `lastUse`, vše v období; navíc `countTotal` za celou historii,
    - `sameCodeCandidate`: hodnota přirozeného klíče cíle, kterou by měl stejný kód, nebo `null`,
    - `createValues`: hodnoty sloupců cílové tabulky pro „založit v cíli“, jen u map s `canCreate`.

  `ImportPeriod` = od začátku prvního převáděného roku (U4) do konce snímku. Bez zvoleného roku celá historie.

- **U3 — Tabulky.** Obě patří do **`keepOnReset`**: převodník je recept a musí
  přežít přestavbu (D23, D29).
  - `imports_core_maps`:
    - `source` (vazba na zdroj převodu), `map_id`, `target_table`,
    - `policy`:
      - `block`: nezmapovaná hodnota se nepřevede a jde do protokolu,
      - `skip`: mapa se nepřevádí vůbec („dimenzi nepoužívat“, D33),
      - `default`: nezmapovaná hodnota jde na výchozí cíl,
      - `same`: stejný kód, pokud v cíli existuje,
    - `default_target` (reference `@klíč`), `refreshed_at`,
    - unikátní (`source`, `map_id`).
  - `imports_core_map_entries`:
    - `map`, `source_key`, `source_label`, `stats` (JSON),
    - `used_in_period` (bool), `present` (bool: hodnota je v aktivním snímku),
    - `action` (`map` / `create` / `skip`), `target_ref` (`@klíč`, u `map`),
    - `state` (`unmapped` / `proposed` / `approved`),
    - `proposed_by` (`sameCode` / `unused` / `create` / `ai` / `user`), `reason`, `approved_by`, `approved_at`,
    - unikátní (`map`, `source_key`).

  Cíl se ukládá **přirozeným klíčem, nikdy id**, protože id se po přestavbě
  mění (D29). Stavy a akce jsou enumy v config (vzor `snapshotStates`)
  s texty cs/en.

- **U4 — Úvodní nastavení na zdroji převodu (D33).**
  - Na `imports_core_sources` přibude `first_fiscal_year` (klíč roku ve zdroji) a `convert_from` (začátek toho roku).
  - Formulář zdroje nabídne výběr z `fiscalYears()` konektoru, každý rok s počtem dokladů. Pokud formuláře neumějí výběr naplněný za běhu, pak textové pole s validací proti seznamu (viz Otevřené otázky).
  - Změna roku přepočítá statistiky obnovou map (U5).
  - Dokud rok není zvolený, počítá se za celou historii a detail zdroje na to upozorní.

- **U5 — Obnova map.** Služba `MapRefresher`, příkaz
  `shpd-ds import-maps-refresh <kód> [--map=<id>] [--json]` a akce záznamu
  „Obnovit mapy“ na zdroji převodu.
  1. Bez aktivního snímku (`RawSnapshotUnavailable`) skončí srozumitelnou chybou.
  2. Pro každou mapu konektoru založí nebo aktualizuje řádek mapy. Při založení dostane `defaultPolicy`, potom se politika obnovou **nemění**, je to rozhodnutí člověka.
  3. Hodnoty ze `sourceValues()`:
     - nová hodnota → nová položka s návrhem podle U6,
     - existující → aktualizuje `source_label`, `stats`, `used_in_period` a `present = true`,
     - **rozhodnutí člověka se nikdy nepřepisuje**: `state = approved`, nebo `proposed_by = user`,
     - položka, která v aktivním snímku chybí → `present = false`. Nemaže se (D23).
  4. Mapa s politikou `skip` se obnovuje taky, ať je statistika podkladem pro rozhodnutí. Návrhy se u ní netvoří.
  5. Výsledek vypíše počty: nové, aktualizované, zmizelé, podle stavu a akce.

  Obnova běží synchronně (CLI i akce). Úloha na pozadí (D37) přijde
  s přestavbou. Čas obnovy na větším zdroji změřit a zapsat do README.

- **U6 — Návrhy** se počítají pro položky bez rozhodnutí člověka, při každé
  obnově znovu, v tomto pořadí:
  1. **`unused`**: `used_in_period = false` → `action = skip`, `state = proposed`, důvod „Nepoužito v převáděném období (naposledy <datum>)“ (D34).
  2. **`sameCode`**: `sameCodeCandidate` v cílové tabulce existuje (přes `ReferenceResolver`) → `action = map`, `target_ref = @kandidát`, `state = proposed`, důvod „Stejný kód v cíli“.
  3. **`create`**: mapa má `proposeCreate` → `action = create`, `state = proposed`, důvod „V cíli neexistuje — založit podle zdroje“.
  4. jinak `state = unmapped`.

  AI návrhy (`proposed_by = ai`) jsou mimo rozsah, sloupec pro ně ale je.

- **U7 — Akce záznamu** (`recordActions`, `admin: true`, texty cs/en):
  - na **položce**:
    - **Schválit** (stav `proposed`) → `approved`, `approved_by`, `approved_at`. U `action = create` nejdřív založí cílový záznam (U8), pak `action = map`, `target_ref = @nový klíč`.
    - **Nepřevádět** → `action = skip`, `state = approved`, `proposed_by = user`.
    - **Zrušit rozhodnutí** → položka se vrátí k návrhu podle U6.
    - **Ruční úprava cíle** ve formuláři položky (lookup do cílové tabulky) → `action = map`, `proposed_by = user`, `state = approved`.
  - na **mapě**, hromadně, s potvrzením, které ukáže počet:
    - **Schválit návrhy „stejný kód“**,
    - **Schválit návrhy „nepoužito“**,
    - **Schválit návrhy „založit“**. Zakládá jednu položku po druhé, chyba jedné ostatní nezastaví a souhrn chyb se vypíše.

- **U8 — Založit v cíli (D35).**
  - Nový záznam cílové tabulky z `createValues` konektoru vzniká **stejnou cestou jako uložení formuláře**: Document třída tabulky, výchozí hodnoty, validace.
  - Chyba validace = srozumitelná chyba akce s nálezy a položka se nezmění.
  - Když záznam se stejným přirozeným klíčem už existuje, nic se nezakládá, jen se namapuje, a akce to řekne.
  - Založený záznam je nastavení nového zdroje dat. Seznam tabulek nastavení, které přestavba zachová, řeší task přestavby. Tady jen poznámka do README.

- **U9 — Navigace a obrazovky (D32)**, standardní viewery a formuláře, jen pro
  správce zdroje dat (`is_admin`):
  - **Sekce „Import dat“** přes `navSections` (`id` `imports`, cs „Import dat“, en „Data import“) s položkami:
    - **Zdroje převodu**: viewer nad `imports_core_sources`, detail se snímky a mapami,
    - **Mapy**,
    - **Položky map**: filtry podle mapy, stavu, akce, `used_in_period` a `present`.
  - **Seznam položek** ukazuje zdroj (klíč, popis), statistiku (počet, obrat, poslední použití), akci, cíl, stav, kdo navrhl a důvod. Stavy mají barevné štítky.
  - **Formuláře:**
    - zdroj: úvodní nastavení (U4),
    - mapa: politika a výchozí cíl,
    - položka: akce a cíl lookupem do cílové tabulky.

- **U10 — Přirozený klíč fiskálního roku.** `economy_codebooks_fiscal_years`
  `exchangeKey` nemá, a bez něj nejde být cílem mapy.
  - Doplnit ho. Kandidát je `date_begin`: ověřit jedinečnost a to, že ho `ReferenceResolver` i gramatika `@klíč` zvládnou jako datum.
  - Pokud ne, přidat vlastní sloupec `code` podle vzoru #166 D16 (doplnění existujícím záznamům v `ds-upgrade`).
  - Mapu fiskálních roků dodá až konektor (další task).

- **U11 — Testovací konektor.** Syntetický druh zdroje `testSystem`, jen
  v testech (fixture modul v extra rootu testu nebo registrace přes cfg).
  - Čte syntetickou databázi z `tests/Fixtures/raw/` (rozšířit o tabulky středisek a bankovních účtů s daty v různých letech).
  - Mapy: **střediska** (`canCreate`, `proposeCreate`, shoda kódu) a **bankovní účty** (`canCreate`, část nepoužitá v období).
  - Integrační test postupně ověří:
    - `raw-load` → obnova → návrhy všech tří druhů,
    - hromadné schválení,
    - založení střediska (záznam vznikne, položka ukazuje na `@kód`),
    - druhá obnova rozhodnutí nezmění,
    - nový snímek s novou a zmizelou hodnotou (`present = false`),
    - změna prvního roku přepočítá `used_in_period`,
    - `ds-reset` mapy zachová.

- **U12 — Dokumentace.**
  - `docs/import-converter.md`: konektor a rozhraní, mapy, politiky, stavy, návrhy, akce, „založit v cíli“, období, vztah k přestavbě,
  - README modulu,
  - `docs/modules.md`: pole `importConnectors`,
  - `docs/cli.md`,
  - řádek v tabulce Dokumentace v `CLAUDE.md`.

## Mimo rozsah

- AI návrhy (AI funkce modulu), náhled a převodní můstek.
- Přestavba (D29, D37) a převod dat (osoby, doklady, počáteční stavy).
- Pravidla a výjimky map: přijdou s doklady.
- Vlastní obrazovky přehledu (Svelte), karta na přehledu firmy a pruh převodu (D36).
- Konektor starého Shipardu: privátní repo, samostatný task.

## Kroky (commit strategie)

1. Bod rozšíření `importConnectors`, rozhraní (U1, U2), testovací konektor (U11 kostra).
2. Tabulky map a položek (U3) v `keepOnReset`, úvodní nastavení na zdroji (U4), přirozený klíč fiskálního roku (U10).
3. `MapRefresher`, návrhy a příkaz (U5, U6) + testy.
4. Akce záznamu a „založit v cíli“ (U7, U8) + testy.
5. Sekce „Import dat“, viewery a formuláře (U9).
6. Dokumentace (U12), `python3 scripts/tasks-index.py`, stav tasku.

## Hotovo když

- [x] konektor se registruje přes `importConnectors`, i z extra rootu; dvojí registrace je chyba
- [x] obnova map založí mapy a položky s návrhy `unused` / `sameCode` / `create` a nepřepíše rozhodnutí člověka
- [x] položky, které ve snímku chybí, zůstanou s `present = false`
- [x] statistika a `used_in_period` respektují první převáděný rok
- [x] akce Schválit / Nepřevádět / Zrušit rozhodnutí / ruční cíl a hromadná schválení fungují
- [x] „založit v cíli“ vytvoří záznam cestou formuláře, při chybě validace položku nezmění, existující klíč jen namapuje
- [x] mapy a položky přežijí `ds-reset`
- [x] sekce „Import dat“ se objeví jen se zapnutým doplňkem a jen správci
- [x] fiskální rok má přirozený klíč
- [x] dokumentace podle U12, cílené PHPUnit testy prochází, hlavička tasku aktualizovaná

## Odchylky od zadání

- **cfgItem konektorů je `core.imports.connectors`**, ne
  `imports.core.connectors` (U1). `ImportsCoreModuleTest::testCoreDoesNotNameTheAddon`
  zakazuje řetězec `imports.core` v `src/`; neutrální id nechává pravidlo
  „jádro o doplňku neví“ bez výjimky.
- **Přirozený klíč fiskálního roku je `name`** (U10). `date_begin` klíčem
  být nemůže — definice tabulky typ `date` u `exchangeKey` odmítne. `name`
  je povinný a unikátní, takže vlastní sloupec `code` s generátorem
  a doplněním v `ds-upgrade` nebyl potřeba.
- **Cíl položky a výchozí cíl mapy je `select` s `allowCustom`**, ne lookup
  (U7, U9). Lookup jádra ukládá jen číselné id a pole mimo sloupce formulář
  zahazuje; cíl je text `@klíč`. Nabídka nese všechny záznamy cílové tabulky
  (strop 5 000), hledá se psaním. Lookup s přirozeným klíčem je změna jádra
  s vlastní issue.
- **Výběr prvního roku je skutečný select** (U4, otevřená otázka):
  formulář v PHP umí nabídku naplněnou za běhu.
- **Sloupce navíc proti U3:** `create_values` a `same_code_candidate` na
  položce (podklady návrhů z poslední obnovy — schválení „založit“ a návrat
  k návrhu fungují i bez snímku) a `period_from` na mapě (pro jaké období je
  statistika spočítaná; detail tak pozná, že se rok změnil a obnova
  neproběhla).
- **`stats.lastUseTotal`** (U2). Důvod návrhu „nepoužito“ chce datum
  posledního použití, ale `lastUse` je jen v období, kde položka použitá
  není.
- **Důvod návrhu heuristiky se neukládá** (U6). Viewer ho skládá
  z `proposed_by` a statistiky v jazyce uživatele; `reason` zůstává pro
  volný text AI.
- **Návrh AI obnova nepřepisuje** (U5). Zadání jmenuje jen `approved`
  a `proposed_by = user`; heuristika by jinak AI návrh při každé obnově
  zahodila.
- **Ruční akce „založit“ ve formuláři položky** položku neschválí — čeká na
  akci Schválit, která záznam v cíli teprve založí.
- **`ds-reset` je ověřený unit testem**, ne integračně (U11): deklarace
  `keepOnReset` v `ImportsCoreModuleTest` + `DsResetCommandTest`. Skutečný
  reset by smazal sdílený zdroj dat integračních testů — stejně jako
  u surové vrstvy.
- **Testovací SQL je v nových souborech** `tests/Fixtures/raw/converter.sql`
  a `converter-next.sql`, ne v `source.sql` (U11) — na jeho počtech řádků
  stojí testy baliče a `raw-load`.
- **Uživatelská dokumentace navíc:** agendy sekce Import dat v
  `help/co-shipard-umi.md` (vyžaduje kontrola katalogu) a oddíl v
  `help/co-dnes-nejde.md`.

## Otevřené otázky

- ~~Výběr prvního roku ve formuláři zdroje (U4)~~ — vyřešeno: select
  naplněný za běhu, viz Odchylky.
- **Sekce Import dat není ověřená v prohlížeči.** Viewery, detail, formuláře
  a uložení prošly v procesu přes controllery s kontextem správce
  (integrační testy); proklik v aplikaci zbývá na člověku.
- **Select cíle u účtové osnovy** ponese tisíc a víc položek. Když to bude
  v praxi pomalé, je řešením lookup s přirozeným klíčem v jádru.
