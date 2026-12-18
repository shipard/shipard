# Doplňky — předpoklady a způsob nabídky (#216 D1–D6)

**Stav:** hotovo — 2026-12-18 (#216 D1–D6); D7 (`offer: "request"`) je jen rezervované, `imports.oldShipard` dostane `offer: "none"` v privátním repozitáři

> Task pro Claude Code (3 commity). Design: issue #216. Navazuje na #178
> (stránka Doplňky, pravidla v `DataSourceAddons`) a #201 (politika modulů
> serveru). D7 (`offer: "request"`) se tady jen rezervuje — loader hodnotu
> odmítne.

## Proč

Stránka Doplňky a `shpd-ds ds-module` nabízejí každý doplněk každému zdroji
dat, pokud ho nezakazuje politika serveru:

- Zdroj dat hostingu (`install.hosting`) nemá ekonomickou část, a přesto mu
  stránka nabízí Evidenci tržeb (`economy.salesRegistration`). Zapnutí by
  prošlo — resolver závislosti doplňku přitáhne, takže by do zdroje dat
  přibylo `docs.core` a s ním zhruba jedenáct dalších modulů jádra i
  s tabulkami. Totéž Budovy a `imports.core`.
- Doplněk převodu dat (`imports.core`, konektor `imports.oldShipard`
  z privátního repozitáře) zapíná agent hostingu při zahájení převodu
  (#191 D37) nebo vývojář z konzole. Správci zdroje dat se nemá nabízet.

## Kontext

- **Pravidla zapnutí a vypnutí** jsou jen v
  `src/Core/Module/DataSourceAddons.php` (`snapshot()`, `planEnable()`,
  `planDisable()`, privátní `resolve()` a `permitted()`). Volá ho
  `shpd-ds ds-module` (`src/Command/DataSource/DsModuleCommand.php` —
  `list`, `enable`, `disable`, `finish`, volba `--change=<id>` = proces
  spuštěný stránkou Doplňky) a `AddonsController`
  (`src/Api/Controller/AddonsController.php` — seznam s akcemi přes
  `allowed()`, `enable`, `disable`, `disable-check`, `finish`).
- **Porušení pravidla** = `AddonRuleException` s kódem
  (`src/Core/Module/AddonRuleException.php`); CLI skládá anglickou větu
  (`DsModuleCommand`, blok s `AddonRuleException::NOT_ALLOWED`), API vrací
  422 `ADDON_RULES` (`AddonsController::ruleError()`), frontend zná kódy
  v `frontend/src/utils/addons.js` a texty `addons.rule.*` v
  `frontend/src/i18n/{cs,en}.js`.
- **Druh modulu**: `ModuleKind` (`Core`, `Addon`, `Install`);
  modul z dalšího kořene: `ModulePathResolver::isInMainRoot()`.
- **Pole modulu** se čtou v `ModuleDefinition::fromArray()` (vzor
  `restricted`, #201); pravidla nad stromem hlavního repozitáře
  `ModuleKindRules` (vzor: `restricted` smí mít jen doplněk).
- **Agent hostingu** zapíná moduly převodu `shpd-ds ds-module enable <modul>`
  bez `--change` (`docs/hosting.md` §5.3d) — tahle cesta se nemění.
- Ověřeno nad stromem 2026-12-18: žádný modul jádra není dosažitelný jen
  přes doplněk (všechny jsou v uzávěru některého instalačního modulu).

## Rozhodnutí k designu (schválená, #216)

- ✓ **D1 — Předpoklad se odvodí ze závislostí, bez nového pole.** Zapnutím
  modulu se smí nově aktivovat jen on sám, doplňky a moduly z dalších
  kořenů. Modul hlavního repozitáře, který není doplněk, musí být ve zdroji
  dat aktivní už předtím (přichází s instalačním modulem).
- ✓ **D2 — Bez splněného předpokladu se doplněk nenabízí a zapnout nejde.**
  Nenabídne ho stránka Doplňky ani `ds-module list`; `planEnable()` ho
  odmítne kódem `missingPrerequisite`. Chybějící předpoklady = moduly jádra,
  na kterých **přímo** závisí zapínaný modul nebo modul, který by zapnutím
  přibyl (Evidence tržeb na hostingu → jen `docs.core`). Konzole má stejné
  pravidlo, `--force` není.
- ✓ **D3 — Zapnutý doplněk s nesplněným předpokladem zůstává vidět a jde
  vypnout** (jako #201 D6). Vypnutí vypne i jádro, které si přitáhl
  (plán vypnutí ho uvede v `deactivated` jako dnes).
- ✓ **D4 — Pole `offer`** v `module.jsonc`: `"enable"` (výchozí) |
  `"none"`. Smí ho mít doplněk a modul z dalšího kořene; instalační modul
  ne. Hodnota `"request"` je rezervovaná (D7) — loader ji odmítne.
- ✓ **D5 — `offer: "none"` = jen konzole.** Stránka Doplňky vypnutý
  doplněk neukáže; zapnutý ukáže bez tlačítek s větou, že ho spravuje
  správce serveru. API `enable` / `disable` / `finish` ho odmítnou kódem
  `notOffered`, stejně tak `ds-module` spuštěný stránkou (`--change`).
  Konzole bez `--change` ho zapíná, vypíná i dokončuje jako dnes;
  `ds-module list` ho vypíše s poznámkou.
- ✓ **D6 — `offer: "none"` dostanou `imports.core` a `hosting.legacy`**
  (a v privátním repozitáři `imports.oldShipard` — mimo tento task).

## Co je potřeba udělat

### Commit 1 — předpoklad doplňku (D1–D3)

- `DataSourceAddons`: privátní `missingPrerequisites(string $id): list<string>`
  nad současným a novým seznamem — `nově aktivní = resolve(direct + id) −
  resolve(direct)`; „smí přibýt“ = modul `id`, doplněk, modul z dalšího
  kořene; výsledek = seřazené ID modulů, které jsou nově aktivní, **nesmí**
  přibýt a jsou přímou závislostí některého nově aktivního modulu, který
  přibýt smí (hranice, ne celý uzávěr).
- `planEnable()`: pořadí kontrol `notFound` → `installModule` →
  `coreModule` → `notAllowed` → `alreadyActive` → `wouldNotResolve` →
  **`missingPrerequisite`**. Nový kód `AddonRuleException::MISSING_PREREQUISITE`
  a vlastnost výjimky `prerequisites` (list ID).
- `snapshot()`: neaktivní modul s chybějícím předpokladem není
  v `availableAddons`, `availableExtraModules` ani `addons` (stejné místo
  jako filtr politiky). Aktivní zůstává (D3).
- `DsModuleCommand`: anglická věta („requires modules that this data source
  does not have: docs.core — add-ons cannot bring core modules in“);
  `--json` jen nový kód.
- `AddonsController::ruleError()`: `prerequisites` jako odkazy na moduly
  (`moduleRefs()`, jako `requiredBy`).
- Frontend: kód v `utils/addons.js`, text `addons.rule.missingPrerequisite`
  cs + en s výčtem modulů.
- Testy `DataSourceAddonsTest`: doplněk závislý na modulu jádra, který
  zdroj dat nemá → nenabízí se, `enable` → `missingPrerequisite`
  s hranicí (ne celým uzávěrem); totéž přes doplněk závislý na doplňku;
  modul z dalšího kořene závislý na modulu z dalšího kořene projde;
  zapnutý doplněk s nesplněným předpokladem je vidět a jde vypnout
  (`deactivated` obsahuje přitažené jádro); pořadí `notAllowed` před
  `missingPrerequisite`. `DsModuleCommandTest` (`list`, `enable`),
  `AddonsControllerTest` (422 s `prerequisites`).

### Commit 2 — pole `offer` (D4–D6)

- `ModuleDefinition`: vlastnost `offer` (enum `Shipard\Core\Module\AddonOffer`
  — `Enable`, `None`), výchozí `Enable`. Neplatná hodnota a `"request"`
  (zpráva „not supported yet“, #216 D7) = `InvalidArgumentException`;
  instalační modul s polem = chyba.
- `ModuleKindRules`: `offer` jiné než výchozí smí v hlavním repozitáři mít
  jen doplněk (jako `restricted`).
- `module.jsonc`: `imports.core` a `hosting.legacy` dostanou
  `"offer": "none"`.
- `DataSourceAddons`: kanál volajícího — enum `AddonChannel` (`App`,
  `Console`), povinný parametr `planEnable()`, `planDisable()`, nové
  `planFinish()` (jen kontrola kanálu; dnes `finish` pravidla nemá)
  a `snapshot()`. Pro `App`: modul s `offer: none` → `notOffered`
  (po `notFound`, před ostatními); `snapshot(App)` vynechá vypnutý doplněk
  s `offer: none` a řádek `addons` nese `managed: bool`. Pro `Console`
  beze změny, jen `availableAddons` a `availableExtraModules` nesou `offer`.
- `DsModuleCommand`: s `--change` kanál `App`, jinak `Console`; textový
  `list` u modulu s `offer: none` poznámka „managed by the server
  operator, not offered in the application“; anglická věta k `notOffered`.
- `AddonsController`: všude `AddonChannel::App`; řádek s `managed: true`
  má `actions` vždy prázdné (i nedokončená změna — dokončí ji konzole nebo
  další `ds-upgrade`), `enable` / `disable` / `disable-check` / `finish`
  → 422 `notOffered`.
- Frontend `AddonsPanel.svelte`: u `managed` řádku věta
  `addons.managed` („Spravuje správce serveru — zapíná a vypíná ho on.“ /
  en), čistá funkce v `utils/addons.js` + `tests/Unit/addons.test.mjs`;
  `addons.rule.notOffered` cs + en.
- Testy: `ModuleDefinitionTest` (`offer` výchozí, `none`, `request`
  odmítnutý, neplatná hodnota, instalační modul), `ModuleKindRulesTest`,
  `DataSourceAddonsTest` (kanál App × Console pro zapnutí, vypnutí,
  dokončení a `snapshot`), `DsModuleCommandTest` (`--change` = App),
  `AddonsControllerTest` (vypnutý `none` chybí, zapnutý `managed` bez
  akcí, 422 `notOffered`).

### Commit 3 — dokumentace, nápověda, stav tasku

- `docs/modules.md` kap. 9 (Doplňky): odstavec **Předpoklady** (D1–D3)
  a **Pole `offer`** (D4–D7, včetně rezervovaného `request` s odkazem na
  #216); výčet pravidel v docblocku `DataSourceAddons` a stránka Doplňky
  (kódy `missingPrerequisite`, `notOffered`).
- `docs/rest-api.md` → Doplňky (`managed`, kódy), `docs/frontend.md` →
  Stránka Doplňky, `docs/cli.md` → `ds-module` (kanál podle `--change`,
  `offer` v `--json`, nový kód).
- Nápověda `help/doplnky.md`: tabulka stavů (zapnutý doplněk spravovaný
  správcem serveru), „Na co narazíš“ → **Doplněk, který hledám, na stránce
  není** doplnit o dva důvody: doplněk potřebuje agendu, kterou tvůj
  Shipard nemá (Evidence tržeb potřebuje doklady), a doplněk zapíná jen
  správce serveru (Import dat při zahájení převodu). Texty tlačítek ověřit
  v `i18n/cs.js`.
- `help/co-shipard-umi.md` (sekce Import dat) a stránky `help/import-dat/`,
  které říkají, že Import dat zapíná administrátor v Doplňcích
  (`kroky-a-oblasti.md`, `prevodni-mustek.md`, `zacit-od-zacatku.md`,
  `prestavet-z-rozhodnuti.md` — `grep -n "Doplňky" help/import-dat/*.md`):
  zapíná ho správce serveru při zahájení převodu, na stránce Doplňky je
  vidět jako spravovaný. `python3 scripts/help-index.py`.
- Stav tohoto tasku + `python3 scripts/tasks-index.py`.

## Mimo rozsah

- `"offer": "none"` v `imports.oldShipard` — privátní repozitář
  `shipard-old-import`, jedna řádka po nasazení tohoto tasku (starší jádro
  by pole přeskočilo). Do té doby se konektor na stránce Doplňky dál
  nabízí všem zdrojům dat, kterým ho povoluje politika serveru.
- Doplněk na žádost (`"offer": "request"`, #216 D7) a jeho otevřené body.
- Samostatné pole s požadovanými moduly bez závislosti v kódu (D1).
- `doctor` nehlásí zapnutý doplněk s nesplněným předpokladem.

## Hotovo když

- [x] Ve zdroji dat s `install.hosting` stránka Doplňky ani
      `ds-module list` nenabízí Evidenci tržeb, Budovy ani `imports.core`
      a `ds-module enable economy.salesRegistration` skončí
      `missingPrerequisite` s `docs.core`.
- [x] Ve zdroji dat s `install.base` se Evidence tržeb a Budovy nabízejí
      a zapínají jako dnes.
- [x] `imports.core` stránka Doplňky ve vypnutém stavu neukazuje; po
      `ds-module enable imports.core` z konzole je na stránce jako
      spravovaný správcem serveru, bez tlačítek; API `disable` → 422
      `notOffered`; `ds-module disable imports.core` z konzole projde.
- [x] `"offer": "request"` v `module.jsonc` = chyba načtení modulu.
- [x] `vendor/bin/phpunit --filter 'DataSourceAddons|DsModuleCommand|AddonsController|ModuleDefinition|ModuleKindRules|HelpDrift'`,
      pak celá sada; `cd frontend && npm run check:i18n && npm test &&
      npm run build`; `python3 scripts/help-index.py --check`.
