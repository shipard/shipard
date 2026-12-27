# Záloha a obnova jednoho zdroje dat (#203, task 1)

**Stav:** naplánováno — zadání 2026-12-27 (#203 D1–D3, D6, D9)

> Zadání pro jednu session Claude Code. Design: #203 D1–D10 (komentář
> 2026-12-27). Když se zadání a kód nebo dokumentace rozcházejí, zastav se
> a řekni to.

## Kontext

Záloha dnes existuje jen jako ruční postup v `docs/migration-guide.md`
(tarball a `mysqldump`). Ostrý hosting (#191) potřebuje zálohu, ze které jde
zdroj dat skutečně obnovit, a mazání zdroje dat na produkci (#56 D10) ji
potřebuje před smazáním.

Zálohy se dělají ve čtyřech krocích (D10). Tenhle task je první: záloha
a obnova **jednoho** zdroje dat z příkazové řádky. Denní běh, brána pro
záložní server a export pro majitele na něm staví a sem nepatří.

Co se nemá opakovat ze starého Shipardu: výsledek `mysqldump` se nekontroloval
a neúspěšná záloha se tvářila jako hotová, dump nebyl konzistentní, heslo šlo
v argumentu příkazu a záloha nebyla šifrovaná.

## Cíl

1. `shpd-server ds-backup <id>` vyrobí šifrovanou zálohu zdroje dat za
   provozu, bez údržby.
2. `shpd-server ds-restore <záloha>` z ní zdroj dat obnoví: buď jako
   **kopii**, která nic neposílá ven, nebo jako **ostrý** zdroj dat.
3. Neúspěšná záloha nikdy nevypadá jako hotová.
4. `migration-guide.md` používá tyto příkazy místo ručního postupu.

## Mimo rozsah

- Denní běh přes všechny zdroje dat, mazání starých záloh, záloha
  `/etc/shipard/`, hlášení do hostingu a upozornění (task 2).
- Brána a záložní server (task 3). Tvar adresáře záloh a manifestu v tomhle
  tasku je ale kontrakt, který brána převezme.
- Export dat pro majitele (task 4).
- Obnova **přes existující** zdroj dat. Přijde s mazáním na produkci
  (#56 D10): smazat se zálohou a obnovit pod týmž ID.
- Povolení `ds-delete` na produkci (#56 D10) — `ds-backup` pro něj jen
  připraví přepínač `--with-attachments`.
- Jakékoli UI.

## Před implementací přečti

- `docs/migration-guide.md`, `docs/operations/production.md` kap. 10
- `docs/operations/secrets.md` (→ Backup, §5 tajemství zdroje dat)
- `docs/ds-state.md` (§3 zápis `state.json`, §8 přepínač cronu, D12)
- `docs/mail/outbound.md` → Pojistka zdroje dat
- `docs/raw-layer.md` kap. 11 (pravidlo záloh D24)
- `docs/operations/permissions.md` → Soubory zapisované pod rootem
- `src/Core/Process/StreamedProcess.php`, `SystemPath.php`
- `modules/imports/core/src/Raw/Load/DumpImporter.php` — vzor nahrání dumpu
  (option file 0600, `--defaults-file`, `--binary-mode`)
- `src/Core/Database/DatabaseManager.php`, `src/Command/Server/DsCreateCommand.php`
  (databáze, uživatel, vlastník souborů), `DsDeleteCommand.php` (preflight)
- `src/Core/Server/DataSourceUpgradeLock.php`, `PermissionSpec.php`,
  `FileOwnership.php`, `src/Core/Security/SecretsFileWriter.php`
- `src/Core/Config/ServerConfig.php` (`CORE_KEYS`), `DataSourceState.php`

## 1. Konfigurace serveru

Sekce `backup` v `server.json` — čte ji jádro, proto getter v `ServerConfig`
a klíč v `CORE_KEYS`; výklad v `Core\Backup\BackupConfig`:

```jsonc
"backup": {
    "dir": "/opt/shipard/backups",          // výchozí
    "recipients": ["age1…", "age1…"]        // veřejné klíče age, aspoň jeden
}
```

- **Bez platného příjemce se nezálohuje** — příkaz skončí chybou. Nešifrovaná
  záloha neexistuje ani jako volba, ani na vývojovém serveru (tam se použije
  testovací klíč).
- Příjemců smí být víc; zálohu otevře kterýkoli z jejich soukromých klíčů.
- Soukromý klíč na server nepatří. Příkaz odmítne hodnotu začínající
  `AGE-SECRET-KEY-` s jasnou hláškou, která ji nevypíše.
- `dir` nesmí ležet v adresáři zdrojů dat ani pod kořenem webu.
- Adresář patří uživateli Shipardu, `0700`, soubory `0600` — do
  `PermissionSpec::getGlobalEntries()`.

Šifruje program `age` (balík Ubuntu). Doplň ho do
`scripts/install-packages.sh`; `doctor` hlásí chybějící program a neplatnou
sekci — na produkci jako chybu, jinde jako varování. Chybějící sekce `backup`
je na produkci varování.

## 2. Podoba zálohy — `shpd.backup.dataSource.v1`

```
<dir>/<ds-id>/<id zálohy>/
├── manifest.json            nešifrovaný, bez tajemství a osobních údajů
├── database.sql.gz.age
├── files.tar.gz.age
└── attachments.tar.age      jen s --with-attachments
```

- **Id zálohy** = UTC čas `YYYYMMDDTHHMMSSZ`, pomlčka a šest hexadecimálních
  znaků (stejný tvar jako balík surové vrstvy).
- **Dva šifrované soubory místo jednoho:** dump i soubory jdou proudem rovnou
  do `age`, takže nešifrovaná data nikdy neleží na disku.
- **`files.tar.gz.age`** nese jen vyjmenované cesty, které existují:
  `config/main.json`, `config/state.json`, `secrets/`, `branding/`
  a vyrobený `attachments.tsv`. Nic jiného; nový soubor zdroje dat, který do
  zálohy patří, se přidá do jednoho seznamu v kódu.
- Do zálohy **nejdou** `config/configuration/` (znovu ji vyrobí `ds-upgrade`),
  `cache/`, `tmp/` ani `raw/`.
- **`attachments.tsv`** = relativní cesta, velikost a čas změny každého
  souboru v `att/`. Vyrábí se **až po dumpu**: na každou přílohu, o které
  databáze ví, tak v seznamu je řádek. Otisky se nepočítají, u desítek GB
  denně by to trvalo příliš dlouho.
- **`manifest.json`**: `format`, id zdroje dat, id zálohy, začátek a konec
  (UTC), verze a commit Shipardu, verze databázového serveru, seznam tabulek,
  soubory zálohy s velikostí a `sha256`, příjemci, `attachments`
  `{count, bytes, included}`, `raw` `{present, included: false}`. Název zdroje
  dat v něj nepatří.
- **Záloha vzniká v `<dir>/<ds-id>/.tmp-<id zálohy>/`** a na konečné jméno ji
  přejmenuje až poslední krok. Adresář se jménem zálohy je tedy vždy úplný.
  Při chybě se dočasný adresář smaže; zbytek po pádu starší než den uklidí
  další běh.

## 3. `shpd-server ds-backup <id> [--with-attachments] [--json]`

Práci dělá služba `Core\Backup\DataSourceBackup`, příkaz jen vypisuje —
stejnou službu zavolá denní běh i mazání.

1. **Kontroly:** platné ID, čitelný `main.json`, nastavený příjemce, programy
   `age`, `mariadb-dump` (jinak `mysqldump`) a `tar`, volné místo. Zdroj dat ve
   stavu `suspended` nebo v údržbě se zálohuje také.
2. **Zámek** `DataSourceUpgradeLock` po dobu dumpu — `ds-upgrade` mění schéma
   a rozbil by konzistentní čtení. Cron zdroj dat se zámkem přeskočí. Archivace
   příloh už zámek nedrží.
3. **Dump** pod účtem zdroje dat, ne administrátora: `--single-transaction`,
   `--quick`, `--hex-blob`, `--no-tablespaces`,
   `--default-character-set=utf8mb4`. Heslo jen přes dočasný option file
   `0600`, nikdy v argumentu.
   Proud `dump → gzip v PHP → age` jde přes `StreamedProcess`; chybí zdroj,
   který čte stdout podprocesu a hlídá jeho exit kód — nová třída
   v `Core\Process`, bez shellu.
4. **Dump je v pořádku, jen když** skončil s kódem 0 **a** na konci proudu je
   `-- Dump completed`. Jinak chyba, i když `age` skončil dobře.
5. Soubory a seznam příloh, s `--with-attachments` i přílohy.
6. Otisky, manifest, přejmenování.

Výstup: cesta, velikosti a doba; `--json` tentýž údaj strojově. Exit 0 jen
u úplné zálohy, jinak 1 a důvod. Zdroj dat s adresářem `raw/` dostane
upozornění, že surová vrstva v záloze není a po vypnutí zdroje převodu se
musí zálohovat zvlášť (#185 D24).

## 4. `shpd-server ds-restore <adresář zálohy>`

```
--identity=<soubor>      soukromý klíč age (povinné mimo --dry-run)
--attachments=<adresář>  přílohy stažené zvlášť; bez nich attachments.tar.age ze zálohy
--as-new                 obnovit pod novým ID vedle původního
--live                   ostrá obnova místo kopie
--dry-run                jen kontroly a plán
--yes                    bez dotazu
```

### Kopie, nebo ostrá obnova

**Bez `--live` vzniká vždy kopie**, i na produkci. `--live` projde jen na
serveru v režimu `production`, pod původním ID (nejde kombinovat s `--as-new`)
a po opsání ID, nebo s `--yes`.

Kopie má tyto vlastnosti:

- cron vypnutý (`state.json`), třída dat `realCopy`, i když byl originál
  `free`,
- `mail.safety` v `main.json` = `drop`,
- **zneplatněné přístupy** (#115 D12):
  - všechny sloupce typu `encrypted_text` = `NULL` — podle definic tabulek
    aktivních modulů, ne podle seznamu v kódu,
  - prázdné relace, jednorázové tokeny a transakce přihlášení, zneplatněné
    API klíče,
  - ze `secrets/` zůstane jen `secrets.key` (a nové `db.password`); zmizí i heslo relay pošty
    a tajemství poskytovatelů přihlášení a s nimi poskytovatelé v `main.json`.

Kopie proto neodešle poštu, nevolá AI a nemá certifikát evidence tržeb.
**Ověř testem, že evidence tržeb bez klíče nic neodešle** — kopie na
produkčním serveru nemá jinou pojistku. Když to neplatí, zastav se a řekni to.

Ostrá obnova nic nezneplatňuje.

### Postup

1. **Kontroly před zápisem:** manifest a jeho formát, otisky souborů, klíč
   zálohu otevře, cílový adresář, databáze ani uživatel neexistují, volné
   místo. Databázový server starší než v manifestu = varování.
2. **Soubory** do dočasného adresáře vedle cíle. Archiv se rozbalí jen podle
   seznamu z kapitoly 2: jiná cesta, absolutní cesta, `..`, symlink nebo
   hardlink = odmítnout celou obnovu.
3. `state.json` s údržbou `restore` **dřív, než adresář dostane konečné
   jméno** — zdroj dat je od prvního okamžiku zavřený.
4. **Databáze a uživatel** vznikají znovu s **novým heslem** (heslo ze zálohy
   se nepoužije). Dump se nahrává pod účtem zdroje dat, klientem
   s `--binary-mode`. Obecnou část `DumpImporter` přesuň do jádra
   a `imports.core` ji použije — nekopírovat.
5. Kontrola tabulek proti manifestu a dokončeného čtení z `age` (exit kód se
   zná až po posledním bloku).
6. Přílohy a kontrola proti `attachments.tsv`. Chybějící nebo jinak velké
   přílohy obnovu neruší: vypíše se jejich počet, seznam s `-v`, a příkaz
   skončí s exit 2.
7. S `--as-new` nové ID, databáze a uživatel v `main.json`.
8. U kopie zneplatnění přístupů, pak vlastník a práva podle `PermissionSpec`
   a `ds-upgrade`.
9. **Údržba zůstává zapnutá.** Příkaz vypíše další kroky: `doctor`,
   `ds-secrets-health`, `ds-state maintenance --off`.

Chyba v krocích 2–5 po sobě uklidí jen to, co obnova sama založila. Exit 0
hotovo, 1 selhalo, 2 hotovo s chybějícími přílohami.

## 5. Známá mez — napiš ji do dokumentace

`age` s veřejným klíčem chrání před čtením, ne před podvržením: zálohu umí
vyrobit každý, kdo zná veřejný klíč. Kdo ovládne záložní server, může
podstrčit vlastní. Proto kontrola cest v archivu, nahrání dumpu pod účtem
omezeným na jednu databázi a `--binary-mode`. Podpis zálohy se zváží s bránou
(task 3).

## 6. Testy

- **Unit:** `BackupConfig` (chybí, neplatný příjemce, soukromý klíč, adresář
  ve zdrojích dat), manifest, seznam cest archivu a odmítnutí cizích,
  podmínky `--live` a `--as-new`, zneplatnění podle definic tabulek.
- **Selhání dumpu:** podproces skončí chybou; skončí nulou bez koncové značky;
  `age` selže uprostřed — v žádném případě nevznikne adresář se jménem zálohy.
- **Integrační** nad volným zdrojem dat: záloha → obnova `--as-new` → stejné
  tabulky a počty řádků, přílohy sedí, `ds-secrets-health` u ostré obnovy
  projde a kopie nemá žádný vyplněný `encrypted_text`.
- Záloha běží, zatímco se do databáze zapisuje: projde a obnova sedí.
- Heslo k databázi, obsah tajemství ani soukromý klíč nejsou ve výstupu,
  v logu ani v argumentech procesů.

Integrační testy bez programu `age` se přeskočí s důvodem. Zdroje dat, které
při ověřování vzniknou, po sobě smaž; na kopie reálných dat se zápisem nesahej.

## 7. Dokumentace

- nový `docs/operations/backup.md` — vyrobení klíčů, `server.json`, záloha,
  obnova kopie i ostrá, co v záloze není, známá mez,
- `docs/migration-guide.md` — přenos přes `ds-backup --with-attachments`
  a `ds-restore`; ruční postup zmizí,
- `docs/operations/production.md` kap. 10, `docs/operations/secrets.md` → Backup,
  `docs/cli.md`, nápověda `shpd-server`, `docs/architecture.md`,
- `CLAUDE.md` — řádek dokumentu a oba příkazy,
- `docs/roadmap.md` M5.

## Kroky

1. `BackupConfig`, `PermissionSpec`, `doctor`, `install-packages.sh`.
2. Proces se čteným stdout, `DataSourceBackup`, `ds-backup`.
3. Přesun nahrávání dumpu do jádra (beze změny chování `raw-load`).
4. `DataSourceRestore`, kopie a ostrá obnova, `ds-restore`.
5. Dokumentace.

Každý krok = commit s testy.

## Hotovo když

- [ ] záloha volného zdroje dat jde vyrobit a obnovit pod novým ID a kopie
      se po vypnutí údržby otevře v prohlížeči včetně příloh
- [ ] bez soukromého klíče ze zálohy nejde přečíst nic kromě manifestu
- [ ] neúspěšný dump nezanechá adresář, který vypadá jako záloha
- [ ] kopie nic neposílá ven: pošta, AI ani evidence tržeb
- [ ] ostrá obnova mimo produkci a obnova přes existující zdroj dat skončí
      odmítnutím bez zápisu
- [ ] `raw-load` funguje jako dřív
- [ ] celá sada testů prošla, dokumentace a **Stav:** aktualizované

## Co ověří člověk

- [ ] na testovacím serveru: `apt install age`, skutečné klíče, záloha
      a obnova jednoho zdroje dat jako kopie
- [ ] soukromý klíč je na dvou oddělených místech mimo servery
