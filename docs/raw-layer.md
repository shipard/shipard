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
| 2 | — | **přenos balíku** |
| 3 | zdroj dat | **`shpd-ds raw-load <balík>`** |
| 4 | — | **synchronizace příloh** (`rsync`) do `raw/<kód>/att/` |
| 5 | zdroj dat | **`shpd-ds raw-att-check <kód>`** |

Kroky jdou udělat dvěma způsoby, se stejným výsledkem:

- **Automaticky** — `shpd-ds raw-fetch <kód>` udělá všech pět kroků jedním
  příkazem (D49). Zdroj dat musí být se vzdáleným zdrojem spárovaný
  (kap. 13).
- **Ručně** — balík a přílohy přenese člověk (D27), kroky 3 a 5 pustí sám.
  Postup krok za krokem je v
  [`scripts/raw-pack/README.md`](../scripts/raw-pack/README.md).

Přílohy se synchronizují **až po dumpu**. Přílohy ve zdroji jen přibývají,
takže po dumpu existuje každý soubor, na který snímek databáze odkazuje.
Snímek může být aktivní i s neúplnými přílohami — převody číselníků a osob
je nepotřebují, převody dokladů budou vyžadovat stav `complete`.

Automatický přenos obsluhuje na zdrojovém serveru **brána**
`shpd-raw-export` (D49, D52): server Nového Shipardu si přes ni nechá
vyrobit balík a stáhne ho i s přílohami. Pořadí kroků se nemění, balík
zůstává jediným kontraktem a `raw-load` je stejný pro obě cesty. Protokol
brány je v kap. 12, její klient a `raw-fetch` v kap. 13.

## 2. Zdroj převodu a jeho kód

**Zdroj převodu** je jeden cizí systém, ze kterého se do zdroje dat
nahrávají snímky. Jeho klíčem je **kód** `<kind>-<id>`:

- `kind` — druh systému, `[a-z][A-Za-z0-9]{1,30}` (např. `oldShipard`),
- `id` — ID zdroje v tom systému, `[A-Za-z0-9-]{1,40}`.

Kód je klíč v evidenci a zároveň název adresáře `raw/<kód>/`. V názvu
databáze se neobjevuje. Jediné místo tvaru je `Raw\SourceCode`.

**Zdroj dat má nejvýš jeden otevřený zdroj převodu** (#185 D75). Plán kroků
převodu a evidence oblastí jsou jedny na zdroj dat
([import-converter.md](import-converter.md) § 6a), a původ převedeného
záznamu nese jen druh zdroje, ne jeho id. Nový zdroj proto vznikne, jen
když žádný jiný otevřený není: `RawRegistry::createSource()` jinak hodí
`Raw\SourceLimitReached` s kódem otevřeného zdroje. `raw-load`
(`LoadPreflight`, i `--dry-run`), `raw-fetch` (před spojením se zdrojem)
a `raw-source set` (před zápisem `main.json`) to ověří předem
(`RawRegistry::refuseSecondOpenSource()`). Další zdroj jde přidat, až je
předchozí zamčený (`raw-lock`); zamčených zdrojů může být víc. Jediný
otevřený zdroj čte `RawRegistry::singleOpenSource()`.

## 3. Balík

Balík je adresář se třemi soubory (D17, D28) a nepovinným podadresářem
konfiguračních souborů zdroje (D74):

```
<balík>/
├── manifest.json
├── database.sql.gz
├── attachments.tsv      # jen seznam příloh: <relativní cesta>\t<bajty>
└── config/              # konfigurační soubory zdroje podle profilu, beze změny
    └── <cesta>          # např. config/config/appOptions.core.json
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
                     "files": 0, "bytes": 0 },    // celý blok nepovinný
    "configFiles": [                              // nepovinné; jen když je profil jmenuje
        { "path": "config/appOptions.core.json", "size": 0, "sha256": "…" },
        { "path": "config/other.json", "missing": true, "reason": "absent" },
        { "path": "config/config.json", "missing": true, "reason": "notProvided" }
    ]
}
```

Manifest **nenese počty řádků**. Čísla spočítaná baličem by nebyla ze
stejného okamžiku jako dump, takže je změří až načtení (`COUNT(*)`).
Chybějící `synthetic` znamená reálná data. Chybějící `redactColumns`
a `secretLikeColumns` (balík ze staršího baliče) znamenají prázdné objekty.

`configFiles` nese každý soubor, který profil jmenuje (kap. 4): buď
`size` + `sha256` souboru uloženého v balíku pod `config/<path>`, nebo
`"missing": true` u souboru, který balík nenese. Balík ze staršího baliče
pole nemá. Chybějící položka říká důvod v `reason`:

| `reason` | Význam |
|---|---|
| `absent` | soubor na zdroji neexistuje |
| `notProvided` | zdroj ho neposkytuje — registr brány ho nepovoluje (kap. 12), nebo balič neměl kořen konfigurace |

`reason` je nepovinné (balík z baliče, který ho ještě nepsal, ho nemá)
a smí ho nést jen chybějící položka. Jiná hodnota nebo `reason` u souboru,
který balík nese, je chyba validace.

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
  a součet velikostí sedí s manifestem,
- konfigurační soubory (D74): `configFiles` manifestu je seznam nejvýš 20
  různých bezpečných cest (`Raw\Package\ConfigFile` — jediné čtení seznamu
  z manifestu), každý nechybějící soubor v `config/` existuje, není symlink
  a sedí mu velikost i sha256; `reason` jen u chybějící položky a jen
  `absent` nebo `notProvided`. **Opačný směr se hlídá taky**: soubor
  v `config/`, který manifest nezná (i ten označený jako chybějící), je
  chyba — do zdroje dat se nedostane nic, co manifest nejmenuje.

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
- Konfigurační soubory profilu (`configFiles`, D74) kopíruje **před
  dumpem** z kořene `--config-root` beze změny do `config/<cesta>`
  a zapisuje je do manifestu s velikostí a sha256 zapsaných bajtů:
  - jen běžný soubor do 1 MB; symlink (i v cestě k souboru — skutečná
    cesta musí zůstat pod kořenem), adresář nebo větší soubor je **chyba
    balení**,
  - soubor, který na zdroji není, je v manifestu jako chybějící
    (`reason: absent`) a balení běží dál,
  - **s aspoň jedním `--config-allow=<cesta>`** kopíruje jen soubory
    profilu, které v seznamu jsou. Ostatní zapíše jako chybějící
    (`reason: notProvided`), varuje a **neotevře je**. Přepínač je
    opakovatelný, cesty mají stejná pravidla jako `configFiles` profilu
    a neplatná cesta je chyba. Předává ho brána z registru zdroje
    (kap. 12),
  - bez `--config-allow` (ruční balení na zdroji, profil i kořen dává
    člověk) jsou povolené všechny soubory profilu,
  - bez `--config-root` jsou všechny soubory profilu chybějící
    (`reason: notProvided`, varování),
  - **obsah se nemaže ani neupravuje** — viz kap. 5a.
- `--version` vypíše `<verze> <formát balíku>` (`PACKER_VERSION`). Balič se
  kopíruje i do cizích rep (D53), verzi proto čte i brána (kap. 12).

**Profil** říká, co do balíku nepatří (D21) — výchozí vynechá balast (logy,
cache), zbytek vezme celý —, které sloupce nesou tajemství (D39) a které
konfigurační soubory zdroje se přibalí (D74):

```json
{
    "name": "default",
    "excludeTables": ["sessions"],
    "excludeTablePatterns": ["%\\_log"],
    "redactColumns": { "bank_accounts": ["api_token"] },
    "configFiles": ["config/appOptions.core.json"]
}
```

`excludeTables` jsou přesné názvy, `excludeTablePatterns` vzory SQL `LIKE`,
`redactColumns` přesný název tabulky → neprázdný seznam přesných názvů
sloupců. `configFiles` jsou **vyjmenované** cesty relativně ke kořeni
konfigurace zdroje — nejvýš 20, každá nejvýš jednou, bez `..`, bez `\`,
bez zástupných znaků a ne absolutní; adresář ani vzor profil říct neumí.
Ukázka je v `scripts/raw-pack/profile.example.json`; profil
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
   zdroje se odmítne a nečeká. Zámek je znovu vstupitelný v rámci procesu
   (kap. 13.6).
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
   příloh je `unchecked`. **Konfigurační soubory zdroje** (D74) se
   zkopírují do `raw/<kód>/config/<id snímku>/<cesta>` — beze změny, jen
   ty, které manifest jmenuje, přes dočasný adresář a `rename`, s vlastníkem
   zdroje dat (adresáře 0750, soubory 0640; `RawPaths::storeConfig()`).
10. **Přepnutí** (D20). Nový snímek přejde do stavu `active`, předchozí
    aktivní do `dropped` — v jedné transakci. Teprve potom se předchozí
    databáze, její seznam a konfigurační soubory smažou.

Souhrn příkazu (i `--dry-run`) má u balíku s konfigurací řádek `Config:`
— kolik souborů snímek nese a které profil chtěl, ale balík je nenese,
rozdělené podle důvodu (`not on the source` / `not provided by the
source`; balík bez `reason` jen `missing`). Stejně je ukazuje `raw-list`
a tab Snímky (na zdroji není / zdroj neposkytuje / chybí).
Chybějící soubor není chyba načtení; poradit si s ním musí konektor.

Chyba v krocích 5–9 novou databázi, seznam i konfigurační soubory smaže,
snímek skončí `failed` s důvodem a **předchozí aktivní snímek zůstane beze
změny**. `--dry-run` udělá jen kroky 1–3 a nic nezapíše. Snímek, který
zůstal ve stavu `loading` po zabitém procesu, uklidí další `raw-load` téhož
zdroje.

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

### Konfigurační soubory zdroje

Konfigurační soubory (`configFiles` profilu, D74) se **nevymazávají ani
neupravují** — snímek je nese přesně tak, jak byly na zdroji, a čte je
uživatel zdroje dat. Pravidlo podezřelých názvů se na obsah souborů
nevztahuje.

**O tom, které soubory smí ze zdrojového serveru ven, rozhoduje strana
zdroje** — seznam povolených souborů u zdroje v registru brány
(`configFiles`, kap. 12). Profil jen říká, co převod chce: soubor, který
registr nepovoluje, brána baliči nepustí a balík ho nese jako chybějící
s důvodem `notProvided`. Chyba v profilu ani napadený server Nového
Shipardu si tak nestáhnou soubor s přístupem k databázi, který leží pod
stejným kořenem.

Autor profilu dál jmenuje jen soubory s nastavením, které převod
potřebuje, a jmenuje je výčtem, ne vzorem — už to ale není jediná
pojistka. Správce zdroje do registru zapisuje jen soubory bez tajemství
(přístup k databázi, klíče, hesla). Při ručním balení bez brány
(`raw-pack-mysql.py` bez `--config-allow`) platí jen profil.

### Čtení surové vrstvy

Konektory i diagnostické dotazy čtou surovou vrstvu **výčtem sloupců,
nikdy `SELECT *`**, a sloupce s tajemstvím nečtou. Vymazání je pojistka,
ne důvod tajemství číst.

## 6. Evidence a životní cyklus

Tabulky doplňku jsou `systemManaged` a v `keepOnReset` — kromě výsledků
převodu po záznamech `imports_core_records`, které se po resetu staví
znovu s doklady ([import-converter.md](import-converter.md) § 6b). Zdroje
a snímky zapisuje jen `Raw\RawRegistry`, úlohy jen `Jobs\JobLog` (kap. 13.7).
Evidenci ukazuje `raw-list` a v aplikaci viewer **Zdroje
převodu** v sekci Import dat (snímky jsou tab jeho detailu) — viz
[import-converter.md](import-converter.md). Jediné, co na zdroji mění
člověk, je první převáděný rok.

| Tabulka | Obsah |
|---------|-------|
| `imports_core_sources` | kód, druh a ID zdroje, název, stav `open` / `locked`, kdo a kdy zamkl |
| `imports_core_snapshots` | zdroj, databáze, stav, čas snímku a načtení, manifest (z něj i seznam konfiguračních souborů — vlastní sloupec nemají), počty tabulek a řádků, velikost, vymazaná tajemství a podezřelé sloupce (kap. 5a), přílohy |
| `imports_core_jobs` | úlohy převodu na pozadí: druh, zdroj, režim, stav, kdo a odkud, fáze, průběh, výsledek (kap. 13.7) |

**Stav snímku** (`Raw\SnapshotState`):

```
loading ──▶ active ──▶ dropped    (nahrazen novým snímkem / raw-drop)
   └──────▶ failed                (chyba načtení; databáze smazaná)
```

Zdroj má nejvýš jeden snímek `active` — převody čtou jen ten. Záznamy
zůstávají jako historie i po smazání surové vrstvy.

Soubory zdroje převodu v adresáři zdroje dat:

| Cesta | Obsah | Životnost |
|-------|-------|-----------|
| `raw/<kód>/att/` | přílohy, plní `rsync` (kap. 7) | společné všem snímkům zdroje |
| `raw/<kód>/lists/<id snímku>.tsv` | seznam příloh snímku | se snímkem |
| `raw/<kód>/config/<id snímku>/` | konfigurační soubory zdroje (D74) | se snímkem — nahrazený, selhaný i přerušený snímek je ztrácí |

`raw-drop` maže celý `raw/<kód>/`.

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

`raw-fetch` tato pravidla dodržuje sám: stahuje ze zdroje (`<alias>:att/<kód>/`),
bez `--inplace` a `--delete`, a pod rootem s `--chown` na vlastníka zdroje
dat (kap. 13.4).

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
| `raw-list [--json]` | zdroje, aktivní snímky, stav vymazání tajemství, konfigurační soubory snímku, stav příloh, neúspěšné pokusy |
| `raw-att-check <kód> [--json] [--show=<N>]` | úplnost příloh; exit 0 kompletní, 1 nálezy, 2 není co kontrolovat |
| `raw-lock <kód>` | zamkne zdroj — další snímek nepřijme |
| `raw-drop <kód> [--yes] [--force]` | smaže surové databáze zdroje i `raw/<kód>/`; zamčený zdroj jen s `--force` |
| `raw-source list\|set\|unset` | párování zdroje převodu se vzdáleným zdrojem v `main.json` (kap. 13.3) |
| `raw-fetch <kód> [--att] [--dry-run] [--no-maps-refresh] [--job=<id>]` | stáhne a načte snímek spárovaného zdroje, stáhne a zkontroluje přílohy a obnoví mapy (kap. 13.5); běh se zapisuje do evidence úloh (kap. 13.7); exit 0 hotovo a přílohy kompletní, 1 jinak |
| `raw-ssh-key` | vypíše veřejný SSH klíč serveru; když chybí, vyrobí ho (kap. 13.4) |
| `raw-remote-check <alias>` | zavolá `hello` na bráně zdrojového serveru: verze a povolené zdroje |

`raw-load`, `raw-drop` a `raw-fetch` (bez `--att` a `--dry-run`) potřebují
admin přístup k databázi (`server.json`), ostatní příkazy ne.

## 9. Čtení pro převody

Převody čtou surovou vrstvu přes `Raw\RawSnapshotReader`:

```php
$reader = RawSnapshotReader::forSource($db, $dsConfig, 'oldShipard-11111111111111');
$rows = $reader->connection()->query('SELECT `id`, `name` FROM `persons`')->fetchAll();
$file = $reader->attachmentPath('2024/05/faktura.pdf');
if ($reader->attachmentState() !== AttState::Complete) { /* doklady počkají */ }
$options = $reader->configJson('config/appOptions.core.json');   // ?array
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
- `configFile(cesta)` / `configJson(cesta)` — konfigurační soubor zdroje
  (D74) pod cestou, jak ji jmenuje profil baliče: text beze změny, nebo
  rozložený JSON (objekt či pole). **`null` není chyba** — soubor profil
  nejmenoval, na zdroji chyběl, nebo ho zdroj neposkytuje; konektor má
  sáhnout po náhradním zdroji údaje. `RawSnapshotUnavailable` (s cestou a kódem zdroje) padá jen
  u souboru, který snímek podle manifestu nese, ale nejde přečíst, a u
  `configJson()` nad obsahem, který není platný JSON. Seznam i s chybějícími
  dává `configFiles()`. První čtenář je konektor s rozhraním
  `Connector\SettingsSource` — návrhy parametrů zdroje dat pro oblast
  Parametry ([import-converter.md](import-converter.md) § 2, § 6a);
  soubor, který nejde přečíst, nechá oblast neaktuální a detail oblasti
  řekne proč.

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
- **`doctor` a `fix-permissions`** hlídají `raw/` stejně jako `att/`
  a SSH identitu serveru `/etc/shipard/ssh/` (kap. 13.4).
- **`main.json`** nese párování zdrojů v sekci `importSources`. Jádro ji
  nevykládá, jen podá (`DataSourceConfig::section()`).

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
(přenos `sshGateway`, kap. 13.4). Instalaci a správu brány popisuje
[`scripts/raw-pack/README.md`](../scripts/raw-pack/README.md).

Verze protokolu je `shpd.raw.gateway.v1` (konstanta `PROTOCOL`). Brána ani
balič formát cizího systému neznají (D53).

**Registr brány** (`registry.json`) nese u každého zdroje, co o něm brána
ví: databázi, kořen příloh, povolené klienty a konfiguraci zdroje (D74) —
kořen `configRoot` a **`configFiles`**, seznam souborů relativně ke kořeni,
které zdroj smí poskytnout. Zapisuje je správce nebo adaptér systému (D53)
příkazem `source set … --config-root=<cesta> --config-file=<cesta>…`:

- `configRoot` a `configFiles` jsou buď oba, nebo žádný; jinak je registr
  neplatný a brána neprovede žádnou operaci,
- cesty mají stejná pravidla jako `configFiles` profilu (kap. 4): relativní,
  bez `..`, `.`, prázdných segmentů, zpětného lomítka, řídicích
  a zástupných znaků, 1–20 cest, každá nejvýš jednou,
- `source set` záznam přepisuje celý — bez obou přepínačů zdroj konfiguraci
  přestane poskytovat.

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
    "gateway": "1.1.0",
    "packers": { "mysql": "1.1.0" },
    "client": "shpd-dev-1",
    "sources": [
        { "code": "oldShipard-11111111111111", "name": "…",
          "synthetic": false, "hasAttachments": true,
          "configFiles": ["config/appOptions.core.json"] }
    ]
}
```

- `gateway` je `GATEWAY_VERSION` brány. `packers` nese verzi baliče pro
  každý databázový stroj, který brána zná; `null` znamená, že balič chybí
  nebo neodpověděl.
- `sources` jsou jen zdroje povolené tomuto klientovi. `name` je `null`,
  když ho registr nenese. `hasAttachments` říká, že zdroj má v registru
  kořen příloh — bez něj `att/<kód>/` stáhnout nejde. `configFiles` jsou
  konfigurační soubory, které zdroj smí poskytnout (seznam z registru);
  zdroj bez konfigurace má prázdný seznam a brána starší než 1.1.0 klíč
  neposílá. Klient z něj při kontrole spojení řekne, které soubory profilu
  zdroj neposkytne (kap. 13.4).

**`pack <kód>`**

- **Profil** (kap. 4) je JSON na stdin, nejvýš 1 MiB. Musí to být objekt
  jen s klíči `name`, `excludeTables`, `excludeTablePatterns`,
  `redactColumns` a `configFiles`; jiný klíč je exit 2. Hodnoty kontroluje
  balič. **Brána 1.0.0 klíč `configFiles` nezná** a profil s ním odmítne.
- Databázi, přístup k ní, kořen příloh a konfigurace, název, verzi
  a příznak `synthetic` bere brána ze svého registru. Klient je neovlivní.
- **Brána je bezpečnostní hranice** (D74): baliči pustí jen soubory, které
  zdroj v registru povoluje. Když profil nějaké `configFiles` jmenuje
  a záznam zdroje konfiguraci má, předá baliči `--config-root` a za každý
  povolený soubor `--config-allow=<cesta>`. Soubor profilu mimo seznam
  balík nese jako chybějící s důvodem `notProvided`; celý profil se
  neodmítá, protože stejný profil slouží všem zdrojům.
- Zdroj bez konfigurace v registru nedostane ani jedno — všechny soubory
  profilu jsou chybějící s důvodem `notProvided`.
- Mimo kořen se klient nedostane: cesty jsou vyjmenované, relativní
  a balič odmítne symlink.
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
a součet velikostí souborů balíku včetně konfiguračních souborů v `config/`
— ty se stahují s balíkem. Když balení selže, žádný balík nezůstane.

**`clean <kód> <id>`** smaže balík. Je idempotentní — balík, který
neexistuje, není chyba:

```json
{ "package": "20261201T101500Z-3fa9c1", "removed": true }
```

### 12.3 Stažení

Stažení dělá klient obyčejným `rsync` přes SSH:

```bash
rsync -a --info=progress2 --partial-dir=.rsync-partial --timeout=600 -e "<ssh …>" \
    <alias>:pkg/<kód>/<id>/ <cíl>/
rsync -a --safe-links --info=progress2 --no-inc-recursive --partial-dir=.rsync-partial --timeout=600 -e "<ssh …>" \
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

**Brána a balič 1.1.0** (D74) přidávají konfigurační soubory: klíč profilu
`configFiles`, `configRoot` a povolené soubory `configFiles` zdroje
v registru (`source set --config-root --config-file`), `configFiles`
v `hello`, přepínač baliče `--config-allow` a pole `configFiles` manifestu
s důvodem chybějící položky (`reason`). Protokol se nemění — starší klient nový
klíč odpovědi ignoruje a starší `raw-load` nové pole manifestu také.
Opačně to neplatí: **brána 1.0.0 profil s `configFiles` odmítne**, takže
se brána a balič na zdrojovém serveru aktualizují dřív, než profil
konektoru soubory začne jmenovat. Klient to ověřuje už v kontrole spojení
(`SshGatewayTransport::CONFIG_FILES_SINCE`): profil s `configFiles` proti
starší bráně je chyba s radou bránu aktualizovat; soubory profilu, které
zdroj neposkytne, jsou jen informace (budou chybět).

## 13. Přenos

**Přenos** je způsob, jak se balík a přílohy dostanou ze zdroje na server
Nového Shipardu (D49–D51). Pořadí kroků (kap. 1) řídí doplněk a je pro
všechny přenosy stejné; přenos řeší jen dopravu. Tři věci spolu určují,
jak se zdroj stahuje:

| Co | Kde | Kdo to říká |
|----|-----|-------------|
| druhy přenosu, které zdroj dat zná | registr `importTransports` | moduly |
| přenosy, které druh zdroje podporuje, a jejich parametry | nabídka konektoru | konektor |
| se kterým vzdáleným zdrojem je zdroj dat spárovaný | `importSources` v `main.json` | správce příkazem `raw-source` |

Snímek jde načíst příkazem `raw-fetch` (kap. 13.5) i **z aplikace** —
akcí v detailu zdroje, která tentýž příkaz pustí jako úlohu na pozadí
(kap. 13.7, D57–D63). Plánované stahování přijde později (D56).

### 13.1 Registr přenosů

Modul deklaruje druh přenosu polem `importTransports` v `module.jsonc`
(`{id, class}`, [modules.md](modules.md) kap. 5). `ConfigCompiler` skládá
registrace aktivních modulů do cfgItem `core.imports.transports`; instance
staví `Transport\ImportTransports::fromConfig()`. První druh `sshGateway`
registruje sám doplněk.

Třída má rozhraní `Transport\ImportTransport` a vzniká bez argumentů
konstruktoru:

| Metoda | Co dělá |
|--------|---------|
| `checkOffer(params)` | zkontroluje parametry z nabídky konektoru |
| `checkSettings(settings)` | zkontroluje nastavení párování |
| `check(FetchContext)` | ověří spojení a povolení; nic nemění |
| `fetchPackage(FetchContext, targetDir, progress)` | dostane balík do lokálního adresáře |
| `cleanupPackage(FetchContext, FetchedPackage)` | uklidí balík na zdroji |
| `syncAttachments(FetchContext, attDir, progress)` | dostane přílohy do `raw/<kód>/att/` |

- Metody `check*` vracejí seznam problémů. Prázdný seznam znamená v pořádku.
- `FetchContext` nese kód zdroje, nastavení párování, parametry nabídky,
  konfiguraci zdroje dat a cesty surové vrstvy.
- Krok, který se nepovede, hlásí přenos výjimkou `TransportFailed`.
- Rozhraní dnes pokrývá přenosy typu „stáhni“. Rozšíří se až s prvním jiným
  druhem (D50).

### 13.2 Nabídka konektoru

Které přenosy zdroj podporuje, říká jeho konektor volitelným rozhraním
`Connector\TransportOffering` (D51):

```php
public function transports(): array
{
    return [new TransportOffer('sshGateway', ['profile' => __DIR__ . '/../profile.json'])];
}
```

- `TransportOffer` nese druh přenosu a parametry. Parametry vykládá přenos.
- Konektor bez rozhraní podporuje jen ruční načtení (`raw-load`).
- Zdroj dat si při párování vybírá **jen z nabídky konektoru**.

### 13.3 Párování v `main.json`

```json
"importSources": {
    "oldShipard-11111111111111": { "transport": "sshGateway", "remote": "old-1" }
}
```

Klíč je kód zdroje převodu (kap. 2), `transport` druh přenosu a ostatní
klíče jeho nastavení — jednořádkové texty. Sekci vykládá jen
`Transport\ImportSourceSettings`. Neplatná položka je problém té položky:
ostatní platí dál a načtení konfigurace kvůli ní nespadne.

**Zapisuje jen `shpd-ds raw-source`** (D54), aplikace sekci jen čte:

```bash
shpd-ds raw-source set oldShipard-11111111111111 --transport=sshGateway --setting=remote=old-1
shpd-ds raw-source list
shpd-ds raw-source unset oldShipard-11111111111111
```

`set` párování zapíše, jen když projde všech pět kontrol
(`Transport\PairingResolver` — jediné místo pravidla, sdílí ho `raw-fetch`,
stránka Převod dat i detail zdroje):

1. druh zdroje má ve zdroji dat konektor,
2. konektor tento druh přenosu nabízí,
3. druh přenosu je v registru,
4. parametry z nabídky konektoru přenosu vyhovují (`checkOffer()`),
5. nastavení přenosu vyhovuje (`checkSettings()`).

Zamčený zdroj spárovat nejde. Zdroj převodu, který v evidenci chybí, `set`
založí — stránka Převod dat ho pak ukáže už před prvním snímkem. `unset`
odebere jen párování; evidence, snímky ani přílohy se nemění.

### 13.4 Přenos `sshGateway`

Klient brány `shpd-raw-export` (kap. 12), třída
`Transport\Ssh\SshGatewayTransport`.

| | Klíč | Význam |
|--|------|--------|
| nabídka konektoru | `profile` | absolutní cesta k profilu baliče (kap. 4). Soubor musí existovat a být JSON objekt jen s klíči, které přijme brána |
| nastavení párování | `remote` | jméno zdrojového serveru v `config` SSH identity, tvaru `[A-Za-z0-9][A-Za-z0-9._-]{0,62}` |

**SSH identita serveru** (D55) je v `/etc/shipard/ssh/`, jedna pro celý
server:

| Soubor | Vznik |
|--------|-------|
| `id_ed25519`, `id_ed25519.pub` | `shpd-ds raw-ssh-key` — vyrobí klíč, když chybí, a vypíše veřejný; existující nikdy nepřepíše |
| `config` | píše člověk: alias zdrojového serveru |
| `known_hosts` | píše člověk: ověřený klíč hostitele |

Adresář i soubory patří shipard-userovi (práva v
[operations/permissions.md](operations/permissions.md)); `/etc/shipard` je
rootův, takže první `raw-ssh-key` běží pod rootem. Nastavení nového
zdrojového serveru:

1. **Klíč tohoto serveru** (jednou). Příkaz vypíše veřejný klíč a návod
   pro zdrojový server:

   ```bash
   sudo shpd-ds raw-ssh-key
   ```

2. **Na zdrojovém serveru** klíč zapsat a zdroj povolit
   ([`scripts/raw-pack/README.md`](../scripts/raw-pack/README.md)):

   ```bash
   ./shpd-raw-export.py key add <klient> < klic.pub
   ./shpd-raw-export.py allow <kód> <klient>
   ```

3. **Alias zdrojového serveru** v `/etc/shipard/ssh/config`:

   ```
   Host old-1
       HostName old.example.com
       User shpd
       Port 22
   ```

4. **Klíč hostitele** stáhnout, **porovnat otisk** se zdrojovým serverem
   a teprve pak zapsat do `known_hosts`:

   ```bash
   ssh-keyscan -p 22 -t ed25519 old.example.com > /tmp/old-1.hostkey
   ssh-keygen -lf /tmp/old-1.hostkey
   # na zdrojovém serveru: ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub
   cat /tmp/old-1.hostkey >> /etc/shipard/ssh/known_hosts
   ```

5. **Kontrola** — verze brány, jméno klienta a povolené zdroje:

   ```bash
   shpd-ds raw-remote-check old-1
   ```

`ssh-keyscan` klíč jen stáhne — že patří zdrojovému serveru, řekne až
porovnání otisku. Soubory z kroků 3 a 4 mají patřit shipard-userovi
(`fix-permissions` je srovná). `known_hosts` se neplní automaticky.

**Převod zahájený z hostingu** kroky 1–5 neskládá ručně: detail starého
zdroje dat na hostingu má tab **Propojení** s hotovými příkazy
(`docs/hosting.md` §5.3d → Příkazy pro propojení, #191 D41). Klíč hostitele
v nich přijde přes přihlášení správce na zdrojový server, ne přes
`ssh-keyscan`, a blok aliasu nese navíc `HostKeyAlias <alias>` — klíč
hostitele se pak v `known_hosts` hledá pod jménem aliasu, i když `HostName`
nebo port míří jinam. Doplněk importu ty příkazy neskládá ani o nich neví;
cesty SSH identity drží shodné test doplňku hostingu.

**Volání `ssh`** je vždy argv, bez shellu (`Transport\Ssh\SshCommand`):

```
ssh -F /etc/shipard/ssh/config -o BatchMode=yes -o StrictHostKeyChecking=yes
    -o IdentitiesOnly=yes -o IdentityFile=/etc/shipard/ssh/id_ed25519
    -o UserKnownHostsFile=/etc/shipard/ssh/known_hosts -o UpdateHostKeys=no
    -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o ConnectTimeout=20
    -- <alias> <operace…>
```

- Volby z příkazové řádky mají přednost před `config`. Ruční konfigurace
  tak nepovolí dotazy, neověřeného hostitele ani jiný klíč.
- `UpdateHostKeys=no`: `ssh` soubor `known_hosts` nepřepisuje — pod rootem
  by mu změnilo vlastníka.
- Alias i slova požadavku mají pevný tvar a alias je až za `--`.
- Stderr brány jde na výstup příkazu po řádcích jako průběh, bez řídicích
  znaků.

**Stažení** dělá `rsync` přes totéž volání (`-e`), podle kap. 12.3:

- Balík jde do `tmp/raw-fetch/<kód>/<id>/` zdroje dat. Balík nese tajemství
  (kap. 5a), proto leží v privátním `tmp/` (0700, soubory 0600 včetně
  konfiguračních souborů v `config/`) a ne v `raw/`. Po načtení se **vždy smaže**, i po chybě. Co zůstalo po zabitém
  procesu, uklidí další `raw-fetch` téhož zdroje.
- Přílohy jdou do `raw/<kód>/att/` s `--safe-links`, bez `--inplace` a bez
  `--delete` (kap. 7). Pod rootem s `--chown` na vlastníka zdroje dat.

**Časové limity:** `hello` 60 s. `pack` pevný limit nemá, spojení hlídá
`ServerAliveInterval`. `rsync` má `--timeout=600` (nečinnost).

**Kontrola** (`check()`) zavolá `hello` a ověří:

- protokol je `shpd.raw.gateway.v1`,
- profil, který jmenuje `configFiles`, brána přijme — brána starší než
  `SshGatewayTransport::CONFIG_FILES_SINCE` (1.1.0) ho odmítá, takže je
  to chyba s radou aktualizovat bránu a balič (kap. 12.5),
- zdroj je mezi povolenými — jinak chyba řekne, co pustit na zdrojovém
  serveru (`shpd-raw-export allow <kód> <klient>`),
- zdroj, jehož aktivní snímek má neprázdný seznam příloh, přílohy nabízí
  (`hasAttachments`).

Jiná verze brány nebo baliče, než nese tento checkout
(`SshGatewayTransport::SHIPPED_*`), je jen informace (kap. 12.5). Informace
je i výčet konfiguračních souborů profilu, které zdroj podle `hello`
neposkytne (`configFiles` zdroje — brána 1.0.0 klíč nehlásí, položka, která
není platná cesta, se ignoruje): snímek vznikne a soubory budou v manifestu
chybějící. Když zdroj poskytne všechny, informace žádná.

### 13.5 `raw-fetch`

```bash
shpd-ds raw-fetch oldShipard-11111111111111 --dry-run   # jen párování a spojení
shpd-ds raw-fetch oldShipard-11111111111111             # snímek i přílohy
shpd-ds raw-fetch oldShipard-11111111111111 --att       # jen přílohy
shpd-ds raw-fetch oldShipard-11111111111111 --no-maps-refresh
```

Kroky řídí `Transport\RawFetcher`:

1. **Párování** projde kontrolami z kap. 13.3.
2. **Zdroj převodu** není zamčený.
3. **Zámek zdroje** se drží po celý běh (kap. 13.6).
4. **Kontrola přenosu** (`check()`). `--dry-run` končí tady a nic nezapíše.
5. **Snímek:** přenos nechá vyrobit balík a stáhne ho, balík se na zdroji
   uklidí, projde validací (kap. 3.3) a načte se (`RawLoader`, kap. 5) —
   v procesu, ne podprocesem. Lokální balík se smaže.
6. **Přílohy** se stáhnou, když má aktivní snímek jejich seznam.
7. **Kontrola příloh** proti seznamu zapíše výsledek do evidence jako
   `raw-att-check`.
8. **Obnova map** (D62): po novém snímku se mapy zdroje obnoví stejně
   jako příkazem `import-maps-refresh` — ještě pod zámkem zdroje.
   Rozhodnutí člověka zůstávají.

- **`--att`** udělá jen kroky 1–4, 6 a 7. Vyžaduje aktivní snímek se
  seznamem příloh. Mapy neobnovuje.
- **Obnova map** běh neshodí: zdroj bez konektoru je jen poznámka, chyba
  obnovy varování — snímek už platí a mapy jde obnovit zvlášť.
  `--no-maps-refresh` krok vynechá.
- **Průběh** hlásí `Transport\FetchProgress` (`message` / `phase` /
  `bytes`): konzole vypisuje řádky, úloha na pozadí zapisuje fázi
  a průběh do evidence (kap. 13.7). Fáze je jméno kroku: `check`,
  `package`, `load`, `attachments`, `attachmentsCheck`, `maps`. Přenos
  dostává `FetchProgress` místo funkce.
- **Třída dat** (D22): zdroj dat `free` odmítne zdroj, který podle přenosu
  nese reálná data, už v kroku 4 — dřív, než se začne balit.
- **Chyba před přepnutím snímku** (balík, validace, načtení) končí exit 1.
  Dosavadní aktivní snímek zůstává a stažený balík je smazaný.
- **Chyba po přepnutí** (přílohy) nový snímek nevrací: příkaz vypíše jeho
  souhrn, kontrola příloh proběhne a exit je 1. Přílohy dotáhne
  `raw-fetch <kód> --att`.
- **Exit:** 0 = hotovo a přílohy kompletní (nebo snímek seznam nemá),
  1 = chyba nebo neúplné přílohy.
- **Výstup:** řádky průběhu s časem, souhrn snímku jako u `raw-load`,
  kontrola příloh jako u `raw-att-check`, výsledek obnovy map a trvání
  kroků.
- **Log** nese kód zdroje, krok, trvání a velikosti. Nic z obsahu dat.

### 13.6 Zámek zdroje

`Raw\RawSourceLock` (`flock` na `raw/<kód>/.lock`) je **znovu vstupitelný
v rámci procesu**: `raw-fetch` ho drží po celý běh a načtení snímku ho
uvnitř bere znovu. Držené zámky eviduje statický registr podle skutečné
cesty souboru, vzor `Core\Server\DataSourceUpgradeLock`.

- Souběžný `raw-load`, `raw-drop`, `raw-lock` nebo druhý `raw-fetch` téhož
  zdroje z jiného procesu se odmítne a nečeká.
- `raw-att-check` zámek nebere — jen čte.
- Podprocesy (`ssh`, `rsync`, klient databáze) zámek nedědí.

### 13.7 Úlohy na pozadí

Načtení snímku trvá minuty až desítky minut, proto z aplikace běží jako
**úloha na pozadí** (D57–D63). Request nic nestahuje: ověří podmínky,
založí řádek evidence a pustí odpojený proces — stejný příkaz jako
z konzole.

```
akce „Načíst nový snímek“ ─▶ JobLog::start() ─▶ JobSpawner
                                                   │  shpd-ds raw-fetch <kód> --job=<id> [--att] --no-ansi
                                                   ▼
                              takeOver() ─ phase() / progress() … ─ finish(done | failed)
```

**Evidence `imports_core_jobs`** je obecná. Jediný zápis je `Jobs\JobLog`;
druhy úloh (`imports.core.jobKinds`, `Job::KINDS`):

| Druh | Režimy | Fáze | Příkaz |
|------|--------|------|--------|
| `fetch` — Načtení snímku | `snapshot`, `attachments` | `check`, `package`, `load`, `attachments`, `attachmentsCheck`, `maps` | `raw-fetch <kód> --job=<id> [--att]` |
| `rebuild` — Přestavět z rozhodnutí (D72, #196 D146; do té doby `restart`, přejmenuje `Jobs\JobsProvisioner`) | `all` | `reset`, `upgrade`, `maps`, `convert`, `records` | `import-rebuild <kód> --job=<id>` |
| `startOver` — Začít od začátku (#196 D146–D150) | `all` | `discard`, `reset`, `upgrade` | `import-start-over <kód> --job=<id>` |
| `records` — Převod záznamů (D113, D118) | `convert`, `check` | `records`, `recordsCheck` | `import-convert <kód> --area=<id> --job=<id> [--dry-run]` |

Přestavět z rozhodnutí resetuje zdroj dat v režimu převodu, pustí `ds-upgrade`,
obnoví mapy a fází `convert` znovu založí z rozhodnutí oblastí, co převod
spravuje ([import-converter.md](import-converter.md) § 8). Výsledek
`done` nese souhrn v hlášce (počet smazaných tabulek, výsledek obnovy map
a převod po oblastech — založeno, aktualizováno, archivováno, obnoveno,
nálezy; nález převodu je varování, ne selhání úlohy). Z konzole fázi
`convert` vynechá `--no-convert`;
sloupce `snapshot` a `att_state` jsou jen pro načtení snímku.
Začít od začátku před resetem zahodí rozhodnutí převodu (fáze `discard`,
`Areas\ConversionDiscard`) a mapy ani převod nemá — převod pak začíná
Úvodním nastavením (tamtéž).

**Převod záznamů** převádí (režim `convert`) nebo kontroluje bez zápisu
do cíle (režim `check`) doklady jedné oblasti záznamů
([import-converter.md](import-converter.md) § 6b). Úloha nese oblast ve
sloupci `area` — `takeOver()` ji porovnává jako druh, zdroj a režim —
a průběh **počtem záznamů**: sloupce `progress_done` / `progress_total`
jsou společné, jednotku říká fáze (`Job::progress()` vrací
`{done, total, unit}` s `unit` = `bytes` ve fázích stahování a `count` ve
fázích `records` / `recordsCheck`). `JobRun::count()` zapíše první
a poslední hlášení vždy, ostatní nejvýš jednou za 5 s. Úloha končí `done`
i se záznamy s nálezem (hláška pak začíná „Warning:“) — nálezy jsou ve
výsledcích po záznamech, ne v úloze. Přestavět z rozhodnutí převádí záznamy jako svou
poslední fázi `records` v témže procesu.

| Krok | Co dělá |
|------|---------|
| `start()` | založí `running`; že pro zdroj neběží jiná úloha, ověří v transakci se zámkem řádku zdroje (`JobConflict`) |
| `takeOver()` | proces převezme řádek — jen `running`, dosud nepřevzatý, stejného druhu, zdroje a režimu; zápis je podmíněný |
| `phase()` | fáze běhu; průběh předchozí fáze se zahodí |
| `progress()` | stažené bajty, nebo hotové záznamy, a celek — nejvýš jednou za 5 s |
| `finish()` | `done` / `failed`, aktivní snímek, stav příloh, hláška a u chyby konec výpisu (4 kB) |

- **Běh z konzole se eviduje také** (původ `cli`, uživatel systému):
  řádek si příkaz založí sám, rovnou převzatý. `--dry-run` se neeviduje;
  konzole běží bez záznamu jen tehdy, když zdroj dat tabulku ještě nemá
  nebo zdroj není v evidenci.
- **`--job=<id>`** převezme úlohu založenou aplikací. Když převzít nejde,
  příkaz končí exit 1 a nic nestahuje.
- **Výsledek:** `failed` je výjimka běhu nebo nepovedené stažení příloh;
  `done` je všechno ostatní — i neúplné přílohy nebo varování obnovy map,
  to říká `att_state` a hláška.
- **Úloha drží zámek zdroje** od převzetí po zápis výsledku
  (`Jobs\JobRun` — společný běh všech druhů; `RawFetcher` ho uvnitř bere
  znovu). Jinak by mezi uvolněním zámku a zápisem výsledku vypadala jako
  přerušená. Zámek zároveň brání tomu, aby se během přestavby nebo Začít od začátku načítal
  snímek.
- **Úlohu zatím nejde zrušit** (D63). Zbytky po zabitém procesu uklidí
  další běh.

**Přerušeno** se neukládá, odvozuje ho `Jobs\Job::effectiveState()`:

| Úloha `running` | Stav pro čtenáře |
|-----------------|------------------|
| mladší než 30 s | běží — na zámek se nikdo neptá, proces teprve startuje |
| nikdo ji do 30 s nepřevzal | přerušeno (proces se nespustil nebo spadl před převzetím) |
| převzatá a zámek zdroje někdo drží | běží |
| převzatá a zámek zdroje nikdo nedrží | přerušeno |

Jestli zámek někdo drží, zjišťuje `RawSourceLock::isHeldAt()` — soubor
nezakládá. Přerušená úloha nové nepřekáží.

**Spuštění** (`Jobs\JobSpawner`, vzor `Core\Module\AddonChangeSpawner`):
odpojený proces v adresáři zdroje dat, výpis do `imports-jobs.log` vedle
logu aplikace (ne do `tmp/`). Nepovedený spawn úlohu hned uzavře jako
`failed`. Proces běží pod uživatelem PHP-FPM: čte SSH identitu
v `/etc/shipard/ssh/` i admin přístup k databázi ze `server.json`
a `sudo` nepotřebuje.

Request PHP-FPM nemá `PATH` (`clear_env`), odpojený proces proto dostane
pevný systémový `PATH` (`Core\Process\SystemPath::DEFAULT`, stejný jako
cron) a najde `ssh`, `rsync` i klienta databáze stejně jako z konzole;
z konzole se `PATH` dědí beze změny (D64). Nástroje se v PHP hledají jen
přes `SystemPath::findTool()` — klienta databáze tak hledá i `raw-load`.

**Průběh stahování** dává `rsync --info=progress2` (u příloh
s `--no-inc-recursive`, aby byl celek známý předem). Řádky průběhu
oddělené `\r` čte `RelayedProcess` ze stdout a `Transport\Ssh\RsyncProgress`
z nich bere přenesené bajty. Celek u balíku dává odpověď `pack`, u příloh
součet ze seznamu snímku (`att_bytes`). Přesnost je na procenta:
`rsync` počítá jen skutečně přenesené bajty, takže při opakovaném
stažení příloh, které už na místě jsou, průběh ke stu procent nedojde.

Co s úlohou dělá aplikace — akce, stavový řádek, detail zdroje — je
v [import-converter.md](import-converter.md) § 7.
