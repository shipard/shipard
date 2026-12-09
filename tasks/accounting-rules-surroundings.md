# Task: Pravidla účtování — záložka Účtování na kartách, upozornění a hromadné přeúčtování (#197 etapa 2b)

**Stav:** hotovo — #197 etapa 2b (2026-12-09): sdílený typ obsahu `actions`, záložka Účtování na kartě položky, druhu položky a druhu dokladu, tři upozornění na pravidla, `accounting-reaccount` a akce Přeúčtovat doklady na pravidle s výsledkem v detailu, dokumentace a nápověda

**Issue:** #197 (D5, D8, D9, U17–U24)

**Cíl:** Doplnit kolem pravidel účtování (etapa 2a) to, co uživatel potřebuje
v běžné práci:

- **záložka Účtování** na kartě položky, druhu položky a druhu dokladu —
  pravidla, která se záznamu týkají, a tlačítko **Přidat pravidlo**,
- **sdílený typ obsahu `actions`** — řada tlačítek v obsahu detailu, stránky
  modulu a dalších hostitelů (U21); záložka Účtování je první použití,
- **tři upozornění** — chybějící výchozí pravidlo syntetiky, neplatné
  pravidlo, pravidlo mimo saldokonto,
- **hromadné přeúčtování** — příkaz `accounting-reaccount` a akce
  **Přeúčtovat doklady** na pravidle, která ho spustí na pozadí.

**Předpoklad:** `tasks/accounting-rules-core.md`, `tasks/accounting-rules-fixes.md` (hotovo).

## Před implementací přečti

- #197 — D5, D8, D9, U17–U24
- `docs/accounting.md` § 5a (pravidla účtování), § 9 (Zaúčtování, přeúčtování,
  zámky dokladu)
- `docs/modules.md` — pole `detailExtensions` a `recordActions`
- `docs/frontend.md` — Formát detail panelu (typy obsahu, buňka-odkaz
  `_action`), Akce detailu, Sdílený spouštěč akcí (`ActionHost`)
- `docs/alerts.md` — `alertChecks`, `AlertFinding`, `actions`
- `docs/cli.md` — `doc-reaccount`
- kód:
  - jádro: `src/Core/Viewer/Detail/DetailContent.php` (`TYPES`,
    `SHARED_TYPES`), `src/Core/Viewer/DetailExtension.php`,
    `src/Core/RecordAction/`, `src/Core/Process/DetachedProcess.php`,
    `src/Core/Module/AddonChangeSpawner.php` (vzor spuštění `shpd-ds` na pozadí),
    `src/Core/Alerts/`
  - frontend: `components/content/ContentBlock.svelte`,
    `components/viewer/ViewerDetail.svelte` (`handleAction`, tlačítka
    hlavičky detailu), `components/viewer/Viewer.svelte`
    (`openFormFromAction`), `components/actions/`, `components/page/`
  - economy.accounting: `module.jsonc`, `AccountingRuleDocument.php`,
    `AccountingRulesViewer.php`, `RuleDescription` (`src/Core/Accounting/`),
    `AccountingRules.php` (`resolve()`, `firstMaskForCategory()`),
    `Command/DocReaccountCommand.php`, `AccountingController.php`
    (`reaccount`), `Checks/AccountingErrorsCheck.php`
  - economy.accbal: `module.jsonc`, `tables/economy_accbal_balance_accounts.jsonc`
    (prefix `account_number`), `LedgerGenerator.php` (pokrytí účtu prefixem)
  - vzory: `facility/buildings` `PlaceContractsDetailExtension`,
    `economy/workOrders` `recordActions`, `imports/core` `JobSpawner`
  - testy: `tests/Unit/Core/Viewer/DetailContractTest.php`,
    `TableViewerDetailExtensionsTest.php`, `TableViewerRecordActionsTest.php`,
    `frontend/tests/Unit/detailContent.test.mjs`, `actionDispatch.test.mjs`,
    `tests/Integration/Accounting/AccountingRulesEngineTest.php`

## Rozhodnutí k designu (potvrzená 2026-12-09, #197)

- **U20** — záložka Účtování: druh položky a druh dokladu ukážou pravidla
  s tímto druhem; položka svá pravidla a pod nimi pravidla svého druhu.
  Řádek = věta pravidla, platnost, stav; klik pravidlo otevře. Účetní
  položka místo tabulky ukáže větu, že se účtuje na účet položky. Přidat
  pravidlo otevře formulář s předvyplněnou podmínkou, u druhu dokladu
  i se syntetikou saldokonta pro typ dokladu podle předpisu.
- **U21** — nový sdílený typ obsahu `actions` (řada tlačítek s běžnými
  akcemi), univerzální.
- **U22** — upozornění: Chybí výchozí pravidlo (info, na syntetiku),
  Neplatné pravidlo (warning, na pravidlo), Pravidlo mimo saldokonto
  (`economy.accbal`, warning, na pravidlo).
- **U23** — `accounting-reaccount`: období, syntetika, pravidlo, typ
  dokladu, číselná řada; jen doklady V pořádku; zamčené přeskočí; jeden běh
  na zdroj dat.
- **U24** — akce Přeúčtovat doklady na pravidle: ve všech stavech, potvrzení
  s počtem dokladů, běh na pozadí, výsledek posledního běhu na pravidle.

## Co je potřeba udělat

### 1. Sdílený typ obsahu `actions` (U21)

- **Kontrakt:** blok `{type: "actions", items: [akce…]}`, akce má tvar akce
  detailu `{id, label, kind, target?, variant?, icon?, confirm?}`. Druhy:
  `open_form`, `open_detail`, `open_viewer`, `open_panel`, `open_report`,
  `open_page`, `record_action`. Typ přidat do `DetailContent::TYPES`
  i `SHARED_TYPES`; blok skládá jedna pomocná funkce v jádře (např.
  `Core\Viewer\Detail\ActionsContent::block()`), která hlídá tvar
  (neprázdné `id` a `label`, známý `kind`, `variant` z variant tlačítek
  detailu) — chyba tvaru je výjimka jako u ostatních pomocníků obsahu.
- **Frontend:** `ContentBlock` vykreslí řadu tlačítek `ui/Button` (výchozí
  varianta `secondary`, ikona přes `resolveIcon`, zalomení na úzké šířce,
  mezery tokeny); klik volá `onAction(akce)`. **Hostitel bez `onAction`**
  (prvek `content` ve formuláři, read-only náhled) blok nevykreslí —
  stejné pravidlo jako buňka-odkaz tabulky. Potvrzení (`confirm`), běžící
  akce a chyby řeší hostitel stejně jako u tlačítek hlavičky detailu
  (`ViewerDetail.handleAction`, `ActionHost` na stránce modulu); druh,
  který hostitel neumí (stránka modulu a `open_form`), nevyvolá nic
  a zaloguje se do konzole jako dnes.
- Testy: `DetailContractTest` (typ ve sdílených typech, tvar bloku,
  odmítnutý tvar), test pomocné funkce, frontendový test vykreslení
  (s hostitelem a bez něj), pokud ho `ContentBlock` testy mají.

Commit: `feat(viewer): sdílený typ obsahu actions — tlačítka v obsahu (#197 U21)`

### 2. Záložka Účtování na kartách (D8, U20)

- **`AccountingDetailExtension`** v economy.accounting, registrovaná
  v `detailExtensions` pro `economy_items`, `economy_items_kinds`
  a `docs_core_kinds`; tab `accounting` „Účtování“ / „Accounting“ (texty
  z katalogu modulu, cs + en).
- **Obsah** (`composite`):
  - tabulka pravidel: Pravidlo (věta z `RuleDescription`, buňka-odkaz
    `open_form` v režimu `edit` na pravidlo), Platnost, Stav; pravidla
    v živých stavech, archivovaná jako tlumené řádky (`_class: muted`),
    koš ne; řazení syntetika, věta,
  - **položka:** pravidla s touto položkou, pod mezititulkem pravidla jejího
    druhu („Pravidla druhu položky …“); **účetní položka** (typ účetní
    položka) místo tabulek nápověda „Účetní položka se účtuje na účet
    položky — pravidla účtování se jí netýkají.“ a bez tlačítka,
  - **druh položky / druh dokladu:** pravidla s tímto druhem,
  - prázdný stav: `empty` s textem z katalogu,
  - blok `actions`: **Přidat pravidlo** — `open_form`, režim `create`,
    `preset` s podmínkou záznamu (`item` / `item_kind` / `doc_kind`).
- **Syntetika pro druh dokladu:** z účinného předpisu
  (`AccountingRules::resolve()`) — dokument typu dokladu druhu, první krok
  `src: head` s `partnerSrc: balance`, `firstMaskForCategory()` jeho
  kategorie, první tři znaky (faktura vydaná → 311, přijatá → 321); bez
  takového kroku `preset` syntetiku nenese.
- Po uložení pravidla z karty se detail karty obnoví a pravidlo v záložce
  je (ověřit; když `openFormFromAction` pro cizí tabulku detail
  neobnovuje, doplnit obnovu detailu).
- Testy: obsah tabu pro všechny tři tabulky (položka s pravidly druhu,
  účetní položka, prázdný stav, archivované pravidlo, `preset`
  se syntetikou u druhu dokladu), kontrakt obsahu (jen sdílené typy).

Commit: `feat(accounting): záložka Účtování na kartě položky, druhu položky a druhu dokladu (#197 D8, U20)`

### 3. Upozornění (D5, D9, U18, U22)

- **`economy.accounting.rules_default_missing`** („Chybí výchozí pravidlo
  účtování“, severity `info`, `navSection: accounting`), jeden nález na
  syntetiku (`findingKey` = číslo syntetiky):
  - syntetiky z účinného předpisu: kroky `src: rows` / `head` s `cat`
    a bez `accountSrc` (D2) → všechny záznamy `accounts` té kategorie →
    první maska → první tři znaky; syntetika musí v rozvrhu existovat,
  - nález, když má syntetika **víc než jednu aktivní analytiku** (úroveň 4,
    stav 10 / 40 / 80, platná k dnešku) a **žádné pravidlo bez podmínek**
    v živém stavu platné k dnešku,
  - text: počet analytik a na kterou se dnes účtuje (první podle masky);
    akce `open_form` `create` s `preset {synthetic}`.
- **`economy.accounting.rules_invalid`** („Neplatné pravidlo účtování“,
  `warning`), nález na pravidlo (`findingKey` = id): živé pravidlo, jehož
  cíl není v živém stavu nebo k dnešku neplatí (`valid_to` < dnes) zatímco
  pravidlo platí dál, syntetika v rozvrhu chybí, nebo hodnota podmínky
  chybí či je v koši. Kontroly odkazů sdílet s
  `AccountingRuleDocument` (jedna metoda pro validaci i check), ne
  kopírovat. Akce `open_form` `edit` na pravidlo.
- **`economy.accbal.rules_outside_balance`** („Pravidlo účtování mimo
  saldokonto“, `warning`, v modulu economy.accbal), nález na pravidlo:
  živé pravidlo, jehož syntetiku pokrývá živý účet saldokonta (prefix
  `account_number` je začátkem syntetiky nebo syntetikou začíná) a jehož
  cílový účet nepokrývá žádný živý účet saldokonta (`str_starts_with`
  jako `LedgerGenerator`). Akce `open_form` `edit` na pravidlo.
- Texty cs / en; testy každého checku (nález, žádný nález, `findingKey`,
  akce).

Commit: `feat(accounting): upozornění na pravidla účtování (#197 D5, D9, U22)`

### 4. Hromadné přeúčtování (U17, U23, U24)

- **Společné jádro přeúčtování** v economy.accounting (např.
  `Reaccounting`): sestavení `AccountingEngine` s contributory a událostmi
  deníku a kontrola zámků dokladu (`DocumentLockRegistry`) na jednom
  místě — použije ho `doc-reaccount` i nový příkaz (chování
  `doc-reaccount` beze změny).
- **Příkaz `shpd-ds accounting-reaccount`** (`commands` v module.jsonc):
  - volby `--from=YYYY-MM-DD`, `--to=YYYY-MM-DD`, `--synthetic=NNN`,
    `--rule=<id>`, `--doc-type=<typ>` a `--series=<id>` (obě opakovatelné),
    `--dry-run`, `--verbose`; aspoň jeden filtr povinný; `--rule`
    a `--synthetic` spolu ne,
  - `--rule` = syntetika pravidla a jeho platnost (průnik s `--from` /
    `--to`), v jakémkoli stavu pravidla,
  - kandidáti: `docs_core_heads` ve stavu 40 s účetním datem v období,
    typem a řadou podle filtrů; se syntetikou jen doklady, jejichž deník
    má řádek s `account_number` začínajícím syntetikou, s `account_rule`
    pravidla té syntetiky nebo na cílovém účtu pravidla té syntetiky
    (pravidla v jakémkoli stavu — zachytí i odchod z pravidla, 315 → 311),
  - zamčený doklad přeskočí (bez `--force`), výjimka u jednoho dokladu se
    zaloguje a běh pokračuje,
  - **jeden běh na zdroj dat:** pojmenovaný zámek databáze
    (`GET_LOCK(CONCAT(DATABASE(), '.accounting-reaccount'), 0)`, vzor
    `DocumentApplier`); obsazený zámek = chyba „Přeúčtování už běží“,
  - výstup: počet kandidátů, přeúčtovaných, s chybou zaúčtování,
    přeskočených zamčených a selhaných; `--verbose` čísla dokladů;
    `--dry-run` jen kandidáty a zamčené,
  - s `--rule` zapíše začátek, konec a výsledek běhu na pravidlo.
- **Sloupce pravidla** (mimo formulář a mimo kontrolu duplicity a U19):
  `reaccount_started_at`, `reaccount_finished_at` (datetime),
  `reaccount_result` (json s počty). Zapisuje je příkaz a akce přímým
  UPDATE, ne přes dokument.
- **Akce `reaccount` na pravidle** (`recordActions`, tabulka pravidel):
  - `available()` — ve všech stavech pravidla, ne když běží hromadné
    přeúčtování (zámek obsazený),
  - `describe()` — „Přeúčtovat doklady“, potvrzení s počtem kandidátů
    a obdobím („Přeúčtovat 128 dokladů V pořádku se syntetikou 602 od
    1. 1. 2026? Zamčené doklady se přeskočí.“); bez kandidátů text, že
    není co přeúčtovat,
  - `execute()` — zapíše začátek na pravidlo a spustí na pozadí
    `accounting-reaccount --rule=<id>` (`DetachedProcess`,
    `BinPaths::shpdDsCommand()`, adresář zdroje dat, log
    `accounting-reaccount.log` vedle logu aplikace — vzor
    `AddonChangeSpawner`); nespuštěný proces = varování a výsledek
    „nespuštěno“ na pravidle,
  - zpráva „Přeúčtování běží na pozadí, výsledek uvidíš v detailu pravidla.“
- **Detail pravidla:** skupina Poslední přeúčtování — začátek a konec,
  počty; „běží“ (začátek bez konce a zámek obsazený), „nedokončeno“
  (začátek bez konce a zámek volný).
- Testy: výběr kandidátů (syntetika, odchod z pravidla, typ, řada, období,
  pravidlo), přeskočení zamčeného dokladu, `--dry-run`, obsazený zámek,
  zápis výsledku na pravidlo, akce (dostupnost, popis, spuštění se
  šví pro proces).

Commit: `feat(accounting): hromadné přeúčtování a akce Přeúčtovat doklady na pravidle (#197 U17, U23, U24)`

### 5. Dokumentace a nápověda

- `docs/frontend.md` — typ obsahu `actions` (tabulka typů, hostitelé),
  `docs/design-system.md`, pokud řada tlačítek v obsahu potřebuje pravidlo
  rozložení
- `docs/accounting.md` § 5a — záložka Účtování, upozornění, hromadné
  přeúčtování; § 9 odkaz na `accounting-reaccount`
- `docs/cli.md` — `accounting-reaccount`
- `docs/modules.md` — jen pokud se mění tvar `detailExtensions` nebo
  `recordActions` (nemělo by)
- nápověda: `help/uctarna/pravidla-uctovani.md` (záložka Účtování na
  kartách, upozornění, Přeúčtovat doklady; odstavec „Změna pravidla se
  starých zápisů sama netýká“ přepsat), `help/uctarna/druhy-dokladu.md`
  (odkaz na záložku Účtování)
- `CLAUDE.md` — řádek `docs/accounting.md`, pokud se popis mění
- `**Stav:**`, `python3 scripts/tasks-index.py`

Commit: `docs(accounting): záložka Účtování, upozornění a hromadné přeúčtování (#197 etapa 2b)`

## Mimo rozsah

- přeúčtování uzamčených období (`--with-locked`) s kontrolou obratů
  MD/DAL a zaúčtování DPH — později (#197 U23)
- hostitel akcí ve formuláři (prvek `content`) a `open_form` na stránce
  modulu — blok `actions` tam zatím nic nevykreslí / nic neudělá
- zobrazení běžícího přeúčtování ve stavovém řádku
- automatické přeúčtování po uložení pravidla (U17)
- úhrady mimo banku (D10), převod pravidel (etapa 3)

## Hotovo když

- [x] blok `actions` je ve sdílených typech, v detailu a na stránce modulu
      vykreslí tlačítka, bez hostitele nic; kontraktní testy prochází
- [x] karta položky, druhu položky a druhu dokladu má záložku Účtování
      s pravidly a tlačítkem Přidat pravidlo s předvyplněnou podmínkou
      (u druhu dokladu i se syntetikou); účetní položka ukáže nápovědu
- [x] tři upozornění hlásí podle U22 a mají akce
- [x] `accounting-reaccount` vybírá kandidáty podle filtrů, přeskočí
      zamčené, běží jednou na zdroj dat, `--dry-run` nic nemění
- [x] akce Přeúčtovat doklady spustí běh na pozadí a výsledek je
      v detailu pravidla
- [x] testy podle kroků 1–4, úzké filtry, celá sada na konci;
      `npm run build` a frontendové kontroly
- [x] dokumentace a nápověda podle kroku 5, `Stav:` a index

## Ověření (zdroj dat `free`)

1. Karta druhu položky s pravidlem → záložka Účtování ukáže větu pravidla;
   Přidat pravidlo otevře formulář s vyplněným druhem, po uložení je
   pravidlo v záložce. Karta položky toho druhu ukáže pravidlo pod
   mezititulkem druhu. Karta druhu dokladu faktury vydané předvyplní 311.
2. `alerts-run`: syntetika z předpisu s víc aktivními analytikami bez
   výchozího pravidla hlásí info; po přidání výchozího pravidla nález
   zmizí. Pravidlo s archivovaným cílem hlásí Neplatné pravidlo; pravidlo
   311 s cílem mimo skupiny saldokonta hlásí Pravidlo mimo saldokonto.
3. `accounting-reaccount --synthetic=602 --dry-run` vypíše kandidáty;
   běh bez `--dry-run` přeúčtuje; druhý souběžný běh odmítne.
4. Akce Přeúčtovat doklady na pravidle → potvrzení s počtem, běh na
   pozadí, v detailu pravidla výsledek.

## Výsledek ověření (2026-12-09)

**Testy:** `tests/Unit/Module/Economy/Accounting` (269), `tests/Unit/Module/Economy/Accbal`
(206), `ActionsContentTest|DetailContractTest|TableViewerDetailExtensionsTest|TableViewerRecordActionsTest|ModuleUiExtension`
(69), integrační `tests/Integration/Accounting` (90, jeden přeskočený test
životního cyklu kvůli datům zdroje) a frontendové `contentActions`,
`actionDispatch` (16) — vše prošlo.

**Funkčně** přes API na zdroji `8yft` (`free`):

1. Záložka Účtování: druh položky ukáže své pravidlo a tlačítko Přidat
   pravidlo (`preset {item_kind}`); položka toho druhu prázdný stav
   vlastních pravidel a pod mezititulkem pravidlo druhu (`preset {item}`);
   účetní položka jen nápovědu; druh dokladu faktury vydané živé
   i archivované (tlumené) pravidlo a `preset {doc_kind, synthetic: 311}`.
   Formulář pravidla s těmito výchozími hodnotami ukáže větu. ✅
   (Klik v prohlížeči neověřen — jen obsah detailu a formulář přes API.)
2. Upozornění: pravidlo s archivovaným cílem → Neplatné pravidlo,
   pravidlo 311 s cílem 335100 → Pravidlo mimo saldokonto, obě s akcí
   Otevřít pravidlo; po přesunu pravidel do koše oba nálezy zmizí. ✅
   Chybí výchozí pravidlo hlásí info s akcí Přidat výchozí pravidlo — viz
   nález N2.
3. `accounting-reaccount`: bez filtru a s `--rule` + `--synthetic`
   odmítne; `--dry-run` vypíše kandidáty (syntetika, typ, období,
   `--verbose` čísla); běh přeúčtuje; souběžný běh při obsazeném zámku
   odmítne „Přeúčtování už běží“. ✅
4. Akce Přeúčtovat doklady na pravidle 311: potvrzení s počtem dokladů,
   běh na pozadí, za běhu se akce nenabízí, v detailu pravidla
   Poslední přeúčtování s počty. ✅

**Nález N2 — Chybí výchozí pravidlo počítá analytiky syntetiky, ne masky.**
Na `8yft` hlásí 261, 314, 324, 518, 548 a 648. U 261 má předpis přesný účet
(maska 261100), nic se nevybírá podle čísla. U 314 a 324 volí analytiku
předpis sám (maska 3149 pro zálohy s DPH, jinak 314) a rada „přidej výchozí
pravidlo“ je škodlivá: pravidlo 314 bez podmínek by podle U12 převzalo
i řádky masky 3149 a zálohy s DPH by odešly z 314900. Oprava: viz #197.

Testovací pravidla upozornění (neplatné, mimo saldokonto) jsou v koši.
