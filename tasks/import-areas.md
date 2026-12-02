# Task: Převod — plán kroků, oblasti a Převést (etapa 3a)

**Stav:** hotovo — 2026-12-02, #185 D66–D68, D72, D75 (etapa 3a); ověřeno testy nad volným zdrojem dat s konektorem `testSystem` (`vlm9-y…`); průchod kroky na dev serveru 2026-12-02 nad zdrojem převodu `54dw-o…` (`realCopy`): jednorázová úprava položek, kroky 1–3 převedené a zamčené (2 roky, 69 účtů, 1 bankovní účet s původem, střediska nepřevádět); přestavbu po Začít znovu ověřil navazující `tasks/import-areas-locked-convert.md`

**Issue:** #185 (D30, D35, D41, D66–D68, D70–D72, D75, D77)

**Cíl:** Převod dostane plán:

- kroky jdou v pořadí a každý krok má **oblasti**,
- oblast má **způsob plnění** a zámek **Hotovo** (D67),
- do cíle zapisuje jen akce **Převést** (D68),
- Převést opakovaně srovná cíl s rozhodnutími podle původu záznamu
  (D70, D72).

V této etapě má plán tři kroky s oblastmi, které konektor dnes umí:
fiskální roky, účty, bankovní účty a střediska. Navíc se vynutí nejvýš
jeden otevřený zdroj převodu (D75).

Navazuje:

- **3b**: fiskální roky s měsíci ze zdroje a rozhodnutí odvozené
  z prvního roku,
- **3c**: úvodní nastavení ze zdroje,
- **3d**: Naplnit automaticky a Reset oblasti,
- **etapa 4**: stránka Převod dat.

Do té doby se plán ukazuje v detailu zdroje převodu.

## Před implementací přečti

- issue #185: D66–D72, D75, D77 a komentáře k etapám 1 a 2
- `docs/import-converter.md` (celý), `docs/table-definitions.md`
  § Původ záznamu
- `docs/modules.md`: `recordActions`, `detailExtensions`, konfigurační
  soubory a cfgItemy
- `tasks/import-lineage.md`, `tasks/import-conversion-mode.md`
- kód imports.core:
  - `Connector/MapDefinition.php`, `MapDefinitionRules.php`,
    `ImportConnectors.php`
  - `Maps/` — `EntryDecisions`, `TargetCreator`, `MapRefresher`,
    `MapStore`, `ProposalRules`, `SourceSetup`, `MapEntryDocument`
  - `Actions/` — `ApproveEntryAction`, `ApproveCreateAction`,
    `ApproveProposalsAction`, `SetupAction`, `ImportActionBase`
  - `Overview/` — `ConversionState`, `ConversionStatus`, `NextStep`,
    `MapCounts`
  - `Ui/SourcesViewer.php`, `Ui/LineageDetailExtension.php`,
    `Raw/RawRegistry.php` (`createSource()`)
  - `Reports/AccountBridgeBuilder.php`, `Bridge/BridgeComposer.php`
- jádro: `src/Core/Database/RecordLineage.php`, sada stavů
  `core.system.docStatesArchive`
- testovací konektor `tests/Fixtures/modules/test/importConnector/`
  a fixtury `tests/Fixtures/raw/converter*.sql`
- souběžný task v privátním repu: `shipard_old_import:tasks/connector-areas.md`

## Rozhodnutí k designu (potvrzená, #185)

- ✓ **D66** — Plán kroků deklaruje jádro: JSON v `imports.core` s kroky
  (`requires`), oblastmi a `requiresModules`. Bez potřebného modulu se
  krok ani oblast nezobrazí. Moduly kroky nepřidávají. Konektor připojuje
  mapy k oblastem.
- ✓ **D67** — Oblast je jednotka převodu. Má způsob (nerozhodnuto /
  nepřevádí se / ze zdroje podle mapy / ručně) a zámek Hotovo. Stav se
  dopočítává; uloženo je jen rozhodnutí a zámek.
- ✓ **D68** — Schválení položky mapy jen rozhoduje. Do cíle zapisuje až
  Převést. Nahrazuje D35, kde schválení rovnou zakládalo.
- ✓ **D72** — Převést znovu srovná řádky podle původu a id zůstanou.
  Zmizelý řádek se archivuje, nebo smaže, když na něj nic neodkazuje.
  V této etapě se jen archivuje.
- ✓ **D75** — Nejvýš jeden otevřený zdroj převodu na zdroj dat.
- ✓ **D71** — Řádek s původem patří převodníku, řádek bez původu lidem.
- ✓ **Upřesnění 2026-12-02** (zapíšou se do #185):
  1. Oblast = jedna cílová tabulka a nejvýš jedna mapa. Konektor ji
     připojí přes `MapDefinition::$area`. Plán obsahuje jen oblasti,
     které něco umí.
  2. Rozhodnutí oblastí patří cílovému zdroji dat (`imports_core_areas`,
     `keepOnReset`).
  3. Volitelné mapy z D41 zanikají. „Nepřevádí se“ u volitelné oblasti
     nastaví politiku mapy `skip`.
  4. Převést aplikuje jen schválená rozhodnutí. D30 platí jen pro
     převedená data.
  5. Převést znovu dělá totéž co Převést. Zmizelé řádky se archivují.
  6. Hotovo jde zamknout, až je oblast převedená. Odemknout jde jen
     tehdy, když žádná navazující oblast není zamčená.
  7. Fiskální roky se po položkách neschvalují (až 3b).

## Upřesnění pro implementaci

### U1 — Plán kroků

**Soubor:** `modules/imports/core/config/conversionPlan.jsonc`, cfgItem
`imports.core.conversionPlan`.

- **Krok:** `id`, `name` / `names` (cs, en), `order`, `requires` (id
  kroků), `areas`.
- **Oblast:**
  - `id`, `name` / `names`,
  - `table` — cílová tabulka, právě jedna,
  - `optional` — smí mít způsob „nepřevádí se“,
  - `requiresModules` — bez modulu se oblast nezobrazí; krok bez
    zobrazených oblastí také ne.

**Obsah v 3a:**

| Krok | `requires` | Oblasti |
|---|---|---|
| `setup` Úvodní nastavení | — | `fiscalYears` (`economy_codebooks_fiscal_years`) |
| `chart` Účetní rozvrh | `setup` | `accounts` (`economy_accounting_accounts`) |
| `codebooks` Číselníky | `chart` | `bankAccounts` (`economy_codebooks_bank_accounts`), `costCenters` (`economy_codebooks_cost_centers`, volitelná) |

Krok `setup` je hotový, až je navíc zvolený první převáděný rok (akce
Úvodní nastavení).

**Kontrola plánu** (test nad cfgItemem a služba, která plán čte):

- id kroků a oblastí jsou jedinečná,
- tabulka existuje, má `exchangeKey` a původ (`RecordLineage::has()`),
- `requires` míří jen na existující kroky a netvoří cyklus,
- oblast je nejvýš v jednom kroku.

### U2 — Mapy a oblasti

- **`MapDefinition::$area`** (`?string`, výchozí id mapy).
  `MapDefinitionRules` hlídá:
  - oblast je v plánu,
  - `table` oblasti = `targetTable` mapy,
  - konektor má na oblast nejvýš jednu mapu.

  Porušení zastaví obnovu map jako dnes.
- **`MapDefinition::$optional` se ruší**; volitelnost je v plánu.
  - Testovací konektor upravit.
  - Konektor starého Shipardu upraví souběžný privátní task
    `connector-areas.md`. Bez něj konektor po tomto kroku spadne na
    neznámém pojmenovaném parametru, takže se pouští spolu.

### U3 — Evidence oblastí `imports_core_areas`

**Sloupce:**

- `area` — id oblasti, unikátní,
- `mode` — `undecided` | `skip` | `source` | `manual` (cfgItem
  `imports.core.areaModes`),
- `locked`,
- `mode_by`, `mode_at`, `locked_by`, `locked_at`,
- `converted_at` — poslední úspěšné Převést.

**Vlastnosti tabulky:**

- `systemManaged`, `adminOnly`, `keepOnReset` (rozhodnutí přežijí
  Začít znovu).
- Sloupec zdroje převodu nemá (upřesnění 2).
- Zapisuje jen `Areas\AreaStore`:
  - chybějící řádky z plánu doplní s `undecided`,
  - řádek oblasti, která z plánu zmizela, zůstane a jen se nezobrazuje.

**Způsoby:**

- `source` — jen když otevřený zdroj převodu má mapu oblasti,
- `skip` — jen u volitelné oblasti. Přechod na `skip` nastaví politiku
  mapy na `skip`, odchod ze `skip` vrátí výchozí politiku konektoru.
  Logika se přesune sem ze `SourceSetup`,
- `manual` — tabulku plní lidé a převodník do ní nezapisuje (Naplnit
  automaticky přijde v 3d),
- způsob jde změnit jen u nezamčené oblasti.

### U4 — Plán převodu oblasti a stavy

**`Areas\AreaDiff`** spočítá bez zápisu, co by Převést udělalo s oblastí
ve způsobu `source`. Cílový řádek se s položkou páruje podle původu:
`source_kind` = `import.<druh zdroje>`, `source_ref` = `source_key`
položky (D70).

| Skupina | Co do ní patří |
|---|---|
| k rozhodnutí | položka ve snímku (`present = 1`) bez schváleného rozhodnutí |
| založit | schválené „založit“, k němuž v cíli není řádek s původem |
| aktualizovat | schválené „založit“, jehož řádek se liší ve sloupcích z `create_values` (mimo přirozený klíč) |
| archivovat | řádek s původem, jehož položka už není schválené „založit“ nebo ve snímku chybí, a řádek není archivovaný |
| obnovit | archivovaný řádek s původem, jehož položka je znovu schválené „založit“ |
| konflikt | schválené „založit“, pro které v cíli existuje řádek se stejným přirozeným klíčem **bez původu** (patří lidem, D71) |
| beze změny | ostatní |

Každá oblast se počítá jedním dotazem na řádky s původem v cílové tabulce
a jedním na položky mapy. Změřit na mapě účtů (666 položek).

**Stav oblasti** (`Areas\AreaState`):

- `undecided`: způsob není zvolený,
- `stale`: mapa oblasti není aktuální (stejné pravidlo jako dnes
  v přehledu). Převést ani Hotovo nejdou, nejdřív Obnovit mapy,
- `toDecide`: jsou položky k rozhodnutí,
- `toConvert`: plán převodu není prázdný, nebo má konflikty,
- `ready`: převedeno a jde zamknout,
- `done`: zamčeno.

`skip` a `manual` jsou rovnou `ready`.

**Stav kroku:**

- `locked` (šedý), dokud některý krok z `requires` není hotový,
- jinak nejhorší stav jeho oblastí,
- `done`, když jsou všechny oblasti `done` (u `setup` navíc zvolený první
  rok).

### U5 — Převést (`Areas\AreaConverter`)

- **Jedna akce pro obojí.** Popisek je „Převést“, a „Převést znovu“, když
  už oblast někdy převedená byla (`converted_at`). Obojí srovná cíl
  s plánem převodu oblasti (upřesnění 5).
- **Podmínky:**
  - oblast je ve způsobu `source` a není zamčená,
  - mapa je aktuální,
  - krok je odemčený.

  Neschválené položky se nepřevádějí (upřesnění 4).
- **Provedení:** jedna transakce na oblast, cestou Document třídy cílové
  tabulky (D35). `TargetCreator` se stane součástí konvertoru.
  - **založit:** hodnoty z `create_values` a původ,
  - **aktualizovat:** jen rozdílné sloupce z `create_values`, nikdy
    přirozený klíč. Jiný klíč u téže položky je nález a řádek se nemění,
  - **archivovat / obnovit:** přechod stavu podle sady stavů tabulky.
    Tabulka bez archivace je nález,
  - **konflikt:** nic se nezakládá. Nález radí převést položku na
    existující záznam, nebo záznam smazat,
  - chyba validace kteréhokoli řádku vrátí celou oblast a výsledek ukáže
    nálezy.
- **Výsledek:** počty (založeno, aktualizováno, archivováno, obnoveno,
  beze změny) a nálezy. Úspěch nastaví `converted_at`.
- **Převést vše** na zdroji převodu:
  - projde oblasti `source` v odemčených krocích v pořadí plánu,
  - zamčené oblasti a zamčené kroky přeskočí,
  - každá oblast má vlastní transakci, chyba jedné ostatní nezastaví.
- **Běží synchronně.** Oblasti nastavení jsou malé; úloha na pozadí
  přijde s osobami a doklady.
- **CLI:** `shpd-ds import-convert <kód> [--area=<id>] [--dry-run]`.
  `--dry-run` vypíše plán převodu bez zápisu.

### U6 — Schválení už nezakládá (D68)

- `EntryDecisions::approve()` u „založit“ položku jen schválí a v cíli
  nic nevytvoří. Totéž platí pro `ApproveCreateAction`, hromadná
  schválení a formulář položky.
- Schválené „založit“ **zůstává `action = create`** (dnes se přepíná na
  `map`). `target_ref` se nevyplňuje, cíl se dohledá podle původu.
- **Čtenáři položek** (můstek účtů, přehled, viewer, filtry, záložka
  Převod): schválené „založit“ s řádkem s původem je převedené a název
  se bere z cíle. Bez řádku má položka dovětek „(založí se)“.
- **Jednorázová úprava při obnově map.** Položka `action = map`,
  `state = approved`, `proposed_by = create` vznikla dřívějším schválením
  „založit“. Vrátí se na schválené `create` a `target_ref` se vymaže. Po
  etapě 3a jde úprava smazat (poznámka v kódu).

### U7 — Zámek Hotovo

- **Hotovo** na oblasti jde jen ve stavu `ready`. Zapíše `locked`, kdo
  a kdy.
- **Odemknout** jde jen tehdy, když žádná oblast v krocích, které na kroku
  této oblasti přímo nebo nepřímo závisí, není zamčená. Jinak chyba
  s jejich výčtem.
- **Zamčená oblast:**
  - nemění se způsob a nepřevádí se,
  - položky její mapy jdou jen číst — akce položek se nenabízejí
    a formulář změnu odmítne.
- **Nový snímek u zamčené oblasti:** obnova map smí přinést nové
  položky. Oblast zůstane `done`, ale přehled ukáže upozornění „ve snímku
  jsou nové hodnoty — odemkni oblast a rozhodni je“.

### U8 — Jeden otevřený zdroj převodu (D75)

- `RawRegistry::createSource()` odmítne založit zdroj, když ve zdroji dat
  je jiný otevřený zdroj převodu. Srozumitelná hláška pro `raw-load`,
  `raw-source set` i `raw-fetch`.
- Kód pro více otevřených zdrojů (můstek, stavový řádek) smí zůstat.
  Testy, které zakládají víc otevřených zdrojů, upravit tak, aby
  ostatní zdroje zamkly.

### U9 — Zobrazení v 3a

Vše skládá server, bez vlastního Svelte (stránka Převod dat je
etapa 4).

- **Úvodní nastavení:** bez zaškrtávátek volitelných map, jen první rok.
- **Detail zdroje převodu, nový tab „Kroky“:**
  - kroky v pořadí se stavem,
  - u oblastí způsob, stav a počty (k rozhodnutí, založit, aktualizovat,
    archivovat, konflikty), kdy byla oblast převedená a kdo ji zamkl,
  - odkaz na oblast.
- **Viewer `imports.core.areas` (Oblasti převodu)** s detailem:
  - plán převodu oblasti: počty a prvních několik řádků každé skupiny,
  - odkaz na položky mapy (filtr na mapu),
  - akce Způsob (dialog), Převést, Hotovo a Odemknout.
- **Akce Převést vše** na zdroji převodu.
- **Další krok** (`ConversionState::nextStep()`):
  - za dnešními pravidly (snímek, konektor, první rok, obnova map) přijde
    první odemčený nedokončený krok a jeho první nedokončená oblast,
  - s konkrétní radou: „Účetní rozvrh — Účty: rozhodnout 597 položek“,
    „… Převést“, „… označit Hotovo“, „… zvolit způsob“,
  - nahradí dnešní pravidlo „položky čekají na rozhodnutí“ napříč mapami.
- **Mapy a položky map** zůstávají jako dnes (budoucí Podrobnosti).
  Položka mapy ukáže svou oblast a jestli je zamčená.

### U10 — Dokumentace a nápověda

- `docs/import-converter.md`:
  - nové kapitoly Plán převodu, Oblasti a Převést,
  - § Založit v cíli přepsat podle D68,
  - § Úvodní nastavení bez volitelných map,
  - § Další krok.
- `docs/cli.md` (`import-convert`), `docs/raw-layer.md` (D75), README
  modulu.
- Nápověda v `help/import-dat/`: kroky a oblasti, Převést, Hotovo;
  upravit dotčené stávající stránky. Pak `python3 scripts/help-index.py`.

## Mimo rozsah

- fiskální roky s měsíci a rozhodnutí odvozená z prvního roku (3b)
- úvodní nastavení ze zdroje, vrstva C a vlastní Osoba (3c)
- Naplnit automaticky a Reset oblasti (3d), stránka Převod dat (etapa 4)
- osoby, položky a doklady
- převzetí existujícího záznamu bez původu do správy převodníku
- mazání neodkazovaných řádků (zatím jen archivace)
- Převést jako úloha na pozadí

## Kroky (commit strategie)

1. Plán kroků a jeho kontrola (U1) + testy.
2. `MapDefinition::$area`, zrušení `$optional`, testovací konektor (U2)
   + testy. Souběžně privátní `connector-areas.md`.
3. Evidence oblastí a způsoby, přesun politiky `skip` ze `SourceSetup`
   (U3) + testy.
4. `AreaDiff` a stavy (U4) + testy.
5. D68: schválení nezakládá, čtenáři položek, jednorázová úprava položek
   (U6) + testy.
6. `AreaConverter`, Převést a Převést vše, `import-convert` (U5) + testy.
7. Hotovo, Odemknout a zámek položek (U7) + testy.
8. D75 (U8) + testy.
9. Zobrazení a Další krok (U9) + testy.
10. Dokumentace a nápověda (U10), `python3 scripts/tasks-index.py`, stav
    tasku.

## Testy

**Unit:**

- kontrola plánu (U1), pravidla map s oblastmi (U2),
- přechody způsobů včetně politiky `skip`,
- `AreaDiff` pro všechny skupiny,
- stavy oblastí a kroků, odvozený `locked` kroku,
- pravidla Odemknout, další krok v nových stavech.

**Integrační** (zdroj dat `free`, testovací konektor):

- **Celý průchod:**
  1. úvodní nastavení,
  2. oblast bez mapy ve způsobu `manual` → Hotovo → odemkne se krok 2,
  3. účty: schválit → Převést (řádky s původem) → Hotovo,
  4. číselníky: střediska `skip` (politika mapy `skip`), bankovní účty
     Převést → Hotovo.
- **Převést znovu po změně ve snímku:** druhý snímek se změněným popisem
  a zmizelou hodnotou → aktualizace a archivace, id zůstanou. Hodnota se
  vrátí → obnova z archivu.
- **Konflikt** s existujícím záznamem bez původu: nic se nezaloží, nález.
- **Chyba validace** jednoho řádku vrátí celou oblast.
- **Schválení nezakládá** a schválené „založit“ zůstává `create`.
  Jednorázová úprava starých položek.
- **Zámky:** Odemknout s navazující zamčenou oblastí se odmítne; položky
  zamčené oblasti nejdou měnit.
- **D75:** druhý otevřený zdroj se odmítne.
- **Můstek účtů** se schváleným „založit“ před Převést a po něm.
- **`import-convert --dry-run`** nic nezapíše.

## Ověření na dev serveru

Dělá člověk, protože jde o zápisy do zdroje `realCopy` `54dw-o…`:

1. **Krok 1:** Úvodní nastavení (rok), Fiskální roky ve způsobu ze
   zdroje, schválit, Převést, Hotovo. Roky zatím vzniknou bez měsíců,
   doplní je Převést znovu po 3b.
2. **Krok 2:** Účty — rozhodnout, Převést, Hotovo.
3. **Krok 3:** Střediska nepřevádět, bankovní účty Převést a Hotovo.
4. **Kontrola:** detail záznamu má záložku Převod, můstek účtů sedí,
   Začít znovu a pak Převést vše postaví stejný stav.

## Hotovo když

- [x] plán kroků v JSON s kontrolou a oblasti připojené přes mapy
- [x] evidence oblastí se způsoby a zámkem, dopočítaný stav oblastí
  a kroků
- [x] schválení nezakládá; Převést a Převést znovu srovnají cíl podle
  původu (založit, aktualizovat, archivovat, obnovit, konflikt)
- [x] Hotovo a Odemknout podle pravidel, položky zamčené oblasti jen ke
  čtení
- [x] nejvýš jeden otevřený zdroj převodu
- [x] tab Kroky, viewer oblastí, Převést vše a Další krok podle plánu
- [x] testy prochází, dokumentace, nápověda a hlavička tasku aktualizované
- [x] ověření na dev serveru (člověk)
