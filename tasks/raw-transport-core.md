# Task: Surová vrstva — automatický přenos snímku (`importTransports`, `sshGateway`, `raw-fetch`)

**Stav:** hotovo — 2026-12-01, #185 D49–D51, D54, D55 (etapa A z D56); ověřeno 2026-12-01 na dev serveru se skutečným sshd: snímek přes bránu (225 tabulek), přílohy `complete`, `doctor` bez nálezů

**Issue:** #185 (D17, D28, D37, D49–D56)

**Předpoklad:** `tasks/raw-export-gateway.md`. Brána a její protokol musí
být hotové dřív, integrační test tohoto tasku ji pouští.

**Cíl:** Zdroj dat si snímek stáhne sám jedním příkazem
`shpd-ds raw-fetch <kód>`:

- **Přenos** (D50) je vyměnitelný mechanismus, který řeší, jak se balík
  a přílohy dostanou ze zdroje.
- **Konektor** (D51) určuje, který přenos jeho zdroj podporuje a s jakými
  parametry.
- **`main.json`** (D54), zapisovaný jen z CLI, říká, se kterým vzdáleným
  zdrojem je zdroj dat spárovaný.

Prvním přenosem je `sshGateway`, klient brány `shpd-raw-export` (D52). Na
zdroj chodí přes SSH identitu serveru v `/etc/shipard/ssh/` (D55). Pořadí
kroků (D28) ani `raw-load` se nemění (D49).

Akce v UI a úloha na pozadí jsou etapa B (D56), tady ne.

## Před implementací přečti

- issue #185: komentář s D49–D56
- `tasks/raw-export-gateway.md` a kapitola **Protokol brány**
  v `docs/raw-layer.md` (vznikne tamtéž)
- `docs/raw-layer.md` celý, `docs/import-converter.md` §2 (konektor) a §7
  (přehled převodu, další krok)
- `docs/modules.md`: kap. 5, pole `importConnectors` (vzor); §9 (příkazy
  doplňku vidí jen zdroj dat, který ho má zapnutý); kap. 10 (privátní
  moduly)
- `docs/operations/permissions.md`, `docs/cli.md` (příkazy `raw-*`)
- kód:
  - `modules/imports/core/module.jsonc`
  - `Connector/ImportConnectors.php`, `ImportConnector.php`,
    `AccountTurnoverSource.php` (vzor volitelného rozhraní konektoru)
  - `src/Core/Module/ModuleDefinition.php` a
    `src/Core/Config/ConfigCompiler.php`: zpracování `importConnectors`
  - `Command/RawCommand.php`, `RawLoadCommand.php`, `RawAttCheckCommand.php`
  - `Raw/Load/RawLoader.php`, `Raw/RawSourceLock.php`,
    `src/Core/Server/DataSourceUpgradeLock.php` (vzor znovuvstupitelného
    zámku), `Raw/RawPaths.php`, `Raw/RawRegistry.php`,
    `Raw/AttachmentCheck.php`
  - `src/Core/Server/MainConfigFile.php`, `MainConfigPatcher.php`,
    `src/Core/Config/DataSourceConfig.php`
  - `src/Core/Process/CapturedProcess.php`, `StreamedProcess.php`
  - `src/Core/Server/PermissionSpec.php`, `FileOwnership.php`
  - `Overview/ConversionState.php` (další krok)
- testy: `tests/Integration/Imports/RawLayerTestCase.php`,
  `RawLoadCommandTest.php`, `RawPackScriptTest.php`

## Rozhodnutí k designu (potvrzená, #185)

- ✓ **D49** — Snímek si stahuje server Nového Shipardu sám. Pořadí kroků
  řídí jádro a je pro všechny přenosy stejné (D28): balík → `raw-load` →
  přílohy → `raw-att-check`. Balík zůstává jediným kontraktem (D17),
  `raw-load` se nemění.
- ✓ **D50** — Přenos je vyměnitelný mechanismus.
  - `imports.core` má registr druhů přenosu `importTransports` (vzor
    `importConnectors`), první druh `sshGateway` je přímo v `imports.core`.
  - Další druhy přidají moduly. Rozhraní se rozšíří až s prvním jiným
    druhem.
- ✓ **D51** — Použití určuje konektor. Vyjmenuje přenosy, které jeho zdroj
  podporuje, i s parametry; u `sshGateway` je to profil baliče. Zdroj dat
  si vybírá jen z nabídky konektoru.
- ✓ **D54** — Párování zapisuje jen CLI. `main.json` nese sekci
  `importSources`, zapisuje ji jen `shpd-ds raw-source` a ověří druh
  přenosu proti nabídce konektoru. UI ji jen čte.
- ✓ **D55** — SSH identita serveru je v `/etc/shipard/ssh/` (klíč,
  `config`, `known_hosts`, shipard-user, 0700). Vždy `ssh -F`,
  `BatchMode`, `StrictHostKeyChecking yes`.
- ✓ **D56** — Etapa A: `raw-fetch` z CLI. Akce v UI (B) a plán (C) přijdou
  později.

## Upřesnění pro implementaci

### U1 — Registr přenosů `importTransports`

- **Deklarace:** pole modulu `importTransports: [{id, class}]`, `id`
  tvaru `[a-z][a-zA-Z0-9]*`. `ModuleDefinition` ho parsuje stejně jako
  `importConnectors` (stejné chyby při načtení).
- **Kompilace:** `ConfigCompiler` z něj složí cfgItem
  `core.imports.transports`. Stejné id ve dvou modulech je chyba
  kompilace a cfgItem je rezervovaný.
- **Rozhraní a registr** patří doplňku: `Transport\ImportTransport`
  a `Transport\ImportTransports::fromConfig()` (vzor `ImportConnectors`).
- `imports.core` sám registruje
  `{"id": "sshGateway", "class": "…\\Transport\\Ssh\\SshGatewayTransport"}`.
- **Rozhraní `ImportTransport`** (dnes jen pro přenosy typu „stáhni“,
  D50):

  | Metoda | Co dělá |
  |---|---|
  | `checkOffer(array $params): list<string>` | parametry z nabídky konektoru (U2) |
  | `checkSettings(array $settings): list<string>` | nastavení párování (U3) |
  | `check(FetchContext): TransportCheck` | spojení a povolení, nic nemění; `--dry-run` |
  | `fetchPackage(FetchContext, string $targetDir, callable $progress): FetchedPackage` | balík do lokálního adresáře |
  | `cleanupPackage(FetchContext, FetchedPackage): void` | úklid balíku na zdroji |
  | `syncAttachments(FetchContext, string $attDir, callable $progress): void` | přílohy do `raw/<kód>/att/` |

  `FetchContext` nese kód zdroje, nastavení párování, parametry nabídky,
  konfiguraci zdroje dat a cesty. Seznam problémů je prázdný = v pořádku.

### U2 — Nabídka přenosů v konektoru

- Nové volitelné rozhraní `Connector\TransportOffering` (vzor
  `AccountTurnoverSource`) s metodou `transports(): list<TransportOffer>`,
  kde `TransportOffer(string $type, array $params)`.
- Konektor bez rozhraní podporuje jen ruční načtení (`raw-load`).
- Parametry vykládá přenos přes `checkOffer()`. Pro `sshGateway` je
  parametrem `profile`, absolutní cesta k profilu baliče (konektor ji staví
  z `__DIR__`). Soubor musí existovat a být JSON objekt jen s klíči,
  které přijme brána (`name`, `excludeTables`, `excludeTablePatterns`,
  `redactColumns`).

### U3 — Párování v `main.json` (D54)

```json
"importSources": {
    "oldShipard-11111111111111": { "transport": "sshGateway", "remote": "old-1" }
}
```

- Jádro dostane jen obecné čtení sekce patřící modulu:
  `DataSourceConfig::section(string $key): mixed` (`null` = chybí).
  Výklad sekce je jen v doplňku (`Transport\ImportSourceSettings`: kód →
  druh přenosu + nastavení). Neplatná položka je problém té položky, ne
  výjimka při načtení celé konfigurace.
- Zápis jde přes `MainConfigFile::patch()`, transformace je v doplňku.
- Nastavení kontroluje přenos (`checkSettings()`). U `sshGateway` je
  `remote` alias tvaru `^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$`, protože jde do
  argv `ssh`.

### U4 — `shpd-ds raw-source`

- `raw-source list [--json]` vypíše spárované zdroje: druh přenosu,
  nastavení, nabídku konektoru a stav zdroje převodu.
- `raw-source set <kód> --transport=<druh> [--setting=<klíč>=<hodnota>]…`
  - Ověří:
    - kód (`SourceCode::parse`),
    - konektor pro druh zdroje existuje a nabízí tento přenos (D51),
    - přenos je v `importTransports`,
    - nastavení projde `checkSettings()`,
    - zdroj převodu není zamčený (`raw-lock`).
  - Zapíše `main.json`.
  - Když zdroj převodu v evidenci chybí, založí ho
    (`RawRegistry::createSource`, název `null`). Přehled převodu ho pak
    ukáže už před prvním snímkem.
  - Příklad: `raw-source set oldShipard-11111111111111
    --transport=sshGateway --setting=remote=old-1`.
- `raw-source unset <kód>` odebere párování. Evidence ani surová vrstva se
  nemění.

### U5 — SSH identita serveru (D55)

**Práva:** `PermissionSpec::getGlobalEntries()` dostane položky.
`doctor` a `fix-permissions` je hlídají.

| Cesta | Vlastník | Práva | Povinné |
|---|---|---|---|
| `/etc/shipard/ssh/` | shipard-user | 0700 | ne |
| `id_ed25519` | shipard-user | 0600 | ne |
| `id_ed25519.pub` | shipard-user | 0644 | ne |
| `config` | shipard-user | 0600 | ne |
| `known_hosts` | shipard-user | 0600 | ne |

**Příkazy:** oba jsou v `shpd-ds`, protože příkazy doplňku vidí jen zdroj
dat, který ho má zapnutý. Klíč je přesto jeden pro celý server.

- `raw-ssh-key`
  - Když klíč chybí, vyrobí ho:
    `ssh-keygen -t ed25519 -N "" -C "shipard@<hostname>"`, s vlastníkem
    shipard-user.
  - Vypíše veřejný klíč a návod pro zdrojový server
    (`shpd-raw-export key add <klient>`, klient = hostname).
  - Existující klíč nikdy nepřepíše.
- `raw-remote-check <alias>` zavolá `hello` přes bránu. Vypíše verze,
  jméno klienta a povolené zdroje, exit 0 / 1. Je to pomůcka při
  nastavování, ještě před párováním.

**Ruční nastavení:** `config` (Host, HostName, User, Port) a `known_hosts`
nastavuje člověk ručně. Dokumentace ukáže vzor a postup `ssh-keyscan`
s kontrolou otisku.

**Volání `ssh`:** argv, bez shellu:

```
ssh -F /etc/shipard/ssh/config -o BatchMode=yes -o StrictHostKeyChecking=yes
    -o IdentitiesOnly=yes -o IdentityFile=/etc/shipard/ssh/id_ed25519
    -o UserKnownHostsFile=/etc/shipard/ssh/known_hosts
    -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o ConnectTimeout=20
    -- <alias> <operace…>
```

Volby z příkazové řádky mají přednost před `config`, takže je ruční
konfigurace nepovolí. Adresář `/etc/shipard/ssh` jde v testech přepsat
konstruktorem. Pro integrační test je šev i v prefixu argv místo `ssh`
(U11).

### U6 — Přenos `sshGateway` (`Transport\Ssh\SshGatewayTransport`)

**Operace** jsou podle protokolu brány: `hello`, `pack <kód>` (profil
z nabídky konektoru na stdin), stažení balíku, `clean`, stažení příloh.

**`check()`** zavolá `hello` a ověří tři věci:

- protokol je `shpd.raw.gateway.v1`,
- zdroj je mezi povolenými,
- zdroj s neprázdným seznamem příloh má `hasAttachments`.

Chyba musí být srozumitelná, např. „zdroj X není na `old-1` povolený pro
klienta Y — na zdrojovém serveru `shpd-raw-export allow X Y`“. Rozdílnou
verzi brány nebo baliče vypíše jen jako informaci.

**Podprocesy** běží přes argv, bez shellu. Stderr brány jde do callbacku
jako průběh.

**Stažení balíku:**

```
rsync -a --partial-dir=.rsync-partial --timeout=600 -e "<ssh argv>"
      <alias>:pkg/<kód>/<id>/ <cíl>/
```

- Cílem je `tmp/raw-fetch/<kód>/<id>/` zdroje dat (0700). Balík nese
  tajemství (D39), proto je v privátním `tmp/` a ne v `raw/`, který čte
  doctor rekurzivně.
- Po `raw-load` se lokální balík **vždy smaže**, i po chybě.
- Zbytky po zabitém procesu uklidí další `raw-fetch` téhož zdroje.

**Stažení příloh:**

```
rsync -a --safe-links --partial-dir=.rsync-partial --timeout=600 -e "<ssh argv>"
      <alias>:att/<kód>/ raw/<kód>/att/
```

- Bez `--inplace` a bez `--delete` (`docs/raw-layer.md` §7).
- Pod rootem s `--chown` na vlastníka zdroje dat. Práva musí odpovídat
  `PermissionSpec` pro `raw/`, takže po stažení je `doctor` bez nálezů.

**Časové limity:** `hello` má 60 s. `pack` pevný limit nemá, spojení hlídá
`ServerAliveInterval`. `rsync` má `--timeout=600` (nečinnost).

### U7 — `shpd-ds raw-fetch <kód> [--att] [--dry-run]`

Orchestrátor je `Transport\RawFetcher`. Kroky:

1. **Párování:** v `main.json` je zdroj, přenos je v registru, nabídka
   konektoru přenos obsahuje a nastavení i parametry projdou kontrolou.
2. **Zdroj převodu** není zamčený.
3. **Zámek zdroje** (`RawSourceLock`) se drží po celou dobu běhu (U8).
4. **`check()` přenosu.** `--dry-run` končí tady a nic nezapíše.
5. **Snímek** (bez `--att`):
   1. `fetchPackage()`, pak `cleanupPackage()` na zdroji. Úklid proběhne
      i po neúspěšném stažení.
   2. `PackageValidator` a `RawLoader::load()` v procesu, ne podprocesem.
   3. Lokální balík se smaže.
6. **Přílohy:** `syncAttachments()`, když má aktivní snímek seznam příloh.
7. **Kontrola příloh:** `AttachmentCheck` zapíše výsledek do evidence jako
   `raw-att-check`.

Další pravidla:

- **`--att`** udělá jen kroky 1–4, 6 a 7 a nový snímek nevyrobí. Vyžaduje
  aktivní snímek.
- **Exit:** 0 = hotovo a přílohy kompletní. 1 = chyba, nebo neúplné
  přílohy (se zprávou, co chybí, jako `raw-att-check`).
- **Výstup:** kroky s časem a souhrn snímku jako u `raw-load`.
- **Log:** `ErrorLogger` zapíše kód zdroje, krok, trvání a velikosti, bez
  osobních dat.
- **Přístup k databázi:** potřebuje admin přístup jako `raw-load`.

### U8 — Znovuvstupitelný zámek zdroje

- `RawSourceLock` bude znovuvstupitelný v rámci procesu: statický registr
  držených zámků podle cesty, vzor `DataSourceUpgradeLock`.
- `raw-fetch` drží zámek po celou dobu a `RawLoader` ho uvnitř získá znovu.
- Souběžný `raw-load`, `raw-drop`, `raw-lock` nebo druhý `raw-fetch`
  téhož zdroje z jiného procesu se odmítne.
- `raw-att-check` zámek dál nebere.

### U9 — Přehled převodu

- **Další krok 1** (zdroj nemá aktivní snímek): když je zdroj spárovaný,
  text řekne `shpd-ds raw-fetch <kód>` místo `raw-load`.
- **Tab Přehled** ukáže párování (druh přenosu, vzdálený server), nebo
  „ruční načtení“.
- Texty jsou v `config/viewerLabels.jsonc`, cs i en.

### U10 — Dokumentace

- `docs/raw-layer.md`:
  - kap. 1: krok 2 je přenos automaticky (`raw-fetch`), nebo ručně,
  - nová kapitola **Přenos**: registr, nabídka konektoru, párování
    v `main.json`, `sshGateway`, SSH identita a vzor `config`, kroky
    `raw-fetch`, zámek,
  - kap. 8: příkazy.
- `docs/import-converter.md` §2: rozhraní `TransportOffering`.
- `docs/modules.md` kap. 5: pole `importTransports`.
- `docs/cli.md` a seznam CLI v `CLAUDE.md`: `raw-fetch`, `raw-source`,
  `raw-ssh-key`, `raw-remote-check`.
- `docs/operations/permissions.md`: `/etc/shipard/ssh/`.
- `modules/imports/core/README.md`.

### U11 — Testy

**Unit:**

- parsování `importTransports` (stejné chyby jako u konektorů),
  kompilace s duplicitou, `ImportTransports::fromConfig`,
- `ImportSourceSettings` s platnými i neplatnými položkami,
- `SshGatewayTransport::checkSettings()` a `checkOffer()`,
- sestavení argv `ssh` a `rsync`: bez shellu, volby přebíjejí `config`,
  alias je validovaný,
- znovuvstupitelnost `RawSourceLock` a odmítnutí z jiného procesu.

**Integrační** (`tests/Integration/Imports/RawFetchCommandTest.php`): celá
cesta bez sshd.

Příprava:

- přenos dostane místo `ssh` obal (šev U5), který zahodí alias a spustí
  skutečnou bránu ze `scripts/raw-pack/` se `SSH_ORIGINAL_COMMAND`,
- dočasný registr brány se zdrojem `synthetic` a syntetickou databází jako
  v `RawPackScriptTest`,
- testovací konektor s nabídkou `sshGateway`, zdroj dat třídy `free`.

Co se ověří:

- `raw-fetch` načte snímek, stáhne přílohy a stav příloh je `complete`,
- druhý běh snímek vymění,
- `--att` stáhne jen přílohy,
- `--dry-run` nic nezapíše,
- nepovolený zdroj skončí chybou a nic se nezmění,
- lokální balík je po běhu smazaný, i po chybě `raw-load`,
- balík na zdroji je po běhu uklizený,
- `raw-drop` z jiného procesu je během běhu odmítnutý.

Bez `rsync` nebo `rrsync` se test přeskočí s důvodem.

## Mimo rozsah

- akce v UI a úloha na pozadí (etapa B, D56) a plán / cron (etapa C),
- jiné druhy přenosu (nahrání souboru apod.), rozdílové přenosy,
- automatické plnění `known_hosts`,
- brána a adaptér na zdrojové straně (`tasks/raw-export-gateway.md`
  a privátní repa).

## Kroky (commit strategie)

1. `importTransports`, `TransportOffering`, `ImportSourceSettings`
   a `DataSourceConfig::section()` (U1–U3) + unit testy +
   `docs/modules.md`.
2. `raw-source` (U4) a znovuvstupitelný `RawSourceLock` (U8) + testy.
3. SSH identita (U5): `PermissionSpec`, `raw-ssh-key`, `raw-remote-check`
   + testy.
4. `SshGatewayTransport`, `RawFetcher`, `raw-fetch` (U6, U7) + integrační
   test (U11).
5. Přehled převodu (U9), dokumentace (U10), `python3
   scripts/tasks-index.py`, stav tasku.

## Hotovo když

- [x] moduly registrují přenosy přes `importTransports`, `sshGateway` je
  v `imports.core`
- [x] konektor nabízí přenosy přes `TransportOffering`; bez nabídky jen
  ruční načtení
- [x] `raw-source set` zapíše párování jen po kontrole proti nabídce
  konektoru
- [x] `raw-fetch` projde kroky U7 a lokální balík nikdy nezůstane
- [x] zámek zdroje drží `raw-fetch` po celou dobu, souběh se odmítne
- [x] `/etc/shipard/ssh/` hlídá `doctor`; `raw-ssh-key`
  a `raw-remote-check` fungují
- [x] přehled převodu ukáže párování a správný další krok
- [x] integrační test celé cesty prochází, dokumentace podle U10, hlavička
  tasku aktualizovaná
- [x] ověření na dev serveru (dělá člověk, mutace `realCopy` zdroje):
  `raw-remote-check`, `raw-source set`, `raw-fetch --dry-run`,
  `raw-fetch`, `raw-list`, `doctor` bez nálezů

## Poznámky k implementaci

Hotovo 2026-12-01 v pěti commitech podle kroků výše. Odchylky a upřesnění:

- **`ssh` má navíc `-o UpdateHostKeys=no`** (U5). Bez něj smí `ssh` soubor
  `known_hosts` přepsat a pod rootem by mu změnilo vlastníka.
- **Úklid po neúspěšném stažení dělá přenos sám** (U1, U7). `fetchPackage()`
  při chybě balík nevrací, takže ho `RawFetcher` nemá čím uklidit; přenos
  proto po vyrobení balíku volá `clean` i při chybě stažení.
  `cleanupPackage()` volá `RawFetcher` po úspěšném stažení.
- **Reálná data se do zdroje dat `free` odmítnou už při kontrole**
  (`TransportCheck::$sourceSynthetic` z `hello`), ne až v `raw-load` — dřív,
  než se na zdroji začne balit a cokoli se stáhne.
- **`--dry-run` nezakládá ani `raw/<kód>/`.** Zámek zdroje bere jen tehdy,
  když adresář zdroje existuje.
- **Chyba příloh snímek nevrací** (U7). Nový snímek už platí: příkaz vypíše
  jeho souhrn, kontrola příloh proběhne a exit je 1; dotáhne je `--att`.
- **`raw-source list`** vypisuje i zdroje evidence bez párování a položky
  sekce s neplatným tvarem. `raw-source unset` umí odebrat i položku, která
  kontrolou neprojde.
- **Párování ověřuje jedna třída** `Transport\PairingResolver` — sdílí ji
  `raw-source`, `raw-fetch` i přehled převodu.
- **Vzory tvaru končí `\z`** (kód zdroje, alias, id balíku, druh přenosu).
  `$` v PCRE pustí hodnotu s koncem řádku; kód zdroje teď jde do argv
  podprocesů, proto i `Raw\SourceCode`.
- **Společné výpisy** souhrnu snímku a kontroly příloh jsou v
  `Command\RawCommand` (`raw-load`, `raw-att-check` i `raw-fetch`); šev
  `createImporter()` se tam přesunul z `RawLoadCommand`.
- **Jádro:** `DataSourceConfig::section()` odmítá klíče, které čte jádro
  (`CORE_KEYS`) — některé mohou nést zbytek tajemství.
- **Testy** `raw-source` a `raw-fetch` běží nad kopií `main.json`
  v dočasném adresáři (`RawLayerTestCase::sandboxConfig()`), skutečný zdroj
  dat se nemění. „`raw-drop` z jiného procesu“ ověřuje pokus o tentýž zámek
  z jiného procesu ve třech krocích běhu.

**Neověřeno** (zbývá člověku na dev serveru): spojení přes skutečný sshd
(`known_hosts`, vynucený příkaz v `authorized_keys`) a běh pod rootem —
vlastník klíče z `raw-ssh-key` a `--chown` příloh. Obojí je pokryté jen
testem argv a výsledné konfigurace `ssh -G`.

**Drobnost k bráně:** balič na konci vypisuje radu „Next: transfer the
package, run `shpd-ds raw-load`…“ a brána ji posílá jako průběh — v
`raw-fetch` je to matoucí řádek. Úprava patří do baliče nebo brány.
