# Task: Převod — Hotovo zamyká rozhodnutí, ne převod; Začít znovu postaví celý stav

**Stav:** hotovo — 2026-12-02, #185 D67, D72 (oprava z ověření etapy 3a); ověřeno na dev serveru nad zdrojem převodu `54dw-o…` (`realCopy`): všechny čtyři oblasti zamčené, Začít znovu (úloha `restart` `done` ve fázi `convert` za 13 s) postavilo 2 roky, 69 účtů a 1 bankovní účet s původem bez nálezů, oblasti zůstaly hotové; při neúplně zamčeném plánu Začít znovu správně převedlo jen odemčené kroky

**Issue:** #185 (D67, D72, upřesnění 6 etapy 3 z 2026-12-02 a jeho oprava)

**Cíl:** Podle `tasks/import-areas.md` se zamčená oblast nepřevádí
a Převést vše zamčené oblasti přeskakuje. Po Začít znovu tak zamčené
oblasti zůstanou „hotové“ s prázdným cílem a znovu postavit je jde jen po
odemčení všeho v opačném pořadí. To popírá smysl D72: rozhodnutí přežijí,
cíl se z nich postaví znovu.

Oprava:

- **Hotovo zamyká rozhodnutí, ne převod.** Převést smí i zamčenou
  oblast, protože aplikuje jen zamrzlá rozhodnutí.
- **Krok je hotový, až jsou jeho oblasti zamčené a zároveň převedené.**
- **Převést vše jde po krocích** a po každém kroku přepočítá stav.
- **Začít znovu končí fází Převést vše**, takže jedním tlačítkem se cíl
  smaže a postaví znovu z rozhodnutí. To byl původní požadavek („nastavení
  se zachová, zdroj dat se zresetuje a import se pustí znovu“).

## Před implementací přečti

- issue #185: D67, D72, komentář „Etapa 3 — rozdělení a upřesnění“
  a komentář s touto opravou
- `tasks/import-areas.md` (U4, U5, U7, U9), `tasks/import-conversion-mode.md`
  (U6 — úloha `restart`)
- `docs/import-converter.md` § 6a (Stav oblasti a kroku, Převést, Hotovo
  a Odemknout), § 7 (Další krok, Oblasti převodu), § 8 (Začít znovu)
- kód imports.core:
  - `Areas/` — `AreaState`, `AreaConvertRules`, `AreaConverter`
    (`convertAll()`), `PlanStatus`, `StepState`, `StepStatus`,
    `AreaLockRules`
  - `Overview/ConversionState.php` (další krok)
  - `Ui/AreasViewer.php`, `Ui/SourcesViewer.php` (tab Kroky)
  - `Command/ImportRestartCommand.php`, `config/jobPhases.jsonc`,
    `config/texts.jsonc`, `config/viewerLabels.jsonc`
- nápověda `help/import-dat/kroky-a-oblasti.md`, `zacit-znovu.md`

## Upřesnění pro implementaci

### U1 — Stav zamčené oblasti

`AreaState::of()` u zamčené oblasti už nevrací rovnou `done`:

| Zamčená oblast | Stav |
|---|---|
| způsob `skip` nebo `manual` | `done` |
| `source`, mapa není aktuální | `stale` (nejdřív Obnovit mapy) |
| `source`, plán převodu oblasti není vyrovnaný (založit, aktualizovat, archivovat, obnovit, konflikt) | nový stav **`lockedToConvert`** — „Zamčeno, cíl neodpovídá rozhodnutím — Převést“ |
| `source`, vyrovnaný plán | `done` |

- Nové položky ve snímku (k rozhodnutí) zamčenou oblast z `done`
  nevyhodí. Upozornění „ve snímku jsou nové hodnoty“ zůstává jako dnes.
- **Pořadí „nejhoršího“ stavu:** `lockedToConvert` patří hned za
  `toConvert`, před `ready`.
- **Konflikt u zamčené oblasti** Převést nevyřeší. Výsledek to řekne
  a poradí odemknout oblast a změnit rozhodnutí.

### U2 — Převést smí zamčenou oblast

- `AreaConvertRules` už neodmítá zamčenou oblast. Ostatní podmínky
  platí: způsob `source`, krok odemčený, mapa aktuální.
- Zamčená oblast dál **nemění způsob** a položky její mapy jdou **jen
  číst**. Hotovo zamyká rozhodnutí.
- Akce Převést se u zamčené oblasti nabízí jen ve stavu
  `lockedToConvert`. U `done` není co dělat.

### U3 — Hotový krok a Převést vše

- **Krok je `done`**, když jsou všechny jeho oblasti `done`, tedy
  zamčené a převedené. To už platí, jen se mění stav zamčené oblasti
  (U1). Po Začít znovu proto navazující kroky zešednou, dokud předchozí
  krok není znovu převedený.
- **`AreaConverter::convertAll()`** jde po krocích v pořadí plánu
  a **po každém kroku stav plánu přepočítá**. Tím se odemknou navazující
  kroky a jedním voláním se převede celý plán.
  - Převádí oblasti `source` v odemčených krocích, zamčené
    i nezamčené.
  - Chyba jedné oblasti ostatní oblasti kroku nezastaví. Navazující
    krok se ale neodemkne, protože oblast s chybou není `done`.

### U4 — Začít znovu končí převodem

- Úloha `restart` (`import-restart`) dostane za fází `maps` fázi
  **`convert`** („Převod oblastí“, `jobPhases`), která spustí
  `convertAll()`.
- **Souhrn úlohy** přidá počty po oblastech: založeno, aktualizováno,
  archivováno, obnoveno, nálezy.
- **Chyba převodu některé oblasti** úlohu neshodí. Skončí `done`
  s varováním a „Další krok“ ukáže, kde to vázne.
- **`--no-convert`** pro konzoli vynechá fázi `convert` (vzor
  `--no-maps-refresh` u `raw-fetch`).
- **Dialog Začít znovu:** text „Cíle rozhodnutých položek map zaniknou…“
  nahradí věta, že se pak z rozhodnutí oblastí znovu založí, co převod
  spravuje.

### U5 — Zobrazení a další krok

- **Tab Kroky a viewer oblastí:** stav `lockedToConvert` s popiskem
  a varovným tónem. Akce Převést je u zamčené oblasti v tomto stavu
  dostupná.
- **Další krok:**
  - je-li zamčených oblastí ve stavu `lockedToConvert` víc, radí
    **Převést vše**,
  - je-li jedna, radí Převést u ní.
- Texty v katalozích (cs, en).

### U6 — Dokumentace a nápověda

- `docs/import-converter.md`:
  - § 6a: stav zamčené oblasti, Převést u zamčené oblasti, Převést vše
    po krocích,
  - § 7: další krok,
  - § 8: Začít znovu s fází `convert`.
- `docs/raw-layer.md` 13.7 a `docs/cli.md`: fáze `convert`
  a `--no-convert`.
- Nápověda `kroky-a-oblasti.md` (co znamená Hotovo) a `zacit-znovu.md`
  (co se po Začít znovu stane samo). Pak `python3 scripts/help-index.py`.

## Mimo rozsah

- Reset oblasti a Naplnit automaticky (3d), fiskální roky s měsíci (3b)
- částečná přestavba po oblastech (zatím vždy Začít znovu celého zdroje
  dat)

## Kroky (commit strategie)

1. Stav zamčené oblasti a pravidla Převést (U1, U2) + unit testy.
2. Převést vše po krocích (U3) + testy.
3. Fáze `convert` v Začít znovu (U4) + testy.
4. Zobrazení a další krok (U5) + testy.
5. Dokumentace a nápověda (U6), `python3 scripts/tasks-index.py`, stav
   tasku.

## Testy

**Unit:**

- `AreaState::of()` pro zamčenou oblast ve všech kombinacích (U1)
  a pořadí stavů,
- `AreaConvertRules` se zamčenou oblastí,
- další krok s jednou a s více oblastmi ve stavu `lockedToConvert`.

**Integrační** (zdroj dat `free`, testovací konektor):

- **Celý plán převedený a zamčený.** Smazat řádky s původem v cílových
  tabulkách testu (simulace Začít znovu, skutečný reset v testech
  neběží). Pak:
  - oblasti jsou `lockedToConvert` a navazující kroky `locked`,
  - `convertAll()` postaví všechny kroky v pořadí,
  - všechny oblasti jsou znovu `done`.
- **Chyba validace v kroku 2** nezastaví ostatní oblasti kroku 2. Krok 3
  zůstane zamčený.
- **`import-restart`** s falešným resetem (šev z
  `tasks/import-conversion-mode.md`) projde fázemi `reset`, `upgrade`,
  `maps` a `convert` a souhrn má počty po oblastech. `--no-convert`
  fázi vynechá.
- **Zamčená oblast:** způsob a položky mapy dál nejdou měnit.

## Ověření na dev serveru

Dělá člověk na zdroji `54dw-o…`:

1. Projít kroky 1–3 podle `tasks/import-areas.md` (Ověření) a všechno
   zamknout.
2. Začít znovu: úloha projde fázemi až po `convert` a souhrn ukáže
   založené záznamy.
3. Všechny oblasti jsou `done` a cíl je stejný jako před resetem (počty
   účtů, roků a bankovních účtů, záložka Převod v detailu).

## Hotovo když

- [x] zamčená oblast s nevyrovnaným cílem je `lockedToConvert` a jde
  převést; rozhodnutí zůstávají zamčená
- [x] Převést vše převede celý plán po krocích jedním voláním
- [x] Začít znovu končí fází `convert` a cíl postaví z rozhodnutí
- [x] tab Kroky, viewer oblastí a Další krok ukazují nový stav
- [x] testy prochází, dokumentace, nápověda a hlavička tasku aktualizované
- [x] ověření na dev serveru (člověk)

## Jak to dopadlo

Rozhodnutí, která zadání nechávalo otevřená:

- **`--dry-run` Převést vše** ukazuje jen kroky otevřené teď. Nic
  nezapisuje, takže navazující kroky neotevře.
- **Počet oblastí pro radu Převést vše** se bere z celého plánu, i z kroků,
  které na převod předchozích teprve čekají.
- **Stav `lockedToConvert`** má styl `edit` a název „Hotovo, k převedení“;
  varuje v seznamu oblastí, v detailu oblasti a na tabu Kroky.
- **Přeskočená nebo nepovedená obnova map** v Začít znovu fázi `convert`
  vynechá a souhrn to řekne.

Co se při práci ukázalo:

- **Nový snímek umí hotovou oblast vrátit.** Obnova map po snímku může
  zamčenou oblast posunout do `lockedToConvert` (hodnota ze snímku zmizela
  → archivovat, konektor dodal jiné hodnoty → aktualizovat). Navazující
  kroky pak čekají do Převést vše. Dřív zůstala `done` s cílem, který
  rozhodnutím neodpovídal.
- **Zamčená oblast jen s konflikty** je `lockedToConvert`, ale Převést se
  u ní nenabízí (není co zapsat). Detail oblasti radí odemknout.
- **Obnova map přepisuje `create_values`** schválených položek hodnotami
  z konektoru — fáze `convert` proto zakládá podle aktuálního snímku.
- **Ostatní zdroje dat potřebují `ds-upgrade`** kvůli novým katalogům
  (stav, fáze, texty).
