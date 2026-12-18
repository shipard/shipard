# Příkazy pro propojení se starým serverem a štítek před prvním snímkem (#191 D41, #185 D42)

**Stav:** hotovo — 2026-12-18 (#191 D41, upřesnění #185 D42): blok `code` s tlačítkem Kopírovat, `gateway` v číselníku systémů, `Conversion\ConnectionCommands`, tab Propojení v detailu starého zdroje dat, štítek Převod dat v režimu převodu před prvním snímkem; odchylky a ověření na konci zadání

> Zadání pro jednu session Claude Code. Design: #191 D35–D41
> (komentáře 2026-12-18), #185 D42, D65, D95 (upřesnění D42 2026-12-18).
> Když se zadání a kód nebo dokumentace rozcházejí, zastav se a řekni to.

## Kontext

Akce Zahájit převod (`tasks/hosting-conversion-start.md`) založí převodní
zdroj dat v režimu převodu se spárovaným zdrojem převodu. Aby šel stáhnout
první snímek, musí správce ručně propojit servery a povolit zdroj na bráně
starého serveru (D39, `docs/hosting.md` §5.3d). Příkazy dnes skládá z
dokumentace a hledá k nim údaje.

D41: detail starého zdroje dat s otevřeným převodem je ukáže hotové, ve
třech blocích s tlačítkem Kopírovat. Veřejný klíč nového serveru ani klíč
hostitele starého serveru hosting nezná a znát nemá (SSH identita patří
`imports.core`, jádro o ní neví). Proto příkaz pro jeden server **vypíše
hotový příkaz pro druhý server** — správce jen kopíruje a vkládá, nic
nevyplňuje. Klíč hostitele starého serveru přijde ze starého serveru přes
přihlášení správce, takže odpadá `ssh-keyscan` a porovnání otisku
(`docs/raw-layer.md` kap. 13.4, krok 4).

Upřesnění #185 D42: převodní zdroj dat z hostingu nemá do prvního
`raw-fetch` žádný snímek, takže štítek „Převod dat“ chybí a na režim
převodu upozorňuje jen štítek pojistky pošty.

## Cíl

1. Sdílený blok obsahu `code` umí tlačítko Kopírovat (D41).
2. Číselník systémů doplňku nese údaje brány zdrojového systému (D41).
3. Jedna čistá třída skládá příkazy propojení z údajů hostingu (D41).
4. Detail starého zdroje dat s otevřeným převodem je ukáže (D41).
5. Štítek Převod dat v režimu převodu před prvním snímkem (#185 D42).

## Před implementací přečti

- `docs/hosting.md` §5.3d (Zahájit převod, ruční kroky D39)
- `docs/raw-layer.md` kap. 12 (brána, `key add`, `allow`, `check`)
  a kap. 13.4 (SSH identita serveru, `config`, `known_hosts`,
  `raw-ssh-key`, `raw-remote-check`, tvar aliasu `remote`)
- `modules/imports/core/src/Command/RawSshKeyCommand.php`,
  `Transport/Ssh/SshIdentity.php`, `Transport/Ssh/SshCommand.php`
  (`isAlias()`), `Command/RawRemoteCheckCommand.php`,
  `Command/RawFetchCommand.php`
- brána na starém serveru: README `tools/raw-export/README.md` v repu
  starého Shipardu (cesty `/usr/lib/shipard/tools/raw-export/…`, uživatel
  `shpd`, `register`, `allow`, `key add`, `check`) — veřejná kopie brány je
  `scripts/raw-pack/shpd-raw-export.py` a `scripts/raw-pack/README.md`
  (tvar jména klienta, chování `key add` při opakování)
- `modules/hosting/legacy/` — `config/systems.jsonc`, `LegacySystems`,
  `Conversion\SystemConversion`, `Conversion\OpenConversion`,
  `Ui\LegacyDataSourcesViewer` (`detailTabs()`, `conversionItems()`),
  `config/viewerDetailLabels.jsonc`
- `src/Core/Viewer/Detail/DetailContent.php` a kontrakt bloků,
  `frontend/src/components/content/ContentBlock.svelte`, `docs/frontend.md`
  → tabulka bloků obsahu (řádek `code`); vzor kopírování do schránky
  `frontend/src/components/chat/TableBlock.svelte`
- `modules/imports/core/src/Status/ConversionStatusProvider.php`,
  `config/statusTexts.jsonc`, `Raw\RawRegistry::convertingSources()`,
  `docs/import-converter.md` § 7 (položka stavového řádku)

## Pravidla

- Do příkazů jdou jen hodnoty, které projdou svým tvarem (U3). Jinak se
  příkaz nesloží a detail ukáže hlášku, kterou hodnotu opravit — nikdy
  příkaz s neověřenou hodnotou.
- V příkazech ani v detailu není nic tajného: veřejný klíč vypisuje
  server sám, hesla nikde.
- Co platí jen pro starý Shipard, je v číselníku systémů, ne v PHP
  (`LegacySystems` — „kód se na klíč systému neptá“).
- Jádro hostingu doplněk nejmenuje; `hosting.core` nezávisí na
  `imports.core` (testy nad stromem dál zelené).
- Na starém serveru ani v `/etc/shipard/` nic neměň. Skládání příkazů se
  ověřuje testy a `bash -n`, běh v dočasném adresáři (U3), ne na
  skutečných serverech.

## Upřesnění

### U1 — Tlačítko Kopírovat u bloku `code`

- Blok `code` smí nést `copy: true` (výchozí `false`). Kontrakt bloků
  obsahu klíč povolí; jiný typ hodnoty = porušení kontraktu.
- `ContentBlock.svelte`: u `copy` tlačítko Kopírovat (ikona z `icons.js`,
  text z i18n aplikace, cs + en) zkopíruje přesně `text` bloku přes
  `navigator.clipboard.writeText()`; potvrzení krátce na tlačítku nebo
  globálním `noticeStore`. Bez `navigator.clipboard` (nezabezpečený
  kontext) se tlačítko neukáže.
- `docs/frontend.md` → řádek `code` v tabulce bloků.

### U2 — Údaje brány v číselníku systémů

`conversion` systému dostane nepovinnou sekci `gateway`, u `oldShipard`:

```jsonc
"gateway": {
  "user": "shpd",
  "port": 22,
  "script": "/usr/lib/shipard/tools/raw-export/shpd-raw-export.py",
  "register": "/usr/lib/shipard/tools/raw-export/oldshipard-register.py register {sourceId}"
}
```

- `SystemConversion` ji čte a ověřuje (uživatel tvaru jména účtu, port
  1–65535, cesty absolutní a bez mezer a uvozovek, šablona `register`
  s jediným zástupcem `{sourceId}`). Neplatná sekce = chyba čtení
  číselníku jako u ostatních klíčů.
- Bez `gateway` systém příkazy propojení nemá a detail je neukáže.
- Ověř cesty a jména příkazů proti README brány starého Shipardu.

### U3 — Skládání příkazů

Čistá třída, např. `Conversion\ConnectionCommands`, vstup: `gateway`
systému, fqdn nového serveru (`hosting_core_servers.fqdn` serveru nového
zdroje dat), `ds_id` nového zdroje dat, `source_server` a `source_id`
starého zdroje dat a kód zdroje převodu (`source` ze sekce `conversion`
nového zdroje dat — `<systém>-<source_id>`). Výstup: tři texty příkazů,
nebo seznam hodnot, které neprošly tvarem.

Tvary: jméno klienta = fqdn nového serveru malými písmeny podle pravidla
brány (`[a-z0-9][a-z0-9.-]*`, ověř v bráně); `source_server` podle
`SshCommand::isAlias()` (vzor převezmi, `hosting.legacy` na
`imports.core` nezávisí — test vzory porovná); `ds_id` podle
`IdGenerator::ID_PATTERN`; kód zdroje podle `ConversionRequest`.

Příkazy jsou pro bash, každý blok jeden řádek nebo pár řádků spojených
`&&`, idempotentní:

1. **Propojení serverů — nový server.** V adresáři libovolného zdroje dat
   s `imports.core` (adresář nového zdroje dat
   `/opt/shipard/data-sources/<ds_id>`): `sudo shpd-ds raw-ssh-key`
   (výstup potlačit — vyrobí klíč, existující nepřepíše); doplní do
   `/etc/shipard/ssh/config` blok `Host <source_server>` s `HostName`,
   `User` a `Port` z `gateway`, **jen když tam řádek `Host
   <source_server>` ještě není**; pak **vypíše** hotový příkaz pro starý
   server:
   - `key add <klient>` s veřejným klíčem z
     `/etc/shipard/ssh/id_ed25519.pub` (here-doc, ne argument);
   - za ním příkaz, který **vypíše** hotový příkaz pro nový server: řádek
     `<source_server> <typ> <klíč>` z `/etc/ssh/ssh_host_ed25519_key.pub`
     starého serveru se zapíše do `/etc/shipard/ssh/known_hosts`, jen
     když tam ještě není (`grep -qxF … || … tee -a`).
   Nakonec srovnat vlastníka souborů (`shpd-server fix-permissions`,
   nebo co doporučuje kap. 13.4 — ověř).
2. **Starý Shipard** (za zdroj dat): `register` podle šablony,
   `<script> allow <kód zdroje> <klient>`, `<script> check`, vše pod
   `sudo`.
3. **Nový Shipard** (za zdroj dat): `cd /opt/shipard/data-sources/<ds_id>
   && shpd-ds raw-remote-check <source_server> && shpd-ds raw-fetch <kód
   zdroje> --dry-run`.

Kořen zdrojů dat `/opt/shipard/data-sources` ber z místa, kde ho jádro
má jako výchozí (nehardcoduj druhou kopii); hosting cestu na cizím
serveru jinak nezná.

Testy: přesný text příkazů pro vzorové hodnoty, každá neplatná hodnota,
`bash -n` nad všemi bloky i nad vypsanými příkazy a **běh v dočasném
adresáři**: bloky s cestami přesměrovanými do dočasného adresáře
(parametr třídy jen pro test) a s náhradou `sudo` / `shpd-ds` /
skriptu brány prázdnými skripty — první běh soubory doplní, druhý nic
nezmění, vypsaný příkaz pro starý server a pak pro nový server jde
spustit a zapíše očekávaný řádek právě jednou.

### U4 — Detail starého zdroje dat

- Jen s otevřeným převodem (`OpenConversion::of()`) a systémem s
  `gateway`: v detailu tab **Propojení** (nebo sekce za blokem Převod —
  rozhodni podle délky detailu; tab je vhodnější). Tři nadpisy
  (Propojení serverů — jednou za dvojici serverů; Starý Shipard; Nový
  Shipard), pod každým krátký text, kde příkaz pustit, a blok `code`
  s `copy: true`. U Propojení serverů vysvětlí, že výstup příkazu je
  příkaz pro druhý server.
- Neplatné hodnoty z U3 = hláška `notice` s tím, co opravit (např.
  `source_server` v detailu starého zdroje dat), bloky se nezobrazí.
- Server nového zdroje dat bez `fqdn` = hláška.
- Texty z `hosting.legacy.viewerDetailLabels` (cs + en), žádné literály
  (`ViewerSourceTextsTest`).

### U5 — Štítek Převod dat před prvním snímkem (#185 D42)

`ConversionStatusProvider::collect()`: když `convertingSources()` nic
nevrátí a zdroj dat je v režimu převodu (`dsConfig->isConversion()`),
vrátí položku se stejným id, ikonou a tónem a s textem z katalogu
(nový klíč `conversion.text.waiting`: zdroj dat je v režimu převodu
a čeká na první snímek; data se při převodu přestavují). Akce na stránku
Převod dat jen pro správce jako dnes. Mimo režim převodu beze změny.
`docs/import-converter.md` § 7 doplň.

## Dokumentace

- `docs/hosting.md` §5.3d — ruční kroky odkazují na příkazy v detailu,
  tvar `gateway` v číselníku systémů.
- `modules/hosting/legacy/README.md` (Co kde je).
- `docs/frontend.md` (blok `code`, `copy`).
- `docs/import-converter.md` § 7 (U5).

## Testy

- U1: kontrakt bloku `code` s `copy`; frontend — čistá funkce, pokud
  vznikne, a build.
- U2: `SystemConversion` s `gateway`, bez ní, neplatné hodnoty.
- U3: viz výše.
- U4: detail s otevřeným převodem a `gateway` (tři bloky), bez
  otevřeného převodu (nic), s neplatnou hodnotou (hláška).
- U5: režim převodu bez snímku → položka s textem čekání; se snímkem
  beze změny; mimo režim převodu bez snímku → nic.

## Ověření (vývojový server)

Hosting `gn5c-…` (free), řádek `cy90-…` s otevřeným převodem z ověření
tasku `hosting-conversion-start`, pokud je; jinak ho tamtéž založ akcí.

1. `ds-upgrade` hostingu; detail `cy90-…` ukáže tab Propojení se třemi
   bloky a tlačítkem Kopírovat (v prohlížeči přes https vstup).
2. Zkopírovaný text je přesně text bloku; `bash -n` nad ním projde.
3. Na zdroji dat `free` v režimu převodu bez snímku (`ds-conversion on`)
   stavový řádek ukáže Převod dat s textem čekání; po `ds-conversion off`
   zmizí.

## Hotovo když

- Testy U1–U5 zelené, celá sada projde, `php -l`, frontend build,
  `npm test`, `npm run check:i18n`.
- Ověření 1–3 prošlo nebo je zapsáno, co a proč zůstalo.
- Docs podle kapitoly Dokumentace.
- `**Stav:**` aktualizovaný a `python3 scripts/tasks-index.py` ve
  stejném commitu.

## Odchylky od zadání (2026-12-18)

- **`HostKeyAlias <source_server>` v bloku aliasu** — zadání ho nejmenuje.
  Řádek `known_hosts` `<source_server> <typ> <klíč>` platí i bez něj,
  dokud je `HostName` shodný s aliasem (OpenSSH při jiném portu zkusí
  i jméno bez portu — ověřeno dočasným `sshd` na vysokém portu). Jakmile
  správce `HostName` ručně změní (jiné jméno, IP adresa), hledal by se
  klíč pod novým jménem; `HostKeyAlias` hledání drží na aliasu. Volba
  potvrzená před implementací; jde odebrat bez dalších změn.
- **Vlastník souborů přes `chown --reference=/etc/shipard/ssh` + `chmod
  600`**, ne `fix-permissions` — ten se bez `--force` ptá a prochází celý
  server. Potvrzeno před implementací.
- **Štítek Převod dat mizí po zamčení zdroje převodu i v režimu převodu**
  (U5 říká jen „`convertingSources()` nic nevrátí a zdroj dat je v režimu
  převodu“): zdroj dat se zdroji převodu, které jsou všechny zamčené,
  převod skončil a text „čeká na první snímek“ by nebyl pravda
  (`RawRegistry::conversionEnded()`, druhý dotaz jen v této větvi).
  Otevřený zdroj po `raw-drop` položku v režimu převodu drží.
- **Kontrakt bloku `code` hlídá jen `copy`** (boolean) — `text` blok
  povinně nenese, sdílené testy posílají i holý `{type: "code"}`.
- **Text dialogu Zahájit převod** odkazuje na tab Propojení (U4 to
  nežádalo; dřív posílal jen do dokumentace).
- Uživatelská stránka `help/co-shipard-umi.md` má větu o štítku před
  prvním snímkem (štítek popisovala už dřív).

## Ověření (2026-12-18)

- Celá jednotková sada (17 359 testů) prošla; `php -l`, `npm test` (792),
  `npm run check:i18n`, `npm run build`, kontroly CSS v pre-commitu.
- Skládání příkazů: `ConnectionCommandsTest` — přesný text, `bash -n`,
  běh v dočasném adresáři se stuby (opakovatelnost, chybějící klíče).
  Navíc ručně proti dočasnému `sshd` ve scratchpadu s přesměrovanými
  cestami: blok 1 → vypsaný příkaz 2 → vypsaný příkaz 3 → `ssh` přes
  zapsaný `config` a `known_hosts` se spojilo. Na skutečných serverech ani
  v `/etc/shipard/` se nic nepouštělo.
- Hosting `gn5c-m…` po `ds-upgrade`, řádek `cy90-…` v headless Chromiu
  přes https vstup: tab Propojení se třemi nadpisy a třemi bloky;
  Kopírovat dá do schránky přesně text bloku (shoda s odpovědí API
  i s `<pre>`), popisek se na 2 s změní na Zkopírováno; `bash -n` nad
  všemi třemi zkopírovanými texty projde. Integrační
  `ViewerDetailContractTest` nad `gn5c-m…` zelený.
- Štítek: `4l3j-z…` (free, doplněk importu aktivní, žádný zdroj převodu) —
  před `ds-conversion on` položka není, po něm `GET /_ui/status-items`
  vrací `imports.core.conversion` s textem čekání a akcí Otevřít Převod
  dat, po `ds-conversion off` zase není. Český text až po `ds-upgrade`
  (do té doby anglický fallback).
- **Neověřeno:** běh příkazů na skutečné dvojici serverů (první převod),
  stav štítku u zdroje dat založeného hostingem (`ox6r-q…` nemá doplněk
  importu zapnutý — založení skončilo `failed` dřív) a štítek v prohlížeči
  (jen odpověď API). Dočasní uživatelé `smoke-connect` na `gn5c-m…`
  a `4l3j-z…` jsou smazaní.
- `ViewerDetailContractTest::testOverviewDoesNotRepeatHeader` nad `blkm-i…`
  padá na vieweru `core.units` (položka Kód opakuje podtitulek) — s tímto
  taskem nesouvisí.
