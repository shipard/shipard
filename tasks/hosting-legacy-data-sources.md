# Hosting — registr adresních klíčů a doplněk Staré zdroje dat (#191 D22–D31)

**Stav:** hotovo — 2026-12-13; #191 D28–D31 (nahrazují D19–D21, upravují D24 a odkládají D26) a D22, D23, D25, D27; kontrakt, odchylky od návrhu a záznam ověření 1–8 na vývojovém hostingu `docs/hosting.md` §5.3c; druhá strana `shipard-old` `modules/wkf/core/tasks/02-mail-router-key-hashes.md` zatím není — hashe a potvrzení ručně

> Zadání pro jednu session Claude Code. Design: #191 D5, D16, D22–D31,
> krok 4 z #208 D29. Kontrakt `docs/hosting.md` **§5.3c** a odstavec
> `target` v §5.3 — **ten je zdroj pravdy**. Když se zadání a kontrakt
> rozcházejí, zastav se a řekni to.

## Kontext

Mail-router umí doručit poštu do starého Shipardu (`target: "legacy"`,
#208 etapa 5) a starý Shipard má vstup s poštovním klíčem. Chybí
hosting: nezná staré zdroje dat, takže je nemůže dát do lookupu.

První pokus (větev `hosting-foreign-ds-v1`, čtyři commity) dával staré
zdroje dat do tabulky `hosting_core_data_sources` se sloupcem `system`.
Každé čtení tabulky (OIDC, provisioning, rekonciliace, statistiky, AI,
portál) pak muselo řádky cizího systému filtrovat a každé budoucí místo
by na to muselo pamatovat. Staré zdroje dat jsou dočasný problém, proto
mají žít **mimo jádro hostingu**, v doplňku, který se po převodech vypne.

Jádro hostingu dostane jen dvě obecná místa:

1. **Registr adresních klíčů** — jedna tabulka obsazených klíčů
   (`ds_id`, `web_id`, rezervovaná jména, klíče starých zdrojů dat)
   s unikátním indexem. Řeší jedinečnost napříč evidencemi a uvolnění
   klíče košem.
2. **Zdroje záznamů lookupu** — bod rozšíření, přes který doplněk přidá
   záznamy `target: "legacy"`.

Proč klíčů víc než `web_id`: starý přijímač dohledává adresu podle `gid`,
`dsId1` i `dsId2`. 37 ze 173 poštou dohledatelných zdrojů dat nemá
`dsId1` a jejich adresa jde jen přes `gid`. 73 `gid` má tvar
`xxxx-xxxx-xxxx-xxxx`, stejný jako `ds_id` Nového Shipardu — proto se
generátor `ds_id` musí ptát registru.

## Cíl

Část A — jádro hostingu (`hosting.core`):

1. Registr adresních klíčů, služba registru, vlastníci jako bod
   rozšíření, rezervovaná jména jako data (D29).
2. Tabulka DS klíče registruje; kontrola `web_id` a generátor `ds_id`
   přes registr; `unq_web_id` přestane být unikátní (D29).
3. Příkaz `hosting-address-keys check|rebuild` (D29).
4. Zdroje záznamů lookupu jako bod rozšíření; report routeru překládá
   klíče přes registr (D30).

Část B — doplněk `hosting.legacy`:

5. Doplněk, tabulka, číselník systémů, dokument, viewer a formulář
   (D28, D27, D31).
6. `shpd-ds hosting-legacy-import` (D22).
7. `shpd-ds hosting-legacy-mail-keys generate|export|confirm|status`
   (D23, D25).
8. Zdroj záznamů lookupu `legacyDataSources` (D24, D30).

Jádro hostingu doplněk **nejmenuje** (`docs/modules.md` §9). Žádné čtení
v OIDC, provisioningu, rekonciliaci, statistikách, AI ani portálu se
kvůli doplňku nemění.

## Před implementací přečti

- `docs/hosting.md` §4, §5.3, **§5.3c**, §5.3a (překlad klíčů reportu),
  §6.1 (pravidla `web_id`), §7
- `docs/modules.md` kap. 5 (pole `module.jsonc` → cfgItem, vzor
  `periodicInvoicingSources` a `importConnectors` v `ConfigCompiler`,
  `provisioners`, `commands`) a §9 (doplněk, `ModuleKindRules`);
  vzor doplňku `modules/facility/buildings/` (README, test, že jádro
  doplněk nejmenuje)
- `modules/hosting/core/tables/hosting_core_data_sources.jsonc` a `.md`
- `modules/hosting/core/src/HostingDataSourceDocument.php` — `validate()`
  (pravidla a duplicita `web_id`), `beforeSave()`, `RESERVED_WEB_IDS`,
  `checkWebIdRules()`, `generateUniqueDsId()`, šifrování `mail_token`
- `src/Api/Controller/HostingMailController.php::lookup()`
- `modules/hosting/core/src/MailRouter/RouterReportStore.php::resolveKeys()`
- `src/Api/Controller/HostingPortalController.php` — `check-web-id`,
  založení DS
- `modules/hosting/core/src/Command/` — vzor příkazů modulu
- větev `hosting-foreign-ds-v1` (`git show`, `git diff 33592b74
  hosting-foreign-ds-v1`) — **znovu použitelné**: `Systems/HostingSystems`
  (→ číselník doplňku), `Keys/AddressKeys` a `Keys/KeyCollision`
  (pravidla tvaru, kolize v sadě klíčů → služba registru),
  `Import/DataSourcesImport` + `ImportPlan` / `Item` / `Finding` /
  `Gateway` a `Command/HostingDsImportCommand` (→ import doplňku,
  jiná cílová tabulka) a jejich testy. **Nepoužít:** sloupce `system`
  a další v tabulce DS, filtry `HostingSystems::OWN` a změny
  `HostingDataSourceDocument` pro cizí systém.
- kontrakt starého Shipardu, checkout `~/sw/shipard` jen ke čtení:
  `modules/wkf/core/docs/mail-router.md` (hash `sha256:<hex>`,
  `config/mailRouter.json`) a `modules/wkf/core/libs/MailRouterKey.php`

## Pravidla

- **Zkoušky jen na hostingu se třídou `free`** na vývojovém serveru
  (`gn5c-m…`, celé ID v `CLAUDE.local.md` nebo `shpd-server ds-list
  --json`). Import jen ze **smyšleného souboru** (`example.com`,
  vymyšlené názvy). Skutečný export starého hostingu nese jména firem
  a e-maily — do zdroje dat `free` nepatří a do repa vůbec ne.
- Jediný skutečný zdroj dat starého Shipardu pro E2E je testovací
  `cy90-9od0-6is9-70j1` (fiktivní data, viz `CLAUDE.local.md` routeru).
  Ostatní zdroje dat na stroji starého Shipardu jsou kopie zákaznických
  dat — nic do nich neposílej a neměň.
- Poštovní klíč nesmí do logu, výjimky, odpovědi API, výpisu příkazu ani
  do detailu záznamu. Do chatu nanejvýš prvních 6 znaků.
- Testy jen s úzkým `--filter`, celá sada až na konci.

## Upřesnění (navazují na #191 D22–D31)

### Část A — jádro hostingu

- **U11 — Tabulka registru.** `hosting_core_address_keys` (tableId
  z `next-table-id`): `key` (`varchar` 60, `ascii`, binární porovnání —
  ověř, co definice tabulek umí; collation sloupce nesmí slučovat
  znaky), `kind` (`enumString` z cfgItem `hosting.core.addressKeyKinds`:
  `dsId`, `webId`, `sourceId`, `alias`, `reserved`), `owner`
  (`enumString` 40), `owner_id` (int), `created`. Unikátní index `key`,
  index (`owner`, `owner_id`). `systemManaged`, `adminOnly`, bez
  docStates, bez formuláře. Viewer jen ke čtení v Nastavení → Hosting
  (klíč, druh, vlastník, odkaz na řádek není nutný).
- **U12 — Služba registru.** Např.
  `Shipard\Module\Hosting\Core\AddressKeys\AddressKeyRegistry` — **jediný
  zápis** do tabulky:
  - `normalize(string): string` (trim, malá písmena),
  - `checkShape(kind, key): ?string` — pravidla tvaru z §5.3c (formát
    `web_id` z `WEB_ID_PATTERN`, `web_id` jen z číslic = `format`,
    předpony `new-` / `old-` = `reserved`; tvar `sourceId` a `alias`),
  - `collisions(owner, ownerId, keys): list<KeyCollision>` — jedním
    dotazem, klíče téhož řádku vlastníka se nepočítají,
  - `replace(owner, ownerId, keys)` — nastaví sadu klíčů řádku (smaže
    chybějící, vloží nové); porušení unikátního indexu → výjimka
    `KeyCollision` (dokument ji v transakci promění v chybu, nic se
    neuloží),
  - `release(owner, ownerId)`.

  Pravidla tvaru platí jen pro nový klíč nebo změněnou hodnotu (jako
  dnešní `validate()`); historický `web_id` (např. `home`) projde.
- **U13 — Vlastníci jako bod rozšíření.** Pole `hostingAddressKeyOwners`
  v `module.jsonc` (`{id, class}`) → cfgItem
  `hosting.core.addressKeyOwners` (vzor `periodicInvoicingSources`
  v `ModuleDefinition` a `ConfigCompiler`; duplicitní `id` = chyba
  kompilace). Rozhraní třídy vlastníka: `expectedKeys(db): iterable` —
  trojice (`ownerId`, `kind`, `key`) všech řádků, které klíče držet mají
  (pro `check` / `rebuild`). Pravidla deklarace hlídá test nad stromem.
  `hosting.core` registruje `dataSources` a `reserved`.
- **U14 — Tabulka DS v registru.** `HostingDataSourceDocument`:
  - `validate()`: duplicita `web_id` přes `AddressKeyRegistry::collisions()`
    místo dotazu do tabulky DS, hláška `DUPLICATE` beze změny; kontrola
    tvaru přes `checkShape()`.
  - uložení: v transakci uložení `replace('dataSources', id, [dsId,
    webId])` pro řádek mimo koš; přechod do koše (stav 90) = `release()`;
    obnova z koše = `replace()` a při kolizi chyba `_form` s kódem
    `key_taken`, přechod se neprovede. Ověř, kde přechody stavů běží
    (`stateTransitionsRunDocumentHooks`, `Document::trackStateChange`)
    a že insert i update jdou v transakci gateway.
  - `generateUniqueDsId()` se ptá registru (a tabulky DS kvůli
    `unq_ds_id`).
  - `unq_web_id` → obyčejný index. **Ověř, jestli `ds-upgrade` umí
    unikátní index změnit na neunikátní**; když ne, zastav se a řekni
    to (nepiš ruční SQL).
  - Portálové `check-web-id` a založení DS čtou obsazenost z registru.
- **U15 — Rezervovaná jména a naplnění registru.** Provisioner
  `hosting.core` (pole `provisioners`): rezervovaná jména
  (`RESERVED_WEB_IDS` + `hq`, `old`) jako řádky `reserved` a doplnění
  klíčů existujících řádků DS mimo koš (hosting na alfě má desítky DS).
  Idempotentně, bez mazání. Jméno, které už drží řádek DS (historický
  `home`), se nerezervuje a provisioner to vrátí v počtech. Kolize dvou
  řádků DS (nemá nastat, `web_id` byl unikátní) = výjimka, `ds-upgrade`
  skončí chybou.
- **U16 — `hosting-address-keys check|rebuild`.** Příkaz modulu
  (`commands`). `check [--json]` porovná registr s `expectedKeys()` všech
  vlastníků aktivních modulů: chybějící, osiřelé, cizí vlastník; exit 1
  při rozdílu. `rebuild [--dry-run]` doplní chybějící a smaže osiřelé;
  když by tentýž klíč chtěli dva vlastníci, vypíše to a nezapíše nic.
  Osiřelé řádky vlastníka, jehož modul není aktivní (vypnutý doplněk),
  `rebuild` smaže — a `check` je hlásí jako osiřelé.
- **U17 — Zdroje záznamů lookupu.** Pole `hostingMailLookupSources`
  (`{id, class}`) → cfgItem `hosting.core.mailLookupSources`, rozhraní
  `MailLookupSource::entries(db, cipher): array<string, array>` (klíč →
  `{api_url, api_token, target}`). `lookup()`: vlastní DS jako dnes,
  pak záznamy zdrojů seřazených podle `id`; klíč, který už v mapě je,
  se vynechá a zaloguje (vlastní DS mají přednost); **výjimka zdroje =
  503** `LOOKUP_SOURCE_FAILED` a zalogovat — router jede na posledním
  platném lookupu (ověř v `docs/operations/mail-router.md`, že lookup-sync
  při 5xx starý lookup drží). Bez zdrojů je odpověď i ETag beze změny.
- **U18 — Report přes registr.** `RouterReportStore::resolveKeys()`
  překládá klíče jedním dotazem do registru: vlastník `dataSources` →
  id řádku DS jako dnes; jiný vlastník → známý klíč, který se do denních
  počtů nezapíše a nepočítá se do `unknownKeys`; jinak neznámý.

### Část B — doplněk `hosting.legacy`

- **U19 — Doplněk.** `modules/hosting/legacy/` s `"kind": "addon"`,
  závislost `hosting.core`, README podle vzoru `facility.buildings`,
  `php scripts/modules-index.php`. Viewer a formulář v Nastavení →
  Hosting (`settingsItems`, podsekce `other.hosting`). Test, že
  `hosting.core` ani `install.*` doplněk nejmenují.
- **U20 — Tabulka a číselník.** `hosting_legacy_data_sources` podle
  §5.3c (`system` `enumString` 30 z cfgItem `hosting.legacy.systems`,
  `source_id` varchar 40, `name`, `url_app`, `web_id` varchar 50
  nullable, `aliases` varchar 250, `source_server` varchar 100,
  `admin_email`, `admin_name`, `mail_token` `encrypted_text`,
  `mail_key_deployed_at` datetime, `created`, `modified`, docStates
  `core.system.docStatesArchive`); unikátní index (`system`,
  `source_id`). Číselník systémů = `config/systems.jsonc` doplňku
  (z větve, klíč `mail` místo `mailTarget`, bez `shpd`).
- **U21 — Dokument.** `LegacyDataSourceDocument`: `source_id` povinné ve
  tvaru §5.3c, `url_app` povinné (`https://`), neznámý systém a změna
  `system` / `source_id` existujícího řádku = chyba; kolize klíčů přes
  `AddressKeyRegistry::collisions()` (chyba na poli `web_id` / `aliases`
  / `source_id`, `DUPLICATE`); uložení mimo koš = `replace(
  'legacyDataSources', …)`, koš = `release()`, obnova jako U14.
  Šifrování `mail_token` jako `HostingDataSourceDocument`; změna
  `mail_token` vynuluje `mail_key_deployed_at`. Vlastník
  `legacyDataSources` v `hostingAddressKeyOwners` doplňku.
- **U22 — Import.** `HostingLegacyImportCommand` (`hosting-legacy-import`)
  nad třídami z větve: čtení a validace do plánu s nálezy (kolize
  v souboru i proti registru), zápis v jedné transakci přes dokument
  tabulky. `--dry-run` nic nezapíše a vypíše totéž. Výstup: založeno,
  aktualizováno, beze změny, v koši přeskočeno, chybí v souboru (počet
  a `sourceId`), varování `webIdToAlias`. Exit 0 / 1 (nález). Formát
  §5.3c, nic navíc.
- **U23 — Klíče.** `HostingLegacyMailKeysCommand` s akcemi z §5.3c,
  logika ve službě — příkaz jen čte argumenty a vypisuje. `generate`
  zapisuje přes dokument. `export` zapíše soubor atomicky s právy
  `0600` (vlastník podle `FileOwnership`, jen když cíl leží v adresáři
  zdroje dat). `confirm` bere jeden nebo víc souborů, porovná `keyHash`
  s hashem dešifrovaného `mail_token` (`hash_equals`) a nastaví
  `mail_key_deployed_at = now` jen u shody; nesouhlas a neznámé
  `sourceId` vypíše. `status` je kontrola D25: exit 1, když existuje
  řádek systému s `mail` v Konceptu, bez klíče nebo s nenasazeným
  klíčem; archiv a koš se nepočítají.
- **U24 — Zdroj lookupu.** `LegacyMailLookupSource` (`legacyDataSources`
  v `hostingMailLookupSources` doplňku): řádky systému s `mail: legacy`
  ve stavu V pořádku s nasazeným klíčem, každý klíč řádku → `{api_url:
  url_app, api_token, target: "legacy"}`. Nedešifrovatelný klíč =
  řádek vynechat a zalogovat (bez hodnoty), ne výjimka.
- **U25 — Admin UI.** Viewer: systém, `source_id`, `web_id`, štítek
  stavu klíče (žádný / nenasazený / nasazený). Detail: Přehled s poli
  §5.3c a stavem klíče s časem nasazení, bez hodnoty klíče. Formulář:
  pole §5.3c, `mail_token` přes opt-in citlivé pole. Hlavní cesta je
  import, ruční založení jde. Portál ani akce Pozvat správce nejsou
  (D31).

## Změny po souborech

- `modules/hosting/core/`: tabulka registru + `.md`, cfgItemy
  `addressKeyKinds`, `AddressKeys/` (služba, kolize, vlastníci
  `dataSources` a `reserved`, rozhraní), provisioner, příkaz
  `hosting-address-keys`, `MailRouter/` (rozhraní `MailLookupSource`),
  `HostingDataSourceDocument`, `RouterReportStore`, `module.jsonc`.
- `src/Core/Module/ModuleDefinition.php` a `src/Core/Config/ConfigCompiler.php`:
  pole `hostingAddressKeyOwners` a `hostingMailLookupSources`.
- `src/Api/Controller/HostingMailController.php` (U17),
  `HostingPortalController.php` (`check-web-id`, U14).
- `modules/hosting/legacy/`: vše z části B.
- Dokumentace: `docs/hosting.md` §5.3c z „návrh“ na „hotovo“
  s odchylkami, §4; `docs/modules.md` kap. 5 (nová pole); `docs/cli.md`
  (`hosting-address-keys`, `hosting-legacy-import`,
  `hosting-legacy-mail-keys`); `docs/operations/mail-router.md` —
  postup přidání staré domény (D25): `status` → doména na router →
  `postfix apply` → MX → sledovat `unknown_data_source`. Nápověda se
  nemění (hosting nemá stránku v `help/`) — ověř to.

## Testy

- Registr: normalizace, pravidla tvaru (historická hodnota projde),
  kolize jedním dotazem, `replace` / `release`, unikátní index jako
  poslední autorita, koš uvolní, obnova s obsazeným klíčem selže.
- Tabulka DS: `web_id` obsazený řádkem jiného vlastníka = `DUPLICATE`,
  `web_id` řádku v koši jde znovu použít, generátor `ds_id` obejde klíč
  v registru, `check-web-id` čte registr.
- Provisioner: rezervovaná jména, doplnění existujících DS, `home`
  držený řádkem DS, druhý běh nic nezapíše.
- `check` / `rebuild`: chybějící, osiřelé, dva vlastníci téhož klíče.
- Lookup: bez zdrojů beze změny včetně ETagu; záznamy zdroje; kolize
  s vlastním DS vynechána; výjimka zdroje = 503.
- Report: klíč DS, klíč jiného vlastníka (ne neznámý), neznámý klíč.
- Doplněk: dokument (kolize, koš, šifrování, vynulování potvrzení),
  import (nálezy s cestou, `webIdToAlias`, nic se nezapíše při chybě,
  opakovaný import beze změny), klíče (generate jen ve stavu V pořádku,
  confirm jen při shodě hashe, `status` exit), zdroj lookupu (jen
  nasazený klíč a stav 40, všechny klíče řádku).
- Vzory: `HostingMailControllerTest`, `InMemoryHostingMailDb`,
  `HostingPortalControllerTest`, testy z větve `hosting-foreign-ds-v1`.

## Ověření (vývojový server)

1. `ds-upgrade` hostingu `gn5c-m…`; `hosting-address-keys check` = 0
   rozdílů (provisioner naplnil registr).
2. `ds-module enable hosting.legacy` na `gn5c-m…`.
3. Smyšlený importní soubor (5–6 řádků: s `webId`, bez `webId`,
   s aliasem, s dvouznakovým `webId`, s kolizí s `web_id` existujícího
   DS) — `--dry-run` hlásí nálezy, po opravě import založí Koncepty.
   Druhý import = beze změny. `check` = 0 rozdílů.
4. Jeden řádek pro testovací zdroj dat starého Shipardu `cy90-…`
   (`sourceId` = jeho ID, `url` = jeho adresa). Do V pořádku,
   `hosting-legacy-mail-keys generate`, `export`.
5. Druhá strana: na stroji starého Shipardu příkaz z `shipard-old`
   tasku 02 zapíše hash jen `cy90-…` a vytvoří potvrzení (pokud task 02
   ještě není hotový, vyrob potvrzení ručně podle §5.3c a zapiš hash do
   `config/mailRouter.json` `cy90-…` ručně). `confirm` → řádek
   nasazený, `status` vypíše jen zbylé Koncepty.
6. Lookup hostingu obsahuje záznamy `cy90-…` s `target: "legacy"`,
   záznamy DS se nezměnily. Testovací router (lookup-sync proti
   `gn5c-m…`, `CLAUDE.local.md` routeru) doručí zkušební zprávu do
   `cy90-…`: `trace` → `legacy`, 201. Report routeru nehlásí klíč
   `cy90-…` jako neznámý.
7. Řádek starého zdroje dat do koše → jeho klíče zmizí z registru
   i z lookupu; nový DS s jeho uvolněným `web_id` jde založit.
8. `ds-module disable hosting.legacy` → lookup bez záznamů `legacy`,
   `check` hlásí osiřelé klíče, `rebuild` je smaže. Pak doplněk znovu
   zapnout a `rebuild` klíče vrátí.

## Hotovo když

- Testy U11–U25 zelené, celá sada projde, `php -l`, frontend build
  a `npm test` (pokud se frontend měnil).
- Ověření 1–8 prošlo, odchylky zapsané v §5.3c. *(2026-12-13: prošlo;
  krok 5 ručně, protože task 02 v `shipard-old` není; ověření našlo
  dvojí šifrování tajemství při přechodu stavu — opraveno v obou
  dokumentech, §5.3c.)*
- `**Stav:**` aktualizovaný a `python3 scripts/tasks-index.py` ve
  stejném commitu.
