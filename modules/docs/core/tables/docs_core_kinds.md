# Tabulka: Druhy dokladů (docs_core_kinds)

Číselník druhů dokladů (#197 D7). Druh je uživatelské třídění **uvnitř
typu dokladu** — typ „Faktura přijatá“ × druh „Zálohy na energie“, stejně
jako položka má typ a druh. Doklad bez druhu je běžný doklad.

`tableId = 491`. Stavový model: `core.system.docStatesArchive`.

Druh je podklad pravidel účtování (#197 etapa 2): účet z hlavičky dokladu
(311 → 315xxx, 321 → 325xxx) určí pravidlo s podmínkou Druh dokladu. Do té
doby druh na zaúčtování vliv nemá.

## Struktura

| Sloupec | Typ | Popis |
|---|---|---|
| `name` | varchar(100), NOT NULL | Název druhu (např. „Zálohy na energie“) |
| `code` | varchar(40), UNIQUE | Kód druhu — přirozený klíč záznamu (`exchangeKey`), viz níže |
| `doc_type` | enumString(20), NOT NULL | Typ dokladu — `docs.core.docTypes`; druh patří právě jednomu typu |
| `notice` | varchar(250) | Poznámka |
| `source_kind` | enumString(40), systémový | Původ záznamu — druh zdroje (`import.<druh zdroje>`) |
| `source_ref` | varchar(60), systémový | Původ záznamu — klíč ve zdroji |

Žádné systémové druhy ani provisioner — číselník je po založení zdroje dat
prázdný.

## Kód druhu

`code` je přirozený klíč druhu (U3): výměnný formát dokladu odkazuje druh
jako `kind: "@kód"` (`docs/exchange-format.md` § 5) a datové sady ho nesou
v sekci `setup/` (`doc_kinds.jsonc`). Tvar hlídá `RecordCode` (písmena bez
diakritiky, číslice, tečka, pomlčka, podtržítko), nejvýš 40 znaků, unikátní
bez ohledu na velikost písmen — i proti druhům v koši. Sloupec je
`nullable` jen proto, že prázdný kód doplňuje až dokument při uložení.

Kód přiděluje `DocKindCodeGenerator` z názvu: bez diakritiky, malými
písmeny, ostatní znaky jako pomlčka (`Zálohy na energie` →
`zalohy-na-energie`); obsazený kód dostane příponu (`-2`, `-3`, …), název
bez použitelného znaku dá `kind`. Formulář kód nového druhu navrhne,
jakmile má název; prázdný kód při uložení doplní `DocKindDocument`.
Vyplněný kód se sám nepřepisuje a vymazat nejde.

## Pravidlo: změna `doc_type`

Typ druhu nelze změnit, když druh nese aspoň jedna hlavička dokladu
(`docs_core_heads.doc_kind`) nebo ho má číselná řada jako výchozí druh
(`docs_core_number_series.doc_kind`) — v jakémkoli stavu. Validace vrátí
chybu `in_use` s počtem. Ve formuláři je typ u existujícího druhu jen ke
čtení; kontrola v dokumentu zachytí i přímé volání API.

## Stav druhu

Na dokladu i na řadě je **smazaný** druh chyba, **archivovaný** projde
(historie, import). Nabídky ve formuláři dokladu a řady ukazují jen živé
druhy (Koncept, V pořádku, V opravě) plus aktuální hodnotu záznamu (U5).

**Použitý druh nejde do koše** (#197 U8): přechod do stavu Smazáno
odmítne `DocKindDocument::validate()` chybou formuláře `in_use`, když
druh nese hlavička dokladu nebo číselná řada **mimo koš**; hláška uvádí
počty a radí druh archivovat. Nepoužitý druh do koše jde, do archivu jde
každý. Přechody stavů jdou přes dokument
(`stateTransitionsRunDocumentHooks`) — jinak by tlačítko Smazat kontrolu
minulo.

## Původ záznamu

Dvojice `source_kind` + `source_ref` podle kontraktu původu
(`docs/table-definitions.md` § 9, #185 D70): druh založený převodem
z jiného systému nese `import.<druh zdroje>` a klíč druhu ve zdroji. Druh
bez původu patří lidem.

Převod zakládá druhy oblastí **Druhy dokladů** (`docKinds`) kroku
Příprava dokladů (#185 D159): mapa druhů zdroje 1:1, druh v archivu
vzniká v archivu, pravidla účtování druhu jako závislé záznamy; řady
a doklady pak druh berou z mapy druhů (D160, D161;
`docs/import-converter.md` § 6a → Krok Příprava dokladů). Detail druhu
s původem má štítek „Převzato převodem“ a záložku Převod
(`LineageDetailExtension` doplňku `imports.core`).

## Indexy

| Index | Typ | Sloupce |
|---|---|---|
| `unq_code` | unique | `code` |
| `idx_doc_type` | index | `doc_type` |
| `idx_source` | index | `source_kind`, `source_ref` |
| `idx_doc_state` | index | `docStateMain` ASC, `name` ASC |

## Návaznosti

| Tabulka | Vazba | Popis |
|---|---|---|
| [docs_core_heads](docs_core_heads.md) | `heads.doc_kind → kinds.id` | Doklady daného druhu |
| [docs_core_number_series](docs_core_number_series.md) | `number_series.doc_kind → kinds.id` | Řady s druhem jako výchozím |
