# Task: Surová vrstva — SSH brána `shpd-raw-export` na zdrojovém serveru

**Stav:** hotovo — 2026-12-01, #185 D49, D52, D53

**Issue:** #185 (D17, D21, D28, D39, D49–D53)

**Cíl:** Snímek si server Nového Shipardu stahuje sám (D49). Na zdrojovém
serveru mu k tomu slouží **brána** `shpd-raw-export`. Je to obecný nástroj
pro zdroje na Linuxu s MariaDB / MySQL, napsaný v Pythonu jen se
standardní knihovnou a uložený vedle baliče (D52).

Klíč serveru Nového Shipardu na zdrojovém serveru nedostane shell.
`authorized_keys` ho pustí jen do vynuceného příkazu brány a ta umí pár
pevných operací: vyrobit balík baličem, nabídnout ho ke stažení, uklidit ho
a nabídnout přílohy ke stažení. Zápis na zdroj neumí žádná.

Brána nezná formát žádného cizího systému. Zdroje do jejího registru
zapisuje správce, případně adaptér konkrétního systému (D53, u starého
Shipardu v jeho repu).

Klient v Novém Shipardu (přenos `sshGateway`, `raw-fetch`) je
v `tasks/raw-transport-core.md`. Tento task řeší jen zdrojovou stranu
a protokol.

## Před implementací přečti

- issue #185: komentář s D49–D56
- `docs/raw-layer.md` (balík kap. 3, balič kap. 4, tajemství kap. 5a,
  přílohy kap. 7)
- `scripts/raw-pack/README.md`, `scripts/raw-pack/raw-pack-mysql.py`
  (argumenty, exit kódy, `load_profile()`, `check_args()`, práva balíku)
  a `scripts/raw-pack/tests/test_raw_pack_mysql.py`
- `man rrsync` (rsync ≥ 3.2.4 ho instaluje do `/usr/bin`), `man sshd` →
  *AUTHORIZED_KEYS FILE FORMAT* (`restrict`, `command=`)
- `tests/Integration/Imports/RawPackScriptTest.php`: jak se balič pouští nad
  skutečnou databází

## Rozhodnutí k designu (potvrzená, #185)

- ✓ **D49** — Snímek si stahuje server Nového Shipardu sám. Pořadí kroků
  řídí jádro (D28): balík → `raw-load` → přílohy → `raw-att-check`. Balík
  zůstává jediným kontraktem (D17).
- ✓ **D52** — SSH brána je obecná pro zdroje na Linuxu s MariaDB / MySQL.
  Je to `shpd-raw-export` v Pythonu vedle baliče, spouštěný jako vynucený
  příkaz (`restrict`, `command=`). Pevné operace jsou `hello`, `pack`
  (profil na stdin), stažení přes `rrsync -ro` a `clean`, k tomu úklid
  balíků starších než 24 h. Registr drží zdroje a povolení per klient.
  Jiný databázový stroj znamená jiný balič.
- ✓ **D53** — Specifikum zdroje je jen v adaptéru registrace. Brána formát
  cizího systému nezná. Kopie brány a baliče v cizím repu hlásí verzi
  přes `hello`.
- Beze změny platí D17 (balík), D21 a D39 (profil a tajemství) a D28
  (přílohy mimo balík). Brána balík nemění: vyrobí ho baličem a nabídne
  ke stažení.

## Upřesnění pro implementaci

### U1 — Soubory a umístění

- Brána je `scripts/raw-pack/shpd-raw-export.py`. Požadavky má jako balič:
  Python 3 a jen standardní knihovna.
- Balič hledá vedle sebe (`Path(__file__).resolve().parent`) podle
  databázového stroje zdroje. Stroj `mysql` znamená `raw-pack-mysql.py`.
  Jiný stroj je chyba registru; další stroj přinese další balič.
- **Konfigurační adresář** má výchozí cestu `/etc/shipard/raw-export/`
  a přepíná se volbou `--config-dir` (testy, jiné systémy). Leží v něm
  `registry.json` a adresář `cnf/` s option files zdrojů.
- **Spool** (rozpracované a hotové balíky) je v `spoolDir` z registru,
  výchozí `/var/spool/shpd-raw-export`. Každý zdroj má vlastní
  podadresář `<spool>/<kód>/`.

### U2 — Registr

```json
{
    "format": "shpd.raw.gateway.registry.v1",
    "gatewayUser": "shpd",
    "spoolDir": "/var/spool/shpd-raw-export",
    "sources": {
        "oldShipard-11111111111111": {
            "engine": "mysql",
            "database": "shop",
            "attachmentsDir": "/var/www/shop/att",
            "name": "…",
            "version": "…",
            "synthetic": false,
            "clients": ["shpd-dev-1"]
        }
    }
}
```

- **Kód zdroje** je `<kind>-<id>`. Platí stejné tvary jako `KIND_RE`
  a `ID_RE` baliče a `Raw\SourceCode` v Novém Shipardu.
- `name`, `version` a `synthetic` jsou nepovinné. Balič je dostane jako
  `--source-name`, `--source-version` a `--synthetic`.
- Přístup k databázi zdroje je option file `cnf/<kód>.cnf`. V registru se
  neuvádí, cesta je pevná.
- **Klient** je jméno serveru Nového Shipardu, tvar
  `^[a-z0-9][a-z0-9.-]{0,62}$`.
- Registr se zapisuje atomicky (dočasný soubor + `rename`). Neplatný
  registr je chyba každé operace, ne tichý prázdný registr.

### U3 — Práva

| Cesta | Vlastník | Práva |
|---|---|---|
| konfigurační adresář | root : skupina `gatewayUser` | 0750 |
| `registry.json` | root : skupina `gatewayUser` | 0640 |
| `cnf/` | `gatewayUser` | 0700 |
| `cnf/<kód>.cnf` | `gatewayUser` | 0600 (balič čitelnější soubor odmítne) |
| `spoolDir` | `gatewayUser` | 0700 |

Brána registr čte, ale zapsat do něj nemůže. Správní příkazy pod rootem
nastaví vlastníky podle tabulky. Bez roota (testy v dočasném adresáři)
vlastníky nemění, práva ano.

### U4 — Správní příkazy

Spouští je root na zdrojovém serveru.

- `init --user=<uživatel> [--spool-dir=<cesta>]` založí konfigurační
  adresář, prázdný registr, `cnf/` a spool s právy podle U3. Opakované
  spuštění změní jen `gatewayUser` a `spoolDir`, zdroje zůstanou.
- `source set <kód> --engine=mysql --database=<db> --db-user=<účet>
  [--db-host=localhost] --attachments-dir=<cesta> [--name=…]
  [--version=…] [--synthetic]`
  - Heslo se čte **jen ze stdin** (jeden řádek), nikdy z argumentu.
  - Zapíše `cnf/<kód>.cnf` (`[client]`, `user`, `password`, `host`).
    Hodnoty jsou v uvozovkách, `\` a `"` se escapují.
  - Založí nebo přepíše záznam zdroje. Povolení klientů zachová.
- `source rm <kód>` smaže záznam, `cnf/<kód>.cnf` i balíky zdroje ve spoolu.
- `allow <kód> <klient>` a `deny <kód> <klient>` přidají nebo odeberou
  povolení. Obojí je idempotentní.
- `list [--json]` vypíše zdroje, databázi, kořen příloh a povolené klienty,
  nikdy obsah `cnf/`.
- `key add <klient>`: veřejný klíč klienta se čte ze stdin.
  - Klíč musí být jeden řádek `ssh-ed25519`, `ecdsa-sha2-*` nebo
    `ssh-rsa` s platným base64.
  - Zapíše do `~<gatewayUser>/.ssh/authorized_keys` řádek:

    ```
    restrict,command="/usr/bin/python3 -I <abs. cesta brány> serve --client=<klient> --config-dir=<adresář>" <klíč> shpd-raw-export:<klient>
    ```

  - Řádek se stejnou značkou nahradí, ostatní řádky nechá beze změny.
  - Chybějící `.ssh` založí s právy 0700 a soubor s 0600, obojí
    s vlastníkem `gatewayUser`.
- `key rm <klient>` odebere řádek se značkou klienta.
- `check` ověří prerekvizity a vypíše nálezy, exit 0 = v pořádku, 1 =
  nálezy:
  - `rsync`, `rrsync`, klient a dump nástroj databáze, verze Pythonu,
  - práva podle U3,
  - řádky `shpd-raw-export:*` v `authorized_keys` míří na existující bránu
    a existující konfigurační adresář,
  - zdroje mají option file a kořen příloh existuje.

### U5 — Režim `serve` (vynucený příkaz)

- Požadavek je v `SSH_ORIGINAL_COMMAND` a dělí se `shlex.split`. Bez něj
  vrátí exit 2 s hláškou `interactive login is not allowed`.
- Klient se bere z `--client` z řádku `authorized_keys`. Požadavek klienta
  nemění.
- Před každou operací brána smaže ze spoolu balíky starší než 24 h.
- Každé volání zapíše jeden řádek do syslogu (ident `shpd-raw-export`):
  klient, operace, kód zdroje, výsledek a trvání. Profil ani obsah
  balíku se nelogují.

Operace:

| Požadavek | Co udělá |
|---|---|
| `hello` | Vrátí JSON na stdout: `{"protocol": "shpd.raw.gateway.v1", "gateway": "<verze>", "packers": {"mysql": "<verze>"}, "client": "<klient>", "sources": [{"code", "name", "synthetic", "hasAttachments"}]}`. Zdroje jsou jen ty, které má klient povolené. |
| `pack <kód>` | Vyrobí balík z profilu na stdin (podrobně níž). |
| `rsync --server --sender … . <cesta>` | Stažení balíku (`pkg/<kód>/<id>/`) nebo příloh (`att/<kód>/`) přes `rrsync -ro`, podrobně níž. |
| `clean <kód> <id>` | Smaže balík. Neexistující balík je v pořádku (idempotentní). |
| cokoli jiného | exit 2 |

**`pack <kód>`:**

- **Profil** je JSON na stdin, nejvýš 1 MiB. Musí to být objekt jen
  s klíči, které zná balič: `name`, `excludeTables`,
  `excludeTablePatterns`, `redactColumns`. Jiný klíč je chyba. Hodnoty
  dál kontroluje balič sám (`load_profile()`).
- **Povolení:** zdroj musí být klientovi povolený, jinak exit 2.
- **Zámek:** neblokující `flock` na `<spool>/<kód>/.lock`. Souběžné balení
  téhož zdroje se odmítne a nečeká.
- Před balením smaže předchozí balíky zdroje.
- **Místo na disku:** volné místo ve spoolu musí být aspoň polovina
  velikosti databáze (`information_schema`: `data_length + index_length`,
  dotaz přes option file zdroje). Jinak brána odmítne a vypíše obě čísla.
- **Balič** se spustí jako podproces, s `nice -n 10` a s `ionice -c2 -n7`,
  pokud je k dispozici.
  - Argumenty bere z registru. Profil předá dočasným souborem ve spoolu
    (0600, po běhu se smaže).
  - Výstup je `--out <spool>/<kód>/<id>`, kde `<id>` = UTC čas
    `YYYYMMDDTHHMMSSZ` + `-` + 6 náhodných hex znaků.
  - Stdout i stderr baliče jdou na stderr brány, klient je ukazuje jako
    průběh.
- **Výsledek:** po úspěchu vrátí na stdout JSON `{"package": "<id>",
  "path": "pkg/<kód>/<id>/", "files": <počet>, "bytes": <součet>}`. Když
  balič selže, brána vrátí exit 1; rozpracovaný balík smaže balič sám.

**Stažení (`rsync --server --sender …`):**

- Povolené jsou jen tvary s `--server` i `--sender` (čtení ze zdroje)
  a s **jedinou** cestou.
- Cesta musí mít tvar `pkg/<kód>/<id>/` (balík musí existovat) nebo
  `att/<kód>/` (kořen příloh zdroje). Zdroj musí být klientovi povolený.
  Cesta s `..`, absolutní cesta i cokoli jiného je exit 2.
- Brána cestu v požadavku přepíše na `.`, nastaví upravený
  `SSH_ORIGINAL_COMMAND` a `os.execvpe` spustí `rrsync -ro <adresář>`.
  Adresář je adresář balíku, nebo `attachmentsDir` zdroje. Volby rsync
  dál hlídá rrsync.
- Když `rrsync` chybí, operace selže. Žádný záložní holý `rsync`.

**Chyby:** text `ERROR: …` jde na stderr. Exit 1 = operace selhala
(balič, disk), exit 2 = neplatný nebo nepovolený požadavek.

### U6 — Verze

- Brána má konstanty `GATEWAY_VERSION` a `PROTOCOL = "shpd.raw.gateway.v1"`.
- Balič dostane `PACKER_VERSION` a volbu `--version`, která vypíše verzi
  a formát balíku a skončí s 0.
- `hello` získá verzi baliče jeho voláním s `--version`. Brána a balič se
  do cizích rep kopírují (D53), takže verze musí jít z obou zjistit.

### U7 — Dokumentace

- `scripts/raw-pack/README.md`, nová kapitola „Brána pro automatický
  přenos“:
  - instalace na zdrojový server: `init`, `source set`, `allow`,
    `key add`, `check`,
  - co klient smí a co ne,
  - úklid spoolu, syslog,
  - kopie v cizím repu (D53).
- `docs/raw-layer.md`, nová kapitola **Protokol brány**:
  - operace, JSON odpovědi, exit kódy, verze protokolu,
  - pravidla cest pro stažení.

  Je to zdroj pravdy pro klienta (`tasks/raw-transport-core.md`). Do
  kap. 1 přibude odkaz, že přenos balíku a příloh umí brána.

## Upřesnění při implementaci

Co zadání neříkalo nebo v čem se rozhodlo jinak. Zdroj pravdy pro klienta
je kapitola 12 v `docs/raw-layer.md`.

- **`attachmentsDir` je nepovinný** (U4 ho uvádí bez závorek). Zdroj bez
  kořene příloh má v `hello` `hasAttachments: false` a `att/<kód>/` je
  u něj exit 2.
- **Brána odmítá volby `--copy-unsafe-links`, `--copy-links`
  a `--copy-dirlinks` sama** (exit 2). `rrsync -ro` první z nich pouští
  a symlink v kořeni příloh mířící ven by přes ni šel přečíst jako soubor.
  Krátké `-L`, `-k`, `-K` zakáže `rrsync`. Ostatní volby dál hlídá on.
- **`rrsync` nerozumí uvozovkám** — požadavek dělí po mezerách. Brána proto
  pustí jen volby ze znaků, které escapování nepotřebují, a upravený
  `SSH_ORIGINAL_COMMAND` skládá jednou mezerou. Tvar je přesně
  `rsync --server --sender <volby…> . <cesta>`.
- **Balík existuje, až když má `manifest.json`** (balič ho píše poslední).
  Rozpracovaný balík stáhnout nejde.
- **Neznámý a nepovolený zdroj dávají stejnou chybu**, aby klient
  nezjistil, jaké zdroje server má.
- **Souběžný `pack` je exit 1** — požadavek je platný, operace teď nejde
  provést. Balič dědí zámek zdroje, takže zdroj zůstane zamčený i po
  zabití brány, dokud balič neskončí.
- **`clean` vrací JSON** `{"package", "removed"}`.
- **`packers` v `hello`** nese `null`, když balič chybí nebo neodpoví.
- **Úklid po 24 h** přeskočí zdroj, který se právě balí, a bere i zbytky
  po zabitém balení (dočasný profil).
- **`SIGTERM` a `SIGHUP`** ukončí balič a uklidí dočasný profil
  i rozpracovaný balík.
- **Syslog:** facility `daemon`, výsledek `ok` / `download` / `refused` /
  `failed` / `interrupted`. U stažení se řádek zapíše před předáním řízení
  `rrsync`, trvání přenosu tedy nenese. Operace a kód zdroje se do řádku
  dostanou až po ověření — text klienta se neloguje.
- **Vynucený příkaz pouští sshd přes shell uživatele.** `key add` odmítne
  cestu brány nebo konfiguračního adresáře se znaky mimo
  `[A-Za-z0-9._/+-]` a `check` hlásí uživatele brány se shellem `nologin`
  / `false`. `check` hlásí i řádek se značkou brány bez vynuceného příkazu.
- **`key add`** bere `<typ> <base64> [komentář]`, komentář zahodí, řádek
  s volbami před typem odmítne a ověří, že typ uvnitř base64 sedí.
- **Heslo ze stdin:** chybějící řádek je chyba, prázdné heslo projde.
  Řídicí znaky v heslu, účtu a hostiteli se odmítnou.
- **`init` bez `--spool-dir`** při opakovaném spuštění spool nemění.
- **Správní příkazy, které zapisují, drží zámek** `<config>/.lock`.
- **Registr je přísný:** neznámý klíč je chyba. `KIND_RE` a `ID_RE` jsou
  v bráně podruhé (`python3 -I` balič importovat nedovolí), shodu hlídá
  test.
- **Minimální Python je 3.8**, hlídá ho `check`.
- **Velikost databáze** měří klient `mariadb` / `mysql` přes option file
  zdroje. V testech ho nahrazuje falešný klient na začátku `PATH`, falešný
  balič leží vedle kopie brány — produkční kód kvůli testům žádný přepínač
  nemá. Domov uživatele brány vrací jedna funkce, kterou testy nahradí.
- **Testy píší do syslogu stroje** (jeden řádek za volání `serve`).

- **Balič běží s `python3 -u`**, jinak by jeho stdout dorazil klientovi až
  na konci a ne jako průběh.

Ověřeno na vývojovém stroji se skutečným baličem nad zdrojem dat třídy
`free`: `init`, `source set`, `allow`, `check`, `hello`, `pack`, stažení
balíku a příloh přes `rsync` a `rrsync`, odmítnutý zápis, `clean`; stažený
balík prošel `shpd-ds raw-load --dry-run`. Totéž přes skutečné sshd
(spuštěné bez roota na vysokém portu) s řádkem, který zapsal `key add`:
klíč bez příkazu, s cizím příkazem, s `scp` i s požadavkem na terminál
skončil odmítnutím.

**Neověřeno:** správní příkazy pod rootem (nastavení vlastníků a jejich
kontrola) a sshd se zapnutým `StrictModes` — zkušební `authorized_keys`
ležel v `/tmp`, takže kontrola práv byla vypnutá. Na zdrojových serverech
se starším `rsync` než 3.2.4 `rrsync` v `/usr/bin` není.

## Mimo rozsah

- klient v Novém Shipardu (`tasks/raw-transport-core.md`),
- adaptér registrace starého Shipardu a kopie brány v jeho repu (task
  v privátním repu starého Shipardu),
- jiné databázové stroje, rozdílové balení, jakýkoli zápis na zdroj.

## Kroky (commit strategie)

1. Balič: `PACKER_VERSION` a `--version` (U6) + Python test.
2. Brána: registr, práva a správní příkazy (U1–U4) + Python testy.
3. Brána: `serve` (U5, U6) + Python testy včetně stažení přes skutečný
   `rsync` a `rrsync`.
4. Dokumentace (U7), `python3 scripts/tasks-index.py`, stav tasku.

## Testy

Python, `scripts/raw-pack/tests/test_shpd_raw_export.py`, všechno v dočasném
konfiguračním adresáři a spoolu:

- **registr:**
  - `init`, `source set` s heslem ze stdin (obsah a práva
    `cnf/<kód>.cnf`, escapování),
  - `allow` / `deny` idempotentně, `source rm` uklidí i spool,
  - `list --json` bez hesel,
  - neplatný registr je chyba;
- **`key add` / `key rm`:**
  - přesný tvar řádku s `restrict,command=…`,
  - nahrazení řádku se stejnou značkou, cizí řádky zůstanou,
  - neplatný klíč se odmítne;
- **`serve`:**
  - bez `SSH_ORIGINAL_COMMAND`, neznámá operace, nepovolený zdroj
    → exit 2,
  - `hello` vrací jen povolené zdroje,
  - `pack` s neplatným profilem (jiný klíč, nad 1 MiB, ne objekt),
  - `pack` s falešným baličem (pomocný skript místo `raw-pack-mysql.py`):
    JSON výsledek, smazání předchozích balíků, souběžný `pack` odmítnut,
    málo místa (podstrčený odhad) odmítnut,
  - úklid balíků starších než 24 h,
  - `clean` idempotentní;
- **stažení:**
  - odmítnutí cesty mimo oba tvary, `..`, absolutní cesty, víc cest
    a požadavku bez `--sender`,
  - **end-to-end přes skutečný `rsync` a `rrsync`** bez sshd: klient
    `rsync -e <obal>`, kde obal zahodí jméno hostitele, nastaví
    `SSH_ORIGINAL_COMMAND` a spustí `serve`. Stáhne balík i přílohy.
    Pokus o zápis na zdroj (rsync bez `--sender`) se odmítne. Bez
    `rrsync` se test přeskočí s důvodem.

Celou cestu brána → stažení → `raw-load` nad skutečnou databází testuje
integrační test v `tasks/raw-transport-core.md`.

## Hotovo když

- [x] `shpd-raw-export` umí správní příkazy U4 a `serve` podle U5,
  testy procházejí
- [x] klíč klienta pustí jen do `serve`, a stažení jen čte přes `rrsync -ro`
- [x] nepovolený zdroj nejde zabalit ani stáhnout
- [x] balíky ve spoolu se uklidí (`clean`, po 24 h, `source rm`)
- [x] balič i brána hlásí verzi a `hello` ji vrací
- [x] dokumentace podle U7, `tasks-index`, hlavička tasku aktualizovaná
