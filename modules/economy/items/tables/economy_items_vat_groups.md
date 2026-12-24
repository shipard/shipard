# Tabulka: Daňové skupiny (economy_items_vat_groups)

Číselník daňových skupin položek (#223). Skupina říká, **jak se položka
daní** — kód DPH se z ní určuje až k zemi a datu
(`VatGroupResolver`, viz [README modulu](../README.md) → Daňové skupiny).

`tableId = 499`. Stavový model: `core.system.docStatesArchive`. Přechody
stavů běží přes dokument (`stateTransitionsRunDocumentHooks`), aby koš
prošel validací.

## Struktura

| Sloupec | Typ | Popis |
|---|---|---|
| `name` | varchar(100), NOT NULL | Název skupiny (např. „Knihy“) |
| `code` | varchar(25), UNIQUE | Kód skupiny — přirozený klíč záznamu (`exchangeKey`), viz níže |
| `system_code` | varchar(25), nullable, UNIQUE | Vyplněný = **základní skupina** dodaná Shipardem; `NULL` = vlastní |
| `notice` | varchar(250), nullable | Poznámka |
| `sort_order` | smallint, default 1000 | Pořadí v číselníku a v nabídce na položce; základní skupiny mají 10–50 |
| `source_kind` | enumString(40), systémový | Původ záznamu — druh zdroje |
| `source_ref` | varchar(60), systémový | Původ záznamu — klíč ve zdroji |

## Základní a vlastní skupina

**Základní skupina** (`system_code` vyplněný) je řádek číselníku **bez
řádků přiřazení** (U1): kódy DPH má v konfiguraci země — sekce
`itemVatGroups` v [`world.vat`](../../../world/vat/README.md). Položka tak
odkazuje vždy na tutéž tabulku a změna legislativy nepotřebuje migraci.
Dnes: `standard`, `reduced`, `exemptWithCredit`, `exempt`, `outOfScope`.

- `system_code` nejde nastavit ani změnit (`invalid_value`) — zakládá ho
  jen `VatGroupsProvisioner`,
- kód základní skupiny je pevný a rovná se `system_code`,
- základní skupinu nejde dát do koše (`system_group`) a řádek přiřazení
  k ní `VatGroupRowDocument` odmítne,
- formulář místo sub-tabulky ukáže přiřazení z konfigurace jen ke čtení.

**Vlastní skupina** má přiřazení v
[economy_items_vat_group_rows](economy_items_vat_group_rows.md).

## Kód skupiny

`code` je přirozený klíč: tvar hlídá `RecordCode` (bez mezer, `@`
a dvojtečky), nejvýš 25 znaků, unikátní. Sloupec je `nullable` jen kvůli
pořadí `ds-upgrade`; kód doplní `VatGroupDocument::beforeSave()` přes
`VatGroupCodeGenerator`:

- základní skupina: `system_code`,
- ostatní: z názvu bez diakritiky a malými písmeny (`Knihy` → `knihy`),
  obsazený kód dostane příponu (`-2`, …), název bez použitelného znaku dá
  `group`. Obsazený je i systémový kód jiné skupiny.

Formulář kód nové skupiny navrhne, jakmile má název.

Vedle kódu jde skupinu hledat **systémovým kódem**
(`exchangeLookupColumns: ["system_code"]` — reference
`"@system_code:reduced"`): tak na základní skupinu odkazuje převod.
Datové sady nesou jen vlastní skupiny (`setup/vat_groups.jsonc`,
`docs/datasets.md`).

## Koš a archiv

Skupinu, kterou nese položka mimo koš, nejde smazat (`in_use`, U7).
Archivovat jde: nově se na položce nenabízí (`VatGroupDocument::LIVE_STATES`
= Koncept, V pořádku, V opravě), položky ji drží dál a resolver z ní kód
dává beze změny.

## Výchozí data

`VatGroupsProvisioner` (provisioner modulu, `provisioners` v
`module.jsonc`) založí při `ds-upgrade` základní skupiny **země zdroje
dat** ve stavu V pořádku — idempotentně podle `system_code` (existující
řádek, i v koši, se nezakládá znovu; obsazený kód se přeskočí). Běží
i pod `skipProvisioning`; **v režimu převodu nezakládá nic** (U4) — tam
je založí převod: plnič `vatGroups` oblasti Daňové skupiny volá
`VatGroupsProvisioner::plan()` a `create()` (U34), pravidlo „která skupina
chybí“ zůstává v provisioneru. Země bez konfigurace DPH nedostane žádnou.

## Indexy

| Index | Typ | Sloupce |
|---|---|---|
| `unq_code` | unique | `code` |
| `unq_system_code` | unique | `system_code` |
| `idx_source` | index | `source_kind`, `source_ref` |
| `idx_doc_state` | index | `docStateMain`, `sort_order`, `name` |
| `ft_name` | fulltext | `name` |

## Návaznosti

| Tabulka | Vazba | Popis |
|---|---|---|
| [economy_items](economy_items.md) | `items.vat_group → vat_groups.id` | Položky ve skupině |
| [economy_items_vat_group_rows](economy_items_vat_group_rows.md) | `rows.vat_group → vat_groups.id` | Přiřazení kódů vlastní skupiny |
