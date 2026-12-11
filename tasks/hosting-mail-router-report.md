# Hosting — report mail-routeru: stav, denní počty, upozornění (#208 etapa 3)

**Stav:** hotovo — 2026-12-11, #208 D9–D14, kontrakt `docs/hosting.md` §5.3a (klient v repu `mail-router` ještě ne)

> **Výsledek (2026-12-11).** Endpoint, tabulky, pět upozornění a taby
> Stav / Příjem / Pošta jsou hotové; E2E na `gn5c-m` prošlo (200,
> idempotentní opakování, 422 a 413 bez zápisu, nálezy
> `router_dead_letter` a `router_service_down`, taby v cs i en).
> Odchylky od kontraktu, zapsané do §5.3a: závažnost „danger“ je `error`
> (systém upozornění jiné nezná); checky nemají `navSection` (viewer
> routerů je v Nastavení); limit 256 KB bere větší z `Content-Length`
> a délky těla; `last_seen` zapíše už ověření klíče, i u reportu, který
> pak neprojde validací. Cestou opravená starší chyba: detail záznamu ve
> zdroji dat bez `core.attachments` (hosting) padal na chybějící tabulku
> příloh, takže by se taby ani akce upozornění neotevřely.

> Zadání pro jednu session Claude Code. Design: issue #208 (D9–D14),
> kontrakt `docs/hosting.md` §5.3a — **ten je zdroj pravdy**. Když se
> zadání a kontrakt rozcházejí, zastav se a řekni to. Klient je v jiném
> repu (`mail_router:tasks/hosting-report.md`) a jde až po tomhle tasku.

## Kontext

Mail-router je dnes černá skříňka. Hosting o něm ví jen `last_seen`
z lookupu. Když spadne worker, pošta se hromadí ve frontě a nikdo
v hostingu to nevidí. E-mailové upozornění routeru jde přes týž stroj
(D14 — zůstává jako záloha).

Etapa 3: router každých 5 minut pošle `POST /_hosting/mail/report` se
stavem a denními počty za 7 dní. Hosting z toho:

- drží snímek stavu u řádku routeru,
- vede denní počty po DS (90 dní),
- hlídá provoz pěti upozorněními, první `alertChecks` modulu
  `hosting.core`,
- ukazuje stav a počty adminovi v detailu routeru a v detailu DS.

Žádné osobní údaje: adresy, Message-ID ani předměty do hostingu nejdou
(D4, D11).

## Cíl

1. Tabulky `hosting_core_mail_router_days` a
   `hosting_core_mail_router_refusals` a sloupce `last_report_at` +
   `last_report` u `hosting_core_mail_routers`.
2. Endpoint `POST /_hosting/mail/report` podle §5.3a (validace, zápis
   v jedné transakci, úklid po 90 dnech).
3. Pět upozornění `hosting.core.router_*` (§5.3a, tabulka D12).
4. Detail routeru (stav a příjem za 7 dní) a detail DS (pošta za
   7 dní).
5. Dokumentace.

## Před implementací přečti

- `docs/hosting.md` §5.3, **§5.3a**, §3.1, §4, §7
- `src/Api/Controller/HostingMailController.php` — lookup, autentizace
  routeru přes `HostingApiKeyAuthenticator`
- `src/Api/Controller/HostingServerController.php::stats()` — vzor
  validace těla, chyb a zápisu po položkách
- `src/Api/Router.php` (větev `/_hosting/mail/lookup`),
  `src/Api/Middleware/AuthMiddleware.php` (`EXEMPT`), `docs/auth.md`
  (tabulka výjimek), `AuthMiddlewareTest::testExemptRoutesAreAnExplicitList`
- `docs/alerts.md` §3–§5 (JSONC `alertChecks`, `AlertCheck`,
  `finding_key`) a vzor `modules/core/ai/src/Alerts/`
- `modules/hosting/core/src/MailRoutersViewer.php`,
  `DataSourcesViewer.php`, katalog `hosting.core.viewerDetailLabels`
- `docs/table-definitions.md` § 6 (typ `json` — ruční serializace
  v Document / store, pozor na Dibi)
- `tests/Unit/Api/Controller/HostingMailControllerTest.php`,
  `tests/Fixtures/Module/Hosting/InMemoryHostingMailDb.php`

## Upřesnění (navazují na U1–U15 v #208)

- **U16 — jedno místo pro tvar reportu.** Čtení a validaci těla dělá
  jen `Shipard\Module\Hosting\Core\MailRouter\RouterReport::fromArray()`.
  Vrací hodnotový objekt, nebo seznam nálezů s cestami
  (`dataSources.3.day`). Zápis dělá jen `RouterReportStore::save()`
  v jedné transakci. Controller je tenký: auth → velikost →
  `RouterReport` → `RouterReportStore` → odpověď.
- **U17 — snímek čte jen jedna třída.** `RouterSnapshot` (hodnotový
  objekt nad `last_report` a `last_report_at`) dává alert checkům
  i viewerům typované hodnoty: služby, fronta, lookup, verze, stáří.
  Nikdo jiný JSON `last_report` neparsuje. Neplatný nebo chybějící
  snímek = „bez reportu“, ne výjimka.
- **U18 — překlad klíče DS.** `key` z reportu se páruje na
  `hosting_core_data_sources` přes `ds_id` **nebo** `web_id`, bez ohledu
  na `docState` a `lifecycle` (historie smazaného DS se počítá dál).
  Překlad je jedním dotazem na report, ne dotazem na řádek. Dva klíče
  téhož DS v jednom dni se sečtou. Neznámý klíč se přeskočí a připočte
  do `unknownKeys`. Do logu jde jen počet, ne klíče.
- **U19 — okno a čas.** `last_report_at` je čas hostingu. Okno
  `window.from..to` (nejvýš 14 dní, `from` ≤ `to`, každý `day` v okně)
  určuje, které dny routeru se smažou a vloží znovu. Dny mimo okno se
  nemění. Úklid starších než 90 dní (podle `day`, vůči dnešku hostingu)
  běží v téže transakci, jen pro tento router.
- **U20 — odmítnutí.** `verdict` ∈ `reject`, `defer`. `reason` je
  řetězec `[a-z_]{1,40}`, neznámý důvod se uloží, jak přišel. Počty jsou
  celá čísla ≥ 0. Řádek s nulou se neukládá.
- **U21 — upozornění.** Pět checků se společnou bází nad živými routery
  (`docState` podle `HostingApiKeyAuthenticator::ACTIVE_DOC_STATES`).
  `finding_key` je `router:<id>`, u `router_service_down`
  `router:<id>:<služba>`. Akce nálezu je `open_detail` na detail routeru.
  Prahy jsou konstanty v checku (15 min, 30 min, 1 h), ne nastavení.
  `router_silent` bez reportu počítá od `created`. `hosting.core`
  na `core.alerts` nezávisí: checky běží tam, kde je `core.alerts`
  aktivní (`install.hosting` ho má). Interval `5m`. Texty z katalogu
  modulu, ne literály v PHP.
- **U22 — co vidí admin.** Detail routeru: nový tab **Stav** (verze
  a commit, čas reportu se stářím, služby, fronta, lookup) a tab
  **Příjem** (tabulka den × DS za 7 dní: přijato / doručeno / dead
  letter, název DS z evidence, plus odmítnutí po dnech a důvodech).
  Router bez reportu má v Stavu hlášku „Router zatím neposlal report“.
  Detail DS: tab **Pošta** se 7 dny ze všech routerů (součet), DS bez
  dat = prázdný stav. Jen sdílené typy obsahu (`properties`, `table`,
  `notice`, `empty`). Řádek seznamu routerů dostane štítek stáří
  reportu (zelený do 15 min, jinak varování).

## Změny po souborech

### Tabulky (`modules/hosting/core/tables/`)

- `hosting_core_mail_routers.jsonc`: `last_report_at` (datetime,
  nullable) a `last_report` (`json`, nullable, `system`), obojí ve
  skupině `status`. Aktualizovat `.md` tabulky.
- `hosting_core_mail_router_days.jsonc` (nová, `adminOnly`, bez
  docStates): `router` (int, `reference` na routery), `data_source`
  (int, `reference` na DS), `day` (date), `accepted`, `delivered`,
  `dead_letter` (int, default 0). Unikátní index
  (`router`, `data_source`, `day`), index (`data_source`, `day`).
  `hideFromNavigation`. Plus `.md`.
- `hosting_core_mail_router_refusals.jsonc` (nová, stejný režim):
  `router`, `day`, `verdict` (`enumString` 8), `reason` (varchar 40),
  `count`. Unikátní (`router`, `day`, `verdict`, `reason`). Plus `.md`.
- `tableId` přes `shpd-server next-table-id`. Registrace v
  `module.jsonc`.

### `modules/hosting/core/src/MailRouter/` (nové)

`RouterReport` (U16), `RouterReportStore` (U16, U18, U19),
`RouterSnapshot` (U17). Bez závislosti na HTTP.

### Endpoint

- `HostingMailController::report()`: limit těla 256 KB → 413
  `PAYLOAD_TOO_LARGE`, auth stejně jako `lookup()`, chyby podle §5.3a
  (422 `REPORT_FORMAT_UNSUPPORTED` / `VALIDATION_ERROR` s `details`).
  Při chybě se nezapíše nic.
- `Router.php`: `POST /_hosting/mail/report` → `hostingMail.report`.
  Jiná metoda → 405 podle okolních vzorů.
- `AuthMiddleware::EXEMPT`: `'hostingMail' => ['lookup', 'report']`,
  úprava `AuthMiddlewareTest` a tabulky v `docs/auth.md`.

### Upozornění

`modules/hosting/core/src/Alerts/` — báze + pět checků (U21),
deklarace `alertChecks` v `module.jsonc` (id, názvy cs/en, popis,
`severity`, `interval: "5m"`, `tags: ["hosting", "mail"]`,
`navSection` podle sekce, kde je viewer routerů). Texty nálezů
v katalogu modulu.

### Viewery

`MailRoutersViewer` (taby Stav a Příjem, štítek v řádku — U22),
`DataSourcesViewer` (tab Pošta). Texty v
`hosting.core.viewerDetailLabels`, datum přes `formatDate()` /
`formatDateTime()`.

### Dokumentace

- `docs/hosting.md`: §5.3a „navrženo“ → „hotovo“ s odkazem na task,
  řádek do stavového bloku v hlavičce, upřesnění, kde se implementace
  od kontraktu liší (jen po domluvě).
- `docs/operations/mail-router.md`: kde admin hostingu vidí stav
  routeru a co dělat u každého z pěti upozornění (krátký runbook,
  příkazy `shpd-mail` na routeru).
- `docs/alerts.md`: pokud má přehled checků, doplnit hosting.
- `tasks/README.md`: řádek indexu.

## Testy

- `RouterReportTest`: platný report; každé pravidlo §5.3a jako vlastní
  případ s cestou nálezu (formát, okno přes 14 dní, `from` > `to`, den
  mimo okno, záporný počet, špatný verdikt, dlouhý důvod, chybějící
  sekce); neznámá jména služeb projdou.
- `RouterReportStoreTest` (nad in-memory DB z fixtures, rozšířit):
  zápis; druhý stejný report = stejný stav (idempotence); den, který
  z reportu zmizel, má nuly; dny mimo okno zůstanou; `ds_id` a `web_id`
  téhož DS se sečtou; neznámý klíč = `unknownKeys`; úklid 90 dní jen
  vlastního routeru.
- `HostingMailControllerTest`: auth matice jako u lookupu, 413, 422,
  chyba nic nezapíše, odpověď `accepted` / `unknownKeys`.
- `RouterSnapshotTest`: prázdný, poškozený a platný snímek.
- Checky: každý práh těsně pod a nad hranicí, router bez reportu (jen
  `router_silent`), archivovaný router se nehlídá, služba na nálezu.
- PHPUnit s úzkým filtrem:
  `--filter 'RouterReport|RouterSnapshot|HostingMail|MailRouter|AuthMiddleware'`.

## E2E na dev (součást tasku)

Hosting DS `gn5c-m` (třída `free`, `install.hosting`). Mutace v něm
smíš dělat.

1. `ds-upgrade`, ověř tabulky a sloupce.
2. Založ testovací router (nebo použij existující) a klíč přes
   `hosting-router-key`. Klíč drž jen v proměnné shellu, nepiš ho do
   souborů ani do výstupu.
3. `curl -X POST` s ukázkovým reportem z §5.3a: 200, řádky v tabulkách.
   Stejný report podruhé: beze změny. Report s `deadLetter: 1` a
   zastavenou službou, potom `shpd-ds alerts-run --all`: nálezy
   `router_dead_letter` a `router_service_down`.
4. Neplatný report: 422, v tabulkách beze změny.
5. Detail routeru a DS v aplikaci (Playwright snímek pro sebe, ne pro
   uživatele).

## Commit strategie

1. `feat(hosting): tabulky a endpoint reportu mail-routeru #208`
2. `feat(hosting): upozornění na stav mail-routeru #208`
3. `feat(hosting): stav a příjem mail-routeru v detailu #208`
4. `docs(hosting): report mail-routeru hotový #208` (s hlavičkou
   `**Stav:**` a `tasks-index.py`)

Push dělá člověk.

## Hotovo když

- [x] `POST /_hosting/mail/report` odpovídá §5.3a včetně chyb,
      opakovaný report je idempotentní, úklid 90 dní funguje
- [x] Tvar reportu zná jen `RouterReport`, snímek čte jen
      `RouterSnapshot`
- [x] Pět upozornění hlásí nálezy na hranicích prahů, archivovaný
      router se nehlídá
- [x] Admin vidí stav a příjem v detailu routeru a poštu v detailu DS
- [x] Do hostingu nejde a v hostingu se neukládá nic víc než čísla,
      verze a stavy (žádné adresy, Message-ID, klíče cizích DS)
- [x] Testy s úzkým filtrem projdou, E2E na `gn5c-m` proběhlo
- [x] Dokumentace a `**Stav:**` aktualizované
