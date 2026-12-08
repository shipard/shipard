# Task: Kontrola citlivých údajů v zadaných souborech — `check-sensitive.py <soubor>…`

**Stav:** naplánováno — drobnost z #197 (texty pro issues a komentáře)

**Cíl:** `scripts/check-sensitive.py` dnes kontroluje jen soubory
připravené ke commitu (bez argumentu) nebo celý strom (`--all`). Cesty
zadané jako argument **tiše ignoruje** — volání
`python3 scripts/check-sensitive.py /tmp/komentar.md` projde s návratovým
kódem 0, i když text obsahuje ID zdroje dat. Právě tak se ale kontrolují
texty pro `gh issue create/comment --body-file` (`docs/ai-workflow.md` § 4),
které do veřejného repa jdou mimo commit. Po tomto tasku skript zadané
soubory opravdu zkontroluje.

## Co je potřeba udělat

- **Cesty v argumentech.** `check-sensitive.py <cesta>…` zkontroluje právě
  zadané soubory — i mimo repozitář (`/tmp/…`) a bez ohledu na příponu
  (výslovně zadaný soubor se kontroluje vždy; filtr přípon `SCAN_SUFFIXES`
  a `SKIP_DIRS` platí jen pro `--all` a staged soubory).
- **Chyby nesmí být tiché.** Neexistující nebo nečitelná zadaná cesta =
  hláška na stderr a návratový kód 2. Kombinace cest s `--all` = chyba
  použití (kód 2). Neznámý přepínač = chyba použití.
- **Výpis nálezu** u souboru mimo repozitář ukazuje cestu, jak byla zadaná
  (dnešní `path.relative_to(REPO_ROOT)` by u `/tmp` spadl na výjimce).
- Bez argumentu a s `--all` beze změny (`pre-commit` hook volá skript bez
  argumentu).
- **Test** `scripts/tests/test_check_sensitive.py` (`unittest`, spouští se
  `python3 -m unittest discover -s scripts/tests`): soubor v `/tmp` s ID
  zdroje dat → kód 1 a nález s cestou; soubor bez nálezu → 0; povolený
  placeholder z `ALLOWED` → 0; neexistující cesta → 2; cesta s `--all` → 2.
  Termíny z `.git/sensitive-terms` test nečte — předá vlastní seznam
  (funkci načtení termínů jde v testu nahradit, nebo dostane cestu
  souboru termínů parametrem).
- **Dokumentace:**
  - docstring skriptu a `tasks/README.md` § Automatická kontrola citlivých
    údajů — třetí způsob volání,
  - `docs/ai-workflow.md` § 4, odstavec **GitHub**: text pro issue nebo
    komentář se před `gh … --body-file` kontroluje
    `python3 scripts/check-sensitive.py /tmp/soubor.md`; skript zachytí
    vzor ID zdroje dat a termíny z `.git/sensitive-terms`, ne názvy
    produktů a obecné pojmy — ty dál hlídat očima.

Commit: `fix(scripts): check-sensitive kontroluje soubory zadané v argumentech`

## Hotovo když

- [ ] `python3 scripts/check-sensitive.py /tmp/x.md` s ID zdroje dat skončí
      kódem 1 a vypíše nález s cestou `/tmp/x.md`
- [ ] neexistující cesta a kombinace s `--all` skončí kódem 2 s hláškou
- [ ] `pre-commit` (bez argumentu) a `--all` fungují jako dřív
- [ ] test v `scripts/tests/` projde
- [ ] docstring, `tasks/README.md`, `docs/ai-workflow.md` § 4
- [ ] `**Stav:**` a `python3 scripts/tasks-index.py`
