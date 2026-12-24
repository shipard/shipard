# Tabulka: Tlačítka kasy (economy_pos_buttons)

Tlačítka skupiny kasy (#222): každé nese **položku**, kterou prodává.
Cena na tlačítku není — bere se z položky k dnešku. Řádek skupiny bez
vlastního seznamu a stavů; spravuje se ze sub-tabulky ve formuláři skupiny.

`tableId = 503`.

## Struktura

| Sloupec | Typ | Popis |
|---|---|---|
| `button_group` | int, NOT NULL | Skupina (`economy_pos_groups`); po založení nejde změnit |
| `item` | int, NOT NULL | Položka (`economy_items`); stejná smí být na víc tlačítkách |
| `label` | varchar(40), nullable | Vlastní text tlačítka; prázdný = název položky |
| `color` | enumString(10), default `gray` | Klíč barvy (`economy.pos.buttonColors`) — odstín určí až prodejní obrazovka |
| `ask` | enumString(10), default `none` | Na co se tlačítko zeptá: `none` / `quantity` / `price` (`economy.pos.buttonAsks`) |
| `order_pos` | smallint, default 0 | Pořadí ve skupině; nový řádek jde na konec, mění se šipkami |

## Indexy

- `idx_button_group` (`button_group`, `order_pos`)
- `idx_item` (`item`) — kde všude je položka na tlačítku

## Pravidla

- `ButtonDocument`: skupina a položka jsou povinné, barva a dotaz z nabídky,
  text nejvýš 40 znaků. **Nová nebo změněná položka musí být dnes prodejná**
  (`ButtonAvailability`, chyba `item_<důvod>` na poli `item`); položka bez
  ceny jde na tlačítko jen s dotazem na cenu.
- Položka, která přestala být prodejná později, tlačítku nebrání — zůstane
  a v seznamu má štítek s důvodem. Důvody a výpočet ceny v
  [README modulu](../README.md) → Tlačítko a prodejnost položky.
- `ButtonLockProvider`: uložení, smazání i přesun jen u kasy v Konceptu
  a V opravě; kasu hledá přes skupinu.
