# Task: Převod — konfigurace zdroje v balíku a oblast Parametry (etapa 3c-1)

**Stav:** hotovo — 2026-12-02 (#185 D73, D74, etapa 3c-1); ověřeno na dev serveru se zdrojem `54dw-o…` (Převzít úvodní nastavení ze zdroje, snímek s konfigurací přes bránu 1.1.0 s povolenými soubory, viz „Výsledek ověření“)

**Issue:** #185 (D53, D67, D71, D73, D74; komentář k 3c)

**Cíl:** Krok 1 Úvodní nastavení se dá **převzít ze zdroje**:

- balík snímku nese vybrané konfigurační soubory zdroje (D74),
- konektor z nich navrhne parametry zdroje dat (vrstva C),
- nová oblast **Parametry** je zapíše stejnou validovanou cestou jako
  Nastavení,
- akce **Převzít úvodní nastavení ze zdroje** zvolí nerozhodnutým
  oblastem kroku 1 způsob „ze zdroje“ a převede je (D73).

Konektor starého Shipardu doplní souběžný privátní task
`shipard_old_import:tasks/connector-setup-params.md`. Vlastní Osoba
a registrace DPH přijdou v 3c-2.

## Před implementací přečti

- issue #185: D53, D67, D71, D73, D74 a komentáře k etapě 3 (rozdělení,
  oprava upřesnění 6, 3b a návrh 3c)
- `docs/raw-layer.md`: kap. 3 (balík, manifest, validace), 4 (balič
  a profil), 5 (`raw-load`), 12 (protokol brány), 13 (přenos)
- `scripts/raw-pack/README.md`, `raw-pack-mysql.py`, `shpd-raw-export.py`
- `docs/ds-setup.md` § 5.2 (parametry vrstvy C), § 7
- `docs/import-converter.md` § 2 (konektor), § 6a (plán, oblasti,
  Převést), § 7 (další krok)
- kód:
  - `src/Core/Settings/LayerCParameters.php`, `SettingsStore`
  - `src/Api/Controller/SetupController.php` (zápis parametrů a validace)
  - imports.core: `Raw/` (`RawPaths`, `RawSnapshotReader`,
    `Load/`, `Package/`), `Areas/` (`ConversionPlan`,
    `ConversionPlanRules`, `PlanArea`, `AreaDiff`, `AreaConverter`,
    `AreaState`, `PlanStatus`), `Actions/ConvertAllAction.php`,
    `Overview/ConversionState.php`
- testy: `tests/Fixtures/Module/Imports/Core/RawPackageBuilder.php`,
  `scripts/raw-pack/tests/`, testovací konektor

## Rozhodnutí k designu (potvrzená 2026-12-02, #185)

1. **Konfigurace v balíku.**
   - Profil vyjmenuje povolené soubory.
   - Balič je zkopíruje z adresáře zdroje a manifest je zaeviduje.
   - `raw-load` je uloží ke snímku, konektor je čte přes
     `RawSnapshotReader`.
   - Balič se musí znovu nasadit na zdrojové servery (D53).
2. **Parametry zdroje dat jako oblast bez tabulky** (začátek fiskálního
   roku, domácí měna, plátcovství DPH).
   - Konektor navrhne hodnoty i s důvodem.
   - Převést je zapíše cestou Nastavení.
   - Rozhodnutý parametr, který se liší od zdroje, se nepřepíše a je to
     konflikt (D71).
   - Osnova sem nepatří.
6. **Akce „Převzít vše ze zdroje“ na kroku 1** zvolí nerozhodnutým
   oblastem způsob „ze zdroje“ a pustí Převést.

(Body 3–5 návrhu, tedy vlastní Osoba, registrace DPH a dimenze, jsou
v 3c-2.)

## Upřesnění pro implementaci

### U1 — Konfigurační soubory v profilu a baliči

**Profil** (`profile.json`) má nové volitelné pole
`configFiles: ["config/appOptions.core.json", …]`. Cesty jsou relativní
ke kořeni konfigurace zdroje:

- bez `..`, bez absolutní cesty a bez zástupných znaků,
- nejvýš 20 položek.

**Balič** (`raw-pack-mysql.py`):

- má nový přepínač `--config-root <abs. cesta>`,
- každý soubor z profilu zkopíruje beze změny do balíku pod
  `config/<cesta>`,
- bere jen běžné soubory, ne symlinky a ne adresáře, každý nejvýš 1 MB,
- **chybějící soubor** zapíše do manifestu jako chybějící, balení
  neselže,
- verzi baliče zvýší.

**Manifest:** `configFiles: [{path, size, sha256, missing?}]`.

**Brána** (`shpd-raw-export.py`):

- záznam zdroje v registru dostane volitelný `configRoot` (absolutní
  cesta) a `add` / `set` přepínač `--config-root`,
- baliči ho předá jen tehdy, když profil nějaké `configFiles` má,
- verze protokolu se nemění; nové pole manifestu starší `raw-load`
  ignoruje.

**Dokumentace:** `scripts/raw-pack/README.md`, `docs/raw-layer.md` kap. 3,
4 a 12. K tomu poznámka k nasazení: kopie baliče a brány v repu starého
Shipardu (D53) se musí aktualizovat a zdroj v registru doplnit
o `configRoot`.

### U2 — `raw-load` a čtení

- **Validace balíku:** každý soubor z `configFiles` v manifestu existuje
  v `config/` a sedí velikost i otisk. Soubor v `config/`, který manifest
  nezná, je chyba.
- **Uložení:** `raw-load` soubory uloží ke snímku do
  `raw/<kód>/config/<snapshot id>/` (vzor seznamu příloh v `RawPaths`).
  `raw-drop` a smazání snímku je smažou s ním.
- **Čtení** v `RawSnapshotReader`:
  - `configFile(string $path): ?string` — obsah, nebo `null`, když
    soubor v balíku není nebo byl označený jako chybějící,
  - `configJson(string $path): ?array` — neplatný JSON je
    `RawSnapshotUnavailable` s jasnou hláškou.
- **Detail zdroje převodu**, tab Snímky: počet konfiguračních souborů
  a chybějící soubory.
- **Tajemství:** konfigurační soubory se nevymazávají. Za to, že profil
  jmenuje jen soubory bez tajemství, odpovídá ten, kdo profil píše.
  Napsat to do `docs/raw-layer.md` kap. 5a.

### U3 — Oblast bez tabulky v plánu

- Oblast plánu dostane `kind`: `table` (výchozí, dnešní oblasti) nebo
  `settings`.
- Oblast `settings` má **`parameters`** (klíče vrstvy C) a nemá `table`,
  mapu ani `children`. Smí mít jen způsob `source` nebo `manual`
  a nesmí být volitelná.
- `ConversionPlanRules` hlídá, že klíče jsou v `LayerCParameters::SPECS`
  a nejsou v jiné oblasti.
- **Plán:** krok `setup` dostane před fiskální roky oblast `parameters`
  („Parametry zdroje dat“) s klíči `economy.fiscalYearStartMonth`,
  `economy.homeCurrency` a `economy.vatAgenda`.

### U4 — Návrhy parametrů od konektoru

Konektor může implementovat volitelné rozhraní
`Connector\SettingsSource`:

| Metoda | Vrací |
|---|---|
| `settingProposals(RawSnapshotReader)` | `list<SettingProposal>` |

**`SettingProposal`:**

- `key` — klíč vrstvy C,
- `value` — hodnota ve tvaru, jaký přijímá Nastavení,
- `reason` — text pro člověka, odkud hodnota je (např.
  „`appOptions.core.json`: `firstFiscalYearMonth` = 1“).

Pravidla:

- Konektor nesmí navrhovat klíč mimo oblasti `settings` plánu.
- Návrh se nikam neukládá, počítá se z aktivního snímku. Bez snímku nebo
  bez rozhraní nejsou návrhy žádné.
- Oblast Parametry jde dát „ze zdroje“, jen když konektor rozhraní má.

### U5 — Plán převodu oblasti Parametry

Pro každý klíč oblasti (`Areas\SettingsDiff`, stejné skupiny jako
`AreaDiff`, aby stav a zobrazení zůstaly stejné):

| Situace | Skupina |
|---|---|
| parametr nerozhodnutý, zdroj navrhuje platnou hodnotu | **nastavit** (počítá se jako „založit“) |
| rozhodnutý a stejný jako návrh | beze změny |
| rozhodnutý a jiný než návrh | **konflikt** — nepřepisuje se (D71); nález radí změnit hodnotu v Nastavení, nebo dát oblasti způsob „ručně“ |
| nerozhodnutý a zdroj nic nenavrhuje | **chybí** — blokuje, nález radí rozhodnout v Nastavení |
| návrh neprojde validací `LayerCParameters` | **blokováno** s hláškou validace |

Rozhodnutý parametr bez návrhu je beze změny. Způsob `manual` je `ready`,
když jsou všechny klíče rozhodnuté. Oblast pak plní člověk v Nastavení.

### U6 — Převést pro oblast Parametry

- Zápis jde **stejnou validovanou cestou jako Nastavení**. Zápis
  a validaci parametrů vytáhnout ze `SetupController` do sdílené služby
  (např. `Core\Settings\LayerCParameterWriter`), kterou volá controller
  i převod.
- Převést zapisuje jen skupinu „nastavit“. Jedna transakce na oblast,
  stejně jako u tabulek.
- Provisionery se v režimu převodu nespouštějí (etapa 1), tedy ani tady.
- Výsledek má počty stejně jako u tabulek (nastaveno, beze změny)
  a nálezy.

### U7 — Převzít úvodní nastavení ze zdroje

Akce **`takeSetupFromSource`** na zdroji převodu (správce):

- **Nabízí se**, když krok `setup` má aspoň jednu oblast ve způsobu
  `undecided`, pro kterou zdroj něco dodává (mapa, nebo `SettingsSource`
  u oblasti `settings`).
- **Provedení:**
  1. těmto oblastem nastaví způsob `source` (`AreaModes::change()`,
     stejná pravidla jako ruční volba),
  2. pak převede oblasti kroku `setup` jako Převést vše, jen pro tento
     krok,
  3. výsledek ukáže, které oblasti dostaly způsob, a souhrn převodu.
- Zamčené oblasti a oblasti s jiným způsobem nechá být.
- Bez zvoleného prvního roku nejdřív odkáže na Úvodní nastavení, protože
  fiskální roky by se nerozhodly.
- **Další krok** radí tuto akci, dokud má krok `setup` nerozhodnuté
  oblasti a zdroj je umí dodat.

### U8 — Zobrazení a dokumentace

- **Viewer oblastí a tab Kroky:** oblast Parametry s řádky „klíč —
  hodnota ze zdroje — hodnota ve zdroji dat — důvod“ a skupinou.
- **Dokumentace:**
  - `docs/import-converter.md`: oblast `settings`, `SettingsSource`,
    `takeSetupFromSource`, další krok,
  - `docs/ds-setup.md` § 7.2: převod nastavuje vrstvu C oblastí
    Parametry,
  - `docs/raw-layer.md` (U1, U2), README doplňku.
- **Nápověda** `kroky-a-oblasti.md`: Parametry a Převzít úvodní
  nastavení ze zdroje. Pak `python3 scripts/help-index.py`.

## Mimo rozsah

- vlastní Osoba, registrace DPH a návrh způsobu oblastí dimenzí (3c-2)
- osnova (`economy.accountChart`) a Naplnit automaticky (3d)
- vymazávání tajemství v konfiguračních souborech

## Kroky (commit strategie)

1. Balič a brána: `configFiles`, `--config-root`, manifest (U1)
   + testy skriptů.
2. `raw-load`, uložení a čtení konfigurace (U2) + testy
   (`RawPackageBuilder` umí konfigurační soubory).
3. Oblast `settings` v plánu, `SettingsSource`, `SettingsDiff`, stavy
   (U3–U5) + testy.
4. Sdílený zápis parametrů a Převést pro Parametry (U6) + testy.
5. `takeSetupFromSource` a další krok (U7) + testy.
6. Zobrazení, dokumentace a nápověda (U8), `python3 scripts/tasks-index.py`,
   stav tasku.

## Testy

**Skripty** (`scripts/raw-pack/tests/`): balení s konfigurací, chybějící
soubor, cesta s `..`, symlink, příliš velký soubor, předání
`--config-root` bránou.

**Unit:**

- pravidla plánu pro `settings`,
- `SettingsDiff` ve všech situacích z U5,
- kontrakt `SettingsSource` (klíč mimo plán).

**Integrační** (zdroj dat `free`, testovací konektor se `SettingsSource`
a testovací balík s konfigurací):

- **načtení a čtení:** `raw-load` uloží konfiguraci,
  `RawSnapshotReader::configJson()` ji vrátí, manifest s nesedícím
  otiskem neprojde,
- **Parametry:** nerozhodnuté parametry → Převést je nastaví a oblast jde
  zamknout; rozhodnutý odlišný parametr → konflikt beze změny; neplatný
  návrh → blokováno,
- **`takeSetupFromSource`:** krok `setup` z nerozhodnutého stavu na
  převedený jedním voláním,
- **Začít znovu:** parametry přežijí (nastavení je v `keepOnReset`)
  a oblast zůstane vyrovnaná.

## Ověření na dev serveru

Dělá člověk spolu s privátním taskem. Zdroj `54dw-o…` už má krok 1
zamčený, takže:

1. Na zdrojovém serveru aktualizovat bránu a balič a zdroji v registru
   doplnit `configRoot`.
2. **Načíst nový snímek.** Tab Snímky ukáže konfigurační soubor.
3. **Oblast Parametry** ukáže návrhy ze zdroje. Je nerozhodnutá, ale
   krok 1 je zamčený, takže ji jde převést jen po odemčení kroků 3 a 2,
   nebo na novém zdroji dat převodu.
4. **Doporučený průchod:** založit nový zdroj dat převodu
   (`ds-create --conversion`, napárovat stejný zdroj) a projít krok 1
   akcí Převzít úvodní nastavení ze zdroje.

## Hotovo když

- [x] balík nese konfigurační soubory podle profilu, `raw-load` je ověří,
  uloží a konektor je přečte
- [x] oblast Parametry s návrhy ze zdroje, konflikty a zápisem cestou
  Nastavení
- [x] Převzít úvodní nastavení ze zdroje převede krok 1 jedním voláním
- [x] testy prochází, dokumentace, nápověda a hlavička tasku aktualizované
- [x] ověření na dev serveru (člověk, 2026-12-02)

## Upřesnění při implementaci (2026-12-02)

Zadání některé situace neříkalo; rozhodnutí z plánu implementace:

- **N1 — soubor, který nejde přibalit.** „Chybí“ je jen soubor, který na
  zdroji neexistuje. Symlink (i v nadřazeném adresáři — skutečná cesta
  musí zůstat pod kořenem), ne-soubor a soubor nad 1 MB je **chyba
  balení**; balík nevznikne.
- **N2 — profil s `configFiles`, balič bez `--config-root`.** Zdroj v
  registru brány nemá `configRoot`: všechny soubory jsou chybějící
  a balič varuje, snímek vznikne. Stejný profil slouží všem zdrojům.
- **N3 — stará brána.** Brána 1.0.0 profil s `configFiles` odmítne.
  `SshGatewayTransport::check()` to řekne předem („brána verze X neumí
  `configFiles`“), `hello` nově hlásí u zdroje `hasConfig` — od
  `raw-export-config-allowlist.md` seznam povolených souborů `configFiles`.
- **N4 — nerozhodnutý parametr bez návrhu** ve způsobu „ze zdroje“ je
  nález skupiny `blocked` s důvodem `settingMissing`.
- **N5 — způsob „ručně“ s nerozhodnutým parametrem** je položka
  `toDecide`: oblast je „K rozhodnutí“, dokud nejsou rozhodnuté všechny.
  Zamčená ručně plněná oblast zůstává `done`.
- **N6 — „neaktuální“ oblast Parametry** = konektor nemá
  `SettingsSource`, zdroj nemá aktivní snímek, nebo konfigurační soubor
  není platný JSON. Detail oblasti řekne důvod a hlášku čtení.
- **N7 — návrhy u nerozhodnuté oblasti.** Detail oblasti je ukáže jako
  náhled dřív, než někdo zvolí způsob; stav plánu (seznam, tab Kroky,
  další krok) je počítá jen ve způsobu „ze zdroje“.

Další odchylky a doplnění:

- **Balič kopíruje konfigurační soubory před dumpem**, ne po něm —
  soubor, který přibalit nejde, zastaví balení dřív, než dump začne.
- **`raw-list` konfiguraci ukazuje také** (řádek `Config:`, v JSON
  `config: {files, missing}`), nejen tab Snímky.
- **Modul parametru musí být v `requiresModules` oblasti** — pravidlo
  plánu navíc, aby oblast nenabízela parametr vypnutého modulu.
- **Rozhodnutý parametr s neplatným návrhem zůstává `blocked`** (doslovné
  čtení U5). Cesta ven je parametr rozhodnout a oblast plnit ručně, nebo
  zdroj opravit a načíst nový snímek.
- **Existující převody vidí novou oblast jako nerozhodnutou**, takže krok
  Úvodní nastavení není hotový, dokud Parametry nejsou Hotovo — a kroky
  za ním do té doby čekají. Je to záměr; ověření na dev serveru s tím
  počítá.
- **Rada „převzít ze zdroje“ nahrazuje hlavní tlačítko Otevřít oblast**,
  dokud má krok kandidáty. Oblast jde dál otevřít z tabu Kroky.
- **Převést parametrů nespouští provisionery** — v režimu převodu
  referenční data zakládá převod; zápis je jinak týž kód jako Nastavení
  (`LayerCParameterWriter`).
- **Zamčená oblast Parametry s konfliktem** nedostává radu „odemkni
  a změň rozhodnutí“ — rozhodnutí parametru se mění v Nastavení; detail
  odkáže na plán převodu.
- **Souhrn Začít znovu** píše u oblasti Parametry „`<id>: set N,
  unchanged M, findings K`“ místo počtů založit / aktualizovat.
- **Další krok mluví u oblasti Parametry o parametrech** („rozhodnout
  parametry (N)“ v Nastavení → Nastavení zdroje dat), ne o položkách mapy.
- **`settingProposals()` dostává i převáděné období**
  (`settingProposals(RawSnapshotReader, ImportPeriod)`, doplněno
  2026-12-02 při plánování privátního tasku konektoru). U4 předával jen
  snímek, takže konektor neznal první převáděný rok — a na něm stojí
  náhradní zdroj začátku fiskálního roku, domácí měna i plátcovství DPH.
  Období skládá `ImportPeriod::ofSource()`, stejně pro mapy i pro návrhy.
- **Názvy parametrů ve viewerech** jsou v katalogu doplňku
  (`param.<klíč>`); frontend je má jen ve svém slovníku a server je odtud
  číst neumí. Nový parametr oblasti = nový klíč katalogu, jinak se vypíše
  klíčem.

**Zbývá člověku:** aktualizovat kopie brány a baliče ve starém Shipardu
a doplnit v registru brány `configRoot` **i povolené soubory**
(`source set … --config-root=<cesta> --config-file=<cesta>…`,
`raw-export-config-allowlist.md` — bez povolení soubor ze zdroje nevyjde)
— **dřív, než profil konektoru dostane `configFiles`**; privátní task konektoru; `ds-upgrade` na zdrojích
`realCopy` a ověření podle kapitoly „Ověření na dev serveru“.

## Výsledek ověření (2026-12-02)

Ověřeno na dev serveru se zdrojem dat převodu `54dw-o…` (`realCopy`);
mutace dělal člověk, kontrola čtením.

- **Nová oblast u existujícího převodu.** Oblast Parametry byla
  nerozhodnutá a krok Úvodní nastavení nehotový, fiskální roky zamčené
  z dřívějších etap. Převzít úvodní nastavení ze zdroje vzalo jen
  Parametry.
- **Převzetí ještě bez konfigurace ve snímku** (starší snímek, náhradní
  zdroje konektoru): nastavilo začátek fiskálního roku `1`, domácí měnu
  `czk` a agendu DPH `true`, oblast dostala způsob „ze zdroje“. Po
  zamčení je krok Úvodní nastavení hotový.
- **Snímek s konfigurací** přes bránu a balič 1.1.0 (zdrojový server
  s `configRoot` a jediným povoleným souborem z adaptéru,
  `raw-export-config-allowlist.md`):
  - manifest nese jediný konfigurační soubor
    `config/appOptions.core.json`, uložený pod `raw/<kód>/config/<id
    snímku>/` s otiskem shodným s manifestem,
  - soubor s přístupem k databázi zdroje ve snímku není,
  - volby ze souboru dávají stejné hodnoty jako náhradní zdroje, takže
    parametry se nezměnily; změnil se jen důvod u začátku fiskálního roku.
