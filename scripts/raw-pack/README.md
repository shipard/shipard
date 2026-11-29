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

Profil říká, které tabulky do balíku **nepatří** (logy, cache) a které
sloupce nesou **tajemství**. Všechno ostatní se bere celé (D21).

```json
{
    "name": "default",
    "excludeTables": ["sessions"],
    "excludeTablePatterns": ["%\\_log", "cache\\_%"],
    "redactColumns": {
        "bank_accounts": ["api_token", "api_token_uploads"],
        "registrations": ["cert_password"]
    }
}
```

- `excludeTables` — přesné názvy,
- `excludeTablePatterns` — vzory SQL `LIKE` (`%` cokoli, `_` jeden znak,
  `\` před znakem ruší jeho význam), bez ohledu na velikost písmen,
- `redactColumns` — sloupce s tajemstvím (D39): přesný název tabulky →
  neprázdný seznam přesných názvů sloupců. Nepovinné.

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

## 3. Spuštění

```bash
./raw-pack-mysql.py \
    --defaults-file ~/.raw-pack.cnf \
    --database shop \
    --source-kind oldShipard --source-id 11111111111111 \
    --profile profile.json \
    --attachments-dir /var/www/shop/att \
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
| `--out` | adresář balíku — nesmí existovat |
| `--synthetic` | data jsou vygenerovaná testovací, ne reálná |

Co balič dělá:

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

Balík je obyčejný adresář se třemi soubory. Přenes ho jakkoli (`rsync`,
`scp`); integritu dumpu ověří `raw-load` proti sha256 v manifestu.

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

## Testy

```bash
cd scripts/raw-pack && python3 -m unittest discover -s tests
```

Dump proti skutečné databázi ověřuje integrační test
`tests/Integration/Imports/RawPackScriptTest.php`.
