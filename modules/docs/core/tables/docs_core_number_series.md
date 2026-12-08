# Tabulka: docs_core_number_series

Číselná řada dokladů. Drží konfiguraci pro generování čísla dokladu
určitého typu. Jeden typ může mít víc řad (FVB tuzemsko / FVB EUR / …);
řada je **vázaná pevně na jeden typ dokladu**.

Stavy: standardní `core.system.docStatesArchive` (Koncept → V pořádku
→ V archívu / Smazáno) — žádný Potvrzeno / Storno.

## Sloupce

### `identity`

| Sloupec | Typ | Popis |
|---|---|---|
| `code` | varchar(40), nullable, unikátní (`unq_code`) | **Kód řady** — přirozený klíč záznamu (`exchangeKey`, #166 D16, D17). Viz „Dva kódy řady“ níže |
| `doc_type` | enumString(20) → `docs.core.docTypes` | Typ dokladu (`invno`, `invni`, …) |
| `cash_desk` | int, nullable → `economy_codebooks_cash_desks` | Pokladna — povinná pro typ s `series_binding: cash_desk`, jinak NULL |
| `warehouse` | int, nullable → `economy_codebooks_warehouses` | Sklad — povinný pro typ s `series_binding: warehouse`, jinak NULL |
| `name` | varchar(100) | Lidský název řady |
| `notice` | varchar(250), nullable | Volná poznámka |

### Dva kódy řady

Řada má dva kódy s různým účelem (#166 D16, D17):

| | `code` — Kód řady | `doc_number_code` — Kód v čísle dokladu |
|---|---|---|
| K čemu je | určuje řadu **mimo zdroj dat**: datové sady, importy, reference `"@invno"` | dosadí se do čísla dokladu za `%C` |
| Jedinečnost | unikátní v celé tabulce, i proti řadám v koši; velikost písmen se nerozlišuje | sama žádná — hlídá se kolize čísel: dvě živé řady téhož typu nesmí dávat stejná čísla (viz Validace) |
| Povinnost | každá řada ho má (prázdný doplní systém) | nepovinný i se vzorcem s `%C` — číslo ho vynechá |
| Změna | kdykoli, i ve stavu V pořádku — v databázi se na řadu odkazuje přes id | mění čísla nově vydaných dokladů |

Hodnotu `code` dává `NumberSeriesCodeGenerator`:

- **vázaná řada** (pokladna / sklad): `<typ dokladu>-<kód entity>` —
  `cash-POK`, `cashreg-POK`;
- **nevázaná řada typu s nejnižším id mezi nesmazanými**: `<typ dokladu>`
  — `invno`; to je výchozí řada z provisioneru;
- **další nevázaná řada**: `<typ dokladu>-<doc_number_code>` (`cmnbkp-MA`),
  bez kódu v čísle dokladu `<typ dokladu>-<n>`, n od 2 (`invno-2`);
- znak mimo povolený tvar (`Shipard\Core\Database\RecordCode` — bez mezer,
  `@` a dvojtečky) se nahradí pomlčkou; obsazený kód dostane příponu `-2`,
  `-3`, …

Kdy kód vzniká:

- **formulář** — u nové řady se navrhne po volbě typu dokladu a pokladny
  (při jejich změně znovu) a jde přepsat; prázdné pole doplní
  `NumberSeriesDocument::beforeSave`. Validace: tvar (`invalid_value`),
  unikátnost (`duplicate`, zpráva jmenuje řadu, která kód má), vymazání
  uloženého kódu (`required`);
- **provisionery** (`NumberSeriesProvisioner`, `BoundNumberSeriesProvisioner`
  i líně z `DocumentApplier`, `AssetPostingSeriesProvisioner`) vkládají
  řádek mimo `Document` — kód doplní `NumberSeriesCodeBackfill` hned po
  vložení;
- **`ds-upgrade`** — `NumberSeriesCodeBackfill` vždy, i pod
  `skipProvisioning`: řady z doby před sloupcem a řady z importu přes
  generické CRUD. Živé řady podle id, pak koš; idempotentní.

Přejmenování pokladny se do kódu řady nepropisuje, stejně jako do
`doc_number_code` (#59 D3). Sloupec je `nullable` jen kvůli pořadí
`ds-upgrade` (sloupec a unikátní index vzniknou před doplněním).

### Řady vázané na entitu

Typ dokladu může v `docs.core.docTypes` deklarovat `series_binding`
(`cash_desk` | `warehouse`). Řada takového typu **musí** mít vyplněný
odpovídající FK a druhý NULL; řada nevázaného typu musí mít oba NULL.
Vazba se při uložení dokladu denormalizuje z řady do hlavičky
(`docs_core_heads.cash_desk`) a přepíše, co poslal klient — stejně jako
`doc_type`. Změna pokladny pod existujícími doklady nedává smysl, formulář
ji po založení řady nabízí jen ke čtení.

### `numbering`

| Sloupec | Typ | Popis |
|---|---|---|
| `doc_number_code` | varchar(10), nullable | Kód v čísle dokladu — vkládá se do `%C` placeholderu vzorce; není to kód řady (`code`) |
| `doc_number_pattern` | varchar(50) | Vzorec čísla dokladu — viz placeholdery níže |
| `reset_scope` | enumString(15) → `docs.core.resetScopes` default `fiscal_year` | `none` (průběžný counter) / `fiscal_year` (restart každý rok) |

### `validity`

`valid_from`, `valid_to` — volitelné období platnosti řady.

### `sending`

Odesílatel dokladů řady při odeslání e-mailem (#90 D39) — viz
`docs/mail/outbound.md` → Odesílatel záznamu.

| Sloupec | Typ | Popis |
|---|---|---|
| `email_from` | varchar(200), nullable | „Odesílat z“ — NULL = automaticky (výchozí adresa `mail.defaultFrom`), jinak jedna z povolených adres |
| `email_from_name` | varchar(200), nullable | Jméno v hlavičce From; NULL = název vlastní firmy |

Uložit jde jen adresa, ze které zdroj dat smí odesílat (výchozí adresa
nebo aktivní odesílatel pošty). Když odesílatel později přestane být
aktivní, řada si adresu nechá a odeslání dokladu skončí chybou
`SENDER_NOT_ALLOWED` — ne tichým přechodem na výchozí adresu.

### `docKind` — druh dokladu (#197 D7)

| Sloupec | Typ | Popis |
|---|---|---|
| `doc_kind_mode` | enumString(10) → `docs.core.docKindModes`, default `choose` | Jak nové doklady řady dostanou druh: `none` žádný, `fixed` vždy výchozí druh řady (formulář dokladu ho nedovolí změnit), `choose` výchozí druh jako návrh |
| `doc_kind` | int, nullable → `docs_core_kinds` | Výchozí druh dokladů řady; v režimu `fixed` povinný, v režimu `none` se při uložení nuluje |

Režim řídí formulář dokladu a výchozí hodnotu (`DocKinds::ofSeries()`),
validace dokladu ho nevynucuje. Řady z provisionerů a řady z doby před
sloupcem mají `choose` bez výchozího druhu — doklady jsou bez druhu, dokud
ho uživatel nevybere. Datové sady režim ani výchozí druh nepřenášejí
(řady sada nenese).

### `automation`

| Sloupec | Typ | Popis |
|---|---|---|
| `auto_author` | int, nullable, ref → `core_system_users` | Autor dokladů řady vystavených bez přihlášeného uživatele (#93 D11); NULL = globální nastavení `docs.autoAuthor` |

Pořadí řada → nastavení → bez autora drží `DocAuthorResolver`
(`docs/document-system.md` → Autor dokladu). Neaktivní uživatel se
nepoužije.

### `lineage`

Původ záznamu (#185 D70, D110; kontrakt v `docs/table-definitions.md` § 9)
— obojí nullable a systémové, index `idx_source` nad dvojicí.

| Sloupec | Typ | Popis |
|---|---|---|
| `source_kind` | enumString(40) → `core.system.sourceKinds`, nullable | Druh zdroje; převod zapisuje `import.<druh zdroje>` |
| `source_ref` | varchar(60), nullable | Klíč ve zdroji — u převodu klíč položky mapy řad (id řady ve zdroji) |

Řadu s původem z převodu založila oblast **Číselné řady** převodu dat
(`docs/import-converter.md` § 6a) a převod ji podle původu páruje: nese
kód z hodnot konektoru (`NumberSeriesDocument` ho validuje jako ruční —
tvar a jedinečnost — a `NumberSeriesCodeBackfill` ho nepřepisuje). Řada
bez původu patří lidem a provisionerům; původ se zapisuje jen při založení.

### Systémové

`docState`, `docStateMain` (default 10/1).

## Vzorec čísla dokladu

| Placeholder | Zdroj | Příklad |
|---|---|---|
| `%D` | `doc_id_code` z cfgItem `docs.core.docTypes` | `1` (FVB), `2` (FPB) |
| `%C` | `doc_number_code` na řadě | `A`, `EUR` |
| `%y` | Rok 2-místně z `fiscal_years.doc_number_prefix` | `26` |
| `%Y` | Rok 4-místně | `2026` |
| `%3..%6` | `sequence_number` doplněný nulami | `0001`, `00001` |

Default vzorec pro nový typ je `%D%y%C%4` (přidělován provisionerem
z `docs.core.docTypes.{type}.doc_number_pattern_default`).

Vzorec vyhodnocuje a validuje jádro `Shipard\Core\Numbering\NumberPattern`
(`src/Core/Numbering/`, #110 D17, `docs/architecture.md` §8): obecné
placeholdery (`%C`, `%y` / `%Y`, `%3`–`%6`) zná jádro, `%D` (kód typu
dokladu) a popisek roku z `FiscalYearLookup` (`economy.codebooks`) dodává
`Shipard\Module\Docs\Core\Numbering\DocNumberFormula` — **jeden výpočet
čísla ze vzorce**: volá ho `DocDocument::resolvePattern` při přidělení čísla
a `numberOfSeries()` odpoví každému, kdo potřebuje vědět, jaké číslo by řada
dala dokladu s daným pořadím (převod dokladů přebírá pořadí čísla ze zdroje
jen tehdy, když ho vzorec řady dá přesně, #185 D111). Přidělení pořadí viz
[docs_core_number_counters](docs_core_number_counters.md).

## Validace

Implementováno v `NumberSeriesDocument::validate`; vzorec a kód řady
kontroluje `NumberPattern::validate` (texty a kódy chyb `required` /
`unknown_placeholder` žijí tam, dokument je jen mapuje na sloupce).
Pravidlo „`%C` vyžaduje kód“ (`required_for_pattern`) řady dokladů
vypínají (`codeRequired: false`, #197 U7) — drží ho jen řady zakázek
a druhy smluv:

- `name`, `doc_type`, `doc_number_pattern` jsou povinné
- `%C` s prázdným `doc_number_code` je platné (výchozí řady z provisioneru)
- **Kolize čísel** (`number_collision` u `doc_number_code`): řada, která
  skončí v živém stavu (Koncept, V pořádku, V opravě), nesmí mít po
  dosazení kódu za `%C` (`NumberPattern::withCode()`) stejný vzorec jako
  jiná živá řada téhož `doc_type`; hláška jmenuje kolidující řadu.
  Archivované a smazané řady se neporovnávají, řada ukládaná do archivu
  nebo koše se nekontroluje. Přechod stavu tlačítkem jde mimo dokument
  a kontrolu mine
- Vzorec smí obsahovat jen známé placeholdery (`D`, `C`, `y`, `Y`, `3`, `4`, `5`, `6`)
- `reset_scope` je `none` nebo `fiscal_year`
- `valid_from <= valid_to`
- `doc_kind_mode` je hodnota číselníku; `fixed` vyžaduje `doc_kind`
  (`required`); druh musí existovat (`not_found`), nesmí být v koši
  (`invalid_state`) a musí patřit typu dokladu řady
  (`doc_kind_type_mismatch`)

## Indexy

- `idx_doc_type` — `(doc_type)`, lookup per typ
- `idx_source` — `(source_kind, source_ref)`, párování řad převzatých převodem
- `idx_binding_cash_desk` — `(doc_type, cash_desk)`, „řady pokladny X typu Y"
  (provisioner, denormalizace, import)
- `idx_binding_warehouse` — `(doc_type, warehouse)`, totéž pro sklad
- `idx_doc_state` — `(docStateMain ASC, name ASC)`, viewer řazení

## Provisioner

`NumberSeriesProvisioner` (volaný z `ds-upgrade`) idempotentně zajistí, že
pro každý typ dokladu z cfgItem `docs.core.docTypes` existuje aspoň
jedna řada (kromě `Smazáno`, docState=90). Default je vytvořena rovnou
jako `V pořádku` (40/3) s patternem z `doc_number_pattern_default`.

Uživatel si může výchozí řadu zarchivovat a založit vlastní; provisioner
pak nezasáhne. Typy se `series_binding` tento provisioner **přeskakuje**.

Pravidlo je **„jen typ bez řady“**: typ, který řadu mimo Smazáno má — i
řadu převzatou převodem ze zdroje (#185 D110) —, další nedostane. Po
skončení režimu převodu tak `ds-upgrade` doplní jen typy, kterým zdroj
řadu nedal, a nic nezdvojí.

Co by `provision()` založil, řekne bez zápisu **`plan()`** (jeden dotaz —
nevázané typy bez řady mimo Smazáno, v pořadí konfigurace); obě metody
čtou totéž pravidlo. **`codes()`** vrací kódy výchozích řad všech
nevázaných typů bez ohledu na tabulku. Na obou stojí plnič výchozích dat
převodu `numberSeries` (`imports.core`, `Areas\Standard\NumberSeriesFill`
— `docs/import-converter.md` § 6a).

### Vázané řady — `BoundNumberSeriesProvisioner`

Pro každý typ se `series_binding` a každou entitu ve stavu `V pořádku`
(pokladna / sklad, `docState = 40`) zajistí řadu (`doc_type`, FK) mimo
stav Smazáno. Nová řada: `name` = „{název typu} — {kód entity}",
`doc_number_code` = kód entity (do `%C`; žádný nový placeholder),
`doc_number_pattern` z `doc_number_pattern_default` typu, `reset_scope`
`fiscal_year`, stav 40/3. Idempotentní, vrací `{created, existing}`.

Spouští se:

- z `ds-upgrade` **i pod `skipProvisioning`** (řady jsou infrastruktura,
  kterou import dokladů potřebuje — dohledává řadu podle typu a kódu
  pokladny);
- z `CashDeskSeriesEventHandler` (`documentEventHandlers` docs.core na
  tabulce `economy_codebooks_cash_desks`, event `afterSave`) — pokladna
  uložená do stavu 40 dostane řady hned, bez `ds-upgrade`.

Přejmenování pokladny (změna `code`) se do `doc_number_code` existující
řady **nepropaguje** — čísla vydaných dokladů se nesmí měnit. Vazby jsou
obecné přes `NumberSeriesDocument::BINDINGS` (binding → tabulka); sklad
nevyžaduje žádný další kód, jen typ dokladu se `series_binding: warehouse`.

## Související

- [docs_core_heads](docs_core_heads.md) — odkazuje sem přes `number_series`
- [docs_core_number_counters](docs_core_number_counters.md) — atomický counter per řadu+rok
- [NumberSeriesDocument](../src/NumberSeriesDocument.php), [NumberSeriesForm](../src/NumberSeriesForm.php), [NumberSeriesViewer](../src/NumberSeriesViewer.php), [NumberSeriesProvisioner](../src/NumberSeriesProvisioner.php)
- `docs/docs-mvp.md` sekce 5 — kompletní design číselných řad
