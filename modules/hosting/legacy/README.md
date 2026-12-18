# Modul: Staré zdroje dat (hosting.legacy)

Doplněk hostingu pro **zdroje dat starého Shipardu** (#191 D22–D31,
D35–D40, `docs/hosting.md` §5.3c, §5.3d): evidence, do které se importují zdroje dat
starého systému, jejich adresní klíče (ID ve zdrojovém systému, `web_id`,
aliasy) v registru adresních klíčů hostingu a poštovní klíče, se kterými
mail-router doručuje poštu starému systému (`target: "legacy"`). Až budou
všechny zdroje dat převedené, doplněk se vypne a hosting o starém systému
přestane vědět. Převod starého zdroje dat tu začíná akcí **Zahájit
převod** — hosting založí požadavek na nový zdroj dat v režimu převodu
a starý zdroj dat nese vazbu na něj.

Modul je **doplněk** (`"kind": "addon"`, `docs/modules.md` §9): není součástí
`install.hosting`, jádro hostingu ho nejmenuje a napojuje se jen přes dva
body rozšíření `hosting.core` — vlastník adresních klíčů
(`hostingAddressKeyOwners`) a zdroj záznamů lookupu
(`hostingMailLookupSources`). Je to doplněk s omezením (`"restricted": true`,
`docs/modules.md` 10.10): smí ho zapnout jen zdroj dat, kterému ho povolí
politika modulů serveru, a jen zdroj dat, který `hosting.core` už má —
doplněk jádro hostingu nepřinese (#216 D1). Na stránce Doplňky se
nenabízí (`"offer": "none"`, #216 D5); povolí a zapne ho správce serveru:

```bash
sudo shpd-server module-policy allow hosting.legacy <id hostingového zdroje dat>
shpd-ds ds-module enable hosting.legacy
```

Vypnutí (`ds-module disable hosting.legacy`) skryje viewer a příkazy
a lookup přestane staré zdroje dat nést; tabulka i data zůstávají, klíče
v registru po vypnutí uklidí `shpd-ds hosting-address-keys rebuild`
(a po novém zapnutí je tamtéž vrátí).

## Závislosti

- `hosting.core` — registr adresních klíčů (`AddressKeyRegistry`,
  `AddressKeyShape`), rozhraní `AddressKeyOwner` a `MailLookupSource`

## Tabulka

| Tabulka | Popis |
|---|---|
| [hosting_legacy_data_sources](tables/hosting_legacy_data_sources.jsonc) | Starý zdroj dat — systém (cfgItem `hosting.legacy.systems`), `source_id`, název, `web_id`, aliasy, adresa aplikace, server, správce, šifrovaný poštovní klíč a čas jeho nasazení; unikátní (`system`, `source_id`); stavy archivu, přechody přes dokument |

## Co kde je

- `LegacySystems` — jediné čtení cfgItem `hosting.legacy.systems` (systém
  má `name` a `mail: legacy`, nebo poštu nemá; nepovinná sekce
  `conversion` říká, čím se systém převádí — `conversionOf()`). Kód se na
  klíč systému neptá.
- `LegacyKeys` — jediné místo, které ví, z čeho se skládají adresní klíče
  řádku (`source_id` → `sourceId`, `web_id` → `webId`, aliasy → `alias`).
- `LegacyDataSourceDocument` — pravidla řádku: systém a `source_id`
  neměnné, `url_app` `https://`, tvar `web_id` a aliasů, kolize přes
  registr (obnova z koše s obsazeným klíčem = `key_taken`), šifrování
  klíče (nový klíč ruší potvrzení nasazení), zápis klíčů do registru
  v `afterPersist()` (koš uvolní).
- `LegacyKeyOwner` — vlastník `legacyDataSources` pro `hosting-address-keys`.
- `LegacyMailLookupSource` — záznamy lookupu: řádky V pořádku s nasazeným
  klíčem v systému s poštou, všechny klíče řádku → `{api_url, api_token,
  target: "legacy"}`.
- `Import\LegacyImport` — formát `shpd.hosting.dataSourcesImport.v1`,
  `plan()` (nic nezapíše) a `apply()` (jedna transakce cestou dokumentu).
- `MailKeys\MailKeyService` — `generate` / `export` / `confirm` / `status`;
  `MailKeyHash` sdílí tvar klíče a hashe se starým Shipardem
  (`shpd_mr_` + 64 hex, `sha256:<hex>`).
- `Command\HostingLegacyImportCommand`, `Command\HostingLegacyMailKeysCommand`
  — `shpd-ds hosting-legacy-import`, `shpd-ds hosting-legacy-mail-keys`
  (`docs/cli.md` → Hosting).
- `Ui\LegacyDataSourcesViewer`, `Ui\LegacyDataSourcesForm` — Nastavení →
  Hosting → Staré zdroje dat (jen administrátor); hodnotu poštovního klíče
  neukazují.
- `Conversion\SystemConversion` — sekce `conversion` systému (modul
  konektoru, druh přenosu, klíč nastavení se jménem zdrojového serveru);
  `requestFor()` z řádku složí sekci `conversion` požadavku na nový zdroj
  dat. Druh zdroje převodu je klíč systému.
- `Conversion\StartConversionAction` — akce záznamu **Zahájit převod**
  (`recordActions`, jen správce; `docs/hosting.md` §5.3d): dialog
  předvyplněný z řádku, v jedné transakci požadavek na nový zdroj dat
  cestou `HostingDataSourceDocument` a vazba na starém zdroji dat. Texty
  přes `Conversion\ConversionTexts` z katalogu vieweru.
- `Conversion\SystemGateway` — sekce `conversion.gateway` systému: údaje
  brány zdrojového systému (uživatel a port SSH, skript brány, šablona
  registrace zdroje dat s `{sourceId}`). Co je specifické pro starý
  Shipard, je v číselníku systémů, ne v PHP.
- `Conversion\ConnectionCommands` — jediné místo, které skládá **příkazy
  pro propojení se starým serverem** (#191 D41): tři bloky (propojení
  serverů, starý server, nový server), opakovatelné, jen z hodnot, které
  projdou svým tvarem — jinak seznam `invalid` a žádný příkaz. Nic tajného
  v nich není. Cesty SSH identity a vzor klienta brány drží shodné
  s doplňkem importu a s bránou `ConnectionCommandsTest` (včetně `bash -n`
  a běhu v dočasném adresáři).
- `Conversion\OpenConversion` — jediné místo pravidla „otevřený převod“
  (vazba `conversion_ds` na nový zdroj dat, který není v koši); čte ho
  akce, seznam (štítek „převádí se“) i detail (skupina Převod, akce
  Otevřít nový zdroj dat, tab **Propojení** s příkazy a tlačítkem
  Kopírovat — `Ui\LegacyDataSourcesViewer`).

## Pravidla

- Doplněk nejmenuje doplněk importu: sekce `conversion` nese jen modul
  konektoru, jádro převodu přijde jeho závislostí. Tvar sekce požadavku
  zná jen `Core\Server\ConversionRequest`.
- Vazbu `conversion_ds` a čas `conversion_started_at` zapisuje jen akce
  Zahájit převod; formulář je neukazuje.
- Akce nic nezakládá na serveru a nesahá na zdrojový server — ruční kroky
  jsou v `docs/hosting.md` §5.3d.
- Poštovní klíč nejde do logu, výjimky, odpovědi API, výpisu příkazu ani do
  detailu záznamu — jen hash do souboru pro servery starého systému.
- Import nikdy nevypisuje jména a e-maily správců, jen `sourceId` a nálezy.
- Zkoušky jen na hostingu se třídou `free` a jen se smyšleným souborem
  (`example.com`). Skutečný export starého hostingu nese jména firem.
