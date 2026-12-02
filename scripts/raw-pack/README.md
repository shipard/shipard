# Balič surové vrstvy (`raw-pack-mysql.py`)

Vyrobí **balík** se snímkem databáze cizího systému, který Nový Shipard
nahraje jako surovou vrstvu (#185 D17, D21, D27, D28). Balík popisuje
[`docs/raw-layer.md`](../../docs/raw-layer.md).

Skript běží na **zdrojovém serveru**, kde Nový Shipard není. Potřebuje jen
Python 3 (standardní knihovna), klienta `mariadb` nebo `mysql`
a `mariadb-dump` nebo `mysqldump`. Na zdroji nic nemění, jen čte. Stačí
zkopírovat tento adresář.

## Postup jednoho snímku

Pořadí kroků je závazné — přílohy se synchronizují **až po dumpu**.
Přílohy jen přibývají, takže po dumpu existuje každý soubor, na který
snímek databáze odkazuje.

1. **balič** na zdrojovém serveru → balík,
2. **přenos balíku** na server Nového Shipardu,
3. **`shpd-ds raw-load <balík>`** ve zdroji dat,
4. **synchronizace příloh** do `raw/<kód>/att/`,
5. **`shpd-ds raw-att-check <kód>`** — úplnost příloh proti seznamu.

Kapitoly 1–6 popisují ruční postup. Pro automatický přenos, kdy si snímek
stahuje server Nového Shipardu sám (#185 D49), slouží na zdrojovém serveru
[brána `shpd-raw-export`](#brána-pro-automatický-přenos). Pořadí kroků je
stejné.

## 1. Přístup k databázi (option file)

Heslo se nikdy nepředává argumentem ani proměnnou prostředí — jen souborem
s právy `0600`. Čitelnější soubor balič odmítne.

```bash
install -m 0600 /dev/null ~/.raw-pack.cnf
cat > ~/.raw-pack.cnf <<'EOF'
[client]
user=raw_reader
password=…
host=localhost
EOF
```

Účtu stačí `SELECT` na dumpovanou databázi (pro `--single-transaction` nic
dalšího není potřeba).

## 2. Profil

Profil říká, které tabulky do balíku **nepatří** (logy, cache), které
sloupce nesou **tajemství** a které **konfigurační soubory** zdroje se
přibalí. Z databáze se všechno ostatní bere celé (D21).

```json
{
    "name": "default",
    "excludeTables": ["sessions"],
    "excludeTablePatterns": ["%\\_log", "cache\\_%"],
    "redactColumns": {
        "bank_accounts": ["api_token", "api_token_uploads"],
        "registrations": ["cert_password"]
    },
    "configFiles": ["config/appOptions.core.json"]
}
```

- `excludeTables` — přesné názvy,
- `excludeTablePatterns` — vzory SQL `LIKE` (`%` cokoli, `_` jeden znak,
  `\` před znakem ruší jeho význam), bez ohledu na velikost písmen,
- `redactColumns` — sloupce s tajemstvím (D39): přesný název tabulky →
  neprázdný seznam přesných názvů sloupců. Nepovinné.
- `configFiles` — konfigurační soubory zdroje, které se přibalí (D74):
  cesty relativně ke kořeni konfigurace (`--config-root`). Nepovinné,
  nejvýš 20 položek.

Ukázka s obecnými vzory: [`profile.example.json`](profile.example.json).
Profil konkrétního systému patří k jeho konektoru, ne sem.

### Sloupce s tajemstvím

Surová vrstva je úplná kopie zdroje, takže nese i jeho tajemství — API
tokeny, hesla certifikátů, klíče. Dvě pravidla:

- **Tabulku, která je celá tajemství** (hesla, sessions), vynech přes
  `excludeTables`.
- **Sloupec s tajemstvím v tabulce, která se převádí**, zapiš do
  `redactColumns`.

Balič sloupce z dumpu **nemaže** — `mysqldump` sloupec vynechat neumí.
Zapíše je do manifestu a vynuluje je až `shpd-ds raw-load`, dřív než
komukoli přidělí čtení surové databáze. **Balík tedy tajemství nese**: je
čitelný jen pro vlastníka a po načtení ho smaž na obou serverech.

Profil se používá napříč zdroji s různou sadou modulů. Tabulka, která ve
zdroji není nebo ji profil z dumpu vynechává, a sloupec, který v tabulce
není, se proto jen přeskočí s varováním. Do manifestu jdou jen sloupce,
které v dumpu opravdu jsou.

Balič navíc vypíše sloupce, které **podle názvu vypadají jako tajemství**
a v `redactColumns` chybí: název obsahuje `passw`, `pwd`, `token`,
`secret`, `apikey`, `api_key`, `privatekey`, `private_key`, `salt` nebo
`loginhash` (bez ohledu na velikost písmen). Je to varování, ne chyba —
projdi je a doplň profil, nebo je nech být, když tajemstvím nejsou.

### Konfigurační soubory

Část nastavení cizího systému nebývá v databázi, ale v souborech
(začátek fiskálního roku, domácí měna). Profil je **vyjmenuje** — balič
nikdy nebere adresář ani vzor:

- cesta je relativní, bez `..`, bez `\` a bez zástupných znaků (`*`, `?`,
  `[`); absolutní cesta je chyba profilu,
- soubor se zkopíruje **beze změny** do balíku pod `config/<cesta>`
  a manifest nese jeho velikost a sha256,
- bere se jen běžný soubor do 1 MB. **Symlink** (i v cestě k souboru),
  adresář nebo větší soubor **zastaví balení** — takový soubor do profilu
  nepatří,
- soubor, který na zdroji **není**, balení nezastaví: v manifestu je jako
  chybějící (`"missing": true`, `"reason": "absent"`) a balič ho vypíše
  jako varování,
- soubor, který **zdroj neposkytuje**, je v manifestu také chybějící,
  s důvodem `"reason": "notProvided"`. Tak dopadnou všechny soubory, když
  balič nedostal `--config-root` (stejný profil slouží i zdrojům, které
  kořen konfigurace nemají), a soubory mimo seznam `--config-allow`.

**Co smí ze zdroje ven, říká strana zdroje.** S aspoň jedním
`--config-allow=<cesta>` balič zkopíruje jen soubory profilu, které
v seznamu jsou; ostatní neotevře a zapíše je jako chybějící
(`notProvided`). Přepínač předává brána ze svého registru (kapitola
Brána) — profil, který pošle klient, tak nedostane víc, než správce
zdroje povolil. Cesty mají stejná pravidla jako v profilu, neplatná cesta
je chyba. Bez `--config-allow` (ruční balení, profil i kořen dáváš sám)
jsou povolené všechny soubory profilu.

**V konfiguračních souborech se nic nemaže.** `redactColumns` se týká jen
databáze. Profil smí jmenovat jen soubory, které tajemství nenesou,
a registr brány smí povolit jen takové — soubor s přístupem k databázi do
seznamu povolených nepatří.

## 3. Spuštění

```bash
./raw-pack-mysql.py \
    --defaults-file ~/.raw-pack.cnf \
    --database shop \
    --source-kind oldShipard --source-id 11111111111111 \
    --profile profile.json \
    --attachments-dir /var/www/shop/att \
    --config-root /var/www/shop \
    --out /var/tmp/raw-package
```

| Parametr | Význam |
|----------|--------|
| `--defaults-file` | option file s přístupem k databázi (práva 0600) |
| `--database` | databáze, která se dumpuje |
| `--source-kind`, `--source-id` | druh a ID zdroje; dohromady kód `<kind>-<id>` zdroje převodu |
| `--source-name`, `--source-version` | nepovinný název a verze zdroje |
| `--profile` | profil — které tabulky vynechat a které sloupce nesou tajemství |
| `--attachments-dir` | kořen příloh; do balíku jde jen jejich **seznam** |
| `--config-root` | absolutní kořen konfigurace zdroje; odtud se kopírují `configFiles` profilu |
| `--config-allow` | soubor, který zdroj poskytuje, relativně ke kořeni konfigurace; opakovatelný. S aspoň jedním se ostatní soubory profilu zapíšou jako chybějící (`notProvided`). Předává ho brána |
| `--out` | adresář balíku — nesmí existovat |
| `--synthetic` | data jsou vygenerovaná testovací, ne reálná |
| `--version` | vypíše verzi baliče a formát balíku (`1.1.0 shpd.raw.package.v1`) a skončí |

Co balič dělá:

- **před dumpem** zkopíruje konfigurační soubory profilu do `config/`
  (viz Konfigurační soubory) — soubor, který do balíku nesmí, tak zastaví
  balení hned,
- bere jen `BASE TABLE` (pohledy ne) minus profil,
- dumpuje bez `--databases` (dump nenese `USE` ani `CREATE DATABASE`), bez
  triggerů, rutin a událostí, s `--single-transaction --quick
  --skip-lock-tables --hex-blob --default-character-set=utf8mb4`,
- dump proudem komprimuje a počítá z něj sha256,
- ověří, že dump skončil řádkem `-- Dump completed` — jinak skončí chybou
  a rozpracovaný balík **smaže**,
- tabulky mimo InnoDB vypíše jako varování a zapíše do manifestu
  (`nonTransactionalTables`). Jejich snímek nemusí být konzistentní se
  zbytkem; u živého zdroje je to informace, ne chyba,
- sloupce s tajemstvím z profilu, které v dumpu jsou, zapíše do manifestu
  (`redactColumns`) a podezřelé sloupce mimo profil vypíše jako varování
  (`secretLikeColumns`),
- **po dumpu** projde adresář příloh a zapíše seznam `attachments.tsv`
  (`<relativní cesta>\t<bajty>`). Soubory nekopíruje ani nehešuje. Symlinky
  do seznamu nejdou — balič je jen spočítá a vypíše jako varování.

Exit `0` = balík hotový, `1` = chyba, `2` = špatné argumenty.

Balík má práva jen pro vlastníka — nese reálná data **včetně tajemství**
(viz Sloupce s tajemstvím).

## 4. Přenos balíku

Balík je obyčejný adresář: manifest, dump, seznam příloh a případně
podadresář `config/` s konfiguračními soubory. Přenes ho jakkoli (`rsync`,
`scp`); integritu dumpu i konfiguračních souborů ověří `raw-load` proti
sha256 v manifestu.

```bash
rsync -a /var/tmp/raw-package/ novy-server:/var/tmp/raw-package/
```

## 5. Načtení

Na serveru Nového Shipardu, v adresáři zdroje dat:

```bash
shpd-ds raw-load /var/tmp/raw-package --dry-run   # jen kontrola balíku
shpd-ds raw-load /var/tmp/raw-package
```

Příkaz na konci vypíše cílový adresář příloh `raw/<kód>/att/`. Po
úspěšném načtení balík smaž — dump nese tajemství, která surová databáze už
nemá.

## 6. Synchronizace příloh

Přílohy se přenášejí samostatně, přímo do surové vrstvy:

```bash
rsync -a --safe-links --chown=<uživatel>:<skupina> \
    /var/www/shop/att/ \
    novy-server:/opt/shipard/data-sources/<id>/raw/<kód>/att/
```

Pravidla:

- **`-a --safe-links`** — symlinky mířící mimo strom se nepřenášejí.
- **Bez `--inplace`.** Bez něj `rsync` zapíše do dočasného souboru
  a přejmenuje ho, takže změněný soubor dostane **nový inode**. Přílohy
  převzaté do Nového Shipardu hardlinkem tak zůstanou nedotčené (D11).
- **Bez `--delete`.** V surové vrstvě se synchronizací nic nesmaže.
- Vlastníka nastav přes `--chown`, nebo následně
  `shpd-server fix-permissions`.

Integritu přenosu hlídá `rsync`. Úplnost proti seznamu snímku ověří:

```bash
shpd-ds raw-att-check <kód>
```

Exit `0` = kompletní, `1` = něco chybí nebo má jinou velikost, `2` = zdroj
nemá aktivní snímek nebo seznam. Soubory navíc (přílohy novější než snímek)
chyba nejsou.

## Naplánovaná synchronizace

Běží-li synchronizace příloh pravidelně (cron), **zastav ji**:

- **před `shpd-ds raw-drop <kód>`** — jinak by smazaný adresář znovu
  založila,
- **po `shpd-ds raw-lock <kód>`** — zamčený zdroj už další data nepřijímá.

## Brána pro automatický přenos

`shpd-raw-export.py` pustí server Nového Shipardu na zdrojový server přes
SSH, ale **bez shellu** (#185 D52). Klíč serveru otevře jen vynucený příkaz
brány a ta umí pár pevných operací: vyrobit balík baličem, nabídnout ho ke
stažení, uklidit ho a nabídnout ke stažení přílohy. Zápis na zdroj neumí
žádná.

Brána je obecná pro zdroje na Linuxu s MariaDB / MySQL. Požadavky má jako
balič (Python 3.8+, jen standardní knihovna), k tomu `rsync` a `rrsync`
(od `rsync` 3.2.4 je v `/usr/bin`) a `/usr/bin/python3`. Balič hledá vedle
sebe, oba soubory proto patří do jednoho adresáře. Protokol mezi bránou
a klientem popisuje [`docs/raw-layer.md`](../../docs/raw-layer.md),
kapitola Protokol brány.

Klientem brány je na serveru Nového Shipardu příkaz `shpd-ds raw-fetch
<kód>`: nechá vyrobit balík, stáhne ho, načte, stáhne přílohy a zkontroluje
je — kroky 3 až 6 tohoto návodu bez ruční práce. Nastavení jeho strany (SSH
klíč serveru, `config`, `known_hosts`, párování zdroje) je v
[`docs/raw-layer.md`](../../docs/raw-layer.md), kapitola Přenos.

### Instalace na zdrojový server

Všechno pouští root. Cesta k bráně jde do `authorized_keys`, takže smí
obsahovat jen písmena, číslice a `. _ / + -`.

```bash
# 1. Uživatel, pod kterým brána běží a ke kterému se klient připojuje.
#    Musí mít shell (ne nologin) — sshd pouští vynucený příkaz přes něj.
#    Potřebuje číst kořeny příloh zdrojů.
./shpd-raw-export.py init --user=shpd

# 2. Zdroj. Heslo k databázi se čte ze stdin, nikdy z argumentu.
#    --config-file vyjmenuje konfigurační soubory, které zdroj smí
#    poskytnout — nic jiného z kořene konfigurace ven nejde.
./shpd-raw-export.py source set oldShipard-11111111111111 \
    --engine=mysql --database=shop --db-user=raw_reader \
    --attachments-dir=/var/www/shop/att \
    --config-root=/var/www/shop \
    --config-file=config/appOptions.core.json \
    < /root/raw_reader.pwd

# 3. Který server Nového Shipardu smí zdroj číst.
./shpd-raw-export.py allow oldShipard-11111111111111 shpd-dev-1

# 4. Veřejný klíč toho serveru.
./shpd-raw-export.py key add shpd-dev-1 < shpd-dev-1.pub

# 5. Kontrola. Exit 0 = v pořádku, 1 = nálezy.
./shpd-raw-export.py check
```

| Příkaz | Co dělá |
|--------|---------|
| `init --user=<uživatel> [--spool-dir=<cesta>]` | založí konfigurační adresář, prázdný registr, `cnf/` a spool; opakované spuštění změní jen uživatele a spool, zdroje zůstanou |
| `source set <kód> --engine=mysql --database=<db> --db-user=<účet> [--db-host=localhost] [--attachments-dir=<cesta>] [--config-root=<cesta> --config-file=<cesta>…] [--name=…] [--version=…] [--synthetic]` | založí nebo přepíše zdroj a jeho option file; povolení klientů zachová |
| `source rm <kód>` | smaže zdroj, jeho option file i balíky ve spoolu |
| `allow <kód> <klient>`, `deny <kód> <klient>` | přidá nebo odebere povolení; obojí lze opakovat |
| `list [--json]` | zdroje, databáze, kořeny příloh a konfigurace, povolené konfigurační soubory a povolení klienti — nikdy přístup k databázi |
| `key add <klient>`, `key rm <klient>` | zapíše nebo odebere řádek klienta v `~<uživatel>/.ssh/authorized_keys`; klíč se čte ze stdin |
| `check` | ověří nástroje, práva, klíče a zdroje — i povolené konfigurační soubory, na kterých by balení selhalo |

Všechny příkazy berou `--config-dir=<adresář>` (výchozí
`/etc/shipard/raw-export`).

- **Kód zdroje** je `<kind>-<id>`, stejně jako u baliče.
- **Klient** je jméno serveru Nového Shipardu: malá písmena, číslice,
  tečky a pomlčky.
- Účtu databáze stačí `SELECT` na databázi zdroje.
- Zdroj bez `--attachments-dir` přílohy nenabízí.
- `--config-root` je kořen konfigurace zdroje a `--config-file` (opakovatelný,
  nejvýš 20) **soubor, který zdroj smí poskytnout**, relativně ke kořeni.
  Jdou jen spolu — jeden bez druhého je chyba. Cesty mají stejná pravidla
  jako `configFiles` profilu: relativní, bez `..`, `.`, prázdných segmentů,
  `\`, řídicích a zástupných znaků, každá nejvýš jednou.
- **O tom, co smí ven, rozhoduje tento seznam, ne profil klienta.** Když
  profil nějaké soubory jmenuje, brána baliči předá kořen a seznam
  povolených (`--config-allow`). Soubor profilu mimo seznam se zapíše do
  manifestu jako chybějící s důvodem „zdroj neposkytuje“ (`notProvided`)
  a balič ho neotevře. Zdroj bez konfigurace tak zapíše všechny. Uživatel
  brány musí povolené soubory umět číst.
- `source set` záznam **přepisuje celý** — co v příkazu není, ze záznamu
  zmizí (povolení klientů zůstávají). **Kdo pustí `source set` znovu bez
  `--config-root` a všech `--config-file`, tomu zdroj konfiguraci přestane
  poskytovat** — příkaz to vypíše.
- `list` vypíše u zdroje kořen konfigurace a povolené soubory.
- `check` hlásí povolený soubor, kvůli kterému by balení selhalo: symlink
  (i v cestě k souboru), jiný než běžný soubor a soubor nad 1 MB — stejná
  pravidla jako balič. Povolený soubor, který na zdroji není, nálezem
  není: balení ho zapíše jako chybějící.
- Řádek, který `key add` zapíše:

  ```
  restrict,command="/usr/bin/python3 -I <brána> serve --client=<klient> --config-dir=<adresář>" <klíč> shpd-raw-export:<klient>
  ```

  Řádek se stejnou značkou na konci nahradí, ostatní řádky nechá beze
  změny. Klienta určuje tento řádek, ne požadavek.

### Soubory a práva

| Cesta | Vlastník | Práva |
|-------|----------|-------|
| `/etc/shipard/raw-export/` | root : skupina uživatele brány | 0750 |
| `registry.json` | root : skupina uživatele brány | 0640 |
| `cnf/` | uživatel brány | 0700 |
| `cnf/<kód>.cnf` | uživatel brány | 0600 |
| spool (výchozí `/var/spool/shpd-raw-export`) | uživatel brány | 0700 |

Brána registr čte, ale zapsat do něj nemůže — zdroje a povolení mění jen
root. Heslo k databázi je jen v `cnf/<kód>.cnf`, registr ho nenese.

### Co klient smí a co ne

| Smí | Nesmí |
|-----|-------|
| zjistit verze a **své** povolené zdroje (`hello`) | shell, přesměrování portů, cokoli mimo čtyři operace |
| nechat vyrobit balík povoleného zdroje se svým profilem (`pack`) | zvolit databázi, účet, kořen příloh a konfigurace nebo cílovou cestu — ty jsou v registru |
| vyjmenovat v profilu konfigurační soubory zdroje (`configFiles`) a dostat ty, které registr povoluje | dostat soubor, který registr zdroje nepovoluje, ani sáhnout mimo kořen konfigurace — absolutní cestou, přes `..` ani symlinkem |
| stáhnout hotový balík a přílohy povoleného zdroje | číst mimo adresář balíku a kořen příloh, následovat symlinky ven |
| smazat balík povoleného zdroje ve spoolu (`clean`) | cokoli na zdroj zapsat nebo tam smazat |

Nepovolený zdroj dostane stejnou odpověď jako zdroj, který neexistuje.
Stažení jde přes `rrsync -ro`; bez `rrsync` brána stažení odmítne, holý
`rsync` nikdy nepustí.

### Spool a syslog

- Balíky leží v `<spool>/<kód>/<id>/`. Nesou reálná data **včetně
  tajemství** (viz Sloupce s tajemstvím), proto je spool jen pro uživatele
  brány.
- Nové balení smaže předchozí balíky zdroje. Klient balík po stažení
  uklidí (`clean`). Co zbude, smaže brána po 24 hodinách při nejbližším
  volání. `source rm` smaže balíky zdroje hned.
- Balení potřebuje ve spoolu volné místo aspoň ve výši poloviny velikosti
  databáze, jinak ho brána odmítne.
- Souběžné balení téhož zdroje se odmítne, nečeká.
- Každé volání klienta zapíše jeden řádek do syslogu:

  ```
  shpd-raw-export[1234]: client=shpd-dev-1 op=pack source=oldShipard-11111111111111 result=ok duration=412.6s
  ```

  ```bash
  journalctl -t shpd-raw-export
  ```

  Výsledek je `ok`, `download` (stažení předané `rrsync`), `refused`
  (neplatný nebo nepovolený požadavek), `failed` nebo `interrupted`. Profil
  ani obsah balíku se nelogují.

### Kopie v cizím repu

Brána formát žádného cizího systému nezná (#185 D53). Co je pro zdroj
specifické — kde má databázi, účet a přílohy — zapisuje do registru
správce příkazem `source set`, nebo adaptér toho systému, který ho zavolá
s údaji ze své konfigurace.

Systém, který bránu nasazuje sám, si `shpd-raw-export.py`
a `raw-pack-mysql.py` zkopíruje do svého repa. Pravda je tady. Která verze
na zdrojovém serveru běží, řekne `--version` obou souborů a klientovi
operace `hello`.

**Verze 1.1.0** (brána i balič) přidává konfigurační soubory (`configFiles`
v profilu, `configRoot` a povolené soubory `configFiles` zdroje
v registru). Brána 1.0.0 profil s `configFiles` **odmítne celý** jako
profil s neznámým klíčem, proto pořadí nasazení:

1. aktualizovat kopie obou souborů na zdrojovém serveru,
2. zdroji doplnit kořen konfigurace **a** všechny povolené soubory —
   `source set <kód> … --config-root=<cesta> --config-file=<cesta>…`
   se **všemi** dosavadními přepínači (záznam se přepisuje celý) a `check`.
   Adaptér systému, který `source set` volá sám, musí povolené soubory
   předávat při každém volání,
3. teprve potom dát `configFiles` do profilu konektoru.

Nový Shipard to hlídá: kontrola spojení (`raw-fetch --dry-run`, akce
Ověřit spojení) u profilu s `configFiles` proti starší bráně skončí chybou
s radou bránu aktualizovat.

## Testy

```bash
cd scripts/raw-pack && python3 -m unittest discover -s tests
```

Testy brány běží v dočasném adresáři; stažení zkoušejí přes skutečný
`rsync` a `rrsync` (bez nich se přeskočí). Každé volání brány v testech
zapíše řádek do syslogu stroje.

Dump proti skutečné databázi ověřuje integrační test
`tests/Integration/Imports/RawPackScriptTest.php`.
