# Tabulka: Přiřazení kódů DPH (economy_items_vat_group_rows)

Řádky **vlastní** daňové skupiny (#223 D1, D3): pro zemi a období říkají,
který kód DPH skupina nese. Základní skupina řádky nemá — její přiřazení
je v konfiguraci země (viz
[economy_items_vat_groups](economy_items_vat_groups.md)).

`tableId = 500`. Tabulka je `hideFromNavigation: true` — spravuje se jen
ze sub-tabulky **Kódy DPH** ve formuláři skupiny.

## Struktura

| Sloupec | Typ | Popis |
|---|---|---|
| `vat_group` | int, NOT NULL, ref → `economy_items_vat_groups` | Skupina; po založení řádku se nemění |
| `country` | enumString(2), NOT NULL, default `cz`, `world.base.countries` | Země, pro kterou přiřazení platí; nový řádek dostane zemi zdroje dat |
| `valid_from` | date, nullable | Platnost od, včetně; prázdné = bez omezení |
| `valid_to` | date, nullable | Platnost do, včetně; prázdné = bez omezení |
| `vat_code` | varchar(20), NOT NULL | Kód DPH (`cz-124`) — typ a délka jako `docs_core_rows.vat_code` |

Sloupec země je tu od začátku kvůli budoucímu OSS (D5); dnes se nabízí
jen země s konfigurací DPH, tedy Česko.

## Pravidla (`VatGroupRowDocument`)

- **Skupina** musí existovat a nesmí být základní (`system_group` na
  `_form`).
- **Země** musí mít konfiguraci DPH (`invalid_value`).
- **Kód DPH** musí být z nabídky `VatRateResolver::itemVatCodes()` (U5):
  tuzemský výstup, ne skrytý, ne tuzemské přenesení daňové povinnosti —
  to závisí na odběrateli a chce předmět plnění. „Mimo DPH“ v nabídce je
  (kauce, vratný obal).
- **Platnost:** `valid_from` nesmí být po `valid_to`; intervaly téže
  skupiny a země se **nesmí překrývat** (`overlap`, meze včetně, prázdná
  mez = nekonečno). Navazující intervaly projdou, jiná země se nepočítá.
  Jediné porovnání je `VatGroupRowDocument::overlaps()`.

Řádek **nehlídá, že kód má v intervalu sazbu** (U13): řádek s `cz-311`
bez konce platnosti je platný, i když kód od roku 2024 sazbu nemá.
Resolver kód vrátí a kdo sazbu potřebuje (`ItemVatRate`), dostane důvod
`noRate`.

Mezera mezi intervaly je dovolená a znamená, že skupina k datu **kód
nemá** (`noCode`) — nic se za něj nedosazuje (D12).

## Indexy

| Index | Typ | Sloupce |
|---|---|---|
| `idx_vat_group` | index | `vat_group`, `country`, `valid_from` |

## Návaznosti

| Tabulka | Vazba | Popis |
|---|---|---|
| [economy_items_vat_groups](economy_items_vat_groups.md) | `rows.vat_group → vat_groups.id` | Skupina, které řádek patří |
