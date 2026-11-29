# Stránka Doplňky v Nastavení (#178 bod 5, D1–D12)

**Stav:** naplánováno — rozhodnutí #178 D1–D12 a upřesnění U1–U9 schválená; před ním `tasks/help-inactive-modules.md`

> Task pro Claude Code (6 commitů). Design: issue #178, komentář „Bod 5 —
> zapnutí doplňku z aplikace“. Navazuje na #170 (D5: cílový stav je
> stránka Doplňky v Nastavení) a `tasks/addon-modules.md`
> (`shpd-ds ds-module`). **Před tímto taskem** musí být hotový
> `tasks/help-inactive-modules.md` (#178 bod 3, D13) — zavádí hlavičku
> `modules:` na `HelpPage`, její kontrolu a lokalizované názvy modulů
> (U7), na kterých stojí odkazy na nápovědu a názvy doplňků na stránce.

## Kontext

- **Zapnutí dnes:** jen `shpd-ds ds-module enable|disable <id>`
  (`src/Command/DataSource/DsModuleCommand.php`). Pravidla: zapnout jde jen
  doplněk nebo modul z dalšího kořene; vypnout jen modul uvedený přímo
  v `modules`, mimo `install.*`, který nic jiného nepotřebuje; chybou jsou
  jen hlášky resolveru, které přidáním modulu přibyly. Zápis přes
  `MainConfigFile::patch`, pak `ds-upgrade` ve stejném procesu. Selže-li
  upgrade, `main.json` zůstává změněný. Pravidla žijí jen v příkazu.
- **Oprávnění:** PHP-FPM běží pod uživatelem, kterému patří `/opt/shipard/`
  a pod kterým `shpd-server upgrade` pouští `ds-upgrade`
  (`sudo -u shipard`); databázový uživatel zdroje dat má na své databázi
  všechna práva. Web tedy smí zapsat `main.json` i spustit upgrade.
- **Běh na pozadí z requestu v produkci:** `DetachedProcess::spawn()`
  + `BinPaths::shpdDsCommand()` — vzor
  `modules/core/mail/src/Preprocess/PreprocessSpawner.php` (selhání spawnu
  je provozní stav, ne výjimka). `ds-upgrade` z webu dnes spouští jen
  vývojářský dashboard (`development`).
- **Zámek:** `ds-upgrade` žádný nemá. Zámky serveru žijí v adresáři běhu
  (`CronProvisioner::lockPath()`, `AnalysisSlots`) — `flock` nad souborem
  otevřeným v módu `c`.
- **Cron:** dispatcher bere aktivní moduly z `main.json`
  (`DataSourceModules`) — mezi zápisem `main.json` a koncem upgradu by
  pouštěl úlohy doplňku, který ještě nemá tabulky.
- **Nastavení:** vlastní stránka s akcemi je **panel** (`panels[]`
  + položka `{panel, section, order}` v `settingsItems`, komponenta v mapě
  `panelComponents` v `frontend/src/components/layout/ContentArea.svelte`;
  vzory `dsSetup`, `dsAbout`). Navigace Nastavení
  (`SettingsController::collectItems()`) respektuje `adminOnly` u stránek,
  u panelů ne. Sekce Aplikace má dnes `dsSetup` (5), `appSettings` (10)
  a tisky (20, 30).
- **Navigace ve frontendu:** strom aplikace se načítá při každém vstupu do
  módu `app` (`AppShell.svelte` → `navigationStore.loadAppNavTree()`);
  strom Nastavení si `Sidebar.svelte` načte jen při změně módu; paleta
  příkazů (`stores/palette.svelte.js`) drží stromy všech módů po celou
  session (`sources`).
- **Názvy modulů:** lokalizované názvy a popisy nese `ModuleDefinition`
  od `tasks/help-inactive-modules.md` (dřív je četl jen `ModulesIndex`).
- **Nápověda:** aplikace čtečku nápovědy nemá — člověk ji čte na GitHubu,
  asistent nástroji `help_search` / `help_get_page`
  (`modules/core/help/src/HelpLibrary.php`). Hlavičku `modules:` čte
  `HelpPage` a kontroluje `scripts/help-index.py` od
  `tasks/help-inactive-modules.md`; mají ji stránky Evidence tržeb a Budov.
- **Read-only:** `ReadOnlyPolicy` je fail-closed per (controller, akce) —
  routa mimo tabulku je ve stavu `read_only` 403.

## Rozhodnutí (#178)

- **D1** — Stránka **Doplňky**: panel v Nastavení → Aplikace, jen pro
  administrátora — ne-admin položku v navigaci nevidí a endpointy mu vrací
  403.
- **D2** — Stránka ukazuje doplňky (`kind: addon`, i z dalších kořenů):
  název, popis, stav, odkaz na nápovědu a posledních několik změn. Stavy
  *Vypnuto*, *Zapnuto*, *Zapnuto jako závislost doplňku X* (nejde vypnout),
  *Probíhá…*, *Nedokončeno*. Moduly z dalších kořenů, které nejsou
  doplňky, zůstávají jen v CLI.
- **D3** — Pravidla zapnutí a vypnutí (resolver, co jde zapnout či
  vypnout, nově přibylé chyby) na jednom místě — služba v
  `src/Core/Module/`, kterou volá CLI i stránka.
- **D4** — Změna běží na pozadí stejnou cestou jako CLI: request ji ověří
  (D3) a spustí odpojený `shpd-ds ds-module enable|disable`; `ds-upgrade`
  uvnitř requestu ne. Ve zdroji dat běží nejvýš jedna změna, druhý
  požadavek dostane 409.
- **D5** — `ds-upgrade` a `ds-module` berou zámek zdroje dat — vylučuje
  souběh změny z aplikace s nasazením i dvou administrátorů.
- **D6** — Selže-li upgrade, `main.json` zůstává změněný (jako v CLI):
  stav *Nedokončeno* s chybou a akcí **Dokončit** (= `ds-upgrade`).
- **D7** — Po dokončení se znovu načte navigace aplikace i Nastavení.
- **D8** — Vypnutí se stejnými pravidly jako v CLI a s potvrzením: data
  zůstávají, sekce, akce a periodické úlohy doplňku zmizí.
- **D9** — Změnové endpointy nejsou v `ReadOnlyPolicy` (ve stavu
  `read_only` 403), čtení ano.
- **D10** — Kontroly před vypnutím jako obecný bod rozšíření: modul
  deklaruje třídu, která vrátí blokující nálezy a varování. Platí pro
  stránku i CLI — v CLI blok přebije `ds-module disable --force`,
  v aplikaci ne. První odběratelé: Evidence tržeb a Budovy.
- **D11** — Evidence změn v tabulce modulu `core.system`: modul, akce, kdo
  (uživatel aplikace, u CLI uživatel systému), kdy, výsledek. Zapisuje
  každá změna — ze stránky i z CLI.
- **D12** — Omezení ze strany serveru (co smí administrátor zdroje dat
  zapnout) je samostatná věc na později. Proto o tom, zda doplněk jde
  zapnout, rozhoduje jen služba z D3 — stránka ani API dostupnost
  nepočítají samy, politika serveru se později přidá na jedno místo.

## Upřesnění (potvrzená)

- ✓ **U1** — Jedna tabulka `core_system_module_changes` nese historii
  i stav běžící změny (D4, D11). Řádek vzniká před spuštěním procesu,
  proces ho uzavře. *Přerušeno* se odvozuje při čtení: řádek `running`,
  zámek zdroje dat nikdo nedrží a od založení uběhlo víc než 30 s
  (lhůta na start procesu). Přerušená změna po zápisu `main.json` je
  *Nedokončená*.
- ✓ **U2** — Zámek je soubor per zdroj dat v adresáři běhu serveru (vzor
  `CronProvisioner::lockPath()`). `ds-module` ho drží od kontroly pravidel
  přes zápis `main.json` po konec upgradu; `ds-upgrade` na něj čeká
  nejvýš 10 minut, pak skončí chybou s radou. Dispatcher cronu zdroj dat
  s drženým zámkem v daném tiku přeskočí — zavírá okno, kdy `main.json`
  tvrdí aktivní modul bez tabulek.
- ✓ **U3** — Úspěšný `ds-upgrade` (jakkoli spuštěný, i při nasazení)
  uzavře nedokončené změny, takže stránka neukazuje starou chybu.
  **Dokončit** = nový `shpd-ds ds-module finish <id>` (upgrade pod
  zámkem, zapsaný jako změna `upgrade`).
- ✓ **U4** — Pole `disableChecks` `[{class, order?}]` po vzoru
  `provisioners`. Kontroly běží pro každý modul, který vypnutím přestane
  být aktivní (nejen pro vypínaný). Výjimka z kontroly = blokující nález
  (fail-closed).
- ✓ **U5** — První kontroly: Evidence tržeb — neuzavřené tržby (čeká,
  odesílá se, odmítnutá) = **blok**, platná registrace = varování.
  Budovy — smlouvy V pořádku s nastavenou fakturací = varování.
- ✓ **U6** — Odkaz na nápovědu = stránky `help/` s hlavičkou `modules:`,
  která obsahuje id doplňku, na GitHubu (větev `stable`). Hlavičku na
  stránkách Budov a její kontrolu zavádí `tasks/help-inactive-modules.md`.
- ✓ **U7** — `ModuleDefinition` dostane lokalizované názvy a popisy (dnes je
  čte jen `ModulesIndex`); stránka je ukazuje v jazyce uživatele.
  Implementuje `tasks/help-inactive-modules.md` (U13).
- ✓ **U8** — Panel Doplňky v sekci Aplikace s `order: 40`, nová ikona
  `puzzle`; navigace Nastavení začne respektovat `adminOnly` u panelů
  stejně jako u stránek.
- ✓ **U9** — Po změně: navigace Nastavení se znovu načte (počítadlo
  v `navigationStore`), strom aplikace se zneplatní (načte se při návratu
  do aplikace), paleta příkazů zahodí uložené stromy.

## Před implementací přečti

- `tasks/help-inactive-modules.md` — musí být hotový (implementační
  poznámky: `HelpPage::$modules`, lokalizovaný název modulu)
- `docs/modules.md` kap. 5 (vzor pole `provisioners`: `{class, order?}`,
  rozhraní, kontext, pravidla nad stromem), kap. 9 Doplňky, kap. 11
  `ds-upgrade`
- `docs/cli.md` § `ds-module`, § `ds-upgrade-all`, § `cron`
- `docs/app-settings.md` § Panel, `docs/frontend.md` (navigace),
  `docs/rest-api.md` (konvence chyb), `docs/ds-state.md` (read-only, §8
  cron a aktivní moduly)
- `docs/operations/permissions.md` a `CLAUDE.md` → Soubory zapisované
  z CLI do adresáře zdroje dat; `CLAUDE.md` → Frontend — ikony
- `docs/help-authoring.md` §3 (hlavička), §6 (kontrola), §8 (katalog)
- `src/Command/DataSource/DsModuleCommand.php`
  + `tests/Unit/Command/DataSource/DsModuleCommandTest.php`,
  `src/Command/DataSource/DsUpgradeCommand.php`,
  `src/Command/Server/CronCommand.php`, `src/Core/Server/DataSourceModules.php`,
  `src/Core/Server/CronProvisioner.php`,
  `modules/core/mail/src/Analysis/AnalysisSlots.php`
- `src/Core/Module/ModuleProvisioner.php`, `ModuleProvisionContext.php`,
  `ModuleProvisionerRules.php`, `ModuleDefinition.php`, `ModulesIndex.php`
- `src/Core/Process/DetachedProcess.php`, `src/Cli/BinPaths.php`,
  `modules/core/mail/src/Preprocess/PreprocessSpawner.php`
- `src/Api/Router.php`, `src/Api/ReadOnlyPolicy.php`,
  `src/Api/Controller/SettingsController.php` (`collectItems`),
  `src/Api/Controller/OverviewController.php` (kontrola administrátora)
- `frontend/src/components/layout/ContentArea.svelte`, `Sidebar.svelte`,
  `AppShell.svelte`, `stores/navigation.svelte.js`,
  `stores/palette.svelte.js`, `components/settings/DsAbout.svelte` (vzor
  panelu), `icons.js`, `components/ui/` (`PageHeader`, `ConfirmDialog`,
  `Notice`, `Badge`, `Card`, `OptionRow`, `Button`)
- `modules/core/help/src/HelpLibrary.php`, `HelpPage.php`,
  `scripts/help-index.py`
- `modules/economy/salesRegistration/src/Queue/SaleState.php` (`OPEN`),
  `modules/facility/buildings/src/ContractInvoicingSource.php` (která
  smlouva se fakturuje)

## 1. Pravidla ve službě a zámek zdroje dat (D3, D5, U2)

- **Služba** (návrh `Shipard\Core\Module\DataSourceAddons`) nad definicemi
  modulů, přímými moduly z `main.json` a resolverem:
  - `snapshot()` — to, co dnes vrací `ds-module list --json` (přímé
    moduly, aktivní s druhem, dostupné doplňky a moduly z dalších kořenů,
    chyby resolveru), navíc pro každý doplněk stav `disabled` / `enabled`
    / `dependency` a `requiredBy`;
  - `planEnable(string $id)` / `planDisable(string $id)` — nový seznam
    modulů, nebo chyba s kódem (`notFound`, `installModule`,
    `coreModule`, `alreadyActive`, `wouldNotResolve` s hláškami,
    `notEnabled`, `notDirect`, `requiredBy`); `planDisable` vrací i moduly,
    které vypnutím přestanou být aktivní (krok 3).
  - Přesně dnešní pravidla `DsModuleCommand` včetně „přibylých“ hlášek
    resolveru a varování nad současným seznamem.
- `DsModuleCommand` jen nad službou; výstup `list` i `--json` beze změny
  (kontrakt `docs/cli.md`). Dnešní testy příkazu projdou beze změny
  očekávání. Texty CLI zůstávají anglicky.
- **Zámek** (návrh `DataSourceUpgradeLock`): soubor per zdroj dat
  v adresáři běhu serveru, `flock`. `acquire(timeout)`, `tryAcquire()`,
  `isHeld()` (pro API a pro odvození přerušené změny). **Znovu vstupitelný
  v rámci procesu** — `ds-module` drží zámek a volá `ds-upgrade` ve
  stejném procesu (druhý `fopen` + `LOCK_EX` téhož souboru v jednom
  procesu by se zablokoval sám na sobě).
  - `ds-upgrade` čeká nejvýš 10 minut, pak exit 1 s radou;
  - `ds-module enable|disable` drží zámek od kontroly pravidel po konec
    upgradu;
  - soubor zámku založený pod rootem (`sudo shpd-ds ds-upgrade`) musí jít
    otevřít z PHP-FPM — vlastník podle pravidla zápisů pod rootem, položka
    v `PermissionSpec`.
- **Dispatcher cronu** zdroj dat s drženým zámkem v tiku přeskočí (log
  `info`, čítač ve výpisu po vzoru `cronDisabledDataSources`).
- **Testy:** služba (všechna dnešní pravidla), zámek (držení, znovu
  vstupitelnost, `tryAcquire` z jiného procesu), `ds-upgrade` čeká na
  zámek a po timeoutu skončí chybou, cron zdroj dat se zámkem přeskočí.

Commit 1 (`refactor(modules): pravidla doplňků ve službě, zámek upgradu zdroje dat (#178 D3, D5)`).

## 2. Evidence změn (D6, D11, U1, U3)

- **Tabulka** `core_system_module_changes` v `core.system` (`tableId`
  z `shpd-server next-table-id`; `adminOnly`, `systemManaged`,
  `hideFromNavigation`; v `keepOnReset` — historie konfigurace zdroje dat
  přežívá `ds-reset` stejně jako `main.json`). Sloupce (návrh):
  - `module`, `action` (`enable` / `disable` / `upgrade`), `source`
    (`app` / `cli`);
  - `user` (reference na uživatele, jen `app`), `os_user` (jen `cli`:
    `SUDO_USER`, jinak `posix_getpwuid`);
  - `state` (`running` / `done` / `failed` / `incomplete`),
    `config_written`, `forced`;
  - `findings` (JSON nálezů, které uživatel potvrdil nebo CLI přebilo),
    `message`, `output_tail` (posledních ~4 kB výpisu);
  - `created`, `finished`, `completed_later` (kdy nedokončenou změnu
    uzavřel pozdější úspěšný upgrade).
- **Služba** (návrh `ModuleChangeLog`) — jediný zápis do tabulky:
  založení (`running`), `markConfigWritten()`, uzavření (`done` /
  `failed` / `incomplete`), `closeIncomplete()`; čtení posledních změn
  a běžící změny s odvozeným stavem podle U1.
- **`ds-module enable|disable`** změnu zapíše (`source: cli`). S volbou
  `--change=<id>` místo založení převezme řádek, který založilo API —
  jen řádek ve stavu `running` se stejným modulem a akcí, jinak chyba.
  Zdroj dat, který tabulku ještě nemá (první upgrade na tuto verzi): jen
  varování, příkaz pokračuje.
- **`ds-module finish <id> [--change=<id>]`** (U3) — jen když poslední
  změna doplňku je `incomplete`; pod zámkem pustí `ds-upgrade`, zapíše
  změnu `upgrade`.
- **Úspěšný `ds-upgrade`** na konci zavolá `closeIncomplete()` (U3).
- **Testy:** služba (založení, převzetí, uzavření, odvození přerušené
  a nedokončené změny), CLI (záznam z konzole, `--change`, `finish`,
  zdroj dat bez tabulky), `ds-upgrade` uzavře nedokončené změny.

Commit 2 (`feat(modules): evidence změn doplňků a ds-module finish (#178 D6, D11)`).

## 3. Kontroly před vypnutím (D10, U4, U5)

```jsonc
// module.jsonc doplňku
"disableChecks": [
    { "class": "Shipard\\Module\\Economy\\SalesRegistration\\Addon\\SalesDisableCheck" }
]
```

- Rozhraní `Shipard\Core\Module\ModuleDisableCheck`:
  `check(ModuleDisableCheckContext $context): list<ModuleDisableFinding>`.
  Kontext jako `ModuleProvisionContext` (spojení, konfigurace zdroje dat,
  zkompilovaná konfigurace) + jazyk textů. Nález: `severity` (`block` /
  `warning`), `message` (z katalogu modulu v jazyce kontextu), nepovinně
  `count`.
- Pravidla `ModuleDisableCheckRules` nad stromem (vzor
  `ModuleProvisionerRules`): třída v namespace modulu, bez argumentů
  konstruktoru, implementuje rozhraní; neznámý klíč položky a duplicita =
  chyba načtení modulu.
- Kontroly běží pro každý modul z `planDisable()`, který vypnutím přestane
  být aktivní, v pořadí resolvovaných modulů a `order`. Výjimka z kontroly
  = blokující nález „Kontrolu doplňku X nešlo provést“ + `ErrorLogger`
  (fail-closed, U4).
- **CLI `ds-module disable`:** blok → exit 1 a výpis nálezů; `--force`
  blok přebije a zapíše `forced` a nálezy do změny; varování vypíše
  a pokračuje (CLI je neinteraktivní). Texty nálezů v CLI anglicky.
- **První kontroly (U5):**
  - Evidence tržeb — tržby ve stavech `SaleState::OPEN` = blok (s počtem);
    živá registrace platná k dnešku = varování;
  - Budovy — smlouvy V pořádku s nastavenou fakturací (stejná podmínka
    jako `ContractInvoicingSource`) = varování (s počtem).
  - Texty do katalogů modulů (cs + en).
- **Testy:** pravidla stromu, služba (fail-closed, víc modulů najednou),
  CLI (blok, `--force`, varování), kontroly obou doplňků.

Commit 3 (`feat(modules): kontroly před vypnutím doplňku — disableChecks (#178 D10)`).

## 4. API (D1, D4, D6, D9)

Controller `AddonsController` (routa `addons`), jen administrátor —
ostatním 403 `FORBIDDEN` jako `OverviewController`.

- `GET /api/v1/_ui/addons` → `{addons, change, history}`:
  - `addons[]`: `id`, `name`, `description` (jazyk uživatele, U7),
    `state` (`disabled` / `enabled` / `dependency` / `running` /
    `incomplete`), `requiredBy`, `help` (`[{title, url}]`, U6),
    `lastChange`; u `incomplete` i `message` a `output_tail`;
  - `change`: běžící změna nebo `null`;
  - `history`: posledních 10 změn všech doplňků (modul, akce, kdo — jméno
    uživatele nebo „konzole (os_user)“, kdy, výsledek, zpráva).
- `GET /api/v1/_ui/addons/{id}/disable-check` → `{findings, modules}`
  (moduly, které vypnutím přestanou být aktivní), nebo 422 s chybou
  pravidel.
- `POST /api/v1/_ui/addons/{id}/enable`,
  `POST …/{id}/disable` (`{"acknowledgeWarnings": true}`),
  `POST …/{id}/finish` → 202 `{change}`.
- **Chyby:** 404 `ADDON_NOT_FOUND` (neexistuje nebo není doplněk);
  409 `ADDON_CHANGE_RUNNING` (běžící změna nebo držený zámek — i upgrade
  z nasazení); 422 `ADDON_RULES` s kódem z kroku 1 a hláškami;
  409 `ADDON_DISABLE_BLOCKED` s nálezy; 409 `ADDON_DISABLE_UNCONFIRMED`
  s nálezy (varování nepotvrzená, nebo se od dialogu změnila — porovnání
  podle obsahu); 409 `ADDON_NOT_INCOMPLETE` u `finish`;
  500 `ADDON_SPAWN_FAILED` (řádek změny se uzavře jako `failed`).
- **Postup POST:** pravidla (služba) → kontroly (u vypnutí) → krátce
  `tryAcquire()` zámku + kontrola živé běžící změny → založení řádku →
  spawn `shpd-ds ds-module <akce> <id> --change=<id>` s cwd v adresáři
  zdroje dat (`DetachedProcess`, `BinPaths::shpdDsCommand()`), výstup do
  logu v `tmp/` zdroje dat → uvolnění zámku → 202. Dvojí POST nesmí
  spustit dvě změny. Spawn je test seam (vzor `PreprocessSpawner`).
- **`ReadOnlyPolicy`:** `addons` → `list` a `disableCheck` Allow, změnové
  akce v tabulce chybí (403) — komentář, že záměrně.
- **Log:** `ErrorLogger::info` každé spuštění (uživatel, modul, akce, id
  změny).
- **Testy controlleru:** oprávnění, read-only, všechny chyby, souběh,
  spawn podvržený.

Commit 4 (`feat(api): doplňky — seznam, zapnutí a vypnutí na pozadí (#178 D1, D4, D6, D9)`).

## 5. Stránka Doplňky (D1, D2, D7, D8, U6–U9)

- **Deklarace:** `core.system` `module.jsonc` — panel `addons` (Doplňky /
  Add-ons, ikona `puzzle`, `adminOnly: true`), položka v `settingsItems`
  sekce `app` s `order: 40`. `SettingsController::collectItems()`
  respektuje `adminOnly` panelu stejně jako u stránek (U8) — test.
- `icons.js`: `puzzle` → `faPuzzlePiece`.
- **`components/settings/AddonsPanel.svelte`** + `api/addons.js`:
  - `PageHeader`, seznam doplňků: název, popis, štítek stavu (`Badge`),
    odkazy na nápovědu, tlačítko **Zapnout** / **Vypnout** / **Dokončit**;
    doplněk aktivní jako závislost bez tlačítka, s textem „Potřebuje ho X“;
  - u *Nedokončeno* `Notice` s chybou a rozbalitelným koncem výpisu;
  - pod seznamem **Historie změn**.
- **Zapnout** → `ConfirmDialog` (co se stane: nové sekce a tabulky, chvíli
  to trvá) → POST → *Probíhá…*, ostatní tlačítka stránky zablokovaná;
  polling `GET /_ui/addons` po 2 s, dokud změna běží a stránka je vidět;
  po doběhnutí toast a obnovení navigace (D7, U9).
- **Vypnout** → `GET disable-check` → dialog s nálezy (blok = `Notice`
  error a Vypnout nejde, varování = `Notice` warning) a textem D8 →
  potvrzení → POST s `acknowledgeWarnings`; 409 s nálezy dialog překreslí.
- **Obnovení navigace (U9):** počítadlo v `navigationStore` (např.
  `settingsNavVersion`), které `Sidebar.svelte` čte v efektu módu; strom
  aplikace zneplatnit (načte se při návratu do aplikace); paleta zahodí
  `sources`.
- Čisté funkce (stav → štítek a tlačítka, potřeba pollingu, dialog
  z nálezů) v `utils/addons.js` s testy ve `frontend/tests/Unit/`.
- Texty v `i18n/cs.js` a `en.js` (`npm run check:i18n`), kódy chyb
  v `i18n/errors.js`.
- **Ověření v prohlížeči** na volném zdroji dat: zapnutí a vypnutí Budov
  (sekce se objeví a zmizí bez obnovení stránky), vypnutí Evidence tržeb
  s neodeslanou tržbou (blok) a s platnou registrací (varování),
  ne-admin položku nevidí a dostane 403, read-only 403, *Nedokončeno*
  (podvržená chyba upgradu) a **Dokončit**, telefonní šířka.

Commit 5 (`feat(frontend): stránka Doplňky v Nastavení (#178 D1, D2, D7, D8)`).

## 6. Nápověda a dokumentace

- **Nápověda doplňku (U6):** stránky s doplňkem v `HelpPage::$modules`
  (z `tasks/help-inactive-modules.md`); URL stránky na GitHubu z jednoho
  místa (repozitář, větev `stable`, cesta `help/<cesta>`).
- **Nová úlohová stránka** `help/doplnky.md` (zapnutí a vypnutí doplňku:
  kde stránka je, kdo ji vidí, co se stane po zapnutí, vypnutí a data,
  proč vypnutí nejde, *Nedokončeno*); odkaz z katalogu
  `help/co-shipard-umi.md` — oddíl Doplňky („ve zdroji dat je zapíná
  správce“ → administrátor v Nastavení → Aplikace → Doplňky).
- `help/evidence-trzeb/registrace-a-certifikat.md` (Zapnutí doplňku),
  `help/budovy/nastaveni.md`, `help/co-dnes-nejde.md` (odstavec
  „Doplněk nezapneš z aplikace“ pryč; kam jdou zprávy evidence tržeb dál
  nastavuje jen správce serveru), `python3 scripts/help-index.py`.
- `docs/modules.md` kap. 5 (pole `disableChecks`), kap. 9 (stránka
  Doplňky, zámek, evidence změn; věta „zatím jen CLI“ pryč), kap. 11
  (zámek, uzavření nedokončených změn); `docs/cli.md` § `ds-module`
  (`finish`, `--change`, `--force`, kontroly, zámek, evidence)
  a § `ds-upgrade` (zámek); `docs/app-settings.md` § Panel (`adminOnly`
  v Nastavení, panel Doplňky); `docs/rest-api.md` (`/_ui/addons`);
  `docs/ds-state.md` (read-only, cron přeskočí zdroj dat při upgradu);
  `docs/operations/permissions.md` (soubor zámku); `docs/frontend.md`
  (obnovení navigace); `CLAUDE.md` → Modulový systém (zapnutí z aplikace,
  `disableChecks`, zámek) a tabulka dokumentů;
  `modules/economy/salesRegistration/docs/sales-registration.md` § 8
  bod 5 jako vyřešený; README obou doplňků (zapnutí).
- `**Stav:**` tasku, `python3 scripts/tasks-index.py`.

Commit 6 (`docs: stránka Doplňky, kontroly vypnutí, zámek upgradu (#178 D1–D12)`).

## Hotovo když

- [ ] pravidla zapnutí a vypnutí jsou jen ve službě; `ds-module` nad ní
      beze změny chování i výstupu (dnešní testy beze změny očekávání)
- [ ] `ds-upgrade` a `ds-module` drží zámek zdroje dat; `ds-upgrade` na
      něj čeká, po timeoutu skončí chybou; cron zdroj dat se zámkem
      přeskočí — testy
- [ ] tabulka změn: záznam ze stránky i z CLI, převzetí `--change`,
      `finish`, odvozené *Přerušeno* a *Nedokončeno*, úspěšný upgrade
      uzavře nedokončené — testy
- [ ] `disableChecks` s pravidly nad stromem; kontroly všech modulů, které
      vypnutím přestanou být aktivní; výjimka = blok; CLI blok, `--force`,
      varování; kontroly Evidence tržeb a Budov — testy
- [ ] API: oprávnění, read-only, 404 / 409 / 422 / 500 podle kroku 4,
      souběh, dvojí POST — testy
- [ ] stránka: zapnutí, vypnutí s blokem i varováním, *Probíhá…*,
      *Nedokončeno* a Dokončit, historie, obnovení navigace bez obnovení
      stránky, ne-admin bez položky; testy čistých funkcí; ověřeno
      v prohlížeči podle kroku 5
- [ ] nápověda (`help/doplnky.md`, katalog, stránky doplňků,
      `co-dnes-nejde.md`) a dokumentace podle kroku 6; `help-index.py
      --check` a `tasks-index.py --check` projdou
- [ ] celá sada PHPUnit a `npm test` lokálně zelené, `npm run build`
      projde

## Implementační poznámky

(doplní implementace)
