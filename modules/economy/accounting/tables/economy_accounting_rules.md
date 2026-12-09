# Tabulka: economy_accounting_rules

Pravidla účtování (#197 D1–D6, D9, U9–U16) — upřesňují účet, na který vede
maska účtovacího předpisu: „místo syntetiky 602 účtuj na 602006, když druh
položky = Ubytování“. Jedna tabulka na zdroj dat; hlavička × řádek není
vlastnost pravidla, ale řádku deníku — určuje jen, které podmínky jdou
použít (U12).

Stavy `core.system.docStatesArchive`. Pravidlo platí v Konceptu, V pořádku
a V opravě; archivované a smazané se neuplatní (U9). Přechody stavů jdou
přes dokument (`stateTransitionsRunDocumentHooks`) — obnova z archivu
a koše projde kontrolou duplicity.

Pravidlo nemá název ani přirozený klíč — popisek záznamu je věta pravidla
(`Shipard\Core\Accounting\RuleDescription`), kterou skládá viewer, formulář
i Zaúčtování. `displayPattern` `{synthetic}` je jen záloha. Výměnný formát
ani datové sady pravidla nenesou (mimo rozsah etapy 2). **Převod z jiného
systému** (#185 D157, #197 etapa 3) zakládá pravidla jako závislé záznamy
druhů — oblastí Druhy položek (`item_kind`) a Druhy dokladů (`doc_kind`)
plánu převodu, jen s modulem `economy.accounting`. Pravidlo dostane jen
druh, který převod zakládá; cíl jde z mapy účtů a zápis cestou
`AccountingRuleDocument` jako uložení formuláře
(`docs/import-converter.md` § 6a → Krok Položky, Krok Příprava dokladů).
Pravidlo bez druhu převod nenese.

## Sloupce

### Skupina `rule`

| Sloupec | Typ | Popis |
|---|---|---|
| `synthetic` | varchar(6) | Syntetika z předpisu (účet úrovně 3) — klíč pravidla; první tři znaky první masky záznamu `accounts`, který předpis pro řádek deníku vybral (U12) |
| `account` | int NULL → `economy_accounting_accounts` | Cílový analytický účet. Sloupec je nullable kvůli prázdnému formuláři, povinnost hlídá dokument |

### Skupina `conditions`

Prázdná podmínka = libovolná hodnota. Které podmínky existují, odkud se
bere hodnota pro řádek deníku a jakou mají přednost, říká cfgItem
`economy.accounting.ruleConditions` složený z `accountingRuleConditions`
v `module.jsonc` (U10). Modul přidá vlastní podmínku extension této tabulky
a deklarací.

| Sloupec | Typ | Podmínka (`id`) | Zdroj hodnoty | Priorita |
|---|---|---|---|---|
| `item` | int NULL → `economy_items` | `item` | `row.item` | 70 |
| `item_kind` | int NULL → `economy_items_kinds` | `itemKind` | `item.item_kind` | 60 |
| `operation` | enumString(40) NULL → `docs.core.rowOperations` | `operation` | `row.operation` | 50 |
| `doc_kind` | int NULL → `docs_core_kinds` | `docKind` | `head.doc_kind` | 40 |
| `partner` | int NULL → `base_persons_persons` | `partner` | `line.partner` (osoba řádku deníku, U13) | 30 |
| `doc_type` | enumString(20) NULL → `docs.core.docTypes` | `docType` | `head.doc_type` | 20 |
| `currency` | enumString(3) NULL → `world.base.currencies` | `currency` | `head.doc_currency` | 10 |

### Skupina `validity`

| Sloupec | Typ | Popis |
|---|---|---|
| `valid_from` | date NULL | Platnost od — podle účetního data dokladu (D6) |
| `valid_to` | date NULL | Platnost do |
| `note` | varchar(250) NULL | Poznámka |

### Skupina `lineage` — původ záznamu

| Sloupec | Typ | Popis |
|---|---|---|
| `source_kind` | enumString(40) → `core.system.sourceKinds`, nullable, `system` | Druh zdroje — u pravidla založeného převodem `import.<druh zdroje>` |
| `source_ref` | varchar(60), nullable, `system` | Klíč ve zdroji — u převodu klíč závislého řádku od konektoru (např. `<druh>-<syntetika>`) |

Kontrakt původu záznamu (#185 D70, `docs/table-definitions.md` → Původ
záznamu). Detail pravidla s původem má štítek „Převzato převodem“
a záložku Převod (`LineageDetailExtension` doplňku `imports.core`).

### Skupina `reaccount` — poslední přeúčtování (#197 U24)

Stopa posledního běhu `accounting-reaccount --rule=<id>` (akce Přeúčtovat
doklady). Zapisuje jen `Reaccount\RuleReaccountLog` přímým UPDATE — není to
změna pravidla, takže ji neprochází validace, kontrola duplicity ani U19
a formulář sloupce nemá.

| Sloupec | Typ | Popis |
|---|---|---|
| `reaccount_started_at` | datetime NULL, `system` | Začátek běhu |
| `reaccount_finished_at` | datetime NULL, `system` | Konec běhu; začátek bez konce = běží (zámek obsazený) nebo nedokončeno |
| `reaccount_result` | json NULL, `system` | Počty `{candidates, reaccounted, accountingErrors, skippedLocked, failed}`, nebo `{error: notStarted \| busy \| failed}` |

### Systémové

| Sloupec | Typ | Popis |
|---|---|---|
| `docState` | tinyint default 10 | Stav dokumentu |
| `docStateMain` | tinyint default 1 | Sortovací sloupec stavů |

## Indexy

- `idx_synthetic` na `synthetic` — engine načítá pravidla po syntetikách
- `idx_account`, `idx_item`, `idx_item_kind`, `idx_doc_kind`, `idx_partner`
  — dohledání pravidel podle účtu a podmínek s odkazem (karty v #197 D8)
- `idx_source` na `source_kind, source_ref`
- `idx_doc_state` na `docStateMain ASC, synthetic ASC`

## Pravidla (`AccountingRuleDocument`)

- `synthetic` — povinná, v rozvrhu jako účet úrovně 3 mimo koš
  (`synthetic_not_found`).
- `account` — povinný; analytický účet (úroveň 4) v živém stavu
  (`account_invalid`) se stejnou povahou účtu jako syntetika
  (`account_kind_mismatch`, D9, U14). Syntetika cíle se shodovat nemusí —
  311 → 315300 je běžné pravidlo druhu dokladu.
- Hodnota podmínky — u odkazu existující záznam mimo koš, u cfgItemu
  existující klíč (`condition_value_invalid`).
- `valid_from` ≤ `valid_to`.
- Jiné živé pravidlo (stav 10, 40, 80) téže syntetiky se stejnými hodnotami
  všech podmínek (i prázdných) a překrývající se platností = `duplicate_rule`
  s větou toho pravidla (D4). Kontroluje se i při obnově z archivu nebo koše.
- Že řádek deníku z hlavičky nesplní podmínku řádku, se při uložení
  nekontroluje (U12).

## Související

- `src/AccountingRuleDocument.php`; věta pravidla `src/Core/Accounting/RuleDescription.php` v jádře (čte ji i Zaúčtování v `docs.core`).
- Výběr pravidla v enginu: `src/AccountingRuleSet.php` (načtení), `AccountingRuleMatcher.php` (čistý výběr), `AccountingRuleContext.php` (hodnoty zdrojů).
- Nastavení → Účetnictví → Pravidla účtování: `src/AccountingRulesViewer.php`, `src/AccountingRuleForm.php`.
- Deník nese pravidlo ve sloupci `economy_accounting_journal.account_rule`.
- `docs/accounting.md` § 5a — pravidla účtování.
