# Hosting — zdroje dat jiného systému: evidence, import, poštovní klíče, legacy lookup (#191 D19–D27)

**Stav:** naplánováno — #191 D19–D27 (komentář 2026-12-12), kontrakt `docs/hosting.md` §5.3c; druhá strana `shipard-old` `modules/wkf/core/tasks/02-mail-router-key-hashes.md`

> Zadání pro jednu session Claude Code. Design: #191 D5, D16 a D19–D27,
> krok 4 z #208 D29. Kontrakt `docs/hosting.md` **§5.3c** a odstavec
> `target` v §5.3 — **ten je zdroj pravdy**. Když se zadání a kontrakt
> rozcházejí, zastav se a řekni to.

## Kontext

Mail-router umí doručit poštu do starého Shipardu (`target: "legacy"`,
#208 etapa 5) a starý Shipard má vstup s poštovním klíčem. Chybí
hosting: nezná staré zdroje dat, takže je nemůže dát do lookupu.

Hosting bude evidovat i zdroje dat jiného systému, ve stejné tabulce
`hosting_core_data_sources` se sloupcem `system`. Tím sdílejí jmenný
prostor `web_id`, vazby uživatelů a portál. Evidence vzniká importem
souboru do Konceptu (správce ji pak ve starém systému i tady pročistí).
Ve stavu V pořádku řádek dostane poštovní klíč. Na starý server jde jen
hash. Do lookupu jde řádek teprve tehdy, když starý server hash potvrdí.

Proč klíčů víc než `web_id`: starý přijímač dohledává adresu podle `gid`,
`dsId1` i `dsId2`. 37 ze 173 poštou dohledatelných zdrojů dat nemá
`dsId1` a jejich adresa jde jen přes `gid`. 73 `gid` má tvar
`xxxx-xxxx-xxxx-xxxx`, stejný jako `ds_id` Nového Shipardu.

## Cíl

1. Sloupce a číselník systémů (D19, D20, D27), pravidla podle systému
   na jednom místě.
2. Adresní klíče na jednom místě a jejich kolize (D21), použité
   lookupem, reportem routeru, validací `web_id` a generátorem `ds_id`.
3. `shpd-ds hosting-ds-import` (D22).
4. `shpd-ds hosting-mail-keys generate|export|confirm|status` (D23, D25).
5. Lookup se záznamy `legacy` (D24).
6. Karta na portálu a akce záznamu Pozvat správce (D26).
7. Viewer a formulář pro řádky jiného systému, dokumentace.

## Před implementací přečti

- `docs/hosting.md` §4, §5.3, **§5.3c**, §5.3a (překlad klíčů reportu),
  §6.1 (pravidla `web_id`), §7
- `modules/hosting/core/tables/hosting_core_data_sources.jsonc` a `.md`
- `modules/hosting/core/src/HostingDataSourceDocument.php` — `validate()`,
  `beforeSave()`, `RESERVED_WEB_IDS`, `checkWebIdRules()`,
  `generateUniqueDsId()`, šifrování `mail_token`
- `src/Api/Controller/HostingMailController.php::lookup()`
- `modules/hosting/core/src/MailRouter/RouterReportStore.php::resolveKeys()`
- `src/Api/Controller/HostingPortalController.php` — my-datasources,
  check-web-id, create-datasource, limit vlastněných DS
- `src/Api/Controller/HostingServerController.php` — reconcile, queue,
  confirm; `HostingOidcController.php` (klient podle `ds_id`)
- `modules/hosting/core/src/Command/` — vzor příkazů modulu,
  `HostingOidcClientCommand`, `HostingAiTokenCommand`
- `modules/hosting/core/src/DataSourcesViewer.php`, `DataSourcesForm.php`
- `frontend/src/components/portal/PortalContent.svelte`, `api/portal.js`
- `docs/modules.md` kap. 5 → `recordActions`, `docs/auth.md` → Pozvánka
  (služba pozvánek, `POST /_users/{id}/invite`)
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

## Upřesnění (navazují na #191 D19–D27)

- **U1 — Pravidla podle systému v jedné třídě.** Např.
  `Shipard\Module\Hosting\Core\Systems\HostingSystems` nad cfgItem
  `hosting.core.systems`: `isOwn(system)`, `mailTarget(system)`, `label()`,
  `liveDocStates(system)` (`shpd` = 10, 40, 80; jiný systém = jen 40).
  Nikde jinde se nepíše `=== 'oldShipard'` ani `!== 'shpd'` — jen
  `isOwn()`. Neznámý systém v datech = chyba validace.
- **U2 — Řádek jiného systému.** `HostingDataSourceDocument::validate()`
  pro jiný systém: `source_id` povinné ve tvaru §5.3c, `ds_id`, `server`,
  `owner`, `install_module`, `oidc_*` prázdné, `lifecycle` jen `active`,
  `url_app` povinné (`https://`). Pro `shpd`: `ds_id` povinné, `source_id`
  a `mail_aliases` prázdné. Změna `system` existujícího řádku = chyba.
  `beforeSave()`: změna `mail_token` vynuluje `mail_key_deployed_at`.
- **U3 — Kde řádek jiného systému nesmí projít.** Projdi každé čtení
  `hosting_core_data_sources` a omez ho na `system = 'shpd'` všude, kde jde
  o klienta OIDC (`authorize`, `token`), provisioning (queue, confirm),
  rekonciliaci, statistiky, AI gateway, `hosting-oidc-client`,
  `hosting-ai-token` a limit vlastněných DS na portálu. Seznam míst
  zapiš do commitu. Test: řádek jiného systému se stejným (náhodně
  zvoleným) řetězcem v `source_id`, jaký má `ds_id` hledaný klient,
  nesmí být nalezen.
- **U4 — Adresní klíče.** Jedna třída (např. `MailKeys`) vrací klíče
  řádku podle §5.3c (malá písmena) a umí jedním dotazem najít kolize
  sady klíčů proti evidenci mimo koš (stav 90). Volá ji
  `validate()` (`web_id`, `mail_aliases`, `source_id`; jen u nového
  řádku nebo při změně, jako dnes `web_id`), import, portálový
  check-web-id i `generateUniqueDsId()`. Kolize = chyba na poli
  (`DUPLICATE`), v importu nález s cestou. Pravidla `web_id` doplnit:
  jen číslice = `format`, `hq` a `old` v `RESERVED_WEB_IDS`, předpony
  `new-` a `old-` = `reserved` (jen při změně hodnoty, historické řádky
  projdou jako dnes).
- **U5 — Import.** `HostingDsImportCommand`, logika mimo příkaz
  (`Import\DataSourcesImport` — čtení a validace do hodnotového objektu
  s nálezy, pak zápis v jedné transakci přes dokument tabulky, aby
  platila validace a šifrování). `--dry-run` nic nezapíše a vypíše
  totéž. Výstup: založeno, aktualizováno, beze změny, v koši
  přeskočeno, chybí v souboru (počet a `sourceId`), varování
  `webIdToAlias`. Exit 0 / 1 (nález). Formát §5.3c, nic navíc.
- **U6 — Klíče.** `HostingMailKeysCommand` s akcemi z §5.3c, logika
  ve službě (`MailKeys\LegacyMailKeys` nebo podobně) — příkaz jen čte
  argumenty a vypisuje. `generate` zapisuje přes dokument (šifrování,
  vynulování `mail_key_deployed_at`). `export` zapíše soubor atomicky
  s právy `0600` a vlastníkem podle `FileOwnership` jen pokud cíl leží
  v adresáři zdroje dat; mimo něj jen `0600`. `confirm` bere jeden
  nebo víc souborů, porovná `keyHash` s hashem dešifrovaného
  `mail_token` (`hash_equals`) a nastaví `mail_key_deployed_at = now`
  jen u shody; nesouhlas a neznámé `sourceId` vypíše po `sourceId`.
  `status` je kontrola D25: exit 1, když existuje řádek jiného systému
  s `mailTarget: legacy` v Konceptu, bez klíče nebo s nenasazeným
  klíčem. Řádky v archivu a koši se do kontroly nepočítají.
- **U7 — Lookup a report.** `lookup()` skládá záznamy přes U4: řádky
  `shpd` jako dnes (bez `target`, ETag dnešních lookupů se nezmění),
  řádky s `mailTarget: legacy` podle §5.3c s `target: "legacy"`.
  `RouterReportStore::resolveKeys()` překládá přes tytéž klíče
  (`source_id` a aliasy navíc), dál jedním dotazem.
- **U8 — Portál.** my-datasources vrací řádky jiného systému jen ve
  stavu V pořádku, s polem `system` a popiskem systému. Karta má štítek
  systému a odkaz `target="_blank" rel="noopener"` na `url_app`, bez
  statistik a bez přihlášení přes hosting. Texty z `i18n/{cs,en}.js`,
  popisek systému ze serveru.
- **U9 — Pozvat správce.** `recordActions` na `hosting_core_data_sources`
  (`admin: true`), dostupná na řádku jiného systému ve stavu V pořádku
  s vyplněným `admin_email`. Najde uživatele hostingu podle e-mailu
  (bez ohledu na velikost písmen); když není, založí ho tak, jak ho
  zakládá Nastavení → Uživatelé, a pošle pozvánku stejnou službou jako
  `POST /_users/{id}/invite`. Existující účet pozvánku nedostane. Pak
  přidá vazbu `admin` na všechny řádky jiného systému ve stavu V pořádku
  se stejným `admin_email` (idempotentně). Výsledek: kolik vazeb přibylo
  a jestli odešla pozvánka. Odchozí pošta jde přes `mail.safety` jako
  každá jiná.
- **U10 — Admin UI.** Viewer: sloupec / štítek systému, u řádku jiného
  systému `source_id` místo `ds_id`, štítek stavu klíče (žádný /
  nenasazený / nasazený). Detail: Přehled s poli §5.3c a stavem klíče
  s časem nasazení, bez hodnoty klíče. Formulář: u řádku jiného systému
  jen jeho pole (§5.3c) a `mail_token` přes opt-in citlivé pole jako
  dnes; skupiny OIDC a provisioningu skryté. Nový řádek jiného systému
  z formuláře založit jde (systém volí select, `shpd` ne), hlavní cesta
  je ale import.

## Změny po souborech

### Tabulka a konfigurace

- `hosting_core_data_sources.jsonc`: `system` (`enumString` 30,
  cfgItem `hosting.core.systems`, NOT NULL, default `shpd`, skupina
  `identity`), `source_id` (varchar 40, nullable), `mail_aliases`
  (varchar 250, nullable), `source_server` (varchar 100, nullable,
  `placement`), `admin_email` (varchar 200), `admin_name` (varchar 200),
  `mail_key_deployed_at` (datetime, nullable, skupina `mail`); `ds_id`
  nullable (bezpečný MODIFY); unikátní index (`system`, `source_id`),
  index `system`. Aktualizovat `.md` tabulky.
- `modules/hosting/core/config/systems.jsonc` → cfgItem
  `hosting.core.systems` podle §5.3c; registrace v `module.jsonc`.
- Katalogy textů modulu (štítky, akce, výpisy viewerů).

### Kód

- `modules/hosting/core/src/Systems/` (U1), `MailKeys` (U4),
  `Import/` (U5), služba klíčů (U6), `Command/HostingDsImportCommand`,
  `Command/HostingMailKeysCommand` (+ `commands` v `module.jsonc`),
  akce Pozvat správce (U9).
- `HostingDataSourceDocument` (U2, U4), `HostingMailController::lookup`
  (U7), `RouterReportStore` (U7), místa z U3, `HostingPortalController`
  (U8), `DataSourcesViewer` / `DataSourcesForm` (U10).
- Frontend: `PortalContent.svelte` a podle potřeby karta (U8).

### Dokumentace

- `docs/hosting.md` §5.3c: z „návrh“ na „hotovo“, odchylky zapsat;
  §4 tabulka; stav v úvodu.
- `docs/cli.md`: `hosting-ds-import`, `hosting-mail-keys`.
- `docs/operations/mail-router.md`: postup přidání staré domény (D25):
  `status` → přidat doménu na router → `postfix apply` → MX → sledovat
  `unknown_data_source`.
- Nápověda se nemění (hosting nemá uživatelskou stránku v `help/`) —
  ověř to.

## Testy

- `HostingSystems`, `MailKeys` (kolize v souboru i proti evidenci, koš
  se nepočítá, čistě číselný `web_id`, předpony), import (všechny
  nálezy s cestou, `webIdToAlias`, nic se nezapíše při jedné chybě,
  opakovaný import beze změny = vše „beze změny“), klíče (generate jen
  ve stavu V pořádku, confirm jen při shodě hashe, nový klíč vynuluje
  potvrzení, `status` exit), lookup (řádek `shpd` beze změny včetně
  ETagu, legacy jen s potvrzeným klíčem a ve stavu 40, všechny klíče
  řádku), report (`source_id` a alias se přeloží), U3 (OIDC, queue,
  reconcile řádek jiného systému nevidí), portál (Koncept ne, V pořádku
  ano s `system`), akce Pozvat správce (nový účet s pozvánkou,
  existující bez, vazby na všechny řádky se stejným e-mailem, druhé
  spuštění nic nepřidá).
- Vzory: `HostingMailControllerTest`, `InMemoryHostingMailDb`,
  `HostingPortalControllerTest`, `HostingOidcControllerTest`.

## Ověření (vývojový server)

1. `ds-upgrade` hostingu `gn5c-m…`.
2. Smyšlený importní soubor (5–6 řádků: s `webId`, bez `webId`, s aliasem,
   se dvouznakovým `webId`, s kolizí) — `--dry-run` hlásí nálezy, po
   opravě import založí Koncepty. Druhý import = beze změny.
3. Jeden řádek pro testovací zdroj dat starého Shipardu `cy90-…`
   (`sourceId` = jeho ID, `url` = jeho adresa). Do V pořádku,
   `hosting-mail-keys generate`, `export`.
4. Druhá strana: na stroji starého Shipardu příkaz z
   `shipard-old` tasku 02 zapíše hash jen `cy90-…` a vytvoří potvrzení
   (pokud task 02 ještě není hotový, vyrob potvrzení ručně podle
   §5.3c a zapiš hash do `config/mailRouter.json` `cy90-…` ručně).
   `confirm` → řádek nasazený, `status` vypíše jen zbylé Koncepty.
5. Lookup hostingu obsahuje záznamy `cy90-…` s `target: "legacy"`, záznamy
   `shpd` se nezměnily. Testovací router (lookup-sync proti `gn5c-m…`,
   `CLAUDE.local.md` routeru) doručí zkušební zprávu do `cy90-…`:
   `trace` → `legacy`, 201.
6. Portál: uživatel s vazbou vidí kartu se štítkem Starý Shipard,
   Koncept nevidí. Akce Pozvat správce na smyšleném řádku s adresou
   `example.com` — pošta jde přes pojistku `mail.safety`.

## Hotovo když

- Testy U1–U10 zelené, celá sada projde, `php -l`, frontend build
  a `npm test`.
- Ověření 1–6 prošlo, odchylky zapsané v §5.3c.
- `**Stav:**` aktualizovaný a `python3 scripts/tasks-index.py` ve
  stejném commitu.
