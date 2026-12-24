# Tabulka: Prodeje kasy (economy_pos_sales)

Prodej na kase (#222 D6, U13–U18) — jeden záznam na prodej, řádky jako
JSON. Řádky jsou pracovní: trvalou podobu dostanou až na prodejce, proto
nemají vlastní tabulku. Záznam vznikne **prvním uložením**, ne otevřením
kasy.

`tableId = 504`. Bez Document třídy a bez stavů číselníku: `systemManaged`,
`adminOnly`, `hideFromNavigation`, všechny sloupce `system` — zapisuje jen
`Sale\SaleStore`, prodejní obrazovka čte a ukládá přes operace miniaplikace.
Mimo `keepOnReset` — `ds-reset` tabulku zahodí.

## Struktura

| Sloupec | Typ | Popis |
|---|---|---|
| `sale_uuid` | varchar(36) `utf8mb4_bin`, NOT NULL, unikátní | UUID prodeje — vytváří ho prohlížeč; úhrada ho dává prodejce jako `source.ref` |
| `register` | int, NOT NULL | Kasa (`economy_pos_registers`), kterou prodej vznikl; jiná ho neuloží ani nezruší |
| `created_by` | int, nullable | Uživatel, který prodej založil |
| `state` | enumString(10), default `open` | `open` rozpracovaný / `done` dokončený (`economy.pos.saleStates`) |
| `sale_rows` | json, nullable | Potvrzené řádky (níže) |
| `revision` | int, default 1 | Roste každým uložením; uložení nese revizi, ze které vychází |
| `total` | numeric(15,2), default 0 | Součet částek řádků potvrzený serverem |
| `created_at` | datetime, NOT NULL | První uložení (místní čas zdroje dat) |
| `updated_at` | datetime, NOT NULL | Poslední uložení — podle něj úklid pozná opuštěný prodej |
| `doc` | int, nullable | Prodejka (`docs_core_heads`), kterou úhrada založila |
| `payment_method` | enumString(10), nullable | `cash` hotově / `card` kartou (`economy.pos.paymentMethods`) |
| `paid_amount` | numeric(15,2), nullable | Zaplacená částka = částka prodejky (hotovost zaokrouhlená podle měny a země) |
| `completed_at` | datetime, nullable | Okamžik úhrady (místní čas zdroje dat) |

Čtyři sloupce úhrady jsou prázdné, dokud prodej není dokončený. Přijatá
hotovost a vrácená částka se **neukládají** (D10) — jsou jen pomůcka obsluhy.

## Řádek v `sale_rows`

```json
{"key": "k1", "item": 12, "button": 5, "text": "Káva", "unit": "ks",
 "quantity": 2, "unitPrice": 45, "amount": 90, "priceSource": "item"}
```

| Pole | Význam |
|---|---|
| `key` | Klíč řádku od prohlížeče — podle něj server pozná řádek, který už zná, a nechá mu cenu i text (U16) |
| `item` | Položka (`economy_items`) |
| `button` | Tlačítko, kterým řádek vznikl; `null` u řádku z hledání |
| `text`, `unit` | Text tlačítka (prázdný = název položky) a zkratka jednotky v okamžiku přidání |
| `quantity` | Kladné, nejvýš 3 desetinná místa |
| `unitPrice` | Cena za jednotku — u plátce s DPH, u neplátce jediná cena položky |
| `amount` | Částka řádku z `DocRowCalculator::computePrice()` |
| `priceSource` | `item` = cena položky k okamžiku přidání, `operator` = cenu zadala obsluha |

## Indexy

- `unq_sale_uuid` (`sale_uuid`) — souběžné první uložení dvou oken
- `idx_state_updated` (`state`, `updated_at`) — úklid
- `idx_register` (`register`)
- `idx_register_done` (`register`, `state`, `completed_at`) — dnešní prodeje kasy

## Pravidla

- Uložení s revizí je jeden podmíněný `UPDATE … WHERE revision = <výchozí>
  AND state = 'open'`; neprojde-li, okno převezme stav ze serveru (U15).
- Dokončení je jeden podmíněný `UPDATE` nad revizí, kterou úhrada viděla,
  **v téže transakci jako prodejka** (`Sale\SalePayment`, U33): buď existuje
  prodejka a prodej je `done` s odkazem na ni, nebo nic. Úhrada čte prodej
  se zámkem řádku (`findForUpdate()`), souběžné uložení téhož prodeje tak
  počká a najde ho dokončený.
- Zrušení prodeje řádek **smaže** (U21) — dokončený prodej zrušit nejde.
- `pos-sales-prune` (cron `daily`, jen ve stavu `active`) maže rozpracované
  prodeje beze změny 7 dní; na dokončené nesahá (U18).
