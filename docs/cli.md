# CLI nástroje — kompletní reference

Shipard má dvě hlavní CLI utility a čtyři podpůrné shell skripty. Dohromady
pokrývají instalaci serveru, vytváření a správu datových zdrojů (DS),
údržbu (secrets, mail-router, AI připojení) a vývojový workflow.

| Nástroj | Účel | Spouštět z |
|---------|------|-----------|
| `shpd-server` | Správa serveru a DS na úrovni serveru (vytváření DS, hromadné upgrade, mapování domén) | libovolný CWD |
| `shpd-ds` | Správa konkrétního datového zdroje (schéma, uživatelé, secrets, mail, AI, seedy) | adresář DS (musí obsahovat `config/main.json`) |
| `scripts/dev-update.sh` | Po `git pull` — sync composer/npm/build | repo root (skript si dohledá sám) |
| `scripts/install-packages.sh` | Jednorázová instalace systémových balíčků (PHP, MariaDB, nginx, …) | repo root, jako root |
| `scripts/dev-bootstrap.sh` | Celé vývojové prostředí jedním příkazem (Multipass, WSL, čisté Ubuntu) | odkudkoli, pod běžným uživatelem |
| `scripts/multipass/test-round.sh` | Testovací kolo na čisté Multipass VM — instalace cestou nováčka + `shpd-server test-round` (#146) | hostitel s Multipassem (macOS, Linux), bez checkoutu |

`scripts/install-packages.sh` vytvoří symlinky `/usr/bin/shpd-server`
a `/usr/bin/shpd-ds`, takže oba nástroje jsou poté volatelné odkudkoliv.
V repu lze nástroje spustit i přímo přes `php bin/shpd-server` /
`php bin/shpd-ds` — stejné chování, žádný setup nepotřeba.

### Příkazy jádra a příkazy modulů

Příkaz, který patří jen jednomu modulu, žije v modulu (#172): třída
v `modules/<skupina>/<modul>/src/Command/`, deklarace v `module.jsonc`
(`commands` pro `shpd-ds`, `serverCommands` pro `shpd-server` —
[modules.md](modules.md) kap. 5). V jádře (`src/Command/`) zůstává, co je
společné všem zdrojům dat, nástroje přes víc modulů a agenti serveru.
U příkazu modulu je v této referenci řádek „Modul: `<id>`“.

- **`shpd-ds` nabízí jen příkazy jádra a modulů aktivních ve zdroji dat**
  v aktuálním adresáři (přímé moduly z `config/main.json` rozvinuté
  o závislosti). Zdroj dat hostingu (`install.hosting`) tak nemá
  `vat-periods-ensure` ani `mail-analyze` — `mail-outbox-run` má (odchozí
  pošta `core.mailOutbound` patří i hostingu) —, běžný zdroj dat nemá
  `hosting-oidc-init`.
- **Příkaz neaktivního modulu končí chybou, která modul jmenuje** (exit 1):
  `Command "vat-periods-ensure" belongs to module economy.vat, which is not
  active in this data source.` Neznámé jméno dál končí obecným
  „command not defined“.
- **Mimo zdroj dat** (adresář bez `config/main.json`) zná `shpd-ds` jen
  jádro; příkaz modulu tam končí chybou `… belongs to module <id>; run it
  from a data source directory where the module is active.` Platí to
  i pro příkazy, které jen porovnávají soubory (`ai-eval-compare`,
  `vat-filing-xml-diff`) — pouštějí se ze zdroje dat s jejich modulem.
- **Moduly zdroje dat nejde určit** (nečitelný `main.json`, chyba
  resolveru) → `shpd-ds` nabídne příkazy všech modulů a na chybový výstup
  vypíše jeden řádek varování (`modules of the data source cannot be
  determined — offering commands of all modules; see shipard.log`).
- **`shpd-server`** registruje `serverCommands` všech modulů ve stromu —
  ve zdroji dat neběží, aktivní moduly pro něj nic neznamenají.
- **Nápověda** (`help`): příkazy jádra jsou psané ručně, pod nimi je
  generovaná část `Modules:` — pro každý modul s příkazy nadpis
  `<id modulu> — <název modulu>` a řádky `<jméno>  <popis>` (popis příkazu
  z jeho `setDescription()`). Drift test (`HelpDriftTest`) hlídá obojí.
- **Nový příkaz modulu** = třída v `src/Command/` modulu + řádek
  v `commands`; factory ani `HelpCommand` se nemění. Jména jsou unikátní
  napříč jádrem a moduly (`ModuleCommandRules`, test nad stromem).

---

## `shpd-server` — kompletní reference

Server-level příkazy. Nepředpokládají žádný konkrétní DS jako CWD; pracují
nad `/etc/shipard/server.json` a `/opt/shipard/data-sources/`.

### `version`

```bash
shpd-server version
```

Vypíše verzi nástroje včetně git hashe HEAD (např. `Shipard 0.1.1 (abc1234)`;
bez dostupného gitu jen `Shipard 0.1.1`). Žádné options, žádné side-effecty.
Zdroj verze: `Shipard\Core\Version`.

### `help`

```bash
shpd-server help
```

Vypíše seznam příkazů a jejich popis. Default command — `shpd-server` bez
argumentů spustí `help`.

### `server-init`

```bash
sudo shpd-server server-init                              # development, user z $SUDO_USER
sudo shpd-server server-init --mode=production            # default user 'shipard'
sudo shpd-server server-init --mode=development --user=alice
```

Inicializuje server: vytvoří `/etc/shipard/server.json` (ownership `root:<user>`,
mode 0640), vygeneruje admin DB credentials (uživatel pro `CREATE DATABASE` /
`CREATE USER`). Spouští se **jednou** při instalaci serveru, typicky po
`scripts/install-packages.sh`.

Nová instalace v režimu `development` dostane do `server.json` sekci
`"devAccess": {"httpsIp": true}` — https na IP adrese serveru (#183 D3);
certifikát a site nginx pak vyrobí `sudo shpd-server dev-https`. Ve WSL se
sekce nezapíše (prohlížeč ve Windows chodí přes `localhost`, který je
zabezpečený kontext i bez certifikátu). Existující `server.json` příkaz
nemění, takže stávající servery zůstávají u http, dokud sekci nedoplníš.

| Opce | Význam |
|------|--------|
| `--mode <development\|production>` | Operační režim. Zapíše se do `server.json` jako `mode`. Default: `development`. |
| `--user <name>` | Shipard user (vlastní `/opt/shipard/`, běží jako PHP-FPM pool). Default: `$SUDO_USER` v development, `shipard` v production. |

### `doctor`

```bash
shpd-server doctor
```

Read-only health check. Vypíše:

- **Mode** z `/etc/shipard/server.json`
- **Shipard user** (detekce z owner `/opt/shipard/`)
- **PHP-FPM pool user** (z `/etc/php/*/fpm/pool.d/shipard.conf`)
- **Filesystem checks** — per-cesta kontrola existence + type + owner + group + mode
  dle [permission kontraktu](operations/permissions.md)
- **System config includes** — warn-only: živý nginx site a FPM pool
  includují verzované `shipard-common.conf` / `shipard-fpm-common.conf`
  (viz [production.md §6](operations/production.md)); nikdy nemění exit code
- **Development HTTPS** — jen v režimu `development`, pro každý zapnutý
  https vstup ze sekce `devAccess` (#183 U1, U11; pravidla
  `Core\Server\DevHttpsDoctor` nad týmž rozhodnutím jako `dev-https`):
  certifikát existuje a je čitelný; **chyba**, když vypršel, když v SAN
  chybí adresa serveru (vstup přes IP — adresa navíc nevadí) nebo jméno
  (vstup přes jméno), nebo když k němu nepatří klíč; **varování** méně než
  14 dní před koncem platnosti. Jméno se na serveru musí překládat na
  tento server (loopback nebo adresa rozhraní, i přes `/etc/hosts`) —
  jinak chyba, testovací kolo a videa by na něj nedosáhly. Site
  `shipard-https.conf` neaktivní nebo zastaralý = varování s příkazem
  `sudo shpd-server dev-https`; stejně cizí `default_server` na 443 a chybná
  hodnota v `devAccess`. Klíč je `root:root 0600`, takže shodu klíče
  s certifikátem doctor ověří jen pod rootem; certifikát pro jméno, na
  který bez roota nedosáhne (symlink do adresáře certbotu), hlásí varováním
  s radou `sudo shpd-server doctor`. `devAccess` v režimu `production` =
  varování, sekce se nepoužije. **Shipard na IPv6** (#183 D8, U27): když
  některý site soubor Shipardu v `sites-enabled` (`shipard.conf`,
  `shipard-https.conf`) má `listen` na IPv6 (`[::]` nebo konkrétní adresu)
  **a** server má globální IPv6 adresu (ne loopback, link-local ani ULA
  `fc00::/7`), je to varování s adresou — vývojářský dashboard nemá
  přihlášení a síť musí blokovat příchozí spojení z internetu. Hlásí se
  i při `devAccess.ipv6: true` (záměr, připomínka zůstává), i u ručně
  upraveného http site a i bez zapnutého https vstupu; jen s ULA nebo bez
  IPv6 `listen` mlčí. `devAccess.ipv6: true` na serveru bez IPv6 v jádře =
  varování, https zůstává na IPv4.
- **Cron** — `/etc/cron.d/shipard` existuje a marker odpovídá aktuální
  verzi šablony (zastaralá šablona = error v každém režimu, #115 U5);
  heartbeaty slotů nejsou zatuchlé (`minute` > 10 min, `two-minutes`
  > 15 min, `five-minutes` > 20 min; `daily`/`weekly` jen warning; selhané
  joby z posledního běhu = warning). Na **produkci** je chybějící soubor
  i zatuchlý nebo chybějící heartbeat krátkých slotů error. **Mimo
  produkci** (#115 D6) jen varování bez vlivu na exit code: chybějící
  soubor `⚠ … missing — periodic jobs … are not running` s radou
  `sudo shpd-server cron-install` a větou, že první instalace vypne cron
  existujícím zdrojům dat; zatuchlý heartbeat `⚠` s radou
  `systemctl status cron` (uspaný notebook, zastavená VM).
- **PHP extensions** — rozšíření, která `composer.json` vyžaduje (`ext-*`
  v `require`: `bcmath`, `curl`, `dom`, `intl`, `openssl`, `zip`), jsou načtená (#146 D10);
  chybějící = error s balíčkem k doinstalování (`sudo apt install
  php8.5-bcmath && sudo systemctl restart php8.5-fpm`). Nový server je
  dostane ze `scripts/install-packages.sh`, existující jen ručně (`upgrade`
  balíčky neinstaluje) — proto to hlídá doctor, ne až `Call to undefined
  function` při prvním výpočtu částek dokladu
- **Data source DB connections** — pokus o `SELECT 1` na každý DS. Tamtéž
  **režim zdroje dat** (#56 D11, [ds-mode.md](ds-mode.md)): `✗`
  neplatná hodnota `operatingMode` v `main.json` (`operatingMode in
  main.json is invalid ("…") — the data source runs as live`, chyba
  s radou `shpd-ds ds-mode`); `⚠` příznak `enableReset`, který se už
  nečte (`"enableReset" in main.json is no longer read … shpd-ds ds-mode
  trial`, v každém režimu serveru); na produkčním serveru `⚠` zdroj dat
  v režimu převodu (jde resetovat i z aplikace) a `·` zkušební zdroj dat
  (jde resetovat — jen pro přehled, není to nález)
- **Data source secrets** — tajemství zdrojů dat v `secrets/`
  ([operations/secrets.md](operations/secrets.md) §5, #126 B1, B2): `✗`
  tajemství v `config/main.json` (`… still in config/main.json — ignored;
  run shpd-ds ds-upgrade`; hodnota se za běhu ignoruje, jedna chyba za
  zdroj dat — chybí-li zároveň soubor, stačí tento řádek), `✗` chybějící
  heslo k databázi (`secrets/db.password`), `⚠` OIDC provider bez
  `secrets/oidc-<id>.client-secret` (přihlášení přes něj selže), `⚠`
  `mail.relay` s `username` bez hesla; souhrn `N data source(s) keep
  ignored secrets in config/main.json (shpd-server ds-upgrade-all moves
  them)` / `All secrets in secrets/ ✓`. Čte jen přítomnost souborů, nikdy
  hodnoty
- **Data source states** — stavy z `config/state.json`
  ([ds-state.md](ds-state.md)): počty per stav a `cron off N`, `⚠` DS
  v maintenance déle než 7 dní (zapomenutá? D8), `✗` poškozený
  `state.json` (DS fail-closed zavřený — počítá se jako chyba), `·` ostatní
  ne-active DS; vypnutý přepínač periodických úloh ([ds-state.md](ds-state.md)
  §8) na **produkčním** serveru `⚠ <id>: cron off — periodic jobs are not
  running (shpd-ds ds-state cron --on)`, jinde `· <id>: cron off` — řádek
  nezávislý na řádku o stavu, nikdy nezvyšuje počet chyb
- **Data source auth policy** — klíč `auth.pin` zdrojů dat
  ([auth.md](auth.md) → Auth politika per DS, #177 U21): `✗ <id>: auth.pin
  is invalid — <co je špatně>; PIN stays disabled until config/main.json is
  fixed` (jedna chyba za zdroj dat — platí výchozí hodnoty s vypnutým
  PINem), jinak `All auth policies valid ✓`. Zdroj dat s nepoužitelným
  `main.json` tu chybí, hlásí ho *Data source DB connections*
- **Module policy** — politika modulů serveru (#201 D6,
  [modules.md](modules.md) 10.10): `✗` neplatná sekce `modulePolicy` (nic
  není povoleno — počítá se jako chyba, další nálezy se vynechají)
  a moduly, které nejdou načíst; `⚠` povolení pro modul, který v žádném
  kořeni není, a zdroj dat s modulem zapnutým bez povolení, obojí
  s příkazem `module-policy`. Varování exit code nemění. Porovnává se jen
  s přímými moduly z `main.json`; modul, který nikdo nemá povolený ani
  zapnutý, se nehlásí
- **Data source time zones** — časová zóna zdrojů dat
  ([time-zone.md](time-zone.md), #179 D8): řádek `<id>: <zóna> (config |
  country)` za každý zdroj dat (odkud zóna je — `main.json`, nebo výchozí
  zóna země) a `✗ <id>: <důvod> — the API answers 503 and shpd-ds refuses
  commands; fix with: shpd-ds ds-timezone set <zone>` u neplatného
  `timeZone` v `main.json` a u zdroje dat bez klíče, jehož země výchozí
  zónu nemá (počítá se jako chyba — zdroj dat je fail-closed zavřený);
  bez chyb souhrn `All time zones valid ✓`. Zdroj dat s nepoužitelným
  `main.json` tu chybí, hlásí ho *Data source DB connections*
- **Outbound mail** — řádek `Mail safety` s režimem pojistky odchozí pošty
  ([mail/outbound.md](mail/outbound.md) § Pojistka): cíl přesměrování
  a zdroj režimu (`configured` / `default`); `✗` chybná sekce `mail.safety`
  (nic neodejde — počítá se jako chyba), `⚠` vypnutá pojistka na
  neprodukčním serveru. Pod ním pojistky zdrojů dat (#191 D32, D33):
  `✗ <id>: mail.safety in main.json is invalid — …` (chyba, i když sekci
  pojistka serveru právě překrývá), `⚠ … is ignored — the server safety is
  not off` a `⚠ … says 'off' and is ignored` (sekce, která se nepoužije),
  `· <id>: mail safety of the data source: <režim>` (platná a použitá)
  a na produkčním serveru `· <id>: mail held by the conversion mode (drop)`
  u zdroje dat v režimu převodu bez sekce. Pak per DS relay / odesílatelé
  a stav fronty; zdroj dat bez modulu `core.mailOutbound` frontu nemá
  a má řádek `- <id>: outbound mail module not active` (moduly, které určit
  nejde, zdroj dat ze sekce nevyřadí)

Žádné side-effecty. Exit code `0` (vše OK) nebo `1` (alespoň jeden issue).
Bez sudo (jen čte).

### `fix-permissions`

```bash
sudo shpd-server fix-permissions --dry-run        # preview, lze i bez sudo
sudo shpd-server fix-permissions                  # interaktivní confirm
sudo shpd-server fix-permissions --force          # bez confirm
```

Sjednotí ownership a modes dle [permission kontraktu](operations/permissions.md).
Volá `chown`/`chgrp`/`chmod`. Žádné mazání ani vytváření — cesty které
chybí jsou označené jako `fixable: false` a fix-permissions se jich nedotkne.

| Opce | Význam |
|------|--------|
| `--dry-run` | Vypíše plánované změny, nic neaplikuje. Lze spustit i bez sudo. |
| `--force` | Přeskočí interaktivní `[y/N]` konfirmaci |

Typické použití po migraci ze staršího layoutu (`sebik:www-data` group hack):

```bash
sudo bash scripts/install-packages.sh --mode=development
sudo shpd-server fix-permissions
shpd-server doctor    # ověř že vše zelené
```

### `ds-create --name <název> --language <cs|en> --country <cc> [--time-zone <zóna>] [--module <id>] [--ds-id <id>] [--no-cron] [--real-copy] [--trial | --conversion] [--purpose <text>]`

```bash
sudo shpd-server ds-create --name "Moje firma s.r.o." --language cs --country cz
sudo shpd-server ds-create --name "Moje firma s.r.o." --language cs --country cz --module=install.base
sudo shpd-server ds-create --name "Acme Inc." --language en --country us --time-zone America/Chicago   # země bez výchozí zóny
sudo shpd-server ds-create --name "Moje firma s.r.o." --language cs --country cz --ds-id ab12-cd34-ef56-gh78   # provisioning agent
sudo shpd-server ds-create --name "Import" --language cs --country cz --real-copy --no-cron --purpose="Ověřování importu"   # cíl importu: kopie reálných dat, cron vypnutý
sudo shpd-server ds-create --name "Převod" --language cs --country cz --conversion --real-copy --no-cron --purpose="Převod dat"   # cíl převodu dat: režim převodu
```

Vytvoří nový datový zdroj:

- vygeneruje unikátní ID (`xxxx-xxxx-xxxx-xxxx`)
- vytvoří `/opt/shipard/data-sources/<id>/` (config, att, cache)
- zapíše heslo runtime uživatele do `secrets/db.password` (ještě před
  založením databáze; `main.json` heslo nenese — #126 D1, D2,
  [operations/secrets.md](operations/secrets.md) §5); selhání = exit 1
- vytvoří MariaDB databázi a runtime DB uživatele
- vygeneruje `secrets/secrets.key` pro per-DS šifrování `encrypted_text` sloupců
- zapíše `config/main.json` (práva 0600) se zvoleným install modulem,
  jazykem (`defaultLanguage`), zemí (`country`) — vrstva A dle
  `docs/ds-setup.md` §5.1 —, **časovou zónou** (`timeZone`, #179 D2,
  [time-zone.md](time-zone.md)) a **třídou dat** (`dataClass`, `origin`,
  `dataClassChanged`, volitelně `purpose`; #126 D6–D7): na serveru v režimu
  `development` `free` (ukázková / testovací data), s `--real-copy` nebo
  v produkci `realCopy`. Přehled tříd dává `ds-list`, změna `shpd-ds ds-class`.

Po vytvoření je třeba spustit `shpd-ds ds-upgrade` z adresáře nového DS,
aby se založilo schéma a načetla výchozí konfigurace modulů.

| Opce | Význam |
|------|--------|
| `--name <název>` | **povinné** — lidsky čitelný název DS |
| `--language <cs\|en>` | **povinné** — výchozí jazyk DS, ISO 639-1. Zapíše se do `main.json` → `defaultLanguage`. |
| `--country <cc>` | **povinné** — země subjektu, ISO 3166-1 alpha-2 lower-case (např. `cz`, `sk`). Validuje se jen tvar (`^[a-z]{2}$`) — sémantika proti `world.base.countries` patří volajícím (formulář hostingu, dev dashboard), cfgItem v okamžiku `ds-create` ještě není zkompilovaný. |
| `--time-zone <zóna>` | volitelné — časová zóna zdroje dat, jméno IANA (`Europe/Prague`, `UTC`); zapíše se do `main.json` → `timeZone`. Bez volby výchozí zóna země z dat zemí `world.base`; u země bez výchozí zóny (`us`, `ca`, `au`, `br`, `ru`, …) je volba **povinná**. Neplatná nebo chybějící zóna = exit 1 ještě **před** založením databáze. Změna později: `shpd-ds ds-timezone`. |
| `--module <id>` | volitelné (default: `install.base`) — install modul k aktivaci. Musí odpovídat adresáři `modules/install/<suffix>/`, jehož `module.jsonc` má id `install.<suffix>`. Seznam dostupných modulů: `ls modules/install/`. |
| `--ds-id <id>` | volitelné — explicitní ID místo generovaného (formát `xxxx-xxxx-xxxx-xxxx`, a-z0-9). Používá agent `hosting-sync` (ID generuje hosting). Existující adresář = chyba. |
| `--no-cron` | volitelné — hned po zápisu `main.json` zapíše `config/state.json` s `"cron": false` (`changedBy: ds-create`), takže DS nikdy neběží se zapnutým cronem ([ds-state.md](ds-state.md) §8). Pro cíl importu (#115 D14). Selhání zápisu je chyba příkazu s radou `shpd-ds ds-state cron --off`; souhrn hlásí `Cron: off`. Bez volby se `state.json` nezakládá. |
| `--real-copy` | volitelné — třída dat `realCopy` (kopie skutečných dat; cíl importu ze starého Shipardu, obnova zálohy), původ `ds-create --real-copy`. Bez volby je nový DS ve vývoji `free`; v produkci je `realCopy` vždy. Kopie reálných dat nedostane na vývojovém serveru serverové AI připojení (`dev-ai-key`, [ai.md](ai.md) §5.1, #126 D9) — bez vlastního připojení zůstane bez AI a frontu pošty nespustí. Cron tím **nemění** (D7): bez `--no-cron` souhrn jen připomene `Cron: on (a real copy usually runs without periodic jobs …)`. |
| `--purpose <text>` | volitelné — účel zdroje dat (jeden řádek, nejvýš 200 znaků; `main.json` → `purpose`). Neplatný účel = exit 1 ještě **před** založením databáze. Ukazuje ho `ds-list` a vývojářský dashboard. |
| `--trial` | volitelné — založí **zkušební** zdroj dat (`"operatingMode": "trial"` v `main.json`, #56 D11, [ds-mode.md](ds-mode.md)): jde resetovat i na produkčním serveru (`ds-reset`, `dataset-seed`), jinak se chová jako ostrý. Tak zakládá zdroj dat agent hostingu. Souhrn hlásí `Mode: trial`. |
| `--conversion` | volitelné — založí zdroj dat v **režimu převodu** (`"operatingMode": "conversion"` v `main.json`, #185 D65): cílový zdroj dat převodu z jiného systému. `ds-upgrade` v něm zakládá jen schéma a systémové věci, referenční data založí převod; zdroj dat jde resetovat i na produkci a z aplikace. Kombinuje se s `--real-copy --no-cron`. Stav a změna režimu: [`shpd-ds ds-mode`](#ds-mode). |
| `--no-server-ai` | **zastaralé** (U3) — jedno vydání zůstává jako alias `--real-copy` s upozorněním ve výstupu, pak zmizí. |

Souhrn vypíše `Data class:`, `Purpose:` (je-li) a v režimu `development`
řádek `Server AI:` — `on (free data source)`, `off (realCopy)` nebo
`off (no server AI key — shpd-server dev-ai-key)`. Nový `main.json` žádný
příznak `ai.useServerConnection` nenese (zanikl, #126 D9).

Oba povinné přepínače se validují **před** jakoukoli mutací — chybějící
nebo nevalidní hodnota nenechá po sobě adresář ani databázi.

Vytvořený `config/main.json` bude obsahovat `"modules": ["<id>"]`. Install
modul je top-level bundle, který deklaruje své závislosti (`core.system`,
`core.attachments`, …), které `ds-upgrade` tranzitivně rozresolvuje.

### `ds-delete <id> [--dry-run] [--yes]`

```bash
shpd-server ds-delete ab12-cd34-ef56-gh78 --dry-run   # jen vypíše, co by smazal
shpd-server ds-delete ab12-cd34-ef56-gh78             # potvrzení opsáním ID
shpd-server ds-delete ab12-cd34-ef56-gh78 --yes       # neinteraktivně (úloha dashboardu, skript)
```

Tvrdé smazání **volného** zdroje dat na vývojovém nebo testovacím serveru
(#103 D68–D69, `tasks/ds-delete.md`) — bez koše a bez zálohy. Smaže
v tomto pořadí:

1. **granty ostatních účtů** na databázi (`mysql.db`, na vývojovém serveru
   typicky `claude_ro`) — `DROP DATABASE` je neodebere; název se hledá
   surový i s escapovanými podtržítky (`a\_b`, tak ho ukládá phpMyAdmin),
   odebírá se `REVOKE ALL PRIVILEGES` (+ `GRANT OPTION`). Selhání je jen
   varování `[WARN]` — osiřelý řádek opraví člověk;
2. **surové databáze** zdroje dat (`<db>__raw_<n>`, [raw-layer.md](raw-layer.md),
   #185 D18) i s granty na ně. Hledají se **podle vzoru názvu**
   (`information_schema`), ne podle evidence snímků — ta už nemusí
   existovat a doplněk, který je založil, nemusí být zapnutý;
3. **databázi** (`DROP DATABASE IF EXISTS`);
4. **DB uživatele** zdroje dat (`DROP USER IF EXISTS`) a dočasné účty
   nahrávání snímků (`<db uživatel>_r<n>`), které zůstaly po zabitém
   `raw-load`;
5. **adresář** zdroje dat rekurzivně (`config/`, `secrets/`, přílohy,
   `raw/`, …; symlink se odstraní jako soubor, nikdy se nenásleduje).

**Preflight** (nic se nemění, exit 1 se zprávou) odmítne:

- server v režimu `production` — i s `--yes`; mazání ostrého zdroje dat
  (záloha, portál hostingu) je samostatný postup ([roadmap.md](roadmap.md) M5);
- neplatné ID, chybějící adresář, adresář jako symlink, nečitelný nebo
  rozbitý `config/main.json`;
- třídu dat jinou než `free` — reálnou kopii (i zdroj bez třídy
  v `main.json`) smažeš jen po vědomém `cd <adresář> && shpd-ds ds-class
  set free`; žádný `--force` není;
- běžící úlohu vývojářského dashboardu na zdroji dat
  (`JobStore::activeJobFor`) — s odkazem na úlohu. Výjimka `--job=<id>`:
  úloha dashboardu, která příkaz sama spouští (předává ji `POST
  /_dev/api/data-sources/{id}/delete`; ručně se nepoužívá).

Před mazáním příkaz vypíše plán — databázi a uživatele s poznámkou „already
gone“, pokud už neexistují, surové databáze (`Raw databases`) a granty
ostatních účtů; na to potřebuje admin
spojení k databázi i v `--dry-run`. **Potvrzení** = opsání ID zdroje dat
v interaktivním terminálu (přesměrovaný stdin nebo `-n` → exit 1 s radou
`--yes`); jiný text = `Aborted`, exit 1, nic smazáno. `--yes` potvrzení
přeskočí, preflight ne.

**Opakovatelnost:** chybějící databáze nebo uživatel nejsou chyba, adresář
se maže až nakonec — po částečném selhání (`Failed to drop database …`)
zůstane adresář i `main.json` a příkaz jde pustit znovu. **Nemaže:** logy
(`/opt/shipard/log`), adresáře úloh dashboardu (`/opt/shipard/run/dev-jobs`),
mapování domén (`domains.json` → `domain-remove`) ani granty na úrovni
tabulek (`mysql.tables_priv`). Sudo není potřeba — stačí vlastník zdrojů
dat s čitelným `server.json` (vývojový server); pod rootem funguje stejně.
Z dashboardu: kebab menu řádku → **Smazat…** ([dev/dev-daily.md](dev/dev-daily.md) § 1).

### `ds-upgrade-all`

```bash
sudo shpd-server ds-upgrade-all
sudo shpd-server ds-upgrade-all --ds=abcd-efgh-ijkl-mnop
sudo shpd-server ds-upgrade-all --dry-run
sudo shpd-server ds-upgrade-all --stop-on-error
```

Pustí `shpd-ds ds-upgrade` na **všech** DS v `/opt/shipard/data-sources/`.
Každý DS běží v subprocesu, takže havárie jednoho neovlivní ostatní.
Závěrem vypíše souhrn `Summary: X upgraded, Y failed`. Návratový kód `0`
jen když projde 100 % DS.

| Opce | Význam |
|------|--------|
| `--ds=<id>` | Pustit jen na DS s daným ID (jinak SUCCESS + zpráva, pokud ID neexistuje) |
| `--stop-on-error` | Po první chybě zastavit (default: pokračovat dalšími DS) |
| `--dry-run` | Jen vypsat seznam DS, které by se upgradovaly |

Použití typicky po `git pull`, pokud se měnily definice tabulek nebo
cfgItems modulů — viz [Workflow scénáře](#workflow-scénáře).

**Verbosity propagace:** `-v` se předává do vnitřního volání
`shpd-ds ds-upgrade` na každém DS:

```bash
sudo shpd-server ds-upgrade-all -v
```

### `upgrade`

```bash
sudo shpd-server upgrade --dry-run       # náhled: příchozí commity + plán kroků
sudo shpd-server upgrade                 # reálný běh
sudo shpd-server upgrade --full          # vynutí composer + frontend build
sudo shpd-server upgrade --skip-ds-upgrade
```

Orchestruje nasazení nové verze: `git pull --ff-only` hlavního repozitáře
a pak repozitářů dalších kořenů modulů (`extraModulesPath`, #201 D7)
→ `composer install --no-dev --optimize-autoloader` (jen při změně `composer.json`/`composer.lock`)
→ frontend build (jen při změně pod `frontend/`) → `ds-upgrade-all` →
`cron-install` (vždy, jen pod rootem — idempotentní regenerace
`/etc/cron.d/shipard`; na stroji mimo produkci, kde cron soubor ještě
neexistuje, je to první instalace a vypne cron existujícím zdrojům dat,
#115 D10 / U1) → `completion-install` (vždy, jen pod rootem —
bash completion obou binárek) → reload služeb (jen při změně verzovaných
systémových confů: `docs/nginx/**` → `nginx -t && systemctl reload nginx`,
`docs/php/**` → `systemctl reload php<ver>-fpm`; jen pod rootem, jinak
vypíše ruční příkazy) → `dev-https` (jen v režimu `development` a pod
rootem — obnova certifikátu pro IP a site souboru https vstupů, #183 U3)
→ `doctor`.
Každý krok běží jako subproces — příkaz aktualizuje kód, ze kterého sám běží,
takže orchestrátor od pullu dál nenačítá žádné nové třídy; `ds-upgrade-all`
i `doctor` už běží z nové verze.

**Další kořeny modulů:** repozitář kořene je `git rev-parse --show-toplevel`,
kořeny ve stejném repozitáři = jeden pull, kořen uvnitř hlavního checkoutu
vlastní pull nemá. Kořen, který není git checkout, se jen vypíše (`[skip]`).
Checkout, který git odmítne („dubious ownership“), neexistující kořen
a neplatný `server.json` upgrade zastaví. Kroky composer, frontend a reload
se počítají jen ze změn hlavního repozitáře, `ds-upgrade-all` běží při změně
v kterémkoli.

Pre-flight běží nad **všemi** repozitáři dřív než první pull: vyžaduje čistý
worktree, branch (ne detached HEAD) s protějškem na `origin` a žádné rozešlé
lokální commity; po fetchi vypíše příchozí commity po repozitářích. Pullne
se jen repozitář, do kterého něco přichází. Bez příchozích commitů ve všech
repozitářích (a bez `--full`) skončí `Already up to date.` Selhání pullu
vypíše, který repozitář je nasazený a který ne, a poradí další příkaz — po
částečném nasazení `upgrade --full`, jinak by další běh přeskočil composer
a frontend. Selhání kroku běh zastaví (žádný automatický rollback);
selhání doctoru vrátí FAILURE, ale kód zůstává nasazený. Selhání reload
kroku (typicky `nginx -t` nad rozbitým site configem) taky — kód je
nasazený, rozbitý je jen config služby; příkaz vypíše ruční reload příkazy.
Selhání kroku `dev-https` běh **nepřeruší** (typicky jen chybí certifikát
pro jméno): `doctor` proběhne, souhrn se vypíše a upgrade skončí FAILURE
s radou `sudo shpd-server dev-https` (#183 U22).
Summary: `Upgraded <old> → <new> (<N> commits)`, pro každý další repozitář
řádek `Upgraded <cesta>: <old> → <new> (<N> commits)`.

Uživatelé: pod rootem běží kroky přes `sudo -u shipard -H`, doctor přímo.
Přímo pod shipard userem běží kroky bez sudo a doctor se přeskočí
(`sudo shpd-server doctor` ručně). Jiný uživatel na produkci → abort.

| Opce | Význam |
|------|--------|
| `--dry-run` | Fetch + výpis příchozích commitů a plánu kroků, nic nemění |
| `--full` | Vynutí composer i frontend krok bez ohledu na změněné soubory |
| `--skip-ds-upgrade` | Přeskočí krok `ds-upgrade-all` |

**Verbosity propagace:** `-v` se předává do vnitřního `ds-upgrade-all`.

### `cron --slot=<slot> [--ds=<id>]`

```bash
shpd-server cron --slot=minute                          # z /etc/cron.d/shipard, ručně jen při ladění
shpd-server cron --slot=daily --ds=ab12-cd34-ef56-gh78  # jeden tik pro jeden DS (ladění, dohnání)
```

Dispatcher periodických úloh — volá ho generovaný `/etc/cron.d/shipard`
(viz `cron-install`). Pro každý DS (adresář v
`/opt/shipard/data-sources` s `config/main.json`) spustí per-DS příkazy
slotu subprocesem `shpd-ds <cmd>` s cwd v adresáři DS — **filtrované
podle stavu DS** (`config/state.json`, [ds-state.md](ds-state.md)):

| Slot | Kadence | Příkazy | Běží ve stavech | Modul |
|------|---------|---------|-----------------|-------|
| `minute` | každou minutu | `mail-outbox-run` (fronta odchozí pošty — první ve slotu, i na zdroji dat hostingu), `mail-analysis-reap`, `mail-preprocess --sweep`, `mail-analyze --sweep`, `sales-registration-run` (fronta evidence tržeb — jen zdroj dat se zapnutým doplňkem) | `active` | `core.mailOutbound`, `core.mail`, `economy.salesRegistration` |
| `two-minutes` | à 2 min | server-level: `hosting-sync` | vždy (server-level) | — |
| `five-minutes` | à 5 min | `device-challenges-prune` (úklid výzev zařízení — i v `read_only`), `exchange-rates-download` (síť jen při chybějícím lístku: nejvýš 6 dotazů, pauza 1 h), `sales-registration-reconcile` (záchranná síť evidence tržeb — jen se zapnutým doplňkem), `alerts-run` (self-throttling přes `next_run_at`) | `active` | `core.devices`, `economy.exchangeRates`, `economy.salesRegistration`, `core.alerts` |
| `daily` | denně 03:17 | `mail-idempotency-prune` (`active`, `read_only`), `print-jobs-prune` (`active` — úklid tiskových úloh starších než 30 dní), `fiscal-years-ensure` (`active` — fiskální rok k dnešku i následující), `pos-sales-prune` (`active` — úklid opuštěných prodejů kasy), `vat-periods-ensure` (`active`), `periodic-invoicing-run` (`active`); server-level: `ds-state-check` | viz příkazy (server-level vždy) | `core.mail`, `core.prints`, `economy.codebooks`, `economy.pos`, `economy.vat`, `economy.periodicInvoicing`; server-level — |
| `weekly` | neděle 04:43 | `alerts-prune` | `active`, `read_only` | `core.alerts` |

**Odkud se úlohy berou** (#172 D6): per-DS úlohy deklarují moduly polem
`cronJobs` v `module.jsonc` — příkaz téhož modulu s volbami, slot, pořadí
(`order`, výchozí 500) a stavy zdroje dat (`states`, výchozí jen `active`);
tabulka výše je jejich souhrn. Dispatcher je skládá z definic **všech**
modulů ve stromu (`Core\Server\CronJobRegistry`; pořadí ve slotu `order`
vzestupně, pak id modulu, pak pořadí deklarace) a pro každý DS je filtruje.
Jádro žádnou per-DS úlohu nezná; platné sloty jsou `CronProvisioner::SLOTS`.
Novou úlohu přidá modul deklarací ([modules.md](modules.md) kap. 5), ne
úpravou dispatcheru. Nejdou-li definice modulů načíst, dispatcher končí
infra chybou (exit 1) — bez nich neví, co spouštět.

Stavy, ve kterých úloha běží, říká její `states`; úloha bez pole běží jen
v `active`. V `suspended` / maintenance / `pending_deletion` neběží per-DS
nic. Přeskočený DS se neloguje (minute slot by spamoval) — počet jde do
heartbeatu.

Po stavu se vyřadí **úlohy bez aktivního modulu** (sloupec Modul = modul,
který úlohu deklaruje, #115 D15): DS bez modulu nemá jeho tabulky ani
příkaz a úloha by jen selhala. Aktivní moduly DS = přímé moduly z `config/main.json`
rozvinuté o závislosti (`Core\Server\DataSourceModules`; definice modulů
se načítají jednou za běh, aktivní moduly se zjišťují až pro DS, kterému
po stavu zbyla aspoň jedna úloha). Vyřazená úloha se **nespouští ani nepočítá** —
není běh, selhání ani skip stavem, v heartbeatu čítač nemá. Nelze-li
moduly určit (nečitelný `main.json`, chyba resolveru), běží všechny úlohy
jako dřív a do logu jde `warn` — chyba se ukáže jako selhaná úloha, tiché
vynechání by ji schovalo. Server-level jobů se moduly netýkají. Pořadí
kontrol: přepínač → stav → zámek upgradu → moduly.

**Zámek upgradu** (#178 U2): zdroj dat, kterému právě běží `ds-upgrade`
nebo změna modulů (`ds-module`, stránka Doplňky), se v tiku přeskočí
celý — mezi zápisem `main.json` a koncem upgradu by jinak běžely úlohy
modulu, který ještě nemá tabulky. Dispatcher se jen ptá, zda zámek někdo
drží (`DataSourceUpgradeLock::isHeld()`), nic nebere; počítá se do
`upgradingDataSources`, do logu jde `info`. Platí i pro `--ds`
(`skipped (upgrade in progress)`, exit 0).

Před stavem se vyhodnocuje **přepínač periodických úloh** (`"cron": false`
v `state.json`, [ds-state.md](ds-state.md) §8, #115 D1): vypnutý = DS se
přeskočí celý včetně úklidových jobů a počítá se do
`cronDisabledDataSources` (ne do `skippedDataSources`). Server-level joby
se přepínačem neřídí. Přepínač čte jen dispatcher — příkaz spuštěný přímo
(`shpd-ds alerts-run`) běží vždy (D7).

**`--ds=<id>`** (D8) spustí joby slotu jen pro jmenovaný DS: přepínač
ignoruje, stav DS platí dál (`suspended` / maintenance → nic,
s vysvětlením). Nebere zámek slotu, **nezapisuje heartbeat** (ruční běh
nesmí v `doctor` zakrýt neběžící cron) a nespouští server-level joby.
Výstup: řádek per job (`ok` / `failed, exit N` / `timed out`, trvání),
u selhaného jobu konec jeho výstupu; úloha vyřazená kvůli modulu
`· <job>: skipped (module <id> not active)` (na exit kód nemá vliv).
Exit **FAILURE** při selhaném jobu, neznámém ID nebo špatném tvaru ID
(ověřuje se před složením cesty). Kontext logu
`cli: cron --slot=<slot> --ds=<id>`.

Kromě per-DS jobů má slot volitelně **server-level příkazy**
(`CronCommand::SERVER_SLOT_JOBS`) — spouští se subprocesem
`shpd-server <cmd>` **jednou za běh slotu**, ne per DS, a **neřídí se
stavem DS**. Uživatelé: `hosting-sync` (two-minutes; na serveru bez sekce
`hosting` v server.json rychlý exit 0) a `ds-state-check` (daily, D8).

Chování:

- **Lock per slot** (flock na `/opt/shipard/run/cron-<slot>.lock`) —
  překrývající se běh se tiše ukončí (exit 0, info do logu), minute slot
  se nehromadí.
- **Continue-on-error** — chyba jobu na jednom DS nezastaví ostatní;
  timeout jobu 10 min (SIGTERM, po 5 s SIGKILL).
- **Heartbeat** — po doběhnutí zapíše
  `/opt/shipard/run/cron-<slot>.heartbeat` (JSON: timestamp, verze, počty
  DS/jobů/selhání, `skippedDataSources` = DS přeskočené kvůli stavu,
  `cronDisabledDataSources` = DS s vypnutým přepínačem periodických úloh,
  `upgradingDataSources` = DS přeskočené, protože jim běží upgrade nebo
  změna modulů (#178),
  `corruptedStateFiles` = DS s nečitelným `state.json`, které jsou
  fail-closed zavřené) — čte ho `doctor`. Běh s `--ds` heartbeat nepíše.
- Loguje do centrálního `shipard.log`; stdout je minimální (cron redirect
  do `/opt/shipard/log/cron.log` je jen poslední záchrana).

Exit code: **SUCCESS i při selhaných jobech** (reportuje doctor a alert
checky, cron nesmí spamovat MAILTO); FAILURE jen infra chyba (neznámý
slot, definice modulů nejdou načíst, nečitelný seznam DS, nezapsatelný
heartbeat).

| Opce | Význam |
|------|--------|
| `--slot <slot>` | Povinné: `minute`, `two-minutes`, `five-minutes`, `daily`, `weekly` |
| `--ds <id>` | Volitelné: jen tento DS (celé ID `xxxx-xxxx-xxxx-xxxx`); přepínač cronu ignoruje, stav i moduly respektuje (vyřazené úlohy vypíše), bez zámku, heartbeatu a server-level jobů; exit podle výsledku spuštěných jobů |

### `cron-install [--dry-run | --check] [--keep-ds-cron]`

```bash
sudo shpd-server cron-install            # zapíše /etc/cron.d/shipard + /opt/shipard/run
shpd-server cron-install --dry-run       # náhled obsahu (+ koho by první instalace vypnula), lze bez sudo
shpd-server cron-install --check         # pro skripty: exit 0 = soubor odpovídá šabloně, 1 = chybí/liší se; bez výstupu
```

Idempotentní generátor `/etc/cron.d/shipard` (marker s verzí šablony,
přepis jen když se obsah liší, atomicky přes tmp + rename) a runtime
adresáře `/opt/shipard/run` (0750, owner shipard — locky a heartbeaty).
Volá ho `shpd-server upgrade` jako subproces a `scripts/dev-bootstrap.sh`;
ručně je potřeba při prvním nasazení nebo když ho doctor ohlásí jako
chybějící/zastaralý. Cron soubor neobsahuje žádné per-DS řádky —
`ds-create`/`ds-delete` regeneraci nevyžadují.

**První instalace mimo produkci** ([ds-state.md](ds-state.md) §8, #115 D10):
když `/etc/cron.d/shipard` před během neexistuje a server není v režimu
`production`, příkaz nejdřív **vypne periodické úlohy všem zdrojům dat na
stroji** (tatáž logika jako `ds-cron --off --all` — `DataSourceCronSwitch`),
vypíše je s názvem a poradí `sudo shpd-server ds-cron --on <id>…`, a teprve
potom zapíše cron soubor; opačně by první tik stihl proběhnout nad kopiemi
reálných dat. Selže-li vypnutí u kteréhokoli zdroje dat, cron soubor se
nezapíše a příkaz skončí `FAILURE` s výpisem, co opravit. Poškozený
`state.json` instalaci neblokuje (`·` řádek `skipped` — zdroj dat je
fail-closed zavřený a žádnou úlohu nedostane). Stroj bez zdrojů dat: jen
zápis souboru. Na produkci se na zdroje dat nesahá nikdy; přegenerování
existujícího souboru (nová šablona, jiné cesty) je nemění.

| Opce | Význam |
|------|--------|
| `--dry-run` | Vypíše cíl a rendrovaný obsah; u první instalace mimo produkci i seznam zdrojů dat (`cron on → off` / `cron off (unchanged)` / `state.json unusable — skipped`). Nic nezapíše. Lze bez sudo. |
| `--check` | Pro skripty (`dev-update.sh`): exit `0` = soubor existuje a odpovídá šabloně, `1` = chybí nebo se liší. Bez výstupu, bez sudo; má přednost před `--dry-run`. |
| `--keep-ds-cron` | První instalace mimo produkci nesáhne na zdroje dat (stroj jen s ukázkovými daty, skripty). |

### `dev-https [--check]`

```bash
sudo shpd-server dev-https               # certifikát pro IP, site shipard-https.conf, nginx -t + reload
shpd-server dev-https --check            # pro skripty: exit 1 = běh by něco změnil; bez výstupu, bez sudo
shpd-server dev-https --check -v         # totéž s důvody
```

https vstupy vývojového serveru (#183 D3, D4, D6). Jen režim `development`,
běží jako root, idempotentní. Řídí ho sekce `devAccess`
v `/etc/shipard/server.json` (výklad `Shipard\Core\Server\DevAccess`):

```json
"devAccess": {
    "httpsIp": true,
    "host": "shpd.example.com",
    "preferred": "https-host",
    "ip": "10.0.0.7",
    "ipv6": false
}
```

| Klíč | Význam |
|------|--------|
| `httpsIp` | `https://<IP>/<ID>/` se self-signed certifikátem. Chybějící sekce = `false`; `server-init --mode=development` ho v nové instalaci mimo WSL zapíše jako `true`. |
| `host` | Volitelné jméno pro `https://<jméno>/<ID>/`. Certifikát dodává vývojář. |
| `preferred` | `http-ip` \| `https-ip` \| `https-host` — který vstup nabízet jako výchozí; bez klíče nejvyšší zapnutý (`https-host` → `https-ip` → `http-ip`). |
| `ip` | Volitelný přepis adresy pro odkazy (server s víc rozhraními, NAT). Jinak první dosažitelná adresa rozhraní, IPv4 před IPv6. Adresa IPv6 jen s `ipv6: true` — jinak chybná hodnota a přepis se nepoužije. |
| `ipv6` | `true` = https i na IPv6 (#183 D8). Výchozí `false`: https bloky poslouchají jen na IPv4 (jako http) a adresy serveru pro certifikát i odkazy jsou jen IPv4. Jiná hodnota než `true` / `false` = chybná hodnota, platí `false`. **Vývojářský dashboard `/_dev/` nemá přihlášení** a globální IPv6 adresa bývá dosažitelná z internetu — zapínej jen v síti, která příchozí spojení blokuje. `server-init` klíč nezapisuje. |

`http://<IP>/<ID>/` funguje vždy. Chybná hodnota se nepoužije a hlásí ji
příkaz i `doctor`; v režimu `production` se sekce nepoužije vůbec.

Co běh dělá:

1. **Certifikát pro IP** (`/etc/shipard/tls/dev-ip/fullchain.pem`
   + `privkey.pem`): klíč EC P-256, SAN = dosažitelné adresy rozhraní
   serveru (bez loopbacku a link-local; IPv6 jen s `ipv6: true`) a přepis
   `ip`, `CA:FALSE`, `serverAuth`, CN `Shipard dev <hostname>`, platnost
   397 dní; vyrábí ho `openssl` CLI z vlastního konfiguračního souboru.
   **Obnoví se**, když zbývá méně než 30 dní, když některá adresa serveru
   v SAN **chybí** (adresa v certifikátu navíc obnovu nespouští — zaniklá
   dočasná IPv6 nebo IPv6 z doby před vypnutím `ipv6`, U20), nebo když
   chybí či nesedí klíč. Nový certifikát
   znamená v prohlížeči nové varování — jednou ho proklikni.
2. **Certifikát pro jméno** (`/etc/shipard/tls/dev-host/`, oba soubory smí
   být symlink — certbot apod.) příkaz nevyrábí, jen ověří: existuje, sedí
   ke klíči a SAN nese jméno (i zástupným znakem pro jeden štítek). Když
   ne, blok pro jméno **nevznikne**, příkaz vypíše, kam soubory dát,
   a skončí `FAILURE`; vstup přes IP tím dotčený není.
3. **Site soubor** `/etc/nginx/sites-available/shipard-https.conf` ze
   šablony `docs/nginx/development-https.conf` (`Core\Server\DevHttpsSite`):
   blok pro IP (`default_server` na 443) a blok pro jméno podle zapnutých
   vstupů, `listen [::]:443` jen s `ipv6: true` **a** IPv6 v jádře
   (`/proc/net/if_inet6`; `ipv6: true` bez něj = varování a bloky bez
   IPv6), socket poolu `shipard`
   stejně jako `install-packages.sh`; odkaz v `sites-enabled`. Bez
   zapnutého https vstupu odkaz i soubor **odstraní**.
4. `nginx -t` a reload — jen když se něco změnilo. Při chybě `nginx -t`
   vrátí předchozí stav site souboru a skončí `FAILURE`; http na IP běží dál.

Když už jiný web na serveru má `default_server` na portu 443, blok pro IP
nevznikne, příkaz to ohlásí a skončí **úspěšně** (U21); trvale to hlásí
`doctor`. Řešení: odebrat `default_server` u toho webu, nebo vypnout
`httpsIp`.

`--check` nic nemění a root nepotřebuje: exit `1`, když by běh něco udělal
(certifikát pro IP chybí, expiruje nebo nenese adresu serveru; site soubor
chybí, je zastaralý nebo přebývá), jinak `0`. Chybějící certifikát pro
jméno ani cizí `default_server` nepočítá — běh je nespraví. Mimo režim
`development` vždy `0`. Rozhodování je společné s `doctor`
(`Core\Server\DevHttpsPlanner`). Server, kde site soubor vznikl před #183 D8
a nese `listen [::]:443`, hlásí zastaralý site — `shpd-server upgrade` ho
přegeneruje, ručně `sudo shpd-server dev-https`.

Kdo ho volá: `scripts/dev-bootstrap.sh` po `server-init`, `shpd-server
upgrade` ve vývoji před `doctor`; `scripts/dev-update.sh` jen vypíše
připomínku, když `--check` selže. Po změně `devAccess` nebo po změně adresy
stroje (Multipass) ho spusť ručně.

### `completion-install`

```bash
sudo shpd-server completion-install      # zapíše /etc/bash_completion.d/{shpd-server,shpd-ds}
```

Idempotentní instalace bash completion pro `shpd-server` i `shpd-ds`.
Completion skripty generuje vestavěný Symfony Console příkaz
(`<binárka> completion bash`) — `completion-install` jen resolvne binárky
z PATH a výstup atomicky zapíše do `/etc/bash_completion.d/<name>`,
přepis jen když se obsah liší. Binárka mimo PATH, selhané generování nebo
chybějící `/etc/bash_completion.d` (bez balíčku bash-completion) → WARN
a přeskočení (exit 0); FAILURE jen při chybě zápisu. Volá ho
`shpd-server upgrade` jako subproces a `server-init` (best-effort).

Completion pro zsh/fish se neinstaluje — uživatel si skript vygeneruje
sám vestavěným příkazem a nainstaluje podle konvence svého shellu:

```bash
shpd-server completion zsh               # analogicky shpd-ds, fish
```

### `next-table-id`

```bash
shpd-server next-table-id
```

Vrátí další volné `tableId` napříč všemi moduly (čte `*.jsonc` definice
v `modules/*/*/tables/`). Pomocný příkaz při tvorbě nové tabulky —
hodnotu se vepíše do `tableId` v JSONC definici.

### `einvoice-render --format=isdoc --input=<canonical.json> --output=<soubor> --uuid-name=<text> [--issuing-system=<text>]`

Modul: `core.exchange` (`serverCommands`)

```bash
shpd-server einvoice-render --format=isdoc --input=doc.json --output=doc.isdoc \
    --uuid-name=corpus/cz/vat-payer/0102-domestic-goods
```

Strukturovaná e-faktura (ISDOC 6.0.1) z canonicalu `shpd.docs.document.v1`
v JSON souboru — papírová projekce dokladu + `rows[].computed`
(#119 D9, [einvoice.md](einvoice.md)). Vstupní bod buildu korpusu
testovacích dokladů (`tests/corpus/cz/build.py`); nepotřebuje zdroj dat
ani `server.json`, názvy zemí bere z `modules/world/base/config/countries.jsonc`.
UUID dokladu je UUIDv5 z `--uuid-name` (stejné jméno = stejný soubor),
`--issuing-system` výchozí `Shipard` (bez verze a commitu — stejný vstup
dává stejné bajty). Výstup se před zápisem ověří proti XSD 6.0.1 i 6.0.2
a uloží atomicky (dočasný soubor vedle cíle + `rename`).

Exit 0 zapsáno; 1 vstup — neznámý `--format`, nečitelný JSON, chybějící
nebo nepodporovaná hodnota (cesty v canonicalu na stderr, nic se nezapíše);
2 výstup neprošel schématem (chyba generátoru, nic se nezapíše).

### `domain-add`, `domain-list`, `domain-remove`

```bash
sudo shpd-server domain-add --host firma1.shipard.cz --ds abcd-efgh-ijkl-mnop
shpd-server domain-list
sudo shpd-server domain-remove --host firma1.shipard.cz
```

Mapování hostname → DS ID. Načítá se při HTTP requestu pro výběr DS.
Zápis `domains.json` je atomický (tmp + rename). `domain-add` je
idempotentní: stejný host → stejný DS = no-op (exit 0), stejný host →
jiný DS = chyba.

| Příkaz | Opce |
|--------|------|
| `domain-add` | `--host <hostname>` (povinné), `--ds <ds-id>` (povinné) |
| `domain-list` | bez opcí |
| `domain-remove` | `--host <hostname>` (povinné) |

### `hosting-sync`

```bash
shpd-server hosting-sync              # jeden běh: reconcile + fronta + confirm + stats + identity
shpd-server hosting-sync --dry-run    # fronta bez akcí (queue?peek=1) a plán vazeb portálu
shpd-server hosting-sync --stats      # vynutí stats krok i bez stats_wanted
shpd-server hosting-sync --users      # pošle snímky identit všech zdrojů dat
```

Pull agent hostingu (D3, `docs/hosting.md` §5.2). Vyžaduje sekci
`hosting` v `/etc/shipard/server.json` (§5.1: `url`, `serverId`,
`apiKey` = `shpd_hk_…` z `hosting-server-key`); bez ní informativně
skončí s exit 0 — hosting je plně opt-in. Periodicky ho spouští
`shpd-server cron --slot=two-minutes`.

Jeden běh:

1. **Reconcile** — POST inventura lokálních DS (id, name, modules)
   + verze shpd; hosting aktualizuje `last_seen`/`last_version`
   a rozdíly loguje.
2. **Fronta** — GET požadavky (`lifecycle` request/creating) → pro každý:
   `ds-create --ds-id --language --country` (existující adresář = skip,
   chybějící jazyk/země v payloadu = chyba požadavku) → `ds-upgrade` →
   `domain-add` → merge `auth.providers` do `main.json` (provider
   `shipard-id`, `autoLinkEmail: false`, atomicky, 0600, vlastník podle
   adresáře `config/` — ruční běh pod `sudo` zachová vlastníka zdroje
   dat; když vlastníka nejde nastavit, požadavek skončí `failed`
   a `main.json` se nezmění) → `user-create`
   vlastníka (`--admin --if-not-exists` + předpropojená identita) →
   POST confirm `ok`/`failed` (chyba jednoho požadavku nezastaví další).
   Požadavek se sekcí `conversion` (#191 D37, `docs/hosting.md` §5.2,
   §5.3d): `ds-create` s `--conversion --no-cron` místo `--trial`, vždy
   `ds-mode conversion --yes`, po `ds-upgrade` `ds-module enable <modul>`
   pro moduly sekce a `raw-source set <kód> --transport=… --setting=…`.
   Fronta se čte s `?capabilities=conversion`; modul nepovolený politikou
   modulů serveru = požadavek `failed`.
3. **Stats push** (D7) — jen když reconcile response vrátí
   `stats_wanted: true` (nejstarší snapshot serveru starší ~10 min)
   nebo běh dostal `--stats`: `shpd-ds hosting-stats --json` per
   lokální DS → jedním POST `…/stats` (selhání jednoho DS = skip
   + log, prázdný sběr se neposílá).
4. **Identity** (#44 D12–D14) — jen proti hostingu, který v reconcile
   vrací klíč `users_wanted`. Nejdřív odpojení, o která uživatelé
   požádali na portálu (`leave` v reconcile → `shpd-ds
   user-identity-unlink --issuer --subject --via=portal --yes --json`
   v adresáři zdroje dat; zdroj dat tak odpojí jen účet hostingu, jiný
   odmítne — `notHostingAccount`), potom snímky `shpd-ds hosting-identities
   --json` ze zdrojů dat se značkou změny
   (`tmp/hosting-identities.changed`) — ze všech při `users_wanted:
   true` nebo s `--users` — a POST `…/ds-users` po 50 zdrojích dat
   i s výsledky odpojení. Hosting podle snímků přepíše vazby portálu;
   s vypnutým přepínačem `hosting.dsUsers.mirror` vrátí jen plán. Selhaný
   sběr = zdroj dat se neposílá; značka se maže až po úspěšném odeslání.

HTTPS povinné (`http` jen pro localhost dev); `--dry-run` frontu
nepřeklápí, payload neobsahuje client_secret, stats krok neběží,
odpojení se neprovádějí a snímky všech zdrojů dat jdou s `dryRun` —
hosting nic nezapíše a agent vypíše plán vazeb (`add` / `role` /
`remove` po zdrojích dat). Pusť ho před zapnutím přepínače
`hosting.dsUsers.mirror` na hostingu (`docs/hosting.md` §6.3).

| Opce | Význam |
|------|--------|
| `--dry-run` | Vypíše frontu požadavků a plán vazeb portálu bez jakýchkoli akcí. |
| `--stats` | Vynutí stats krok i bez `stats_wanted` z reconcile. |
| `--users` | Pošle snímky identit všech zdrojů dat i bez `users_wanted` a značky změny. |

### `ds-state-check`

```bash
shpd-server ds-state-check        # z cron daily slotu, ručně jen při ladění
```

D8 z [ds-state.md](ds-state.md): projde `config/state.json` všech DS a pro
každý v maintenance déle než **7 dní** (`DataSourceStateScanner::
MAINTENANCE_WARN_DAYS`) zapíše `warn` do `shipard.log` (`data source in
maintenance longer than threshold — forgotten?`) a řádek `⚠` na stdout;
poškozený `state.json` (DS fail-closed zavřený) vypíše jako `✗`. Server-level
job `daily` slotu — alert checky běží uvnitř DS a v maintenance jsou
vypnuté, zapomenutou maintenance musí hlásit server. Exit vždy `0`
(nález není chyba jobu; interaktivně totéž ukáže `doctor`).

### `ds-cron [--on|--off] [--all | <id>…]`

```bash
shpd-server ds-cron                                   # přehled: ID | Name | Cron | State
shpd-server ds-cron --off --all                       # vypnout periodické úlohy všem DS na stroji
shpd-server ds-cron --off ab12-cd34-ef56-gh78 …       # vypnout vyjmenovaným
shpd-server ds-cron --on ab12-cd34-ef56-gh78 …        # zapnout vyjmenovaným
```

Přepínač periodických úloh přes všechny DS na stroji, bez přechodu do
adresáře DS ([ds-state.md](ds-state.md) §8, #115 D14). Per-DS varianta
téhož je `shpd-ds ds-state cron`.

**Přehled** (bez voleb): tabulka řazená podle ID — `Name` z `main.json`
(nečitelný → `?`, příkaz kvůli tomu neselže), `Cron` `on` / `off`
(poškozený `state.json` → `?`), `State` = efektivní stav, maintenance
s důvodem, poškozený soubor jako `corrupted`. Pod tabulkou počet DS
a počet s vypnutým cronem. Seznam bere `DataSourceStateScanner` (jen
adresáře s `config/main.json`).

**Přepnutí:** právě jedna z `--on` / `--off` a `--all`, nebo aspoň jedno ID
(ne obojí) — jinak chyba s nápovědou a nic se nezapíše. Bez
potvrzovacího dotazu (volá se ze skriptů). Vlastní přepnutí dělá
`DataSourceCronSwitch`, kterou používá i první instalace cronu
v `cron-install` (D10). `changedBy: cli`. Po přepnutí vypíše přehled.
Pod rootem zapsaný `state.json` patří vlastníkovi zdroje dat (podle
`config/main.json`), ne rootu — viz `ds-state`.

| Výsledek per DS | Význam |
|---|---|
| `✓ <id>: cron on/off` | zapsáno |
| `· <id>: unchanged` | už v cílovém stavu, soubor se nepřepisuje |
| `✗ <id>: …` | neznámé ID, špatný tvar ID, poškozený `state.json` (nepřepisuje se — oprava přes `ds-state set`), selhání zápisu; příkaz pokračuje dalšími |

Exit code: SUCCESS; FAILURE při chybě aspoň jednoho DS nebo neplatné
kombinaci voleb.

> Na vývojářském stroji s kopiemi reálných dat spouštěj `--all` vědomě —
> zapisuje do všech DS.

### `module-policy [list] [--json]` / `allow` / `revoke`

```bash
shpd-server module-policy                                           # co je povolené a co nesedí
shpd-server module-policy list --json
sudo shpd-server module-policy allow custacme.reporting ab12-cd34-ef56-gh78 …
sudo shpd-server module-policy allow custacme.reporting '*'         # všem zdrojům dat serveru
sudo shpd-server module-policy revoke custacme.reporting ab12-cd34-ef56-gh78 …
sudo shpd-server module-policy revoke custacme.reporting '*'        # zrušit všechna povolení modulu
```

Politika modulů serveru (#201, [modules.md](modules.md) 10.10): který zdroj
dat smí zapnout modul z dalšího kořene nebo omezený doplněk (`restricted`).
Jediný zápis sekce `modulePolicy` v `/etc/shipard/server.json`. Hvězdičku
piš v uvozovkách, jinak ji shell rozvine.

**`list`** (i bez akce) vypíše povolení po modulech, problémy neplatné
sekce, povolení pro modul, který v žádném kořeni není, a zdroje dat s modulem
zapnutým bez povolení — stejné nálezy jako `doctor`. Nepotřebuje roota.
`--json`: `{allow, problems[], unknownModules[], enabledWithoutPermission[]
{dataSource, module}, modulesError}`. Exit 1 při neplatné sekci nebo když
moduly nejdou načíst; varování exit nemění.

**`allow`** odmítne modul, který v žádném kořeni není, a modul, který
politice nepodléhá. Zdroj dat, který na serveru není, jen ohlásí — povolení
jde uložit předem. Modul povolený všem zůstává povolený všem.

**`revoke`** funguje i pro modul, který v kořenech už není. Odebrání
posledního zdroje dat odebere modul ze sekce. Z povolení `*` jeden zdroj dat
vyjmout nejde. **Modul nevypne** — příkaz vypíše zdroje dat, kde zůstal
zapnutý; vypíná se `shpd-ds ds-module disable`.

Zápis (`ServerConfigFile`) mění jen sekci `modulePolicy`, ostatní klíče,
vlastníka a práva souboru zachová (soubor přeformátuje) a nahradí ho
atomicky; při chybě zůstává původní. Nad neplatnou sekcí `allow` ani
`revoke` nic nezapíše — nejdřív ji oprav.

### `ds-list [--json]`

```bash
shpd-server ds-list              # tabulka: ID | Name | Class | Purpose | Origin | Country | Time zone | Modules | Cron | State [| Server AI] | Mode
shpd-server ds-list --json       # stabilní kontrakt pro skripty a Clauda
```

Přehled zdrojů dat na stroji (#126 D10) — **jediný zdroj přehledu i pro
Clauda** (ruční tabulka v `CLAUDE.local.md` odpadla, [ai-workflow.md](ai-workflow.md)
§7). Čte jen `config/main.json` a `config/state.json` přes sdílený čtenář
`DataSourceInventory` (allowlist polí — bez hesla k databázi, `auth`
a `mail`, nezávisle na tasku B z #126), funguje i pro zdroj v údržbě a sudo
nepotřebuje — stačí uživatel, který `main.json` přečte (vlastník zdrojů
dat). Tabulka se do databáze nepřipojuje; `--json` udělá jeden dotaz přes
admin spojení kvůli `rawDatabases` (níže). Řazení podle ID (jako `ds-cron`).

**Tabulka:** `Class` = `free` | `realCopy` | `realCopy*` (třída v `main.json`
chybí — platí realCopy) | `realCopy!` (neplatná hodnota — platí realCopy);
legenda pod tabulkou. `Purpose` zkrácený na 40 znaků (plná hodnota
v `--json`). `Time zone` = zóna zdroje dat a odkud je (#179 D8,
[time-zone.md](time-zone.md)): `Europe/Prague (config)` z `timeZone`
v `main.json`, `Europe/Prague (country)` výchozí zóna země, `invalid` =
zónu nejde určit (API odpovídá 503, oprava `shpd-ds ds-timezone set`). `Cron` `on` / `off` (poškozený `state.json` → `?`), `State`
efektivní stav nebo `corrupted`. Sloupec `Server AI` jen na serveru v režimu
`development`: `on` = zdroj je `free` a server má klíč (`dev-ai-key`).
Poslední sloupec `Mode` je **režim zdroje dat** (`operatingMode`
v `main.json`, #56 D11, [ds-mode.md](ds-mode.md)): `live`, `trial` (jde
resetovat i na produkci), `conversion` (cíl převodu — `ds-upgrade` v něm
nezakládá referenční data, nic neposílá ven a jde resetovat i z aplikace)
a `live!` = neplatná hodnota, platí ostrý režim; legenda pod tabulkou.
Nečitelný `main.json` (0600 pod jiným uživatelem, rozbitý JSON) dá v jeho
sloupcích `?` a pod tabulkou radu spustit příkaz jako vlastník nebo se
sudo. Souhrn: `N data source(s): X free, Y realCopy (Z without explicit class)`.

**`--json`:**

```json
{
  "server": { "mode": "development", "serverAi": true },
  "dataSources": [
    {
      "id": "…", "name": "…", "created": "…",
      "dataClass": "free", "dataClassExplicit": true, "dataClassInvalid": false,
      "purpose": "…", "origin": "dataset-seed cz-vat-payer", "dataClassChanged": "2026-10-16T12:00:00Z",
      "dataset": { "name": "cz-vat-payer", "hash": "427e83…", "seededAt": "2026-10-16T12:00:00Z" },
      "country": "cz", "timeZone": "Europe/Prague", "timeZoneSource": "country",
      "defaultLanguage": "cs", "modules": ["install.base"], "databaseName": "…",
      "state": "active", "cron": true, "conversion": false,
      "operatingMode": "live", "operatingModeInvalid": false,
      "serverAi": true, "readable": true,
      "rawDatabases": 0
    }
  ]
}
```

`timeZone` + `timeZoneSource` (`config` | `country`) = časová zóna zdroje
dat a její původ; obojí `null`, když zónu určit nejde (neplatné jméno,
země bez výchozí zóny) nebo je `main.json` nečitelný.

`rawDatabases` = počet surových databází zdroje dat (`<db>__raw_<n>`,
[raw-layer.md](raw-layer.md), #185 D18), spočítaný **podle vzoru názvu**
jedním dotazem do `information_schema` pro celý server. `null` = server se
nejde zeptat (bez čitelného `server.json`, databáze neběží) nebo je
`main.json` zdroje nečitelný; příkaz i tak končí 0.

`dataset` = která sada ve zdroji dat je (#103 F6b D59): zapisuje
`dataset-seed` po úspěšném seedu (`hash` = hash obsahu sady jako v souboru
výsledků `ai-eval`), `null` u zdrojů dat seedovaných před F6b, po
`--no-reset` nebo bez sady. Jen v `--json`, tabulka ho nevypisuje.

Exit 0 i s nečitelnými řádky a bez zdrojů dat (prázdný seznam, tabulka
`(no data sources)`).

### `dev-ai-key --set-key | --status`

```bash
sudo shpd-server dev-ai-key --set-key          # klíč skrytým vstupem (nebo ze STDIN bez TTY)
sudo shpd-server dev-ai-key --status           # existence, mtime, práva — nikdy obsah
echo "$KEY" | sudo shpd-server dev-ai-key --set-key
```

Serverový AI klíč pro vývojové zdroje dat (#103 D10, D40; [ai.md](ai.md)
§5.1): `/etc/shipard/secrets/dev-ai-<platforma>.key` (0600, vlastník
shipard-user; adresář `secrets/` 0700 — hlídá `doctor`, opraví
`fix-permissions`). Platformu a volitelnou adresu určuje sekce `devAi`
v `server.json` (`{"platform": "anthropic", "baseUrl": null}`; chybí =
`anthropic` s výchozí adresou platformy). Klíč nikdy nejde argv (shell
history); přepsání = rotace. Příkaz **odmítne server mimo režim
`development`** — serverové připojení tam neexistuje.

Použije ho jen zdroj dat s třídou dat `free` (`dataClass` v `config/main.json`,
#126 D9 — `ds-create` ve vývoji, `dataset-seed` po resetu, `shpd-ds ds-class
set free`; kopie reálných dat `realCopy` i zdroj bez třídy ho nedostanou
nikdy, opt-out neexistuje) a jen když nemá vlastní aktivní připojení
s klíčem. Kdo ho používá, ukáže `ds-list` (sloupec *Server AI*). Ověření:
`cd /opt/shipard/data-sources/<id> && shpd-ds ai-test --function
mail.extraction` ukáže připojení `server`. Dřívější příznak
`ai.useServerConnection` zanikl — `ds-upgrade` ve vývoji na zdroj s tímto
příznakem a bez třídy upozorní (`[WARN]`), klíč odebere první zápis třídy. Exit 0; FAILURE mimo
`development`, při špatné kombinaci voleb, prázdném klíči, chybě zápisu
a u `--status` při jiných právech než 0600.

### `dev-update-check [--json]`

```bash
shpd-server dev-update-check          # fetch stable z GitHubu: pozadu / napřed, commity, pojistky aktualizace
shpd-server dev-update-check --json   # totéž jako JSON (stav, pojistky, HEAD) — čte ho dashboard
```

Kontrola zastaralosti vývojového checkoutu (#129 D16–D18,
`tasks/dev-dashboard-update.md`): `git fetch --quiet --no-tags` větve
`stable` z pevné adresy `https://github.com/shipard/shipard.git` —
anonymně, `GIT_TERMINAL_PROMPT=0`, timeout 30 s; nikdy `fetch origin` ani
`pull` (SSH s heslem, cizí fork). Cíl fetche je `refs/remotes/origin/stable`,
když `origin` ukazuje na `shipard/shipard`, jinak `refs/shipard/upstream/stable`.
Spočítá `behind` / `ahead`, nejstarší chybějící commit, posledních 10 commitů
a odkaz na porovnání a zapíše to atomicky do
`/opt/shipard/run/dev-update/state.json` (cache pro štítek v pruhu
dashboardu; běží pod `flock` na `check.lock` — druhá kontrola naráz skončí
hned s exit 0). Pojistky aktualizace se počítají při každém volání znovu,
ne z cache: `notStable`, `dirty` (jen sledované soubory), `notFastForward`
(lokální commity navíc), `jobRunning`, `missingTool` (`git`, `composer`,
`npm` v pevném PATH úlohy), `notChecked`. Dashboard příkaz spouští jako
odpojený proces, když je cache starší než hodinu, chybí, nebo se od ní
změnil HEAD; po selhané kontrole (bez sítě) nejdřív za 10 minut
(„Zkontrolovat teď“ kdykoli). Jen režim `development`. Exit 0 i když je checkout
pozadu; 1 jen při selhání kontroly (`ok: false`, `errorCode` `timeout` /
`fetchFailed` / `notARepository` / `gitFailed`) a mimo development.

### `dev-update [--yes] [--job=<id>]`

```bash
shpd-server dev-update          # kontrola → dotaz → fast-forward → dev-update.sh → ds-upgrade-all → cron check
shpd-server dev-update --yes    # bez dotazu (úloha dashboardu, skript)
```

Aktualizace vývojového checkoutu v pěti krocích s hlavičkami `==> [n/5]`
(#129 D20–D22): 1. `dev-update-check` + pojistky — kterákoli nesplněná =
exit 1 s radou, nic se nemění (aktuální checkout = „nothing to do“, exit 0);
2. `git -c core.hooksPath=/dev/null merge --ff-only <cílová reference>` —
hook `post-merge` z `.githooks` by jinak pustil `dev-update.sh` podruhé;
3. `bash scripts/dev-update.sh` (už nová verze skriptu, bez připomínky
cronu); 4. `shpd-server ds-upgrade-all`; 5. `shpd-server cron-install
--check` — exit 1 je jen upozornění s příkazem `sudo shpd-server
cron-install`, ne selhání. Na konci nový `dev-update-check`, aby štítek
v dashboardu zmizel. Podprocesy dostávají pevný `PATH`
`/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin` (PHP-FPM
ho nepředává) a git bez dotazů na heslo. **Kód se mění pod běžícím
procesem:** po kroku 2 příkaz nenačte žádnou novou třídu — vše resolvuje
předem a kroky 3–5 běží jako samostatné procesy (vzor `upgrade`). Bez
`--yes` se v terminálu zeptá; neinteraktivně bez `--yes` odmítne. Jen
režim `development`. Exit 1 při nesplněné pojistce nebo selhání kroků 2–4
(po selhání kroku 3 nebo 4 je checkout už na nové verzi — dokonči ručně).

| Opce | Význam |
|------|--------|
| `--yes`, `-y` | Bez potvrzení (úloha dashboardu, skripty). |
| `--job=<id>` | Id úlohy dashboardu, která příkaz spouští — vlastní běžící úloha se v pojistce `jobRunning` nepočítá (stejně jako `ds-delete --job`). |

Z dashboardu: štítek **N commitů pozadu** v pruhu → **Aktualizovat**
([dev/dev-daily.md](dev/dev-daily.md) § 1); úloha `update` nemá zdroj dat
a nejde zrušit.

---

### `test-round [--only=<vrstvy>] [--dataset=<n|adresář>]… [--scenario=<id>]… [--eval=<varianta> --repeat=<n> --max-cost=<USD>] [--base-url=<origin>] [--detach | --follow=<id>] [--json]`

```bash
shpd-server test-round                       # celé kolo: kód → veřejné sady → videa; sleduje ho v terminálu
shpd-server test-round --only code           # jen vrstva kódu (PHPUnit, generátor, frontend, CSS, video-runner, spec)
shpd-server test-round --only datasets --dataset cz-non-payer --json
shpd-server test-round --detach              # vypíše id úlohy a skončí; shpd-server test-round --follow <id> připojí znovu
shpd-server test-round --only datasets --dataset cz-non-payer --eval baseline --repeat 1 --max-cost 1
```

Testovací kolo jedním příkazem (#103 F8a D130–D135, `docs/test-corpus.md`
§ 21): tři vrstvy — **kód** (celý PHPUnit s `memory_limit=1G`, `python3 -m
unittest` v `tools/invoice-generator`, `npm test` a `npm run check:i18n` ve
`frontend`, kontroly CSS, `npm test` ve `tools/video-runner`, `npm run
test:unit` v `tests/e2e`), **sady** (pro každou veřejnou sadu
z `tests/datasets` přeseedování, `dataset-verify` a `dataset-e2e`; za nimi
`dataset-e2e` demo sad s vlastním průchodem sekce modulu — dnes Prodejna
s průchodem kasy, bez `dataset-verify` a bez evaluace, #224 U25) a
**videa** (`video-run --verb check` každého scénáře). Kolo **vždy běží
jako úloha dashboardu** typu `round`: příkaz udělá preflight (jen režim
`development`; adresář `/opt/shipard/run/dev-jobs` vlastněný uživatelem
příkazu — spouštěj pod uživatelem poolu php-fpm, jinak kolo dashboard
neuvidí ani nezruší; `--base-url` jen lokální host, D97; známé sady
a scénáře), založí úlohu a bez `--detach` ji sleduje: řádky přechodů
kroků, na konci tabulka vrstva / sada / scénář / krok / stav / doba /
dílčí úloha / důvod (`--json` celý `result.json`), `-v` navíc streamuje
`output.log`. První Ctrl+C kolo zruší (i běžící dílčí úlohu) a sleduje
dál, druhé odpojí terminál — kolo běží dál. Kroky na zdrojích dat jsou
dílčí úlohy dashboardu (`reseed` / `create` / `verify` / `e2e` / `video` /
`eval`) nad **vlastními** zdroji dat kola (účel `testovací kolo — <sada>`,
chybějící kolo založí `ds-create --no-cron` + seedem; videa `videa —
<sada>`); cizí zdroj dat se nikdy nepřeseeduje, obsazený = krok `skipped`.
Kolo pokračuje po selhání; souhrn nese commit, větev a příznak
necommitnutých změn. Výchozí kolo nic neutrácí: evaluace jen s `--eval`
a povinným `--max-cost` (strop za celé kolo) — nejdřív odhad per sada
(`ai-eval --estimate`), nad stropem kolo nezačne; odhad potřebuje
existující zdroj dat kola.

| Opce | Význam |
|------|--------|
| `--only=<vrstvy>` | `code`, `datasets`, `videos` čárkami; výchozí všechny. |
| `--dataset=<název \| adresář>` | Jen tato sada: název veřejné sady z `tests/datasets`, název demo sady s vlastním průchodem (`prodejna`), nebo adresář s `manifest.jsonc` — kopie sady mimo repo; opakovatelné; neznámá = exit 2. Filtruje jen vrstvu sad. |
| `--scenario=<id>` | Jen tento scénář z `demo/scenarios`; opakovatelné; neznámé id = exit 2. |
| `--eval=<varianta>` | Spustit i evaluaci (varianta z `tests/eval/variants`); vyžaduje `--max-cost`. |
| `--repeat=<n>` | Opakování evaluace per sada (1–5, výchozí 1). |
| `--max-cost=<USD>` | Strop útraty za evaluace celého kola; dílčí `eval` dostane zbytek po předchozích. |
| `--base-url=<origin>` | Lokální adresa aplikace pro proklikání a videa (výchozí `http://127.0.0.1`). |
| `--detach` | Jen spustit a vypsat id úlohy. |
| `--follow=<id>` | Připojit se k běžícímu (nebo hotovému) kolu místo nového. |
| `--json` | Na konci `result.json` místo tabulky. |

Exit `0` jen když všechny kroky `ok`, `1` cokoli selhalo nebo se
přeskočilo, `2` kolo nezačalo (preflight, limit ceny, běží kolo nebo
`update`), `130` zrušeno / odpojeno. Z dashboardu: Testování → **Spustit
testovací kolo** ([dev/dev-daily.md](dev/dev-daily.md) § 1).

---

### `dev-job-run` (interní, skrytý)

```bash
shpd-server dev-job-run /opt/shipard/run/dev-jobs/<id>     # spouští jen vývojářský dashboard
```

Obal úlohy na pozadí vývojářského dashboardu (#103 F6b D58,
`docs/test-corpus.md` § 18 → Úlohy na pozadí, `docs/dev/dev-daily.md` § 1):
`JobLauncher` ho spustí přes `setsid -f` jako session leadera, obal drží
`flock` na `wrapper.lock`, provede kroky z `job.json` (`proc_open` s argv,
stdout kroku do `result.json` nebo `output.log`) a stav zapisuje do
`state.json`. SIGTERM = zrušení (běžící krok dostane SIGTERM, po
`cancelGraceSeconds` SIGKILL), exit 0 hotovo / 1 selhání / 130 zrušeno.
V nápovědě se neukazuje; ručně se nespouští.

### `test-round-run` (interní, skrytý)

```bash
shpd-server test-round-run /opt/shipard/run/dev-jobs/<id>  # jediný krok úlohy `round`; spouští obal dev-job-run
```

Orchestrátor testovacího kola (#103 F8a, `docs/test-corpus.md` § 21):
čte výběr z `job.json` úlohy `round`, kroky kódu pouští jako podprocesy,
kroky na zdrojích dat jako dílčí úlohy s `parent`, souhrn píše průběžně do
`result.json` úlohy, log na stderr (`output.log`). SIGTERM = zrušení
(běžící krok kódu SIGTERM, běžící dílčí úloha `cancel`, zbytek `skipped`).
Exit 0 / 1 / 130. Ručně se nespouští — bez obalu by nebyl `state.json`;
k tomu je `test-round`.

## `shpd-ds` — kompletní reference

> **Pozor:** `shpd-ds` se musí spouštět z **adresáře datového zdroje**, který
> obsahuje `config/main.json`. Většina příkazů jinak skončí chybou.
> Typicky `cd /opt/shipard/data-sources/<id>` a poté `sudo shpd-ds <command>`.

`shpd-ds` běží v **časové zóně zdroje dat** (`timeZone` v `main.json`, jinak
výchozí zóna země — [time-zone.md](time-zone.md)): `date()` v příkazech je
místní čas zdroje dat. Zdroj dat s neplatnou zónou odmítne každý příkaz
kromě [`ds-timezone`](#ds-timezone), `version` a `help` — chyba poradí
opravu. `shpd-server` běží v UTC.

### Základ

#### `version`

```bash
shpd-ds version
```

Verze nástroje.

#### `help`

```bash
shpd-ds help
```

Vypíše seznam příkazů: ručně psané příkazy jádra a pod nimi část
`Modules:` s příkazy modulů aktivních ve zdroji dat — po modulech, řádek
`<jméno>  <popis>` (viz Příkazy jádra a příkazy modulů v úvodu).

#### `ds-upgrade`

```bash
sudo shpd-ds ds-upgrade
```

Synchronizuje DS s aktuálním stavem modulů. Sedm kroků (všechny idempotentní —
opakované spuštění bez efektu, pokud se nic nezměnilo).

Celý běh drží **zámek zdroje dat** (#178 D5, U2) — soubor
`/opt/shipard/run/ds-upgrade-<id>.lock`, sdílený s `ds-module` a stránkou
Doplňky. Drží-li ho jiný upgrade nebo změna modulů, příkaz vypíše `Waiting
for another upgrade or module change of this data source to finish...`
a čeká **nejvýš 10 minut**; potom končí exit 1 (`Another upgrade or module
change … is still running`, nic se neupgraduje). Exit 1 je i soubor zámku,
který nejde otevřít — bez zámku se neběží (`shpd-server fix-permissions`).
Úspěšný běh na konci uzavře nedokončené změny modulů (`[INFO] Closed N
unfinished module change(s)`, #178 U3).

0. **Secrets migration** — tajemství z `config/main.json`
   (`database_password`, `mail.relay.password`,
   `auth.providers[].clientSecret`) do `secrets/` (`db.password`,
   `mail-relay.password`, `oidc-<id>.client-secret`), teprve potom
   odebrání klíčů z `main.json` (#126 D4,
   [operations/secrets.md](operations/secrets.md) §5). Jen soubory, před
   připojením k databázi; `[INFO] Moved N secret(s) from config/main.json
   to secrets/: …` i bez `-v` (jen tajemství, která z `main.json` skutečně
   zmizela), `[WARN]` u souboru s jinou hodnotou (přepíše se hodnotou
   z `main.json`), providera s neplatným `id` (tajemství zůstává) nebo
   hodnoty změněné jiným zapisovatelem mezi čtením a zápisem (`… changed in
   config/main.json during migration — left there, run ds-upgrade again`;
   z `main.json` se odebírá podle `id` providera a hodnoty, ne podle
   indexu — B2 U3), `[ERROR]` + exit 1 u nečitelného `main.json`
   (nic se nemění). Bez tajemství v `main.json` no-op; zůstává natrvalo
   (obnova starší zálohy)
1. **Modules resolve** — spočítá závislosti modulů, ověří absenci cyklů
2. **Table definitions + extensions** — sloučí tabulky modulu s extension sloupci
3. **Config compile** — vygeneruje `compiled.<jazyk>.json` z JSONC zdrojů
   pro jazyky rozhraní (`cs`, `en`) a jazyky dokumentů
   (`world.base.documentLanguages`, dnes navíc `sk`, `de`) — tisk čte
   konfiguraci v jazyce dokladu ([prints.md](prints.md) §3)
4. **Schema sync** — `CREATE TABLE` / `ADD COLUMN` / bezpečný `MODIFY`
   (nikdy nesmaže — viz [docs/table-definitions.md](table-definitions.md))
5. **Provisioning** — výchozí číselníky a referenční data. Součástí je i
   **sync AI profilu** ze šablony v repu
   (`modules/core/mail/profiles/czech_general.jsonc`): pokud má
   šablona novější `prompt_version` než DB, aktualizuje obsahová pole
   profilu (`[UPDATE] profile ...`). Jen upgrade — nikdy downgrade (DB
   novější → `[WARN]`, na vědomý downgrade je `ai-profile-reload --force`);
   admin pole (`name`, `is_default`, `is_active`, `backend`) se nedotýká
6. **Secrets health** — varuje, pokud `secrets/secrets.key` chybí nebo má špatná práva

Spustit po každém `git pull`, pokud se měnily definice tabulek nebo
cfgItems modulů.

**Verbosity:** výchozí výstup obsahuje jen akce a varování (`[CREATE]`,
`[ALTER]`, `[INFO]`, `[WARN]`, `[ERROR]`). Pro kompletní výpis včetně
průběhu kompilace konfigurace, kontroly schématu po tabulkách a
provisioner detailů použij `-v`:

```bash
shpd-ds ds-upgrade -v
```

**Vypnutí provisioningu (`skipProvisioning`):** volitelný boolean v
`config/main.json`. Když je `true`, `ds-upgrade` synchronizuje schéma, ale
přeskočí generování referenčních dat (units, druhy položek, fiskální roky,
VAT období, číselné řady, mail router). Bezpodmínečně (i pod
`skipProvisioning`) běží jen enginové kontrakty: clearing 261200/261300
se skupinou Nespárované platby, tranzit 261100, podrozvahové účty
756100/799100 s opravou povahy 75–79 (`OffBalanceAccountsProvisioner`,
#79 D2), AI připojení, řádky AI funkcí a profil pošty, pravidla předzpracování pošty, vázané řady
a doplnění kódů číselných řad dokladů a registrací DPH (#166 D17 — řádek
`[FILL] … — filled: N` jen když se něco doplnilo). Stejně tak převod
nastavení účtové osnovy z doby před rozdělením na druh a doplňování
(#185 D90, řádek `[CONVERT] account chart settings: …` jen při změně) —
je to nastavení, ne výchozí data, běží i v režimu převodu.
Určeno pro import dat
z jiného systému, kde tyto údaje dodává sám import. Po dokončení importu
nastav `skipProvisioning` zpět na `false` a spusť `ds-upgrade` znovu —
provisionery jsou idempotentní, doplní jen chybějící data. Při zapnutém
flagu `ds-upgrade` při každém běhu hlásí `[SKIP] Provisioning disabled via
config`.

`skipProvisioning` je režim **importu 1:1** ze starého Shipardu. Cílový
zdroj dat **převodu** (doplněk importu, [import-converter.md](import-converter.md))
používá režim převodu níže.

**Režim převodu (`operatingMode: conversion`, #185 D65, #56 D11):** režim
zdroje dat v `config/main.json` (`ds-create --conversion`,
[`ds-mode conversion`](#ds-mode); [ds-mode.md](ds-mode.md)).
Cílový zdroj dat převodu nemá dostat výchozí data Shipardu — referenční
data, **včetně systémových účtů a saldokont**, v něm zakládají oblasti
převodu. `ds-upgrade` proto v režimu převodu dělá jen schéma a systémové
věci:

- **běží:** schéma, údržba existujících dat, AI funkce, AI pošta, pravidla
  předzpracování pošty, druhy míst, provisionery modulů (`provisioners`),
  doplnění kódů řad a registrací DPH, uzavření osiřelých alertů a výpis
  `[TODO]` nerozhodnutých parametrů,
- **neběží:** jednotky, druhy položek, rozvrh, účetní skupiny majetku,
  saldokonta, fiskální roky, období DPH, číselné řady, řada Majetek, mail
  router — **ani výjimky importu 1:1**: clearing 261200/261300 se skupinou
  Nespárované platby, tranzitní účty, podrozvahové účty s opravou povahy
  75–79, vázané řady pokladen a skladů a saldokonta ve variantě legacy.

Výpis místo `[SKIP]` nese řádek `[CONVERSION] Data source is in conversion
mode` s výčtem toho, co nevzniklo. Jsou-li v `main.json` oba příznaky,
platí režim převodu a `ds-upgrade` vypíše `[WARN] … skipProvisioning has no
effect`. Které chování platí, říká na jednom místě
`DataSourceConfig::provisioningMode()` (`standard` / `legacyImport` /
`conversion`). Výchozí data, která chybí, doplní `ds-upgrade` po skončení
režimu — pouští ho [`ds-mode live`](#ds-mode) sám.

**Krok 0 — starý klíč převodu (#56 D11, U3):** zdroj dat převodu založený
před zavedením `operatingMode` nese `"conversion": true`. `ds-upgrade` ho
hned po migraci tajemství přepíše na `"operatingMode": "conversion"`
(řádek `[INFO] config/main.json: "conversion": true rewritten to
"operatingMode": "conversion"`), odebere přitom i starý `enableReset`
a zapíše `operatingModeChanged`. Druhý běh soubor nepřepíše. Soubor, který
už `operatingMode` má — i neplatný —, krok nemění.

**Saldokonta pod `skipProvisioning` vznikají ve variantě legacy** (#69
D18): seed skupin se založí bez sign-pravidel dobropisů a s částkami
„Všechny“ — chování starého Shipardu, dobropis zůstává záporně ve své
skupině. Import nastavení saldokont ze starého systému se zrušil
(`accbal.md` §12). Skupina nese `provisioning_variant = legacy`; pozdější
`ds-upgrade` s flagem `false` do ní sign-pravidla nedoplní, přepnutí na
výchozí chování je ruční úkon účetní na přelomu roku (`accbal.md` §3.2).

**Provisioning AI pošty běží vždy**, i pod `skipProvisioning` — default
backend, default profil i version sync profilu nejsou migrovaná data, ale
systémový kontrakt modulů `core.mail`/`core.ai` (stejně jako clearing
infrastruktura). Tentýž krok jednorázově deaktivuje systémového uživatele
`_ai_analyzer` zrušeného externího analyzeru a zneplatní jeho API klíče
(`[DEACTIVATE]`, jen při změně; účet se nemaže kvůli `created_by` starých
běhů — #85 D21). Na DS bez modulu `core.mail` se tiše přeskočí (verbose
`[SKIP]`).

#### `ds-reset`

```bash
cd /opt/shipard/data-sources/<id>
sudo shpd-ds ds-reset --dry-run     # co by se smazalo
sudo shpd-ds ds-reset               # interaktivní potvrzení [y/N]
sudo shpd-ds ds-reset -y            # bez potvrzení (skriptování)
sudo shpd-ds ds-reset --keep=core_mail_mailboxes -y
```

Uvede DS do čistého stavu pro **opakovaný test kompletního importu**.
Smaže všechny „datové" tabulky (číselníky, osoby, položky, doklady, došlá
pošta, …) a delegací na `ds-upgrade` znovu vytvoří schéma i referenční data.

Které tabulky reset přežijí, se řeší **deklarativně** polem `keepOnReset`
v `module.jsonc` každého modulu (viz [docs/modules.md](modules.md)). Ve
výchozím stavu zůstávají:

- `core.system` — uživatelé, relace, nastavení, API klíče (vč. importního),
  rate limity (login funguje i po resetu),
- `core.ai` — `core_ai_backends` kvůli zašifrovanému AI klíči
  (`ai-backend-set-key`),
- `core.mail` — `core_mail_ai_profiles`: AI profil je konfigurace (vč.
  admin úprav a lokálně laděného promptu), ne migrovaná data. Spolu se
  zachovanými backendy a klíči tak po resetu AI analýza funguje bez
  jakékoliv ruční akce.

Vše ostatní se dropuje, **včetně osiřelých tabulek** po odebraných modulech
(`dropSet` = existující tabulky − `keepSet`). Pokud se dropuje
`core_attachments_files`, vyčistí se i obsah `att/` a `cache/thumbnails/`
(prázdné adresáře `ds-upgrade` následně znovu zajistí).

**Nastavení s id dropnutých řádků** (`clearSettingsOnReset` v `module.jsonc`,
#131 D42): `core_system_settings` reset přežije, ale klíč, jehož hodnota je
id řádku dropované tabulky, by po `ds-upgrade` ukazoval na cizí řádek —
provisionery vyplněný klíč nepřepisují (řada „Majetek“ by nevznikla
a `economy.assets.accountingSeries` by mířilo na první řadu založenou
později). Reset proto takové klíče smaže hned po DROP a před delegací na
`ds-upgrade`, který je nastaví znovu; v reportu a v `--dry-run` je vypíše
jako `[clear] <klíč> (id in <tabulka>)`. Klíč, jehož tabulku drží `--keep`,
zůstává. Dnes: `economy.assets.accountingSeries` (economy.assets)
a `economy.vat.filingAccountingSeries` (economy.vat), obě
`docs_core_number_series`. Viz [docs/modules.md](modules.md) →
`clearSettingsOnReset`.

**Produkční pojistka — režim zdroje dat (#56 D11, [ds-mode.md](ds-mode.md)):**
v `production` módu příkaz tvrdě odmítne (`FAILURE`) bez jakéhokoliv dropu
i DB spojení — je to záměrně destruktivní vývojový/testovací nástroj.
Projde jen zdroj dat ve dvou režimech:

- **zkušební** (`operatingMode: trial`, [`ds-mode trial`](#ds-mode)) — data
  na zkoušku,
- **v převodu** (`operatingMode: conversion`, #185 D72) — cíl převodu se
  staví ze zdroje, takže ho jde začít znovu; tentýž reset spouští z aplikace
  akce **Přestavět z rozhodnutí** ([`import-rebuild`](#import-rebuild-kód---jobid---yes---no-convert));
  **Začít od začátku** ([`import-start-over`](#import-start-over-kód---jobid---yes))
  před resetem zahodí i rozhodnutí převodu.

Ostrý zdroj dat a zdroj dat s neplatnou hodnotou `operatingMode` reset
odmítne. Při uplatnění příkaz vypíše hlasitý warning s důvodem (`Reset
allowed by the trial mode — resetting a PRODUCTION data source` /
`… by the conversion mode …`); konfirmační dotaz zůstává (obchází ho jen
`--yes`). Žádný `--force` neexistuje záměrně. V development módu se režim
nečte.

**Příznak `enableReset` zanikl (U7):** `"enableReset": true` v `main.json`
se už nečte a reset nepovolí — odmítnutý příkaz to řekne a odkáže na
`shpd-ds ds-mode trial`. Na zkušební režim se příznak sám nepřevádí.

**Zámek zdroje dat (U8):** `ds-reset` drží `DataSourceUpgradeLock` od
kontroly režimu po konec `ds-upgrade` a `main.json` čte až pod ním — zdroj
dat, který mezitím přešel do ostrého provozu, se nesmaže. Cron ho po tu
dobu přeskakuje, změna modulů čeká; běží-li jiný upgrade nebo změna modulů,
příkaz čeká nejvýš 10 minut a pak skončí chybou, nic nesmaže. Zámek drží
i během dotazu `[y/N]`. `--dry-run` zámek nebere.

**Zapomenutí sady (U9):** po smazání tabulek příkaz odebere z `main.json`
pole `dataset`, a když `origin` začíná `dataset-seed `, přepíše ho na
`ds-reset` (řádek `Removed the dataset mark from config/main.json.`).
Zdroj dat po resetu netvrdí, že drží sadu, kterou už nemá
(`ds-list`, vývojářský dashboard). `dataset-seed` si obojí po svém resetu
zapíše znovu. Třída dat ani účel se nemění.

Plán (co zůstane, co se smaže, která nastavení a jestli přílohy)
a provedení resetu drží služba `Core\DataSource\DataSourceReset` — sdílí ji
`ds-reset` a úlohy Přestavět z rozhodnutí a Začít od začátku.

**Třída dat v dotazu (#126 D11):** za řádkem `Data source: <název> (<id>)`
příkaz vypíše `Data class: free`, nebo `Data class: realCopy — <účel |
no purpose set>` — i s `--yes` a `--dry-run`. U kopie reálných dat
potvrzovací dotaz třídu zopakuje: `This data source is a REAL COPY
(purpose: …). Drop N table(s) and recreate? [y/N]`. Chování `--yes` se
nemění; reset třídu **nemění** (cíl importu zůstane `realCopy` i po
`ds-reset -y` a novém importu) — `free` nastavuje jen `dataset-seed`
po resetu a `shpd-ds ds-class`.

| Opce | Význam |
|------|--------|
| `--keep <tabulka>` | ad-hoc další tabulka k zachování (opakovatelné); aditivní k deklarativní `keepOnReset` |
| `--dry-run` | vypsat `[keep]`/`[drop]` a počty, nic neměnit |
| `--yes`, `-y` | přeskočit potvrzovací dotaz |

#### `ds-setting`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds ds-setting list                                        # všechny uložené klíče
shpd-ds ds-setting get economy.accountChart                    # hodnota, exit 1 když klíč není
sudo shpd-ds ds-setting set economy.accountChart default       # nastavení
sudo shpd-ds ds-setting set economy.accountChartSeed true      # doplňovat výchozí osnovu
sudo shpd-ds ds-setting set economy.accountChart --unset       # smazání klíče
```

CLI přístup ke klíčům `core_system_settings` (scope ds, přes
`SettingsStore` — viz [docs/app-settings.md](app-settings.md)). Do
příchodu průvodce nastavením (ds-setup Fáze 4) je to **jediná cesta**
k parametrům vrstvy C ([docs/ds-setup.md](ds-setup.md) §5.2):

| Klíč | Hodnoty | Význam |
|------|---------|--------|
| `economy.accountChart` | `default` \| `npo` | druh účtové osnovy (podnikatelé / neziskové organizace) — účetní pravidla, nabídka účetních položek a která výchozí osnova se doplňuje; `none` je od #185 D90 odmítnuté s odkazem na parametr níže |
| `economy.accountChartSeed` | `true` \| `false` | doplňovat výchozí osnovu zvoleného druhu; `false` = vlastní rozvrh (druh dál řídí pravidla) |
| `economy.fiscalYearStartMonth` | 1–12 | první měsíc fiskálního roku (1 = leden) |
| `economy.vatAgenda` | `true` \| `false` | vede agendu DPH — předvolba (výchozí režim DPH nových dokladů, viditelnost agendy DPH v Nastavení), **ne** zdroj pravdy o plátcovství; tou jsou Registrace DPH |

**Absence klíče = nerozhodnuto** (D2): `ds-upgrade` bez rozhodnutí osnovu
ani fiskální roky neseeduje a na konci vypíše `[TODO]` blok s hotovými
příkazy k nastavení. Výchozí osnova se doplňuje jen s rozhodnutým druhem
**a** `economy.accountChartSeed = true`. Hodnoty z doby před rozdělením
(`none`, druh bez doplňování) převede `ds-upgrade` sám a vypíše řádek
`[CONVERT] account chart settings: …` ([ds-setup.md](ds-setup.md) §5.2). `set($key, --unset)` klíč maže — vrací parametr do
nerozhodnutého stavu (existující naseedované řádky se **nemažou**,
provisionery neuklízí).

`set` drží **whitelist**: parametry vrstvy C + klíče deklarované
v `settingsPages` aktivních modulů (scope `ds`). Neznámý klíč → chyba
s výpisem povolených; hodnoty parametrů vrstvy C se validují při zápisu.
Klíče se strukturovanými hodnotami spravovanými aplikací (typy `image`,
`avatar`, `theme`, `shell` — branding, vzhled, rozložení) přes CLI
nastavit nejdou; mezinadpis stránky (`section`) klíč není vůbec. Klíč
pole typu `checkbox` bere jen `true` / `false`
a uloží boolean (jiná hodnota = chyba); hodnoty ostatních polí stránek
nastavení se ukládají jako řetězec bez kontroly.

#### `ds-state`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds ds-state                                              # show: stav, maintenance, efektivní stav
sudo shpd-ds ds-state set read_only                           # lifecycle stav
sudo shpd-ds ds-state set pending_deletion --delete-after=2026-10-01   # + interaktivní potvrzení
sudo shpd-ds ds-state maintenance --on --reason=import        # dočasně zavřít (reason default manual)
sudo shpd-ds ds-state maintenance --off                       # znovu otevřít
sudo shpd-ds ds-state cron --off                              # vypnout periodické úlohy (kopie reálných dat)
sudo shpd-ds ds-state cron --on                               # zapnout zpět
```

Ovládání `config/state.json` — stavový model viz [ds-state.md](ds-state.md).
Dvě osy: lifecycle stav (`active` | `read_only` | `suspended` |
`pending_deletion`) a maintenance overlay (`import` | `restore` |
`migration` | `manual`). Aktivní maintenance má přednost — DS se chová
jako `suspended`; `--off` vrátí přesně uložený lifecycle stav. Třetí,
nezávislá osa je **přepínač periodických úloh** `cron`
([ds-state.md](ds-state.md) §8) — `set` ani `maintenance` ho nemění. Po
každém zápisu příkaz vypíše **efektivní stav**.

| Akce | Chování |
|------|---------|
| `show` (default) | lidsky čitelný výpis vč. řádku `Cron: on` / `off (periodic jobs are not running)`; poškozený `state.json` → exit 1 + nápověda k opravě (DS je fail-closed `suspended`) |
| `set <state>` | zapíše lifecycle stav (`changedBy: cli`). `pending_deletion` vyžaduje `--delete-after=<ISO 8601>` v budoucnosti a potvrzení (`--yes` / `-y` pro skripty); přechod jinam `deleteAfter` zahodí. Přepíše i poškozený soubor |
| `maintenance --on [--reason=<r>]` | zapne overlay; `since` se drží od prvního zapnutí i při změně reasonu |
| `maintenance --off` | vypne overlay; bez aktivního maintenance no-op (exit 0) |
| `cron --on` / `cron --off` | přepínač periodických úloh (#115 D14): zapíše `"cron": false` / klíč odstraní (`changedBy: cli`); DS už v cílovém stavu → „nothing to do", exit 0, soubor se nepřepisuje; bez volby nebo s oběma → chyba; poškozený soubor odmítá (oprava přes `set`). Hromadně přes `shpd-server ds-cron` |

Exit code: SUCCESS; FAILURE při nevalidním stavu/reasonu/datu, odmítnutém
potvrzení, selhání zápisu, nebo `show` nad poškozeným souborem.

Zápis pod `sudo` zachová vlastníka zdroje dat: `state.json` dostane
vlastníka a skupinu podle `config/main.json`, ne `root:root`
([ds-state.md](ds-state.md) §3). Když to nejde (běh pod jiným uživatelem
než root a než vlastník), příkaz skončí chybou s radou `chown` a původní
soubor zůstane. Soubor vzniklý starší verzí pod rootem hlásí `shpd-server
doctor` a opraví `sudo shpd-server fix-permissions`.

HTTP: `suspended` / maintenance / `pending_deletion` → 503 `DS_UNAVAILABLE`
+ `Retry-After: 300` (i pro `/_mail/incoming` — mail-router frontuje);
`read_only` → čtení běží, mutace 403 `DS_READ_ONLY`, příjem pošty
503, chat vypnutý ([ds-state.md](ds-state.md) §6). Na hostovaných DS bude
stav řídit hosting (`hosting-sync`, fáze 3); lokální CLI je pro nehostované
DS a nouzové zásahy.

#### `ds-class`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds ds-class                                   # show (výchozí akce)
sudo shpd-ds ds-class set realCopy [--purpose="…"] # kdykoli — bezpečný směr
sudo shpd-ds ds-class set free [--purpose="…"]     # jen interaktivně, s potvrzením [y/N]
sudo shpd-ds ds-class set free --purpose=""        # na volném zdroji jen odebere účel
```

Třída dat zdroje dat v `config/main.json` (#126 D6–D9,
[`tasks/ds-data-class.md`](../tasks/ds-data-class.md)): `free` = ukázková,
seedovaná nebo testovací data (Claude s nimi smí pracovat bez schválení, na
vývojovém serveru dostane zdroj serverové AI připojení), `realCopy` = kopie
skutečných dat (import ze starého Shipardu, obnova zálohy). Třída **není
stav** zdroje dat ([ds-state.md](ds-state.md)) — chybějící nebo neplatná
hodnota zdroj nezavírá, platí jako `realCopy` (U6). Vedle třídy nese
`main.json` `purpose` (účel, jeden řádek, nejvýš 200 znaků), `origin` (kdo
třídu nastavil: `ds-create`, `ds-create --real-copy`, `dataset-seed <sada>`,
`ds-class`) a `dataClassChanged` (ISO 8601 v UTC); nezávisle na třídě
i `dataset` (`{name, hash, seededAt}` — která sada ve zdroji dat je, píše
jen `dataset-seed`, #103 F6b D59). Přehled přes všechny zdroje:
`shpd-server ds-list`.

- **`show`** — třída (u výchozí `not set in main.json — counts as realCopy`,
  u neplatné `invalid value "…" — counts as realCopy`), účel, původ, čas
  změny; v režimu `development` efektivní `Server AI:` (`on (free data
  source)` / `off (realCopy)` / `off (no server AI key — shpd-server
  dev-ai-key)`); `[WARN]`, má-li soubor ještě zaniklý `ai.useServerConnection`.
- **`set realCopy`** — bez potvrzení, kdykoli (i na zdroji bez třídy —
  udělá ji explicitní).
- **`set free`** na zdroji, který `free` není: vyžaduje **interaktivní
  terminál** — s `-n`, s přesměrovaným stdin (`echo y | …`), přes MCP most
  nebo z Claude Code skončí chybou `Marking a data source as free requires
  an interactive terminal — run the command yourself.` (exit 1, soubor beze
  změny; příkaz kontroluje i to, že stdin je terminál — Symfony sám vstup
  bez `-n` za neinteraktivní nepovažuje). Je to pojistka proti omylu, ne
  proti úmyslu: volné zdroje označuje vlastník stroje sám.
  Dotaz uvádí název zdroje, třídu a účel (`[y/N]`, výchozí ne); zamítnutí
  = `Aborted.`, exit 0. Volba `--yes` záměrně **neexistuje**.
- **Stejná třída** — třída, původ ani čas se nemění, zapíše se jen
  `--purpose` (je-li uvedené; prázdný řetězec účel odebere), výstup
  `unchanged`. `set free --purpose=…` na volném zdroji tedy nic nepotvrzuje.
- Zápis přes `MainConfigFile::patch` (atomicky, 0600, vlastník podle
  `config/` i pod rootem); první zápis třídy odebere zaniklý
  `ai.useServerConnection` (U8). Funguje v obou režimech serveru.

Exit 1: není adresář zdroje dat nebo nečitelný `main.json`, neznámá akce
nebo třída, neplatný účel, přechod na `free` bez terminálu, chyba zápisu.

#### `ds-timezone`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds ds-timezone                              # show (výchozí akce)
sudo shpd-ds ds-timezone set Europe/Prague       # zapíše zónu; změna se ptá
sudo shpd-ds ds-timezone set Europe/Prague --yes # bez dotazu (skriptování)
```

Časová zóna zdroje dat — `timeZone` v `config/main.json` (#179 D2,
[time-zone.md](time-zone.md)). V databázi je místní čas této zóny a příkaz
**uložené časy nepřevádí**: po změně zóny se tytéž hodnoty čtou v nové zóně.

- **`show`** — zóna, původ (`config/main.json` / výchozí zóna země) a místní
  čas zdroje dat s posunem. U nepoužitelné zóny důvod a rada k opravě,
  exit 1.
- **`set <zóna>`** — jméno IANA (`Europe/Prague`, `UTC`); neznámé jméno
  končí chybou a nic nezapíše. Zápis zóny, která už platí jako výchozí zóna
  země, se **neptá** (nic se neposune — jen přestane záviset na datech
  zemí). **Změna zóny se ptá**; bez terminálu (`-n`, přesměrovaný stdin)
  končí chybou, pokud nedostane `--yes`. Stejná zóna jako v `main.json` je
  `unchanged` a soubor se nepřepíše.

Příkaz funguje i ve zdroji dat s neplatnou zónou — je to jediná cesta, jak
ho opravit bez ruční úpravy `main.json` (ostatní příkazy `shpd-ds` takový
zdroj dat odmítnou, API odpovídá 503). Zónu všech zdrojů dat ukazuje
`shpd-server ds-list`, neplatnou hlásí `shpd-server doctor`.

#### `ds-mode`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds ds-mode                        # show (výchozí akce)
sudo shpd-ds ds-mode trial             # zkušební režim; z ostrého na produkci s potvrzením [y/N]
sudo shpd-ds ds-mode conversion        # režim převodu; z ostrého na produkci s potvrzením [y/N]
sudo shpd-ds ds-mode conversion --yes  # bez dotazu (skriptování, agent hostingu)
shpd-ds ds-mode live --dry-run         # co by přechod do ostrého provozu udělal; nic nezmění
sudo shpd-ds ds-mode live              # zdroj dat v převodu → ostrý provoz, s potvrzením [y/N]
sudo shpd-ds ds-mode live --keep-data  # zkušební zdroj dat, data zůstanou
sudo shpd-ds ds-mode live --empty      # zkušební zdroj dat začne prázdný (na produkci opsat ID)
```

Režim zdroje dat — `operatingMode` v `config/main.json` (#56 D11,
[ds-mode.md](ds-mode.md)): **zkušební** (`trial`), **převod**
(`conversion`), nebo **ostrý** (klíč chybí). Zkušební zdroj dat jde
resetovat i na produkčním serveru; v převodu navíc `ds-upgrade` zakládá jen
schéma a systémové věci ([`ds-upgrade`](#ds-upgrade)), zdroj dat nic
neposílá ven a jde resetovat i z aplikace akcemi **Přestavět z rozhodnutí**
a **Začít od začátku**.

- **`show`** — režim (`Operating mode`), od kdy platí (`Since`, jinak
  `unknown`), co dělá `ds-upgrade` (`standard provisioning` /
  `provisioning off (skipProvisioning — 1:1 import)` / `schema and system
  things only`), jestli na tomto serveru projde `ds-reset` a proč, jestli
  jde zdroj dat resetovat z aplikace a jestli z něj jde pošta ven (výsledná
  pojistka pošty a odkud je). Varuje před starým klíčem `conversion: true`
  (přepíše ho `ds-upgrade`), před příznakem `enableReset` (už se nečte)
  a před `skipProvisioning` vedle převodu. **Neplatná hodnota
  `operatingMode`** = výpis s ostrým režimem, chyba a exit 1.
- **`trial` / `conversion`** — zapíše režim přes `MainConfigFile::patch()`
  a nic dalšího nespouští; existující data nemění. Přechody:

  | Z režimu | `trial` | `conversion` |
  |----------|---------|--------------|
  | ostrý | ano, na produkci s potvrzením | ano, na produkci s potvrzením |
  | zkušební | `unchanged` | ano, bez dotazu |
  | převod | **chyba** — cíl převodu nemá výchozí data | `unchanged` |

  **Z ostrého režimu se na produkčním serveru zeptá** — od té chvíle jdou
  data smazat. Bez terminálu (`-n`, přesměrovaný stdin) končí chybou, pokud
  nedostane `--yes`. Zápis běží pod zámkem zdroje dat: pod zámkem se
  `main.json` načte znovu a když se režim mezitím změnil, příkaz skončí
  chybou a nic nezapíše. Zápis odebere starý klíč `conversion` i příznak
  `enableReset` a zapíše `operatingModeChanged`.
- **`live [--keep-data | --empty] [--dry-run] [--yes]`** — přechod do
  ostrého provozu (#56 D13, [ds-mode.md](ds-mode.md) § 5). Není to
  přepnutí klíče: příkaz vypíše plán, zeptá se a pak pod zámkem zdroje dat
  zapne údržbu, nechá moduly uzavřít fronty starého režimu, případně data
  smaže, zapíše `main.json`, pustí `ds-upgrade` a nakonec zapne periodické
  úlohy a údržbu vypne.

  | Odkud | Data |
  |-------|------|
  | převod | vždy zůstanou; `--empty` je chyba |
  | zkušební bez ukázkových dat | v terminálu se příkaz zeptá, jinak je `--keep-data` nebo `--empty` povinné |
  | zkušební s ukázkovými daty | jen `--empty`; `--keep-data` i chybějící volba je chyba |
  | ostrý | `unchanged`, nebo dokončení přerušeného přechodu |

  - **Plán** říká odkud kam, co bude s daty (u `--empty` počet tabulek,
    řádků a klíčů nastavení firmy), co udělá `ds-upgrade`, že se zapnou
    periodické úlohy, jaká pojistka pošty bude platit **po** přechodu,
    a nálezy modulů `[BLOCK]` / `[WARN]` / `[INFO]` (fronta pošty a tržeb,
    běžící úloha převodu, splatná období periodické fakturace). Vlastní
    `mail.safety` zdroje dat přechod přežije — plán na to výrazně upozorní
    s příkazem [`ds-mail-safety unset`](#ds-mail-safety).
  - **`--dry-run`** skončí u plánu a nic nezmění; s blokujícím nálezem
    exit 1.
  - **Potvrzení:** bez `--empty` `[y/N]`, s `--empty` na produkčním
    serveru opsané ID zdroje dat. `--yes` dotaz přeskočí, kontroly ne. Bez
    terminálu a bez `--yes` končí chybou.
  - **Fronty z převodu** se vyřídí, dokud ještě platí jeho pojistka:
    zprávy se zahodí (nebo přesměrují vlastní sekcí), tržby skončí
    Zahozeno. Zbude-li cokoli nevyřízené, přechod skončí **před změnou
    režimu**. Ze zkušebního režimu fronty zůstávají a po přechodu odejdou.
  - **`--empty`** smaže záznamy i nastavení firmy (název, osnova, začátek
    roku, měna, DPH); uživatelé, přihlašování, AI, pošta, tisky a vzhled
    zůstávají a doplňky zůstanou zapnuté.
  - **Po chybě** před změnou režimu zůstává starý režim a údržba se vypne.
    Po chybě od změny režimu dál je zdroj dat ostrý, ale zůstává v údržbě
    (zavřený, nic neposílá); **další `ds-mode live` přechod dokončí** bez
    dotazu. Ostrému zdroji dat s vypnutým cronem příkaz jen poradí
    `ds-state cron --on`.
  - Na produkčním serveru zapíše třídu dat `realCopy` s původem
    `ds-mode live`.
  - Zpět z ostrého provozu vede jen `ds-mode trial`.

Režim, který už platí, je `unchanged` a soubor se nepřepíše. Režim ukazuje
i `shpd-server ds-list` (sloupec `Mode`, klíč `operatingMode` v `--json`),
`shpd-server doctor` a u zkušebního zdroje dat štítek **Zkušební režim**
ve stavovém řádku aplikace.

#### `ds-conversion`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds ds-conversion               # show — totéž co ds-mode
sudo shpd-ds ds-conversion on       # totéž co ds-mode conversion
sudo shpd-ds ds-conversion off      # CHYBA — režim převodu končí jen ds-mode live
```

**Zastaralý alias `ds-mode` na jedno vydání** (#56 D11, U5; původně #185
D65, D72).

- **`show`** a **`on [--yes]`** — totéž co [`ds-mode`](#ds-mode) a `ds-mode
  conversion [--yes]`, včetně tabulky přechodů a dotazu na produkci. Každé
  použití vypíše řádek `ds-conversion is deprecated — use: …` s náhradou.
- **`off`** — **nic nemění a končí chybou** (#56 D13), která odkáže na
  `ds-mode live`. Pouhé odebrání režimu nechávalo ve frontě zprávy a tržby
  z doby převodu a první zapnutí cronu je poslalo skutečným příjemcům;
  [`ds-mode live`](#ds-mode) fronty nejdřív uzavře pod pojistkou převodu.

Zdroj dat v režimu převodu **neposílá nic ven**: odchozí pošta se
zachytává (`drop`), dokud zdroj dat nemá vlastní sekci `mail.safety`,
a evidence tržeb neodešle žádnou zprávu
([mail/outbound.md](mail/outbound.md) § Pojistka zdroje dat,
[import-converter.md](import-converter.md) § 8).

Režim, který už platí (nebo neplatí), je `unchanged` a soubor se nepřepíše.

#### `ds-mail-safety`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds ds-mail-safety                                              # show (výchozí akce)
shpd-ds ds-mail-safety show --json
sudo shpd-ds ds-mail-safety set redirect --redirect-to=testy@example.com
sudo shpd-ds ds-mail-safety set allowlist --allow=@example.com --allow=jan@example.org [--redirect-to=…]
sudo shpd-ds ds-mail-safety set drop
sudo shpd-ds ds-mail-safety unset
```

Pojistka odchozí pošty zdroje dat — sekce `mail.safety` v
`config/main.json` (#191 D32, D33,
[`tasks/conversion-outbound-safety.md`](../tasks/conversion-outbound-safety.md);
pravidla v [mail/outbound.md](mail/outbound.md) § Pojistka zdroje dat).
Zdroj dat smí pojistku serveru **jen zpřísnit**: sekce se použije, jen
když je pojistka serveru `off`. Příkaz je jediné místo, které sekci
zapisuje (`MainConfigFile::patch()`, `mail.relay` nechává být).

- **`show`** — čtyři řádky: pojistka serveru (`Server: …` s původem
  `configured` / `default` / `invalid`), sekce zdroje dat
  (`Data source: …`, nebo `no mail.safety section`), režim převodu
  (`Conversion mode: on | off`) a výsledná pojistka s původem
  (`Effective: … — from the server | from the mail.safety section of the
  data source | from the conversion mode of the data source`). Sekce, která
  se nepoužije, dostane řádek `[WARN]` s důvodem: pojistka serveru není
  `off`, nebo sekce říká `off`. `--json` vrací klíče `server`,
  `dataSource`, `conversion`, `effective` a `unused`.
- **`set <režim>`** — `redirect` (vyžaduje `--redirect-to`), `allowlist`
  (vyžaduje aspoň jedno `--allow`, `--redirect-to` volitelné) nebo `drop`.
  Sekce se ověří stejnými pravidly jako na serveru; neplatná se nezapíše
  (exit 1, `nothing was written`). **`off` nejde nastavit** — zdroj dat
  pojistku nevypíná; kdo chce výchozí chování, sekci odebere (`unset`).
  Po zápisu vypíše výslednou pojistku a varování, když se sekce nepoužije.
- **`unset`** — sekci odebere. Zdroj dat v režimu převodu se tím vrací
  k výchozímu zachycení (`drop`) a výpis to řekne.

`unset` u zdroje dat bez sekce je `unchanged` a soubor se nepřepíše.
Pojistky zdrojů dat ukazuje i `shpd-server doctor` (sekce Outbound mail).

#### `ds-module`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds ds-module                              # list (výchozí akce)
shpd-ds ds-module list --json
sudo shpd-ds ds-module enable facility.buildings    # zapíše main.json a spustí ds-upgrade
sudo shpd-ds ds-module disable facility.buildings   # tabulky modulu zůstávají
sudo shpd-ds ds-module disable economy.salesRegistration --force   # přebije blok kontroly
sudo shpd-ds ds-module enable facility.buildings --no-upgrade
sudo shpd-ds ds-module finish facility.buildings    # dokončí nedokončenou změnu
```

Doplněk zapíná i `dataset-seed`, když o něj žádá manifest sady (`addons`,
jen zdroj dat třídy `free`) — volá tento příkaz ve stejném procesu, takže
platí táž pravidla a změna je v evidenci (#224).

Moduly zdroje dat a zapínání **doplňků** (#170 D5,
[`tasks/addon-modules.md`](../tasks/addon-modules.md); #178,
[`tasks/addons-settings-page.md`](../tasks/addons-settings-page.md)).
Doplněk je modul s `"kind": "addon"` v `module.jsonc` — není součástí
`install.base` a zapíná se per zdroj dat ([modules.md](modules.md) §9 →
Doplňky). Příkaz mění pole `modules` v `config/main.json`; bez
interaktivního potvrzení. Totéž dělá administrátor na stránce **Doplňky**
v Nastavení — ta spouští tento příkaz na pozadí.

**Pravidla** (co jde zapnout a vypnout) nejsou v příkazu, ale ve službě
`Core\Module\DataSourceAddons`, kterou volá i stránka Doplňky (#178 D3);
příkaz ke kódům pravidel jen skládá anglické věty
(`Core\Module\AddonRuleMessages` — tytéž věty vypíše kontrola doplňků
datové sady, #224). Službě říká, **kdo se
ptá** (#216 D5): s `--change=<id>` — proces spuštěný stránkou Doplňky — je
to aplikace, jinak konzole. Liší se jen doplněk s `"offer": "none"`
([modules.md](modules.md) §9 → Pole `offer`): konzole ho zapne, vypne
i dokončí, proces spuštěný stránkou ho odmítne (`is managed by the server
operator — it cannot be changed from the application`) a změnu uzavře jako
neúspěšnou.

- **`list`** — přímé moduly z `main.json`, aktivní moduly celkem (rozvinuté
  o závislosti) s druhem (`core` / `addon` / `install`) a značkou `direct`
  / `extra root`, dostupné neaktivní doplňky a dostupné neaktivní moduly
  z dalších kořenů (`extraModulesPath`). Neaktivní jádro ani instalační
  moduly se nenabízejí — zapnout nejdou; doplněk z dalšího kořene je jen
  mezi doplňky. Modul z dalšího kořene a omezený doplněk (`restricted`),
  který zdroj dat nemá povolený politikou serveru (#201,
  [modules.md](modules.md) 10.10), se nenabízí. Nenabízí se ani modul,
  kterému ve zdroji dat **chybí předpoklad** — modul jádra, který by musel
  přinést (#216 D2; zdroji dat hostingu tak chybí Evidence tržeb, Budovy
  i `imports.core`). Modul s `"offer": "none"` v seznamu je — dostupný
  i aktivní — s poznámkou `managed by the server operator, not offered in
  the application`. `--json` vrací `{direct, active[], availableAddons[],
  availableExtraModules[], errors[]}` (`errors` = hlášky resolveru —
  neznámý modul v `main.json`, cyklus); položky obou seznamů dostupných
  nesou `offer` (`enable` / `none`).
- **`enable <id>`** — modul musí existovat v některém kořeni a být
  **doplněk nebo modul z dalšího kořene**; jádro a `install.*` příkaz
  odmítne (jádro přichází s instalačním modulem). Modul z dalšího kořene
  a omezený doplněk navíc musí zdroji dat povolit **politika serveru**
  (`shpd-server module-policy allow`, #201 D4) — jinak exit 1 (`not allowed
  for this data source by the server module policy`), i když už zapnutý je;
  `--force` pro to není. Povolení kryje i závislosti modulu. Už aktivní modul — přímo
  i přes závislost — dá `unchanged`, exit 0, `main.json` beze změny. Před
  zápisem musí nový seznam projít resolverem: chybějící závislost nebo
  cyklus je chyba a nic se nezapíše. Chybou jsou jen hlášky, které přidáním
  modulu **přibyly** — co resolver hlásí už nad současným seznamem (přímo
  uvedený modul, který v žádném kořeni není), vypíše příkaz jako `[WARN]`
  a pokračuje. Nakonec **předpoklady** (#216 D1, D2): zapnutím smí přibýt
  jen modul sám, doplňky a moduly z dalších kořenů — jádro, které zdroj dat
  nemá, doplněk nepřinese. Jinak exit 1 a nic se nezapíše (`requires
  modules that this data source does not have: docs.core — add-ons cannot
  bring core modules in`; věta jmenuje moduly, na kterých doplněk přímo
  stojí, ne vše pod nimi); `--force` pro to není. Nový modul jde na konec
  seznamu, pořadí ostatních zůstává.
- **`disable <id> [--force]`** — jen modul uvedený **přímo** v `modules`
  a mimo `install.*`. Modul aktivní jen jako závislost, modul, který by po
  odebrání zůstal aktivní (příkaz vypíše, které moduly ho potřebují),
  instalační modul i modul, který zapnutý není, končí chybou. Politika
  serveru ani nesplněný předpoklad vypnutí neomezují — doplněk zapnutý dřív,
  než pravidlo předpokladů vzniklo, vypnout jde. **Tabulky
  modulu v databázi zůstávají** ([modules.md](modules.md) §9).
  Před zápisem běží **kontroly před vypnutím** (#178 D10, pole
  `disableChecks`, [modules.md](modules.md) kap. 5) všech modulů, které
  vypnutím přestanou být aktivní — výpis `Checks before disabling:`
  s řádky `[BLOCK]` / `[WARN]`, texty anglicky. **Blok** = exit 1, nic se
  nemění; `--force` ho přebije (`Blocking findings are overridden by
  --force.`) a zapíše do evidence. **Varování** se jen vypíše a příkaz
  pokračuje. Kontrola, která spadne nebo jejíž kontext nejde sestavit, je
  blok (fail-closed).
- **`finish <id>`** (#178 U3) — dokončí **nedokončenou** změnu modulu:
  pustí `ds-upgrade` pod zámkem a zapíše ho jako změnu `upgrade`. Jen když
  poslední změna modulu je nedokončená a žádný pozdější upgrade ji
  neuzavřel; jinak exit 1 (`has no unfinished change`). `main.json` nemění.
- Po zápisu běží **`ds-upgrade` ve stejném procesu** se stejnou úrovní
  výpisu: bez něj by `main.json` tvrdil aktivní modul bez tabulek
  a dispatcher periodických úloh by pouštěl jeho úlohy. `--no-upgrade`
  upgrade vynechá (dávkové použití) a vypíše, co spustit. Selže-li
  upgrade, příkaz končí chybou a **`main.json` zůstává změněný** — oprav
  chybu a pusť `shpd-ds ds-module finish <id>` (nebo `shpd-ds ds-upgrade`).
- Zápis přes `MainConfigFile::patch` (atomicky, 0600, vlastník podle
  `config/` i pod rootem).

**Zámek zdroje dat** (#178 D5): `enable`, `disable` a `finish` drží
`DataSourceUpgradeLock` (viz `ds-upgrade`) od kontroly pravidel po konec
upgradu; pravidla se vyhodnocují nad `main.json` přečteným až pod zámkem.
Na držený zámek příkaz čeká nejvýš 10 minut, pak exit 1 (`nothing was
changed`). `list` zámek nebere.

**Evidence změn** (#178 D6, D11): každá změna se zapíše do tabulky
`core_system_module_changes` (`Core\Module\ModuleChangeLog`) — modul,
akce, kdo (z konzole uživatel systému: `SUDO_USER`, jinak vlastník
procesu), výsledek. Odmítnutá změna (pravidlo, blok kontroly) se z konzole
nezapisuje. Výsledky:

| Stav | Kdy |
|---|---|
| `done` | změna i upgrade doběhly |
| `incomplete` | `main.json` je změněný a upgrade selhal, nebo neběžel (`--no-upgrade`); v záznamu je konec výpisu. Uzavře ji `finish` nebo jakýkoli úspěšný `ds-upgrade` |
| `failed` | změna skončila dřív, než cokoli zapsala |

- **`--change=<id>`** — místo založení nového řádku převezme změnu, kterou
  založila aplikace (stránka Doplňky): jen řádek ve stavu `running` se
  stejným modulem a akcí (`finish` → akce `upgrade`), jinak exit 1 a nic
  se nemění. Takto příkaz spouští `AddonsController`; změna z aplikace jde
  po doběhnutí i do logu aplikace (`module change finished`).
- Zdroj dat, který tabulku ještě nemá (první upgrade na verzi s evidencí),
  dostane `[WARN] The change history is unavailable …` a `enable` /
  `disable` proběhnou bez záznamu; `finish` a `--change` bez evidence
  nejdou.

Exit 1: není adresář zdroje dat nebo nečitelný `main.json`, definice
modulů nejdou načíst (i adresář modulu s neplatným jménem), neznámá akce
nebo chybějící ID, odmítnutý modul, seznam neprojde resolverem, blokující
nález kontroly bez `--force`, nedočkaný nebo nepoužitelný zámek, neplatné
`--change`, `finish` bez nedokončené změny, chyba zápisu, selhání
`ds-upgrade`.

#### `doc-reaccount <docId> [--force]`

Modul: `economy.accounting`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds doc-reaccount 4711            # přegeneruje deník dokladu ve stavu 40
shpd-ds doc-reaccount 4711 --force    # i přes zámek období — zaloguje se
```

Totéž co `POST /_accounting/reaccount` (akce **Přeúčtovat** v detailu
dokladu). Doklad mimo stav 40 → FAILURE. Zamčený doklad (zamčená instance
tvrzení DPH nebo fiskální měsíc, `documentLockProviders`) příkaz odmítne
s výčtem důvodů; `--force` zámek vědomě obejde a zapíše `warn` do
`shipard.log` (`document lock bypassed by force (doc-reaccount)`). Deník je
derivát dokladu — force slouží k opravě rozvrhu nebo předpisu nad uzavřeným
obdobím, obsah dokladu se nemění. Viz [accounting.md](accounting.md) §7.6.

#### `accounting-reaccount [--from=YYYY-MM-DD] [--to=YYYY-MM-DD] [--synthetic=NNN | --rule=<id>] [--doc-type=<typ>]… [--series=<id>]… [--dry-run] [-v]`

Modul: `economy.accounting`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds accounting-reaccount --synthetic=602 --dry-run -v   # kandidáti a zamčené doklady
shpd-ds accounting-reaccount --synthetic=602 --from=2026-01-01
shpd-ds accounting-reaccount --rule=12                      # syntetika a platnost pravidla
shpd-ds accounting-reaccount --doc-type=invni --series=4 --to=2026-06-30
```

Hromadné přeúčtování dokladů V pořádku (#197 U23). Aspoň jeden filtr je
povinný; `--rule` a `--synthetic` spolu ne. `--rule` = syntetika pravidla
a průnik jeho platnosti s `--from` / `--to`, v jakémkoli stavu pravidla.
Se syntetikou se vyberou doklady, jejichž deník má řádek na účtu
syntetiky, s pravidlem té syntetiky nebo na cílovém účtu jejího pravidla —
i doklad, který z pravidla po jeho změně odchází. Zamčený doklad se
přeskočí (bez `--force` — vědomé obejití jen u `doc-reaccount`), výjimka
u jednoho dokladu se zaloguje a běh pokračuje.

Na zdroj dat běží nejvýš jeden běh (pojmenovaný zámek databáze); druhý
skončí chybou „Přeúčtování už běží“. Výstup: počet kandidátů,
přeúčtovaných (z toho s chybou zaúčtování), přeskočených zamčených
a selhaných; `-v` vypíše čísla dokladů; `--dry-run` jen kandidáty
a zamčené, nic nezmění a zámek nebere. S `--rule` (bez `--dry-run`)
zapíše začátek, konec a výsledek na pravidlo — tak ho spouští akce
**Přeúčtovat doklady** na pozadí. Exit 0 = žádný doklad neselhal;
1 = chyba vstupu, obsazený zámek nebo selhaný doklad (chyba zaúčtování
je výsledek, ne selhání). Viz [accounting.md](accounting.md) § 5a.

#### `assets-import-verify [--asset=<číslo>] [--json]`

Modul: `economy.assets`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds assets-import-verify                 # celý zdroj dat, text
shpd-ds assets-import-verify --asset MA0012  # jedna karta (kontrola po letech se vynechá)
shpd-ds assets-import-verify --json          # pro log runneru
```

Ověření importu majetku (`docs/assets.md` D82, §5.7) — čte, nic nemění:

1. **Zlatý test daňového okruhu:** u každého importovaného daňového odpisu
   hodnota, kterou engine spočítal z historie před ním, proti importované
   částce (karta, rok, import, engine, rozdíl); karta se zablokovaným
   okruhem je „chyba plánu“.
2. **Účetní okruh × deník:** per karta a účetní rok součet účetních odpisů
   z událostí × obrat účtů odpisů s dimenzí karty v deníku — od prvního
   roku, kdy deník kartu na účtech odpisů nese (`summary.accFromYear`);
   dřívější roky se neporovnávají.
3. **Kontrola evidence × deník** za každý účetní rok od prvního s dimenzí
   `asset` v deníku do roku dnešního data (další rok ještě nemá počáteční
   stavy): stav a počty zpráv po kódech.
4. **Uplynulá doba účetního odpisování:** karty, jejichž plán by u časové
   účetní metody odepsal zůstatek v jednom období (konec doby, částka
   nejbližšího plánovaného období) — upozornění s vlastním počtem
   v souhrnu, oprava je delší doba na kartě.

Exit 0 bez rozdílů, 1 s rozdíly nebo chybou plánu nebo rokem kontroly ve
stavu `errors` (varování a uplynulá doba neshazují); FAILURE i při chybě
prostředí.

#### `periodic-invoicing-run [--date=YYYY-MM-DD] [--source=<id>] [--record=<číslo>] [--dry-run]`

Modul: `economy.periodicInvoicing`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds periodic-invoicing-run --dry-run                    # která období by se vystavila a jaké doklady
shpd-ds periodic-invoicing-run                              # vystaví koncepty za splatná období všech zdrojů (denní cron)
shpd-ds periodic-invoicing-run --date=2026-11-01 --dry-run  # simulace běhu k datu
shpd-ds periodic-invoicing-run --source=workOrders          # jen jeden zdroj fakturace
shpd-ds periodic-invoicing-run --source=workOrders --record=S260001   # jeden záznam — i přes pojistku dohánění
```

Běh periodické fakturace ([work-orders.md](work-orders.md) §5.5, #110 D5,
#175 D6) — jeden pro všechny **zdroje fakturace** (Zakázky a další zdroje
registrované přes `periodicInvoicingSources`,
`modules/economy/periodicInvoicing/README.md`): pro každý záznam, který
zdroj vrací mezi kandidáty (u zakázek periodická zakázka **V pořádku**
s „fakturovat od“), založí chybějící splatná období (den fakturace =
počátek / konec období ≤ datum běhu) a vystaví je jako **koncepty** faktur
nebo zálohových faktur vydaných přes výměnný formát (`DocumentApplier`, Q1).
Založení dokladu a zápis do evidence období zdroje jsou jedna transakce;
`issued` období se nikdy nevystaví podruhé (idempotentní, smazaný koncept =
zastaveno). Víc než 3 dlužná období jednoho záznamu běh nevystaví (pojistka
dohánění, Q4) — vystaví je `--record` nebo akce *Vystavit dlužná období*
v detailu záznamu. Chyba jednoho období (chybějící řada, validace dokladu,
žádný platný řádek) zastaví jen to období; důvod zůstane v evidenci a hlásí
ho upozornění. Výstup: hlavička per záznam (`<číslo a název> [<zdroj>]`),
řádek per období (vystaveno / čeká na podklady / selhalo / pojistka)
a souhrn.

`--source` omezí běh na jeden zdroj (id z registrace, u zakázek
`workOrders`), `--record` na jeden záznam zdroje podle čísla — číslo hledá
zdroj, proto `--record` bez `--source` končí chybou. Bez registrovaného
zdroje příkaz nic nedělá (exit 0).

Exit 0; 1 když se některé období nepodařilo vystavit; 2 při špatném datu,
neznámém zdroji nebo čísle záznamu a u `--record` bez `--source`.

| Opce | Význam |
|------|--------|
| `--date=YYYY-MM-DD` | datum běhu (splatnost období); výchozí dnešek |
| `--source=<id>` | jen tento zdroj fakturace |
| `--record=<číslo>` | jen tento záznam zdroje (vyžaduje `--source`), bez pojistky dohánění |
| `--dry-run` | jen výčet, nic se nezapíše (ani období se nezaloží) |

#### `work-orders-invoice-run [--date=YYYY-MM-DD] [--work-order=<číslo>] [--dry-run]`

Modul: `economy.workOrders`

**Alias na jedno vydání** (#175 D6) — zanikne v dalším vydání, používej
`periodic-invoicing-run`: bez voleb odpovídá `--source=workOrders`,
`--work-order=<číslo>` odpovídá `--source=workOrders --record=<číslo>`.
Při spuštění to vypíše. Úlohu cronu nemá.

#### `exchange-rates-import <soubor|složka> [--replace]`

Modul: `economy.exchangeRates`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds exchange-rates-import kurzy/2026-10-16-cnb-daily.jsonc   # jeden lístek
shpd-ds exchange-rates-import kurzy/                              # všechny .jsonc / .json ve složce, podle jména
shpd-ds exchange-rates-import kurzy/ --replace                    # lístky s jiným obsahem přepsat
```

Nahraje kurzovní lístky ve formátu `shpd.exchangeRates.list.v1`
([exchange-rates.md](exchange-rates.md) §2, #121 D2) — jeden soubor = jeden
lístek — přes `ExchangeRateListImporter` se zdrojem *soubor*. Importer
ověří schéma i sémantiku (typ lístku známý pro zemi zdroje dat
z `world.<země>.exchangeRateLists`, domácí měna lístku = měna typu = domácí
měna zdroje dat, žádná měna dvakrát, `validTo` ≥ `validFrom`, typ bez
`maxAgeDays` vyžaduje `validTo`) a uloží hlavičku s hodnotami v jedné
transakci. Měnu mimo `world.base.currencies` (např. XDR v denním lístku
ČNB) z lístku vyřadí a vypíše jako *přeskočené měny* u souboru — výsledek
zůstává ok (task B U1); lístek bez jediné známé měny je neplatný. Lístek
téhož typu a data platnosti, který už existuje: shodný obsah (porovnaný po
vyřazení neznámých měn) = *beze změny*, jiný obsah = *jiný obsah* (chyba)
— přepíše ho jen `--replace`. Výstup: řádek per soubor s výsledkem
a chybami, souhrn založeno / beze změny / nahrazeno / selhalo. Bez sítě —
stahování ze služby dělá `exchange-rates-download`.

Exit 0; 1 při jakémkoli selhání (neplatný lístek, jiný obsah bez
`--replace`, chyba zápisu, chybějící modul `economy.exchangeRates`);
INVALID při neexistující cestě nebo složce bez souborů.

| Opce | Význam |
|------|--------|
| `--replace` | existující lístek s jiným obsahem nahradit (hodnoty v jedné transakci) |

#### `exchange-rate <měna> [<datum>]`

Modul: `economy.exchangeRates`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds exchange-rate eur               # kurz EUR k dnešku
shpd-ds exchange-rate eur 2026-10-18    # kurz k datu (sobota → páteční lístek)
```

Vypíše kurz měny k datu tak, jak ho dohledá `ExchangeRateResolver`
([exchange-rates.md](exchange-rates.md) §4, #121 D4): kurz za jednotku,
typ lístku, platnost od a číslo lístku; domácí měna = kurz 1. Když kurz
nenajde, vypíše důvod per typ lístku: žádný lístek k datu, poslední lístek
starší než `maxAgeDays` typu (U1), lístek po `validTo`, měna v posledním
lístku není (starší se nezkouší, U2). Slouží k ověření a podpoře.

Exit 0 nalezen; 1 nenalezen nebo chybějící modul; INVALID při špatné měně
nebo datu.

#### `exchange-rates-download [--from=YYYY-MM-DD] [--to=YYYY-MM-DD] [--type=<id>] [--dry-run]`

Modul: `economy.exchangeRates`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds exchange-rates-download --dry-run                       # okno, chybějící data a dotazy; bez sítě a zápisu
shpd-ds exchange-rates-download                                 # běh jako z cronu: nejvýš 6 dotazů, pauza 1 h na měsíc
shpd-ds exchange-rates-download --from=2026-01-01               # ruční doplnění od data po dnešek, bez limitu a pauzy
shpd-ds exchange-rates-download --type=cz.cnb.other --dry-run   # jen jeden typ
```

Stáhne chybějící kurzovní lístky ze služby
([exchange-rates.md](exchange-rates.md) §9, #121 D2, D3): per typ
s `download` spočítá očekávaná data (pracovní dny kalendáře po dnešek
v Europe/Prague — dnešní lístek až po 14:35; měsíční 1. den měsíce)
v okně od začátku předchozího fiskálního roku, srovná je s přítomnými
lístky a chybějící stáhne po kalendářních měsících od nejnovějšího.
**Nic nechybí = žádná síť, žádný zápis, žádný log** — proto smí běžet
každých 5 minut (slot `five-minutes`, před `alerts-run`). Lístky zapisuje
přes `ExchangeRateListImporter` se zdrojem *služba*; lístek k datu, které
typ už má, ignoruje bez porovnání, konflikt (jen při souběhu) nepřepisuje.
Adresa služby = `exchangeRates.serviceUrl` v `server.json` (sekci čte
modul `economy.exchangeRates`, `ExchangeRatesServerConfig`); prázdný
řetězec stahování vypne (zpráva, exit 0). Neaktivní modul = zpráva, exit 0.
Stav pokusů (pauza 1 h na měsíc, hodina po chybě služby) žije v nastavení
`economy.exchangeRates.downloadState`; ruční okno (`--from` / `--to`) ho
nečte ani nepíše.

Exit 0; 1 při chybě služby nebo sítě (běh skončí, další běhy hodinu
čekají), při konfliktu nebo selhání zápisu; INVALID při špatném datu
(`--to` nejvýš dnešek, `--from` ≤ `--to`) nebo neznámém `--type`.

| Opce | Význam |
|------|--------|
| `--from=YYYY-MM-DD` | začátek okna místo předchozího fiskálního roku; ruční mód bez limitu, pauzy a stavu |
| `--to=YYYY-MM-DD` | konec okna (výchozí a nejvýš dnešek); ruční mód jako `--from` |
| `--type=<id>` | jen jeden typ lístku (`cz.cnb.daily`, `cz.cnb.other`) |
| `--dry-run` | vypíše okno, per typ očekáváno / přítomno / chybí, varování a dotazy (pozastavené, nad limit, jen dnešek); žádná síť ani zápis |

#### `sales-registration-run [--limit=N]`

Modul: `economy.salesRegistration` (doplněk)

Worker fronty evidence tržeb (#171 D7) — úloha cronu `minute`. Vrátí do
fronty tržby, které zůstaly viset v odesílání déle než 10 minut (pád
procesu), a pošle splatné tržby (`pending`, termín dalšího pokusu ≤ teď)
od nejstaršího termínu. Po výpadku služby zbylé tržby téže registrace
v běhu přeskočí. Kam zpráva jde, rozhoduje pojistka serveru
(`salesRegistration.safety.mode` v `server.json`) a režim registrace;
zdroj dat v režimu převodu neposílá nic — tržba skončí jako Zahozeno
(#191 D34).

```bash
shpd-ds sales-registration-run             # nejvýš 20 tržeb
shpd-ds sales-registration-run --limit=100
```

Výpis: `Processed N: … confirmed, … verified, … dropped, … failed, … to
retry; … skipped after an outage, … requeued from stale sending`.
Neodeslaná tržba není chyba příkazu (hlásí ji upozornění
`economy.salesregistration.sale_*`); exit 1 jen při chybě prostředí nebo
neplatném `--limit`. Viz
`modules/economy/salesRegistration/docs/sales-registration.md` § 13.

#### `sales-registration-reconcile [--days=N] [--dry-run]`

Modul: `economy.salesRegistration` (doplněk)

Záchranná síť evidence tržeb (#171 D7) — úloha cronu `five-minutes`, před
`alerts-run`. Doklady ve stavu V pořádku a Storno, jejichž stav — nebo
příznak Kontaktní platba (#171 U21) — se změnil v posledních `--days` dnech
(výchozí 7), projde stejným rozdílovým výpočtem jako handler přechodu
dokladu a založí tržby, které chybí. Tržba dostane čas přechodu dokladu
(u kontaktní platby čas platby, po jejím zrušení čas změny příznaku), ne čas
nálezu; odešle ji `sales-registration-run`.

```bash
shpd-ds sales-registration-reconcile --dry-run   # co by vzniklo, bez zápisu
shpd-ds sales-registration-reconcile
```

Vypisuje jen doklady, u kterých se něco děje: `created` / `would create`
s pořadovým číslem, částkou a časem tržby (s poznámkou `contact payment` /
`contact payment changed`, je-li čas z kontaktní platby), `cannot be registered (důvod)`
u dokladu, který spadá, ale tržbu založit nejde, a `busy` u dokladu, který
právě zpracovává jiný proces. Exit 1 jen při chybě prostředí nebo
neplatném `--days`. Viz specifikace doplňku § 14.

#### `accbal-match --all | --partner=<id> | --fiscal-year=<id> [--dry-run]`

Modul: `economy.accbal`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds accbal-match --all --dry-run       # plán: které clearingové úhrady by šly na 311/321
shpd-ds accbal-match --all                 # přeúčtuje je (reaccount transakce → re-derivace salda)
shpd-ds accbal-match --partner=42          # jen úhrady partnera
```

Dávkové přeúčtování bankovních úhrad z clearingu 261200/261300 na účet
otevřeného předpisu (#69 D4) — totéž co `POST /_accbal/match`. Pro každou
úhradu na clearingu dohledá otevřený předpis pro klíč partner + VS + SS +
měna (`OpenItemLookup`); bez partnera nebo bez zásahu úhradu přeskočí
(důvody `no_partner` / `no_open_item` / `engine_error` v souhrnu). Běžně
není třeba: engine routuje už při zaúčtování transakce a po zaúčtování
předpisu čekající úhrady přeúčtuje trigger; dávka slouží importu a
dorovnání. Bez `--all` ani filtru příkaz nic neudělá. Viz
[accbal.md](accbal.md) §5.7, [bank.md](bank.md) §6.1.

#### `accbal-regenerate --all | --doc=<id> | --fiscal-year=<id> [--dry-run]`

Modul: `economy.accbal`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds accbal-regenerate --all --dry-run     # kolik pohybů by se vložilo / aktualizovalo / smazalo
shpd-ds accbal-regenerate --all               # přegeneruje saldo pohyby všech zdrojů
shpd-ds accbal-regenerate --doc=4711 -v       # jeden doklad, -v vypíše zdroje se změnou
shpd-ds accbal-regenerate --fiscal-year=7     # jen zdroje daného fiskálního roku (id)
```

Hromadná re-derivace saldo pohybů (`economy_accbal_ledger`) z účetního
deníku — totéž, co po každém (pře)zápisu deníku dělá handler události
`journalWritten`, jen dávkově přes všechny zdroje. Zdroje = sjednocení
zdrojů deníku a ledgeru, takže osiřelý pohyb bez deníku se smaže. Per
zdroj idempotentní UPSERT podle `movement_key` (#69 D13); `id` pohybů se
stejným klíčem zůstávají, pohyby z doby před D13 (klíč `NULL`) se nahradí
novými. Nevysílá `journalWritten` — deník se nemění; přeúčtování clearingu
je věc `accbal-match`. Použití: po změně generátoru, po `ds-upgrade`
s novým klíčem pohybu (postup nasazení v [accbal.md](accbal.md) §4.6),
při podezření na rozjetý ledger. Bez `--all` / `--doc` / `--fiscal-year`
příkaz nic neudělá. Na importovaném DS běží nízké desítky sekund.

#### `values-normalize [--dry-run] [--json] [--only=<druhy>] [-v]`

Modul: `base.persons`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds values-normalize --dry-run     # co by se změnilo a co zůstane nevalidní; nic se nezapíše
shpd-ds values-normalize               # ostrý běh — jedna transakce, jen změněné sloupce
shpd-ds values-normalize --json        # tentýž report jako JSON (do issue, pro skript)
shpd-ds values-normalize --dry-run -v  # každá změna a nález s osobou a hodnotami — jen na obrazovku
shpd-ds values-normalize --only=phone  # ostrý běh jen pro telefony (postupně po druzích)
```

Jednorázová, opakovatelná normalizace existujících údajů adresáře (#118
D22, `tasks/value-rules-backfill.md`): osoby (`company_id`, `vat_id`,
`tax_id`, `phone`, `email`, `web`), adresy (`zip`, `country`), kontakty
(`email`, `phone`), účty osob a vlastní účty (`account_number`, `iban`,
`bic`) převede do kanonického tvaru **týmiž funkcemi jako uložení**
(`PersonValues`, `BankAccountShape` — `docs/exchange-format-persons.md`
§ 5–7), včetně přesunu IBAN ze sloupce čísla účtu do `iban` (D20). Země
osoby podle uložených adres (sídlo → první adresa se zemí → země zdroje
dat); adresa bez země dostane pro PSČ zemi osoby, `country` se nedoplňuje
(D24). Tabulka vlastních účtů jen s aktivním modulem `economy.codebooks`
(jinak se přeskočí a vypíše).

Zapisuje jen změněné řádky a jen dotčené sloupce přímým UPDATE — bez
změny stavu, bez tříd dokumentů a událostí; celý běh v jedné transakci
(chyba = nic), dávky po 1000 řádcích přes `id`. Idempotentní: druhý běh
hlásí 0 změn. **Nemění** doklady a jejich snapshoty stran, `display_line`
/ `display_block` adres, pravidla obsahových štítků, bankovní výpisy ani
historii. Nevalidní hodnotu (kódy D13: `company_id_invalid`,
`zip_invalid`, `iban_invalid`, …) ani podezření `account_number_checksum`
(číslo účtu bez mod 11, D30) neopravuje — jen je vypíše k ruční opravě
či ověření.

Výpis: řádek per tabulka (záznamů, změněno, po sloupcích, u účtů „IBAN
přesunut z čísla účtu“), součet a nevalidní hodnoty po opravě tvaru jako
`tabulka · id · sloupec · kód` — bez hodnot, jmen ani adres, takže výstup
smí do issue. `--json`: `{dryRun, only?, verbose?, tables: {<tabulka>:
{rows, changed, columns, ibanMoved?, skipped?}}, changes?, invalid:
[{table, id, column, code}], totals: {rows, changed, invalid}}`. Exit 0
i s nevalidními hodnotami; nenulový jen chyba volání nebo infrastruktury.

**Postupný běh `--only=<druhy>`** (#118 D27, čárkami): `phone`, `email`,
`web`, `zip` (PSČ a země adresy), `ids` (IČO, DIČ, daňové číslo),
`accounts` (číslo účtu, IBAN, BIC včetně přesunu IBAN). Ostatní sloupce
se v běhu nemění ani nepočítají, nálezy jen pro vybrané druhy; tabulka bez
vybraného sloupce se vypíše jako `přeskočeno — mimo --only`
(`skipped: not_selected`). Neznámý druh = chyba volání (exit 2), nic se
nespustí. Bez `--only` všechno.

**Podrobný výpis `-v` / `--verbose`** (vestavěná volba Symfony Console):
za součty sekce `Změny (N):` — u každé změny `tabulka · id · osoba <id>
<kód> „<název>“` (u vlastního účtu `účet <kód> „<název>“`) a sloupce
`„před“ → „po“`; přesun IBAN ze sloupce čísla účtu je jedna položka se
všemi dotčenými sloupci s předponou `IBAN přesunut z čísla účtu:`.
U nálezů navíc hodnota, srozumitelný důvod podle příčiny (u IBAN tvar /
kontrolní číslice / chybná délka, u čísla účtu nepovolené znaky /
chybějící kód banky / samé nuly; podezření `account_number_checksum`
„neprojde kontrolou mod 11 — ověřte ho“, D30) a, kde to jde
z redundance, `návrh: „…“` — IČO z osmimístného českého DIČ, IBAN
z tuzemského čísla účtu, které projde vším včetně mod 11, a naopak;
podezření návrh nenese. **Návrh se nikdy neprovede**,
ani v ostrém běhu; oprava je na člověku. V JSONu `changes: [{table, id,
person: {id, code, name}|null, account: {code, name}|null, ibanMoved,
columns: {<sloupec>: {from, to}}}]` a `invalid[]` navíc `person`,
`account`, `value`, `reason`, `suggestion`. **Podrobný výpis obsahuje
osobní údaje — jen na obrazovku, nikdy do issue, tasku ani commitu.**
Bez `-v` je výstup beze změny.

**Kopie reálných dat:** ostrý běh pouští člověk po `--dry-run` (Claude
Code tam smí jen `--dry-run`). Párování (`PartyResolver`,
`BankAccountResolver`, import výpisů) funguje před i po běhu stejně —
páruje přes normalizované tvary na obou stranách.

#### `vat-filing-account <filingId> [--dry-run]`

Modul: `economy.vat`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds vat-filing-account 33 --dry-run   # řádky účetního dokladu přiznání bez zápisu
shpd-ds vat-filing-account 33             # založí cmnbkp (koncept) a naváže ho na podání
```

Totéž co `POST /_vat/filing-account` (akce **Zaúčtovat** v detailu podání
DPH, #55 D28–D31). Zapisuje jen nad **podaným** podáním typu přiznání;
`--dry-run` vypíše plán (účet, strana, částka, popis, partner, VS/SS/KS,
splatnost) i nad konceptem podání — tak se porovnává s doklady starého
systému. Živý účetní doklad na podání → `ALREADY_ACCOUNTED` (nejdřív
storno); chybějící účet v rozvrhu nebo zbytek mimo toleranci zaokrouhlení
→ `PLAN_FAILED`, doklad nevznikne; zamčený fiskální měsíc konce období →
`SAVE_FAILED` s důvodem zámku. Řadu dokladu určuje parametr vrstvy C
`economy.vat.filingAccountingSeries` (`ds-setting set … <id řady cmnbkp>`),
bez něj jen jediná aktivní řada typu. Viz README modulu `economy.vat` →
Zaúčtování přiznání.

#### `vat-filing-import --period=<id> --type=return|cs|rs [--kind=…] [--xml=<soubor>] [--attach=<soubor>]… [--dry-run]`

Modul: `economy.vat`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds vat-filing-import --period=140 --type=return --xml=podano-2019-08.xml --dry-run
shpd-ds vat-filing-import --period=140 --type=return --xml=podano-2019-08.xml \
  --name="Přiznání DPH 2019/8" --date-filed=2019-09-22 --acc-document=36950 --attach=opis.pdf
shpd-ds vat-filing-import --period=141 --type=return --kind=supplementary \
  --xml=dodatecne.xml --date-found=2019-10-01
```

Ruční doplnění jednoho **starého podání** (papírové, jiný systém) — totéž
co `POST /_vat/filing-import` + přílohy + `POST /_vat/filing-import-finish`
(#55 D21, D32–D39). Založí podání s původem *Importováno* (snapshot sestaví
composer nad dnešními doklady), u přiznání přepíše **podané hodnoty**
řádků z XML (rozdíly proti zaokrouhleným přesným vypíše jako tabulku
Řádek / Sloupec / Sestaveno / Podáno), u hlášení řádky writeru s XML jen
porovná (Sekce / Klíč / Pole). XML i `--attach` soubory nahraje jako
původní přílohy a podání převede do stavu Podáno — soubory se
**negenerují**, původní jsou pravda. `--dry-run` totéž v transakci
s rollbackem (nic nezůstane) — nástroj pro D39 nad `btpg-p`.

Odmítnutí bez zápisu: `PERIOD_NOT_FOUND` (instance chybí nebo má jiný
typ), `INVALID_KIND`, `DATE_FOUND_REQUIRED` (dodatečné / následné bez
`--date-found` a bez `d_zjist` v XML), `PREVIOUS_FILING_MISSING` (dodatečné
bez podaného základu — nejdřív řádné), `DRAFT_EXISTS` (živý koncept
v instanci — dokončete přes finish, nebo ho zrušte), `XML_UNREADABLE`,
`XML_TYPE_MISMATCH`. Chybějící účetní doklad je jen varování (FK zůstane
prázdné, doplní se akcí Zaúčtovat). Selhání nahrání přílohy nechá podání
jako koncept — dokončete přes `POST /_vat/filing-import-finish`. Viz README
modulu `economy.vat` → Import starých podání.

#### `report-run <reportId> … [--param id=hodnota]… [--format=json|xlsx|csv] [--output=<soubor>]`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds report-run economy.accounting.generalLedger \
    --fiscal-year 2026 --month-from 5 --month-to 5 > hk.json          # ReportResult jako JSON
shpd-ds report-run economy.accounting.profitLoss \
    --fiscal-year 2026 --month-from 1 --month-to 12 --detail synthetic --pretty
shpd-ds report-run economy.vat.controlStatementLive --period 141       # report s obdobím DPH
shpd-ds report-run economy.accounting.balanceSheet \
    --fiscal-year 2026 --month-from 1 --month-to 12 \
    --format=xlsx --output=rozvaha-2026.xlsx                           # export do sešitu
shpd-ds report-run economy.accounting.generalLedger \
    --fiscal-year 2026 --month-from 5 --month-to 5 --format=csv > hk.csv
```

Spustí report a vypíše výsledek. Období se zadává podle zdroje období
reportu: fiskální reporty `--fiscal-year` (název roku) + `--month-from` /
`--month-to` (pořadí běžného měsíce v roce), reporty DPH `--period` (id
instance daňového tvrzení). `--detail analytic|synthetic` jen u reportů,
které ho deklarují (default `analytic`). Ostatní parametry reportu jdou
obecně přes opakovatelné `--param id=hodnota` (např.
`--param groupBy=type --param category=all`); nabídku a výchozí hodnoty
určuje deklarace reportu, neznámý parametr nebo hodnota končí chybou.

| `--format` | Výstup |
|---|---|
| `json` (default) | `ReportResult` jako čistý JSON na stdout (`--pretty` = odsazený) — vstup pro `report-diff` a skripty |
| `csv` | tabulka reportu: UTF-8 s BOM, `;`, desetinná čárka; bez `--output` na stdout |
| `xlsx` | sešit s úvodním blokem, tabulkou a listem zpráv; **vyžaduje `--output`** |

`--output=<soubor>` zapíše výstup do souboru (jde i s `json` a `csv`).
Výsledek se `status: errors|warnings` je legitimní výstup — poznámka jde na
stderr, exit 0. Exit `INVALID` (2): neznámý report (vypíše dostupné),
chybějící / nevalidní období, neznámý `--format`, `xlsx` bez `--output`.
Pravidla převodu: [reports.md](reports.md) §15.

#### `print-run <printId> [<recordId>] [--format=json|pdf|html|escpos|markup|receipt] [--language=cs|en|sk|de] [--output=<cíl>] [--data=<PrintData.json>] [--profile=<id>]`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds print-run docs.invoicesOut.invoice 123                       # PrintData jako JSON
shpd-ds print-run docs.invoicesOut.invoice 123 --language=en > faktura.json
shpd-ds print-run docs.proformasOut.proforma 456 \
    --format=pdf --output=zalohova-faktura.pdf                        # PDF přes render službu
shpd-ds print-run docs.invoicesOut.invoice 123 \
    --format=html --output=/tmp/faktura                               # HTML do adresáře
shpd-ds print-run docs.invoicesOut.invoice --data=faktura.json \
    --format=html --output=/tmp/faktura                               # render hotových dat bez databáze
shpd-ds print-run docs.cashRegister.receiptPos 59 \
    --format=escpos --profile=escpos-80-cp852 --output=/tmp/u.bin     # účtenka: bajty ESC/POS
shpd-ds print-run docs.cashRegister.receiptPos 59 --format=markup     # účtenka: výstup šablony
shpd-ds print-run docs.cashRegister.receiptPos 59 --format=receipt    # účtenka jako struktura
```

Spustí tisk nad jedním záznamem ([prints.md](prints.md)). `recordId` je id
záznamu v tabulce, kterou určuje deklarace tisku.

| `--format` | Výstup |
|---|---|
| `json` (default) | `PrintData` jako odsazený JSON na stdout — ladění builderu a kontraktu bez renderu |
| `pdf` | hotové PDF; **vyžaduje `--output`** a nakonfigurovanou render službu (`render` v `server.json`) |
| `html` | přesně to, co jde do render služby; **vyžaduje `--output=<adresář>`**: `index.html` (stránka), `header.html`, `footer.html` a assety (CSS, logo) pod svými jmény. Adresář se vytvoří, soubory stejného jména se přepíší, jiné zůstanou. Render službu nepotřebuje |
| `escpos` | bajty ESC/POS pro účtenkovou tiskárnu; **vyžaduje `--output=<soubor>`**. Jen u tisku `output: escpos` ([prints.md](prints.md) §13) |
| `markup` | výstup šablony účtenky (značky) na stdout nebo do `--output`; jen u tisku `output: escpos` |
| `receipt` | účtenka jako struktura (přečtené značky bez sazby a kódové stránky, JSON) na stdout nebo do `--output` — totéž, co vrací REST `format=receipt`; jen u tisku `output: escpos` ([prints.md](prints.md) §13.9) |

`pdf` a `html` dává jen tisk do PDF, `escpos`, `markup` a `receipt` jen
tisk pro účtenkovou tiskárnu; `json` každý. **`--profile=<id>`** (jen s `escpos`)
vybere profil tiskárny z katalogu zdroje dat (`escpos-80-cp852`,
`escpos-58-cp852`). Bez něj nebo s neznámým id se použije záložní profil
`escpos-58-cp852` a příkaz to řekne na stderr (exit 0). Soubor jde poslat
na tiskárnu (`nc <ip> 9100 < u.bin`) nebo ukázat na stránce Most
vývojářského dashboardu (karta Náhled ESC/POS).

`index.html` jde otevřít přímo v prohlížeči (assety odkazuje relativně).
Záhlaví a zápatí jsou samostatné dokumenty — do okrajů stránky je skládá až
render služba, v prohlížeči se u stránky nezobrazí.

**`--data=<soubor>`** vezme hotový `PrintData` (výstup `--format=json` nebo
fixture z `tests/Fixtures/Prints/`) a přeskočí databázi, kontrolu
dostupnosti i builder — rovnou renderuje `html` nebo `pdf` (u tisku pro
účtenkovou tiskárnu `escpos`, `markup` nebo `receipt`). `recordId` se nezadává. `printId` musí souhlasit s `printId` v souboru a verze dat nesmí
být vyšší, než builder tisku zná. Jazyk se bere ze souboru, `--language` ho
přebije (překlady šablony; popisky v `data` zůstávají, jak jsou). Slouží
vývoji šablon: jednou `--format=json > data.json`, pak už jen upravovat
šablonu a pouštět `--data=data.json --format=html`.

`--language` určí jazyk tisku; bez něj se volí podle partnera dokladu
(jazyk osoby, jinak země z adresy na dokladu, jinak vlastní země zdroje
dat — `docs/prints.md` §3). Interní tisky partnera neřeší.
Měkká hlášení builderu (QR platba nevznikla) jdou na stderr, exit 0.
Exit `INVALID` (2): neznámý tisk (vypíše dostupné), neznámý `--format` /
`--language`, `pdf`, `html` nebo `escpos` bez `--output`, formát, který
tisk nedává (PDF z účtenky a naopak), `--profile` bez `--format=escpos`,
chybějící či nečíselné `recordId`, `--data` s `recordId` nebo s `--format=json`, nečitelný soubor
`--data`, data jiného tisku nebo s neplatnou obálkou. Exit `FAILURE`
(1): záznam neexistuje, tisk pro něj není dostupný (koncept, jiný typ
záznamu), záznamu chybí data pro tisk, výstup nejde zapsat, PDF
nevzniklo (druh selhání render služby je ve výpisu), šablona účtenky dala
neplatné značky (řádek je ve výpisu), nebo zdroj dat nemá konfiguraci
tiskáren (chybí `ds-upgrade`).

#### `print-escpos-test [--profile=<id>] --output=<soubor>`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds print-escpos-test --profile=escpos-80-cp852 --output=/tmp/test80.bin
shpd-ds print-escpos-test --profile=escpos-58-cp852 --output=/tmp/test58.bin
nc 192.168.1.50 9100 < /tmp/test80.bin                                # na tiskárnu v síti
```

Zkušební účtenka profilu tiskárny jako bajty ESC/POS ([prints.md](prints.md)
§13.6): parametry profilu, pravítko na šířku řádku v obou písmech,
diakritika velkými i malými, tučné a dvojité písmo, čas a ořez. Ověří
profil bez aplikace a bez tiskové úlohy. `--output` je povinný. Bez
`--profile` nebo s neznámým id se použije záložní profil a příkaz to řekne
na stderr. Exit `FAILURE` (1): zdroj dat nemá zkompilovanou konfiguraci
nebo konfiguraci tiskáren (`ds-upgrade`), výstup nejde zapsat.

#### `print-send <printId> <recordId> [--to=<adresa>]… [--cc=<adresa>]… [--from=<adresa>] [--language=cs|en|sk|de] [--dry-run]`

Modul: `core.mail`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds print-send docs.invoicesOut.invoice 123 --dry-run             # návrh jako JSON, nic nevznikne
shpd-ds print-send docs.invoicesOut.invoice 123 --to=ja@firma.example # zpráva + řádek fronty
shpd-ds print-send docs.invoicesOut.invoice 123                       # příjemci z kontaktů partnera
shpd-ds print-send docs.invoicesOut.invoice 123 \
    --to=ucetni@odberatel.example --cc=obchod@firma.example --language=en
```

Odešle záznam e-mailem ([prints.md](prints.md) §9): vytvoří zprávu
v Odeslané poště s PDF tisku v přílohách a zařadí ji do fronty odchozí
pošty — odešle ji worker `mail-outbox-run`. Odeslat jde jen tisk
s deklarovaným účelem (`sendPurpose`).

| Opce | Význam |
|------|--------|
| `--dry-run` | Vypíše návrh odeslání (JSON na stdout): příjemce s důvody, odesílatele, předmět, text, přílohy a hlášení. Nic nevytvoří |
| `--to <addr>` | Příjemce; lze opakovat. Bez něj jde zpráva na adresy z kontaktů partnera — ty, které ukáže `--dry-run`. Povinné jen na neprodukčním serveru s vypnutou pojistkou pošty |
| `--cc <addr>` | Kopie; lze opakovat |
| `--from <addr>` | Adresa odesílatele — jedna z povolených; výchozí podle číselné řady, jinak `mail.defaultFrom` |
| `--language <kód>` | Jazyk zprávy i PDF; výchozí podle partnera |

**Kdy je `--to` povinné:** zdroj dat neví, jestli nese ostrá data, nebo
jejich kopii. Chrání ho pojistka odchozí pošty
(`mail.safety`, [mail/outbound.md](mail/outbound.md) § Pojistka): se
zapnutou pojistkou zpráva skutečným příjemcům nedojde, na produkčním
serveru jim dojít má. `--to` proto příkaz vyžaduje jen tam, kde by pošta
z kopie dat odešla nechtěně — na neprodukčním serveru, kde je výsledná
pojistka zdroje dat `off` (pojistka serveru vypnutá a zdroj dat bez
vlastní sekce a mimo režim převodu).

Výstup: `Sent message #<id>: outbox #<id>, transport '<stav>'`; se
zapnutou pojistkou i řádek `Mail safety: <režim> — …`, který
říká, kam zpráva (ne)půjde, až ji fronta odešle. Měkká hlášení tisku na
stderr. Exit `INVALID` (2): neznámý tisk, nečíselné
`recordId`, neplatný jazyk, chybějící `--to`. Exit `FAILURE` (1): tisk
nejde odeslat nebo není pro záznam dostupný, chybí odesílatel, neplatná
adresa (`<KÓD>: hláška`), PDF nevzniklo.

#### `report-diff <fileA> <fileB> [--strict] [--json]`

```bash
shpd-ds report-diff old.json new.json            # lidský výpis rozdílů
shpd-ds report-run … | shpd-ds report-diff - old.json --json
```

Porovná dva `ReportResult` JSON soubory (`-` = stdin pro jednu stranu) —
kontrola importu ze starého Shipardu. Porovnává detailní řádky podle účtu
a součty podle popisku, sloupce v průniku dle `id`, tolerance 0,005.
Exit 0 shoda, 1 rozdíly, 2 chyba vstupu; `--strict` odmítne stranu se
`status: errors`. Viz [reports.md](reports.md) §7.4 a §13.

#### `device-list [--json]`

Modul: `core.devices`

Registrovaná zařízení nativní aplikace (#177 U22): název, režim, platforma,
stav (`active` / `revoked`), poslední kontakt a `deviceId` — argument
příkazu `device-revoke`. `--json` vrací `{devices: [{deviceId, name, mode,
platform, appVersion, state, registeredAt, lastSeenAt}]}`. Veřejný klíč
zařízení příkaz nevypisuje.

```bash
shpd-ds device-list
shpd-ds device-list --json
```

#### `device-revoke <deviceId> [--yes]`

Modul: `core.devices`

Zneplatnění zařízení bez UI — ztracené zařízení, nedostupná aplikace. Dělá
totéž co akce **Zneplatnit** v Nastavení → Zařízení: zařízení přestane
procházet podepsanými voláními (`DEVICE_REVOKED`) a jeho výzvy se smažou.
**Zneplatnění je konečné** — zařízení se pak registruje znovu jako nové,
s novým `deviceId`.

```bash
shpd-ds device-list                      # deviceId
shpd-ds device-revoke 0b9f6c1e-52a4-4f0e-9a43-6f2d1c7e8a10
shpd-ds device-revoke 0b9f6c1e-52a4-4f0e-9a43-6f2d1c7e8a10 --yes   # ze skriptu
```

Před zápisem vypíše zařízení a zeptá se; bez `--yes` v neinteraktivním
běhu nic nezmění. Neznámé `deviceId` = exit 1; už zneplatněné zařízení je
beze změny a exit 0.

#### `device-challenges-prune`

Modul: `core.devices`

Smaže použité a prošlé výzvy zařízení (#177 U20) — úloha cronu
`five-minutes`, běží i ve zdroji dat jen pro čtení (výzvy tam vznikají
také). Když není co mazat, nic nevypíše (`-v` vypíše i nulu).

#### `print-jobs-prune [--days=30]`

Modul: `core.prints`

Smaže tiskové úlohy účtenkových tiskáren starší než 30 dní i s jejich daty
(#177 U39, [prints.md](prints.md) § 14.4) — úloha cronu `daily`, jen ve
stavu `active` (v režimu jen pro čtení úlohy nevznikají). `--days` mění
stáří; hodnota mimo kladné celé číslo je chyba a nic se nesmaže. Když není
co mazat, nic nevypíše (`-v` vypíše i nulu).

#### `fiscal-years-ensure [--date=YYYY-MM-DD]`

Modul: `economy.codebooks`

Zajistí fiskální rok k dnešku **i rok následující** — úloha cronu `daily`,
jen ve stavu `active`. Bez ní by zdroj dat, který vznikl po posledním
nasazení, měl jen běžný rok a první doklad v novém roce by se uložil
V pořádku, ale nezaúčtoval (`fiscal_period_missing`). Pravidlo i podmínky
jsou tytéž jako u `ds-upgrade` (`FiscalYearsProvisioner`, podmínka
`FiscalYearsProvisioning`): chybí-li běžný rok, založí oba v jednom běhu;
druhý běh nic nezapíše.

- **Nic nezakládá a končí úspěchem**, když není rozhodnutý první měsíc
  fiskálního roku nebo domácí měna (hlásí to upozornění nastavení zdroje
  dat), v režimu převodu a s vypnutým zakládáním výchozích dat
  (`skipProvisioning`).
- **Rok v koši ani zamčený nevrací a neodemyká** — existující rok pozná
  podle začátku bez ohledu na stav.
- **Rok, který by se kryl s jiným rokem** (roky vedené s jinými hranicemi,
  než říká nastavený první měsíc), nezaloží, vypíše ho a dál nepokračuje —
  hranice let srovná člověk. I to je úspěch příkazu.
- **Doklad uložený dřív, než rok vznikl, se sám nepřeúčtuje**: fiskální
  rok dostává doklad při uložení, takže ho spraví až nové uložení
  (V opravě → V pořádku).

`--date` bere jiný den než dnešek (ověření přelomu roku); neplatné datum
je chyba (exit 2) a nic se nezapíše.

#### `pos-sales-prune [--days=7]`

Modul: `economy.pos` (doplněk)

Smaže rozpracované prodeje kasy, které se 7 dní nezměnily (#222 U18,
`modules/economy/pos/README.md`) — úloha cronu `daily`, jen ve stavu
`active`. Na dokončené prodeje nesahá. `--days` mění stáří; hodnota mimo
kladné celé číslo je chyba a nic se nesmaže. Když není co mazat, nic
nevypíše (`-v` vypíše i nulu).

#### `raw-load <balík> [--dry-run]`

Modul: `imports.core` (doplněk)

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds raw-load /var/tmp/raw-package --dry-run   # jen kontrola balíku, třídy dat a zdroje
shpd-ds raw-load /var/tmp/raw-package
```

Načte snímek cizího systému do **surové vrstvy** ([raw-layer.md](raw-layer.md)
kap. 5, #185 D17–D22): ověří balík (manifest, sha256 a dokončení dumpu,
seznam příloh), nahraje dump do samostatné databáze `<db zdroje dat>__raw_<id
snímku>` pod dočasným účtem, **vymaže sloupce s tajemstvím** z manifestu
(`redactColumns`, D39) a ověří, že v nich nic nezůstalo, zkontroluje tabulky
proti manifestu, změří řádky (`COUNT(*)`), dá uživateli zdroje dat jen
`SELECT`, uloží seznam příloh a **konfigurační soubory zdroje** (`config/`
balíku → `raw/<kód>/config/<id snímku>/`, D74) a **atomicky přepne** aktivní
snímek zdroje. Předchozí snímek pak smaže. Balík vyrábí
[`scripts/raw-pack`](#scriptsraw-packraw-pack-mysqlpy).

Tajemství se mažou dřív, než kdokoli dostane čtení ([raw-layer.md](raw-layer.md)
kap. 5a). Příkaz vypíše, kolik sloupců vymazal, a jako varování sloupce,
které podle názvu vypadají jako tajemství a vymazané nejsou. Sloupec
z manifestu, který v databázi není nebo není textový, je chyba načtení.
Balík po načtení smaž — dump tajemství dál nese.

Balík s konfiguračními soubory má v souhrnu (i s `--dry-run`) řádek
`Config:` — počet souborů a ty, které profil chtěl a v balíku nejsou,
s důvodem: `not on the source` (na zdroji soubor není) a `not provided by
the source` (registr brány ho nepovoluje, nebo zdroj konfiguraci nemá).
Balík z doby před důvody je uvádí jen jako `missing`.
Soubor v `config/`, který manifest nezná, nebo nesedící velikost či sha256
je vadný balík; chybějící soubor chyba není.

Odmítne (nic se nezmění): nereálná třída dat — zdroj dat `free` přijme jen
balík se `synthetic: true` (D22); vadný balík; zamčený zdroj; **nový zdroj
převodu vedle jiného otevřeného** — zdroj dat má nejvýš jeden otevřený
zdroj převodu (D75), předchozí nejdřív zamkni (`raw-lock`); souběžné
načtení téhož zdroje. Chyba při nahrávání novou databázi smaže, snímek
skončí `failed` a **předchozí aktivní snímek zůstane**. Průběh vypisuje po
tabulkách; na konci vypíše cílový adresář příloh `raw/<kód>/att/`
a připomene `raw-att-check`. Načtení i chyba jdou do logu zdroje dat.

Exit 0; 1 při odmítnutí nebo chybě. Potřebuje admin přístup k databázi
(`server.json`) a klienta `mariadb` / `mysql`.

| Opce | Význam |
|------|--------|
| `--dry-run` | Jen kontrola balíku, třídy dat a stavu zdroje; nic se nezapíše |

#### `raw-list [--json]`

Modul: `imports.core` (doplněk)

Zdroje převodu a jejich snímky (#185 task U7) — evidence surové vrstvy nemá
UI, tohle je její pohled: kód a stav zdroje (`open` / `locked`), aktivní
snímek (čas snímku a načtení, tabulky, řádky, velikost databáze), přílohy
podle seznamu se stavem a časem poslední kontroly, cesta `raw/<kód>/att/`
a neúspěšné pokusy s důvodem. U aktivního snímku ukazuje i **stav vymazání
tajemství** (D39): počet vymazaných sloupců a tabulek, varování se sloupci,
které vypadají jako tajemství a vymazané nejsou, a u snímku načteného před
zavedením vymazání hlášku, že neproběhlo. `--json` vrací `{sources: [{code,
kind, id, name, state, lockedAt, lockedBy, attDir, active: {snapshot,
database, snapshotAt, loadedAt, tables, rows, databaseBytes, attachments:
{state, files, bytes, checkedAt, missing, sizeMismatch}, secrets: {redacted:
{tabulka: {sloupec: řádků}} | null, redactedColumns, redactedTables,
secretLikeColumns: {tabulka: [sloupec]}}, config: {files, missing: [{path,
reason}]},
warning} | null, snapshots, failed: [{snapshot, created, reason}]}]}` —
`secrets.redacted` je `null` u snímku z doby před vymazáním. `config` jsou
konfigurační soubory zdroje ve snímku (D74): počet uložených a soubory, které
profil chtěl a ve snímku nejsou — `reason` je `absent` (na zdroji soubor
není), `notProvided` (zdroj ho neposkytuje) nebo `null` (balík z doby před
důvody); výpis je uvádí řádkem `Config:` rozdělené podle důvodu.

```bash
shpd-ds raw-list
shpd-ds raw-list --json
```

#### `raw-att-check <kód> [--json] [--show=<N>]`

Modul: `imports.core` (doplněk)

```bash
shpd-ds raw-att-check oldShipard-11111111111111
shpd-ds raw-att-check oldShipard-11111111111111 --show=100
```

Úplnost příloh aktivního snímku proti jeho seznamu ([raw-layer.md](raw-layer.md)
kap. 7, #185 D28): chybějící soubor a soubor s jinou velikostí jsou nálezy,
soubor navíc jen počet. Výsledek (počty, stav `complete` / `incomplete`,
čas) uloží do evidence snímku. Kontrolní součty neověřuje. Jen čte soubory
a smí běžet souběžně se synchronizací příloh — výsledek pak platí k okamžiku
kontroly.

Exit **0** = kompletní, **1** = nálezy, **2** = zdroj nemá aktivní snímek
nebo snímek nemá seznam.

| Opce | Význam |
|------|--------|
| `--json` | Počty a první cesty každé kategorie jako JSON |
| `--show=<N>` | Kolik cest z každé kategorie vypsat (výchozí 20) |

#### `raw-lock <kód>`

Modul: `imports.core` (doplněk)

Zamkne zdroj převodu po rozhodném dni (#185 D20): další `raw-load` ho
odmítne. **Odemčení není.** Po zamčení zastav naplánovanou synchronizaci
příloh. Už zamčený zdroj je beze změny a exit 0; neznámý kód exit 1.

```bash
shpd-ds raw-lock oldShipard-11111111111111
```

#### `raw-drop <kód> [--yes] [--force]`

Modul: `imports.core` (doplněk)

```bash
shpd-ds raw-drop oldShipard-11111111111111           # vypíše plán a zeptá se
shpd-ds raw-drop oldShipard-11111111111111 --yes     # ze skriptu
```

Smaže surovou vrstvu zdroje převodu (#185 D11, task U10): všechny jeho
surové databáze i s granty a adresář `raw/<kód>/` se synchronizovanými
přílohami. Snímky přejdou do stavu `dropped`, **záznamy evidence zůstávají**
jako historie. Přílohy převzaté hardlinkem do `att/` zdroje dat smazání
přežijí. Před mazáním zastav naplánovanou synchronizaci příloh — jinak
adresář založí znovu.

Bez `--yes` se ptá; v neinteraktivním běhu bez `--yes` nic nesmaže (exit 1).
Zamčený zdroj jen s `--force`. Opakovatelné po částečném selhání. Potřebuje
admin přístup k databázi.

| Opce | Význam |
|------|--------|
| `--yes`, `-y` | Bez dotazu |
| `--force` | Smazat i zamčený zdroj |

#### `raw-source list|set|unset`

Modul: `imports.core` (doplněk)

```bash
shpd-ds raw-source list [--json]
shpd-ds raw-source set oldShipard-11111111111111 --transport=sshGateway --setting=remote=old-1
shpd-ds raw-source unset oldShipard-11111111111111
```

Párování zdroje převodu se vzdáleným zdrojem pro automatický přenos snímku
([raw-layer.md](raw-layer.md) kap. 13.3, #185 D54). Párování žije v sekci
`importSources` v `config/main.json` a **zapisuje ho jen tento příkaz** —
aplikace ho jen čte.

- **`set`** ověří kód zdroje, že druh zdroje má konektor a ten přenos
  **nabízí** (D51), že je přenos v registru `importTransports`, že parametry
  z nabídky konektoru i nastavení přenosu vyhovují (`sshGateway`: `remote`
  = alias v `/etc/shipard/ssh/config`), že zdroj není zamčený a že zdroj,
  který v evidenci ještě není, nevznikne vedle jiného otevřeného zdroje
  převodu (D75 — kontrola je **před** zápisem `main.json`). Pak zapíše
  `main.json`; zdroj převodu, který v evidenci chybí, založí. Nálezy vypíše
  všechny najednou a nic nezapíše.
- **`unset`** odebere párování. Evidence, snímky ani přílohy se nemění.
- **`list`** vypíše spárované zdroje (druh přenosu, nastavení), nabídku
  konektoru, stav zdroje převodu a problémy párování; k tomu zdroje
  evidence bez párování a položky sekce s neplatným tvarem. `--json` vrací
  `{sources: [{code, transport, settings, offers, source: {state,
  activeSnapshot} | null, problems}], invalid: {<klíč>: [problém]}}` —
  `transport` je `null` u zdroje bez párování, `offers` je `null`, když
  druh zdroje nemá konektor.

Exit 0; 1 při odmítnutí.

| Opce | Význam |
|------|--------|
| `--transport=<druh>` | Druh přenosu z nabídky konektoru (`set`) |
| `--setting=<klíč>=<hodnota>` | Nastavení přenosu, lze opakovat (`set`) |
| `--json` | Výstup jako JSON (`list`) |

#### `raw-fetch <kód> [--att] [--dry-run] [--no-maps-refresh] [--job=<id>]`

Modul: `imports.core` (doplněk)

```bash
shpd-ds raw-fetch oldShipard-11111111111111 --dry-run   # jen párování a spojení
shpd-ds raw-fetch oldShipard-11111111111111             # snímek i přílohy
shpd-ds raw-fetch oldShipard-11111111111111 --att       # jen přílohy aktivního snímku
shpd-ds raw-fetch oldShipard-11111111111111 --no-maps-refresh   # mapy nechat být
```

Stáhne a načte snímek spárovaného zdroje převodu jedním příkazem
([raw-layer.md](raw-layer.md) kap. 13.5, #185 D49): ověří párování a zámek
zdroje, zkontroluje spojení se zdrojem, nechá zdroj vyrobit balík, stáhne
ho do privátního `tmp/raw-fetch/` zdroje dat, uklidí ho na zdroji, načte ho
stejně jako [`raw-load`](#raw-load-balík---dry-run), stáhne přílohy do
`raw/<kód>/att/`, zkontroluje je proti seznamu jako `raw-att-check` a po
novém snímku obnoví mapy zdroje jako
[`import-maps-refresh`](#import-maps-refresh-kód---mapid---json) (D62).
Stažený balík se smaže vždy, i po chybě.

**Běh se zapisuje do evidence úloh** ([raw-layer.md](raw-layer.md)
kap. 13.7, D58): z konzole s původem `cli` a uživatelem systému, takže ho
ukáže tab Úlohy v detailu zdroje i stavový řádek. Pro zdroj smí běžet
nejvýš jedna úloha — běh, který by se srazil s jinou, se odmítne.
`--job=<id>` používá aplikace: příkaz převezme úlohu, kterou založila
akce **Načíst nový snímek**; když převzít nejde, končí exit 1 a nic
nestahuje. `--dry-run` se neeviduje.

Odmítne (nic se nezmění): zdroj není spárovaný nebo párování neprojde
kontrolou; zamčený zdroj; zdroj právě zpracovává jiný proces; přenos
neprojde kontrolou (nedostupný zdroj, zdroj není pro tento server povolený
— chyba řekne, co pustit na zdrojovém serveru); zdroj dat `free` a zdroj
s reálnými daty (D22). Chyba balení, stažení nebo načtení nechá
**předchozí aktivní snímek**. Chyba příloh nový snímek nevrací — dotáhne
je `--att`. Obnova map běh neshodí: zdroj bez konektoru je poznámka, chyba
obnovy varování.

Výstup: řádky průběhu s časem (i výstup baliče ze zdrojového serveru),
souhrn snímku, kontrola příloh, výsledek obnovy map a trvání kroků. Exit **0** = hotovo
a přílohy kompletní (nebo snímek seznam nemá), **1** = chyba nebo neúplné
přílohy. Bez `--att` a `--dry-run` potřebuje admin přístup k databázi
(`server.json`); přenos `sshGateway` potřebuje `ssh`, `rsync` a SSH
identitu serveru (`raw-ssh-key`).

| Opce | Význam |
|------|--------|
| `--att` | Jen stáhne a zkontroluje přílohy aktivního snímku; nový snímek nevyrobí |
| `--dry-run` | Jen ověří párování a spojení se zdrojem; nic nezapíše a na zdroji se nebalí |
| `--no-maps-refresh` | Po novém snímku mapy neobnovuje |
| `--job=<id>` | Převezme úlohu založenou aplikací (id běžící úlohy z evidence); s `--dry-run` nejde |

#### `raw-ssh-key`

Modul: `imports.core` (doplněk)

```bash
sudo shpd-ds raw-ssh-key
```

SSH klíč serveru pro automatický přenos snímků ([raw-layer.md](raw-layer.md)
kap. 13.4, #185 D55). Když klíč v `/etc/shipard/ssh/` chybí, vyrobí ho
(`ssh-keygen -t ed25519`, bez hesla, komentář `shipard@<hostname>`,
vlastník shipard-user). Vždy vypíše veřejný klíč a návod pro zdrojový
server (`shpd-raw-export key add <klient>`, klient = hostname). **Existující
klíč nikdy nepřepíše.**

Klíč je jeden pro celý server; příkaz je v `shpd-ds` jen proto, že příkazy
doplňku vidí zdroj dat, který ho má zapnutý. První běh potřebuje roota
(`/etc/shipard` je rootův), další ne. `config` a `known_hosts` vedle klíče
píše člověk — příkaz řekne, který z nich chybí.

#### `raw-remote-check <alias>`

Modul: `imports.core` (doplněk)

```bash
shpd-ds raw-remote-check old-1
```

Zavolá `hello` na bráně zdrojového serveru ([raw-layer.md](raw-layer.md)
kap. 12) a vypíše verzi protokolu, brány a baličů, jméno, pod kterým brána
tento server zná, a zdroje, které má povolené (s příznakem syntetických
dat a příloh a s konfiguračními soubory, které zdroj smí poskytnout —
`config files: …`). Pomůcka při nastavování SSH identity, ještě před párováním;
nic nemění. `<alias>` je jméno z `/etc/shipard/ssh/config`.

Exit 0; 1, když chybí část SSH identity, spojení se nepovede (s radou
u neověřeného hostitele a neznámého klíče) nebo brána mluví jiným
protokolem.

#### `import-maps-refresh <kód> [--map=<id>] [--json]`

Modul: `imports.core` (doplněk)

```bash
shpd-ds import-maps-refresh oldShipard-11111111111111
shpd-ds import-maps-refresh oldShipard-11111111111111 --map=accounts
shpd-ds import-maps-refresh oldShipard-11111111111111 --json
```

Obnova map zdroje převodu (#185 U5, [import-converter.md](import-converter.md)
§ 5): z aktivního snímku a konektoru zdroje založí mapy a jejich položky,
přepočítá statistiku použití v převáděném období a položkám bez rozhodnutí
návrh (nepoužito v období → stejný kód v cíli → založit v cíli).
**Rozhodnutí člověka nemění**; hodnota, která ve snímku chybí, zůstává
v evidenci jako nepřítomná. Celá obnova (bez `--map`) uloží i **návrhy
způsobu volitelných oblastí** od konektoru (D82) — způsob oblasti nemění.
Běží synchronně, totéž dělá akce **Obnovit mapy** na zdroji převodu.

Mapu konektoru pro oblast, kterou plán převodu zdroje dat nemá (krok
přidává modul, který je vypnutý — D125), obnova **přeskočí** a vypíše
řádek „Přeskočeno: mapa … — oblast … plán zdroje dat nemá.“; chyba to
není. `--map` takové mapy skončí jen tímto řádkem.

| Opce | Význam |
|------|--------|
| `--map=<id>` | Jen jedna mapa konektoru; návrhy způsobu oblastí se nepočítají ani nemažou |
| `--json` | Výsledek jako JSON: období, čas běhu a po mapách počty nových, aktualizovaných a zmizelých položek a rozpad podle stavu a akce; u celé obnovy i `areaModeProposals` (počet oblastí s návrhem způsobu); `skipped` = přeskočené mapy `{map, area}` |

Exit 1 se zprávou: zdroj nemá aktivní snímek, druh zdroje nemá ve zdroji dat
konektor (modul s konektorem není zapnutý), konektor nemá mapu z `--map`
nebo porušuje pravidla definic map či návrhů způsobu oblastí (pak se
nezapíše nic).

#### `import-convert <kód> [--area=<id>] [--dry-run] [--json]`

Modul: `imports.core` (doplněk)

```bash
shpd-ds import-convert oldShipard-11111111111111 --dry-run          # plán převodu všech oblastí
shpd-ds import-convert oldShipard-11111111111111                    # Převést vše
shpd-ds import-convert oldShipard-11111111111111 --area=accounts    # jedna oblast
shpd-ds import-convert oldShipard-11111111111111 --json
shpd-ds import-convert oldShipard-11111111111111 --area=documents --dry-run   # Zkontrolovat doklady
shpd-ds import-convert oldShipard-11111111111111 --area=documents             # Převést doklady
shpd-ds import-convert oldShipard-11111111111111 --area=documents --group=FV --from=2024-01-01 --limit=50
```

**Převést** z konzole (#185 D68, D72, [import-converter.md](import-converter.md)
§ 6a): srovná cílové tabulky oblastí plánu převodu s rozhodnutími položek
map — založí chybějící záznamy, aktualizuje změněné, archivuje ty, které
rozhodnutí už nechce, a obnoví z archivu ty, které chce zpět. Řádky páruje
podle původu záznamu; záznamů bez původu se nedotkne. Totéž dělají akce
**Převést** na oblasti a **Převést vše** na zdroji převodu.

Bez `--area` převede všechny oblasti ve způsobu „ze zdroje“ a „výchozí
Shipardu“ **po krocích**
v pořadí plánu: po každém kroku přepočítá stav plánu, takže hotový krok
otevře navazující a jeden běh postaví i celý zamčený plán (po přestavbě
bez fáze `convert`). Převádí i oblasti označené Hotovo — Hotovo zamyká
rozhodnutí, ne převod; konflikt takové oblasti Převést nevyřeší a výpis
poradí odemknout ji. Kroky za oblastí s nálezem zůstanou zamčené
a nepřevedou se. Každá oblast je jedna transakce: chyba validace
kteréhokoli řádku vrátí celou oblast, ostatní oblasti kroku běží dál.
Konflikt (klíč drží cizí záznam) oblast nevrací — zapíše se zbytek. Druhý
běh nad srovnaným cílem nic nezapisuje.

Oblast **Parametry zdroje dat** (`--area=parameters`, #185 D73) nemá
tabulku: Převést nastaví parametry, které ve zdroji dat nikdo nerozhodl
a zdroj je navrhuje, stejnou validovanou cestou jako Nastavení. Výpis má
tvar „nastaveno N, beze změny M“; rozhodnutý parametr s jinou hodnotou,
parametr bez návrhu a neplatný návrh jsou nálezy (exit 1).

**Výchozí data Shipardu** (#185 D84): oblast ve způsobu „výchozí Shipardu“
(`--area=accounts`, `--area=balances`) Převést naplní výchozími daty —
doplní jen chybějící řádky — a ve způsobu „ze zdroje“ i „výchozí Shipardu“
doplní systémové účty a nastaví parametry podle způsobu oblasti
(`economy.accountChartSeed`). Výpis přidá „doplněno výchozích řádků: N“,
suchý běh „výchozí řádky k doplnění: N“. Nálezy (exit 1): výchozí osnovu
nejde doplnit bez rozhodnutého druhu osnovy, parametr je rozhodnutý jinak.
Oblast ve stavu „Data z jiného způsobu“ (má záznamy převedené ze zdroje,
ale plní se jinak) se nepřevádí — srovná ji `import-rebuild`.

**Oblast záznamů** (`--area=documents`, #185 D113, D118) se převádí **jen
s `--area`** a po záznamech: konektor dodá pokyn výměnného formátu, převod
vyhodnotí odkazy a doklad uloží aplikátor v importním módu — každý ve
vlastní transakci, takže nález jednoho záznamu běh nezastaví. Běh bez
`--area` oblast záznamů jen jmenuje. `--dry-run` tu je **Zkontrolovat**:
pokyn projde aplikátorem bez zápisu do cíle a **výsledky kontroly se
uloží** (stav po záznamech, časy); převedených záznamů se kontrola
nedotkne. Výpis: řádky průběhu `[čas] hotovo / celkem` po dávkách, věta
souhrnu, počty po stavech a skupinách a prvních pět nálezů.

Běh nad oblastí záznamů je **úloha v evidenci** (druh `records`, režim
`convert` nebo `check`, [raw-layer.md](raw-layer.md) kap. 13.7): z konzole
si ji založí sám s původem `cli`, `--job` převezme úlohu založenou akcí
**Převést**, **Zkontrolovat** nebo **Převést vše**. Úloha drží zámek zdroje
převodu a píše průběh počtem záznamů; běžící úloha zdroje běh odmítne
a naopak. Úloha končí `done` i s nálezy — souhrn pak začíná „Warning:“ —
a `failed`, když běh odmítnou pravidla převodu (krok čeká na předchozí,
oblast se neplní ze zdroje, konektor záznamy nedodává) nebo spadne.

| Opce | Význam |
|------|--------|
| `--area=<id>` | Jen jedna oblast plánu (`accounts`, `bankAccounts`, `costCenters`…); oblast, kterou převést nejde, končí chybou s důvodem |
| `--dry-run` | Jen vypíše plán převodu (počty založit / aktualizovat / archivovat / obnovit / konflikty) a nic nezapíše — proto jen pro kroky otevřené teď; kroky, které otevře až převod předchozích, v něm nejsou |
| `--json` | Výsledek po oblastech jako JSON; u oblasti záznamů objekt `records` (počty po stavech a skupinách, první nálezy, čas) bez řádků průběhu. Běh bez `--area` nese `recordAreas` — oblasti záznamů, které nepřevedl |
| `--job=<id>` | Jen oblast záznamů: převezme úlohu založenou aplikací. Vždy úplný běh — s volbami níže se nekombinuje |
| `--group=<id>` | Jen oblast záznamů: jen záznamy této skupiny (druh dokladu zdroje); jde opakovat |
| `--from=<datum>`, `--to=<datum>` | Jen oblast záznamů: jen záznamy s datem v rozsahu (`YYYY-MM-DD`) |
| `--key=<klíč>` | Jen oblast záznamů: jen záznam s tímto klíčem ve zdroji; jde opakovat |
| `--limit=<N>` | Jen oblast záznamů: nejvýš tolik záznamů |

Běh zúžený volbami `--group`, `--from`, `--to`, `--key` nebo `--limit`
zapisuje výsledky jen vybraných záznamů a nehledá záznamy, které ze zdroje
zmizely — to dělá jen úplný běh.

Zdroj musí být jediný otevřený zdroj převodu zdroje dat a nesmí pro něj
běžet úloha. Exit 0 = hotovo bez nálezů, exit 1 = nález, vrácená nebo
odmítnutá oblast; u oblasti záznamů exit 1 i při jediném záznamu
s nálezem.

#### `import-scope <kód> [--choices=…] [--accounts=…] [--item-kinds=…] [--number-series=…] [--documents-from=…] [--usage-from=…] [--dry-run] [--json]`

Modul: `imports.core` (doplněk)

```bash
shpd-ds import-scope oldShipard-11111111111111                       # dnešní rozsah, důvody a způsoby oblastí
shpd-ds import-scope oldShipard-11111111111111 --choices=persons,items --accounts=standard --item-kinds=standard --usage-from=2026
shpd-ds import-scope oldShipard-11111111111111 --choices=persons,items,documents,costCenters --documents-from=2025
shpd-ds import-scope oldShipard-11111111111111 --usage-from=all       # jen jedna věc, rozsah zůstává
shpd-ds import-scope oldShipard-11111111111111 --choices=items --dry-run
shpd-ds import-scope oldShipard-11111111111111 --json
```

**Rozsah převodu** z konzole (#225 D8, [import-converter.md](import-converter.md)
§ 6a → Rozsah převodu). Bez voleb vypíše, co zdroj převádí: vybrané volby,
obě období a po krocích plánu u každé oblasti její způsob a **proč** do
rozsahu patří (`chosen` = vybraná volba, `always` = v rozsahu vždy,
`needed by …` = podklad, který potřebuje jmenovaná oblast, `out of the
scope` = nepřevádí se). Zdroj, kterému rozsah nikdo nevybral, převádí celý
plán.

S volbami rozsah nastaví nebo změní — jedinou cestou zápisu rozsahu,
službou `Areas\Scope\ScopeSetup`, v jedné transakci:

1. uloží rozsah a „používané od“; s Doklady první převáděný rok, bez
   nich ho vyprázdní,
2. nastaví způsoby oblastí: mimo rozsah „nepřevádí se“ (i hotové —
   Hotovo se sundá), nově v rozsahu „ze zdroje“, kde zdroj oblast plní,
   jinak „výchozí Shipardu“, jinak „ručně“; rozhodnutou oblast v rozsahu
   nemění,
3. obnoví mapy a přepočítá, které položky převod potřebuje.

| Opce | Význam |
|------|--------|
| `--choices=<a,b,…>` | Vybrané volby a jejich doplňky (id oblastí plánu — `persons`, `items`, `places`, `documents`; doplňky Dokladů `costCenters`, `cashDesks`, `docKinds`). Bez opce se mění dosavadní rozsah; u zdroje bez rozsahu je povinná |
| `--accounts=source\|standard` | Odkud vzít účty: starý rozvrh, nebo výchozí osnova Shipardu |
| `--item-kinds=source\|standard` | Odkud vzít druhy položek |
| `--number-series=source\|standard` | Odkud vzít číselné řady dokladů |
| `--documents-from=<rok>` | První převáděný rok dokladů (klíč roku ve zdroji). S Doklady v rozsahu povinný, dokud zdroj rok nemá |
| `--usage-from=<rok\|all>` | Od kterého roku zdroje se osoby a položky berou jako používané; `all` = celá historie. S Doklady nesmí být pozdější než první převáděný rok |
| `--dry-run` | Jen vypíše, co by se změnilo |
| `--json` | Výstup jako JSON: `choices`, `firstYear`, `convertFrom`, `usageFrom`, `areas[]` (`area`, `inScope`, `reasons`, `chosen`, `forced`, `always`, `mode`, u změny `was`), `added`, `removed`, `unlocked`, `mismatched`, `ignored`, `applied` |

Odpověď na podklad (`--accounts`, `--item-kinds`, `--number-series`) platí
pro oblast, která do rozsahu patří. **Jiná odpověď** u už rozhodnuté
oblasti je Reset oblasti: způsob se změní a Hotovo té oblasti
i navazujících kroků se sundá. Odpověď pro oblast mimo rozsah se ignoruje
a příkaz ji vyjmenuje (`ignored`).

Výpis změny říká i oblasti, které po změně **zůstanou s daty z jiného
způsobu** — oblast vyřazená z rozsahu, do které už převod zapisoval. Data
převod nemaže; srovná je [`import-rebuild`](#import-rebuild-kód---jobid---yes---no-convert).
To jde jen v režimu převodu, proto mimo něj příkaz takovou změnu
**odmítne**; přidat oblast jde vždy.

V terminálu vypíše změnu a zeptá se `[y/N]`; bez terminálu zapíše rovnou
a změnu vypíše. Exit 1 se zprávou: zdroj je zamčený, běží jeho úloha,
nemá aktivní snímek nebo konektor, volba není volbou plánu (podklad,
doplněk bez své volby), s Doklady chybí první rok, rok zdroj nemá,
„používané od“ je po prvním roce dokladů, oblast fiskálních roků je
Hotovo a rok se má změnit, nebo by změna mimo režim převodu nechala
v oblasti převedená data.

#### `import-rebuild <kód> [--job=<id>] [--yes] [--no-convert]`

Modul: `imports.core` (doplněk)

```bash
shpd-ds import-rebuild oldShipard-11111111111111               # vypíše plán a zeptá se [y/N]
shpd-ds import-rebuild oldShipard-11111111111111 --yes         # bez dotazu
shpd-ds import-rebuild oldShipard-11111111111111 --no-convert  # skončí obnovou map, cíl zůstane prázdný
```

**Přestavět z rozhodnutí** (#185 D72, #196 D146 — do té doby „Začít
znovu“; [import-converter.md](import-converter.md) § 8): smaže data
cílového zdroje dat převodu a cíl postaví znovu z rozhodnutí převodu,
která zůstávají. **Jen v režimu převodu** ([`ds-mode`](#ds-mode))
— a proto i na produkčním serveru; mimo režim končí exit 1 a úlohu
nezaloží ani nepřevezme. Režim se po získání zámku zdroje dat ověřuje
znovu (#56 D11, U8): zdroj dat, který mezitím režim převodu opustil, se
nesmaže a úloha skončí chybou. Totéž spouští akce **Přestavět z rozhodnutí** na
zdroji převodu. Kdo chce zahodit i rozhodnutí, použije
[`import-start-over`](#import-start-over-kód---jobid---yes).

1. **reset** zdroje dat (`DataSourceReset`, stejná pravidla jako
   [`ds-reset`](#ds-reset)) — zůstane, co moduly drží v `keepOnReset`:
   uživatelé, nastavení, AI a evidence převodu se snímky, mapami,
   rozhodnutími a oblastmi (způsob a zámek). Mapy všech zdrojů se označí
   jako neaktuální,
2. **`ds-upgrade`** ve stejném procesu — v režimu převodu jen schéma
   a systémové věci,
3. **obnova map** zdroje jako po novém snímku. Zdroj bez aktivního snímku
   nebo konektoru ji přeskočí s poznámkou; nepovedená obnova úlohu neshodí
   (varování v souhrnu, „Další krok“ nabídne Obnovit mapy),
4. **převod oblastí** (fáze `convert`) — totéž jako
   [`import-convert`](#import-convert-kód---areaid---dry-run---json) bez
   `--area`: z rozhodnutí oblastí znovu založí, co převod spravuje, krok za
   krokem a i v oblastech označených Hotovo. Bez obnovených map se
   přeskočí s větou v souhrnu. Nález převodu (konflikt, chyba validace)
   úlohu neshodí — souhrn ho ohlásí varováním a „Další krok“ ukáže, kde to
   vázne,
5. **převod záznamů** (fáze `records`, #185 D113) — oblasti záznamů plněné
   ze zdroje (doklady) v témže procesu, po záznamech a s průběhem počtem
   záznamů. Krok, který nálezem dřívější oblasti zůstal zavřený, nález
   záznamu ani chyba úlohu neshodí — věta v souhrnu začíná „Warning:“.

Běh je **úloha v evidenci** (druh `rebuild`, [raw-layer.md](raw-layer.md)
kap. 13.7): drží zámek zdroje převodu od převzetí po zápis výsledku, takže
souběžně nejde načíst snímek; reset a upgrade běží navíc pod zámkem upgradu
zdroje dat (cron rozpracovaný zdroj dat přeskočí). Výsledek `done` nese
souhrn (počet smazaných tabulek, výsledek obnovy map, převod po oblastech:
založeno, aktualizováno, archivováno, obnoveno, nálezy, a věta o záznamech
každé oblasti záznamů). Selhání při mazání
nebo při upgradu nechá zdroj dat **neúplný** — úloha končí `failed`
s hláškou a koncem výpisu; spusť Přestavět z rozhodnutí ještě jednou, nebo
`ds-upgrade`.

| Opce | Význam |
|------|--------|
| `--job=<id>` | Převezme úlohu založenou akcí Přestavět z rozhodnutí; bez dotazu (potvrdil ho dialog akce). Bez volby si běh založí vlastní úlohu s původem `cli` |
| `--yes`, `-y` | Přeskočí potvrzovací dotaz běhu z konzole |
| `--no-convert` | Vynechá fáze `convert` a `records` — cílové tabulky zůstanou prázdné, oblasti označené Hotovo ve stavu „Hotovo, k převedení“ a postaví je až Převést vše |

#### `import-start-over <kód> [--job=<id>] [--yes]`

Modul: `imports.core` (doplněk)

```bash
shpd-ds import-start-over oldShipard-11111111111111         # vypíše, co zahodí a smaže, a zeptá se [y/N]
shpd-ds import-start-over oldShipard-11111111111111 --yes   # bez dotazu
```

**Začít od začátku** (#196 D146–D150, [import-converter.md](import-converter.md)
§ 8): vrátí zdroj převodu do stavu hned po načtení snímku — pro toho, kdo
chce rozhodovat znovu. **Jen v režimu převodu** ([`ds-mode`](#ds-mode));
mimo režim končí exit 1 a úlohu nezaloží ani nepřevezme. Režim se po
získání zámku zdroje dat ověřuje znovu, dřív než se zahodí rozhodnutí
(#56 D11, U8). Totéž spouští
akce **Začít od začátku** na zdroji převodu.

1. **zahození rozhodnutí převodu** (fáze `discard`, `Areas\ConversionDiscard`)
   v jedné transakci: mapy zdroje s položkami a návrhy (i návrhy AI),
   způsoby, návrhy způsobu a označení Hotovo oblastí, první převáděný rok
   a parametry Nastavení z plánu převodu (klíče oblastí nastavení
   a parametry podle způsobu, jen ty s hodnotou). Zůstanou snímky
   a přílohy, párování zdroje, evidence zdrojů a historie úloh, mapy
   zamčených zdrojů a ostatní nastavení. Když zahození selže, nic se
   nesmazalo — rozhodnutí i data zůstávají,
2. **reset** zdroje dat (`DataSourceReset`, stejná pravidla jako
   [`ds-reset`](#ds-reset)) — zůstane, co moduly drží v `keepOnReset`:
   uživatelé, nastavení, AI a evidence převodu,
3. **`ds-upgrade`** ve stejném procesu — v režimu převodu jen schéma
   a systémové věci.

Obnovu map ani převod úloha nemá: po ní není zvolený první rok, takže
„Další krok“ vede na **Úvodní nastavení** a mapy se založí znovu bez
dřívějších rozhodnutí. Pořadí zahození → reset je záměr: selže-li reset
nebo upgrade, opakované Začít od začátku doběhne bez ztráty.

Běh je **úloha v evidenci** (druh `startOver`, fáze `discard`, `reset`,
`upgrade`; [raw-layer.md](raw-layer.md) kap. 13.7): drží zámek zdroje
převodu od převzetí po zápis výsledku; všechny tři fáze běží pod zámkem
upgradu zdroje dat. Výsledek `done` nese souhrn („Discarded: N map(s) with
M entries (K AI proposals), A area(s) reset, first year cleared, S setting(s)
cleared. Dropped T table(s).“). Selhání při mazání nebo při upgradu nechá
zdroj dat **neúplný** — úloha končí `failed`; spusť Začít od začátku ještě
jednou, nebo `ds-upgrade`.

| Opce | Význam |
|------|--------|
| `--job=<id>` | Převezme úlohu založenou akcí Začít od začátku; bez dotazu (potvrdil ho dialog akce). Bez volby si běh založí vlastní úlohu s původem `cli` |
| `--yes`, `-y` | Přeskočí potvrzovací dotaz běhu z konzole |

Exit 0 = úloha `done` (i s varováním o mapách nebo o převodu), exit 1 jinak — mimo režim
převodu, zamčený nebo neznámý zdroj, zdroj dat bez evidence úloh, běžící
úloha zdroje nebo selhání. Odmítnutý dotaz končí `Aborted.` a exit 0, úloha
nevznikne.

#### Příkazy modulů bez vlastní kapitoly

Příkazy, které tato reference nepopisuje samostatně — popis dává
`shpd-ds help` a `shpd-ds <příkaz> --help` ve zdroji dat s aktivním modulem:

| Příkaz | Modul |
|--------|-------|
| `alerts-run`, `alerts-prune` | `core.alerts` |
| `booking-history` | `core.exchange` |
| `registry-extract-texts` | `base.registry` |
| `bank-import-statement` | `economy.bank` |
| `vat-periods-ensure`, `vat-filing-compose`, `vat-filing-files`, `vat-filing-xml-diff` | `economy.vat` |

### Users

#### `user-create`

```bash
sudo shpd-ds user-create --login=jan --name="Jan Novák" --email=jan@example.com
printf '%s\n' "$ADMIN_PW" | sudo shpd-ds user-create --login=admin --password-stdin --name="Admin" --admin
```

Vytvoří nového uživatele v DS. **Doporučení:** heslo nezadávat — účet
vznikne bez lokálního hesla (NULL hash) a uživatel si ho nastaví sám přes
pozvánku (akce „Poslat pozvánku“ v detailu uživatele v Nastavení, nebo
`POST /_users/{id}/invite`). Heslo tak nikdy neputuje mimo pásmo. Viz
`docs/auth.md`. Když heslo zadat musíš (skript, vývojářský dashboard),
pošli ho na stdin přes `--password-stdin` — `--password` ho nechává
v argv, shell history a výpisu procesů (#103 D65).

| Opce | Význam |
|------|--------|
| `--login <login>` | **povinné** — login |
| `--password-stdin` | volitelné — heslo z **prvního řádku stdin** (konec řádku se odřízne); prázdný nebo žádný řádek = chyba, s `--password` zároveň = chyba. Formulář Nový zdroj dat ho používá vždy |
| `--password <heslo>` | volitelné — heslo na příkazové řádce (raději `--password-stdin`); bez obou účet čeká na pozvánku |
| `--name <jméno>` | **povinné** — celé jméno |
| `--email <email>` | volitelné — e-mailová adresa (pro pozvánku nutná) |
| `--admin` | volitelné — založit rovnou s administrátorskými právy (`is_admin = 1`) |
| `--if-not-exists` | volitelné — existující login není chyba (info + exit 0, pokračuje se případným propojením identity). Pro idempotentní provisioning (agent `hosting-sync`). |
| `--identity-issuer <url>` | volitelné (jen s `--identity-subject`) — po založení/nalezení uživatele zajistí řádek `core_system_user_identities` `(issuer, subject)` → user. Existující vazba na téhož uživatele = no-op; na **jiného** uživatele = chyba. Issuer se ukládá bez trailing slash. |
| `--identity-subject <sub>` | volitelné (jen s `--identity-issuer`) — OIDC subject identity |
| `--identity-provider <id>` | volitelné (default `oidc`) — hodnota sloupce `provider` identity; agent posílá `shipard-id` (shodné s `auth.providers[].id`) |

#### `user-set-admin`

```bash
sudo shpd-ds user-set-admin --login=admin
sudo shpd-ds user-set-admin --login=alice --revoke
```

Nastaví nebo odebere `is_admin` existujícímu uživateli. Admin je nutný pro
práci se systémovými tabulkami (`core_system_*`) přes API i UI — po nasazení
na existující DS je potřeba tento příkaz spustit pro adminské účty, jinak
sekce Systém v Nastavení zmizí všem.

| Opce | Význam |
|------|--------|
| `--login <login>` | **povinné** — login uživatele |
| `--revoke` | odebrat práva místo udělení |

Pojistka: `--revoke` odmítne odebrat práva poslednímu **aktivnímu** adminovi
DS (ochrana proti zamčení). Neaktivnímu adminovi lze práva odebrat vždy.

#### `user-identity-list`

```bash
shpd-ds user-identity-list
shpd-ds user-identity-list --login=jan
shpd-ds user-identity-list --json
```

Vypíše účty poskytovatelů přihlášení připojené k uživatelům zdroje dat
(#44 D10): id identity, přihlašovací jméno, poskytovatel, issuer, subject,
e-mail při připojení, kdy byl účet připojen a kdy se jím uživatel naposled
přihlásil. Id z prvního sloupce bere `user-identity-unlink`. Jen čte.

| Opce | Význam |
|------|--------|
| `--login <login>` | jen identity uživatele s tímto přihlašovacím jménem; neznámé jméno = chyba |
| `--json` | výstup jako JSON (`id`, `userId`, `login`, `provider`, `issuer`, `subject`, `emailAtLink`, `linkedAt`, `lastLoginAt`) |

#### `user-identity-unlink`

```bash
sudo shpd-ds user-identity-unlink 12
sudo shpd-ds user-identity-unlink 12 --yes
sudo shpd-ds user-identity-unlink --issuer=https://id.example.com/oidc --subject=42 --yes --json
```

Odpojí účet poskytovatele od uživatele (#44 D10, D11) — totéž co akce
**Odpojit účet** v detailu uživatele, stejnou službou (`UserIdentities`):
identita zmizí, do evidence se zapíše událost s cestou `cli` a uživatel je
**všude odhlášen**. Příkaz nejdřív vypíše, co odpojuje (uživatel,
poskytovatel, issuer, subject, e-mail, data), a zeptá se.

| Argument / opce | Význam |
|-----------------|--------|
| `<id>` | id identity z `user-identity-list` — nebo místo něj `--issuer` a `--subject` |
| `--issuer <url>`, `--subject <sub>` | účet určený issuerem a subjectem (oboje, bez `<id>`; shoda přesná) — tak odpojuje agent hostingu |
| `--via <cesta>` | cesta do evidence událostí: `cli` (výchozí) nebo `portal` (odpojení z portálu hostingu — jen účet hostingu, viz níže) |
| `--json` | strojový výsledek na stdout, vyžaduje `--yes`: `{"status": "ok"}`, `{"status": "notLinked"}` (účet připojený není — exit 0) nebo `{"status": "refused", "reason": "lastAdmin" \| "notHostingAccount"}` (exit 1) |
| `--yes`, `-y` | neptat se; bez terminálu a bez `--yes` se nic nezmění |

Pojistka: poslednímu **aktivnímu** adminovi bez hesla nejde odpojit jeho
poslední účet — nejdřív mu nastav heslo (pozvánkou) nebo připoj jiný účet.
Zamčený zdroj dat otevře `auth-emergency-login`. Odpojený účet jde znovu
připojit novou pozvánkou.

**Z portálu jen účet hostingu** (#44 D16): s `--via=portal` příkaz
odpojí jen účet, jehož issuer je přesně issuer provideru `shipard-id`
z politiky `auth` zdroje dat. Jiný issuer a zdroj dat bez tohoto provideru
končí `refused` / `notHostingAccount` a nic se nemění — u výběru
`--issuer` / `--subject` ještě před hledáním identity, takže odpověď
neprozradí, jaké účty ve zdroji dat jsou. Rozbitá sekce `auth` je chyba
bez výsledku (agent hostingu požadavek zkusí znovu). `--via=cli` odpojí
cokoli — tu má v ruce správce zdroje dat. Viz `docs/auth.md` → Identity uživatelů
a evidence připojení.

### API keys

Generické příkazy pro správu API klíčů libovolného uživatele. Pro
role-specifický bootstrap mail-routeru viz sekce níže — je samostatný
a tyto generické příkazy ho nenahrazují.

Klíč žije v `core_system_api_keys`: ukládá se jen SHA-256 hash + 12-znakový
`key_prefix` pro lookup. Plaintext token (`shpd_ak_` + 32 hex chars) se
zobrazí pouze jednou, ihned po vytvoření. Revoke nemaže row — jen nastaví
`is_active = 0`, kvůli auditu.

#### `api-key-create`

```bash
shpd-ds api-key-create --user=alice --name=import-from-old-shipard
shpd-ds api-key-create --user=alice --name=ci-bot --ip=10.0.0.5 --ip=10.0.0.6
shpd-ds api-key-create --user=5 --name=temp --expires=+30d
shpd-ds api-key-create --user=alice@example.com --name=k --expires="2026-12-31 23:59:59"
```

Vygeneruje nový API klíč pro existujícího uživatele. Plaintext token vypíše
ve výstupu — zachyť ho ihned, podruhé už k němu nemáš přístup.

| Opce | Význam |
|------|--------|
| `--user <login\|email\|id>` | **povinné** — uživatel. Ambiguous match (login a email se prolnuly) → chyba, použij `--user=<id>`. |
| `--name <text>` | **povinné** — lidsky čitelný popisek (max 100 znaků). Není unique. |
| `--ip <addr>` | volitelné, lze opakovat nebo dát comma-separated (`--ip=1.2.3.4,5.6.7.8`). Bez opce = bez IP restrikce. |
| `--expires <date>` | volitelné — datum/čas expirace. Akceptuje `YYYY-MM-DD`, `YYYY-MM-DD HH:MM:SS`, relative `+30d` / `+1y`, nebo cokoli, co umí PHP `DateTimeImmutable`. Bez opce = bez expirace. |

#### `api-key-list`

```bash
shpd-ds api-key-list                          # všichni useři, jen aktivní
shpd-ds api-key-list --user=alice             # filter per uživatel
shpd-ds api-key-list --include-inactive       # včetně revokovaných
```

Tabulkový výpis API klíčů. Plaintext se nikdy nezobrazí — jen prefix.
Allowed IPs nejsou v listu (sloupec by byl moc široký).

| Opce | Význam |
|------|--------|
| `--user <login\|email\|id>` | Filtrovat jen klíče tohoto uživatele. |
| `--include-inactive` | Zobrazit i revokované klíče (jinak filtr `is_active = 1`). |

#### `api-key-revoke`

```bash
shpd-ds api-key-revoke --id=42                # interaktivní potvrzení
shpd-ds api-key-revoke --id=42 --yes          # bez potvrzení
shpd-ds api-key-revoke --prefix=aabbccdd1122  # identifikace přes prefix
```

Deaktivuje klíč (`is_active = 0`). Idempotentní — opakované volání na už
revokovaný klíč vrátí success bez změny. Identifikace přes `--id`
(preferované) nebo `--prefix` (přesných 12 znaků); přesně jedno z těch dvou.

| Opce | Význam |
|------|--------|
| `--id <N>` | Numerické ID klíče (`core_system_api_keys.id`). |
| `--prefix <12chars>` | Prefix. Pokud sdílí prefix víc klíčů (vzácné), command vyzve k `--id`. |
| `--yes`, `-y` | Skip interaktivního potvrzení. |

### Secrets

#### `ds-secret`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds ds-secret                                      # list (výchozí akce)
sudo shpd-ds ds-secret set mail-relay.password         # skrytý dotaz v terminálu
sudo shpd-ds ds-secret set oidc-github.client-secret
cat secret.txt | sudo shpd-ds ds-secret set oidc-shipard-id.client-secret   # ze stdin (jedno koncové \n se odstraní)
```

Tajemství konfigurace zdroje dat v `secrets/` — co tajemství, to soubor
(#126 B1 U4, B2, [operations/secrets.md](operations/secrets.md) §5,
[`tasks/ds-secrets-split.md`](../tasks/ds-secrets-split.md),
[`tasks/ds-secrets-transition-end.md`](../tasks/ds-secrets-transition-end.md)).
Ruční zadání toho, co správce dřív psal do `config/main.json`: GitHub,
Google, „Shipard ID“ z `hosting-oidc-client --generate`, relay pošty.

- **`list`** — tabulka `Name | Used by | Status`: `db.password` (vždy),
  `mail-relay.password` (má-li `main.json` sekci `mail.relay`; bez
  `username` `missing (optional)`), `oidc-<id>.client-secret` pro každý
  provider z `auth.providers`. Stav souboru `present` / `missing` /
  `missing (optional)`; zůstala-li hodnota i v `main.json`, přípona
  `; main.json value ignored (run ds-upgrade)` a závěrečná poznámka
  `N secret(s) still in config/main.json — ignored; shpd-ds ds-upgrade
  moves them to secrets/ and overwrites the files.` Ostatní soubory
  v `secrets/` (`secrets.key`, klíče hostingu) jen počtem. Nikdy hodnoty
  ani délky.
- **`set <name>`** — jen `mail-relay.password` a `oidc-<id>.client-secret`
  (`id` providera `[a-z0-9-]+`; není-li provider v `main.json`, zapíše
  a varuje). Hodnota **nikdy z argumentu**: interaktivní terminál → skrytý
  dotaz, jinak se čte stdin do EOF a odstraní jedno koncové `\n`; prázdná
  hodnota = exit 1. Zápis `SecretsFileWriter` (0700 / 0600, vlastník zdroje
  dat i pod `sudo`, varování vlastnictví vypíše). Je-li totéž tajemství
  i v `main.json`, odebere ho — za běhu se ignoruje, ale příští
  `ds-upgrade` by ho přesunul přes novou hodnotu (B2 U2); nejde-li
  odebrat, exit 1 s `… it is ignored now, but the next ds-upgrade would
  move it over the new value; remove it by hand.` Výstup
  `Secret <name> written.`
- `db.password` nastavit nejde — musí sedět na uživatele databáze
  (zapisuje `ds-create`, přesouvá `ds-upgrade`).

Exit 1: není adresář zdroje dat nebo nečitelný `main.json`, neznámá akce
nebo název, `db.password`, prázdná hodnota, chyba zápisu.

#### `ds-secrets-health`

```bash
shpd-ds ds-secrets-health
```

Health check infrastruktury per-DS šifrování (`secrets/secrets.key`):
existence, práva 0600, velikost klíče, čitelnost. Žádný side-effect.
Detaily v [docs/operations/secrets.md](operations/secrets.md).

#### `ds-secrets-rotate`

```bash
sudo shpd-ds ds-secrets-rotate            # ostrá rotace
sudo shpd-ds ds-secrets-rotate --dry-run  # jen výpis, co by se přešifrovalo
```

**Před spuštěním vždy backupnout DS** (DB dump + adresář). Příkaz vygeneruje
nový `secrets.key`, projde všechny `encrypted_text` sloupce a každou hodnotu
přešifruje pomocí nového klíče. Starý klíč se po úspěšné rotaci přepíše.
Pod `sudo` dostane nový klíč vlastníka zdroje dat podle `config/main.json`,
ne `root:root` — jinak by ho PHP-FPM nepřečetl a zdroj dat by nerozšifroval
nic. Když vlastníka nastavit nejde, příkaz skončí `Refusing to rotate…`
před jakoukoli změnou (DB i klíč netknuté).

| Opce | Význam |
|------|--------|
| `--dry-run` | Vypíše, co by se přešifrovalo, ale nic nezmění |

### Mail

#### `mail-router-bootstrap`

Modul: `core.mail`

```bash
sudo shpd-ds mail-router-bootstrap
```

Idempotentně zajistí systémového uživatele `_mail_router` a výchozí
mailbox. Spouští se jednou před prvním nasazením mail integrace.

#### `mail-router-setup`

Modul: `core.mail`

```bash
sudo shpd-ds mail-router-setup
sudo shpd-ds mail-router-setup --force
sudo shpd-ds mail-router-setup --ip 203.0.113.10
sudo shpd-ds mail-router-setup --force --json
```

Vygeneruje (nebo rotuje) API klíč pro externí mail-router.

| Opce | Význam |
|------|--------|
| `--force` | Deaktivovat stávající aktivní klíč a vygenerovat nový |
| `--ip <addr>` | Omezit klíč na konkrétní zdrojovou IP |
| `--json` | Stdout = jediný JSON objekt `{"api_key": "shpd_ak_…", "user_id": N}`, chyby na stderr — strojové rozhraní pro provisioning agenta (D4) |

#### `mail-idempotency-prune`

Modul: `core.mail`

```bash
sudo shpd-ds mail-idempotency-prune
sudo shpd-ds mail-idempotency-prune --days 30
```

Odstraní idempotency klíče incoming mailů starší než TTL.

| Opce | Význam |
|------|--------|
| `--days <N>` | TTL v dnech (default: hodnota `IdempotencyStore::TTL_DAYS`) |

#### `mail-outbox-run`

Modul: `core.mailOutbound`

```bash
shpd-ds mail-outbox-run
shpd-ds mail-outbox-run --limit 10
```

Worker fronty odchozí pošty — zpracuje due `pending` zprávy (priorita
DESC, stáří ASC) a předtím vrátí do fronty `sending` zaseklé po pádu
workeru (starší 10 min). Spouští se z cronu per DS (každou minutu).
Exit SUCCESS i při selhaných zprávách (reportuje je alert check
`core.mail.outbox_health` a doctor); FAILURE jen při infra chybě.

| Opce | Význam |
|------|--------|
| `--limit <N>` | Max zpráv v jednom běhu (default 50) |

#### `mail-outbox-retry`

Modul: `core.mailOutbound`

```bash
shpd-ds mail-outbox-retry --id 42
```

Vrátí terminálně selhanou (`failed`) zprávu do fronty s vynulovaným
počítadlem pokusů. Použij po opravě transportu — viz runbook
[`docs/mail/outbound.md`](mail/outbound.md).

#### `mail-send-test`

Modul: `core.mailOutbound`

```bash
shpd-ds mail-send-test --to admin@example.com
shpd-ds mail-send-test --to admin@example.com --from ucet@firma.cz
shpd-ds mail-send-test --to admin@example.com --to druhy@example.com --cc kopie@example.com
```

Smoke test transportu: synchronně odešle testovací zprávu (zapíše se do
outboxu) a vypíše stav, použitý transport, trvání a SMTP odpověď. Exit
podle výsledku. Bez `--from` se použije settings klíč `mail.defaultFrom`.

Na serveru se zapnutou pojistkou odchozí pošty
([mail/outbound.md](mail/outbound.md) § Pojistka) přibude řádek `Safety:`
— `redirected to <adresa>`, nebo `held by mail safety — nothing was sent`
(transport `safety:<režim>`, stav `sent`, exit 0). Zpráva pak na `--to`
nedorazí; pro test skutečného doručení musí být adresa povolená
(`allowlist`) nebo cílem přesměrování.

| Opce | Význam |
|------|--------|
| `--to <addr>` | Příjemce (povinné); lze opakovat — všechny adresy jdou do „Komu“ jedné zprávy |
| `--cc <addr>` | Kopie; lze opakovat |
| `--from <addr>` | From adresa — rozhoduje o transportu (sender vs. relay) |
| `--subject <s>` | Předmět (default `Shipard mail-send-test`) |

### AI

Výchozí AI připojení `default`, řádky AI funkcí a výchozí profil analýzy
pošty zakládá `ds-upgrade` sám (bezpodmínečně, i pod `skipProvisioning`).
Jediný ruční krok při zřízení zdroje dat je klíč připojení:

#### `ai-backend-set-key`

Modul: `core.ai`

```bash
sudo shpd-ds ai-backend-set-key                       # klíč zadáš skrytě na výzvu
sudo shpd-ds ai-backend-set-key --backend=second      # jiné než výchozí připojení
echo "$KEY" | sudo shpd-ds ai-backend-set-key         # ze STDIN (skripty)
sudo shpd-ds ai-backend-set-key --api-key=sk-xxx      # jen pro provisioning agenta
```

Nastaví (nebo rotuje) API klíč AI připojení (`core_ai_backends`) — platí
pro všechny AI funkce, které připojení používají (analýza pošty, chat,
shrnutí dashboardu, obsahové štítky; model a ladění se nastavují
u AI funkcí, `docs/ai.md` §5.3). Bez `--api-key` se klíč čte skrytým
vstupem z terminálu, nebo ze STDIN pipe; neinteraktivní běh bez klíče
končí chybou. Klíč se před uložením zašifruje přes `DsSecretCipher`
a připojení se aktivuje. `--base-url` směruje připojení na AI gateway
hostingu (D5/D6) — klíčem je pak gateway token `shpd_gw_…`; prázdná
hodnota (`--base-url ''`) vrací připojení na přímé Anthropic API.

| Opce | Význam |
|------|--------|
| `--backend <kód>` | Kód připojení (default `default`) |
| `--api-key <klíč>` | Klíč v argumentu — pro provisioning agenta hostingu (`HostingSyncRunner`), kde argv nejde přes shell; ručně dej přednost skrytému vstupu |
| `--base-url <url>` | Base URL API (AI gateway); prázdný řetězec = přímé Anthropic |

`ai-analyzer-set-key` je alias z doby externího analyzeru (zrušen #85
D20–D21) — jedno vydání funguje s upozorněním na stderr. Příkazy
`ai-analyzer-bootstrap` a `ai-analyzer-setup` zanikly; uživatele
`_ai_analyzer` `ds-upgrade` deaktivuje (`[DEACTIVATE]`, viz výše).

#### `ai-test`

Modul: `core.ai`

```bash
sudo shpd-ds ai-test                                  # všechny AI funkce
sudo shpd-ds ai-test --function mail.extraction       # jedna funkce
sudo shpd-ds ai-test --json                           # strojově: jeden JSON objekt
```

Test AI funkcí (#85 D52, `docs/ai.md` §5.7): pro jednu nebo všechny
deklarované funkce provede rozhodnutí resolveru a pošle modelu minimální
požadavek („Reply with OK.“, strop 64 tokenů, bez teploty a nástrojů,
thinking vypnutý, kde ho model umí vypnout, effort `low`). Vypíše řádek
`OK` s připojením, modelem, časem, tokeny, cenou z katalogu
a `stop_reason`, nebo `FAIL` se stejnou větou jako v detailu funkce
v Nastavení (`core.ai.texts` v jazyce zdroje dat): chyba nastavení (bez
volání modelu), nedešifrovatelný klíč, chyba API podle druhu (401 neplatný
klíč, 404 model na platformě není, vyčerpaný limit útraty…). Exit 0, když
všechny funkce prošly, jinak 1; FAILURE i bez compiled configu
(`ds-upgrade`). **Stojí peníze** (zlomky centu na funkci) a na hostovaném
zdroji dat jde přes gateway do společného limitu — jen ručně, nikdy
z cronu.

| Opce | Význam |
|------|--------|
| `--function <id>` | Jen tato funkce (`mail.extraction`, `chat.default`, …); neznámé id = FAIL |
| `--json` | Stdout = jediný JSON objekt `{ok, functions: [{id, ok, connection, connectionOrigin, model, elapsedMs, inputTokens, outputTokens, costUsd, stopReason, reply}]}`, u selhání `{id, ok: false, code, error, …}`; lidské řádky jdou na stderr. `connectionOrigin` = původ připojení (`override` / `function` / `default` / `server` — serverové připojení pro vývoj, #103 D40; `connection` je pak `server`) |

#### `ai-eval`

Modul: `core.exchange`

```bash
cd /opt/shipard/data-sources/<id>
shpd-ds ai-eval /cesta/k/repu/tests/datasets/cz/vat-payer --variant /cesta/k/repu/tests/eval/variants/baseline.jsonc
shpd-ds ai-eval … --variant … --only 0101,0902 --yes              # jen dvě buňky, bez dotazu
shpd-ds ai-eval … --variant … --limit 3 --repeat 3 --save-raw /tmp/eval-raw
shpd-ds ai-eval … --variant … --yes --json > /tmp/run.json       # soubor výsledků i na stdout
shpd-ds ai-eval … --variant … --estimate --json                  # jen preflight a odhad, nic nespustí
shpd-ds ai-eval … --variant … --yes --max-cost 0.5 --progress-file /tmp/progress.jsonl   # strop útraty, průběh pro úlohu dashboardu
```

Evaluace AI analýzy nad datovou sadou (#103 F4, `docs/test-corpus.md`
§ 18, `tasks/testing-phase4.md` D34–D41): zprávy sady projdou analýzou
**nanečisto** (`AnalysisComputation` — stejný pipeline jako ostrá analýza,
bez claimu, zápisu a změny stavu zprávy) a výstup se porovná po polích
s `canonicalJson` ideální analýzy ze souborů sady (porovnávač v režimu
evaluace: `match` / `matchNormalized` / `missing` / `extra` / `wrong`,
řádky po pozicích, výjimky štítků řádků podle `rowIndex`). Zpráva s ISDOC
(jak ji rozpozná produkce) jde jako v produkci cestou **`isdoc`** —
import ISDOC → canonical + obohacení štítků **bez AI extrakce** (cena jen
štítky, model `isdoc`), pole, která ISDOC nenese, mají stav `notCarried`
mimo shodu i odchylky; ostatní zprávy cestou `ai` (#103 D76). Výsledek jde do `tests/eval/<název sady>/<datum>-<varianta>[-n].json`
(`shpd.eval.run.v1`: sada s hashem obsahu, git commit, varianta
rozepsaná na skutečné hodnoty, metriky vč. rozpadu po cestách `byPath`,
per zpráva cesta `path` a jen odchylky).

**Preflight** (exit 2, nic se nemění): server jen v režimu `development`;
země sady = země zdroje dat a schémata; zprávy zdroje dat jsou přesně
zprávy sady; **žádný doklad** ze sady není použitý a **žádné pravidlo
IČO → štítek** (historie řádků a pravidla by pokryly štítky dřív než AI
— zdroj dat po `dataset-verify` se přeseeduje); profil varianty je
aktivní; volání `mail.extraction` s přepsáním varianty jde sestavit.

**Odhad a potvrzení:** před během vypíše počet volání (zprávy × opakování),
model, připojení a odhad ceny (z posledního běhu nad sadou se **stejným
skutečným modelem** extrakce, bez ohledu na variantu a hash, vč. ceny
štítků — F6b D56; jinak z tokenů na doklad posledního běhu nad sadou
s modelem téže řady — první číslo v ID katalogu — × ceník plánovaného
modelu; jinak z ceníku katalogu a typické velikosti dokladu; zprávy podoby
PDF + ISDOC se počítají jen za štítky — řádek „Z toho N volání cestou
ISDOC“, v JSON `estimate.aiCalls` / `isdocCalls` / `isdocPerCall`). S `--estimate`
příkaz po odhadu skončí (exit 0, s `--json` objekt `{ok, set, variant, calls,
model, tagsModel, estimate, …}` na stdout) — nic nespustí ani nezapíše;
s `--json` jde při odmítnutí preflightem na stdout i `{ok: false, problems}`.
Bez `--yes`
se ptá jen na skutečném terminálu (STDIN je TTY); bez něj — `-n`,
přesměrovaný nebo prázdný vstup (`< /dev/null`, roura) — končí bez dotazu
exit 2, útrata je vědomý krok. Odpověď N na terminálu = `Aborted.`,
exit 0. **Stojí peníze.**

| Opce | Význam |
|------|--------|
| `<path>` | Složka sady (s `expected/`) nebo `.zip` |
| `--variant <soubor>` | **povinné** — varianta `shpd.eval.variant.v1` (`tests/eval/variants/baseline.jsonc`): profil pošty, šablona promptu ze souboru, přepsání volání (`connection` = kód připojení nebo `server`, model, thinking, effort, maxTokens), přepsání funkce `exchange.contentTags` |
| `--only <seznam>` | Jen tyto doklady: čísla buněk (`0101`), stemy, varianty korpusu (`eu-goods`) nebo messageId, čárkami |
| `--limit <n>` | Nejvýš tolik zpráv (po `--only`) |
| `--repeat <n>` | Každou zprávu tolikrát (výchozí 1): metriky jako průměr a rozpětí, stabilita polí (D41) |
| `--save-raw <adresář>` | Syrové výstupy modelu `<messageId>-<n>.txt` mimo repo |
| `--out <adresář>` | Složka výsledků místo `tests/eval/<název sady>/` v repu |
| `-y, --yes` | Bez potvrzení odhadu |
| `--json` | Soubor výsledků (+ `file`) jako jediný JSON objekt na stdout, lidské řádky na stderr |
| `--estimate` | Jen preflight a odhad (s `--json` objekt na stdout), nic nespustí ani nezapíše (F6b D61) |
| `--max-cost <USD>` | Strop útraty: po jeho dosažení (extrakce + štítky) další volání nezačne; běh se uloží jako neúplný (`stoppedBy: maxCost`, `plannedCalls`) |
| `--progress-file <soubor>` | Průběh jako JSON řádky `started` / `call` / `finished` / `error` (úloha dashboardu, `docs/test-corpus.md` § 18) |

Exit 0 = běh doběhl (i se špatnými výsledky — ty jsou měření), 1 = některé
volání selhalo infrastrukturně (`ai_error`, `config_error`, `internal`),
2 = preflight nebo vstup, 130 = zrušeno. Selhání jednoho volání (síť,
parser, nevalidní canonical) je výsledek zprávy, ne pád. **SIGTERM / SIGINT**
(Ctrl-C, zrušení úlohy z dashboardu): další volání modelu nezačne — ani
opakování po přechodné chybě — rozběhnuté doběhne a běh se uloží se
`stoppedBy: cancelled` (bez jediného hotového volání bez souboru).
Výstup nikdy přes `| head` (SIGPIPE) — `--json > soubor`.

#### `ai-eval-compare`

Modul: `core.mail`

```bash
shpd-ds ai-eval-compare tests/eval/cz-vat-payer/2026-10-15-baseline.json tests/eval/cz-vat-payer/2026-10-20-sonnet55.json
shpd-ds ai-eval-compare A.json B.json --json
```

Dva soubory výsledků `ai-eval` vedle sebe (#103 D38): metriky s rozdílem
B − A a směrem (`lepší` / `horší`; u ceny, času a selhání je lepší nižší
hodnota), rozdíl menší nebo rovný největšímu rozpětí opakování některého
z běhů označený **v rámci šumu** (jen má-li některý běh `--repeat > 1`),
pole zlepšená / zhoršená (uzel projekce, počet volání s odchylkou A→B),
jiný výběr zpráv (`--only` / `--limit`) jako varování.

**Běhy s různým počtem opakování** (× 1 proti × 3, D41) jsou souměřitelné
jen na jedno opakování: součty přes volání (`calls.*`, `tokens.input`
/ `.output`, `cost.usd`, `time.ms`, počty polí `fields.*.n|missing|extra|wrong`)
se dělí počtem opakování — pak sedí i k rozpětí, které je per opakování;
podíly (`fields.*.hit`, `documents.*`) a hodnoty na doklad
(`cost.perDocument`, `tokens.*PerDocument`, `time.perDocumentMs`) už průměr
jsou. Stejně se dělí počet volání s odchylkou per uzel; za zlepšení
/ zhoršení pole platí rozdíl aspoň **0,5 volání na opakování** (při × 1
každý rozdíl, při × 3 aspoň dvě volání ze tří — jediné odlišné volání
z opakovaného běhu není změna). Příklad nad `2026-10-15-baseline.json`
(× 1) a `2026-10-15-sonnet-5-5.json` (× 3): `supplier.contact.web`
16 → 48 volání je 16 → 16 na opakování, beze změny; `dates.taxPointDate`
4 → 1 zlepšené; `vat.reverseCharge` 0 → 1,7 zhoršené.

Běhy nad různými sadami (hash obsahu `mail/` + `expected/`) odmítne
(exit 2). Nic nevolá ani nezapisuje; běží i mimo adresář zdroje dat.
`--json` = porovnání jako JSON (`set`, `runs`, `metrics[{key, a, b, delta,
noise, withinNoise, better, perRepetition}]` — `perRepetition: true`
u součtů přepočtených na opakování, `fields{basis: "perRepetition",
threshold, improved[{node, a, b, delta}], worsened[…]}` s počty na
opakování, `sameSelection`, `samePrompt`, `sameSchema` — shoda otisku promptu
a výstupního schématu profilu, `null` když ho starší záznam nenese; rozdíl
je i v lidském výpisu).

#### `ai-profile-reload`

Modul: `core.mail`

```bash
sudo shpd-ds ai-profile-reload
sudo shpd-ds ai-profile-reload --profile=mail-classifier
sudo shpd-ds ai-profile-reload --dry-run
```

Načte AI profil z JSONC šablony do DB. Běžný upgrade (šablona s novější
`prompt_version`) probíhá automaticky v rámci `ds-upgrade` — manuální
příkaz slouží pro `--force` (downgrade / přepis stejné verze), `--dry-run`
a `--template-path` scénáře. Bez `--force` odmítne stejnou nebo nižší verzi
šablony; nikdy nepřepisuje admin pole (`name`, `is_default`, `is_active`,
`backend`).

S profilem se přepisuje i `output_schema` — schéma, proti kterému se
validuje výstup modelu (větev dokladu je papírová podoba schématu dokladu,
`docs/exchange-format.md` § 5). Protože se synchronizace řídí verzí,
**změna schématu profilu vyžaduje novou `prompt_version`** (#166 D65,
hlídá `ProfileSchemaDriftTest`). Profil přežije i `ds-reset`
(`keepOnReset`) — mění ho jen `ds-upgrade` a tento příkaz.

| Opce | Význam |
|------|--------|
| `--profile <kód>` | Očekávaný profil — musí odpovídat `profile_id` šablony (default: kód ze šablony) |
| `--template-path <cesta>` | Override cesty k JSONC šabloně |
| `--force` | Přepsat i při stejné či nižší verzi šablony (downgrade) |
| `--dry-run` | Jen ukázat, co by se změnilo |

#### `mail-analysis-reap`

Modul: `core.mail`

```bash
sudo shpd-ds mail-analysis-reap
```

Uvolní vypršené AI analysis claims (zaseknutí workeři) a re-queueuje
postižené zprávy. Zprávu, které za poslední hodinu vypršel claim potřetí,
do fronty nevrací: přepne ji na **Analýza selhala** a zapíše selhaný běh
(`ai_error`, „analysis did not finish 3 times within an hour (claim
expired)“) — strop pro pády, které PHP nezachytí (#85 D26); takový řádek
výpis označí. Bezpečné spouštět opakovaně (např. z cronu).

#### `mail-preprocess`

Modul: `core.mail`

```bash
sudo shpd-ds mail-preprocess --message 1234          # vykoná uložený plán zprávy
sudo shpd-ds mail-preprocess --message 1234 --force  # re-match pravidel + přegenerování
sudo shpd-ds mail-preprocess --sweep                 # záchrana zaseknutých (cron, minute slot)
```

Runner technického předzpracování došlé zprávy (`modules/core/mail/docs/preprocess.md`).
`--message` claimne zprávu ve stavu Čeká (10 → 20) a vykoná **plán uložený
při intake** — změna pravidel po přijetí plán nemění; zpráva, která není
ve stavu 10, skončí tiše (`Skipped`). Primárně ho spouští intake detached
spawnem, ručně se hodí při ladění. Selhání akce není chyba příkazu — zpráva
skončí ve stavu Hotovo s chybami (40) a projde do AI fronty.

| Opce | Význam |
|------|--------|
| `--message <id>` | Id zprávy (`core_mail_incoming_messages.id`) |
| `--force` | Re-match dle **aktuálních** potvrzených pravidel, smazání dříve vygenerovaných příloh (dle provenance) a přegenerování. Funguje i na stavech 0/30/40 — ladění nového pravidla nad starou zprávou. Odmítne zprávu s aktivním AI claimem (`analysis_state=20`) |
| `--sweep` | Rescue: stav 10 starší než 5 min (spawn selhal) a stav 20 starší než 15 min (proces umřel) → zpět na 10 + spawn; po 3 pokusech stav 40. Exit 0 i bez nálezu |

#### `mail-analyze`

Modul: `core.mail`

```bash
sudo shpd-ds mail-analyze --message 1234   # AI analýza jedné zprávy ve frontě
sudo shpd-ds mail-analyze --sweep          # runnery pro frontu bez claimu (cron, minute slot)
```

Runner AI analýzy došlé zprávy v procesu (`modules/core/mail/docs/ai-analysis.md`
§ Analýza v procesu, #85 D9). `--message` vezme slot souběhu, ověří, že je
zpráva ve frontě (stav Ve frontě, mimo Archiv a Koš, po předzpracování,
schránka s AI, bez claimu), claimne ji (10 → 20), připraví přílohy
a prompt, zavolá model a zapíše výsledek (20 → 30) nebo selhání (20 → 10 /
70). Po dokončení zprávy **dobírá frontu** (#85 D25): drží slot a bere
další zprávy, nejstarší první, každou nejvýš jednou za proces; po
10 minutách od startu novou nezačne, uvolní slot a pro první zbývající
spustí nástupce. Primárně ho spouští příjem, nahrání, konec
předzpracování a reanalýza detached spawnem; ručně se hodí při ladění.
Selhaná analýza **není** chyba příkazu — FAILURE jen špatné volání
a chyby infrastruktury (kterákoli zpráva `crashed`).

| Opce | Význam |
|------|--------|
| `--message <id>` | Id první zprávy (`core_mail_incoming_messages.id`). Bez volného slotu skončí bez zápisu; mimo frontu nebo po claimu jiným runnerem pokračuje další zprávou z fronty; bez nastaveného backendu / klíče skončí hned (jedno varování). Výpis: řádek per zpráva a souhrn (počty, důvod konce, nástupce) |
| `--sweep` | Záchrana: zprávy ve frontě bez aktivního claimu → spawn runneru, nejvýš tolik, kolik je volných slotů; bez použitelného backendu nic (jedno varování). Exit 0 i bez nálezu |

Limit souběhu per server `ai.analysis.maxConcurrent` v `server.json`
(sekci čte modul `core.mail`, `MailAnalysisServerConfig`; výchozí 2,
`0` = analýza pošty na tomto serveru vypnutá), sloty = `flock` na `/opt/shipard/run/ai-analysis-<n>.lock`;
viz [operations/production.md](operations/production.md) § 10. Běh zvedne
`memory_limit` na 512 MB, je-li nižší (přílohy v base64 a v těle požadavku).

#### `mail-target-backfill`

Modul: `core.mail`

```bash
sudo shpd-ds mail-target-backfill --dry-run   # jen počty + ukázka titulků
sudo shpd-ds mail-target-backfill             # ostrý běh
sudo shpd-ds mail-target-backfill --limit 500 # po částech
```

Doplní partnera (`partner_person`, `partner_name`) a titulek (`ai_title`)
u došlých zpráv **navázaných na doklad** — z hlavičky toho dokladu
(`tasks/mail-import-partner-title.md`). Řeší historii, kterou nepokryje
ani AI, ani ISDOC: zprávy naimportované ze starého Shipardu (do AI fronty
nikdy nevstoupí), zprávy aplikované přes Použít před zavedením partnera
zprávy a zprávy, jejichž doklad se doimportoval později.

Zapisuje **jen do prázdných sloupců**, takže ručně vybraného partnera ani
titulek od AI nepřepíše a druhý běh hlásí `updated = 0`. Jednorázový —
nepatří do cronu. Exit 0 i bez nálezu.

| Opce | Význam |
|------|--------|
| `--dry-run` | Nic nezapíše, vypíše počty a prvních 10 změn k namátkové kontrole |
| `--limit <N>` | Zpracovat nejvýš N zpráv (0 = bez limitu, default) |
| `--batch <N>` | Kolik řádků načíst jedním dotazem (default 500) — tabulka má na produkci 100k+ řádků, stránkuje se keysetem přes `id` |

Souhrn: `scanned` (prohlédnuté zprávy), `updated` (doplněné), `skipped`
(cíl mimo doklady nebo doklad, který v DS není), `unchanged` (nebylo co
doplnit).

### Hosting

Příkazy pro DS s modulem `hosting.core` (centrální správa DS —
`docs/hosting.md`). Spouštějí se z adresáře **hosting DS**.

#### `hosting-oidc-init`

Modul: `hosting.core`

```bash
sudo shpd-ds hosting-oidc-init
```

Vygeneruje privátní klíč OIDC OP (`secrets/oidc-op.key`, RS256) a vypíše
kid. Další krok: nastavit issuer v Nastavení → Hosting
(`hosting.oidc.issuer`).

#### `hosting-oidc-client`

Modul: `hosting.core`

```bash
sudo shpd-ds hosting-oidc-client --ds abcd-efgh-ijkl-mnop --redirect-uri https://firma.example.com/api/v1/_auth/oidc/callback --generate
```

Registrace/aktualizace OIDC klienta OP: nastaví `oidc_client_secret`
(šifrovaný přes Document hook) a `oidc_redirect_uri` na řádku
`hosting_core_data_sources`. `--generate` vytiskne secret **jednou** —
patří do `auth.providers` klientského DS. Alternativa `--secret <s>`
uloží dodanou hodnotu. Fáze 2: pro nové DS z portálu tohle dělá
`HostingDataSourceDocument::beforeSave` + agent automaticky.

| Opce | Význam |
|------|--------|
| `--ds <ds-id>` | **povinné** — klientský DS (ds_id) |
| `--redirect-uri <url>` | registrovaná redirect URI (exact match) |
| `--secret <s>` / `--generate` | uložit dodaný secret / vygenerovat a vytisknout jednou |

#### `hosting-server-key`

Modul: `hosting.core`

```bash
sudo shpd-ds hosting-server-key --server 3 --generate
sudo shpd-ds hosting-server-key --server 3 --revoke
```

API klíč serveru pro provisioning endpointy `/_hosting/server/*` (D3).
`--generate` vytvoří token `shpd_hk_…`, na řádek `hosting_core_servers`
uloží jen prefix + SHA-256 hash a token vytiskne **jednou** — patří do
`hosting.apiKey` v server.json DS serveru. `--revoke` klíč zneplatní
(server se okamžitě odpojí).

| Opce | Význam |
|------|--------|
| `--server <ndx>` | **povinné** — id řádku serveru (`hosting_core_servers.id`) |
| `--generate` / `--revoke` | právě jedna z opcí |

#### `hosting-router-key`

Modul: `hosting.core`

```bash
sudo shpd-ds hosting-router-key --router 1 --generate
sudo shpd-ds hosting-router-key --router 1 --revoke
```

API klíč mail-routeru pro lookup endpoint `/_hosting/mail/lookup` (D4) —
zrcadlo `hosting-server-key` nad `hosting_core_mail_routers`.
`--generate` vytvoří token `shpd_hk_…`, uloží jen prefix + SHA-256 hash
a token vytiskne **jednou** — patří do `lookup_sync.api_key`
v config.yaml na mail-router stroji. `--revoke` klíč zneplatní (router
jede dál na stale lookup).

| Opce | Význam |
|------|--------|
| `--router <ndx>` | **povinné** — id řádku routeru (`hosting_core_mail_routers.id`) |
| `--generate` / `--revoke` | právě jedna z opcí |

#### `hosting-address-keys`

Modul: `hosting.core`

```bash
sudo shpd-ds hosting-address-keys check [--json]
sudo shpd-ds hosting-address-keys rebuild [--dry-run]
```

Registr adresních klíčů (`hosting_core_address_keys`, #191 D29,
`docs/hosting.md` §5.3c) je odvozený z tabulek vlastníků (`ds_id`
a `web_id` zdrojů dat mimo koš, rezervovaná jména, klíče doplňků přes
`hostingAddressKeyOwners`). `check` porovná registr s tím, co vlastníci
hlásí: chybějící, osiřelé (i celý vlastník vypnutého doplňku), jiný
vlastník, jiný druh; exit 1 při rozdílu. `rebuild` chybějící doplní
a osiřelé smaže; dva vlastníci, kteří chtějí týž klíč, jsou konflikt —
vypíše se a nic se nezapíše. Běžný důvod: vypnutý nebo znovu zapnutý
doplněk `hosting.legacy`.

| Opce | Význam |
|------|--------|
| `--json` | `check`: výsledek jako JSON (`clean`, `missing`, `orphaned`, `wrongOwner`, `wrongKind`, `conflicts`) |
| `--dry-run` | `rebuild`: jen vypíše, co by změnil |

#### `hosting-legacy-import`

Modul: `hosting.legacy` (doplněk)

```bash
sudo shpd-ds hosting-legacy-import export.json --dry-run
sudo shpd-ds hosting-legacy-import export.json [--json]
```

Import starých zdrojů dat (#191 D22, `docs/hosting.md` §5.3c → Import)
ze souboru formátu `shpd.hosting.dataSourcesImport.v1`. Celý soubor se
ověří dřív, než se cokoli zapíše (tvar, systém z cfgItem
`hosting.legacy.systems`, duplicitní `sourceId`, kolize adresních klíčů
v souboru i s registrem, adresa `https://`, e-mail); jakákoli chyba =
nic se nezapíše, výpis nese cestu (`dataSources.12.url`) a exit 1.
Nový řádek vzniká v Konceptu, existující (podle `system` + `sourceId`)
se aktualizuje a stav si nechá, řádek v koši se přeskočí, řádky systému
mimo soubor se jen vypíší. `webId` mimo pravidla jde mezi aliasy
s varováním. Výpis nese jen `sourceId`, sloupce a nálezy — jména
a e-maily správců ne. Soubor nese jména a e-maily, patří jen do
hostingu s reálnými daty; na zdroji dat `free` jen smyšlený.

| Opce | Význam |
|------|--------|
| `--dry-run` | ověření a plán bez zápisu |
| `--json` | výsledek jako JSON (`ok`, `counts`, `created`, `updated`, `trashSkipped`, `missing`, `warnings`, `errors`) |

#### `hosting-legacy-mail-keys`

Modul: `hosting.legacy` (doplněk)

```bash
sudo shpd-ds hosting-legacy-mail-keys generate [--system=oldShipard]
sudo shpd-ds hosting-legacy-mail-keys export --output=/opt/shipard/data-sources/<id>/tmp/mail-key-hashes.json [--system=…] [--all]
sudo shpd-ds hosting-legacy-mail-keys confirm receipt-srv1.json receipt-srv2.json
sudo shpd-ds hosting-legacy-mail-keys status [--json]
```

Poštovní klíče starých zdrojů dat (#191 D23, D25, `docs/hosting.md`
§5.3c → Poštovní klíče), jen pro systémy s `mail` v cfgItem
`hosting.legacy.systems`. `generate` vyrobí řádkům V pořádku bez klíče
klíč `shpd_mr_` + 64 hex a uloží ho šifrovaně — klíč se nikam
nevypisuje. `export` zapíše hashe (`sha256:<hex>`, formát
`shpd.hosting.mailKeyHashes.v1`) klíčů, které ještě nejsou nasazené
(`--all` všech), do souboru s právy 0600 (v adresáři zdroje dat
s jeho vlastníkem); při více systémech s poštou je `--system` povinný.
`confirm` přečte potvrzení serverů (`shpd.hosting.mailKeyReceipt.v1`)
a řádkům se shodným hashem nastaví `mail_key_deployed_at`; nesouhlasný
hash a neznámé `sourceId` vypíše. `status` vypíše, čí poštu by router
odmítl (Koncept, bez klíče, klíč nenasazený) — exit 1, když takový řádek
existuje; pouští se **před** přidáním domény starého systému na router
(`docs/operations/mail-router.md` § 8).

| Opce | Význam |
|------|--------|
| `--system <id>` | `generate` / `export`: jen tento systém |
| `--output <soubor>` | `export`: **povinné** — cílový soubor hashů |
| `--all` | `export`: i už nasazené klíče |
| `--json` | `status`: výsledek jako JSON (`counts`, `blocking`) |

#### `hosting-ai-gw-init`

Modul: `hosting.core`

```bash
sudo shpd-ds hosting-ai-gw-init --set-key    # klíč z promptu (skrytý vstup) / STDIN
sudo shpd-ds hosting-ai-gw-init --status     # existence + mtime + práva, nikdy obsah
echo "sk-ant-…" | sudo shpd-ds hosting-ai-gw-init --set-key   # non-TTY pipe
```

Klíč organizace pro AI gateway (D5) — `secrets/ai-gw-anthropic.key`
(0600, vzor `hosting-oidc-init`). Klíč se čte z promptu/STDIN, **nikdy
z argv** (shell history). Opakovaný `--set-key` = rotace (gateway čte
soubor per-request).

| Opce | Význam |
|------|--------|
| `--set-key` / `--status` | právě jedna z opcí |

#### `hosting-ai-token`

Modul: `hosting.core`

```bash
sudo shpd-ds hosting-ai-token --ds 7 --generate [--note "backfill vlm9"]
sudo shpd-ds hosting-ai-token --revoke 3
```

Gateway token DS pro AI gateway `/_hosting/ai-gw/v1/messages` (D5).
`--generate` vytvoří token `shpd_gw_…`, na řádek `hosting_core_ai_tokens`
uloží prefix + SHA-256 hash + šifrovaný plaintext (queue payload)
a token vytiskne **jednou** — patří do `ai-backend-set-key --api-key`
na klientském DS. Určeno pro ruční backfill existujících DS; nové
požadavky mintuje queue payload sám. `--revoke` nastaví `active = 0`
(gateway token okamžitě odmítá, 401).

| Opce | Význam |
|------|--------|
| `--ds <ndx>` | id řádku DS (`hosting_core_data_sources.id`) — povinné pro `--generate` |
| `--generate` / `--revoke <ndx>` | právě jedna z opcí; revoke bere id řádku tokenu |
| `--note <text>` | volitelná poznámka na řádek tokenu |

#### `hosting-stats`

```bash
shpd-ds hosting-stats             # lidsky čitelný výpis počtů
shpd-ds hosting-stats --json      # {"alerts": N|null, "mail": N|null}
```

Read-only agregát „kolik čeho čeká" pro hosting (D7) — počty se
sémantikou karet dashboard feedu, ale laciné COUNTy bez per-user
kontextu: `alerts` = aktivní alerty, `mail` = extrahované doklady
ve stavech 10/20/30 (bez `doc_type = 'other'`) + zprávy s trvale
selhanou AI analýzou mimo Archiv/Koš. Chybějící tabulky modulu →
`null` (modul na DS není aktivní). Jen SELECTy, nic nezapisuje.

S `--json` je stdout jediný JSON objekt — strojové rozhraní pro
stats krok agenta `hosting-sync`; hosting snapshoty upsertuje do
`hosting_core_ds_stats` a portál z nich kreslí badge „k řešení".

| Opce | Význam |
|------|--------|
| `--json` | Stdout = jediný JSON objekt (chyby jdou na stderr). |

#### `hosting-identities`

```bash
shpd-ds hosting-identities           # lidsky čitelný výpis
shpd-ds hosting-identities --json    # {"issuer": "…"|null, "users": [{"sub": "42", "role": "admin"}]}
```

Snímek identit hostingu ve zdroji dat (#44 D12) — kdo se sem přihlásí
účtem poskytovatele `shipard-id`: `issuer` z politiky přihlášení zdroje
dat (`null` = zdroj dat poskytovatele nemá) a za každého **aktivního
ne-systémového** uživatele s účtem tohoto issueru jeho `sub` a role
(`admin` podle `is_admin`, jinak `member`). Jméno, login ani e-mail
výstup nenese. Jen čte; běží na **každém** zdroji dat, ne na hostingu.

S `--json` je stdout jediný JSON objekt — strojové rozhraní kroku
identit agenta `hosting-sync`; hosting podle snímku přepíše vazby
portálu (`docs/hosting.md` §5.2 krok 4). Neplatná politika přihlášení =
chyba bez výstupu, agent zdroj dat vynechá (prázdný snímek by vazby
smazal).

| Opce | Význam |
|------|--------|
| `--json` | Stdout = jediný JSON objekt (chyby jdou na stderr). |

### Dataset

Přenosné datové sady (`shpd.dataset.v1`) — složka nebo zip s obsahem DS
ve výměnných formátech. Formát sady, manifest a mail formát popisuje
`docs/datasets.md`; zadání a rozhodnutí `tasks/dataset-phase1.md` (#40).

#### `dataset-dump`

```bash
sudo shpd-ds dataset-dump /tmp/web-demo
sudo shpd-ds dataset-dump /tmp/web-demo --zip --force
sudo shpd-ds dataset-dump /tmp/web-demo --name=web-demo --title="Demo webu" --description="…"
```

Vyexportuje **celý DS** (všechny záznamy mimo koš, `docState != 90`) do
složky sady: `setup/` (číselníky, které reset neobnoví), `persons/`,
`items/`, `docs/`, `registry/`, `mail/`, sekce modulů aktivních ve zdroji
dat (kasy doplňku Maloobchodní kasa v `posRegisters/`, #224)
+ `manifest.jsonc`. Manifest nese `addons` — doplňky, jejichž sekce mají
v sadě aspoň jeden záznam. Soubory se
jmenují `NNNN-<slug>.jsonc` v deterministickém pořadí (přirozené klíče,
ne interní id), přílohy záznamu leží v sidecar složce `NNNN-<slug>.files/`.
Sekce modulů, které na DS nejsou aktivní, se vynechají. Věci, které formát
nenese (řádkový partner účetního dokladu, vlastní účet bez kódu…), příkaz
vypíše jako `warning:` — exit code zůstává 0.

| Opce | Význam |
|------|--------|
| `<dir>` | Cílová složka; musí být prázdná nebo neexistovat |
| `--zip[=cesta]` | Zabalit i do zipu (bez hodnoty `<dir>.zip`) |
| `-f, --force` | Přepsat obsah existující sady ve složce (maže jen manifest a známé sekce) |
| `--name` | Identifikátor sady `[a-z0-9][a-z0-9._-]*` (default: slug názvu složky) |
| `--title` | Titulek (default: název DS) |
| `--description` | Popis sady |

#### `dataset-seed`

```bash
sudo shpd-ds dataset-seed /tmp/web-demo
sudo shpd-ds dataset-seed /tmp/web-demo.zip -y
sudo shpd-ds dataset-seed /tmp/web-demo --no-reset
```

Naplní DS obsahem sady. **Na produkčním serveru jen zkušební zdroj dat
a zdroj dat v převodu** (#56 D13, U20): režim příkaz ověří pod zámkem
zdroje dat dřív, než se zeptá nebo cokoli zapíše — i s `--no-reset` —,
a zámek drží do konce nahrání. Ostrý zdroj dat odmítne beze změny. Na
vývojovém serveru se nic nemění. Výchozí režim **resetuje DS** (delegace na
`ds-reset`) a poté importuje sekce v pořadí setup →
fiskální roky → účetní položky → persons → items → docs → registry → mail.
Osoby, položky a doklady jdou přes standardní appliery (čísla dokladů se
zachovávají, doklady ve stavu V pořádku se zaúčtují), dokumenty spisovny
a zprávy se zapisují přímo přes Document hooky; přílohy do `att/`, analýzy
zpráv jako snapshot (žádné volání AI). Vazby zpráva ↔ doklad se obnoví
podle čísla dokladu. Fiskální roky se založí pro roky, do kterých spadají
data sady; účetní položky z nabídky osnovy jen když o ně manifest žádá
(`provision.accountingItems`, `docs/datasets.md` §1 a §3). Platební
terminály ze `setup/` se nahrávají až po osobách (odkazují na
provozovatele) a sekce modulů — kasy — až za všemi sekcemi jádra.

**Doplňky sady (#224 U2, U3):** manifest smí polem `addons` říct, které
doplňky sada potřebuje. Zdroji dat třídy `free` je příkaz **zapne sám** —
po potvrzení a před resetem voláním `ds-module enable <id> --no-upgrade`
ve stejném procesu (stejná pravidla, politika modulů serveru i evidence
změn jako z konzole; schéma založí `ds-upgrade` uvnitř resetu, s
`--no-reset` běží zapnutí i s upgradem). Zdroj dat `realCopy` bez doplňku
příkaz odmítne už v preflightu a vypíše, čím doplněk zapnout — moduly
kopie reálných dat sada sama nemění. Doplněk, který zapnout nejde
(neznámý, nepovolený politikou, bez modulu jádra, zdroj dat bez resetu),
je chyba preflightu; stejně tak soubory sekce doplňku, o který manifest
nežádá a zdroj dat ho nemá.

**Třída dat (#126 D7, D11):** před dotazem příkaz vypíše `Data class: free`
nebo `Data class: realCopy — <účel | no purpose set>`; u kopie reálných dat
dotaz s resetem uvede `… — a REAL COPY (purpose: …) …`. Po **úspěšném**
resetu nastaví zdroji dat třídu `free` s původem `dataset-seed <název
sady>` a účelem z titulku sady, jen když zdroj dat účel nemá (U2) —
atomicky přes `MainConfigFile::patch`, vlastník souboru zůstává zdroji dat.
Přechod `realCopy` → `free` tu interaktivní potvrzení nechce (U4): reset
reálná data odstranil dřív, než se třída mění; platí v obou režimech
serveru (zkušební zdroj dat na produkci). Selže-li reset, třída se
nemění — data jsou původní.

**Která sada ve zdroji dat je (#103 F6b D59):** po úspěšném seedu zapíše
do `main.json` pole `dataset` `{name, hash, seededAt}` — `hash` je hash
obsahu sady (`mail/` + `expected/`, týž jako v souboru výsledků `ai-eval`),
takže vývojářský dashboard pozná zastaralou sadu. Starý záznam se maže už
na začátku resetu (po pádu seedu `main.json` netvrdí aktuální sadu);
`--no-reset` záznam odebere (zdroj dat už není čistá kopie jedné sady) —
souhrn `Dataset: <sada> (<hash>)` nebo `Dataset: not recorded`. Na třídu
dat ani `origin` nesahá; čte ho `shpd-server ds-list --json`. Zdroje dat
seedované před F6b pole nemají — stačí je přeseedovat.
Souhrn vypíše `Data class: free (origin: …)`
a ve vývoji stav serverového AI jako `ds-create` (`Server AI: on (free data
source)` / `off (no server AI key …)`). `--no-reset` třídu ani účel nemění.
Dřívější `provision.serverAi` v manifestu zaniklo (D9) — je to neznámý klíč
a chyba manifestu.

Před jakoukoli změnou proběhne **preflight** — manifest, země sady vs.
země DS (`country` v manifestu), každý soubor proti schématu
a validátorům, přítomnost příloh. Chyba preflightu = nic se nesmaže.
Čerstvý DS hned po `ds-create` (bez schématu) si příkaz nejdřív
upgraduje sám. Na konci souhrn per sekce (ok / failed / skipped)
a porovnání s `counts` z manifestu; jakákoli chyba záznamu = nenulový
exit code.

| Opce | Význam |
|------|--------|
| `<path>` | Složka sady nebo `.zip` |
| `--no-reset` | Nemazat DS — doplnit sadu do existujícího obsahu (osoby/položky `mergeAdd`, duplicitní číslo dokladu nebo kód zprávy = chyba záznamu); třída dat se nemění |
| `-y, --yes` | Bez potvrzení |

> Manifest s `dateMode` jiným než `fixed` seed odmítne („not implemented“ —
> relativní datování je mimo rozsah fáze 1).

#### `dataset-verify`

```bash
shpd-ds dataset-verify /cesta/k/repu/tests/datasets/cz/vat-payer
shpd-ds dataset-verify /cesta/k/repu/tests/datasets/cz/vat-payer --no-apply
shpd-ds dataset-verify /cesta/k/repu/tests/datasets/cz/vat-payer --json
shpd-ds dataset-verify /cesta/k/repu/tests/datasets/cz/vat-payer --no-apply --write-ledger-snapshot=/tmp/general-ledger.json
```

Ověření zaúčtování a DPH nad zdrojem dat naseedovaným datovou sadou
s očekáváními (`expected/`, #103 F3, `docs/test-corpus.md` § 17): použije
všechny otevřené návrhy zpráv sady jako doklady **V pořádku** (jádro
Použít, `MessageProposalApplier`; doklad v cizí měně dostane kurz
z lístků sady — sekce `exchangeRates/`, #121 D6) a spustí šest kontrol
nad všemi doklady sady, i z dřívějšího běhu — druhý běh dá stejný
výsledek: věrnost apply (export dokladu ≟ návrh na polích papírové
projekce), položky a účty (Použít nezaložilo položku, řádky mají položku
s účtem a štítkem, deník bez chyb), přiznání DPH a kontrolní hlášení
proti nezávislému očekávání per období, náklady dokladů (deník třída 5
bez zaokrouhlení, v domácí měně), kurzy dokladů v cizí měně (účetní datum
a kurz ≟ `expected/exchange-rates.json`, kurz resolveru k témuž datu
≟ totéž; #103 D79) a hlavní kniha proti schválenému snímku.

**Preflight** (nic se nemění, exit 2): server mimo `production`, země sady
= země zdroje dat a schémata sady (`DatasetPreflight`), každá zpráva ve
zdroji dat je ze sady a každý doklad vznikl ze zprávy sady. Zdroj dat
s jakýmikoli jinými daty příkaz nepustí, žádný `--force`.

Výstup: per kontrola `ok` / `rozdíl` (seznam rozdílů) / `přeskočeno`
(důvod) a souhrn; `--json` tentýž obsah strojově. Exit `0` vše v pořádku
(přeskočené nevadí), `1` rozdíl nebo selhání apply, `2` chyba vstupu
nebo odmítnutý preflight. Selhání apply jedné zprávy je výsledek, ne pád.

| Opce | Význam |
|------|--------|
| `<path>` | Složka sady (s `expected/`) nebo `.zip` |
| `--no-apply` | Jen kontroly — návrhy nepoužívat |
| `--json` | Report jako JSON na stdout |
| `--write-ledger-snapshot=<soubor>` | Zapsat aktuální hlavní knihu (`ReportResult` JSON) a vypsat obraty po účtech; kontrola deníku pak končí „přeskočeno“ — snímek schvaluje člověk a commituje do `tests/corpus/<země>/profiles/<profil>/approved/` |

#### `dataset-e2e`

```bash
shpd-ds dataset-e2e /cesta/k/repu/tests/datasets/cz/non-payer
shpd-ds dataset-e2e /cesta/k/repu/tests/datasets/cz/non-payer --json
shpd-ds dataset-e2e /cesta/k/repu/tests/datasets/cz/non-payer --no-reseed --output-dir /tmp/e2e-non-payer
shpd-ds dataset-e2e /cesta/k/repu/tests/datasets/cz/non-payer --base-url http://10.0.0.5
shpd-ds dataset-e2e /cesta/k/repu/demo/datasets/prodejna       # průchod kasy (sekce modulu)
```

Proklikání datové sady v prohlížeči jako účetní (#103 F7a, D91–D96,
`docs/test-corpus.md` § 19): zdroj dat přeseeduje (`dataset-seed --yes`),
založí vyhrazeného uživatele `e2e` (administrátor, systémový, bez hesla;
přeseedování ho zachová) a krátkodobou session, token zapíše jen do
souboru `storageState` (0600) v adresáři běhu, spustí Playwright Test
(`tests/e2e/`: dashboard → Zkontrolovat → nerozhodnuté reference
Vytvořit → Vystavit a uzavřít → toast, karty v pořadí serveru), session
zneplatní a soubor smaže (i při chybě a SIGTERM), spustí `dataset-verify
--no-apply` a vydá report. Stejný příkaz spouští úloha vývojářského
dashboardu (**Proklikat** v panelu sady).

**Sada bez zpráv pošty** (#224 U18–U24) jde **průchodem sekce modulu**,
když nese soubory sekce, která průchod nabízí — dnes demo sada `prodejna`
a průchod kasy (`tests/e2e/pos-walkthrough.spec.mjs`: 15 kroků nad
miniaplikací Kasa — dlaždice, hledání, čtečka, úhrada hotově i kartou,
ztracená odpověď úhrady, zrušení, dnešní prodeje, druhá kasa, tablet
a telefon). Místo karet report nese kroky `pos:<krok>` a místo
`dataset-verify` **ověření sekce na serveru** — prodejky, jejich částky,
řádky, zaúčtování a prodeje kasy proti tomu, co průchod v prohlížeči
udělal. Sada bez zpráv a bez takové sekce se odmítne v preflightu.
Zdroj dat musí mít doplněk sady zapnutý (přeseedování ho volnému zdroji
dat zapne samo). Podrobně `docs/test-corpus.md` § 19 → Průchod sekce
modulu.

**Preflight** (nic se nemění, exit 2): režim `development`, třída zdroje
dat `free`, sada ze seznamu sad v checkoutu, `node` v systémovém `PATH`,
`tests/e2e/node_modules`, Chromium Playwrightu pod uživatelem, který
příkaz spouští, **lokální host** `--base-url` (IP literál nebo jméno,
jehož všechny adresy jsou loopback či vlastní rozhraní serveru — token
session nesmí odejít jinam, #103 D97; ověřená adresa se připíchne curl
i Chromiu) a dosažitelnost API `<base-url>/<ds-id>/api/v1/_app/info`
(jméno, které aplikace nezná — bez záznamu v `/etc/shipard/domains.json`
— odmítne jako `UNKNOWN_HOST`; bez mapy domén jde jen IP). Chybějící
Node, závislosti nebo prohlížeč: postup v [`dev/dev-daily.md`](dev/dev-daily.md)
§ 5 (*Nástroje pro proklikání, videa a testovací kolo*), jedním příkazem
`bash scripts/dev-bootstrap.sh --with-testing`.

Výstup: karty použité / selhané (id karty, krok, důvod, cesta reference,
trace), chyby prohlížeče, odpovědi API ≥ 400, souhrn kontrol
`dataset-verify`, cesty k HTML reportu a trace souborům, stav `ok` /
`failed`; `--json` tentýž obsah jako jeden JSON na stdout (lidské řádky
na stderr). Exit `0` jen při `ok`, `1` nálezy (selhaná karta, chyba
prohlížeče, 5xx, kontrola jiná než `ok`), `2` odmítnutý preflight, `130`
zrušeno (SIGTERM: Playwright dostane SIGINT, session se uklidí).

| Opce | Význam |
|------|--------|
| `<path>` | Složka sady (s `expected/`) nebo `.zip` — musí být sada z checkoutu |
| `--no-reseed` | Bez přeseedování (jen ladění; zdroj dat musí tutéž sadu držet) — druhý běh bez karet skončí nesouladem počtu; u průchodu kasy ohlásí prodejky z dřívějšího běhu jako prodejky navíc |
| `--base-url <url>` | Origin aplikace, výchozí `http://127.0.0.1`; jen IP nebo jméno tohoto serveru (D97), jinak exit 2; adresa aplikace = `<url>/<ds-id>/app/` |
| `--output-dir <adresář>` | Adresář běhu (`walkthrough.json`, `report.json`, `playwright-report/`, `traces/`, `storageState` jen po dobu běhu); výchozí nový adresář v systémovém temp, cesta je ve výstupu |
| `--json` | Report jako JSON na stdout |
| `--progress-file <soubor>` | JSON řádky průběhu `started` / `step` / `card` / `finished` / `error` (úloha dashboardu) |

#### `video-run`

```bash
shpd-ds video-run s1-prijata-faktura
shpd-ds video-run s1-prijata-faktura --verb build --json
shpd-ds video-run /cesta/k/repu/demo/scenarios/s1-prijata-faktura.jsonc --anchor 2027-01-20
shpd-ds video-run s1-prijata-faktura --base-url http://10.0.0.5 --progress-file /tmp/video.jsonl
```

Video ze scénáře nad demo sadou (#103 F7b, D119–D129,
`docs/test-corpus.md` § 20): demo sadu scénáře (`dataset` v JSONC)
sestaví generátorem s **kotvou = dnešek** do mezipaměti
`/opt/shipard/run/video-datasets/<sada>/<kotva>/` (druhý běh téhož dne
sadu nestaví; změna příběhu nebo generátoru ji přestaví; starší kotvy
sady se mažou), zdroj dat přeseeduje (`dataset-seed --yes`), založí
vyhrazeného uživatele `video` (administrátor, systémový, bez hesla) a
krátkodobou session jen v souboru `storageState` (0600, soukromý
adresář), spustí video-runner (`tools/video-runner/`) jako podproces
s pevným časem v prohlížeči (kotva + `clockTime` scénáře v jeho časové
zóně, výchozí 09:30) a jazykem podle `locale` scénáře, session zneplatní
a soubor smaže (i při chybě a SIGTERM). `--verb check` = průchod bez
záznamu; `--verb build` = `record` + `compose`, hotové video
`/opt/shipard/run/videos/<id>/<id>.mp4` s `meta.json` (sada, kotva,
commit, čas, délka, velikost) — jedna verze na scénář, nové natočení
přepíše předchozí; výsledek posledního ověření v `check.json`. Stejný
příkaz spouští úloha vývojářského dashboardu (oddíl **Videa**, akce
**Ověřit** / **Natočit**, úloha `video`).

**Preflight** (nic se nemění, exit 2): režim `development`, zdroj dat
třídy `free` (vyhrazený zdroj dat pro videa sady má účel `videa —
<sada>`; čerstvý zdroj dat z `ds-create` potřebuje `ds-upgrade`, jinak
API odpoví 500), scénář z `demo/scenarios/` platný (`dataset`
z `demo/datasets/` druhu demo s příběhem v `demo/datasets/stories/`),
Gotenberg v `server.json` (`render.url`; před stavbou sady i `/health`),
`node`, `ffmpeg` a `python3` v systémovém `PATH`,
`tools/video-runner/node_modules` a Chromium Playwrightu **runneru** pod
uživatelem, který příkaz spouští, **lokální host** `--base-url` (D97)
a dosažitelnost API `<base-url>/<ds-id>/api/v1/_app/info`. Chybějící
`ffmpeg`, závislosti runneru nebo prohlížeč: postup
v [`dev/dev-daily.md`](dev/dev-daily.md) § 5 (*Nástroje pro proklikání,
videa a testovací kolo*), jedním příkazem `bash scripts/dev-bootstrap.sh
--with-testing`.

Výstup: scénář, sada, kotva, pevný čas, kroky s exit kódy a časy
(`build` i „z mezipaměti“, `reseed`, `check` nebo `record` + `compose`),
výsledek runneru (`result.json`: stav, u selhání krok a selektor), u
`build` cesta, délka a velikost videa; `--json` tentýž obsah jako jeden
JSON na stdout (lidské řádky na stderr). Exit `0` jen při `ok`, `1`
nálezy (scénář nesedí, sada nebo seed selhaly, video nevzniklo), `2`
odmítnutý preflight, `130` zrušeno (SIGTERM: generátor dostane SIGTERM,
runner SIGINT, session se uklidí, nic rozepsaného se nepovýší).

| Opce | Význam |
|------|--------|
| `<scenario>` | Id scénáře (`demo/scenarios/<id>.jsonc`), nebo cesta k souboru v tomto adresáři |
| `--verb check\|build` | `check` = průchod bez záznamu (výchozí), `build` = natočit a složit video |
| `--anchor YYYY-MM-DD` | Kotva sady; výchozí dnešek (podle času serveru, UTC) — jiný den jen pro ladění (kotva v jiném fiskálním roce zakládá roky při seedu) |
| `--base-url <url>` | Origin aplikace, výchozí `http://127.0.0.1`; jen IP nebo jméno tohoto serveru (D97), jinak exit 2 |
| `--json` | Report jako JSON na stdout |
| `--progress-file <soubor>` | JSON řádky průběhu `started` / `step` (`build` / `reseed` / `check` / `record` / `compose`) / `finished` / `error` (úloha dashboardu) |

---

## Pomocné skripty

### `scripts/dev-update.sh`

```bash
bash scripts/dev-update.sh
```

Po `git pull` synchronizuje vývojové prostředí — `composer install`,
`npm install`, `npm run build`; má-li projekt `tests/e2e/` nebo
`tools/video-runner/` svůj `node_modules` (nástroje pro testování
z [`dev/dev-daily.md`](dev/dev-daily.md) § 5, `dev-bootstrap.sh
--with-testing`), přidá i `npm install` a `… cli.js install chromium` pod
aktuálním uživatelem; bez `node_modules` krok tiše přeskočí (#146 D3).
Systémové knihovny Chromia (root) neřeší — ozve se preflight. Číslování
kroků `[n/N]` počítá jen ty, které poběží. Všechny kroky jsou idempotentní;
pokud se nic nezměnilo, projdou během pár sekund. Skript lze spustit
z libovolného CWD (sám si dohledá repo root).

Na konci připomene, co sám neudělá (nevolá `sudo`): `ds-upgrade-all` po
změně tabulek nebo cfgItems a — když `shpd-server cron-install --check`
selže — `sudo shpd-server cron-install`; u chybějícího cron souboru
s větou, že první instalace vypne cron existujícím zdrojům dat a vypíše je
(#115 D6, U2). Připomínku potlačí proměnná `SHPD_DEV_UPDATE_NO_CRON_HINT=1`
(nastavuje ji `dev-bootstrap.sh`, který cron instaluje sám o dva kroky dál).
Stejně připomene `sudo shpd-server dev-https`, když `shpd-server dev-https
--check` selže — certifikát pro IP chybí, expiruje nebo nenese adresu
stroje, nebo je zastaralý site soubor https vstupů (#183 U3). Bez sekce
`devAccess` kontrola projde a nic se nevypíše.

Pro automatizaci přes git hooks:

```bash
git config core.hooksPath .githooks
```

Po této jednorázové konfiguraci se `dev-update.sh` spustí automaticky
po `git pull`, `git pull --rebase` a `git checkout <branch>`.

Celou aktualizaci včetně stažení `stable` a `ds-upgrade-all` dělá
`shpd-server dev-update` (v dashboardu tlačítko **Aktualizovat** ve štítku
zastaralosti) — skript volá jako krok 3 s `SHPD_DEV_UPDATE_NO_CRON_HINT=1`
a cron zkontroluje sám; hooky při svém merge vypíná, aby skript neběžel
dvakrát.

### `scripts/install-packages.sh`

```bash
sudo bash scripts/install-packages.sh --mode=development
sudo bash scripts/install-packages.sh --mode=production
```

Jednorázová idempotentní instalace systémových balíčků (musí běžet jako root).
Podporované systémy jsou **Ubuntu 24.04 a 26.04 LTS** — na jiné verzi skript
skončí chybou dřív, než cokoli nainstaluje.

- PHP 8.5 (cli, fpm, mysql, xml, mbstring, curl, zip, intl) — na 24.04 z PPA
  `ondrej/php`, na 26.04 ze systémových repozitářů
- MariaDB, nginx
- `cron` a `logrotate` (na minimálních obrazech chybí); služba `cron`
  zapnutá a spuštěná (#115 D6)
- composer, git, unzip
- Node.js 24 (LTS, z NodeSource) — už nainstalovaný Node ≥ 22 se ponechá

Dále zařídí:

- Detekci **shipard usera** (development → `$SUDO_USER`, production → systémový `shipard`)
- Vytvoření `/opt/shipard/` (data root) a `/etc/shipard/` (config root) s ownership
  dle [permission kontraktu](operations/permissions.md)
- Symlink `/opt/shipard/shpd` → tento repo clone (kvůli nginx root path)
- Konfiguraci samostatného **PHP-FPM poolu `shipard`** běžícího pod shipard userem
  (`/etc/php/8.5/fpm/pool.d/shipard.conf` + restart php-fpm)
- Aktivaci nginx site `shipard.conf` (existující `development.conf`/`production.conf`
  se uloží jako `.disabled-TIMESTAMP`)
- Symlinky `/usr/bin/shpd-server` a `/usr/bin/shpd-ds` — utility volatelné odkudkoliv
- Pravidlo rotace logů `/etc/logrotate.d/shipard` podle [`logging.md`](logging.md)
  (vlastník v řádku `create` = shipard user daného režimu), **jen když soubor
  neexistuje** — ruční úpravu správce nepřepíše; ověří `logrotate -d`

Cron soubor `/etc/cron.d/shipard` skript nezapisuje — to dělá
`shpd-server cron-install` (`dev-bootstrap.sh`, nebo ručně).

Po instalaci spusť `shpd-server doctor` pro ověření kontraktu.

| Opce | Význam |
|------|--------|
| `--mode <development\|production>` | Operační režim. Default: interaktivní volba. |

Skript běží s neinteraktivním apt (`DEBIAN_FRONTEND=noninteractive`,
`NEEDRESTART_MODE=a`) — nezastaví se na dialogu.

### `scripts/dev-bootstrap.sh`

```bash
bash scripts/dev-bootstrap.sh [volby]
curl -fsSL https://raw.githubusercontent.com/shipard/shipard/stable/scripts/dev-bootstrap.sh | bash
curl -fsSL … | bash -s -- --with-ssh --ssh-pubkey-file <cesta>
```

Vývojové prostředí jedním příkazem — skládá za sebe kroky z [`dev/linux-install.md`](dev/linux-install.md):
checkout → `install-packages.sh --mode=development` → `dev-update.sh` →
`server-init` → `cron-install` → `dev-https` → `git config core.hooksPath .githooks` →
volitelné části (`--with-render`, `--with-testing`, `--with-ssh`) →
`shpd-server doctor` → souhrn s adresou dashboardu. Návod pro macOS
(Multipass, cloud-init `scripts/multipass/shipard-dev.yaml`) a Windows (WSL):
[`dev/local-dev.md`](dev/local-dev.md).

- Běží **pod běžným uživatelem**, `sudo` volá sám (jako root skončí chybou —
  vývojář se určuje ze `$SUDO_USER`). Heslo chce jednou na začátku.
- **Idempotentní.** Existující checkout nechá být (žádný `git pull`),
  `server-init` na hotovém serveru nic nemění, `cron-install` existující
  soubor jen ověří.
- **První instalace cronu** na stroji vypne periodické úlohy všem
  existujícím zdrojům dat a vypíše je (#115 D10) — výpis zůstává v průběhu
  vidět, závěrečné shrnutí odkáže na `shpd-server ds-cron`. Volání
  `dev-update.sh` z bootstrapu má připomínku o cronu potlačenou
  (`SHPD_DEV_UPDATE_NO_CRON_HINT=1`).
- Každé selhání končí nenulovým kódem a pojmenuje krok, ve kterém nastalo.
- Podporované systémy jako u `install-packages.sh`; navíc vyžaduje běžící
  systemd (WSL 2).

| Opce | Význam |
|------|--------|
| `--with-render` | Render služba dle [`operations/render-service.md`](operations/render-service.md): unit `shpd-render`, čekání na `/health`, klíč `render` do `/etc/shipard/server.json` (ostatní klíče beze změny, existující `render` se nepřepisuje). |
| `--with-testing` | Nástroje pro proklikání, videa a testovací kolo (#146 D3): `ffmpeg` přes apt, `npm ci` v `tests/e2e` a `tools/video-runner`, systémové knihovny Chromia přes `sudo` lokálním CLI Playwrightu s explicitním `node` (ne `npx`), Chromium Playwrightu pod vývojářem pro oba projekty; zahrnuje `--with-render`. Idempotentní, kroky = [`dev/dev-daily.md`](dev/dev-daily.md) § 5. |
| `--with-ssh` | `openssh-server` pro `remote-dev-bridge`: drop-in `/etc/ssh/sshd_config.d/shipard-dev.conf`, port 2222, přihlášení jen klíčem. Mimo WSL zůstávají vedle 2222 i porty, na kterých sshd naslouchal dosud. Když se nastavení neuplatní (jiný soubor zapíná hesla dřív), drop-in se odstraní a skript skončí chybou. |
| `--ssh-pubkey-file <cesta>` | Veřejný klíč, který se připojí do `~/.ssh/authorized_keys` (bez duplicit). Povinný s `--with-ssh`, pokud je `authorized_keys` prázdný. |
| `--branch <větev>` | Větev pro nový checkout. Default `stable`. |
| `--dir <cesta>` | Adresář checkoutu. Default `~/sw/shpd`; při spuštění z checkoutu ten checkout. |

### `scripts/raw-pack/raw-pack-mysql.py`

```bash
./raw-pack-mysql.py --defaults-file ~/.raw-pack.cnf --database shop \
    --source-kind oldShipard --source-id 11111111111111 \
    --profile profile.json --attachments-dir /var/www/shop/att --out /var/tmp/raw-package
```

Balič surové vrstvy pro zdroje na MariaDB / MySQL (#185 D17, D21, D28,
[raw-layer.md](raw-layer.md) kap. 4). Běží na **zdrojovém serveru**, kde
Nový Shipard není — jen Python 3 se standardní knihovnou, klient databáze
a `mariadb-dump` / `mysqldump`; stačí zkopírovat adresář `scripts/raw-pack/`.
Vyrobí balík `shpd.raw.package.v1` (`manifest.json`, `database.sql.gz`,
`attachments.tsv`) pro `shpd-ds raw-load`: jen `BASE TABLE` minus profil,
bez `USE` a `CREATE DATABASE`, s kontrolou řádku `-- Dump completed`
(přerušený dump = chyba a balík se smaže). Přílohy nekopíruje — zapíše jen
jejich seznam, a to až po dumpu. Sloupce s tajemstvím z profilu
(`redactColumns`, D39) zapíše do manifestu — jen ty, které v dumpu jsou,
ostatní přeskočí s varováním — a upozorní na sloupce, které podle názvu
vypadají jako tajemství a v profilu chybí. Z dumpu je nemaže, vymaže je až
`raw-load`. Postup celého snímku včetně pravidel pro
`rsync` příloh je v [`scripts/raw-pack/README.md`](../scripts/raw-pack/README.md).

| Opce | Význam |
|------|--------|
| `--defaults-file <soubor>` | Option file s přístupem k databázi, práva 0600 — heslo nikdy v argumentu ani v prostředí |
| `--database <název>` | Dumpovaná databáze |
| `--source-kind`, `--source-id` | Druh a ID zdroje; dohromady kód `<kind>-<id>` |
| `--source-name`, `--source-version` | Nepovinný název a verze zdroje |
| `--profile <soubor.json>` | Které tabulky vynechat (`excludeTables`, `excludeTablePatterns` jako SQL `LIKE`) a které sloupce nesou tajemství (`redactColumns`: tabulka → sloupce); ukázka `profile.example.json` |
| `--attachments-dir <adresář>` | Kořen příloh — do balíku jde jen seznam (cesta, velikost) |
| `--out <adresář>` | Adresář balíku, nesmí existovat |
| `--synthetic` | Vygenerovaná testovací data (balík pak smí i do zdroje dat `free`) |
| `--version` | Vypíše `<verze> <formát balíku>` a skončí s 0 |

Exit `0` balík hotový, `1` chyba, `2` špatné argumenty. Testy:
`cd scripts/raw-pack && python3 -m unittest discover -s tests`.

### `scripts/raw-pack/shpd-raw-export.py`

```bash
./shpd-raw-export.py init --user=shpd
./shpd-raw-export.py source set oldShipard-11111111111111 --engine=mysql \
    --database=shop --db-user=raw_reader --attachments-dir=/var/www/shop/att < heslo.txt
./shpd-raw-export.py allow oldShipard-11111111111111 shpd-dev-1
./shpd-raw-export.py key add shpd-dev-1 < shpd-dev-1.pub
./shpd-raw-export.py check
```

Brána surové vrstvy pro automatický přenos snímku (#185 D49, D52, D53,
[raw-layer.md](raw-layer.md) kap. 12); jejím klientem je
[`shpd-ds raw-fetch`](#raw-fetch-kód---att---dry-run---no-maps-refresh---jobid). Běží na **zdrojovém serveru** vedle
baliče — Python 3.8+ se standardní knihovnou, `rsync` a `rrsync`. Klíč
serveru Nového Shipardu nedostane shell: řádek v `authorized_keys`
(`restrict`, `command=`) ho pustí jen do režimu `serve`, který umí `hello`,
`pack <kód>` (profil baliče na stdin), stažení balíku nebo příloh přes
`rrsync -ro` a `clean`. Zdroje (databáze, kořen příloh) a povolení per
klient drží registr `/etc/shipard/raw-export/registry.json`, přístup
k databázi option file `cnf/<kód>.cnf`. Hesla a klíče se čtou jen ze
stdin. Instalace, práva a to, co klient smí, jsou v
[`scripts/raw-pack/README.md`](../scripts/raw-pack/README.md).

| Příkaz | Význam |
|--------|--------|
| `init --user=<uživatel> [--spool-dir=<cesta>]` | Konfigurační adresář, prázdný registr, `cnf/` a spool; opakované spuštění zdroje nechá |
| `source set <kód> --engine=mysql --database=<db> --db-user=<účet> [--db-host] [--attachments-dir] [--name] [--version] [--synthetic]` | Založí nebo přepíše zdroj; heslo k databázi ze stdin |
| `source rm <kód>` | Smaže zdroj, option file i balíky ve spoolu |
| `allow <kód> <klient>`, `deny <kód> <klient>` | Povolení klienta, idempotentně |
| `list [--json]` | Zdroje a povolení klienti, bez přístupu k databázi |
| `key add <klient>`, `key rm <klient>` | Řádek klienta v `authorized_keys` uživatele brány; klíč ze stdin |
| `check` | Nástroje, práva, klíče a zdroje; exit `0` v pořádku, `1` nálezy |
| `serve --client=<klient>` | Vynucený příkaz klíče, ručně se nepouští |
| `--config-dir=<adresář>` | U každého příkazu; výchozí `/etc/shipard/raw-export` |
| `--version` | Vypíše `<verze> <protokol>` |

Exit `0` v pořádku, `1` chyba, `2` špatné argumenty; u `serve` `1` =
operace selhala, `2` = neplatný nebo nepovolený požadavek.

### `scripts/multipass/test-round.sh`

```bash
curl -fsSLO https://raw.githubusercontent.com/shipard/shipard/stable/scripts/multipass/test-round.sh
bash test-round.sh                                        # stable, Ubuntu 26.04, celé kolo
bash test-round.sh --branch <větev> -- --only datasets    # jiná větev; vše za -- jde do shpd-server test-round
bash test-round.sh --eval baseline --repeat 1 --max-cost 1 --ai-key-file <soubor>
```

Testovací kolo na **čisté Multipass VM** z hostitele (macOS, Linux
s Multipassem; Windows ne — #146 D1, `docs/test-corpus.md` § 22): jeden
samostatný soubor pro bash 3.2 bez `jq` a `python`, checkout na hostiteli
není potřeba. Fáze: preflight hostitele → `shipard-dev.yaml` testované
větve z GitHubu (jiná větev než `stable` = náhrada odkazu na
`dev-bootstrap.sh` a `--branch`, každá právě jednou) → `multipass launch
… --timeout 3600 --cloud-init` (bootstrap cestou nováčka) → krátké dotazy
`cloud-init status` každých 10 s pod hlídačem (žádný dlouhý `exec` —
na AVF visí, § 22 Pasti) → druhý bootstrap `--with-testing` → (klíč AI ze souboru jen přes
STDIN do `dev-ai-key --set-key`) → `shpd-server test-round` pod `ubuntu`
(nikdy `sudo`) s adresou dashboardu VM pro živé sledování → (evaluace
`--only datasets --eval …`) → sběr (`doctor`, `jobs.tgz`, `eval.tgz`,
verze ve VM) → souhrn → VM smazat jen po úspěchu bez `--keep`, jinak
zůstává s výpisem `multipass shell` / `multipass delete --purge`.
Výsledky v `~/shipard-rounds/<vm>/` (`summary.txt`, `environment.json`
s časy fází, logy obou bootstrapů, kola a evaluace, `cloud-init.txt`,
`doctor.txt`, archivy).

| Opce | Význam |
|------|--------|
| `--branch <větev>` | Testovaná větev na GitHubu (výchozí `stable`); 404 = konec před `launch`. |
| `--image <verze>` | `26.04` (výchozí) nebo `24.04`. |
| `--cpus <n>`, `--memory <x>`, `--disk <x>` | Velikost VM; výchozí 4 / 8G / 30G. |
| `--out <adresář>` | Kořen výsledků (výchozí `~/shipard-rounds`). |
| `--keep` | VM nechat i po úspěchu. |
| `--eval <varianta> --repeat <n> --max-cost <USD> --ai-key-file <soubor>` | Evaluace po kole (všechny čtyři spolu); klíč nikdy v argv ani ve výsledcích. |
| `--eval-dataset <sada>` | Sada pro evaluaci (opakovatelné; výchozí všechny). |
| `-- <volby>` | Beze změny do prvního `shpd-server test-round` (`--only`, `--dataset`, `--scenario`). |

Exit `0` vše prošlo, `1` kolo nebo evaluace skončily 1, `2` preflight,
launch, cloud-init nebo druhý bootstrap selhaly nebo kolo nezačalo, `130`
přerušeno (VM zůstane). Spouští se ručně z terminálu hostitele (D9).

---

## Workflow scénáře

### 1. Nasazení nové verze

```bash
sudo shpd-server upgrade --dry-run   # náhled
sudo shpd-server upgrade             # pull + composer + frontend + ds-upgrade-all + doctor
```

Ve vývoji alternativně:

```bash
bash scripts/dev-update.sh
sudo shpd-server ds-upgrade-all   # když se měnily moduly nebo definice tabulek
```

### 2. Vytvoření nového DS

```bash
sudo shpd-server ds-create --name "Moje firma s.r.o." --language cs --country cz --purpose="Ruční zkoušení UI"
cd /opt/shipard/data-sources/<id>
sudo shpd-ds ds-upgrade
sudo shpd-ds user-create --login=admin --password=... --name="Admin"
shpd-server ds-list                 # kontrola: ve vývoji Class free, na produkci realCopy
```

Na vývojovém serveru je takto založený zdroj `free` (ukázková data, Claude
s ním smí pracovat bez schválení); cíl importu reálných dat zakládej
s `--real-copy --no-cron` (workflow 7).

### 2b. Nastavení čerstvého DS z konzole

Čerstvý DS nemá účtovou osnovu ani fiskální roky — parametry vrstvy C
jsou nerozhodnuté a `ds-upgrade` je na konci hlásí jako `[TODO]`
s hotovými příkazy. Do příchodu průvodce (ds-setup Fáze 4) se nastavují
z konzole:

```bash
cd /opt/shipard/data-sources/<id>
sudo shpd-ds ds-upgrade                                       # → [TODO] blok
sudo shpd-ds ds-setting set economy.accountChart default      # nebo npo
sudo shpd-ds ds-setting set economy.accountChartSeed true     # vlastní rozvrh: false
sudo shpd-ds ds-setting set economy.fiscalYearStartMonth 1
sudo shpd-ds ds-setting set economy.homeCurrency czk
sudo shpd-ds ds-setting set economy.vatAgenda true            # neplátce DPH: false
sudo shpd-ds ds-upgrade                                       # naseeduje osnovu a roky
```

Neplátce DPH (`economy.vatAgenda false`) dostane nové doklady s výchozím
režimem „Bez DPH" a agenda DPH (Registrace, Období) se mu schová
z Nastavení — dokud nikdy neměl žádnou registraci. Historické doklady
a ukončené registrace zůstávají viditelné vždy (docs/ds-setup.md D10/D11).

### 3. Upgrade všech DS najednou

```bash
sudo shpd-server ds-upgrade-all
```

### 4. Upgrade jen jednoho konkrétního DS

```bash
sudo shpd-server ds-upgrade-all --ds=abcd-efgh-ijkl-mnop
```

### 5. Zapnutí mail integrace na DS

```bash
cd /opt/shipard/data-sources/<id>
sudo shpd-ds mail-router-bootstrap
sudo shpd-ds mail-router-setup           # vrátí API klíč pro externí router
```

### 6. Rotace per-DS šifrovacího klíče

```bash
# 1) vždycky napřed backup (viz docs/migration-guide.md)
cd /opt/shipard/data-sources/<id>
sudo shpd-ds ds-secrets-rotate --dry-run  # ověřit rozsah
sudo shpd-ds ds-secrets-rotate            # provést
sudo shpd-ds ds-secrets-health
```

### 7. Opakovaný test převodu a importu

**Převod dat (doplněk importu, #185)** — cílový zdroj dat je v režimu
převodu:

```bash
# 0. cíl převodu: režim převodu, kopie reálných dat (bez serverového AI), cron vypnutý
sudo shpd-server ds-create --name "Převod" --language cs --country cz --conversion --real-copy --no-cron --purpose="Převod dat"
cd /opt/shipard/data-sources/<id>
sudo shpd-ds ds-upgrade             # schéma a systémové věci; řádek [CONVERSION]
sudo shpd-ds ds-module enable imports.core
# 1. … spárovat zdroj, načíst snímek, rozhodnout mapy (import-converter.md) …
# 2. přestavět z rozhodnutí: z aplikace akcí Přestavět z rozhodnutí na zdroji převodu, nebo
sudo shpd-ds import-rebuild <kód>     # reset → ds-upgrade → obnova map → převod oblastí z rozhodnutí
#    začít úplně od začátku (zahodí i rozhodnutí): akce Začít od začátku, nebo
sudo shpd-ds import-start-over <kód>  # zahození rozhodnutí → reset → ds-upgrade; pak Úvodní nastavení
# 3. po dokončení převodu spustit ostrý provoz
shpd-ds ds-mode live --dry-run      # plán: fronty, pojistka pošty po přechodu, nálezy modulů
sudo shpd-ds ds-mode live           # uzavře fronty převodu, ds-upgrade doplní výchozí data, zapne cron
```

Existující zdroj dat přepne do režimu `sudo shpd-ds ds-mode conversion`.
V režimu převodu `ds-upgrade` nezakládá referenční data ani účty a řady
zakládané natvrdo — založí je převod. Reset zachová uživatele, nastavení,
AI a evidenci převodu (snímky, mapy s rozhodnutími, úlohy).

**Import 1:1 ze starého Shipardu** (runner starého systému) dál běží pod
`skipProvisioning`:

```bash
# 0. cíl importu: kopie reálných dat (bez serverového AI), cron vypnutý
sudo shpd-server ds-create --name "Import" --language cs --country cz --real-copy --no-cron --purpose="Ověřování importu"
cd /opt/shipard/data-sources/<id>
# 1. zapnout import mód
#    config/main.json:  "skipProvisioning": true
sudo shpd-ds ds-reset -y            # čistý stav, schéma bez provisioningu; řádek Data class: realCopy — …
# 2. … spustit import ze starého Shipardu …
# 3. vypnout import mód
#    config/main.json:  "skipProvisioning": false
sudo shpd-ds ds-upgrade             # doplní zbývající referenční data
```

`ds-reset` třídu dat nemění — cíl importu zůstává `realCopy` přes celý
cyklus reset → reimport (`shpd-server ds-list` to ukáže).

`skipProvisioning` se propíše i přes interní `ds-upgrade` v `ds-reset`,
takže při zapnutém flagu reset rekreuje jen schéma a žádné referenční data
nevytvoří (výjimky: clearing infrastruktura, tranzitní účty, saldokonta ve
variantě legacy — enginové kontrakty, které import potřebuje mít před sebou). Po celou dobu opakovaného testování zůstává flag `true`; na
`false` se přepne, až je import hotový „naostro". AI analýza žádnou ruční
akci nevyžaduje: profil, backend i klíč reset přežívají (`keepOnReset`)
a `ds-upgrade` je zajišťuje i pod `skipProvisioning`.

### 8. Připojení DS serveru k hostingu

```bash
# Na hostingu (portál):
# 1. založit řádek serveru (Nastavení → Hosting → Servery),
#    zaškrtnout „Smí zakládat DS" (can_provision)
# 2. vygenerovat klíč serveru
cd /opt/shipard/data-sources/<hosting-ds-id>
sudo shpd-ds hosting-server-key --server <ndx> --generate   # token vytiskne jednou
# 3. nastavit hosting.baseDomain (Nastavení → Hosting)

# Na DS serveru:
# 4. /etc/shipard/server.json — přidat sekci:
#    "hosting": {
#        "url": "https://portal.example.com",
#        "serverId": <ndx>,
#        "apiKey": "shpd_hk_…"
#    }
# 5. přegenerovat cron (slot two-minutes) a ověřit
sudo shpd-server cron-install
shpd-server hosting-sync --dry-run     # náhled fronty, bez akcí
```

Od té chvíle agent každé 2 minuty rekonciliuje a zpracovává požadavky na
nové DS z portálu. Viz `docs/hosting.md` §5.

### 9. Připojení mail-routeru k hostingu

```bash
# Na hostingu (portál):
# 1. založit řádek routeru (Nastavení → Hosting → Mail-routery),
#    vyplnit obsluhované domény (čárkami oddělené)
# 2. vygenerovat klíč routeru
cd /opt/shipard/data-sources/<hosting-ds-id>
sudo shpd-ds hosting-router-key --router <ndx> --generate   # token vytiskne jednou

# Na mail-router stroji:
# 3. /etc/shipard-mail-router/config.yaml — přidat sekci:
#    lookup_sync:
#      url:     https://portal.example.com/api/v1/_hosting/mail/lookup
#      api_key: shpd_hk_…
# 4. zapnout timer a ověřit
sudo systemctl enable --now shipard-mail-router-lookup-sync.timer
sudo -u shipard-mail-router /opt/shipard-mail-router/venv/bin/shipard-mail-router-lookup-sync
cat /etc/shipard-mail-router/lookup.json
```

Od té chvíle si router každé 2 minuty stahuje lookup — nový DS založený
z portálu (s aktivním `core.mail`) přijímá poštu bez ručního zásahu.
Detailní postup vč. backfillu existujících DS:
`docs/operations/mail-router.md`.

---

## Konvence

### Exit codes

- `0` — úspěch
- `1` — chyba (chybějící povinný argument, neexistující DS, nevalidní stav, výjimka)
- `2` — chyba vstupu nebo odmítnutý preflight u porovnávacích příkazů
  (`report-diff`, `dataset-verify`), aby šel rozdíl (`1`) odlišit od
  špatného zadání

### Výstupní tagy (Symfony Console)

| Tag | Barva | Použití |
|-----|-------|---------|
| `<info>` | zelená | název příkazu, úspěšný krok |
| `<comment>` | žlutá | nadpisy, varování, sekce v helpu |
| `<error>` | červená | chyby (pozor: ne `<e>` — to není standardní tag) |

### Pojmenování příkazů

| Prefix | Doména |
|--------|--------|
| `ds-*` | datový zdroj jako celek (`ds-create`, `ds-upgrade`, `ds-upgrade-all`, `ds-secrets-*`) |
| `mail-*` | core.mail modul a router |
| `ai-*` | AI připojení, profily a test volání (`ai-test`) |
| `domain-*` | hostname → DS routing |
| `*-bootstrap` | jednorázová idempotentní inicializace (system uživatel, default mailbox, default profil) |
| `*-setup` | opakovatelná konfigurace (typicky generování/rotace API klíčů) |

### Idempotence

`ds-upgrade`, `*-bootstrap` a `*-setup` (bez `--force`) musí
být idempotentní — opakované spuštění bez efektu, pokud se nic nezměnilo.
To je conscious design choice; umožňuje pouštět `ds-upgrade-all` po každém
deployi bez obav.

Výjimkou je `ds-reset` — ten je **záměrně destruktivní** (vždy dropuje
datové tabulky a rekreuje schéma, není idempotentní v běžném smyslu), ale
je bezpečný k opakování: opakovaný běh skončí znovu čistým stavem.

---

[← docs/README.md](README.md) · [Průvodce vývojáře](../DEVELOPERS.md)
