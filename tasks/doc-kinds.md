# Task: Druh dokladu — číselník, výchozí druh řady, pole na hlavičce, výměnný formát (#197 etapa 1)

**Stav:** hotovo — #197 etapa 1 (D7, upřesnění U1–U6), 2026-12-08; ověřeno (kap. Výsledek ověření), nálezy řeší `tasks/doc-kinds-fixes.md` (U7, U8)

**Issue:** #197 (D7, upřesnění U1–U6), #166 (D17 kód jako přirozený klíč, D40–D50 výchozí hodnoty pokynu), #185 (D70 původ záznamu; převod druhů je #197 D11 v etapě 3)

**Cíl:** Doklad dostane **druh** — uživatelské třídění uvnitř typu dokladu
(typ přijatá faktura × druh „Zálohy na energie“), stejně jako položka má
typ a druh. Druh je podklad pravidel účtování (#197 etapa 2): účet
z hlavičky (311 → 315xxx, 321 → 325xxx) bude určovat pravidlo s podmínkou
Druh dokladu. Po tomto tasku:

- **Nastavení → Účetnictví → Druhy dokladů** — kód, název, typ dokladu,
  archiv, původ záznamu,
- číselná řada má **výchozí druh** a **režim druhu** (bez druhu / pevný
  druh / uživatel vybírá),
- hlavička dokladu má nepovinné pole **Druh** — výchozí z řady, opravný
  doklad ho přebírá z původního,
- výměnný formát nese `kind: "@kód"` — pokyn, export, datové sady.

Na účtování druh v tomto tasku **vliv nemá** — pravidla přijdou v etapě 2.

**Předpoklad:** nic nečeká.

## Před implementací přečti

- issue #197 celá (D7, D11, upřesnění U1–U6), #166 D17, D40–D50, #185 D70
- `docs/docs-mvp.md` § 5 (Číselné řady), § 6 (Hlavička)
- `docs/document-system.md` § 12c (výchozí hodnoty nového dokladu)
- `docs/table-definitions.md` § 4 (`tableId`, `exchangeKey`), § 9
  (databázové konvence — původ záznamu)
- `docs/exchange-format.md` § 5 (hlavička — `numberSeries`), § 8
  (reference), § 9 (`_resolve.defaults`)
- `docs/datasets.md` sekce `setup/`
- `docs/edit-forms.md` (select, `recalculate`, `readOnly`),
  `docs/app-settings.md` (`settingsItems`)
- kód:
  - vzor číselníku s druhem podle typu: economy.items
    `tables/economy_items_kinds.jsonc`, `src/ItemKindDocument.php`,
    `ItemKindCodeGenerator.php`, `ItemKindsForm.php`, `ItemKindsViewer.php`
  - docs.core: `tables/docs_core_number_series.jsonc`,
    `docs_core_heads.jsonc`, `module.jsonc` (`settingsItems`, `viewers`,
    `forms`, `documentClasses`), `src/NumberSeriesForm.php`,
    `NumberSeriesDocument.php`, `NumberSeriesViewer.php`,
    `DocsHeadsFormBase.php` (`buildHeaderTab()`, `recalculate()`,
    `applyCorrectedDoc()`, `buildHeaderInfo()`), `DocDocument.php`
    (`validate()`), `Defaults/DocHeadDefaults.php`, `DocsHeadsViewer.php`
  - core.exchange: `schemas/shpd.docs.document.v1.jsonc` (+ generovaný
    `.json`), `src/Document/InstructionDefaults.php`,
    `DocumentApplier.php` (`resolveSaveTargets()`, `transform()`),
    `DocumentIssuePaths.php`, `Interpret/DocumentInterpreter.php`,
    `Export/DocumentExporter.php`, `src/Dataset/` (`SetupExporter::TABLES`,
    `SetupReferences`)
  - testy: `tests/Unit/Module/Docs/Core/` (`DocDocumentValidateTest`,
    `Defaults/`), `tests/Unit/Core/Database/RecordLineageContractTest.php`,
    `tests/Unit/Module/Core/Exchange/` (`Schema/`, `Document/`, `Export/`,
    `Dataset/`), integrační testy pokynu v `tests/Integration/Exchange/`

## Rozhodnutí k designu (potvrzená 2026-12-08, #197)

- **D7 — Druh dokladu.** Nový číselník v `docs.core`: kód (přirozený
  klíč), název, typ dokladu, archiv, původ záznamu. Hlavička dostane
  nepovinné pole Druh (bez druhu = běžný doklad, účtuje se podle předpisu;
  druh musí patřit k typu dokladu). Řada má výchozí druh a režim **bez
  druhu / pevný druh / uživatel vybírá**. K účtu vede jediná cesta: řada →
  druh → pravidlo (etapa 2). Výměnný formát `kind: "@kód"` (pokyn);
  periodická fakturace převezme druh z řady; analýza pošty druh
  nevyplňuje. Typ × druh u dokladů odpovídá typu × druhu u položek.
- D1–D6, D8–D10 (pravidla účtování) jsou etapa 2, D11 (převod) etapa 3.

### Upřesnění U1–U6 (potvrzená 2026-12-08, #197)

- **U1 — Režim řady.** Sloupec `doc_kind_mode` (cfgItem
  `docs.core.docKindModes`: `none` Bez druhu, `fixed` Pevný druh,
  `choose` Uživatel vybírá), výchozí `choose` — i pro existující řady po
  `ds-upgrade`. Pole Druh se na hlavičce ukáže, jen když typ dokladu má
  aspoň jeden živý druh, nebo když doklad druh nese; v režimu `none` jen
  tehdy, když ho doklad nese (jen ke čtení).
- **U2 — Režim řídí formulář a výchozí hodnotu, validace ho
  nevynucuje.** `fixed` = nový doklad dostane druh řady a formulář ho
  změnit nedá; `choose` = výchozí druh řady (smí být prázdný), uživatel
  vybírá z živých druhů typu; `none` = bez druhu. Pokyn smí uvést jiný druh
  (záměr volajícího, #166) a převedená historie v pevných řadách běžně nese
  jiný druh (ve starém Shipardu druh z řady jen doplňoval prázdný údaj).
- **U3 — Druh má jeden typ dokladu.** Typ použitého druhu změnit nejde
  (vzor druhů položek). Kód je povinný a jedinečný (tvar `RecordCode`),
  prázdný se při uložení vygeneruje z názvu.
- **U4 — Opravný doklad přebírá druh původního dokladu.** Výchozí hodnota
  z původního dokladu má přednost před řadou — ve formuláři při výběru
  původního dokladu, v pokynu podle `correction.originalDoc`.
- **U5 — Stav druhu.** Smazaný druh na dokladu i na řadě je chyba,
  archivovaný projde (historie, import); nabídky ve formuláři dokladu
  a řady ukazují jen živé druhy (plus aktuální hodnotu záznamu).
- **U6 — Datové sady.** Druhy jsou v sekci `setup/` (`doc_kinds.jsonc`,
  klíč `code`), doklady odkazují druh kódem. Nastavení druhu na řadě se
  nepřenáší — řady sada nenese (zakládají je provisionery), proto export
  píše `kind` u každého dokladu výslovně, i `null`.

## Co je potřeba udělat

### 1. Číselník Druhy dokladů

- Tabulka `docs_core_kinds` v `docs.core` (`tableId` přes
  `shpd-server next-table-id`, `displayPattern` `{name}`,
  `exchangeKey: "code"`, stavy `core.system.docStatesArchive`):
  - `code` varchar 40, unikátní index (povinnost hlídá dokument — U3),
  - `name` varchar 100, povinný,
  - `doc_type` enumString 20, cfgItem `docs.core.docTypes`, povinný, index,
  - `notice` varchar 250, nullable,
  - původ záznamu `source_kind` / `source_ref` (skupina `lineage`, index
    jako u řad — #185 D70),
  - `docState`, `docStateMain`.
  Popis tabulky v `tables/docs_core_kinds.md`.
- `DocKindDocument`: povinný název a typ; typ jen z `docs.core.docTypes`;
  změna typu druhu, který nese hlavička dokladu nebo řada jako výchozí
  druh, je chyba `in_use` s počtem; kód podle vzoru `ItemKindDocument`
  (prázdný → `DocKindCodeGenerator` z názvu přes `RecordCode::asciiFold`,
  tvar `RecordCode`, jedinečnost i proti koši, vymazání vyplněného kódu je
  chyba).
- Formulář `DocKindForm`, viewer `docs.core.kinds` (název, kód, typ
  dokladu, štítek archivu; filtr podle typu dokladu), položka
  `settingsItems` v sekci `accounting` hned za Číselnými řadami. Texty
  cs / en.
- Žádný provisioner ani systémové druhy — doklad bez druhu je běžný.
- `docs_core_kinds` doplnit do seznamů tabulek s původem
  (`RecordLineageContractTest` a co dalšího test vyžaduje).

Commit: `feat(docs): číselník druhů dokladů (#197 D7)`

### 2. Řada a hlavička

- `config/docKindModes.jsonc` → cfgItem `docs.core.docKindModes`
  (`none`, `fixed`, `choose`; názvy cs / en).
- `docs_core_number_series`: `doc_kind_mode` (enumString 10, výchozí
  `choose`, nenullový — U1) a `doc_kind` (int, nullable, reference
  `docs_core_kinds`); nová skupina sloupců „Druh dokladu“.
- `NumberSeriesDocument`: `fixed` vyžaduje `doc_kind` (`required`); druh
  musí mít typ řady (`doc_kind_type_mismatch`); smazaný druh je chyba
  (U5); v režimu `none` se `doc_kind` vynuluje.
- `NumberSeriesForm`: režim a výchozí druh (nabídka živých druhů typu
  řady; výchozí druh skrytý v `none`); `recalculate` při změně typu řady
  vynuluje druh jiného typu.
- `docs_core_heads`: `doc_kind` (int, nullable, reference
  `docs_core_kinds`, skupina `identity`, index).
- `DocHeadDefaults`: chybí-li klíč `doc_kind` → opravný doklad dostane
  druh původního dokladu (U4), jinak podle řady: `fixed` a `choose`
  výchozí druh řady, `none` `null`. Doplněný sloupec patří do výčtu
  doplněných (pokyn ho ukáže v `_resolve.defaults`).
- `DocsHeadsFormBase`:
  - select `doc_kind` v Identifikaci za řadou: nabídka živých druhů typu
    dokladu plus aktuální hodnota (i archivovaná); jen ke čtení v `fixed`
    a v `none` s druhem; viditelnost podle U1,
  - `recalculate('number_series')` nastaví druh podle řady (řada je
    u uloženého dokladu jen ke čtení, týká se tedy nového dokladu),
  - `applyCorrectedDoc()` převezme druh původního dokladu (U4),
  - hlavička formuláře (`buildHeaderInfo()`) ukáže Druh, je-li vyplněný.
- `DocDocument::validate()`: `doc_kind` existuje a není smazaný (U5), typ
  druhu = `doc_type` hlavičky (`doc_kind_type_mismatch`, pole `doc_kind`);
  režim řady se nevynucuje (U2).
- Detail dokladu (obsah `document`) a řádek per-typ vieweru ukážou druh,
  je-li vyplněný (štítek v řádku, řádek v hlavičce detailu).

Commit: `feat(docs): druh dokladu na řadě a hlavičce (#197 D7)`

### 3. Výměnný formát a datové sady

- Schéma `shpd.docs.document.v1`: pole hlavičky `kind` — `Reference`
  (`"@kód"` nebo id), `x-paper: false` (analýza pošty ho nevyplňuje, D7);
  komentář u pole; přegenerovat `.json`.
- **Pokyn:**
  - `kind` hledá `ReferenceResolver` nad `docs_core_kinds` (nenalezeno =
    `reference_not_found`, cesta `kind`),
  - chybějící klíč = výchozí hodnota přes `InstructionDefaults` →
    `DocHeadDefaults` — z řady, kterou doklad skutečně dostane (i výchozí
    řady typu, když pokyn `numberSeries` neuvádí), u opravného dokladu
    z `correction.originalDoc` (U4); `_resolve.defaults` ji vyjmenuje jako
    `{path: "kind", value: "@kód"}`,
  - `null` = záměrně bez druhu (#166 D50),
  - druh jiného typu = chyba validace dokladu (422) s cestou `kind`
    (`DocumentIssuePaths`: `doc_kind` → `kind`).
- **Návrh (interpretace):** uvedený `kind` projde do hotového dokladu beze
  změny; interpretace druh sama nedopočítává.
- **Export** (`DocumentExporter`): `kind: "@kód"`, doklad bez druhu
  výslovně `kind: null` (U6).
- **Datové sady:** `docs_core_kinds` do `SetupExporter::TABLES`
  (`doc_kinds.jsonc`, klíč `code` z `exchangeKey`); `doc_kind` dokladu
  kódem; round trip dump → seed.

Commit: `feat(exchange): druh dokladu ve výměnném formátu a datových sadách (#197 D7)`

### 4. Dokumentace a nápověda

- `docs/docs-mvp.md` — nová § 5.9 Druh dokladu (číselník, režimy řady,
  pole hlavičky, výchozí hodnoty, validace, odkaz na #197 a pravidla
  účtování v etapě 2) a sloupec v § 6
- `docs/exchange-format.md` — pole `kind` v § 5, řádek v tabulce referencí
  § 8, příklad v § 9 (`_resolve.defaults`)
- `docs/document-system.md` § 12c — druh mezi výchozími hodnotami
- `docs/datasets.md` — řádek `doc_kinds.jsonc` v sekci `setup/`, poznámka
  U6
- tabulkové `.md`: `docs_core_kinds.md`, `docs_core_heads.md`,
  `docs_core_number_series.md`
- nápověda `help/uctarna/druhy-dokladu.md` (co je druh, jak ho založit,
  režimy řady, příklady „Zálohy na energie“ u přijatých faktur a „Členské
  příspěvky“ u vydaných, opravný doklad) a odkaz z
  `help/uctarna/kod-rady-a-registrace.md` (`related`)
- `CLAUDE.md` — řádek `docs/docs-mvp.md` v tabulce dokumentace doplnit
  o druh dokladu
- `**Stav:**` tohoto tasku, řádek v indexu, `python3 scripts/tasks-index.py`

Commit: `docs(docs): druh dokladu (#197 D7)`

## Poznámky z implementace (2026-12-08)

- **Návrh z pošty a druh** (rozhodnuto 2026-12-08): doklad navržený
  z pošty nebo ISDOC dostane druh **z řady** stejným pravidlem jako pokyn
  bez pole `kind`. Hotový doklad interpretace klíč `kind` nepřidává
  (uvedený nechá) — jediná výjimka z úplnosti hotového dokladu (#166 D52);
  pokyn nad ním u řady s výchozím druhem vrací v `_resolve.defaults` právě
  `kind`.
- **Detail dokladu** ukazuje druh **štítkem v hlavičce** (vedle štítku
  stavu), ne řádkem v Přehledu — bez změny frontendu a Přehled neopakuje
  hlavičku (#140 D26). Seznam dokladů nese týž štítek v řádku.
- **Řada pokynu:** výchozí druh potřebuje znát řadu dřív, než ji applier
  vybere při uložení — `PayloadContext::instructionNumberSeries()`
  (reference `numberSeries`, řada pokladny, výchozí řada typu); applier
  na tytéž metody deleguje.
- **Výchozí hodnota bez druhu klíč nepřidává** — `_resolve.defaults`
  nenese `kind` u řady bez výchozího druhu a doklad zůstává bez druhu.
- **Druh v koši:** číselník mazání použitého druhu nehlídá; doklad se
  smazaným druhem odmítne až validace dokladu (`invalid_state`). Nápověda
  radí archiv.
- **Ověřeno:** pokyn bez `kind`, s `null` a s druhem jiného typu a round
  trip `dataset-dump` → `dataset-seed` na zdrojích dat třídy `free`
  (druhy i druh na dokladech zachované, režim řady se nepřenáší — U6).
  Body 1–4 ručního ověření (formuláře v prohlížeči) pokrývají jen unit
  testy formulářů — proklik zbývá.

## Mimo rozsah

- pravidla účtování a podmínka Druh dokladu (#197 etapa 2), převod druhů
  ze starého Shipardu (#197 D11, etapa 3 v #185)
- návrh druhu z analýzy pošty, učení druhu podle odesílatele
- filtr podle druhu ve viewerech a reportech
- druh na druhu zakázky nebo smlouvy — periodická fakturace dostane druh
  z řady
- další použití druhu (texty na tiscích apod.)

## Hotovo když

- [x] `ds-upgrade` založí tabulku a sloupce; existující řady mají `choose`
      bez výchozího druhu, existující doklady jsou beze změny
- [x] Nastavení → Účetnictví → Druhy dokladů: založení, kód z názvu,
      archiv, změna typu použitého druhu odmítnutá
- [x] řada: tři režimy, `fixed` bez druhu a druh jiného typu odmítnuté,
      `none` druh vynuluje
- [x] formulář dokladu: viditelnost podle U1, výchozí druh z řady, pevný
      druh jen ke čtení, opravný doklad přebírá druh původního
- [x] validace dokladu: druh jiného typu a smazaný druh odmítnuté,
      archivovaný projde
- [x] pokyn: `kind` reference; chybějící klíč = druh z řady
      a `_resolve.defaults`; `null` = bez druhu; nenalezený =
      `reference_not_found`; jiný typ = 422 s cestou `kind`; návrh druh
      nedopočítává; papírová projekce `kind` nemá
- [x] export píše `kind` u každého dokladu, datová sada nese
      `doc_kinds.jsonc` a round trip projde
- [x] testy: unit (dokument druhu a generátor kódu, řada, `DocHeadDefaults`,
      validace dokladu, formulář dokladu i řady), integrační (pokyn, export,
      datová sada), `RecordLineageContractTest`; úzké filtry, celá sada
      na konci
- [x] dokumentace a nápověda podle kroku 4, `Stav:` a index

## Ověření (ručně, zdroj dat `free`)

1. Založ druh „Zálohy na energie“ (přijatá faktura) a „Členské příspěvky“
   (vydaná faktura).
2. Řada vydaných faktur: Pevný druh „Členské příspěvky“ → nová faktura má
   druh jen ke čtení.
3. Řada přijatých faktur: Uživatel vybírá bez výchozího druhu → nová
   faktura je bez druhu, výběr nabídne „Zálohy na energie“.
4. Opravný doklad k faktuře s druhem převezme druh.
5. REST pokyn bez `kind`, s `kind: null` a s `"@kód"` druhu jiného typu.
6. `dataset-dump` → `dataset-seed` zachová druhy i druh na dokladech.

## Výsledek ověření (2026-12-08, Claude v chatu)

- **Kód** proti zadání: pět commitů, odchylky v kap. Poznámky
  z implementace odpovídají D7 a U1–U6.
- **Testy:** unit 206 (filtry druhu, řady, výchozích hodnot, validace,
  formulářů, instrukcí, interpretace, exportu, schématu a původu záznamu),
  integrační 66 (pokyn, formulář × pokyn, řady v importu) a round trip
  dokladů 22 — vše prošlo; zdroj dat bez registrace DPH integrační testy
  dokladů přeskočí, proto jiný zdroj `free`. `scripts/tests` 10 testů.
- **`ds-upgrade`:** tabulka a sloupce ve všech zdrojích dat s doklady,
  stávající řady mají `choose` bez výchozího druhu, doklady bez druhu.
- **Formuláře přes API** (`/_ui/form`, zdroj dat `free`, krátkodobý klíč
  systémového uživatele, po ověření zrušený): neznámý typ druhu odmítnut;
  kód z názvu; změna typu použitého druhu `in_use`; řada `fixed` bez druhu
  `required`, druh jiného typu `doc_kind_type_mismatch`, `none` výchozí
  druh vynuluje; nová faktura v řadě `fixed` má druh řady jen ke čtení
  s nápovědou, v `choose` výchozí druh řady a pole editovatelné, v `none`
  pole skryté; změna řady na novém dokladu druh přenastaví; opravný doklad
  převezme druh původního; hlavička uloženého dokladu ukazuje Druh.
  V prohlížeči neproklikáno (formulář vykresluje tutéž definici);
  štítek v seznamu a detailu neviděn.
- **Nálezy** → `tasks/doc-kinds-fixes.md`:
  - výchozí řady s `%D%y%C%4` a prázdným kódem nejdou formulářem uložit
    (`required_for_pattern`) — starší chyba, blokuje nastavení druhu na
    výchozí řadě (U7),
  - použitý druh jde do koše a doklady s ním pak nejdou uložit (U8).

