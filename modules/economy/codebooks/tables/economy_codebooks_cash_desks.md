# Tabulka: economy_codebooks_cash_desks

Pokladny pro hotovostní operace se stavy dokumentů
(`core.system.docStatesArchive`). Záznamy vznikají ručně přes UI jako
`Koncept` (10), uživatel je manuálně přepne do `V pořádku` (40).
Hlavička dokladu (`docs_core_heads.cash_desk`) na pokladnu odkazuje —
u typů s řadou vázanou na pokladnu systémově (z řady), u faktur při
platbě Hotovostí.

Přechody stavu jdou přes Document lifecycle
(`stateTransitionsRunDocumentHooks: true`), aby na uložení do stavu 40
reagoval handler modulu `docs.core` (`CashDeskSeriesEventHandler`,
event `afterSave`) a založil pokladně číselné řady vázaných typů
dokladu — viz `modules/docs/core/tables/docs_core_number_series.md`.
`economy.codebooks` na `docs.core` nezávisí; vazba je jednosměrná.

## Sloupce

### Skupina `identity`

| Sloupec | Typ | Popis |
|---|---|---|
| `code` | varchar(10), UNIQUE | Krátký kód pro selecty (`HP1`, `EUR`) |
| `name` | varchar(150) | Název pokladny |
| `notice` | varchar(250) NULL | Poznámka (kontakt na pokladníka, číslo smlouvy, …) |

### Skupina `settings`

| Sloupec | Typ | Popis |
|---|---|---|
| `currency` | varchar(3) default `'czk'` | ISO 4217 lowercase |
| `is_default` | boolean default 0 | Výchozí pokladna pro danou měnu — vynucené unikátně per měna v `afterPersist` |
| `valid_from` | date NULL | Platnost od |
| `valid_to` | date NULL | Platnost do |
| `sort_order` | smallint default 0 | Pořadí pro řazení ve výpisu |
| `accounting_account` | int NULL → `economy_accounting_accounts` | **Extension z `economy.accounting`** — analytický účet pokladny (211xxx), protiúčet hotovostních operací pro účtovací engine. Bez modulu sloupec ani pole ve formuláři neexistují. Lookup omezený na analytiky `211`, `CashDeskDocument` tvrdě validuje. |

### Skupina `lineage` (původ záznamu)

| Sloupec | Typ | Popis |
|---|---|---|
| `source_kind` | enumString(40), NULL | Odkud pokladna pochází (`import.<druh zdroje>`); NULL = založená člověkem |
| `source_ref` | varchar(60), NULL | Klíč pokladny ve zdroji |

Kontrakt dvojice je v [table-definitions.md](../../../../docs/table-definitions.md)
§ 9 → Původ záznamu. Pokladnu s původem založil převod z jiného systému
(oblast Pokladny, #185 D141) — i pokladnu, kterou zdroj vede v archivu:
Převést ji založí V pořádku (dostane číselné řady) a hned přesune do
archivu.

### Systémové (bez skupiny)

| Sloupec | Typ | Popis |
|---|---|---|
| `docState` | tinyint default 10 | Stav dokumentu (Koncept 10, V pořádku 40, …) |
| `docStateMain` | tinyint default 1 | Sortovací sloupec stavů |

## Indexy

- `unq_code` UNIQUE na `code`
- `idx_source` na `source_kind`, `source_ref` — párování řádku s položkou
  mapy převodu
- `idx_sort_order` na `sort_order ASC, name ASC` — výchozí řazení
  ve výpisu (uživatelské pořadí, abecedně podle názvu)
- `idx_doc_state` na `docStateMain ASC, sort_order ASC` — viewer řadí
  aktivní záznamy nahoře, pak podle pořadí

## Pravidla

- `code` je UNIQUE — pokus o duplicitu vrátí 422 s pochopitelnou chybou.
- `currency` je lowercase regex `^[a-z]{3}$` — v UI zatím prostý
  text input s defaultem `czk`, picker přijde později jako globální
  vylepšení.
- `is_default = 1` je unikátní **per měna**: při uložení záznamu jako
  default `CashDeskDocument::afterPersist` automaticky odznačí ostatní
  defaulty se stejnou měnou. Logika běží v transakci se save, takže je
  atomická (rollback funguje při výjimce).
- `valid_from <= valid_to` (validace v `CashDeskDocument`).
- `code`, `name`, `notice` se v `beforeSave` trimují; `currency` se
  normalizuje na lowercase.

## Související

- [CashDeskDocument](../src/CashDeskDocument.php) — validace + default-per-currency uniqueness
- [forms/economy_codebooks_cash_desks.jsonc](../forms/economy_codebooks_cash_desks.jsonc) — deklarativní edit form
- Hlavička pokladního dokladu (přijde s dokladovým modulem) bude
  obsahovat FK na tuto tabulku.
