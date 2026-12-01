# Surová vrstva importu

Import z cizího systému má tři vrstvy (#185 D2). **Surová vrstva** je ta
první: kompletní data zdroje, oddělená od živého modelu a needitovatelná.
Tvoří ji **databáze** (snímek cizí databáze nahraný beze změny) a **přílohy**
(soubory zdroje v jeho vlastní struktuře). Převody (číselníky, osoby,
doklady) ze surové vrstvy jen čtou a jsou popsané jinde.

Surovou vrstvu obsluhuje doplněk `imports.core`
([`modules/imports/core/README.md`](../modules/imports/core/README.md)):

```bash
shpd-ds ds-module enable imports.core
```

Na straně zdroje se nic nevyvíjí (D10) — snímek vyrobí obecný balič ze
standardních nástrojů. Všechno specifické pro konkrétní systém (profil
baliče, popis struktury, převody) patří do privátního modulu (D26).

## 1. Postup jednoho snímku

Pořadí kroků je závazné (D28):

| # | Kde | Krok |
|---|-----|------|
| 1 | zdrojový server | **balič** `raw-pack-mysql.py` → balík |
| 2 | — | **přenos balíku** (ručně, D27) |
| 3 | zdroj dat | **`shpd-ds raw-load <balík>`** |
| 4 | — | **synchronizace příloh** (`rsync`) do `raw/<kód>/att/` |
| 5 | zdroj dat | **`shpd-ds raw-att-check <kód>`** |

Přílohy se synchronizují **až po dumpu**. Přílohy ve zdroji jen přibývají,
takže po dumpu existuje každý soubor, na který snímek databáze odkazuje.
Snímek může být aktivní i s neúplnými přílohami — převody číselníků a osob
je nepotřebují, převody dokladů budou vyžadovat stav `complete`.

Postup pro člověka krok za krokem je v
[`scripts/raw-pack/README.md`](../scripts/raw-pack/README.md).

Kroky 1, 2 a 4 umí na zdrojovém serveru obsloužit **brána**
`shpd-raw-export` (D49, D52): server Nového Shipardu si přes ni nechá
vyrobit balík a stáhne ho i s přílohami. Pořadí kroků se nemění a balík
zůstává jediným kontraktem. Protokol je v kap. 12.

## 2. Zdroj převodu a jeho kód

**Zdroj převodu** je jeden cizí systém, ze kterého se do zdroje dat
nahrávají snímky. Jeho klíčem je **kód** `<kind>-<id>`:

- `kind` — druh systému, `[a-z][A-Za-z0-9]{1,30}` (např. `oldShipard`),
- `id` — ID zdroje v tom systému, `[A-Za-z0-9-]{1,40}`.

Kód je klíč v evidenci a zároveň název adresáře `raw/<kód>/`. V názvu
databáze se neobjevuje. Jediné místo tvaru je `Raw\SourceCode`.

## 3. Balík

Balík je adresář se třemi soubory (D17, D28):

```
<balík>/
├── manifest.json
├── database.sql.gz
└── attachments.tsv      # jen seznam příloh: <relativní cesta>\t<bajty>
```

### 3.1 `manifest.json`

```jsonc
{
    "format": "shpd.raw.package.v1",
    "source": { "kind": "oldShipard", "id": "11111111111111",
                "name": "…", "version": "…" },   // name a version nepovinné
    "snapshotAt": "2026-11-29T10:15:00+01:00",    // čas s posunem
    "synthetic": false,                           // true = vygenerovaná testovací data
    "profile": "default",
    "database": {
        "file": "database.sql.gz", "bytes": 0, "sha256": "…",
        "tables": ["…"],                          // BASE TABLE v dumpu
        "excludedTables": ["…"],                  // vynechané profilem
        "nonTransactionalTables": ["…"],          // mimo InnoDB
        "redactColumns": { "tabulka": ["sloupec"] },     // tajemství — vymaže je načtení (kap. 5a)
        "secretLikeColumns": { "tabulka": ["sloupec"] }  // vypadají jako tajemství, vymazané nebudou
    },
    "attachments": { "list": "attachments.tsv",
                     "files": 0, "bytes": 0 }     // celý blok nepovinný
}
```

Manifest **nenese počty řádků**. Čísla spočítaná baličem by nebyla ze
stejného okamžiku jako dump, takže je změří až načtení (`COUNT(*)`).
Chybějící `synthetic` znamená reálná data. Chybějící `redactColumns`
a `secretLikeColumns` (balík ze staršího baliče) znamenají prázdné objekty.

### 3.2 Seznam příloh

Textový soubor, jeden řádek na soubor: `<relativní cesta>\t<bajty>`. Cesta
je relativní ke kořeni příloh zdroje, bez `..`, bez úvodního `/` a bez
duplicit. Od velikosti se dělí na **posledním** tabulátoru. Balík soubory
nenese — u větších zdrojů mají přílohy přes 100 GB a desítky tisíc souborů.

### 3.3 Validace

Manifest, dump i seznam příloh kontroluje jediná třída
`Raw\Package\PackageValidator` — používá ji `raw-load` i `raw-load
--dry-run`:

- manifest podle 3.1 (všechny nálezy najednou); každá tabulka
  z `redactColumns` musí být v `tables`,
- dump existuje, velikost a sha256 sedí, a **končí řádkem
  `-- Dump completed`** — přerušený dump jinak vypadá jako platný,
- seznam příloh: tvar řádků, bezpečné cesty, žádná duplicita, počet
  a součet velikostí sedí s manifestem.

Soubory příloh validace nekontroluje — synchronizují se až po načtení.

## 4. Balič a profil

`scripts/raw-pack/raw-pack-mysql.py` — samostatný Python 3, jen standardní
knihovna, pro zdroje na MariaDB / MySQL. Běží na zdrojovém serveru.

- Heslo k databázi bere jen z option file (`--defaults-file`, práva 0600).
- Dumpuje jen `BASE TABLE` minus profil, bez `--databases` (dump nenese
  `USE` ani `CREATE DATABASE`), bez triggerů, rutin a událostí.
- Tabulky mimo InnoDB zapíše do `nonTransactionalTables` a vypíše jako
  varování. Jejich snímek nemusí být konzistentní se zbytkem.
- Dump, který neskončí `-- Dump completed`, je chyba a balík se smaže.
- Seznam příloh dělá až po dumpu, jedním průchodem adresáře. Soubory
  nekopíruje ani nehešuje. Symlinky do seznamu nejdou.
- Sloupce s tajemstvím z profilu zapíše do manifestu a upozorní na
  podezřelé sloupce, které v profilu chybí (kap. 5a). Z dumpu je nemaže.
- `--version` vypíše `<verze> <formát balíku>` (`PACKER_VERSION`). Balič se
  kopíruje i do cizích rep (D53), verzi proto čte i brána (kap. 12).

**Profil** říká, co do balíku nepatří (D21) — výchozí vynechá balast (logy,
cache), zbytek vezme celý — a které sloupce nesou tajemství (D39):

```json
{
    "name": "default",
    "excludeTables": ["sessions"],
    "excludeTablePatterns": ["%\\_log"],
    "redactColumns": { "bank_accounts": ["api_token"] }
}
```

`excludeTables` jsou přesné názvy, `excludeTablePatterns` vzory SQL `LIKE`,
`redactColumns` přesný název tabulky → neprázdný seznam přesných názvů
sloupců. Ukázka je v `scripts/raw-pack/profile.example.json`; profil
konkrétního systému patří k jeho konektoru.

## 5. Načtení snímku (`raw-load`)

Každý snímek má **samostatnou databázi** `<db zdroje dat>__raw_<id snímku>`
na stejném serveru (D18). Dump se nahraje beze změny názvů tabulek a smaže
jedním `DROP DATABASE`. Hlavní důvod oddělení: `ds-reset` maže všechny
tabulky zdroje dat mimo `keepOnReset`, a surová data musí opakovaný převod
přežít.

Kroky `raw-load` (`Raw\Load\RawLoader`):

1. **Třída dat** (D22). Surová data jsou vždy reálná — zdroj dat s třídou
   `free` přijme jen balík se `synthetic: true`.
2. **Validace balíku** (kap. 3.3).
3. **Zdroj převodu** se dohledá podle kódu, případně založí. Zamčený zdroj
   snímek nepřijme.
4. **Zámek zdroje** — `flock` na `raw/<kód>/.lock`. Souběžné načtení téhož
   zdroje se odmítne a nečeká.
5. **Databáze.** Snímek se zaeviduje ve stavu `loading`, založí se surová
   databáze a **dočasný účet** s `ALL` jen na ni. Dump se nahraje klientem
   `mariadb` / `mysql` pod tím účtem, rozbalený proudem.
6. **Tajemství** (D39, kap. 5a). Sloupce z `redactColumns` manifestu se
   vymažou a kontrola ověří, že v nich nic nezůstalo. Dočasný účet už
   neexistuje a čtení ještě nikdo nemá.
7. **Kontrola.** Tabulky v databázi musí být přesně `database.tables`
   z manifestu. Počty řádků (`COUNT(*)` per tabulka) a velikost databáze
   jdou do evidence.
8. **Práva.** Uživatel zdroje dat a účty s právy na databázi zdroje dat
   (typicky čtecí účet vývojáře) dostanou jen `SELECT`.
9. **Seznam příloh** se uloží do `raw/<kód>/lists/<id snímku>.tsv`, stav
   příloh je `unchecked`.
10. **Přepnutí** (D20). Nový snímek přejde do stavu `active`, předchozí
    aktivní do `dropped` — v jedné transakci. Teprve potom se předchozí
    databáze a její seznam smažou.

Chyba v krocích 5–9 novou databázi i seznam smaže, snímek skončí `failed`
s důvodem a **předchozí aktivní snímek zůstane beze změny**. `--dry-run`
udělá jen kroky 1–3 a nic nezapíše. Snímek, který zůstal ve stavu `loading`
po zabitém procesu, uklidí další `raw-load` téhož zdroje.

### Bezpečnost nahrání cizího dumpu

- **Dočasný účet** má práva jen na novou databázi. Kdyby dump obsahoval
  `USE` nebo `CREATE DATABASE`, nezasáhne nic jiného. Účet zmizí vždy,
  i při chybě.
- Přihlašovací údaje jdou jen přes dočasný option file 0600 v `tmp/` zdroje
  dat, nikdy argumentem ani proměnnou prostředí. Klient čte **jen ten
  soubor** (`--defaults-file`), cizí `~/.my.cnf` mu jiný účet nepodstrčí.
- Klient běží s `--binary-mode` — příkazy klienta ve vstupu (`system`,
  `source`, `\!`) se nevykonají — a s `--max-allowed-packet=1G`.
- SQL mód se bere z hlavičky dumpu, takže projdou i nulová data starších
  zdrojů (`0000-00-00`).
- Práva na surovou databázi se udělují s escapovaným názvem (`a\_b`) —
  bez escapu je `_` v `GRANT` zástupný znak.

## 5a. Tajemství

Surová vrstva je úplná kopie cizího systému, takže nese i jeho tajemství —
API tokeny, hesla certifikátů, klíče. Surovou databázi přitom čte uživatel
zdroje dat i čtecí účty vývojářů. Platí proto dvě pravidla (D21, D39):

- **Tabulku, která je celá tajemství** (hesla, sessions), profil vynechá
  přes `excludeTables`.
- **Sloupec s tajemstvím v tabulce, která se převádí**, profil jmenuje
  v `redactColumns`. Balič ho zapíše do manifestu a `raw-load` ho vymaže
  **dřív, než komukoli přidělí čtení**.

Při balení se nemaže — `mysqldump` sloupec vynechat neumí. **Balík tedy
tajemství nese**: je čitelný jen pro vlastníka a po načtení se má smazat.

### Profil a manifest

Profil se používá napříč zdroji s různou sadou modulů. Tabulka, která ve
zdroji není nebo ji profil z dumpu vynechává, a sloupec, který v tabulce
není, se proto při balení jen přeskočí s varováním. Do
`database.redactColumns` manifestu jdou jen sloupce, které v dumpu opravdu
jsou. Názvy tabulek i sloupců se berou přesně, včetně velikosti písmen.

### Vymazání při načtení

Krok 6 načtení (`Raw\Load\ColumnRedactor`) běží přes admin spojení:

- Nejdřív zkontroluje všechny sloupce z manifestu. Sloupec, který v načtené
  databázi není, nebo není textového či binárního typu (`char`, `varchar`,
  `text` a příbuzné, `binary`, `varbinary`, `blob` a příbuzné), je **chyba
  načtení** a nic se nemaže.
- Každý sloupec vymaže jedním `UPDATE`. Hodnota je `NULL`, když ho sloupec
  připouští, jinak prázdný řetězec. U `binary(n)` jsou prázdnou hodnotou
  nulové bajty — kratší hodnotu server doplní nulami.
- Mění jen řádky, které něco nesou. Prázdný řetězec zůstává prázdným
  řetězcem a počet změněných řádků říká, kolik řádků tajemství opravdu mělo.
- **Kontrola:** po vymazání musí být počet řádků, kde sloupec není `NULL`
  ani prázdný, nula. Jinak je to chyba načtení.

Chyba jde stejnou cestou jako ostatní chyby po založení databáze: databáze
se smaže, snímek je `failed` a předchozí aktivní zůstává. Sloupec `NOT
NULL` s unikátním indexem nebo s kontrolou `CHECK` (v MariaDB i sloupec
typu `JSON`) vyprázdnit nejde — načtení skončí chybou se jménem sloupce
a tabulku je potřeba z dumpu vynechat.

Evidence snímku nese `redacted` (tabulka → sloupec → počet vymazaných
řádků). Zapisuje se vždy, i když nebylo co mazat.

### Podezřelé sloupce

Balič i načtení upozorní na sloupce, které **podle názvu vypadají jako
tajemství** a mezi vymazanými nejsou. Název obsahuje, bez ohledu na
velikost písmen: `passw`, `pwd`, `token`, `secret`, `apikey`, `api_key`,
`privatekey`, `private_key`, `salt` nebo `loginhash`.

- Balič pravidlo uplatní na dumpované tabulky a výsledek dá do
  `database.secretLikeColumns` manifestu. Je to jen předběžná informace.
- Načtení ho uplatní znovu na načtenou databázi a výsledek uloží do
  evidence (`secret_like_columns`). **Rozhoduje načtení.**
- Je to **varování, ne chyba** — pravidlo je záměrně hrubé. Sloupec, který
  tajemství opravdu nese, se doplní do profilu a načte se nový snímek.

Pravidlo je v každém jazyce na jednom místě: `SECRET_LIKE_PARTS` v baliči
a `Raw\SecretLikeColumns` v doplňku. Testy obou stran běží nad stejnou
sadou názvů `tests/Fixtures/raw/secret-like-columns.json`.

### Starší snímky

Snímek načtený dřív, než vymazání existovalo, má `redacted` prázdné
(`NULL`) a `raw-list` u něj hlásí, že vymazání neproběhlo. Zpětně se
nemaže — nahradí ho nový balík a nový snímek ten starý smaže (D20).

### Čtení surové vrstvy

Konektory i diagnostické dotazy čtou surovou vrstvu **výčtem sloupců,
nikdy `SELECT *`**, a sloupce s tajemstvím nečtou. Vymazání je pojistka,
ne důvod tajemství číst.

## 6. Evidence a životní cyklus

Dvě tabulky doplňku, obě `systemManaged` a v `keepOnReset`. Zapisuje jen
`Raw\RawRegistry`. Evidenci ukazuje `raw-list` a v aplikaci viewer **Zdroje
převodu** v sekci Import dat (snímky jsou tab jeho detailu) — viz
[import-converter.md](import-converter.md). Jediné, co na zdroji mění
člověk, je první převáděný rok.

| Tabulka | Obsah |
|---------|-------|
| `imports_core_sources` | kód, druh a ID zdroje, název, stav `open` / `locked`, kdo a kdy zamkl |
| `imports_core_snapshots` | zdroj, databáze, stav, čas snímku a načtení, manifest, počty tabulek a řádků, velikost, vymazaná tajemství a podezřelé sloupce (kap. 5a), přílohy |

**Stav snímku** (`Raw\SnapshotState`):

```
loading ──▶ active ──▶ dropped    (nahrazen novým snímkem / raw-drop)
   └──────▶ failed                (chyba načtení; databáze smazaná)
```

Zdroj má nejvýš jeden snímek `active` — převody čtou jen ten. Záznamy
zůstávají jako historie i po smazání surové vrstvy.

**Stav příloh** snímku (`Raw\AttState`):

| Stav | Význam |
|------|--------|
| `none` | balík seznam příloh nenesl |
| `unchecked` | seznam je uložený, kontrola ještě neběžela |
| `complete` | poslední `raw-att-check` nenašel chybějící soubor ani jinou velikost |
| `incomplete` | poslední kontrola něco našla |

**Zámek zdroje** (`raw-lock`): po rozhodném dni se zdroj zamkne a další
snímek nepřijme. Odemčení zatím není.

## 7. Přílohy

Přílohy surové vrstvy leží v `data-sources/{id}/raw/<kód>/att/` ve struktuře
zdroje, **na stejném filesystému jako `att/`** — převzetí přílohy do Nového
Shipardu pak může být hardlink (D11, D19).

Loader do `att/` surové vrstvy nikdy nezapisuje ani z něj nemaže. Plní ho
jen synchronizace příloh, maže `raw-drop`.

### Pravidla pro `rsync`

```bash
rsync -a --safe-links --chown=<uživatel>:<skupina> \
    <kořen příloh zdroje>/ \
    <server>:/opt/shipard/data-sources/<id>/raw/<kód>/att/
```

- **`-a --safe-links`** — symlinky mířící mimo strom se nepřenášejí.
- **Bez `--inplace`.** `rsync` pak zapíše do dočasného souboru a přejmenuje
  ho, takže změněný soubor dostane nový inode a hardlinky převzatých příloh
  zůstanou nedotčené.
- **Bez `--delete`.** V surové vrstvě se nic nesmaže.
- Vlastník přes `--chown`, nebo následně `shpd-server fix-permissions`
  (`raw/` hlídá stejně jako `att/`).
- Naplánovanou synchronizaci je potřeba **zastavit před `raw-drop` a po
  `raw-lock`**.

### Kontrola úplnosti (`raw-att-check`)

Porovná seznam aktivního snímku se soubory v `raw/<kód>/att/`:

- soubor ze seznamu chybí → `missing` (symlink místo souboru také),
- soubor má jinou velikost → `sizeMismatch`,
- soubor navíc → jen počet, není chyba (přílohy novější než snímek,
  dočasné soubory `rsync`).

Výsledek se uloží do evidence snímku. Kontrolní součty se neověřují —
integritu přenosu hlídá nástroj přenosu, hlubší kontrolu proti součtům
zdroje může dělat konektor. Příkaz jen čte a smí běžet souběžně se
synchronizací; výsledek pak platí k okamžiku kontroly.

## 8. Příkazy

Všechny v `shpd-ds`, jen se zapnutým doplňkem. Podrobně v
[`cli.md`](cli.md).

| Příkaz | Co dělá |
|--------|---------|
| `raw-load <balík> [--dry-run]` | načte snímek (kap. 5) |
| `raw-list [--json]` | zdroje, aktivní snímky, stav vymazání tajemství, stav příloh, neúspěšné pokusy |
| `raw-att-check <kód> [--json] [--show=<N>]` | úplnost příloh; exit 0 kompletní, 1 nálezy, 2 není co kontrolovat |
| `raw-lock <kód>` | zamkne zdroj — další snímek nepřijme |
| `raw-drop <kód> [--yes] [--force]` | smaže surové databáze zdroje i `raw/<kód>/`; zamčený zdroj jen s `--force` |

`raw-load` a `raw-drop` potřebují admin přístup k databázi (`server.json`),
ostatní příkazy ne.

## 9. Čtení pro převody

Převody čtou surovou vrstvu přes `Raw\RawSnapshotReader`:

```php
$reader = RawSnapshotReader::forSource($db, $dsConfig, 'oldShipard-11111111111111');
$rows = $reader->connection()->query('SELECT `id`, `name` FROM `persons`')->fetchAll();
$file = $reader->attachmentPath('2024/05/faktura.pdf');
if ($reader->attachmentState() !== AttState::Complete) { /* doklady počkají */ }
```

- `forSource()` najde **aktivní** snímek zdroje. Bez něj vyhodí
  `RawSnapshotUnavailable` se srozumitelnou zprávou.
- `connection()` — spojení na surovou databázi pod uživatelem zdroje dat,
  tedy jen `SELECT`.
- `attachmentPath()` — absolutní cesta v `raw/<kód>/att/`. Odmítne cestu,
  která z adresáře vyleze (`..`, absolutní cesta, symlink ven). Soubor
  existovat nemusí.
- `attachmentState()` — stav příloh aktivního snímku, čte se z evidence
  při každém volání.

Čte se výčtem sloupců, nikdy `SELECT *` (kap. 5a). Zápis služba nenabízí.
Čtenář drží snímek, který byl aktivní při
`forSource()` — po načtení dalšího snímku je potřeba nový.

## 10. Vazby na zbytek systému

Jádro doplněk nejmenuje. Surové databáze zná jen **podle vzoru názvu**
`<db zdroje dat>__raw_<n>` (`Core\Database\RawDatabaseNames`):

- **`ds-delete`** je najde podle vzoru (ne podle evidence, která už nemusí
  existovat), odebere jejich granty a smaže je před hlavní databází. Uklidí
  i dočasné účty, které zůstaly po zabitém načtení.
- **`ds-reset`** surovou vrstvu nemaže: evidence je v `keepOnReset`, surové
  databáze nejsou tabulkami zdroje dat a `raw/` se nečistí.
- **`ds-list --json`** nese u zdroje dat `rawDatabases` — počet surových
  databází (`null`, když se server nejde zeptat).
- **Vypnutí doplňku** je zablokované, dokud existuje aktivní snímek
  (`disableChecks`). Nejdřív `raw-drop`.
- **`doctor` a `fix-permissions`** hlídají `raw/` stejně jako `att/`.

## 11. Zálohy

Pravidlo (D24):

- **Dokud zdroj běží**, dá se surová vrstva kdykoli vyrobit znovu. Surové
  databáze a `raw/` do běžných záloh **nemusí**.
- **Po vypnutí zdroje** je surová vrstva jedinou kopií a zálohovat se
  **musí** — surové databáze i `raw/`, **včetně hardlinků** (nástroj zálohy
  je musí zachovat, jinak se převzaté přílohy uloží dvakrát).

Samotné nastavení záloh je věc provozu
([`operations/production.md`](operations/production.md) § 10).

## 12. Protokol brány

**Brána** `scripts/raw-pack/shpd-raw-export.py` běží na zdrojovém serveru
vedle baliče (D52). Server Nového Shipardu se k ní připojuje přes SSH
klíčem, který v `authorized_keys` otevírá jen vynucený příkaz
`serve --client=<klient>`. Tato kapitola je **zdroj pravdy pro klienta**
(přenos `sshGateway`). Instalaci a správu brány popisuje
[`scripts/raw-pack/README.md`](../scripts/raw-pack/README.md).

Verze protokolu je `shpd.raw.gateway.v1` (konstanta `PROTOCOL`). Brána ani
balič formát cizího systému neznají (D53).

### 12.1 Volání

Klient pošle požadavek jako příkaz SSH (`ssh <alias> <operace…>`), brána
ho čte ze `SSH_ORIGINAL_COMMAND`. Bez příkazu skončí s exit 2 a hláškou
`interactive login is not allowed`.

- **Klient** je jméno z řádku `authorized_keys`
  (`^[a-z0-9][a-z0-9.-]{0,62}$`). Požadavek ho nemění.
- **Zdroj** je kód `<kind>-<id>` (kap. 2). Operace nad zdrojem projde jen
  u zdroje, který má klient v registru brány povolený. Neznámý a nepovolený
  zdroj dávají stejnou chybu.
- **Odpověď** je JSON na stdout, jeden řádek. Na stderr jde průběh a chyby
  tvaru `ERROR: …`.

| Exit | Význam |
|------|--------|
| 0 | hotovo |
| 1 | operace selhala (balič, místo na disku, souběžné balení, chybí `rrsync`, neplatný registr brány) |
| 2 | neplatný nebo nepovolený požadavek |

U stažení vrací exit `rsync`.

### 12.2 Operace

| Požadavek | Vstup | Odpověď |
|-----------|-------|---------|
| `hello` | — | verze, klient a jeho zdroje |
| `pack <kód>` | profil baliče na stdin | vyrobený balík |
| `rsync --server --sender … . <cesta>` | — | proud `rsync` (kap. 12.3) |
| `clean <kód> <id>` | — | výsledek úklidu |

**`hello`**

```json
{
    "protocol": "shpd.raw.gateway.v1",
    "gateway": "1.0.0",
    "packers": { "mysql": "1.0.0" },
    "client": "shpd-dev-1",
    "sources": [
        { "code": "oldShipard-11111111111111", "name": "…",
          "synthetic": false, "hasAttachments": true }
    ]
}
```

- `gateway` je `GATEWAY_VERSION` brány. `packers` nese verzi baliče pro
  každý databázový stroj, který brána zná; `null` znamená, že balič chybí
  nebo neodpověděl.
- `sources` jsou jen zdroje povolené tomuto klientovi. `name` je `null`,
  když ho registr nenese. `hasAttachments` říká, že zdroj má v registru
  kořen příloh — bez něj `att/<kód>/` stáhnout nejde.

**`pack <kód>`**

- **Profil** (kap. 4) je JSON na stdin, nejvýš 1 MiB. Musí to být objekt
  jen s klíči `name`, `excludeTables`, `excludeTablePatterns`
  a `redactColumns`; jiný klíč je exit 2. Hodnoty kontroluje balič.
- Databázi, přístup k ní, kořen příloh, název, verzi a příznak `synthetic`
  bere brána ze svého registru. Klient je neovlivní.
- Souběžné balení téhož zdroje se odmítne (exit 1), nečeká.
- Před balením brána smaže předchozí balíky zdroje.
- Volné místo ve spoolu musí být aspoň polovina velikosti databáze, jinak
  exit 1 s oběma čísly.
- Výstup baliče jde na stderr jako průběh. Pevný časový limit balení nemá.

```json
{ "package": "20261201T101500Z-3fa9c1",
  "path": "pkg/oldShipard-11111111111111/20261201T101500Z-3fa9c1/",
  "files": 3, "bytes": 123456789 }
```

`package` je id balíku: UTC čas `YYYYMMDDTHHMMSSZ`, pomlčka a šest
hexadecimálních znaků. `path` je cesta pro stažení, `files` a `bytes` počet
a součet velikostí souborů balíku. Když balení selže, žádný balík nezůstane.

**`clean <kód> <id>`** smaže balík. Je idempotentní — balík, který
neexistuje, není chyba:

```json
{ "package": "20261201T101500Z-3fa9c1", "removed": true }
```

### 12.3 Stažení

Stažení dělá klient obyčejným `rsync` přes SSH:

```bash
rsync -a --partial-dir=.rsync-partial --timeout=600 -e "<ssh …>" \
    <alias>:pkg/<kód>/<id>/ <cíl>/
rsync -a --safe-links --partial-dir=.rsync-partial --timeout=600 -e "<ssh …>" \
    <alias>:att/<kód>/ <cíl>/
```

Pravidla, která hlídá brána:

- Požadavek musí začínat `rsync --server --sender` — tedy čtení ze zdroje.
  Zápis (`rsync` bez `--sender`) je exit 2.
- **Jediná cesta**, a to přesně jednoho ze dvou tvarů, včetně koncového
  lomítka:
  - `pkg/<kód>/<id>/` — hotový balík. Balík, který neexistuje nebo se
    teprve vyrábí, je exit 2.
  - `att/<kód>/` — kořen příloh zdroje. Zdroj bez kořene příloh je exit 2.
- Cesta s `..`, absolutní cesta, podadresář, jednotlivý soubor i víc cest
  jsou exit 2.
- Volby `--copy-unsafe-links`, `--copy-links` a `--copy-dirlinks` brána
  odmítá: symlink mířící ven z adresáře se nikdy nepřenese jako soubor.
- Volba smí nést jen znaky `A–Z a–z 0–9 = . , _ @ % + : / -`.

Pak brána cestu v požadavku přepíše na `.` a předá řízení
`rrsync -ro <adresář>`, kde adresář je adresář balíku ve spoolu, nebo kořen
příloh z registru. Ostatní volby `rsync` hlídá `rrsync` (mimo jiné zakáže
`-L` a mazání na zdroji). Když `rrsync` na zdrojovém serveru chybí, je to
exit 1 — holý `rsync` brána nepustí.

Stažení balík na zdroji nemění. Uklízí ho `clean`.

### 12.4 Životnost balíků

- Zdroj má ve spoolu nejvýš jeden hotový balík — nové balení ten
  předchozí smaže.
- Klient balík po stažení uklidí operací `clean`, i když stažení selhalo.
- Balíky starší než 24 hodin maže brána sama před každou operací.

### 12.5 Verze

`hello` vrací verzi protokolu, brány a baliče. Klient vyžaduje protokol
`shpd.raw.gateway.v1`; verze brány a baliče jsou informace pro člověka —
kopie v cizím repu (D53) může být starší než ta ve veřejném.

Změna, kterou starší klient nesnese (jiný tvar odpovědi, jiná pravidla
cest), znamená novou verzi protokolu. Nový nepovinný klíč v odpovědi ne.
