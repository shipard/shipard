# Doplněk Budovy — fáze 3: napojení na Místa (#174 D39–D46)

**Stav:** hotovo — 2026-11-30; ověřeno v prohlížeči na volném zdroji dat s doplňkem a ručním proklikem naostro 2026-11-30 (štítky ve stromu i seznamu, telefon, detail místa a záložka Smlouvy, překryv, virtuální kanceláře, Nastavení → Místa); #174 a #187 uzavřené, odložené body v #188

> Task pro Claude Code (5 commitů). Design: issue #174 (D39–D46), jádro
> #187 (D44). Navazuje na fázi 1 (`tasks/buildings-phase1.md`) a fázi 2
> (`tasks/buildings-phase2.md`). Místa dostanou štítek obsazenosti a záložku
> Smlouvy, typ smlouvy vlastnost „obsazuje místo“ a Místa přibudou i do
> sekce Budovy. Jen commit 1 sahá do jádra — obecně, bez zmínky o doplňku.

## Kontext

- **Body rozšíření UI** (#172, `docs/modules.md` kap. 5 → Pole
  `detailExtensions`, `formTabs` a `rowDecorators`):
  - `Core\Viewer\DetailExtension` — `tabs()` (taby ze sdílených typů
    obsahu, id prefixuje builder id modulu, taby modulů jsou před Přílohami)
    a `badges()` (`{label, style}`, styly jako `Badge.svelte`: `neutral`,
    `primary`, `success`, `warning`, `danger` a stavové); sběr
    `Detail\DetailExtensions::collect()`;
  - `Core\Viewer\RowDecorator` — `decorate($table, $rawRows, $context)` →
    `id → spany {text, class?, badge?}`, jedno volání na stránku;
    `RowDecorations::apply()` přidá spany na konec `t2`. **Jen layout
    seznam** — `ViewerController::treeRows()` dekorátory nevolá (komentář
    v `ViewerController::rows()`), proto #187;
  - vzor doplňku: `modules/economy/salesRegistration/src/Docs/`
    `DocSalesDetailExtension` a `DocSalesRowDecorator` (jeden dotaz na
    stránku, čtení přes přepsatelné metody pro testy).
- **Místa** (`docs/places.md`, `docs/viewer-tree.md`): `PlacesViewer` má
  strom jako výchozí layout; `renderTreeRow()` dává buňky `name` (s štítkem
  stavu jako spanem), `code`, `kind` — stromová buňka je první sloupec
  `getTreeOptions()['columns']` (`name`). `PlaceTree` — `subtreeIds()`
  (místo a všichni potomci), `children()`, `labelOf()`, `pathText()`.
  Tabulka podřízených v detailu cílí přes `$this->definition?->id`, takže
  funguje i pod jiným id vieweru. Frontend stromu kreslí spany buňky
  (`ViewerTree.svelte`, třídy `shpd-tree__span--{muted,primary,success,warning,danger}`,
  `badge` přes `SpanBadge`) na počítači i na telefonu.
- **Budovy po fázi 2:**
  - `ContractTypes` čte cfgItem `facility.buildings.contractTypes` jen přes
    vlastnosti (`icon`, `places`, `placeTypes`, `seedCode`, `order`);
  - `ContractDocument::warnAboutOverlaps()` / `findOverlaps()` — překryv
    mezi smlouvami `VALID_STATES` (V pořádku, V opravě) **bez ohledu na
    typ**; typ je na smlouvě denormalizovaný sloupec `type`;
  - `facility_buildings_contract_places` má index `idx_place`;
  - „dnes“ je přepsatelné `today()` = `date('Y-m-d')` (časová zóna zdroje
    dat je otevřená v #179); `ContractsViewer::validityText()`;
  - texty mimo viewer přes cfgItem `BuildingsViewerBase::LABELS_CFG_ITEM`
    (vzor `ContractsDisableCheck`, `ContractInvoicingSource::text()`);
  - `ContractsViewer::PLACES_VIEWER` = `base.places.places` (proklik
    z tabulky míst v detailu smlouvy).
- **Navigace:** `NavigationController` skrývá viewery uvedené
  v `settingsItems` podle **id vieweru**; tabulku `base_places_places`
  neskrývá (Místa jsou v `settingsItems` jako viewer). Katalog agend
  nápovědy (`scripts/help-index.py`, `nav_agendas()`) chce řádek
  v `help/co-shipard-umi.md` pro každý viewer s `navSection`.

## Rozhodnutí (#174, schválena 2026-11-30)

- **D39 — Rozsah.** Záložka Smlouvy a štítek v hlavičce detailu místa,
  štítek obsazenosti v řádku místa (strom i seznam), vlastnost typu
  „obsazuje místo“, štítky řádků ve stromu v jádru (D44), Místa v sekci
  Budovy (D45). Mimo: časová osa rezervací, filtr „jen volná místa“,
  proměnná `{místa}` v textu faktury.
- **D40 — Obsazenost.** Smlouva obsazuje místo, když typ má
  `occupiesPlaces: true` (všechny kromě virtuální kanceláře), stav je
  V pořádku nebo V opravě a dnešek je v platnosti (prázdné ukončení =
  neomezeně). Zahájení v budoucnu = „pronajato od“. Koncept neobsazuje.
- **D41 — Překryv jen mezi obsazujícími smlouvami** — obsazující musí být
  kontrolovaná smlouva i ta druhá; upravuje D22. Obsazenost i překryv čtou
  jednu společnou třídu.
- **D42 — Štítek** jen u místa přímo ve smlouvě (bez dědění nahoru ani
  dolů): „Pronajato“, „Pronajato od 1. 3. 2027“, „Pronajato 2×“ (varovně).
  Volné místo štítek nemá. Totéž v hlavičce detailu místa.
- **D43 — Záložka Smlouvy** — číslo, název, nájemce, místo, platnost, stav;
  klik otevře smlouvu. U místa s podřízenými i smlouvy podstromu. Pořadí:
  platné, budoucí, koncepty, ukončené a zrušené (ztlumeně); smazané ne. Bez
  smlouvy v podstromu záložka není.
- **D44 — Jádro: štítky řádků ve stromu** (#187) — kontrakt `RowDecorator`
  beze změny, jedno volání na celý strom (i předci v kontextu), spany na
  konec stromové buňky.
- **D45 — Místa v sekci Budovy** — viewer doplňku nad `PlacesViewer`;
  Nastavení → Místa beze změny, jádro se nemění.
- **D46 — Uzavření** — nápověda, README, `docs/features.md`; #174 zavře
  chat po ověření a odložené věci přesune do nové issue.

## Před implementací přečti

- `docs/modules.md` kap. 5 → Pole `detailExtensions`, `formTabs`
  a `rowDecorators`; §9 (doplňky, jádro o doplňku neví)
- `docs/viewer-tree.md` §3.3 (`ViewerController`), §6 (jak dát vieweru strom)
- `docs/frontend.md` → Formát řádku (span třídy), Formát detail panelu
- `docs/places.md`
- `modules/facility/buildings/README.md`
- `modules/economy/salesRegistration/src/Docs/DocSalesDetailExtension.php`
  a `DocSalesRowDecorator.php` (vzor)

## Kroky

### Commit 1 — jádro: štítky řádků z modulů ve stromu (#187, D44)

- `RowDecorations`: aplikace na buňku vedle aplikace na `t2` — např.
  `applyToTreeCell($extensions, $context, $rawRows, $rows, string $cellId)`.
  Smyčka přes registrace, `checked()` a převod hodnoty na seznam spanů
  (`spans()`) zůstanou společné; liší se jen cíl (`t2` vs.
  `cells[$cellId]`). Řádek bez štítku se nemění.
- `ViewerController::treeRows()`: po vykreslení uzlů zavolat dekorátory
  jednou pro celou odpověď — `$rawRows` = řádky všech uzlů v pořadí
  průchodu (vybrané i předci, `$node['row']`), `$cellId` = id prvního
  sloupce `$options['columns']`. Jen u vieweru s tabulkou; při `tooMany`
  se nevolá nic. Metoda potřebuje registr, spojení, konfiguraci a jazyk
  jako větev seznamu — upravit signaturu.
- Testy:
  - `ViewerControllerTreeTest` — spany na konci stromové buňky (i když
    buňka byla řetězec, `null` nebo seznam spanů), i u předka v kontextu;
    jedno volání dekorátoru na odpověď; `tooMany` dekorátor nevolá;
    výjimka dekorátoru = strom bez jeho štítků;
  - `ViewerControllerRowDecoratorsTest` — seznam beze změny.
- Dokumentace: docblock `RowDecorator` a `RowDecorations` (seznam i strom),
  `docs/modules.md` kap. 5 (tabulka polí a text u `rowDecorators`),
  `docs/viewer-tree.md` (§3.3 a nový odstavec „Štítky z modulů“ v §6),
  `docs/frontend.md` jen pokud tvrdí „jen layout list“, `CLAUDE.md` →
  Rozšíření UI cizí tabulky (věta o `rowDecorators`).
- Commit: `feat(viewer): štítky řádků z modulů i ve stromovém layoutu (#187)`.

### Commit 2 — obsazenost a překryv (D40, D41)

- `config/contractTypes.jsonc`: vlastnost `occupiesPlaces` (bool) u všech
  typů — `virtualOffice` `false`, ostatní `true`; popis v hlavičce souboru.
- `ContractTypes::occupiesPlaces(string $key): bool` — chybějící vlastnost
  i neznámý typ = `true` (chování fáze 1); `occupyingTypes(): list<string>`
  pro dotazy. Kód se nikdy neptá na klíč `virtualOffice`.
- Nová třída `PlaceOccupancy` (doplněk) nad spojením a `ContractTypes`:
  - `overlaps(array $placeIds, string $start, ?string $end, ?int $excludeId)`
    — dnešní dotaz `findOverlaps()` + `c.type IN occupyingTypes()`;
  - `states(array $placeIds, string $today): array<int, …>` — **jeden
    dotaz** pro všechna místa: obsazující typy, `VALID_STATES`, ukončení
    `NULL` nebo `>= today`; v PHP po místě počet platných dnes (zahájení
    `<= today`, prázdné zahájení = platí) a nejbližší budoucí zahájení;
    místo bez nálezu se ve výsledku neuvádí;
  - `label(…)` nebo malý hodnotový objekt — text a styl štítku podle D42:
    „Pronajato“ (span `primary`, štítek `primary`), „Pronajato od {datum}“
    (span `muted`, štítek `neutral`; nastane jen bez platné smlouvy),
    „Pronajato {count}×“ (span `warning`, štítek `warning`; dvě a víc
    platných). Datum přes `DisplayDate::date()` v jazyce kontextu, texty
    v `facility.buildings.viewerLabels` (`occupancy.*`, cs/en).
- `ContractDocument`: varování o překryvu jen když typ kontrolované smlouvy
  obsazuje (`occupiesPlaces`); `findOverlaps()` deleguje na
  `PlaceOccupancy::overlaps()` (zůstane přepsatelnou metodou pro testy);
  docblock třídy (bod „překryv (D7)“) doplnit o D41.
- Testy:
  - `ContractTypesTest` — `occupiesPlaces`, výchozí `true`, `occupyingTypes()`;
  - `ContractDocumentTest` — dvě virtuální kanceláře na stejné budově bez
    varování; typ Ostatní na budově proti virtuální kanceláři bez varování;
    dvě smlouvy Ostatní na stejném místě varování dál;
  - `PlaceOccupancyTest` — platná dnes, zahájení = dnes, ukončení = dnes,
    budoucí, ukončená datem, koncept, Ukončená / Zrušená / Smazaná, prázdné
    ukončení, dvě platné, virtuální kancelář se nepočítá, jeden dotaz.
- Commit: `feat(buildings): obsazenost míst a překryv jen mezi obsazujícími smlouvami (#174 D40, D41)`.

### Commit 3 — Místa: štítek a záložka Smlouvy (D42, D43)

- `PlaceOccupancyRowDecorator implements RowDecorator` — id z `$rawRows`,
  `PlaceOccupancy::states()` jedním dotazem, spany podle D42. Ve stromu
  skončí za štítkem stavu v buňce Název, v seznamu na konci `t2`.
- `PlaceContractsDetailExtension implements DetailExtension`:
  - `badges()` — štítek obsazenosti místa samotného (D42), jinak `[]`;
  - `tabs()` — id `contracts`, popisek „Smlouvy“. Podstrom
    `PlaceTree::subtreeIds()`, smlouvy s aspoň jedním místem podstromu
    ve všech stavech kromě Smazaná, nájemce z `base_persons_persons`.
    Žádná smlouva = `[]` (záložka není).
  - Tabulka (`type: table`): číslo (`link`), název, nájemce, **místo**
    (jen když má místo potomky — názvy míst smlouvy uvnitř podstromu přes
    `PlaceTree::labelOf()`, spojené čárkou), platnost (jako
    `ContractsViewer`), stav (text ze sady stavů
    `facility.buildings.docStates`, ne napevno). Řádek `_action`
    `open_detail` na viewer smluv (`facility.buildings.contracts` —
    konstanta, pokud chybí).
  - Pořadí (D43): 1. platné dnes (`VALID_STATES`, dnešek v platnosti),
    2. budoucí (`VALID_STATES`, zahájení po dnešku), 3. koncepty,
    4. ostatní — Ukončená, Zrušená a `VALID_STATES` s ukončením před
    dneškem — s `_class: muted`. Uvnitř skupiny zahájení, pak číslo.
    Virtuální kanceláře v záložce jsou (je to seznam smluv, ne obsazenost).
- `module.jsonc`: `detailExtensions` a `rowDecorators` nad
  `base_places_places`.
- Testy (nový `PlaceContractsTest` nebo `BuildingsViewersTest`): záložka
  chybí bez smluv; smlouvy podstromu u budovy, sloupec Místo jen
  s potomky; pořadí skupin a ztlumení; smazaná smlouva chybí; štítek
  hlavičky; dekorátor jedním dotazem na stránku i na strom.
  `BuildingsModuleTest::testCoreDoesNotNameTheAddon` dál zelený.
- Commit: `feat(buildings): obsazenost a smlouvy v detailu a stromu míst (#174 D42, D43)`.

### Commit 4 — Místa v sekci Budovy (D45)

- `module.jsonc` → `viewers`: `facility.buildings.places` — název „Místa“
  (cs/en), ikona `place-building`, tabulka `base_places_places`, třída
  `Shipard\Module\Base\Places\PlacesViewer`, `navSection` `buildings`,
  `navOrder` 20 (Smlouvy mají 10). Bez `settingsItems`.
- Ověřit, že registr vieweru i pravidla modulů (`ModuleKindRules`,
  `ModuleUiExtensionRules`, testy nad stromem) pustí viewer doplňku
  s třídou a tabulkou jádra. Když pravidlo vyžaduje třídu doplňku, stačí
  tenká `BuildingsPlacesViewer extends PlacesViewer` bez přepisů. Když
  nepustí ani to, **zastavit a zapsat do #174** — je to změna jádra.
- `ContractsViewer::PLACES_VIEWER` přepnout na `facility.buildings.places`
  (detail je tentýž, uživatel zůstane v kontextu Budov).
- Nápověda — katalog agend: řádek **Místa** v `help/co-shipard-umi.md`
  přepsat (s doplňkem Budovy i v menu Budovy → Místa, jinak Nastavení
  aplikace → Místa; strom, ne plochý seznam; štítek obsazenosti a záložka
  Smlouvy s doplňkem). `scripts/help-index.py` → `CATALOG_EXTRA_AGENDAS`:
  „Místa“ je teď agenda menu (`nav_agendas()` čte viewery všech modulů),
  položku odebrat, pokud `--check` projde i bez ní.
- Testy: deklarace vieweru v `BuildingsModuleTest`; navigace (Místa
  v sekci Budovy, v hlavní navigaci jen jednou, Nastavení → Místa beze
  změny), pokud na to existuje test, jinak ověřit přes API.
- Commit: `feat(buildings): Místa i v sekci Budovy (#174 D45)`.

### Commit 5 — nápověda, dokumentace, ověření (D46)

- Nová stránka `help/budovy/mista.md` (Místa a obsazenost, `modules:
  [facility.buildings]`) — Místa v sekci Budovy, štítky obsazenosti,
  záložka Smlouvy v detailu místa, virtuální kancelář místo neobsazuje
  a překryv nehlásí. Vlastní stránka, protože `help/budovy/smlouvy.md` už
  má přes 200 řádků (varování `help-index.py`); do ní jen věta o tom, že
  virtuální kancelář překryv nehlásí, a odkaz. Nová stránka potřebuje
  odkaz ze sloupce Návod v `help/co-shipard-umi.md` (řádek Místa
  z commitu 4) a `related` u souvisejících stránek.
- `help/budovy/nastaveni.md` — jen pokud popisuje vlastnosti typů.
- `help/mista/mista-a-druhy-mist.md` — krátký odstavec, co přidá doplněk
  Budovy (štítek, záložka), odkaz na smlouvy.
- `python3 scripts/help-index.py`.
- `modules/facility/buildings/README.md` — napojení na Místa (třídy,
  registrace, `occupiesPlaces`), oddíl Co přijde podle D46.
- `docs/features.md` — Budovy fáze 3.
- **Ruční ověření** na volném zdroji dat s doplňkem (ne `realCopy`):
  - Budovy → Místa: strom se štítky „Pronajato“, „Pronajato od …“
    a „Pronajato 2×“; volná místa a budova jen s virtuální kanceláří bez
    štítku; přepnutí na seznam — tytéž štítky; vybraný řádek čitelný;
  - detail místa: štítek v hlavičce, záložka Smlouvy (u budovy smlouvy
    podstromu se sloupcem Místo, pořadí, ztlumené ukončené), proklik do
    smlouvy; místo bez smluv záložku nemá;
  - dvě virtuální kanceláře na jedné budově se uloží i potvrdí bez
    varování; kancelář na obsazené místnosti varuje dál;
  - Nastavení → Místa funguje jako dřív (se štítky a záložkou);
  - telefon: strom se štítkem.
  Výsledek do #174 a #187.
- `**Stav:**` tohoto tasku, řádek tasku v tabulce Doplňky v
  `tasks/README.md` podle skutečnosti, `python3 scripts/tasks-index.py`. Issue #174
  nezavírat — zavře ji chat po ověření (D46).

## Hotovo když

- [x] dekorátory řádků fungují ve stromu (jedno volání na strom, spany ve
      stromové buňce), seznam beze změny, jádro doplněk nejmenuje (#187)
- [x] typ smlouvy má `occupiesPlaces`, virtuální kancelář místo neobsazuje
- [x] překryv hlásí jen dvojice obsazujících smluv
- [x] místo ve smlouvě má štítek podle D42 ve stromu, v seznamu
      i v hlavičce detailu; volné místo žádný
- [x] záložka Smlouvy podle D43, u místa bez smluv chybí
- [x] Místa v sekci Budovy, Nastavení → Místa beze změny
- [x] nápověda, katalog agend, README, `docs/features.md`, ruční ověření
      (průchod v prohlížeči na volném zdroji dat s doplňkem a ruční
      proklik 2026-11-30, výsledek v #174 a #187), `**Stav:**`

## Pasti

- **Jádro o doplňku neví.** Commit 1 je obecný — žádná zmínka o Budovách
  ani o Místech v `src/`; `BuildingsModuleTest::testCoreDoesNotNameTheAddon`.
- **Jeden dotaz na odpověď, ne na uzel.** Strom mívá stovky uzlů a dostává
  je dekorátor najednou, včetně předků v kontextu — štítek patří i jim.
- **`tooMany`** — strom nad stropem nemá řádky, dekorátor se nevolá.
- **D41 platí z obou stran.** Neobsazující kontrolovaná smlouva nehlásí
  nic; u obsazující dotaz vyřadí neobsazující druhé smlouvy podle
  denormalizovaného `type`. Chybějící `occupiesPlaces` = `true`.
- **„Dnes“ jen přes přepsatelnou metodu nebo parametr**, ne `CURDATE()` ani
  `date()` uvnitř dotazu — testy a časová zóna (#179).
- **Koncept místo neobsazuje, ale v záložce je**; smazaná smlouva není
  nikde. Smlouva V pořádku s ukončením v minulosti neobsazuje (ještě
  nemusí být Ukončená).
- **Dva viewery nad jednou tabulkou.** Dekorátor a rozšíření detailu jsou
  per tabulka, platí v Nastavení i v Budovách — na id vieweru se nic
  neptá. Paměť rozbalení stromu je per viewer, každý má svou.
- **Vzhled spanů ve stromu** jde přes třídy `shpd-tree__span--*`, v seznamu
  přes třídy řádku — ověřit `primary`, `muted` a `warning` v obou
  layoutech i ve vybraném řádku.
- **Žádná nová tabulka** — `tableId` se nepřiděluje.

## Odchylky od zadání (schválené při plánování, 2026-11-30)

- **Filtr typů `NOT IN`.** Dotazy obsazenosti a překryvu vyřazují
  neobsazující typy (`ContractTypes::nonOccupyingTypes()`), místo aby
  vybíraly obsazující (`occupyingTypes()` nevzniklo). S `IN` by smlouva
  typu mimo konfiguraci a běh bez konfigurace z obsazenosti vypadly, což
  odporuje pravidlu „neznámý typ = obsazuje“.
- **Ikona `place-building` u vieweru doplňku.** Test ikon doplňku
  (`BuildingsModuleTest`) zakazoval slovo „building“ v každé ikoně
  vieweru; hlídá ho teď jen u ikon, které doplněk zavádí, ne u ikony
  převzaté s viewerem jiného modulu.
- **Tenká třída `BuildingsPlacesViewer` nevznikla** — registr vieweru ani
  pravidla modulů viewer s třídou a tabulkou jádra neomezují.
- **Číslo i název jsou v záložce Smlouvy odkaz** — koncept číslo nemá
  a jen s odkazem na čísle by otevřít nešel (nalezeno při ověření).
- **`help/co-dnes-nejde.md`** — odstavec „U místa nevidíš jeho smlouvy“
  nahrazen tím, co zůstává mimo (filtr volných míst, obsazenost v čase).
- **Frontend se neměnil** — `ViewerTree.svelte` spany stromové buňky
  kreslil už před fází 3.
