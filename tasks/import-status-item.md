# Task: Převodník — položka stavového řádku „Převod dat“

**Stav:** naplánováno — #185 D36, D42 (přes `statusItems` z #128)

**Issue:** #185, #128

**Cíl:** Dokud je ve zdroji dat otevřený zdroj převodu, ukazuje stavový řádek
položku **„Převod dat“**. Uživatelé, kteří zdroj dat testují, tak vědí, že
převedená data nejsou trvalá a nastavení ano (D36). Bod rozšíření
`statusItems` přinesl #128 D6, takže jádro se nemění.

## Před implementací přečti

- `docs/modules.md`: pole `statusItems`. Platí pravidlo, že do řádku patří **stav**, ne věc k vyřízení, a jen odchylka od klidu.
- `docs/design-system.md` §8: stavový řádek
- `modules/core/system/src/Status/DataSourceStatusProvider.php` a `modules/core/system/config/statusTexts.jsonc`: vzor poskytovatele a katalogu
- `docs/alerts.md` §9: akce `open_viewer` (`{viewerId, recordId?}`)
- `modules/imports/core/module.jsonc`, `modules/imports/core/src/Raw/RawRegistry.php`: zdroje převodu a jejich stav

## Rozhodnutí k designu (potvrzená, #185)

- ✓ **D36** — Po dobu převodu je vidět, že převedená data se při přestavbě obnoví a nastavení zůstává.
- ✓ **D42** — Řeší se přes stavové pruhy z #128. Výsledkem je bod rozšíření `statusItems`.

## Upřesnění pro implementaci

- **U1 — Poskytovatel** `imports.core.conversion` (pole `statusItems` v `module.jsonc`, třída v `modules/imports/core/src/Status/`).
  - Bez tabulky `imports_core_sources` (`hasTable()`) nebo bez otevřeného zdroje převodu (stav `open`) vrací prázdný seznam.
  - Jinak vrací **jednu** položku:
    - `id` `imports.core.conversion`, skupina `dataSource`, tón `info`,
    - ikona: existující ikona z `iconMap`, která odpovídá importu (vybrat, nepřidávat novou),
    - štítek „Převod dat“ / „Data conversion“,
    - text v bublině: ve zdroji dat probíhá převod z jiného systému (druh a kód zdroje, u více otevřených zdrojů jejich počet). Data převzatá ze zdroje se budou při převodu obnovovat. **Nastavení** (účtový rozvrh, střediska, bankovní účty, fiskální roky) **zůstává**. Ruční změny převedených dat se při další přestavbě ztratí.
  - Položka je vidět **všem přihlášeným**, protože testují i uživatelé, kteří nejsou správci.
  - **Akce jen pro správce:** `open_viewer` na viewer zdrojů převodu. Při jednom otevřeném zdroji s `recordId`, takže se otevře rovnou přehled převodu.
  - Do položky nepatří počty položek k rozhodnutí (věc k vyřízení, ne stav). Ty patří do přehledu převodu.
  - Jeden levný dotaz, protože poskytovatel se volá s každým pollingem.

- **U2 — Texty** v katalogu `imports.core.statusTexts` (`config/statusTexts.jsonc`, cs/en). Úplnost hlídá `StatusTextsCatalogTest`.

- **U3 — Zamčený zdroj** (po rozhodném dni, `raw-lock`) položku nezobrazí. Převod tím skončil.

- **U4 — Testy:**
  - unit: bez tabulky → nic, bez otevřeného zdroje → nic, jeden a dva otevřené zdroje (text a akce), správce a ne-správce (akce jen správci), zamčený zdroj → nic,
  - test katalogu textů.

- **U5 — Dokumentace:** `docs/import-converter.md` (oddíl o stavovém řádku), README modulu, nápověda agendy Import dat (`help/`), pokud tam popis převodníku je.

## Mimo rozsah

- Průběh přestavby v položce (`progress`): přijde s přestavbou (D29, D37).
- Karta na Přehledu firmy.

## Hotovo když

- [ ] s otevřeným zdrojem převodu je ve stavovém řádku položka „Převod dat“ s vysvětlením, bez něj nic
- [ ] akce do přehledu převodu má jen správce
- [ ] zamčený zdroj položku nezobrazí
- [ ] texty cs/en v katalogu, testy prochází, dokumentace a hlavička tasku aktualizované
