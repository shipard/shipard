# Zahájit převod starého zdroje dat (#191 D35–D40)

**Stav:** hotovo — 2026-12-18: sekce `conversion` požadavku (`Core\Server\ConversionRequest`), fronta s `capabilities=conversion`, agent zakládá zdroj dat v režimu převodu se zapnutým konektorem a spárovaným zdrojem převodu, akce Zahájit převod a vazba starý ↔ nový v doplňku `hosting.legacy`; na vývojovém serveru ověřeno po odmítnutí konektoru politikou modulů — povolení, párování a `raw-fetch --dry-run` zbývá člověku (odchylky a ověření na konci)

> Zadání pro jednu session Claude Code. Design: #191 D8, D16, D18, D28,
> D33, D34, D35–D40; #185 D54, D65, D75; #201.
> Když se zadání a kód nebo dokumentace rozcházejí, zastav se a řekni to.

## Kontext

Hosting eviduje staré zdroje dat v doplňku `hosting.legacy`
(`hosting_legacy_data_sources`, `docs/hosting.md` §5.3c). Převodní zdroj
dat v betě zakládá admin hostingu ručně (D18). Dnes to znamená založit
požadavek ve formuláři Zdroje dat, počkat na agenta `hosting-sync` a pak na
serveru ručně přepnout režim převodu, vypnout cron, zapnout moduly převodu
a spárovat zdroj převodu. Do přepnutí běží nový zdroj dat ve standardním
režimu — `ds-upgrade` založí výchozí data a pojistka pošty z D33 ještě
neplatí.

D35–D40 z toho dělají jednu akci: admin na řádku starého zdroje dat zvolí
**Zahájit převod**, hosting založí požadavek, který nese sekci
`conversion`, a agent zdroj dat založí rovnou v režimu převodu, zapne
moduly a spáruje zdroj převodu. Akce jen skládá kroky, které už existují:
frontu provisioningu (§5.2), `ds-create --conversion --no-cron`,
`ds-module enable` s politikou modulů serveru (#201) a `raw-source set`
(#185 D54, `docs/raw-layer.md` kap. 13).

Ruční zůstává (D39) to, co se týká starého serveru a klíčů — hosting to
nekontroluje, spojení ověří akce Zkontrolovat spojení na stránce Převod
dat. Dokončení převodu (přepnutí adres, pošty, vypnutí starého zdroje dat)
je samostatný krok (D40) a do tohoto tasku nepatří.

## Cíl

1. Sekce `conversion` požadavku na zdroj dat v jádře hostingu — tvar
   ověřený na jednom místě, sloupec, payload fronty (D36).
2. Agent `hosting-sync`: zdroj dat s `conversion` vzniká v režimu převodu
   bez cronu, se zapnutými moduly a spárovaným zdrojem převodu (D37).
3. Starší agent požadavek s `conversion` nedostane (D37, upřesnění níže).
4. Číselník systémů doplňku zná konektor převodu (D35, D36).
5. Akce záznamu **Zahájit převod** na starém zdroji dat (D35).
6. Vazba starý ↔ nový zdroj dat a její zobrazení (D38).

## Před implementací přečti

- `docs/hosting.md` §5.2 (agent, fronta, potvrzení), §5.3c (doplněk
  `hosting.legacy`, registr adresních klíčů, systémy), §6.1 (samoobsluha
  — pravidla `web_id`)
- `src/Api/Controller/HostingServerController.php` — `queue()`,
  `buildQueueItem()`, `confirm()`
- `src/Core/Server/HostingSyncRunner.php` — `run()` (volání fronty
  `$queueAction`, tělo potvrzení), `provisionSteps()`, `runStep()`,
  testovací švy `runProcess()` / `performHttpRequest()` a jeho testy
- `modules/hosting/core/src/HostingDataSourceDocument.php`,
  `DataSourcesForm.php`, `DataSourcesViewer.php`,
  `tables/hosting_core_data_sources.jsonc` a `.md`
- `modules/hosting/legacy/` — `module.jsonc`, `README.md`,
  `config/systems.jsonc`, `LegacySystems`, `LegacyDataSourceDocument`,
  `Ui\LegacyDataSourcesViewer`, `tables/hosting_legacy_data_sources.*`
- `docs/modules.md` kap. 5 → Pole `recordActions`;
  `src/Core/RecordAction/` (`RecordAction`, `RecordActionContext` —
  `documents` / `tables` jen při provedení, `RecordActionField`); vzor
  akce, která zakládá záznam cestou dokumentu
  (`grep --include=*.php -rln "implements RecordAction" modules/economy`)
- `src/Command/Server/DsCreateCommand.php` (`--conversion`, `--no-cron`),
  `src/Command/DataSource/DsConversionCommand.php`,
  `src/Command/DataSource/DsModuleCommand.php` (opakované `enable` =
  `unchanged`; pravidlo `notAllowed` politiky serveru),
  `modules/imports/core/src/Command/RawSourceCommand.php`
  a `Transport\PairingResolver`, `Raw\SourceCode` (tvar kódu zdroje
  převodu)
- `src/Core/Module/InstallModuleRegistry.php` a
  `HostingPortalController` (nabídka install modulů, jazyků a zemí)

## Pravidla

- **Jádro hostingu doplněk nejmenuje** (D28) a o starém Shipardu neví.
  Sekce `conversion` je obecná: jádro ji ověří tvarem a předá agentovi,
  nevykládá ji. `hosting.core` ani `src/` nezávisí na `imports.core`
  ani na `hosting.legacy` — test nad stromem
  (`LegacyModuleTest` / vzor `testCoreDoesNotNameTheAddon`) to musí
  dál hlídat.
- Tvar sekce `conversion` je **na jednom místě** a čte ho hosting
  (dokument, controller) i agent.
- Hodnoty z payloadu fronty jdou do argv — agent je ověří dřív, než se
  čehokoli dotkne (jako `ds_id`, `host`), a spouští je jen polem argv.
- Zkoušky jen na hostingu se třídou `free` a s řádky starých zdrojů dat,
  které jsou smyšlené nebo patří testovacímu zdroji dat `cy90-…`.
  `/etc/shipard/server.json` neměň (politiku modulů povoluje člověk).
  Na starém serveru nic neměň.
- Testy jen s úzkým `--filter`, celá sada až na konci.

## Upřesnění

### U1 — Tvar sekce `conversion` (D36)

Nová čistá třída v jádře, např. `src/Core/Server/ConversionRequest.php`
(jádro serveru, ne modul — čte ji agent i `hosting.core`):

```json
{
  "source": "oldShipard-<id ve zdrojovém systému>",
  "transport": "sshGateway",
  "settings": {"remote": "<jméno starého serveru>"},
  "modules": ["imports.core", "imports.oldShipard"]
}
```

- `source` = kód zdroje převodu `<druh>-<id>` ve tvaru `Raw\SourceCode`
  (druh `/^[a-z][A-Za-z0-9]{1,30}\z/`, id `/^[A-Za-z0-9-]{1,40}\z/`).
  Vzory převezmi jako vlastní konstanty — na `imports.core` třída
  nezávisí; test porovná vzory s `Raw\SourceCode`, aby se nerozešly.
- `transport` — tvar id druhu přenosu (stejný vzor jako druh).
- `settings` — objekt klíč → řetězec, nejvýš 10 položek, klíč
  `/^[a-z][A-Za-z0-9]{0,30}\z/`, hodnota neprázdná, nejvýš 200 znaků, bez
  řídicích znaků. Co klíče znamenají, ví až `raw-source set` na serveru.
- `modules` — 1–5 id modulů ve tvaru id modulu (`ModuleDefinition`), bez
  duplicit, v pořadí zapínání.
- `fromArray()` vrací objekt nebo výjimku s cestou nálezu
  (`conversion.settings.remote`), `toArray()` zpět. Neznámý klíč = chyba.

### U2 — Sloupec a dokument požadavku (D36)

- `hosting_core_data_sources.conversion` — `json`, nullable, `system`
  (do formuláře administrace nepatří; zapisuje ho akce z U6). Skupina
  sloupců `placement` nebo nová `conversion` — rozhodni podle definice.
- `HostingDataSourceDocument::validate()`: hodnota `conversion` musí
  projít `ConversionRequest::fromArray()` (chyba na `_form`, kód
  `conversion_invalid`, cesta nálezu v textu); smí ji nést jen nový
  požadavek (`lifecycle = request`) a u existujícího řádku se nemění
  (jiná hodnota než uložená = `conversion_immutable`). Uložená hodnota
  je kanonický `toArray()`.
- `DataSourcesViewer` detail: u řádku s `conversion` blok Převod — kód
  zdroje, přenos, nastavení a moduly (texty z katalogu modulu, ne
  literály — `ViewerSourceTextsTest`).

### U3 — Fronta a potvrzení (D37, upřesnění)

D37 chtělo, aby potvrzení `conversion` vrátilo a hosting jinak požadavek
označil chybou. Tím by ale starší agent zdroj dat na serveru už založil
— ve standardním režimu, s výchozími daty a se zapnutým cronem — a na
produkci ho `ds-delete` neodstraní. Proto místo toho **starší agent
požadavek s převodem vůbec nedostane**:

- Agent volá frontu s `?capabilities=conversion` (seznam oddělený
  čárkou, aby šly přidat další). Volání `peek` (dry-run) taky.
- `queue()`: požadavek s `conversion` dostane jen agent, který
  `conversion` deklaruje. Jinak se požadavek **nepřevezme** a dostane
  `lifecycle = failed` s `provision_error` „Server agent does not
  support conversion requests — upgrade Shipard on the server and switch
  the request back to request.“ (stejná cesta jako `$fail`
  v `buildQueueItem()`; v `peek` se nic nezapisuje, požadavek se jen
  vynechá).
- `buildQueueItem()`: s `conversion` přidá do položky `conversion`
  (`toArray()`); neplatná uložená hodnota = `$fail`.
- `confirm()` se nemění. Potvrzení `conversion` nevrací.

V komentáři #191 po implementaci uveď toto upřesnění D37.

### U4 — Agent (D37)

`HostingSyncRunner::provisionSteps()` s `conversion` v položce fronty:

1. Ověř `conversion` přes `ConversionRequest::fromArray()` hned u ostatních
   kontrol payloadu; neplatná = chyba provisioningu.
2. a. `ds-create … --conversion --no-cron` (jen když adresář neexistuje).
3. a2. `shpd-ds ds-conversion on --yes` v adresáři zdroje dat **vždy**
   (idempotentní `unchanged`) — po pádu mezi kroky, nebo když adresář
   založil někdo jiný, musí být režim převodu zapnutý dřív, než poběží
   `ds-upgrade`. Cron se při opakování nepřepíná.
4. b. `ds-upgrade` jako dnes.
5. b2. `shpd-ds ds-module enable <id>` pro každý modul v pořadí sekce.
   `unchanged` je úspěch; odmítnutí politikou serveru (`notAllowed`) je
   chyba provisioningu se srozumitelnou zprávou (výstup příkazu v ní
   je — ověř).
6. b3. `shpd-ds raw-source set <source> --transport=<transport>
   --setting=<klíč>=<hodnota>…`. Opakovaný běh se stejnými hodnotami
   musí projít — ověř; když `set` existující párování odmítne, uprav ho
   tak, aby shodné párování bylo `unchanged` (jiné párování dál podle
   dnešních pravidel).
7. Pak kroky c.–g. beze změny (doména, `auth.providers`, vlastník, poštovní
   token, AI).

Bez `conversion` se agent chová přesně jako dnes. Docblock třídy a §5.2
doplň.

### U5 — Číselník systémů (D35, D36)

`config/systems.jsonc` dostane u systému nepovinnou sekci převodu:

```jsonc
"oldShipard": {"name": "Old Shipard", …, "mail": "legacy",
  "conversion": {"connectorModule": "imports.oldShipard", "transport": "sshGateway", "remoteSetting": "remote"}}
```

`LegacySystems::conversionOf(string $system)` vrátí objekt (modul
konektoru, přenos, klíč nastavení se jménem serveru) nebo `null` = systém
převod nemá. Neplatná sekce = chyba čtení číselníku (vzor `mail`).
Druh zdroje převodu = klíč systému (D16 — klíče systémů jsou id
konektorů). Moduly požadavku = `imports.core` + modul konektoru.

### U6 — Akce Zahájit převod (D35)

Akce záznamu doplňku nad `hosting_legacy_data_sources`, např.
`Conversion\StartConversionAction`, `admin: true`, pole
`recordActions` v `module.jsonc`.

**Dostupnost** (`available()`): řádek V pořádku, systém má
`conversionOf()`, tabulka `hosting_core_data_sources` existuje a řádek
nemá otevřený převod (U7).

**Dialog** (`describe()`), předvyplněný:

| Pole | Výchozí hodnota | Poznámka |
|---|---|---|
| Název | název starého zdroje dat | povinné |
| Web ID | `new-<web_id>`, bez `web_id` `new-<source_id>` malými písmeny | povinné; pravidla `HostingDataSourceDocument` (admin smí `new-`, #191 D9) |
| Server | živý server s `can_provision`, výchozí `provision_default` | select |
| Vlastník | aktivní uživatel hostingu, jehož e-mail se shoduje s e-mailem správce (bez ohledu na velikost písmen; víc shod = bez výchozí hodnoty) | select jako `DataSourcesForm`, povinné |
| Install modul | jediný nabízený, jinak bez výchozí hodnoty | select z `InstallModuleRegistry` |
| Jazyk, Země | jako formulář administrace (výchozí `cs`, `cz`) | select |
| Zdrojový server | `source_server` řádku | povinné; tvar hostname / alias ssh (`[A-Za-z0-9.-]`, ověř proti `SshCommand::isAlias()` a uprav popis) |

Popis v dialogu řekne, co akce udělá a co zůstává ručně (D39, odkaz na
§5.3d).

**Provedení** (`execute()`), v jedné transakci:

1. Ověř pole a znovu dostupnost (souběh).
2. Založ řádek `hosting_core_data_sources` **cestou dokumentu**
   (`TableGateway` s `HostingDataSourceDocument` z `context->documents`):
   `lifecycle = request`, pole z dialogu a `conversion` z U1 —
   `source` = `<systém>-<source_id>`, `transport` a `settings`
   (`{<remoteSetting>: <zdrojový server>}`) z `conversionOf()`, moduly.
   Chyby validace dokumentu vrať jako chyby polí dialogu (`web_id` →
   Web ID, `owner` → Vlastník, ostatní na formulář), 422.
3. Na řádku starého zdroje dat zapiš vazbu (U7) a změněný
   `source_server` cestou `LegacyDataSourceDocument`.
4. Výsledek: hláška „Požadavek na nový zdroj dat založen, server ho
   převezme při dalším běhu hosting-sync“ a otevření detailu nového
   řádku, pokud to kontrakt akce umí (jinak jen hláška).

Texty z katalogu doplňku (cs + en), žádné literály v PHP.

### U7 — Vazba starý ↔ nový (D38)

- `hosting_legacy_data_sources`: `conversion_ds` (`int`, reference na
  `hosting_core_data_sources`, nullable, `system`) a
  `conversion_started_at` (`datetime`, `system`).
- **Otevřený převod** = `conversion_ds` ukazuje na řádek mimo koš.
  Jediné místo, které to říká (např. `Conversion\OpenConversion`),
  čte akce i viewer. Nový převod po koši přepíše vazbu.
- Detail starého zdroje dat: blok Převod — nový zdroj dat (název,
  `ds_id`, `web_id`, stav provisioningu `lifecycle` s popiskem
  z číselníku, `provision_error`, začátek převodu) a odkaz na detail
  řádku zdrojů dat hostingu (`open_detail`). Seznam: štítek „Převádí se“
  u řádku s otevřeným převodem (jeden dotaz na stránku).
- Formulář starého zdroje dat nové sloupce neukazuje ani nemění.

## Dokumentace

- `docs/hosting.md`: §5.2 — položka fronty `conversion`, parametr
  `capabilities`, kroky agenta a2–b3; nová **§5.3d Zahájit převod
  (#191 D35–D40)** — akce, sekce `conversion`, vazba, odmítnutí staršího
  agenta, a **ruční kroky** (D39) jako postup:
  - jednou za dvojici serverů: na novém serveru `shpd-ds raw-ssh-key`
    (klíč serveru), na starém serveru `shpd-raw-export.py key add <klient>`
    s tímto klíčem; na novém serveru `ssh config` s `Host` = jméno
    starého serveru tak, jak je ve sloupci `source_server`;
    `sudo shpd-server module-policy allow imports.oldShipard '*'`
    (nebo po zdrojích dat);
  - za každý převáděný zdroj dat na starém serveru
    `oldshipard-register.py register <dsId>` a
    `shpd-raw-export.py allow oldShipard-<dsId> <klient>`
    (`shipard-old: tools/raw-export/README.md`);
  - pak Zkontrolovat spojení na stránce Převod dat nového zdroje dat.
  Ověř přesné názvy a argumenty příkazů proti `raw-layer.md` kap. 12–13
  a uveď je tak, jak skutečně jsou.
- `modules/hosting/legacy/README.md` (Co kde je, Pravidla),
  `tables/hosting_legacy_data_sources.md`,
  `modules/hosting/core/tables/hosting_core_data_sources.md`.
- `docs/raw-layer.md` kap. 13, pokud se mění `raw-source set` (U4.6).

## Testy

- U1: tvar `conversion` — platné, každá chyba s cestou, neznámý klíč,
  limity; shoda vzorů s `Raw\SourceCode`.
- U2: dokument — neplatná sekce, sekce mimo nový požadavek, změna
  uložené sekce; kanonický tvar.
- U3: fronta — agent s `capabilities=conversion` dostane položku se
  sekcí; agent bez ní nedostane nic a požadavek je `failed` bez
  převzetí; `peek` nic nezapíše; požadavek bez sekce beze změny pro
  oba agenty.
- U4: agent přes `runProcess` — pořadí argv s `conversion`, adresář už
  existuje (bez `ds-create`, s `ds-conversion on --yes`), odmítnutí
  modulu politikou = `failed` se zprávou, neplatná sekce = žádný
  proces; bez `conversion` beze změny (stávající testy).
- U5: `LegacySystems::conversionOf()` — systém se sekcí, bez ní,
  neplatná sekce.
- U6: akce — dostupnost (stav, systém bez převodu, otevřený převod),
  předvyplnění (`new-<web_id>`, `new-<source_id>`, vlastník podle
  e-mailu, víc shod), provedení (řádek požadavku se sekcí, vazba,
  chyby dokumentu jako chyby polí, transakce se při chybě vrátí).
- U7: otevřený převod po koši nového řádku; štítek a blok v detailu.
- Strom: jádro dál nejmenuje doplněk, `hosting.core` nezávisí na
  `imports.core`; `ModuleUiExtensionRules`, `ViewerSourceTextsTest`.

## Ověření (vývojový server)

Hosting = zdroj dat `gn5c-…` (třída `free`, doplněk `hosting.legacy`
zapnutý, celé ID v `CLAUDE.local.md` / `ds-list`).

1. `ds-upgrade` hostingu; detail řádku `cy90-…` ukáže akci Zahájit
   převod, smyšlené řádky v Konceptu ne.
2. Dialog na `cy90-…`: předvyplnění podle U6. Provedení založí požadavek
   se sekcí `conversion` a vazbu; akce pak není dostupná.
3. Je-li vývojový server registrovaný na hostingu `gn5c-…` jako server
   s provisioningem: `shpd-server hosting-sync --dry-run` ukáže požadavek,
   ostrý běh založí zdroj dat (`free` — vývojový server) v režimu
   převodu s vypnutým cronem (`ds-list --json`, `ds-conversion show`,
   `ds-state cron`), zapne moduly a spáruje zdroj převodu (`raw-source
   list`). Není-li `imports.oldShipard` na vývojovém serveru povolený
   politikou, požadavek skončí `failed` se zprávou o politice — to je
   ověření chybové cesty; zapiš ho a povolení nech na člověku. Není-li
   server registrovaný, ověř frontu přes testy a popiš, co zůstalo.
4. Na novém zdroji dat `raw-fetch <kód> --dry-run` (nebo Zkontrolovat
   spojení): projde, pokud jsou na starém serveru hotové ruční kroky
   pro `cy90-…`; jinak zapiš, který krok chybí. Snímek se do zdroje dat
   `free` nenačte (jen `synthetic`) — dál nepokračuj.
5. Starší agent: test U3 (fronta bez `capabilities`) stačí.
6. Detail `cy90-…` ukazuje nový zdroj dat a stav provisioningu; po
   přesunu nového řádku do koše je akce zase dostupná.

## Hotovo když

- Testy U1–U7 zelené, celá sada projde, `php -l`, frontend build
  a `npm test`, pokud se měnil frontend.
- Ověření 1–6 prošlo nebo je zapsáno, co a proč zůstalo.
- Docs podle kapitoly Dokumentace, odchylky zapsané.
- `**Stav:**` aktualizovaný a `python3 scripts/tasks-index.py` ve
  stejném commitu.

## Odchylky od zadání (2026-12-18)

- **D36 — `modules` nese jen modul konektoru** (`imports.oldShipard`),
  ne i jádro převodu. Strážní test stromu nedovolí, aby doplněk hostingu
  jmenoval doplněk importu; `ds-module enable` jádro převodu přibere
  závislostí konektoru. Rozhodnuto v konverzaci před implementací.
- **U3** — položka náhledu fronty (`peek=1`) sekci `conversion` nese také
  (výpis `--dry-run` agenta ukazuje „conversion of <zdroj>“).
- **U4** — `raw-source set` se neměnil: opakování se stejnými hodnotami už
  procházelo, přibyl integrační test. `docs/raw-layer.md` beze změny.
- **U5** — neplatná sekce `conversion` systému je výjimka s klíčem
  systému (chyba konfigurace), ne „systém převést nejde“. Klíč systému
  musí mít tvar druhu zdroje převodu.
- **U6** — výsledek akce je jen zpráva (akce záznamu neumí po provedení
  otevřít jiný záznam); nový zdroj dat otevírá akce detailu **Otevřít
  nový zdroj dat**. Dostupnost akce nekontroluje existenci tabulky
  požadavků (kontext akce při vykreslení detailu definice tabulek nenese;
  doplněk na `hosting.core` závisí). Bez serveru s provisioningem,
  aktivního uživatele nebo install modulu dialog jen řekne, co chybí
  (pole `select` bez nabídky složit nejde). Tvar zdrojového serveru drží
  vlastní konstanta akce shodná s tvarem aliasu přenosu — shodu hlídá
  test, doplněk importu se v kódu nejmenuje.
- **U7** — odkaz na nový zdroj dat je akce detailu (`open_detail`), ne
  položka skupiny Převod (vlastnosti detailu odkaz neumí).

## Ověření (2026-12-18)

Hosting `gn5c-m…`, testovací starý zdroj dat `cy90-…`; vývojový server
není na hostingu registrovaný (v `server.json` není sekce `hosting`),
agent proto běžel pomocným skriptem nad `HostingSyncRunner` s vlastním
adresářem zdrojů dat a právě vygenerovaným klíčem serveru.

1. ✔ `ds-upgrade`; akce dostupná u `cy90-…`, u smyšlených řádků
   v Konceptu ne.
2. ✔ Dialog předvyplněný (Vlastník a Install modul bez výchozí hodnoty —
   správce řádku není uživatel hostingu, server nabízí dva install
   moduly). Neplatné Web ID a neexistující vlastník = chyby polí. Platné
   provedení založilo požadavek se sekcí `conversion` a vazbu; akce pak
   dostupná nebyla.
3. ✔ chybová cesta: nanečisto agent požadavek ukázal, ostrý běh založil
   zdroj dat v režimu převodu s vypnutým cronem a skončil na
   `ds-module enable` — konektor není povolený politikou modulů. Požadavek
   je `failed` se zprávou o politice. **Zbývá člověku:**
   `sudo shpd-server module-policy allow imports.oldShipard <ID nového
   zdroje dat>`, přepnout požadavek zpět na `request` a pustit agenta —
   dokončí pokus nad existujícím adresářem (párování, doména, uživatel).
   `domain-add` zapisuje do `/etc/shipard` a na vývojovém stroji bez roota
   neprojde.
4. ✘ `raw-fetch --dry-run` — zdroj převodu se nespároval (krok 3), neověřeno.
5. ✔ testem fronty bez `capabilities`.
6. ✔ detail `cy90-…` ukazuje nový zdroj dat, stav Selhalo a chybu
   založení; koš nového řádku akci vrátil, obnova z koše ji skryla.

Na vývojovém serveru zůstal nový zdroj dat převodu (třída `free`, režim
převodu, cron vypnutý) a požadavek ve stavu `failed`.
