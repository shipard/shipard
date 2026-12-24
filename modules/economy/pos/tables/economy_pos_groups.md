# Tabulka: Skupiny kasy (economy_pos_groups)

Skupiny tlačítek kasy (#222) — záložky, do kterých jsou tlačítka na
prodejní obrazovce rozdělená (Nápoje, Jídlo). Řádek kasy bez vlastního
seznamu (`hideFromNavigation`) a bez vlastních stavů: spravuje se ze
sub-tabulky ve formuláři kasy.

`tableId = 502`. Child tabulka: [economy_pos_buttons](economy_pos_buttons.md)
přes `button_group` (`dataKey` `buttons`) — smazání skupiny smaže její
tlačítka v téže transakci.

## Struktura

| Sloupec | Typ | Popis |
|---|---|---|
| `register` | int, NOT NULL | Kasa (`economy_pos_registers`); po založení nejde změnit |
| `name` | varchar(60), NOT NULL | Název skupiny |
| `order_pos` | smallint, default 0 | Pořadí v kase; nový řádek jde na konec (`Document::assignOrderPosition()`), mění se šipkami v sub-tabulce |

## Indexy

- `idx_register` (`register`, `order_pos`)

## Pravidla

- `GroupDocument`: kasa je povinná, existuje a skupina se pod jinou
  nepřesouvá; název je povinný. Shodné názvy skupin v jedné kase jsou
  dovolené — převzetí tlačítek skupiny zdvojuje záměrně.
- `GroupLockProvider`: uložení, smazání i přesun jen u kasy v Konceptu
  a V opravě (chyba `locked`, přesun 422 `DOCUMENT_LOCKED`).
