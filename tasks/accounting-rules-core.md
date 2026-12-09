# Task: Pravidla účtování — tabulka, výběr pravidla v enginu, deník, Zaúčtování a Nastavení (#197 etapa 2a)

**Stav:** hotovo — #197 etapa 2a (2026-12-09): tabulka pravidel a deklarace podmínek, výběr pravidla v enginu a `account_rule` v deníku, Nastavení → Pravidla účtování, Zaúčtování a detail řádku deníku, dokumentace (`docs/accounting.md` § 5a) a nápověda; karty, upozornění a hromadné přeúčtování jsou etapa 2b

**Issue:** #197 (D1–D6, D9, U9–U16; 2b = D8, U17, U18), #185 (převod pravidel je #197 D11 v etapě 3)

**Cíl:** Účet z předpisu (maska → první analytika podle čísla) půjde ve
zdroji dat upřesnit **pravidly účtování**: „místo syntetiky 602 účtuj na
602006, když druh položky = Ubytování“, „místo 311 na 315300, když druh
dokladu = Členské příspěvky“. Po tomto tasku:

- tabulka `economy_accounting_rules` s pravidly (syntetika, podmínky,
  cílový účet, platnost) a Nastavení → Účetnictví → **Pravidla účtování**,
- podmínky pravidel deklarované v konfiguraci modulů (U10), jádro jich
  deklaruje sedm,
- `AccountingEngine` u kroků s kategorií vybere nejkonkrétnější platné
  pravidlo a účtuje na jeho účet; řádek deníku si zapíše, které pravidlo
  rozhodlo, a záložka Zaúčtování to ukáže.

Sekce Účtování na kartách (D8), upozornění (U18) a hromadné přeúčtování
(U17) jsou task 2b.

**Předpoklad:** `tasks/doc-kinds.md` a `tasks/doc-kinds-fixes.md` (hotovo).

## Před implementací přečti

- issue #197 celá — D1–D11, U1–U18
- `docs/accounting.md` § 2 (pohyby), § 4 (předpis — kroky, `accounts`,
  `chartOverrides`), § 5 (dohledávání účtů), § 6 (deník), § 7.3
  (algoritmus enginu), § 9 (tab Zaúčtování)
- `docs/modules.md` — pole `periodicInvoicingSources` a `importPlanSteps`
  (vzor bodu rozšíření skládaného `ConfigCompiler`em), `journalDimensions`
- `docs/table-definitions.md` § 4, § 9; `docs/edit-forms.md`;
  `docs/viewer-grid.md` (spodní taby `getBottomTabs()`); `docs/app-settings.md`
- kód:
  - economy.accounting: `module.jsonc`, `config/accountingRules.cz.jsonc`,
    `src/AccountingEngine.php` (`buildRowLines()`, `buildHeadLines()`,
    `buildVatLines()`, `resolveCategoryAccount()`, `masksOf()`,
    `makeLine()`, `headStepIdentity()`, `resolveRowIdentity()`,
    `groupLines()`, `writeResult()`), `AccountMaskResolver.php`,
    `RuleQuery.php`, `AccountingRules.php`, `AccountsLookup.php`,
    `AccountsViewer.php`, `JournalViewer.php`,
    `tables/economy_accounting_journal.jsonc`, `economy_accounting_accounts.jsonc`
  - docs.core: `src/DocsHeadsViewer.php` (`buildAccountingTab()`),
    `src/DocKinds.php`; economy.items: `src/ItemKinds.php`
  - `src/Core/Config/ConfigCompiler.php`, `src/Core/Module/ModuleDefinition.php`
  - testy: `tests/Unit/Module/Economy/Accounting/` (engine, předpis —
    `AccountingRulesChartVariantsTest`), integrační testy účtování
    v `tests/Integration/Accounting/`

## Rozhodnutí k designu (potvrzená 2026-12-08, #197)

- **D1** — jedna tabulka pravidel na zdroj dat: syntetika z předpisu
  (klíč) | podmínky | cílový analytický účet | platnost od–do | poznámka.
  Hlavička × řádek je vlastnost řádku deníku, ne pravidla.
- **D2** — pravidla jen na kroky předpisu s kategorií nad řádky
  a hlavičkou (`src: rows` / `head` s `cat`); ne DPH (`src: vat`), ne
  kroky s `accountSrc` (účetní položka, přímý účet řádku, pokladna), ne
  bankovní engine ani contributoři deníku.
- **D3** — podmínky v1: řádek — položka, druh položky, pohyb; hlavička —
  druh dokladu, osoba, typ dokladu, měna. Řada podmínkou není. Seznam je
  deklarativní (U10).
- **D4 + U11** — vyhrává nejkonkrétnější pravidlo, pořadí podmínek
  **položka › druh položky › pohyb › druh dokladu › osoba › typ dokladu ›
  měna**; stejné podmínky se stejnými hodnotami a překrývající se
  platností uložení odmítne.
- **D5** — pravidlo bez podmínek = výchozí analytika syntetiky (nahrazuje
  „první analytika podle čísla“). Upozornění na chybějící výchozí pravidlo
  je 2b (U18).
- **D6 + U15** — platnost od–do podle účetního data; řádek deníku nese
  pravidlo (`account_rule`), Zaúčtování ho ukáže, detail pravidla počet
  řádků deníku a dokladů. Změna pravidla se do deníku propíše
  přeúčtováním (hromadné je 2b — U17).
- **D9 + U14** — cíl je aktivní analytický účet stejného druhu účtu jako
  syntetika klíče (ta musí v rozvrhu existovat); varování saldokonta je
  2b (U18).
- **U9** — tabulka `economy_accounting_rules`, stavy s archivem; platí
  pravidla v Konceptu, V pořádku a V opravě, archivovaná a smazaná ne;
  původ záznamu pro převod (etapa 3).
- **U10** — podmínky deklaruje `accountingRuleConditions` v module.jsonc
  (id, sloupec pravidla, zdroj hodnoty, priorita), `ConfigCompiler` je
  skládá do cfgItem; modul přidá podmínku rozšířením tabulky pravidel
  a deklarací.
- **U12** — syntetika = první tři znaky první masky záznamu `accounts`,
  který předpis pro řádek deníku vybral (`["3249", "324"]` → 324);
  řádek deníku z hlavičky podmínku řádku nesplní nikdy.
- **U13** — osoba = osoba řádku deníku (identita řádku: u kroku
  `partnerSrc: balance` osoba pro saldokonto, u řádku s vlajkou
  `rowPartner` partner řádku, jinak partner hlavičky); měna = měna dokladu.
- **U14** — cíl neplatný k účetnímu datu = chybový řádek
  `rule_account_invalid` (žádný návrat k masce).
- **U16** — Nastavení → Účetnictví → Pravidla účtování: viewer se
  spodními taby podle třídy syntetiky, formulář s větou pravidla.

## Co je potřeba udělat

### 1. Tabulka pravidel a podmínky

- **Bod rozšíření `accountingRuleConditions`** (pole v module.jsonc,
  `ModuleDefinition`, `ConfigCompiler` → cfgItem
  `economy.accounting.ruleConditions`, vzor `periodicInvoicingSources`):
  položka `{id, ruleColumn, source, priority, table?, cfgItem?, name…}`.
  - `source` = zdroj hodnoty pro účtovaný řádek deníku:
    `row.<sloupec>` (řádek dokladu), `head.<sloupec>` (hlavička),
    `item.<sloupec>` (sloupec položky řádku), `line.partner` (osoba řádku
    deníku — U13). Jiné zdroje přibudou, až je modul bude potřebovat.
  - `table` / `cfgItem` = odkud formulář nabízí hodnoty.
  - Kontrola při kompilaci: jedinečné `id` a `priority`, známý tvar
    `source`, `ruleColumn` existuje v tabulce pravidel (i z rozšíření).
    Chyba = výjimka kompilace (jako u ostatních bodů rozšíření).
- **Jádro** (`economy.accounting/module.jsonc`) deklaruje sedm podmínek
  s prioritami v pořadí U11: `item` (`row.item`, 70), `itemKind`
  (`item.item_kind`, 60), `operation` (`row.operation`, 50), `docKind`
  (`head.doc_kind`, 40), `partner` (`line.partner`, 30), `docType`
  (`head.doc_type`, 20), `currency` (`head.doc_currency`, 10).
- **Tabulka `economy_accounting_rules`** (`tableId` přes
  `shpd-server next-table-id`, stavy `core.system.docStatesArchive`,
  `displayPattern` větou z `RuleDescription`, viz níže):
  - `synthetic` varchar 6 — číslo syntetiky (účet úrovně 3) — povinné,
  - sloupce podmínek: `item` (FK `economy_items`), `item_kind`
    (FK `economy_items_kinds`), `operation` (enumString 40,
    `docs.core.rowOperations`), `doc_kind` (FK `docs_core_kinds`),
    `partner` (FK `base_persons_persons`), `doc_type` (enumString 20,
    `docs.core.docTypes`), `currency` (enumString 3,
    `world.base.currencies`) — všechny nullable, prázdný = libovolná,
  - `account` (FK `economy_accounting_accounts`) — povinné,
  - `valid_from`, `valid_to` (date, nullable), `note` varchar 250,
  - původ záznamu `source_kind` / `source_ref` (D70),
  - indexy: (`synthetic`), sloupce podmínek s FK, (`source_kind`, `source_ref`).
  Popis `tables/economy_accounting_rules.md`.
- **`AccountingRuleDocument`** — validace:
  - syntetika existuje v rozvrhu jako účet úrovně 3 (`synthetic_not_found`),
  - cíl: účet úrovně 4, živý stav, `account_kind` shodný se syntetikou
    (`account_kind_mismatch`) — U14,
  - hodnoty podmínek existují (FK, cfgItem); `valid_from` ≤ `valid_to`,
  - duplicita: jiné živé pravidlo téže syntetiky se stejnými hodnotami
    všech podmínek (i prázdných) a překrývající se platností →
    `duplicate_rule` s popisem toho pravidla (D4).
- **`RuleDescription`** — jedno místo pro větu pravidla
  („Místo 602 → 602006 Ubytování, když druh položky = Ubytování a měna =
  EUR“; pravidlo bez podmínek „Výchozí účet pro 602 → 602099“), platnost
  jako přípona. Čtou ho viewer, formulář, Zaúčtování.
- `RecordLineageContractTest` a další seznamy tabulek s původem.

Commit: `feat(accounting): tabulka pravidel účtování a deklarace podmínek (#197 D1, D3, U9, U10)`

### 2. Výběr pravidla v enginu a deník

- **`AccountingRuleSet`** (načtení) + **`AccountingRuleMatcher`** (čistý
  výběr, bez databáze):
  - jednou za běh enginu načte živá pravidla (stavy 10, 40, 80) a cfgItem
    podmínek; podle syntetiky,
  - pravidlo **odpovídá**, když platí k účetnímu datu a každá jeho
    vyplněná podmínka se rovná hodnotě zdroje (volné porovnání jako
    `RuleQuery`); podmínka se zdrojem `row.` / `item.` u řádku deníku
    z hlavičky nikdy neodpovídá (U12),
  - z odpovídajících vyhrává nejkonkrétnější: porovná se seřazený seznam
    priorit vyplněných podmínek lexikograficky (vyšší priorita vyhrává,
    při shodě dál; delší seznam vyhrává při shodném začátku); shodu
    vylučuje D4.
- **`AccountingEngine`**:
  - `resolveCategoryAccount()` dostane kontext řádku deníku (řádek
    dokladu nebo null, hlavička, identita řádku) a příznak, zda se
    pravidla uplatní — ano u `src: rows` a `src: head`, ne u `src: vat`
    (D2); kroky s `accountSrc` se nemění,
  - syntetika podle U12 z vybraného záznamu `accounts` (i když se maska
    v rozvrhu nedohledá),
  - identitu řádku (`resolveRowIdentity()` / `headStepIdentity()`)
    spočítat **před** výběrem účtu — osoba podmínky je osoba řádku deníku
    (U13),
  - položky řádků dokladu načíst jednou za běh (sloupce položky pro zdroje
    `item.`),
  - pravidlo vybráno → účet pravidla (id, číslo; stav v `LINKABLE_STATES`
    — archivní se dohledá kvůli přeúčtování starých dokladů, jako u účtu
    položky — a platnost účtu `valid_from` / `valid_to` k účetnímu datu), jinak
    chybový řádek s číslem účtu pravidla, `is_error`, zpráva
    `rule_account_invalid` („Účet 602006 z pravidla … k datu neplatí“) —
    bez návratu k masce (U14); pravidlo nevybráno → maska jako dosud,
  - řádek deníku nese `rule` (id pravidla nebo null); `groupLines()` při
    sloučení řádků s různým pravidlem nechá null.
- **Deník:** sloupec `account_rule` (int, nullable, FK
  `economy_accounting_rules`, index) — `economy_accounting_journal.jsonc`
  a `.md`; zapisuje `writeResult()`, contributoři a bankovní engine ho
  nechávají prázdný.
- Testy: matcher (každá podmínka, přednost podle U11, platnost, stavy,
  hlavička × podmínka řádku); engine — služba s druhem položky na 602,
  vydaná faktura s druhem dokladu na 311 → 315xxx (i u kroku za plátcem,
  osoba = plátce), pravidlo osoby, pravidlo bez podmínek, DPH a účetní
  položka beze změny, neplatný cíl → `rule_account_invalid`, `account_rule`
  v deníku a u sloučených řádků; `AccountingRulesChartVariantsTest`
  beze změny.

Commit: `feat(accounting): pravidla účtování v enginu a v deníku (#197 D2, D4–D6, U11–U15)`

### 3. Nastavení a Zaúčtování

- **Viewer `economy.accounting.rules`** v Nastavení → Účetnictví
  (`settingsItems`), řádek = věta pravidla, platnost, štítek stavu;
  spodní taby podle třídy syntetiky — Pohledávky a závazky (3xx),
  Náklady a výnosy (5xx, 6xx), Ostatní (U16); filtr syntetiky a účtu.
- **Formulář `AccountingRuleForm`:** syntetika (výběr z účtů úrovně 3),
  pole podmínek **podle deklarací** (lookup u tabulek s lookupem — položka,
  osoba; jinak select), cílový účet (`AccountsLookup`, analytiky), platnost,
  poznámka; v hlavičce formuláře věta pravidla. Nový záznam smí dostat
  výchozí hodnoty z odkazu (`defaults[…]`) — využije 2b z karet.
- **Detail pravidla:** věta, platnost, počet řádků deníku a dokladů
  s tímto pravidlem (U15).
- **Zaúčtování** (`DocsHeadsViewer::buildAccountingTab()`): řádek deníku
  s pravidlem ukáže větu pravidla (sloupec nebo druhý řádek u účtu — podle
  toho, co tabulka obsahu unese); `JournalViewer` detail řádku totéž.
- Texty cs / en.

Commit: `feat(accounting): Nastavení a Zaúčtování pro pravidla účtování (#197 U15, U16)`

### 4. Dokumentace a nápověda

- `docs/accounting.md` — nová kapitola Pravidla účtování (tabulka,
  podmínky a jejich deklarace, výběr pravidla, syntetika U12, osoba U13,
  cíl a `rule_account_invalid`, co se netýká D2), § 5 dohledávání účtů
  (krok pravidel mezi kategorií a maskou), § 6 sloupec `account_rule`,
  § 9 Zaúčtování, § 10 Mimo scope — účetní skupiny jsou nahrazené
- `docs/modules.md` — pole `accountingRuleConditions`
- tabulkové `.md`
- nápověda `help/uctarna/pravidla-uctovani.md` (k čemu jsou, příklady
  druh položky → analytika tržeb, druh dokladu → 315 / 325, výchozí
  účet syntetiky, přednost, platnost, že změna se projeví po přeúčtování)
  a odkaz z `help/uctarna/druhy-dokladu.md` (odstavec „Druh zatím nemění
  zaúčtování“ přepsat)
- `CLAUDE.md` — řádek `docs/accounting.md` doplnit o pravidla účtování
- `**Stav:**`, `python3 scripts/tasks-index.py`

Commit: `docs(accounting): pravidla účtování (#197 etapa 2a)`

## Mimo rozsah

- sekce Účtování na kartách položky, druhu položky a druhu dokladu (D8),
  upozornění U18 a hromadné přeúčtování U17 — task 2b
- úhrady mimo banku přes účet otevřené položky (D10)
- datové sady a výměnný formát pravidel; převod pravidel (etapa 3)
- bankovní engine (poplatky, úroky) a contributoři deníku

## Hotovo když

- [x] `ds-upgrade` založí tabulku pravidel a sloupec `account_rule`;
      bez pravidel účtuje engine beze změny (stávající testy účtování
      prochází)
- [x] cfgItem `economy.accounting.ruleConditions` nese sedm podmínek jádra
      v pořadí U11; chybná deklarace shodí kompilaci
- [x] validace pravidla: syntetika, druh cílového účtu, hodnoty podmínek,
      platnost, duplicita
- [x] engine: pravidlo druhu položky na 602, druhu dokladu na 311,
      osoby a výchozí pravidlo se uplatní; DPH, účetní položka, pokladna
      ne; nejkonkrétnější vyhrává; neplatný cíl = `rule_account_invalid`
- [x] deník nese `account_rule`, Zaúčtování a detail řádku deníku ukážou
      větu pravidla, detail pravidla počty použití
- [x] Nastavení → Účetnictví → Pravidla účtování se spodními taby,
      formulář s podmínkami podle deklarací
- [x] testy podle kroků 1–3, úzké filtry, celá sada na konci
- [x] dokumentace a nápověda podle kroku 4, `Stav:` a index

## Ověření (zdroj dat `free`)

1. Druh položky „Ubytování“ (služba) a analytika 602 pro ubytování;
   pravidlo „602 + druh položky Ubytování → analytika“. Faktura vydaná se
   službou toho druhu → výnos na analytiku pravidla, Zaúčtování ukáže
   pravidlo; služba jiného druhu → výchozí 602.
2. Druh dokladu „Členské příspěvky“ a pravidlo „311 + druh dokladu → 315xxx“
   → pohledávka faktury na 315xxx; DPH beze změny.
3. Pravidlo bez podmínek pro 602 → služby bez vlastního pravidla jdou na
   jeho účet.
4. Duplicitní pravidlo a cíl jiného druhu účtu uložení odmítne.

## Výsledek ověření (2026-12-09)

**Testy:** unit `AccountingRule|RuleDescription|AccountingEngineRules|AccountingRulesViewer`
(71), `ConfigCompilerTest|ModuleDefinitionTest|RecordLineageContractTest` (401),
`tests/Unit/Module/Economy/Accounting` (214) a integrační `tests/Integration/Accounting`
(87, jeden přeskočený test životního cyklu kvůli datům zdroje) — vše prošlo.

**Funkčně** přes API formulářů na zdroji `8yft` (`free`), doklady vydané
faktury se dvěma službami a se druhem dokladu, přeúčtování `doc-reaccount`:

1. Pravidlo „602 + druh položky → analytika“: řádek se službou toho druhu
   jde na účet pravidla (`account_rule` = pravidlo), služba jiného druhu
   maskou na první analytiku 602; Zaúčtování ukáže větu pravidla. ✅
2. Pravidlo „311 + druh dokladu → 315100“: pohledávka faktury se druhem
   na 315100 s pravidlem, DPH na 343xxx beze změny. ✅
3. Výchozí pravidlo 602: služba bez vlastního pravidla jde na jeho účet,
   služba s pravidlem druhu položky zůstává na něm (přednost U11). ✅
4. Duplicita (`duplicate_rule`), cíl jiné povahy (`account_kind_mismatch`),
   chybějící syntetika (`synthetic_not_found`) a platnost do < od
   (`invalid_range`) uložení odmítne. ✅

Dále: dva řádky na stejný účet, jeden z pravidla a druhý z masky, se
sloučí do jednoho řádku deníku s prázdným `account_rule` (U15); seznam
pravidel ve spodních tabech, detail pravidla s počty řádků deníku
a dokladů; oprava pravidla 40 → 80 → uložení → 40.

**Nález N1 — pravidlo s archivním cílem nejde opravit ani ukončit.**
Každý přechod stavu spouští celou validaci (`stateTransitionsRunDocumentHooks`)
a ta cíl v archivu odmítne (`account_invalid`). Pravidlo pak nejde otevřít
k opravě (40 → 80), archivovat ani dát do koše; engine přitom dál účtuje na
archivní účet. Obejít to jde jen dočasnou obnovou účtu. Totéž hrozí po
vyřazení hodnoty podmínky (`condition_value_invalid`). Oprava: viz #197.

**Postřeh (chování masky, ne chyba 2a):** nová analytika s nižším číslem
než dosavadní první (602006 před 602100) převezme účtování masky. Řeší to
výchozí pravidlo (D5); upozornění na syntetiku bez výchozího pravidla je
2b (U18).
