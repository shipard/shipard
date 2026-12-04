# Tabulka: Druhy položek (economy_items_kinds)

Číselník druhů položek. Druh slouží jako uživatelsky pojmenovatelný
"kbelík" — např. *Konzultace IT*, *Materiál*, *Energie* — a každý druh
patří do právě jednoho systémového **typu** (`item_type`).

`tableId = 312`. Stavový model: `core.system.docStatesArchive`.

## Struktura

| Sloupec | Typ | Popis |
|---|---|---|
| `name` | varchar(100), NOT NULL | Název druhu (např. "Konzultace IT") |
| `code` | varchar(25), UNIQUE | Kód druhu — přirozený klíč záznamu (`exchangeKey`), viz níže |
| `item_type` | enumInt, default 3 | Typ — viz [`economy.items.itemTypes`](../config/itemTypes.jsonc): 0 Služba, 1 Zásoba, 2 Účetní, 3 Ostatní |
| `valid_from` | date | Platnost od |
| `valid_to` | date | Platnost do |
| `system_code` | varchar(25), UNIQUE | NULL = uživatelský druh; NOT NULL = systémový (provisioner) |
| `source_kind` | enumString(40), systémový | Původ záznamu — druh zdroje (`import.<druh zdroje>`), viz níže |
| `source_ref` | varchar(60), systémový | Původ záznamu — klíč ve zdroji |

## Kód druhu

`code` je přirozený klíč druhu (#185 D105): podle něj na druh odkazují
mapy převodu a reference `"@kód"`. Tvar hlídá `RecordCode` (písmena bez
diakritiky, číslice, tečka, pomlčka, podtržítko), nejvýš 25 znaků, unikátní
bez ohledu na velikost písmen — i proti druhům v koši. Sloupec je
`nullable` jen kvůli pořadí `ds-upgrade`; povinnost drží `ItemKindDocument`.

Kód přiděluje `ItemKindCodeGenerator` — jedno pravidlo pro formulář,
dokument i doplnění:

- **systémový druh** má kód pevný, rovný `system_code`; dokument jiný kód
  odmítne a formulář ho ukazuje jen ke čtení,
- **ostatní druhy** dostanou kód z názvu: bez diakritiky, malými písmeny,
  ostatní znaky jako pomlčka (`Konzultace IT` → `konzultace-it`); obsazený
  kód dostane příponu (`-2`, `-3`, …), název bez použitelného znaku dá
  `kind`. Obsazený je i systémový kód jiného druhu.

Formulář kód nového druhu navrhne, jakmile má název; prázdný kód při
uložení doplní dokument. Vyplněný kód se sám nepřepisuje a vymazat nejde.
Druhům bez kódu (z doby před sloupcem, založeným mimo `Document`) ho při
každém `ds-upgrade` doplní `ItemKindCodeBackfill` — živé druhy před košem.

## Původ záznamu

Dvojice `source_kind` + `source_ref` podle kontraktu původu
(`docs/table-definitions.md` § 9, #185 D70): druh založený převodem
z jiného systému nese `import.<druh zdroje>` a klíč typu položky ve zdroji.
Druh bez původu patří lidem — systémové druhy z provisioneru i druhy
založené ručně původ nemají.

## Pravidlo: změna `item_type`

`item_type` u druhu nelze změnit, pokud existuje **alespoň jedna
položka** s tímto druhem. `ItemKindDocument::validate` ověřuje:

```sql
SELECT COUNT(*) AS n FROM economy_items WHERE item_kind = :id
```

Při pokusu o změnu na použitém druhu vrátí validátor chybu s kódem
`in_use` a HTTP 422.

V UI je pro **existující záznam** pole `item_type` vždy readOnly
(jednodušší UX); validace v Document zachytí i případ, kdy by někdo
omezení obešel přímým API voláním.

## Systémové druhy

Provisioner při `ds-upgrade` zajistí 4 systémové druhy — jeden per
`item_type`, s kódem rovným `system_code`. Druh seedu bere jako existující,
když ho drží řádek se stejným `system_code` **nebo se stejným kódem**
(v jakémkoli stavu) — kód může držet druh převzatý převodem a druhý řádek
s týmž kódem unikátní index nedovolí:

| `system_code` | Název (cs) | `item_type` |
|---|---|---|
| `service`    | Služba         | 0 (Služba) |
| `stock`      | Zásoba         | 1 (Zásoba) |
| `accounting` | Účetní položka | 2 (Účetní) |
| `other`      | Ostatní        | 3 (Ostatní) |

Systémové druhy slouží jako fallback — uživatel může vytvořit vlastní
druhy, ale ani po smazání systémového druhu se v UI neztratí cesta
k položkám daného typu.

## Indexy

| Index | Typ | Sloupce |
|---|---|---|
| `unq_code` | unique | `code` |
| `unq_system_code` | unique | `system_code` |
| `idx_source` | index | `source_kind`, `source_ref` |
| `idx_item_type` | index | `item_type` |
| `idx_doc_state` | index | `docStateMain` ASC, `name` ASC |
| `ft_name` | fulltext | `name` |

## Návaznosti

| Tabulka | Vazba | Popis |
|---|---|---|
| [economy_items](economy_items.md) | `items.item_kind → kinds.id` | Položky daného druhu |
