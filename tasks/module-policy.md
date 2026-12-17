# Politika modulů serveru — kdo smí zapnout privátní modul (#201 D1–D6)

**Stav:** hotovo — 2026-12-17 (#201 D1–D6); na serverech zbývá povolit už zapnuté moduly (`doctor` je vypíše)

> Task pro Claude Code (4 commity). Design: issue #201. Navazuje na #170
> (doplňky a privátní moduly) a #178 D12 (politika serveru odložená
> s tím, že patří do `DataSourceAddons`). Druhá polovina #201 —
> aktualizace dalších kořenů v `shpd-server upgrade` — je samostatný
> `tasks/upgrade-extra-roots.md`; oba tasky jdou dělat souběžně.

## Proč

Na produkčním serveru hostingu jsou správci zdrojů dat zákazníci. Dnes
každý z nich vidí na stránce Doplňky každý doplněk z dalšího kořene
(`extraModulesPath`) a může si ho zapnout — i privátní modul, který smí
používat jen vybrané zdroje dat (konektor převodu z předchozího systému,
#185, #191). Totéž platí pro doplněk hlavního repozitáře `hosting.legacy`:
jeho zapnutím by si zákazník do svého zdroje dat přitáhl `hosting.core`
s tabulkami a endpointy portálu hostingu.

## Kontext

- **Pravidla zapnutí a vypnutí** jsou jen v
  `src/Core/Module/DataSourceAddons.php` (`snapshot()`, `planEnable()`,
  `planDisable()`), volá ho `shpd-ds ds-module`
  (`src/Command/DataSource/DsModuleCommand.php`, `list` i `enable`, včetně
  procesu, který spouští stránka Doplňky) a `AddonsController`
  (`src/Api/Controller/AddonsController.php`, továrna `addonsFactory`).
  Porušení pravidla = `AddonRuleException` s kódem; frontend kódy zná
  v `frontend/src/utils/addons.js` a texty má v `i18n/{cs,en}.js`
  (`addons.rule.*`).
- **Modul z dalšího kořene:** `ModulePathResolver::isInMainRoot()`;
  příznak `extraRoot` v `snapshot()`.
- **Konfigurace serveru:** `src/Core/Config/ServerConfig.php` — klíče jádra
  `CORE_KEYS`, getter na sekci jádra. `server.json` patří rootovi a skupině
  Shipardu s právy 0640 (čte ho PHP-FPM i `ds-module` spuštěný z aplikace).
  Zapisovač `server.json` dnes neexistuje — soubor se edituje ručně.
- **ID zdroje dat:** `DataSourceConfig::getId()`.
- **Přímé moduly zdroje dat** = `modules` v `config/main.json`
  (`DataSourceConfig::getModules()`), obsahuje i instalační modul.
- **Doctor:** `src/Command/Server/DoctorCommand.php`, kontroly po
  zdrojích dat přes `PermissionSpec` (vzor `checkDataSourceTimeZones()`).
- **Pravidla druhů modulů** nad stromem: `ModuleKindRules`.

## Rozhodnutí k designu (potvrzená, #201)

- ✓ **D1 — Výchozí stav je „nedostupný“.** Modul z dalšího kořene smí zdroj
  dat zapnout, jen když mu ho výslovně povolí politika serveru. Totéž platí
  pro doplněk hlavního repozitáře s příznakem `"restricted": true`
  v `module.jsonc` (smí ho mít jen `kind: addon`); dnes ho dostane
  `hosting.legacy`. Ostatní moduly hlavního repozitáře se politikou neřídí.
  Zda modul politice podléhá, říká jen `ModulePolicy::governs()`.
- ✓ **D2 — Politika je sekce `modulePolicy` v `server.json`:**
  `{"allow": {"<id modulu>": ["<id zdroje dat>", …] | ["*"]}}`. Zdroje dat
  se jmenují jen celým ID, nebo `*` = všechny. Chybějící sekce = nic
  povoleno. Neplatná sekce (jiný tvar, neplatné ID modulu nebo zdroje dat)
  = **nic povoleno** (fail-closed) a chyba v `doctor`; start aplikace ani
  `ds-upgrade` neselžou.
- ✓ **D3 — Spravuje ji jen `shpd-server module-policy`.** `list [--json]`,
  `allow <modul> <ds>…`, `revoke <modul> <ds>…`; `*` jako `<ds>`. Zápis
  atomicky (dočasný soubor + `rename`), ostatní klíče `server.json`
  beze změny, vlastník a práva podle původního souboru; nepovede-li se
  vlastníka nastavit, zápis končí chybou a původní soubor zůstává. `allow`
  odmítne modul, který v žádném kořeni není nebo politice nepodléhá;
  zdroj dat, který na serveru není, jen varuje (povolení předem).
  Výhledově ji může nastavovat agent hostingu — tímtéž zapisovačem.
- ✓ **D4 — Rozhoduje jen `DataSourceAddons`.** Nepovolený modul
  `ds-module list` ani stránka Doplňky nenabízí (ani mezi doplňky, ani mezi
  moduly z dalšího kořene) a `planEnable()` ho odmítne kódem `notAllowed`.
  Konzole má stejné pravidlo jako aplikace — žádný `--force`. Vypnutí
  politika neomezuje.
- ✓ **D5 — Politika se týká přímých modulů zdroje dat.** Povolení modulu
  kryje i moduly, které přinese jako závislosti. Instalační modul (volí ho
  správce serveru v `ds-create`) se nekontroluje.
- ✓ **D6 — Odebrání povolení modul nevypne.** Zdroj dat ho dál používá;
  `doctor` hlásí varování „modul zapnutý bez povolení“ (zdroj dat + modul).
  Vypnutí je vědomý krok (`ds-module disable`). `doctor` dál hlásí chybou
  neplatnou sekci a varováním povolení pro modul, který v žádném kořeni
  není. Modul z dalšího kořene, který nikdo nemá povolený ani zapnutý, se
  nehlásí.

## Co je potřeba udělat

### Commit 1 — `ModulePolicy` a příznak `restricted`

- `src/Core/Module/ModulePolicy.php` (readonly): `fromServerConfig()`
  / `fromArray(?array)`, `governs(ModuleDefinition, bool $inMainRoot)`,
  `allows(string $moduleId, string $dsId)`, `allowed(): array` (pro výpis),
  `problems(): list<string>` (neplatná sekce → prázdná politika +
  popis problému). Žádné čtení souborů mimo `ServerConfig`.
- `ServerConfig`: `modulePolicy` do `CORE_KEYS`, getter vracející surovou
  sekci (validace je v `ModulePolicy`, ne při `load()` — D2 fail-closed bez
  pádu aplikace).
- `ModuleDefinition`: volitelné `restricted` (bool, výchozí `false`);
  pravidlo „jen u `kind: addon`“ do `ModuleKindRules` (test nad stromem).
  `modules/hosting/legacy/module.jsonc` dostane `"restricted": true`.
- `docs/modules.md`: kap. 9 (doplňky) — příznak `restricted`; kap. 10 —
  nová podkapitola **10.10 Politika modulů serveru** (D1–D6, tvar sekce,
  příkaz); úprava postupu 10.7 (krok „povolit modul zdroji dat“).
- Testy: `ModulePolicyTest` (chybějící / prázdná / neplatná sekce, `*`,
  `governs` pro jádro, doplněk, `restricted` doplněk a modul z dalšího
  kořene).

### Commit 2 — pravidlo v `DataSourceAddons`

- Konstruktor dostane `ModulePolicy` a ID zdroje dat
  (`forDataSource()` si je načte sám; `DsModuleCommand` a továrna
  v `AddonsController` je předají).
- `snapshot()`: modul, který politice podléhá a zdroji dat povolený není,
  se nevypisuje v `availableAddons`, `availableExtraModules` ani `addons`
  — **pokud už není aktivní** (zapnutý zůstává vidět, aby šel vypnout, D6).
- `planEnable()`: nový kód `AddonRuleException::NOT_ALLOWED`
  (`notAllowed`) po kontrole existence, před resolverem. Závislosti
  povoleného modulu se nekontrolují (D5).
- `DsModuleCommand`: anglická věta k `notAllowed` („not allowed for this
  data source by the server module policy — ask the server administrator“);
  `--json` kontrakt beze změny tvaru.
- Frontend: `notAllowed` do seznamu kódů v `utils/addons.js`, texty
  `addons.rule.notAllowed` cs + en (`npm run check:i18n`).
- Testy: `DataSourceAddonsTest` (nepovolený se nenabízí, povolený ano,
  `*`, zapnutý nepovolený je vidět a jde vypnout, `enable` → `notAllowed`,
  povolený modul s nepovolenou závislostí z dalšího kořene projde),
  `DsModuleCommandTest` (`list` a `enable` s politikou).

### Commit 3 — `shpd-server module-policy`

- `src/Core/Config/ServerConfigFile.php`: jediný zápis `server.json` —
  `patch(string $key, mixed $value)` = přečíst, nahradit jeden klíč,
  `JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`,
  dočasný soubor ve stejném adresáři, práva a vlastník podle původního
  souboru (`FileOwnership::matchTo()` na dočasný soubor), `rename`. Chyba
  kteréhokoli kroku = výjimka, původní soubor nedotčený.
- `src/Command/Server/ModulePolicyCommand.php` (`list [--json]`,
  `allow`, `revoke`) podle D3; `list` ukazuje i aktivní moduly bez
  povolení (stejný výpočet jako doctor — commit 4) a problémy sekce.
  `revoke` posledního ID modul ze sekce odebere. Registrace v aplikaci
  `shpd-server`, `HelpCommand`, `docs/cli.md` (hlídá `HelpDriftTest`).
- Testy: zapisovač (zachování ostatních klíčů, práva, selhání zápisu nechá
  původní soubor), příkaz (allow / revoke / `*` / neznámý modul / modul
  mimo politiku / neexistující zdroj dat = varování / `--json`).

### Commit 4 — `doctor`, dokumentace provozu, stav tasku

- `DoctorCommand::checkModulePolicy()`: chyba = `ModulePolicy::problems()`;
  varování = povolení pro modul, který v žádném kořeni není; varování po
  zdrojích dat = přímý modul podléhající politice bez povolení (D5 — jen
  přímé moduly, instalační modul se přeskakuje). Výpočet nálezů jedna
  čistá funkce (`ModulePolicyFindings`), kterou sdílí `module-policy list`.
- `docs/operations/production.md`: v kapitole 8 (zdroj dat) a nové
  podkapitole k privátním modulům krok `shpd-server module-policy allow`.
  Na hostingovém zdroji dat povolit `hosting.legacy`.
- `docs/modules.md` 10.9: věta „per-modul oprávnění se neřeší“ zpřesnit
  (politika serveru řeší zapnutí, ne oprávnění uvnitř modulu).
- Stav tohoto tasku + `python3 scripts/tasks-index.py`.

## Mimo rozsah

- Aktualizace dalších kořenů v `upgrade` (`tasks/upgrade-extra-roots.md`).
- Politika podle třídy dat nebo příznaku v `main.json` (D2 — jen ID a `*`).
- Nastavování politiky z hostingu (agent) — jen nechat cestu přes
  `ServerConfigFile`.
- Instalační modul z dalšího kořene v `ds-create` (D5).

## Hotovo když

- [x] Na serveru bez sekce `modulePolicy` nenabízí `ds-module list` ani
      stránka Doplňky žádný modul z dalšího kořene ani `hosting.legacy`
      a `ds-module enable` je odmítne kódem `notAllowed`.
- [x] Po `shpd-server module-policy allow <modul> <ds>` ho ten zdroj dat
      vidí a zapne, jiný ne; s `*` všechny.
- [x] `revoke` modul nevypne; `doctor` hlásí varování se zdrojem dat
      a modulem; `module-policy list` totéž.
- [x] Neplatná sekce = nic povoleno + chyba v `doctor`, aplikace běží.
- [x] `module-policy` zachová ostatní klíče, vlastníka a práva
      `server.json`.
- [x] `vendor/bin/phpunit --filter 'ModulePolicy|DataSourceAddons|DsModuleCommand|ServerConfigFile|ModuleKindRules|HelpDrift|Doctor'`,
      pak celá sada; `cd frontend && npm run check:i18n && npm test`.

## Odchylky a doplnění proti zadání

- `server.json` nepatří uživateli Shipardu s právy 0600, ale `root` a skupině
  Shipardu s právy 0640 (`docs/operations/permissions.md`). `allow`
  a `revoke` proto běží jen pod rootem, `list` i bez něj. Agent hostingu pod
  uživatelem Shipardu by soubor zapsat nemohl — výhled z D3 s tím musí počítat.
- `ModuleKindRules` hlídá navíc, že doplněk bez `restricted` nezávisí na
  doplňku s ním: povolení se kontroluje jen u přímých modulů (D5), takže by
  ho závislostí přinesl kdokoli. Instalační modul smí.
- `allow` a `revoke` nad neplatnou sekcí nic nezapíšou — politika z ní je
  prázdná a zápis by zahodil, co v ní správce má.
- Když moduly nejdou načíst (chybějící další kořen), `doctor` i `list` to
  ohlásí jednou chybou a porovnání vynechají.
- Známá mez: nedokončený doplněk (`incomplete`), kterému správce mezitím
  odebral povolení, ze stránky Doplňky zmizí i s tlačítkem Dokončit; změnu
  uzavře další `ds-upgrade`.
