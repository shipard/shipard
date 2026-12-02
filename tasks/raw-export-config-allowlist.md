# Task: Brána — povolené konfigurační soubory zdroje v registru (D74)

**Stav:** hotovo — 2026-12-02 (#185 D74, navazuje na `import-setup-params.md`); ověřeno s taskem 55 ve starém Shipardu na zdrojovém serveru a dev serveru (viz „Výsledek ověření“)

**Issue:** #185 (D52, D53, D74; komentář s upřesněním D74 o povolených souborech)

**Cíl:** O tom, které konfigurační soubory smí ze zdrojového serveru ven,
rozhoduje **strana zdroje** (registr brány), ne profil, který posílá
klient.

**Proč:** v 1.1.0 brána předá baliči celý seznam `configFiles` z profilu
a balič zkopíruje cokoli pod `configRoot`. U starého Shipardu bude kořenem
adresář zdroje dat a pod ním leží `config/config.json` s heslem
k databázi. Chyba v profilu nebo napadený server Nového Shipardu by si ho
stáhly do surové vrstvy. Konfigurační soubory se při načtení nečistí.

Verze 1.1.0 zatím není pushnutá ani nasazená. Změna proto zůstává
v **1.1.0**: číslo verze, `CONFIG_FILES_SINCE` ani protokol se nemění.

## Před implementací přečti

- issue #185: D52, D53, D74 a komentáře k 3c
- `tasks/import-setup-params.md` (U1, U2, „Upřesnění při implementaci“
  N1–N3)
- `docs/raw-layer.md`: kap. 3.1 (manifest), 4 (balič a profil), 5a
  (Konfigurační soubory zdroje), 12 (protokol brány), 12.5 (verze)
- `scripts/raw-pack/README.md`: balič, brána, „Kopie v cizím repu“
- kód:
  - `scripts/raw-pack/shpd-raw-export.py` (`SOURCE_KEYS`, validace
    registru, `cmd_source_set`, `cmd_list`, `cmd_check`, `op_hello`,
    `read_profile`, `op_pack`)
  - `scripts/raw-pack/raw-pack-mysql.py` (`parse_config_files`,
    `copy_config_files`)
  - imports.core: `Transport/Ssh/GatewayHello.php`,
    `Transport/Ssh/SshGatewayTransport.php` (`check()`),
    `Command/RawRemoteCheckCommand.php`, `Raw/Package/ConfigFile.php`,
    `Command/RawListCommand.php`, `Ui/SourcesViewer.php` (tab Snímky)

## Rozhodnutí (upřesnění D74, potvrzené 2026-12-02)

- **Povolené soubory jsou v registru brány** u záznamu zdroje. Zapíše je
  správce nebo adaptér systému (D53) při `source set`.
- **Brána pustí baliči jen povolené soubory.** Ostatní soubory z profilu
  jdou do manifestu jako chybějící s důvodem „zdroj neposkytuje“. Celý
  profil se neodmítá, protože stejný profil slouží všem zdrojům (N2).
- **`hello` vrací seznam povolených souborů** místo `hasConfig`.
  Kontrola spojení na klientovi z něj řekne, které soubory profilu zdroj
  neposkytne.

## Upřesnění pro implementaci

### U1 — Registr brány

- Záznam zdroje má nový klíč **`configFiles`**: seznam cest relativně ke
  `configRoot`. Platí pro ně stejná pravidla jako pro profil v baliči:
  relativní, bez `..`, `.`, prázdných segmentů, zpětného lomítka,
  řídicích a zástupných znaků, nejvýš 20, každá nejvýš jednou.
- **`configRoot` a `configFiles` jsou buď oba, nebo žádný.** Jinak je to
  problém validace registru (`load_registry`).
- **`source set`:**
  - nový opakovatelný přepínač `--config-file=<cesta>`,
  - `--config-root` bez `--config-file` a naopak je chyba,
  - záznam se dál přepisuje celý. Nápověda přepínačů a README to musí
    říct výslovně: kdo pustí `source set` znovu bez `--config-file`, zdroj
    konfiguraci přestane poskytovat.
- **`list`** vypíše u zdroje kořen konfigurace a povolené soubory.
- **`check`:**
  - nález je povolený soubor, kvůli kterému by balení selhalo: symlink
    (i v cestě), jiný než běžný soubor nebo soubor nad 1 MB, tedy stejná
    pravidla jako balič (N1),
  - soubor, který na zdroji není, nálezem není. Balení ho zapíše jako
    chybějící.

### U2 — `hello`

- U zdroje místo `hasConfig: bool` vrací **`configFiles: [cesty]`**.
  Zdroj bez konfigurace má prázdný seznam.

### U3 — `pack`

- Brána baliči předá `--config-root` jen tehdy, když profil nějaké
  `configFiles` chce **a** záznam zdroje je má. Zároveň pro každý povolený
  soubor záznamu předá **`--config-allow=<cesta>`**.
- Bez konfigurace v záznamu brána nepředá ani jedno. Balič pak všechny
  soubory profilu zapíše jako chybějící s důvodem `notProvided`.
- Brána je bezpečnostní hranice. Testy hlídají, že soubor z profilu,
  který registr nepovoluje, se do balíku nedostane: ani jako soubor, ani
  jeho obsah.

### U4 — Balič

- Nový opakovatelný přepínač **`--config-allow=<cesta>`** se stejnými
  pravidly cest.
- **S aspoň jedním `--config-allow`** balič kopíruje jen soubory profilu,
  které v seznamu jsou. Ostatní zapíše jako chybějící s důvodem
  `notProvided` a vypíše varování.
- **Bez `--config-allow`** (ruční balení na zdroji, profil i kořen dává
  člověk) platí dnešní chování: povolené jsou všechny soubory profilu.
- **Bez `--config-root`** jsou všechny soubory profilu chybějící
  s důvodem `notProvided`.
- **Manifest:** chybějící položka dostane **`reason`**:
  - `absent` — soubor na zdroji neexistuje,
  - `notProvided` — zdroj ho neposkytuje (není povolený, nebo balič nemá
    kořen konfigurace).

### U5 — Klient (imports.core)

- **`GatewayHello`** čte `configFiles` místo `hasConfig`. Chybí-li klíč
  (brána 1.0.0), seznam je prázdný. Položka, která není platná cesta,
  se ignoruje.
- **`SshGatewayTransport::check()`:** chyba pro profil s `configFiles`
  proti bráně starší než 1.1.0 zůstává. Informace o zdroji bez kořene
  konfigurace se mění na výčet: „zdroj X neposkytne konfigurační soubory
  profilu: a, b — budou zapsané jako chybějící“. Když zdroj poskytne
  všechny, informace žádná.
- **`raw-remote-check`** vypíše u zdroje povolené soubory.
- **Manifest (`ConfigFile`):** `reason` je volitelné, jen u chybějící
  položky, a jen `absent` nebo `notProvided`. Jiná hodnota nebo `reason`
  u přítomného souboru je chyba validace.
- **Zobrazení:** `raw-list` (text i JSON) a tab Snímky ukážou u
  chybějícího souboru důvod: „na zdroji není“ / „zdroj neposkytuje“.
  Starší balík bez `reason` ukáže jen „chybí“.

### U6 — Dokumentace

- **`docs/raw-layer.md`:**
  - kap. 3.1 — `reason` v manifestu,
  - kap. 4 — `--config-allow`,
  - kap. 5a „Konfigurační soubory zdroje“ — co smí ven, rozhoduje
    registr brány. Profil jen říká, co převod chce. Autor profilu dál
    jmenuje jen soubory bez tajemství, ale už to není jediná pojistka,
  - kap. 12 — registr, `hello`, `pack`,
  - kap. 12.5 — co přidává 1.1.0.
- **`scripts/raw-pack/README.md`:**
  - příklad a tabulka `source set` s `--config-file`,
  - `list` a `check`,
  - přepínač baliče `--config-allow`,
  - „Kopie v cizím repu“, krok 2: `--config-root` **a** všechna
    `--config-file`, se všemi dosavadními přepínači.
- **`tasks/import-setup-params.md`:** v řádku „Zbývá člověku“ a v hlavičce
  doplnit, že registr potřebuje `configRoot` i povolené soubory (odkaz
  na tento task).

## Mimo rozsah

- vymazávání tajemství v konfiguračních souborech
- kopie brány a baliče a adaptér ve starém Shipardu (task 55 v repu
  starého Shipardu, po pushi tohoto tasku)

## Kroky (commit strategie)

1. Brána a balič (U1–U4) + testy skriptů.
2. Klient (U5) + testy.
3. Dokumentace (U6), `python3 scripts/tasks-index.py`, stav tasku.

## Testy

**Skripty** (`scripts/raw-pack/tests/`):

- **registr:**
  - `configFiles` bez `configRoot` a naopak je chyba,
  - neplatná cesta (`..`, absolutní, zástupné znaky, zpětné lomítko),
    víc než 20 položek a duplicita jsou chyba,
- **`source set`:**
  - `--config-root` bez `--config-file` a naopak je chyba,
  - s oběma zapíše záznam,
  - opakované `source set` bez nich konfiguraci ze záznamu odebere,
- **`check`:** povolený symlink, adresář a soubor nad 1 MB jsou nález,
  chybějící soubor není,
- **`hello`:** `configFiles` se seznamem povolených, prázdný seznam
  u zdroje bez konfigurace,
- **`pack`:**
  - profil jmenuje `config/appOptions.core.json` i `config/config.json`
    a registr povoluje jen první. V balíku je jen první, druhý je
    v manifestu chybějící s `notProvided`. Obsah `config.json` není
    nikde v balíku ani ve výstupu,
  - zdroj bez konfigurace: balič dostane argv bez `--config-root`
    i `--config-allow`,
- **balič:**
  - `--config-allow` filtruje,
  - bez něj platí všechny soubory profilu,
  - neexistující povolený soubor má `absent`,
  - neplatná cesta v `--config-allow` je chyba.

**Unit:** `GatewayHello` (s `configFiles`, bez klíče, neplatná položka),
`SshGatewayTransport::check()` (výčet neposkytnutých souborů, nic, stará
brána), `ConfigFile` (`reason` platný, neplatný, u přítomného souboru).

**Integrační:** `raw-load` balíku s `reason`, `raw-list` ukáže důvod.

## Ověření

Dělá člověk po tasku 55 ve starém Shipardu (kopie a adaptér):
`check` a `list` na zdrojovém serveru, `raw-remote-check`
a `raw-fetch` na dev serveru, tab Snímky. Postup je v tasku 55.

## Hotovo když

- [x] registr, `source set`, `list`, `check`, `hello` a `pack` podle U1–U3
- [x] balič s `--config-allow` a `reason` v manifestu (U4)
- [x] klient a zobrazení (U5)
- [x] testy prochází, dokumentace a hlavičky tasků aktualizované
- [x] ověření (člověk, s taskem 55 ve starém Shipardu, 2026-12-02)

## Upřesnění při implementaci

- **Prázdný seznam `configFiles: []` v registru je neplatný** (1–20 cest).
  Brána tak s kořenem vždy předá aspoň jedno `--config-allow` a balič
  nespadne do ručního režimu „povoleno vše“; `pack` bez neprázdného
  seznamu nepředá ani kořen.
- **`--config-allow=<cesta>` jde jako jeden prvek argv** — cesta
  začínající pomlčkou tak nezmate čtení argumentů baliče.
- **Nepovolený soubor balič neotevře** — ani symlink nebo příliš velký
  soubor mimo seznam balení neshodí.
- **Pravidlo cest má brána ve vlastní kopii** (skripty se kopírují do
  cizího repa jednotlivě); shodu s baličem a limity hlídá test skriptů.
- **`raw-list --json`:** `config.missing` je `[{path, reason}]` místo
  seznamu cest (`reason` = `absent` / `notProvided` / `null` u balíku bez
  důvodu).
- **`check` brány hlásí i nečitelný povolený soubor.**
- **Hlášky příkazů zůstávají anglicky** jako okolní kód; česky je jen
  katalog tabu Snímky („na zdroji není“ / „zdroj neposkytuje“ / „chybí“).
- **Hranici hlídají dva testy:** test skriptů nad falešným baličem (argv)
  a integrační `RawFetchCommandTest` přes skutečnou bránu i balič — obsah
  nepovoleného souboru není ve snímku, v evidenci ani ve výstupu příkazu.

## Výsledek ověření (2026-12-02)

- **Zdrojový server starého Shipardu** (task 55): kopie 1.1.0 z commitu
  na `origin/stable`, `register` zdroje `2191…` zapsal kořen konfigurace
  a jediný povolený soubor `config/appOptions.core.json`, `check` bez
  nálezů.
- **Dev server Nového Shipardu**, zdroj dat převodu `54dw-o…`: kontrola
  spojení a načtení snímku prošly. Manifest nese jen povolený soubor,
  uložený s otiskem shodným s manifestem; soubor s přístupem k databázi
  zdroje ve snímku není. Oblast Parametry čte volbu ze souboru
  (`import-setup-params.md` → „Výsledek ověření“).
