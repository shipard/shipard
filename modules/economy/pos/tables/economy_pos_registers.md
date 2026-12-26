# Tabulka: Kasy (economy_pos_registers)

Číselník kas maloobchodního prodeje (#222). Kasa je **prodejní místo** —
nastavení obrazovky, na které obsluha prodává; hotovost a účtování drží
pokladna, na kterou kasa odkazuje (pojmy v [README modulu](../README.md)).

`tableId = 501`. Stavový model: `core.system.docStatesArchive`. Přechody
stavů běží přes dokument (`stateTransitionsRunDocumentHooks`), aby
potvrzení prošlo kontrolou platebního terminálu.

## Struktura

| Sloupec | Typ | Popis |
|---|---|---|
| `name` | varchar(100), NOT NULL | Název kasy — jedinečný mezi nesmazanými, kasu rozlišuje pro obsluhu |
| `code` | varchar(40), nullable | Kód kasy — přirozený klíč (`exchangeKey`, #224 U1), jedinečný i proti koši. Prázdný doplní dokument z názvu (`Hlavní kasa` → `hlavni-kasa`, obsazený dostane `-2`); přejmenování kasy ho nemění. Kasám z doby před sloupcem ho doplní `ds-upgrade` (`RegisterCodeProvisioner`) |
| `notice` | varchar(250), nullable | Poznámka |
| `cash_desk` | int, NOT NULL | Pokladna (`economy_codebooks_cash_desks`) — právě jedna, v domácí měně |
| `sort_order` | smallint, default 0 | Pořadí v seznamu kas |
| `pay_cash` | boolean, default 1 | Kasa bere hotovost |
| `pay_card` | boolean, default 0 | Kasa bere kartu — chce výchozí terminál pokladny |
| `show_payment_buttons` | boolean, default 1 | Prodejní obrazovka ukáže tlačítka úhrady |
| `allow_item_search` | boolean, default 1 | Obsluha smí hledat položky mimo tlačítka |
| `allow_price_change` | boolean, default 0 | Obsluha smí měnit cenu |
| `receipt_print` | enumString(10), default `onRequest` | Tisk účtenky: `always` = sama po zaplacení / `onRequest` = tlačítkem (`economy.pos.receiptPrintModes`) |
| `receipt_width` | enumInt, default `80` | Šířka účtenky v mm pro zobrazení na kase a tisk z prohlížeče: `80` / `58` (`economy.pos.receiptWidths`, #222 U49) |
| `open_drawer` | boolean, default 0 | Po zaplacení hotově otevřít pokladní zásuvku (#222 U41) |

Sloupce skupiny `sale` čte prodejní obrazovka z odpovědi operace `open`.
Tisk účtenky a zásuvka jdou jen přes most nativní aplikace na zařízení
s účtenkovou tiskárnou; v prohlížeči se netiskne a zásuvka se neotevírá.
Zobrazit účtenku jde všude — v šířce `receipt_width`; tiskárna v nativní
aplikaci se šířkou kasy neřídí, tu určuje její profil.

## Indexy

- `unq_code` (`code`, unikátní) — kód platí pro všechny řádky včetně koše
- `idx_cash_desk` (`cash_desk`)
- `idx_doc_state` (`docStateMain`, `sort_order`, `name`) — řazení seznamu

## Pravidla

Hlídá `RegisterDocument` — přehled s kódy chyb v
[README modulu](../README.md) → Pravidla kasy. Jedna pokladna smí mít víc
kas, proto `cash_desk` unikátní index nemá.

Skupiny kasy jsou v [economy_pos_groups](economy_pos_groups.md); kasa
v Konceptu a V opravě je dovolí měnit, jinak jsou jen ke čtení.
