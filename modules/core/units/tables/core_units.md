# Tabulka: Měrné jednotky (core_units)

Číselník měrných jednotek používaných napříč systémem. Každý záznam
patří do jedné **veličiny** (`quantity`) a může mít koeficient pro
převody na základní jednotku téže veličiny.

`tableId = 310`. Stavový model: `core.system.docStatesArchive`.

## Struktura

### Identifikace (identity)

| Sloupec | Typ | Popis |
|---|---|---|
| `name` | varchar(50), NOT NULL | Český / anglický název jednotky (Kilogram, Meter, …) |
| `shortcut` | varchar(20), NOT NULL | Zkratka pro UI a doklady (kg, m, l, hod, …) |
| `code` | varchar(25), UNIQUE | **Kód jednotky — přirozený klíč** (`exchangeKey`, #185 D138). Systémová jednotka ho má rovný `system_code`, ostatním ho dá generátor ze zkratky. |
| `system_code` | varchar(25), UNIQUE | Stabilní identifikátor systémové jednotky. NULL = uživatelská jednotka. |

### Původ záznamu (lineage)

| Sloupec | Typ | Popis |
|---|---|---|
| `source_kind` | enumString(40), NULL | Odkud jednotka pochází (`import.<druh zdroje>`); NULL = založená člověkem nebo provisionerem |
| `source_ref` | varchar(60), NULL | Klíč jednotky ve zdroji |

Kontrakt dvojice je v [table-definitions.md](../../../../docs/table-definitions.md)
§ 9 → Původ záznamu. Jednotku s původem založil převod z jiného systému
(vlastní jednotka zdroje, #185 D137) — systémové jednotky původ nemají.

### Veličina (quantity)

| Sloupec | Typ | Popis |
|---|---|---|
| `quantity` | enumString(10), NOT NULL | Klíč v [`core.units.quantities`](../config/quantities.jsonc) — weight, volume, length, area, time, energy, count, other |
| `coefficient` | numeric(20, 10) | Koeficient pro převod na základní jednotku téže veličiny. NULL = nepřevoditelná jednotka (typicky `time`). |
| `is_base` | boolean | true = základní jednotka veličiny; v rámci jedné veličiny by měla být max jedna |

## Indexy

| Index | Typ | Sloupce |
|---|---|---|
| `unq_code` | unique | `code` |
| `unq_system_code` | unique | `system_code` |
| `idx_source` | index | `source_kind`, `source_ref` |
| `idx_quantity` | index | `quantity` ASC, `is_base` DESC |
| `idx_doc_state` | index | `docStateMain` ASC, `name` ASC |

## Význam `system_code`

`NOT NULL` = systémová jednotka — záznam pochází ze
[`unitsSeed.jsonc`](../config/unitsSeed.jsonc), provisioner ho při
`ds-upgrade` zajistí (vloží, pokud chybí; respektuje, pokud uživatel
záznam zarchivoval). Hodnota `system_code` je v UI readOnly.

`NULL` = uživatelská jednotka — provisioner se jí nedotýká.

Podle systémového kódu jde jednotku **odkázat odjinud** — tabulka ho
deklaruje v `exchangeLookupColumns`, takže reference `"@system_code:pcs"`
najde kus (`ReferenceResolver`; převod z jiného systému tak posílá
jednotku položky, #185 D102, D105).

## Kód jednotky (`code`)

Přirozený klíč jednotky (`exchangeKey`, #185 D138) — podle něj jednotku
najde reference `"@<kód>"` a mapa převodu z jiného systému. Uživatelská
jednotka systémový kód nenese, proto klíčem není `system_code`.

- **Systémová jednotka** má kód rovný systémovému kódu (`pcs`, `hr`) a ve
  formuláři je jen ke čtení; jiný kód dokument odmítne.
- **Ostatní jednotky**: kód navrhne generátor (`UnitCodeGenerator`) ze
  zkratky — malá písmena bez diakritiky, znaky mimo `a-z0-9._` jako
  pomlčka, okrajové oddělovače pryč (`měs.` → `mes`, `Os / hod` →
  `os-hod`, `m²` → `m2`); prázdná zkratka → název, jinak `unit`. Kolizi
  řeší přípona (`RecordCode::unique()` — `ks-2`). Formulář nové jednotky
  kód předvyplní při změně zkratky nebo názvu; člověk ho smí přepsat.
- Tvar hlídá `Core\Database\RecordCode` (bez mezer, `@` a dvojtečky),
  délka nejvýš 25 znaků. Jedinečnost je bez ohledu na velikost písmen
  **a proti kódům i systémovým kódům** ostatních jednotek včetně koše —
  vlastní jednotka nesmí zabrat kód, který patří (nebo bude patřit)
  systémové jednotce.
- Kód nejde vymazat. Jednotce bez kódu (vložené mimo `Document`, zdroj dat
  před zavedením sloupce) ho doplní `UnitCodeBackfill` — `ds-upgrade` ho
  volá vždy, i pod `skipProvisioning`.
- **Provisioner a kód držený vlastní jednotkou:** systémovou jednotku
  seedu, jejíž kód už nese jiná jednotka jako svůj `code`, provisioner
  nezakládá (unikátní index by ji odmítl) a bere ji jako existující.
  V běžném zdroji dat to nenastane — systémové jednotky vznikají dřív než
  vlastní; ve zdroji dat převodu rozhodne člověk, jestli vlastní jednotku
  přejmenuje (kód změní) a nechá výchozí doplnit.

## Význam `coefficient` a `is_base`

Sloupec `coefficient` udává, kolik **základních** jednotek téže
veličiny tato jednotka představuje:

- `kg` (weight, base): `coefficient = 1`, `is_base = true`
- `g` (weight): `coefficient = 0.001` — 1 g = 0,001 kg
- `t` (weight): `coefficient = 1000` — 1 t = 1000 kg

`is_base = true` označuje "základní" jednotku veličiny — o její koeficient
by mělo být `1`. Pro veličinu `time` neexistuje žádná základní jednotka
(převod mezi hodinou, dnem a měsícem není exaktní); její členy mají
`coefficient = NULL`.

## Návaznosti

| Tabulka | Vazba | Popis |
|---|---|---|
| [economy_items](../../../economy/items/tables/economy_items.md) | `items.unit → units.id` | Měrná jednotka pro položku katalogu |
| převod z jiného systému (`imports.core`) | oblast plánu `units` | Výchozí jednotky plničem, vlastní jednotky zdroje mapou — [import-converter.md](../../../../docs/import-converter.md) § 6a → Krok Položky |
