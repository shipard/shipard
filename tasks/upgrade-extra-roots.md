# `shpd-server upgrade` aktualizuje i další kořeny modulů (#201 D7–D8)

**Stav:** hotovo — 2026-12-17 (#201 D7–D8); na serveru s privátním kořenem zbývá ověřit `upgrade --dry-run`

> Task pro Claude Code (2 commity). Design: issue #201. Druhá polovina
> #201; první je `tasks/module-policy.md` (politika serveru). Tasky na sobě
> nezávisí a jdou dělat souběžně.

## Proč

`shpd-server upgrade` dělá `git pull` jen v hlavním repozitáři. Další
kořeny z `extraModulesPath` (privátní moduly) zůstanou na staré verzi
a `ds-upgrade-all` pak poběží s novým jádrem nad starým privátním modulem.
Dnešní ruční postup (`docs/modules.md` 10.7: `git pull` v kořeni
+ `ds-upgrade`) je mimo `upgrade` a na produkci se snadno zapomene nebo
provede ve špatném pořadí.

## Kontext

- `src/Command/Server/UpgradeCommand.php` — tenký orchestrátor; **od
  `git pull` dál se v procesu nesmí lazy-loadovat žádná další třída**
  (kód na disku je nový). Vše potřebné se zjistí před pullem. Git běží
  přes `git()` / `wrapUser()` pod uživatelem Shipardu, když `upgrade`
  pouští root. Pořadí dnes: preflight (čistý strom, větev, fetch) →
  příchozí commity (0 a bez `--full` = „Already up to date“, konec) →
  plán → `git pull --ff-only` → composer → frontend → `ds-upgrade-all` →
  cron / completion / reload → doctor.
- `ServerConfig::getExtraModulesPath()` — absolutní cesty ke kořenům
  modulů; kořen typicky leží **uvnitř** checkoutu
  (`/opt/shipard/extra/<repo>/modules`), víc kořenů může být v jednom
  repozitáři.
- Testy: `tests/Unit/Command/Server/UpgradeCommandTest.php` (podtřídy
  přepisují `capture()` / `runStep()` / `getRepoRoot()`).

## Rozhodnutí k designu (potvrzená, #201)

- ✓ **D7 — `upgrade` aktualizuje všechny kořeny před `ds-upgrade-all`.**
  - Repozitář kořene = `git -C <kořen> rev-parse --show-toplevel`; kořeny
    ve stejném repozitáři = jeden pull. Kořen, který git checkout není,
    se jen vypíše (`[skip]`) a upgrade pokračuje.
  - Seznam kořenů se načte **před** pullem hlavního repozitáře.
  - Preflight **všech** repozitářů (čistý strom, větev, ne detached HEAD,
    `fetch`) proběhne dřív, než se cokoli pullne; selhání kteréhokoli =
    konec bez změny.
  - „Already up to date“ jen tehdy, když nic nepřichází v žádném
    repozitáři. Plán a `--dry-run` vypisují příchozí commity po
    repozitářích.
  - Kroky: pull hlavního repozitáře → pull dalších repozitářů (v pořadí
    `extraModulesPath`) → composer → frontend → `ds-upgrade-all` → …
    Selhání pullu kteréhokoli repozitáře zastaví upgrade před
    `ds-upgrade-all` s výpisem, co je nasazené a co ne.
  - Plán composer / frontend / reload se počítá jen ze změn hlavního
    repozitáře (privátní modul je backend-only, `docs/modules.md` 10.6);
    `ds-upgrade-all` běží, když přichází cokoli kdekoli.
  - Souhrn na konci uvádí staré → nové hashe každého repozitáře.
- ✓ **D8 — Přístup k privátnímu repozitáři je věc provozu.** Deploy klíč
  jen pro čtení pro uživatele Shipardu (ten, pod kterým `upgrade`
  pulluje), u víc repozitářů alias hostitele v `~/.ssh/config`, protože
  GitHub nedovolí jeden deploy klíč na víc repozitářů. Checkout patří
  uživateli Shipardu (jinak git odmítne „dubious ownership“). Postup
  v `docs/operations/production.md`; konkrétní repozitáře a klíče patří
  do privátního provozního repozitáře, ne sem.

### Zpřesnění při implementaci (2026-12-17)

- **U1** — `[skip]` jen pro kořen bez `.git` v žádném nadřazeném adresáři;
  selhání `rev-parse` v checkoutu („dubious ownership“) a neexistující kořen
  = konec beze změny (git obojí hlásí stejným exit code 128).
- **U2** — preflight navíc, i u hlavního repozitáře: větev bez protějšku na
  `origin` (dřív tiše „Already up to date“) a rozešlé lokální commity.
- **U3** — po selhání pullu za už nasazeným repozitářem příkaz radí
  `upgrade --full`; bez něj by další běh přeskočil composer a frontend.
- **U4** — nečitelný nebo neplatný `server.json` upgrade zastaví, chybějící
  soubor = žádné další kořeny.
- Pullne se jen repozitář, do kterého něco přichází (i s `--full`).

## Co je potřeba udělat

### Commit 1 — další kořeny v `upgrade`

- `UpgradeCommand`: zjištění repozitářů kořenů (nová chráněná metoda pro
  testy, např. `getExtraModuleRoots(): list<string>`), preflight, plán,
  pull a souhrn podle D7. Čistou část (seskupení kořenů do repozitářů,
  rozhodnutí „je co dělat“) držet ve funkcích testovatelných bez gitu,
  jako `computePlan()`.
- Hlášky anglicky jako zbytek příkazu; `--dry-run` nic nemění.
- Testy: kořen mimo git = skip; dva kořeny v jednom repozitáři = jeden
  pull; nečistý privátní checkout zastaví upgrade před jakýmkoli pullem;
  změna jen v privátním repozitáři spustí pull + `ds-upgrade-all`, ne
  composer ani frontend; selhání pullu privátního repozitáře zastaví před
  `ds-upgrade-all`; „Already up to date“ jen bez změn všude.

### Commit 2 — dokumentace a stav tasku

- `docs/operations/production.md`: nová kapitola (nebo podkapitola
  v kap. 1 / 11) **Privátní moduly** — naklonování pod uživatelem
  Shipardu, deploy klíč a alias v `~/.ssh/config`, `extraModulesPath`,
  povolení modulu zdroji dat (`shpd-server module-policy allow`, odkaz na
  `tasks/module-policy.md` / `docs/modules.md` 10.10), aktualizace = běžný
  `shpd-server upgrade`. Kap. 11 (nasazení nové verze) doplnit o další
  kořeny.
- `docs/modules.md` 10.7: poslední odstavec („Update modulu = `git pull`…“)
  nahradit odkazem na `shpd-server upgrade`; ruční postup jen pro kořen
  mimo git.
- `docs/cli.md` u `upgrade`; `HelpCommand`, je-li tam popis kroků.
- Stav tohoto tasku + `python3 scripts/tasks-index.py`.

## Mimo rozsah

- `dev-update` vývojového serveru (#129) — další kořeny neřeší.
- Verze modulů a kompatibilita privátního modulu s jádrem
  (`docs/modules.md` 10.9).
- Kontrola vlastníka a práv dalších kořenů v `doctor` / `fix-permissions`.

## Hotovo když

- [ ] `upgrade --dry-run` na serveru s privátním kořenem vypíše příchozí
      commity obou repozitářů a plán.
- [x] `upgrade` se změnou jen v privátním repozitáři ho pullne a pustí
      `ds-upgrade-all`.
- [x] Nečistý nebo nedostupný privátní checkout zastaví upgrade dřív, než
      se cokoli změní.
- [x] `vendor/bin/phpunit --filter 'UpgradeCommand|HelpDrift'`, pak celá
      sada.
