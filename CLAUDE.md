# Shipard — CLAUDE.md

## Projekt

Modulární multi-tenant SaaS účetní systém — backend a CLI utility, webové API a Svelte 5 frontend.

- **Namespace:** `Shipard\` → `src/`, testy `Shipard\Tests\` → `tests/`
- **PHP 8.5+**, strict_types povinně, PSR-4 autoloading
- **Závislosti:** `dibi/dibi` (DB vrstva), `symfony/console` (CLI), `phpunit/phpunit` (dev)

## Dokumentace

Podrobné specifikace jsou v adresáři `docs/`. Přečti příslušný dokument PŘED implementací.

Kam patří **nový** dokument:

- `help/` — uživatel a vestavěný asistent; „jak to udělám“
- `docs/` — Claude a vývojář; „jak je to udělané“ — specifikace
- `docs/dev/` — vývojář, hlavně začínající; návod krok za krokem
- `docs/operations/` — správce systému; provozní postup
- `modules/<skupina>/<modul>/docs/` — specifikace doplňku (a specifikace,
  která se týká jen jednoho modulu); do `docs/` jen obecná pravidla

Návod krok za krokem pro člověka patří do `docs/dev/`, provozní postup pro
správce do `docs/operations/`; specifikace zůstávají v kořeni `docs/`.

| Dokument | Obsah |
|----------|-------|
| `docs/roadmap.md` | **Roadmapa** — milníky, pravidlo prioritizace. Než začneš nový task: ověř, do kterého milníku patří |
| `tasks/README.md` | **Konvence pro tasky** — hlavička `**Stav:**`, struktura zadání, anonymizace citlivých údajů, pojmenování souborů |
| `docs/ai-workflow.md` | **Práce s Claudem** — role chat / Claude Code / člověk, postup issue → D-rozhodnutí → PRD → implementace → ověření, pravidla pro testovací server, návyky (`gh`, PHPUnit filtry, grep, ověření patchů), mapa zdrojů, osobní `CLAUDE.local.md` (šablona `CLAUDE.local.example.md`, režimy zdrojů dat na dev serveru), text instrukcí Projektu v claude.ai. Týmové přístupy jsou v soukromém repu `shipard/dev-env` |
| `docs/help-authoring.md` | **Uživatelská dokumentace** v `help/` — žánrová hranice proti `docs/`, front matter stránky, šablona, generovaný rozcestník. Přečti před psaním čehokoli do `help/` |
| `docs/services.md` | **Standard samostatných komponent** — pravidla pro repozitáře mimo `shpd` (`mail-router`, generátor videa, vendorovaná infra, klientská aplikace `shipard-app` — kap. 11a, #177 D30; `ai-analyzer` zrušen #85 D24). Přečti před prací v kterémkoli z nich a před zavedením nové komponenty |
| `docs/architecture.md` | Mapa tříd, vrstvy, závislosti, tok dat — přečti pokud potřebuješ pochopit jak komponenty spolupracují |
| `docs/modules.md` | Modulový systém — druhy modulů (jádro / doplněk / privátní), struktura modulů, závislosti, JSONC formát, vícejazyčnost (i18n), kompilace konfigurace, sekce `server.json` z modulů (`serverConfig`, kap. 5), kontroly před vypnutím modulu (`disableChecks`, kap. 5), handlery přechodu do ostrého provozu (`goLiveHandlers`, kap. 5, #56 D13), položky stavového řádku z modulů (`statusItems`, kap. 5, #128), stránky modulů skládané serverem (`pages`, kap. 5, #194), kroky plánu převodu a formáty záznamů z modulů (`importPlanSteps`, `importRecordFormats`, kap. 5, #185 D125, D126), doplňky, `ds-module` a stránka Doplňky se zámkem upgradu a evidencí změn (§9), CLI příkaz `ds-upgrade`; přehled modulů po druzích je v generovaném `modules/README.md` |
| `docs/table-definitions.md` | Formát definice databázových tabulek — datové typy, sloupce, indexy, extensions, validace, bezpečné změny; **přirozený klíč záznamu** `exchangeKey` + `exchangeLookupColumns` (§ 4, #166 D8); **původ záznamu** `source_kind` + `source_ref` (§ 9, #185 D70 — kontrakt `Core\Database\RecordLineage`, hlídá `RecordLineageContractTest`) |
| `docs/document-system.md` | Dokumentový systém — Document třídy, hooky, validace, TableGateway, child tabulky, DocumentRegistry, **zámek záznamu** (`documentLockProviders`, §16), kdo plní `created_by` a **autor dokladu** (`DocAuthorResolver`, §13) |
| `docs/alerts.md` | Systém upozornění — JSONC `alertChecks`, PHP `AlertCheck`, `AlertReconciler`, snooze/dismiss, CLI `alerts-run`; `AlertCheck` dostává volitelný 4. parametr `?DataSourceConfig` (země zdroje dat pro `world.<země>.*`, #121 task B) |
| `docs/frontend.md` | Frontend architektura — Svelte 5, komponenty, ikony (Font Awesome), API komunikace |
| `docs/edit-forms.md` | Editační formuláře — FormDefinition, taby, sekce, sloupce, `TableForm`, JSONC formy, recalculate, doc states, **Sub-tabulky** (sekce 15: endpoint `/subtable`, `renderSubtable()`, read-only, ConfirmDialog), **HeaderInfo + živý pruh `live_summary`** (sekce 21), **Lookup pole** (sekce 22), **výběr více záznamů `multilookup`** (§4.7b), **virtuální pole formuláře** `TableForm::virtualFields()` (kap. 28), **náhled přílohy vedle polí** (kap. 29: `attachment_preview`, endpoint `/attachment-preview`, #202) |
| `docs/edit-forms-cookbook.md` | Editační formuláře — cookbook s izolovanými vzory pro psaní forem (JSONC i PHP `TableBuilder`); rychlý úvod, sekce/sloupce/inline/separator recepty, časté chyby. Pro hluboký referenční materiál viz `edit-forms.md`. |
| `docs/operations/secrets.md` | Per-DS šifrování `encrypted_text` sloupců — `DsSecretCipher`, klíčový soubor, rotace, health check, threat model; **tajemství konfigurace zdroje dat** v `secrets/` (§5, #126 B1): `db.password`, `mail-relay.password`, `oidc-<id>.client-secret` — `DataSourceSecrets` + sloty, migrace krokem 0 `ds-upgrade` (`DataSourceSecretsMigrator`, odebírá z `main.json` podle `id` a hodnoty), `shpd-ds ds-secret`, sekce `doctor`; hodnota, která zůstala v `main.json`, se ignoruje a `doctor` ji hlásí chybou (B2) |
| `docs/migration-guide.md` | Backup a přenos DS na jiný server — tarball, DB dump, perms, ověření |
| `docs/dashboard.md` | Dashboard — home feed akčních karet (fáze 2), kartový kontrakt, zdroje, akce + undo, API kontrakt |
| `docs/app-settings.md` | Settings pages + branding — `SettingsStore`, `settingsPages` v module.jsonc, klíče `app.*`, branding sloty, `/_app` endpointy, jak přidat další stránku, typy polí (`text`, `select`, `color`, `checkbox`, …) a mezinadpis bez hodnoty `section` |
| `docs/accounting.md` | Účtování dokladů — rowOperations (vlajky vč. `rowAsset` / `system`), účtovací předpis (vč. **přepisů podle varianty osnovy** `chartOverrides` — efektivní předpis z `AccountingRules::resolve()`, NNO 549 / 649, strážce masek proti seedům, #122), `AccountingEngine`, deník, **standardní dimenze jádra** (#110 D20: středisko `cost_center` a majetek `asset` jako sloupce přímo v `docs_core_heads` / `docs_core_rows` / `economy_accounting_journal`, deklarace `journalDimensions` v `economy.accounting` vč. `headColumn`, `rowFlag` a polí na formulářích `forms` (klíč pro výměnný formát říká `exchangeKey` cílové tabulky, #166 D8); viditelnost polí řídí nastavení *Dimenze na dokladech* `economy.accounting.dimension.<id>`, §6), **pravidla účtování** (§5a, #197 etapa 2a — tabulka `economy_accounting_rules` syntetika × podmínky → analytika, podmínky deklaruje modul polem `accountingRuleConditions` → cfgItem `economy.accounting.ruleConditions`, výběr nejkonkrétnějšího pravidla `AccountingRuleMatcher` jen u kroků `src: rows` / `head` s kategorií, neplatný cíl = `rule_account_invalid` bez návratu k masce, deník nese `account_rule`, věta pravidla jen přes `Core\Accounting\RuleDescription`, validace jen při změně dat a obnově z archivu / koše — jiný přechod stavu nevaliduje (U19), Nastavení → Účetnictví → Pravidla účtování; #197 etapa 2b — záložka Účtování na kartě položky, druhu položky a druhu dokladu `AccountingDetailExtension` s tlačítkem Přidat pravidlo, upozornění `rules_default_missing` / `rules_invalid` / `economy.accbal.rules_outside_balance`, kontroly odkazů pravidla jednou v `RuleReferenceCheck`, hromadné přeúčtování `Reaccount\` — jeden běh na zdroj dat pojmenovaným zámkem, příkaz `accounting-reaccount` a akce záznamu Přeúčtovat doklady na pravidle na pozadí s výsledkem ve sloupcích `reaccount_*`), lifecycle (stav 40), zápis přes `NestedTransaction` (§7.3), endpoint reaccount, tab Zaúčtování + `JournalViewer` (Fáze 1–3 hotové), DPH analytiky per vatCode + reverse charge + konvence OSS |
| `docs/ai.md` | **AI subsystém** — MCP nástroje, chat, analýza pošty; **AI připojení** (`core_ai_backends` = platforma + adresa + šifrovaný klíč, bez modelu), **katalog modelů** `core.ai.models` + mapa úrovní `core.ai.tiers` (`RequestShaper`), **AI funkce** (`aiFunctions` v `module.jsonc` → cfgItem `core.ai.functions`, tabulka `core_ai_function_settings` s přepsáním připojení / modelu / ladění, profil pošty přepisuje `mail.extraction`), **jeden resolver** `AiFunctionResolver` → `ResolvedAiCall::chatParams()` (pořadí přepsání → řádek funkce → deklarace / mapa úrovní; chyby `AiFunctionException`), vlastní ID modelu s `model_like`, upozornění `core.ai.model_retiring`; #85 fáze 1b (`tasks/ai-functions.md`); **fáze 1c** (`tasks/ai-settings-section.md`, D49–D52): sekce **AI** v Nastavení (Připojení / Funkce / Modely — `ModelCatalogViewer` je viewer bez tabulky), `AiFunctionResolver::plan()` / `preview()` (`AiCallPlan` bez klíče, `AiCallPreview`, `RequestChange`), **jeden zdroj textů** `core.ai.texts` (`AiTexts`) pro detail funkce, `ai-test` i chat, CLI `ai-test` (§5.6–5.7); **fáze 3a** (`tasks/ai-bedrock-eu.md`, D57–D61): platforma **Amazon Bedrock (EU)** — `core.ai.platforms` čte jen `AiPlatforms` / `AiPlatform` (dialekt, výchozí adresa, `modelIds` + `modelIdPrefix` → `eu.anthropic.…`, `priceMultiplier`, nápovědy formuláře), klient odmítá podle dialektu (`LlmChatParams::$dialect`), `platformModels` v mapě úrovní, cena jen přes `ResolvedAiCall::costUsd()`, texty `api.<druh>.<platforma>`, formulář `AIBackendForm` (§5.8) |
| `docs/auth.md` | Autentizace — **přihlášení v API je fail-closed** (bez hlavičky jen výjimky `AuthMiddleware::EXEMPT` / `OPTIONAL`, výčet s důvody, jak se přidává výjimka), auth politika per DS (`auth` v main.json), OIDC relying party (start/callback/exchange, PKCE, handoff), `SessionService`, mapování identit + JIT, **identity uživatelů** (#44 D8–D11: jediný zápis `UserIdentities` — `link` / `unlink`, evidence `core_system_user_identity_events` s cestou `via`, pojistka posledního správce; **pozvánka s volbou způsobu přihlášení** — `POST /_auth/oidc/link-start`, token pozvánky v transakci jako `link_token_id`, `InviteIdentityLinker` spálí token a připojí účet v jedné transakci, `oidc_identity_taken` nechává pozvánku platnou; připojení je **vázané na prohlížeč** (D15) — `link-start` nastaví cookie `shpd_oidc_link`, transakce nese její otisk `browser_binding` a callback bez shody končí `oidc_link_browser_mismatch` před voláním poskytovatele; jediná cookie API, ne přihlašovací; `link-start` bere jen `application/json`; **připojení potvrzuje uživatel** (D17) — callback pozvánky účet jen uloží do transakce (`pending_identity`, `confirm_code`, 10 minut) a připojí ho až `POST /_auth/oidc/callback/confirm` z obrazovky `LinkConfirmScreen` s varováním při jiném e-mailu, chyby připojení jdou na `?invite_error=`; stránka odkazu z e-mailu se na token ptá při otevření `POST /_auth/token-info` (D18) a obrazovky pozvánky mají přednost před relací v prohlížeči — `startScreen()` v `api/authActions.js` (D19); detail uživatele se skupinou Přihlášení a akcí Odpojit účet), break-glass CLI, test s dockerovým Keycloakem, samoobsluha účtů Fáze 0b (pozvánky, forgot/reset/change hesla, sessions; **pozvánka e-mailem i odkazem** — #220: služba `Invitations`, evidence tokenů s kanálem, doručením a způsobem přijetí, akce záznamu Poslat pozvánku / Vytvořit odkaz pozvánky / Zrušit pozvánku a tab Pozvánky v detailu uživatele, pojistka pošty platí i pro pozvánky), uživatel ↔ Osoba a importovaní neaktivní uživatelé (#93) |
| `docs/render.md` | PDF rendering — Gotenberg služba per stroj + `RenderClient` (`src/Core/Render/`), profily untrusted/report, post-processing (embedIsdoc/appendPdfs), degradace `errorKind`; provoz v `docs/operations/render-service.md` |
| `docs/prints.md` | Tisky — PDF nad jedním záznamem (#90): deklarace `prints` v module.jsonc, `PrintRunner` → `PrintBuilder` → `PrintData` (JSON kontrakt, bloky tisku dokladů v `docs.core`) → Twig v sandboxu → `RenderClient`; katalogy překladů, jazyk tisku podle partnera (`PrintPartyProvider` + `DocumentLanguageResolver`, #94), jazyky tisku `cs` / `en` / `sk` / `de` (kompilace konfigurace pro jazyky dokumentů, formáty přes `ext-intl`, tiskové zkratky jednotek, přepínač v náhledu, jak přidat jazyk), QR platba, vodoznak storna (`watermarks` → `meta.watermark`), opravný doklad (#92 D8: titulek `correctiveVatPayer` / `correctiveNonVatPayer` podle příznaku, ne znaménka — `DocPrintContext::corrective()`, `document.correction {originalNumber, reason}`, `_partials/correction.html.twig`), nepovinné strany, tisky faktury / zálohové faktury / pokladního dokladu / prodejky a interní Kontace, REST `/_prints`, CLI `print-run` (`--format=html`, `--data` pro vývoj šablon), generická akce Tisk v detailu vieweru, jak přidat tisk; **odesílání e-mailem** (§9, #90 D34–D45): `sendPurpose` + `recipientPerson` v deklaraci, účely kontaktů (`sendPurposes` v module.jsonc → cfgItem `base.persons.sendPurposes`), `RecipientResolver`, `RecordSendService` (`prepare` / `send`), šablony `email-subject.txt.twig` a `email-body.md.twig` (tělo je Markdown, #192 D10 — HTML a textovou část skládá až `SentMessageTransport`), REST `send-draft` / `send`, CLI `print-send`, akce Odeslat a sekce Odeslaná pošta v detailu; **vzhled a texty na tiscích** (§12, #90 D46–D52): modul `core.prints` — stránka nastavení Tisky (akcentová barva hlavičky, umístění loga → `branding`, jen záhlaví; čtyři přepínače kontaktů vlastní firmy v zápatí → `branding.footerContacts`, #162 D130–D132; vzhled podle typografických rolí tisku je v `docs/design-system.md` §13), tabulka `core_prints_texts` a agenda Texty na tiscích, sloty (`PrintTextSlot`, `textSlots` v deklaraci), výběr ke dni tisku (`PrintTextResolver` přes `PrintTextProvider`), zpracování Twig sandbox `userTexts()` → `MarkdownEscaper` → Markdown → `texts` (`|raw` jen pro `texts.*`), přepis předmětu a těla e-mailu, proměnné (`textVariables`, `GET /_prints/text-variables`); **tisk na účtenkovou tiskárnu** (§13, #177 task 4a, U27–U35): `output: escpos` v deklaraci (bez `paper`, `sendPurpose`, `textSlots`), šablona `page.escpos.twig` se značkami účtenky (`text`, `row`, `line`, `feed`, `qr`, `cut`, `drawer` — neznámá značka = chyba s řádkem), `src/Core/Prints/EscPos/`: `ReceiptMarkupParser` → `ReceiptLayout` (sazba nad normalizovaným textem, šířky z profilu) → `EscPosEncoder` (bajty jen z ovladače `EscPosDriver`, cfgItem `core.prints.printerDrivers`; pořadí písmo → tučně → velikost) → `EscPosRenderer`, kódová stránka `Cp852` vlastní tabulkou (`normalize()` / `encode()`, náhrady znaků mimo stránku), katalog `PrinterProfiles` (cfgItem `core.prints.printerProfiles`, záložní `escpos-58-cp852` s varováním), formáty `escpos` / `markup` jen pro tisk `escpos` (`PrintFormat::fits()`, jinak `PrintFormatNotSupportedException`, REST 409 `PRINT_FORMAT_UNSUPPORTED`), `PrintRunner::run(…, ?PrinterProfile)`, akce Tisk a Odeslat jen z tisků do PDF, účtenka prodejky `docs.cashRegister.receiptPos`, `PrinterTestReceipt` + CLI `print-escpos-test`, **společné vzory** `tests/Fixtures/EscPos/` (bajty + náhled ze sazby; PHP `EscPosFixturesTest`, JS `escposFixtures.test.mjs`, `regenerate.php`) — renderer nesmí opustit podmnožinu příkazů náhledu; **účtenka jako struktura** (§13.9, #222 U45): formát `receipt` jen pro tisk `escpos` — přečtené značky bez sazby a kódové stránky (`PrintOutput::$elements`, `ReceiptElement::toArray()`), tvar odpovědi jen `EscPos\ReceiptStructure::of()` (REST `GET /_prints/…?format=receipt` s právy a chybami jako PDF, `print-run --format=receipt`, vzory `*.receipt.json`); šablona účtenky je jedna pro tiskárnu i prohlížeč; **tiskové úlohy** (kap. 14, #177 task 4b, U36–U43): tabulka `core_prints_jobs` (`systemManaged`, data jako bajty v `mediumblob`, mimo `keepOnReset`), `modules/core/prints/src/Jobs/` — `PrintJobRouter` (zařízení tohoto zdroje dat + role → jediná přítomná tiskárna a profil; `NO_PERIPHERAL_FOR_ROLE` / `PERIPHERAL_NOT_PRESENT` / `ROLE_AMBIGUOUS` / `PROFILE_NO_DRAWER`, nikdy první nalezená) a `PrintJobService` (jediný zápis: druhy `print` / `test` / `drawer`, limit 5 MB, stav = poslední nahlášený výsledek, `attempts`, `prune`), REST `POST /_print-jobs` / `GET /_print-jobs/{jobId}` / `POST …/result` v `PrintJobsController` (úlohu `print` založí, kdo smí číst tabulku tisku, `test` a `drawer` každý přihlášený, číst a uzavřít jen autor nebo administrátor; `DEVICE_UNKNOWN` tu je 409, ne 401; v `ReadOnlyPolicy` povolený jen `get`), chyby tisku přes sdílené `Core\Prints\PrintErrors`, akce detailu `printPos` z tisků `escpos` (server ji posílá vždy, ukazuje ji frontend), viewer Tiskové úlohy `PrintJobsViewer` v Nastavení → Zařízení (bez sloupce `data`), CLI `print-jobs-prune` + cron `daily` |
| `docs/markdown.md` | **Markdown — formátovaný text** (#192 D1b–D16, `tasks/markdown-editor-phase1.md`): formát (CommonMark + přeškrtnutí + tabulky GFM, jen H2 / H3, jeden konec řádku = nový řádek, D4), deklarace u sloupce `format` (`markdown` / `markdownTemplate` — značky Twig jsou pro Markdown atomy, D16), editor WYSIWYG `ui/MarkdownEditor.svelte` nad ProseMirrorem načítaný líně (`utils/markdown/`, prvek `input_type: markdown`, `TabBuilder::markdown()`), podoba ukládaná editorem a escapování začátku řádku i za zalomením, typ obsahu `markdown` (`ui/MarkdownView.svelte`, bez `{@html}`), **jediný renderer na serveru** `Core\Markdown\MarkdownRenderer` s profily `Print` / `Email`, `MarkdownEscaper` (`escape` / `fromPlainText` / `unescape`, strategie Twig `markdown` pro `*.md.twig`), e-mail (`MarkdownEmailHtml` s inline styly, textová část bez zpětných lomítek, `body_format`), povinný převod stávajícího obsahu při přechodu pole na Markdown (`PrintTextsMarkdownConversion`, `text_format`), přesné verze balíčků editoru a jeho chunky, známé meze. Přečti před přidáním dalšího pole s formátovaným textem |
| `docs/native-bridge.md` | **Nativní aplikace — kontrakt mostu a zařízení** (verze 1, #177): most `window.shipardNative` mezi webovou a nativní aplikací (repo `shipard-app`) — metody, události, capabilities, chybové kódy, tisková úloha, periferie a profily tiskáren, podepsaná volání zařízení (`/_devices/*`) a registrace, profily / zařazení / PIN / zamčení; zdroj pravdy pro obě strany, mění se **před** implementací klienta (`docs/services.md` §12); simulace pro vývoj a podmnožina ESC/POS náhledu v §9a. Webová strana hotová (`frontend/src/native/`, `docs/frontend.md` kap. 13.5); na serveru modul **`core.devices`** (#177 task 3, `modules/core/devices/README.md`): tabulky zařízení / periferií / výzev (`adminOnly`, `systemManaged`, identita s collation `utf8mb4_bin`; zařízení a periferie v `keepOnReset`), `DeviceKey` (jediné místo podepisovaného řetězce, jen P-256), `ChallengeService` (60 s, limit 5, atomická spotřeba), `DeviceRequestAuthenticator` (zařízení → stav → spotřeba výzvy → podpis), `DeviceRegistrationService` (jediný vznik a zneplatnění záznamu, mimo gateway), `PeripheralSync` (chybějící periferie = `present 0`, role zůstává), role periferií z cfgItem přes `PeripheralRoles`, endpointy `/_devices/challenge|register|self|self/peripherals` v `DevicesController` (`self` a `peripherals` exempt v `AuthMiddleware`, v `ReadOnlyPolicy` povolené `challenge` a `self`), politika PINu `auth.pin` = `Core\Auth\PinPolicy` (nikdy nehází, neplatná = výchozí + chyba v doctoru, `docs/auth.md`), Nastavení → Zařízení s panelem Toto zařízení a spanem řádku `nativeDevice`, pokladna zařízení jako extension z `economy.codebooks`; **katalog profilů tiskáren** (#177 task 4a): podepsané `GET /_devices/printer-profiles` (účel `printer-profiles`, exempt v `AuthMiddleware`, povolené v `ReadOnlyPolicy`, bucket zařízení v limitu požadavků), profil s polem `columnsSmall`, katalog je cfgItem modulu `core.prints` — `core.devices` na něm nezávisí (`docs/prints.md` §13); náhled ESC/POS čte i `FS .` a `ESC !` (§9a); **tiskové úlohy** (#177 task 4b, §5): `POST /_print-jobs` s polem `kind` (`print` / `test` / `drawer`) a výchozí rolí `receipt`, `GET /_print-jobs/{jobId}` pro Zkusit znovu (`reprint: true`), výsledek `sent` / `failed`; webová strana `frontend/src/native/printJobs.js` (úloha → `print.submit` → výsledek, `stage` `server` / `bridge` / `report`, opakování jen u chyb mostu a tiskárny, viditelnost akce `printPos` přes `canPrintPos`), dialog `PrintJobErrorDialog.svelte`, Zkušební tisk a Otevřít šuplík v panelu Toto zařízení; simulace má druhou tiskárnu `mock-receipt-58`, `PRINTER_ERROR` u tiskárny ve stavu `error` a katalog profilů ze serveru (server a UI v `docs/prints.md` kap. 14); **seznam zdrojů dat z hostingu** (#177 task 9a, D50–D58, U59–U65, `tasks/native-data-sources-list.md`): metoda `hosting.dataSources` s capability `hosting` (§3.10 — celý seznam jako snímek, položka `{dsId, name, url, role, stats}`, jen `https`, nejvýš 1000; aplikace ho bere jen od portálu přidaného hostingu), povolené originy ze seznamu aplikace a jen `https` (§2.1), vyhrazené klávesové zkratky aplikace (§2.7 — `NATIVE_RESERVED_SHORTCUTS` v `contract.js`, ⌘K / Ctrl+K patří paletě a ⌘B / Ctrl+B sidebaru, klávesy v `utils/shellShortcuts.js`); webová strana `frontend/src/native/hostingList.js` (`toBridgeItems` / `publishHostingList` z portálu po každém načtení `my-datasources` / `clearHostingList` z `logout()` — jen s capability, chyby mostu polyká), simulace seznam přijme odkudkoli a uloží do `localStorage`, stránka Most ho ukáže; server se nemění; **přihlášení přes externího poskytovatele** (#177 task 7a, U79–U83, §3.9, `tasks/native-auth-external.md`): metoda `auth.external` s capability `auth.external` otevře start přihlášení v systémovém okně — přes most jde každý poskytovatel kromě Shipard ID; start bere výzvu PKCE `native` (sloupec `native_challenge` transakce), callback se vrací na pevné `shipard://auth?login=oidc&code=…` / `?login_error=…` a exchange kód vymění jen s `verifier` (jinak 401 jako neplatný kód) — tvar výzvy, ověření a adresy jen `Core\Auth\NativeHandoff` (`docs/auth.md`); webová strana `frontend/src/native/externalAuth.js` (`startProviderSignIn`, `parseCallbackUrl`; návratové parametry `parseSignInReturn` z `api/oidc.js`, cíl `signInReturnPath`), simulace metodu nenabízí a stránka Most má jen ruční rozbor `callbackUrl`; PIN a aplikace zatím ne — stav v §10 |
| `docs/ds-mode.md` | **Režim zdroje dat** (#56 D11 a D13, `tasks/ds-operating-mode.md`, `tasks/ds-go-live.md`): zkušební / převod / ostrý — jeden klíč `operatingMode` v `main.json` (`trial` / `conversion`, chybí = ostrý) + `operatingModeChanged`; **jediné čtení `DataSourceConfig::operatingMode()`** (`Core\Config\OperatingMode`; `isTrial()` / `isConversion()` / `provisioningMode()` / `productionResetReason()` se ptají jí, syrový `main.json` vykládá `OperatingMode::fromMainConfig()`), neplatná hodnota = ostrý + chyba v `doctor` a `ds-mode`, starý klíč `conversion: true` platí, dokud `operatingMode` chybí, a krok 0 `ds-upgrade` ho přepíše; **jediný zápis `MainConfigPatcher::withOperatingMode()`** (odebírá `conversion` i `enableReset`); `enableReset` se nečte a na zkušební režim se nepřevádí; zkušební režim poštu ani evidenci tržeb nezadržuje; přechody `OperatingMode::transitionTo()` a `shpd-ds ds-mode` (z ostrého na produkci s potvrzením, z převodu do zkušebního ne, do ostrého jen `ds-mode live`, zpět z ostrého jen `ds-mode trial`), `ds-create --trial`, zdroj dat z hostingu vzniká zkušební; **reset pod zámkem**: `ds-reset` drží `DataSourceUpgradeLock` od kontroly režimu po konec `ds-upgrade`, úlohy převodu režim po získání zámku ověřují znovu; `ds-reset` zapomene sadu (`MainConfigPatcher::withDatasetForgotten()`); viditelnost — `ds-list` sloupec `Mode` a klíč `operatingMode`, `doctor`, položka stavového řádku `core.trial`; **přechod do ostrého provozu** (§ 5, U10–U20): služba `Core\DataSource\GoLive` — `plan()` → `GoLivePlan` (tabulka voleb dat: z převodu data zůstávají, s ukázkovou sadou jen prázdný začátek, jinak volí uživatel — `GoLiveData`, odmítnutí `GoLiveRefusal`; pojistka pošty **po** přechodu přes `MailSafetyConfig::resolve()`; nálezy modulů a stavu zdroje dat) a `execute()` → `GoLiveResult` pod zámkem zdroje dat: plán znovu (jiný než potvrzený — `fingerprint()` — nebo s blokem = konec bez zápisu) → údržba `manual` / `changedBy: ds-mode` → `GoLiveHandlers::finishPrevious()` dvakrát (fronty z převodu se vyřídí pod jeho pojistkou; co zbude, je blok) → s prázdným začátkem reset včetně nastavení firmy → `main.json` jedním zápisem (na produkci třída dat `realCopy` s původem `ds-mode live`) → `ds-upgrade` → cron zapnout a údržbu vypnout; selhání před změnou režimu údržbu vypne a starý režim zůstává, od změny režimu dál údržba zůstává a další `ds-mode live` přechod dokončí (`GoLivePlan::RESUME`); okolí přes `GoLiveEnvironment` (produkčně `GoLiveRuntime`); `ds-conversion off` nic nemění a končí chybou; `dataset-seed` na produkci jen mimo ostrý režim |
| `docs/ds-state.md` | Stavy zdroje dat — lifecycle + maintenance overlay, `config/state.json` (fail-closed), 503 `DS_UNAVAILABLE`, cron gating podle `cronJobs[].states` úlohy (#172 D6), `shpd-ds ds-state`; fáze 2: `ReadOnlyPolicy` (403 `DS_READ_ONLY`, fail-closed per routa), MCP read-tier, SPA `StatusScreen` + štítek ve stavovém řádku, D8 `ds-state-check`; fáze 3 (hosting) dle #56; **přepínač periodických úloh** per DS (#115 fáze 1, §8): boolean `cron` v `state.json` jako třetí nezávislá osa (chybí = zapnuto, jiný typ = fail-closed), dispatcher DS s `cron: false` přeskočí celý vč. úklidu (čítač `cronDisabledDataSources`), `cron --slot --ds=<id>` = jeden tik bez zámku a heartbeatu, `ds-state cron --on\|--off`, `ds-create --no-cron`, `shpd-server ds-cron` (přehled + hromadně), viditelnost: doctor (produkce varování), dev dashboard, štítek „Cron vypnutý“ ve stavovém řádku (`GET /_ui/status-items`, #128; `/_app/info` nese `cronEnabled` dál); **dispatcher respektuje aktivní moduly** (#115 D15): úlohu nese modul, který ji deklaruje v `cronJobs` (`Core\Server\CronJobRegistry`, #172 D6), `Core\Server\DataSourceModules`, pořadí kontrol přepínač → stav → moduly, vyřazená úloha se nepočítá, neurčitelné moduly = pustit vše |
| `docs/time-zone.md` | **Časová zóna zdroje dat** (#179 D1–D9, `tasks/ds-timezone.md`): v databázi je místní čas zóny zdroje dat; klíč `timeZone` (IANA) v `main.json`, jinak výchozí zóna země z dat zemí `world.base` (`CountryTimeZones`), neplatná zóna = zdroj dat se nenačte (API 503, `shpd-ds` odmítne příkazy kromě `ds-timezone`); určení a uplatnění jen v `Core\Time\DataSourceTimeZone` (API po určení zdroje dat, start `shpd-ds`; `shpd-server`, dashboard a testy výslovně UTC — `php.ini` nerozhoduje); **SQL bez funkcí času** (`SqlTimeFunctionsTest`), proč nezáleží na zóně session MariaDB; čas parametrem pro testy (`LocalDateTime::at()`, `DocHeadDefaults`, `TableGateway::setNow()`); pole `date-time` výměnného formátu s posunem přes `Core\Time\LocalDateTime`; frontend — `timeZone` v `/_app/info` a `utils/dsClock.js` pro výchozí „dnes“ a „teď“; `ds-create --time-zone`, `ds-timezone`, `ds-list`, `doctor`; známé meze (dvojznačná hodina = zimní čas, data před zavedením). Přečti před kódem, který zapisuje nebo porovnává čas |
| `docs/assets.md` | **Majetek** — design modulu `economy.assets` (D1–D46): rozbor starého `e10pro.property`, ledger hodnotových událostí, engine odpisů s pravidly per země, automatické zaúčtování, import. Fáze 1 (karta, typy, účetní skupiny, inventární čísla, `AssetDocument` + `AssetNumberAllocator`, seed skupin), 2a (pravidla daňových odpisů `world.assets` + čistý engine `DepreciationPlanner`, §5.1–5.2), 2b (události `AssetEventDocument` + lock provider, `AssetPlanService`, plán a akce na kartě, `DepreciationRunService` „Odpisy za období“, §5.3) a 3 (zaúčtování: `AssetPostingService` — jeden `cmnbkp` za období rovnou V pořádku, operace `asset.*`, dimenze deníku `asset`, zámky události a dokladu, řada z nastavení, §5.4) a 4 (vazba na doklady: karta na řádku pořízení `purchase.asset` — `rowAsset: "optional"`, založení karty z řádku, `AssetAcquisitionService`, pole Majetek na hlavičce a řádcích dokladů podle nastavení *Dimenze na dokladech* (`economy.accounting.dimension.asset`, #110 D21 — nahradilo `economy.assets.trackExpenses`), tab Náklady a výnosy, dva alerty, §5.5) a 5 (přehledy: pět reportů `economy.assets.*` nad evidencí — `AssetReportSupport`, `AssetPlanService::plansFor`; kontrola evidence × deník `AssetJournalCheck` jako report, dva alerty a varování na kartě; drill-down, §5.6) a 6 (import, nový Shipard: formát `shpd.assets.asset.v1` + `AssetImportApplier` s importním módem dokumentů (`_import`), doplnění karty na doklady `AssetDocLinkService` s pojistkou obratů, `assets-import-verify`, importované události zaúčtované mimo modul — D76, účet pořízení v kontrole jen varováním — D73, §5.7; runner ve starém Shipardu navazuje dle §6) hotové; **datová sada** (#131 fáze 2c: sekce `assets/` obálka `shpd.dataset.asset.v1`, seed přes dokumenty bez importního módu, dump bez zaúčtování — `modules/economy/assets/src/Dataset/`, `docs/datasets.md` §1) hotová; oblasti 7–8 dle §7 |
| `docs/exchange-rates.md` | **Kurzy cizích měn** (#121 task A, D1–D7, D10, U1–U7): typy lístků `world.cz.exchangeRateLists` (`maxAgeDays`), formát `shpd.exchangeRates.list.v1`, modul `economy.exchangeRates` — tabulky `economy_exchange_rates_lists` / `_values`, `ExchangeRateListImporter` (jediný zápis: created / skipped / replaced / conflict), `ExchangeRateResolver` (poslední lístek typu ≤ datum bez ohledu na měnu, `maxAgeDays` / `validTo`, další typ místo staršího lístku, domácí měna 1, memoizace; datum = účetní datum — u přijaté faktury DUZP, `AccountingDateRule` v docs.core, #103 D78), kurz ve formuláři dokladu (`DocsHeadsFormBase::applyExchangeRate`, hint `_exchange_rate_hint`, doklad v domácí měně má kurz 1), v applieru (`info` / `warning`, import mód nedohledává), v bance (`resolveExchangeRates` před transakcí, chybějící lístek zastaví výpis, pole Kurz ve formuláři transakce), CLI `exchange-rates-import` / `exchange-rate`, datové sady (sekce `exchangeRates/`, dump jen použitých lístků), viewer Kurzovní lístky v Nastavení; **task B** (`tasks/exchange-rates-download.md`, D2, D3, D9, U1–U7): neznámá měna při importu vyřazena (`skippedCurrencies`, otisk po vyřazení), `download` u typů (`Download\ListDownloadConfig`), `exchangeRates.serviceUrl` v `server.json` (sekce modulu — `ExchangeRatesServerConfig`, prázdné = vypnuto), `ExchangeRateServiceClient` nad vyměnitelným transportem, `ExchangeRateDownloader` (okno od předchozího fiskálního roku, dotazy po měsících od nejnovějšího, limit 6, pauza 1 h a hodina po chybě ve stavu `economy.exchangeRates.downloadState`, dnešní lístek každý běh, přítomné datum se ignoruje bez porovnání, nic nechybí = žádná síť ani log), CLI `exchange-rates-download` + úloha `five-minutes` před `alerts-run`, upozornění `economy.exchangerates.list_missing` (`Checks\ListMissingCheck`, jen u typu s lístkem), §9 |
| `docs/einvoice.md` | **Strukturovaná e-faktura ISDOC** (#119 fáze 1, D1–D10): generátor `Isdoc\IsdocWriter` jako čistá funkce canonical → ISDOC 6.0.1 (rozhraní `EInvoice\EInvoiceWriter`, registr `EInvoiceFormats`, volby `EInvoiceOptions` + `CountryNames`, `EInvoiceInputException` se všemi cestami, `EInvoiceUuid` UUIDv5), vstupní kontrakt (papírová projekce + `rows[].computed`, jen Kč, typy 1 / 4, obě strany s IČO; doklad bez DPH bez DUZP), opravný doklad (#92 D9: `invoiceIssued` s blokem `correction` → typ 2 při záporné částce, jinak 3, `OriginalDocumentReferences` jen s číslem původního dokladu, důvod opravy na začátku `Note`, částky se znaménkem; čtečka vrubopis ani odkaz nečte), XSD 6.0.1 / 6.0.2 v `modules/core/exchange/schemas/isdoc/` + `IsdocSchemaValidator`, čtečka `IsdocReader` čte zpět přenesení, režim DPH, slevu, `Note` → `notes.onDocument` i `docText`, způsob úhrady; CLI `shpd-server einvoice-render`; ISDOC v korpusu (18 souborů, D10) a round-trip `IsdocCorpusRoundTripTest` s vyjmenovanými výjimkami; ISDOC jako druhá příloha zpráv v datových sadách a evaluace zpráv s ISDOC produkční cestou — stav `notCarried`, `IsdocFieldCoverage` jako jediný zdroj polí, která ISDOC nenese, rozpad `byPath` (#103 D75–D76, D82, `tasks/testing-rates-isdoc.md`); fáze 2 (vložení do PDF, příloha e-mailu, výběr formátu) v § 9 |
| `docs/work-orders.md` | **Zakázky a periodická fakturace** — design modulu `economy.workOrders` (#110, D1–D24): čtyři typy zakázek na druhu, číselné řady se společným enginem čísel, nadřazená zakázka, evidence vyfakturovaných období, přispěvatelé obsahu faktury; středisko, zakázka a majetek jako **standardní dimenze jádra** (sloupce v tabulkách jádra, deklarace v `economy.accounting`, nastavení „Dimenze na dokladech“). Task 1 (`tasks/dimensions-core.md`: majetek a středisko jako dimenze jádra, nastavení *Dimenze na dokladech*, objekt `dimensions` ve výměnném formátu a střediska v datových sadách), task 2 (engine čísel) a **fáze 1 zakázek** (`tasks/work-orders-phase1.md`: modul `economy.workOrders` v `install.base` — druhy s typem přes `WorkOrderTypes`, řady nad `SequenceCounter`, `WorkOrderDocument` s vlastní sadou stavů Ukončeno / Zrušeno, nadřazená zakázka, zakázka jako třetí standardní dimenze `workOrder`, detail s Deníkem; §5.3 „Hotovo ve fázi 1“) a **fáze 2 — periodická fakturace** (`tasks/work-orders-phase2.md`: předpis `inv_*` druh → zakázka → řádky, `InvoicingSettingsResolver`, evidence období `economy_work_orders_periods`, `PeriodCalendar` / `PeriodLabel` / `InvoiceBuilder` → kanonický doklad přes `DocumentApplier`, `InvoicingRunService` + cron `daily`, tab Fakturace s akcemi Vystavit dlužná období / Přegenerovat (`replaceConcept`) / Obnovit, přispěvatelé, upozornění; §5.5 „Hotovo ve fázi 2“) hotové 2026-10-08 — **engine je od #175 v modulu `economy.periodicInvoicing`** (`tasks/periodic-invoicing-sources.md`, `modules/economy/periodicInvoicing/README.md`, hotovo 2026-11-26): zakázky jsou jeho první zdroj fakturace (`WorkOrderInvoicingSource`, registrace `periodicInvoicingSources` → cfgItem `economy.periodicInvoicing.sources`, rozhraní `Source\PeriodicInvoicingSource`), evidence období per zdroj (`PeriodRepository` dostává tabulku a sloupec záznamu — id období platí jen ve zdroji), jeden běh `periodic-invoicing-run [--source] [--record]` (alias `work-orders-invoice-run` na jedno vydání), společná záložka `InvoicingDetailTab`, akce záložky jako `recordActions` se třídami enginu, přispěvatelé `periodicInvoicingContributors`, upozornění `economy.periodicinvoicing.*` jednou pro všechny zdroje (nález `zdroj:id`, sekce badge v `context.navSection`), stránka nastavení v sekci Účetnictví; nový zdroj = registrace + `recordActions` + zapojení záložky, engine zdroj nejmenuje; **řádek předpisu má společný základ v enginu** (`Rows\AbstractPrescriptionRowsForm` / `…RowDocument` / `…RowLockProvider` / `PrescriptionRowsSubtable` — zdroj i šablona řádků na druhu dědí a dodají rodiče; konstanty `InvoicingSettings::RECORD_COLUMNS` / `SOURCE_RECORD`, #174 D31, D35) a druhý zdroj jsou smlouvy doplňku Budovy (`tasks/buildings-phase2.md`), oprava řádků předpisu podle stavu zakázky (`tasks/work-orders-rows-readonly.md`: bez `independentRows`, `WorkOrderRowLockProvider` nad `economy_work_orders_rows` — V pořádku jen ke čtení, úprava přes V opravě; generické CRUD create lock providery nehlídá) 2026-10-09; **import zakázek** (`tasks/work-orders-import.md`: formát `shpd.workOrders.workOrder.v1` — `WorkOrderImportVerifier` (kontrola payloadu před zápisem, cesty nálezů) + `WorkOrderImportApplier` v `modules/economy/workOrders/src/Import/`, `POST /_exchange/workOrders/workOrder/{validate|apply}` admin / API klíč; hlavička v Konceptu → řádky → cílový stav přes V pořádku, převzaté číslo + `_importSequence` srovná čítač řady, existující číslo = `skipped`, `validate` = průběh s rollbackem; kontrakt `docs/exchange-format.md` § Zakázky) hotový 2026-10-09; fáze 3 (úrovně V pořádku, automatické odeslání) v §7 |
| `docs/places.md` | **Místa** — obecný číselník míst s hierarchií `base.places` (#169 D1–D18, task A `tasks/places-model.md`): typ × druh (cfgItem `base.places.types` s úrovní, ikonou a `hasAddress`, jediné čtení `PlaceTypes` vč. `canBeParent()`; cfgItemy se mezi moduly neslučují — jak modul přidá typ), tabulky `base_places_kinds` / `base_places_places` (cesta se neukládá; **přirozený klíč místa `code` bez unikátního indexu** — kód je jedinečný jen mezi sourozenci, reference na kód více živých míst je `reference_ambiguous` — a **původ záznamu** místa, druhy míst jen hledání `@system_code:<typ>` přes `exchangeLookupColumns`, #185 D122), pravidla `PlaceDocument` (úrovně oběma směry, cyklus vždy, kód mezi sourozenci, koš a archiv s podřízenými, adresa jen u typu s adresou přes `PersonValues`, pořadí na konec sourozenců) a `PlaceKindDocument` (zámek typu po potvrzení i u použitého konceptu, použitý druh nejde do koše), přechody stavů přes dokument (`stateTransitionsRunDocumentHooks`), `PlaceTree` (cesta, podstrom, pořadí dětí jedním dotazem, `compareNodes()`), `PlacesLookup` s filtry `childType` / `exclude` z přepočtu formuláře a obecným filtrem typů `types` (#174 D23, `PlacesLookup::typesFilter()`), sekce Místa v Nastavení, seed druhů `PlaceKindsProvisioner` (bezpodmínečně, i v režimu převodu; co by založil, říká bez zápisu `plan()` — čte ho plnič `placeKinds` převodu, #185 D121; místa se převádějí krokem Místa doplňku `imports.core`, modul míst o převodu neví); **task B** (`tasks/viewer-tree-layout.md`, D8–D12, D20–D25): prohlížeč míst jako strom se seznamem přes přepínač, akce Přidat podřízené na řádku i v detailu (`PlacesViewer::addChildAction()` / `childPreset()` — druh posledního podřízeného, jinak `defaultChildType` typu → seedový druh → první živý druh typu; chybí u typu bez `canHaveChildren()` a u místa mimo živý stav) |
| `docs/viewer-tree.md` | **Stromový layout vieweru** (`tree`, #169 D8–D12, D20–D25) — třetí layout vedle seznamu a gridu pro tabulky se sloupcem rodiče: kontrakt `TableViewer` (`getTreeOptions()` s `parentColumn` a sloupci, `selectTreeRows()` bez stránkování a řazení s `LIMIT maxNodes + 1`, `selectTreeRowsByIds()` bez filtrů, `compareTreeRows()`, `renderTreeRow()` s `rowAction`), čistý `TreeRowsBuilder` (pořadí průchodu do hloubky, `depth`, `childCount`, předci dotažení po vrstvách jako kontext `match: false`, cyklus v datech nespadne), `ViewerController` (meta `layouts` / `tree`, `rows?layout=tree`, strop `tooMany` — strom se neořezává), frontend `ViewerTree.svelte` + čisté funkce `utils/viewerTree.js` / `viewerLayoutPick.js`, paměť rozbalení per zdroj dat a viewer (`utils/viewerTreeState.js`, dočasný pohled při hledání / filtru / jiné záložce stavů se neukládá), akce řádku přes `open_form` s `preset` a rozbalení řádku podle `meta.tree.parentColumn`, obecný přepínač layoutů (cyklus přes `meta.layouts`), telefon strom nedegraduje; jak dát vieweru strom (§ 6); pilot `PlacesViewer` |
| `docs/raw-layer.md` | **Surová vrstva importu** (#185 D2, D17–D24, D26–D28, `tasks/raw-layer-core.md`; D39, `tasks/raw-redact-columns.md`) — doplněk `imports.core` (`modules/imports/core/README.md`): balík `shpd.raw.package.v1` (`manifest.json` bez počtů řádků + `database.sql.gz` + seznam příloh `attachments.tsv`), obecný balič `scripts/raw-pack/raw-pack-mysql.py` (Python jen se standardní knihovnou, běží na zdrojovém serveru, profil vynechaných tabulek, kontrola `-- Dump completed`), jediná validace `Raw\Package\PackageValidator`; `raw-load` (`Raw\Load\RawLoader`): třída dat (`free` jen `synthetic`) → zámek zdroje → samostatná databáze `<db zdroje dat>__raw_<id snímku>` + dočasný účet s právy jen na ni → dump proudem přes klienta (`Core\Process\StreamedProcess`, option file 0600, `--defaults-file`, `--binary-mode`) → vymazání sloupců s tajemstvím → kontrola tabulek a `COUNT(*)` → jen `SELECT` pro uživatele zdroje dat → seznam příloh → atomické přepnutí, chyba nechá předchozí snímek; evidence `imports_core_sources` / `imports_core_snapshots` (v `keepOnReset`, jediný zápis `Raw\RawRegistry`, stavy `Raw\SnapshotState` / `AttState`); přílohy mimo balík v `raw/<kód>/att/` plněné `rsync` (bez `--inplace` a `--delete`) a `raw-att-check`; `raw-list`, `raw-lock`, `raw-drop`; čtení pro převody `Raw\RawSnapshotReader` — výčtem sloupců, nikdy `SELECT *`; **tajemství** (kap. 5a, D39): profil baliče jmenuje sloupce v `redactColumns`, balič je zapíše do manifestu (jen existující, dump je dál nese — balík po načtení smazat) a `Raw\Load\ColumnRedactor` je vymaže přes admin spojení **dřív, než kdokoli dostane čtení** (`NULL`, jinak prázdná hodnota; jen textové a binární typy, chybějící nebo netextový sloupec = chyba načtení; kontrola `COUNT(*)` = 0), evidence `redacted` (`NULL` = snímek z doby před vymazáním) a `secret_like_columns`; pravidlo podezřelých názvů je jednou v baliči (`SECRET_LIKE_PARTS`) a jednou v PHP (`Raw\SecretLikeColumns`) nad sdílenou sadou `tests/Fixtures/raw/secret-like-columns.json`, podezřelý sloupec je varování; **jádro zná surové databáze jen podle vzoru názvu** `Core\Database\RawDatabaseNames` (`ds-delete`, `ds-list --json` `rawDatabases`), `raw/` v `PermissionSpec`, admin SQL jen v `DatabaseManager` (grant s escapovaným `_`); pravidlo záloh D24; **brána pro automatický přenos** (kap. 12, D49, D52, D53, `tasks/raw-export-gateway.md`): `scripts/raw-pack/shpd-raw-export.py` na zdrojovém serveru vedle baliče (Python jen se standardní knihovnou) — klíč serveru Nového Shipardu otevírá v `authorized_keys` jen vynucený příkaz `serve` (`hello`, `pack <kód>` s profilem na stdin, stažení `pkg/<kód>/<id>/` a `att/<kód>/` přes `rrsync -ro`, `clean`; zápis na zdroj neumí žádná operace), registr zdrojů a povolení per klient v `/etc/shipard/raw-export/` (heslo k databázi jen v `cnf/<kód>.cnf`), spool s úklidem po 24 h, řádek do syslogu za každé volání; protokol `shpd.raw.gateway.v1` v kap. 12 je zdroj pravdy pro klienta, verze brány a baliče hlásí `hello`; **automatický přenos** (kap. 13, D49–D51, D54, D55, `tasks/raw-transport-core.md`): registr druhů přenosu `importTransports` (`{id, class}` → cfgItem `core.imports.transports`, rozhraní `Transport\ImportTransport`, registr `ImportTransports`; `sshGateway` registruje doplněk sám), nabídka konektoru `Connector\TransportOffering` (zdroj dat si vybírá jen z ní), párování v sekci `importSources` v `main.json` — jádro ji jen podá (`DataSourceConfig::section()`), tvar zná `Transport\ImportSourceSettings`, **zapisuje jen `shpd-ds raw-source`** a jediné ověření proti konektoru a registru je `Transport\PairingResolver`; přenos `Transport\Ssh\SshGatewayTransport` nad SSH identitou serveru `/etc/shipard/ssh/` (`SshIdentity`, v `PermissionSpec::getGlobalEntries()`, klíč vyrábí `raw-ssh-key` a nikdy ho nepřepíše) — `ssh` a `rsync` jen přes argv z `SshCommand` / `GatewayClient` (volby přebíjejí ruční `config`, alias za `--`, vzory tvaru končí `\z`), stderr brány po řádcích jako průběh (`RelayedProcess`); orchestrátor `Transport\RawFetcher` (`raw-fetch`: párování → zámek zdroje po celý běh → `check()` → balík do privátního `tmp/raw-fetch/` (`FetchWorkspace`, smaže se vždy) → `RawLoader` v procesu → přílohy → kontrola příloh; chyba před přepnutím nechá předchozí snímek, chyba příloh nový snímek nevrací; reálná data zdroje se do zdroje dat `free` odmítnou před balením); `Raw\RawSourceLock` je znovuvstupitelný v rámci procesu (registr podle skutečné cesty); detail zdroje převodu ukazuje párování; **úlohy na pozadí** (kap. 13.7, D57–D63, `tasks/import-fetch-job.md`): evidence `imports_core_jobs` (v `keepOnReset`, jediný zápis `Jobs\JobLog` — `start()` s atomickou kontrolou „nejvýš jedna běžící úloha na zdroj“, `takeOver()`, `phase()`, `progress()` nejvýš à 5 s, `finish()`), *Přerušeno* se odvozuje při čtení (`Jobs\Job::effectiveState()`: nepřevzatá do 30 s, nebo převzatá a zámek zdroje nikdo nedrží — sonda `RawSourceLock::isHeldAt()`, do lhůty se na zámek neptá), `raw-fetch --job=<id>` převezme úlohu z aplikace a běh z konzole si založí vlastní s původem `cli` (`Jobs\JobRun` drží zámek zdroje od převzetí po zápis výsledku; týž běh mají úlohy `rebuild` — Přestavět z rozhodnutí, `import-rebuild` — a `startOver` — Začít od začátku, `import-start-over`, `docs/import-converter.md` § 8), spouští `Jobs\JobSpawner` (odpojený proces, výpis do `imports-jobs.log`), průběh přes `Transport\FetchProgress` (`message` / `phase` / `bytes` — rozhraní `ImportTransport` ho bere místo funkce) a `rsync --info=progress2` čtený `RelayedProcess` + `Ssh\RsyncProgress`, po novém snímku `RawFetcher` obnoví mapy pod zámkem zdroje (D62; `--no-maps-refresh`, chyba obnovy je jen varování); **konfigurační soubory zdroje v balíku** (D74, `tasks/import-setup-params.md`, `tasks/raw-export-config-allowlist.md`): profil baliče jmenuje `configFiles` (nejvýš 20 relativních cest bez zástupných znaků), balič 1.1.0 je s `--config-root` zkopíruje do `config/<cesta>` a zapíše do manifestu (`{path, size, sha256}` nebo `{path, missing: true, reason}` — `absent` = na zdroji není, `notProvided` = zdroj neposkytuje; symlink, ne-soubor a soubor nad 1 MB je chyba balení; bez kořene vše `notProvided` s varováním); **co smí ze zdroje ven, říká registr brány, ne profil klienta** — záznam zdroje má `configRoot` a povolené soubory `configFiles` (oba, nebo žádný; `source set --config-root --config-file…`, záznam se přepisuje celý), brána je baliči předá jako `--config-allow=<cesta>` a soubor profilu mimo seznam se neotevře a zapíše jako `notProvided`; `hello` vrací u zdroje `configFiles` a `SshGatewayTransport::check()` vyjmenuje soubory profilu, které zdroj neposkytne — **brána 1.0.0 profil s `configFiles` odmítne**, proto se zdrojové servery aktualizují dřív než profil konektoru (`SshGatewayTransport::check()` to řekne předem); `PackageValidator` hlídá otisk, velikost a cokoli v `config/` mimo manifest, `raw-load` soubory uloží do `raw/<kód>/config/<id snímku>/` (před dumpem, vlastník zdroje dat, úklid s nahrazeným i selhaným snímkem), **nevymazávají se** (za obsah odpovídá autor profilu a správce registru brány; důvod chybějícího souboru třídí jen `ConfigFile::missingByReason()` — `raw-list`, tab Snímky) a čte je jen `RawSnapshotReader::configFile()` / `configJson()` (`null` = profil soubor nejmenoval nebo na zdroji chyběl; nečitelný soubor a neplatný JSON = `RawSnapshotUnavailable`) |
| `docs/import-converter.md` | **Převodník importu** (#185 D5, D23, D29–D35, D38, `tasks/import-maps-core.md`) — jádro převodníku nad surovou vrstvou v doplňku `imports.core`: bod rozšíření `importConnectors` (`{id, class}`, `id` = druh zdroje; `ConfigCompiler` → cfgItem `core.imports.connectors` — neutrální id, jádro doplněk nejmenuje; rozhraní `Connector\ImportConnector` — `fiscalYears()` / `maps()` / `sourceValues()`, registr `ImportConnectors`, pravidla `MapDefinitionRules`; volitelné rozhraní `Connector\TransportOffering` = nabídka přenosů snímku, `docs/raw-layer.md` kap. 13; konektor typicky v privátním modulu a musí být ve zdroji dat zapnutý), tabulky `imports_core_maps` / `imports_core_map_entries` (v `keepOnReset`, jediný zápis mimo formulář `Maps\MapStore`; **cíl referencí `@klíč`, nikdy id**), politiky mapy `block` / `skip` / `default` / `same`, první převáděný rok na zdroji (`SourceDocument`, `SourceYears`) a období `ImportPeriod`, obnova `Maps\MapRefresher` + `shpd-ds import-maps-refresh` (rozhodnutí člověka a návrh AI nepřepisuje, zmizelá hodnota `present = 0`, druhá obnova nic nezapisuje), návrhy `ProposalRules` (nepoužito → stejný kód přes `ReferenceResolver` → založit; důvod se neukládá, skládá ho viewer), rozhodnutí `EntryDecisions` a akce záznamu Schválit / Nepřevádět / Zrušit rozhodnutí / hromadná schválení / Obnovit mapy, schválení „založit v cíli“ jen rozhoduje (D68 — do cíle zapisuje akce Převést, níže), ruční cíl `MapEntryDocument` (select s `allowCustom` nad `TargetTables` — lookup jádra ukládá jen id), sekce **Import dat** jen pro správce (`Ui\SourcesViewer` / `MapsViewer` / `MapEntriesViewer`), přirozený klíč fiskálního roku = `name`; testovací konektor `testSystem` ve fixture modulu `tests/Fixtures/modules/test/importConnector`; **další krok převodu a úvodní nastavení** (D40, D41, `tasks/import-overview.md`, § 7): „Další krok“ (`Overview\NextStep` — první nesplněná podmínka; mapy jsou neaktuální i po novém snímku, do rozhodnutí se nepočítají mapy `skip` ani položky `present = 0`; ukazuje ho stránka Převod dat, níže) + detail zdroje s taby Roky / Mapy / Snímky, stav z evidence `Overview\ConversionStatus` s počty jedním dotazem (`MapStore::entryCounts()`), mapa patří oblasti plánu (`MapDefinition::$area`; volitelnost je vlastnost oblasti), akce `scope` (průvodce Co chci převést — #225 níže; dialog Úvodní nastavení `SetupAction` / `Maps\SourceSetup` zanikl) a hromadná schválení na zdroji napříč mapami (tytéž třídy jako na mapě, rozsah říká tabulka); **položka stavového řádku „Převod dat“** (D36, D42, `tasks/import-status-item.md`, § 7): `Status\ConversionStatusProvider` přes `statusItems` — otevřený zdroj s aktivním snímkem (`RawRegistry::convertingSources()`, jeden dotaz; zamčený zdroj a zdroj po `raw-drop` ne; **v režimu převodu** i před prvním snímkem s textem `conversion.text.waiting`, dokud převod neskončil — `RawRegistry::conversionEnded()`, upřesnění D42), vidí ji každý přihlášený, akce `open_page` na stránku Převod dat jen správce, texty `imports.core.statusTexts`; **převodní můstek účtů** (D43, `tasks/import-account-bridge.md`, § 7): report `imports.core.accountBridge` jen pro správce (`adminOnly` v deklaraci reportu — `docs/reports.md` §4) nad surovou vrstvou a mapami, ne deníkem (výjimka `docs/reports.md` §6) — volitelné rozhraní konektoru `Connector\AccountTurnoverSource` (`accountsMapId()`, `accountTurnovers()` → `AccountTurnover`, jeden agregační dotaz na interval; mapu účtů hlídá `MapDefinitionRules`), `Reports\AccountBridgeBuilder` (otevřené zdroje; zdroj bez snímku, konektoru nebo rozhraní = info a přeskočit, chyba jednoho zdroje report neshodí; konfiguraci zdroje dat dostává v `ReportRequest::$dsConfig`), čisté složení `Bridge\BridgeComposer` (mezisoučet nového účtu + staré účty, skupiny „Nepřevádí se“ a „Nezmapováno“, kontroly `imports.bridge.*` vždy z úplných obratů, `show=issues`), texty `bridge.*` v `imports.core.texts`; **načtení snímku z aplikace** (D57–D63, `tasks/import-fetch-job.md`, § 7): akce záznamu `fetchSnapshot` (dialog celý snímek / jen přílohy → úloha na pozadí) a `checkConnection` (synchronně jako `raw-fetch --dry-run`) nad společným `Actions\FetchActionBase` — jen spárovaný zdroj s použitelným párováním, nezamčený, načtení navíc jen bez běžící úlohy; položka stavového řádku `imports.core.jobs` (`Status\ImportJobsStatusProvider`, skupina `jobs`, jen správce, `progress` jen při stahování se známým celkem); detail zdroje má blok Poslední úloha a tab Úlohy a „Další krok“ stránky Převod dat začíná běžící úlohou jakéhokoli druhu (`NextStep::JobRunning`), nedokončeným Přestavět z rozhodnutí nebo Začít od začátku (`RebuildFailed`, `StartOverFailed` — z obou rozhoduje ta, která běžela naposled, `JobLog::lastOfKinds()`) a selhaným nebo přerušeným posledním načtením (`FetchFailed`); **režim převodu, Přestavět z rozhodnutí a Začít od začátku** (D65, D71, D72, #196 D146–D150, `tasks/import-conversion-mode.md`, `tasks/import-rebuild-start-over.md`, § 8): cílový zdroj dat převodu běží v režimu převodu (`operatingMode: conversion` v `main.json`, `docs/ds-mode.md` — `DataSourceConfig::isConversion()` / `provisioningMode()`, `ds-create --conversion`, `shpd-ds ds-mode conversion`): `ds-upgrade` zakládá jen schéma a systémové věci (ani výjimky importu 1:1 pod `skipProvisioning`), zdroj dat jde resetovat i na produkci; akce záznamu `rebuild` (`Actions\RebuildAction`, varianta `danger`, dialog nejdřív říká, co zůstane — s počty z `Areas\ConversionDiscard::plan()` —, zaškrtnutí ověřuje provedení; do #196 „Začít znovu“, staré úlohy `restart` přejmenuje `Jobs\JobsProvisioner`) spouští úlohu druhu `rebuild` = `shpd-ds import-rebuild` (fáze `reset` → `upgrade` → `maps` → `convert` → `records`): reset přes `Core\DataSource\DataSourceReset` (sdílený s `ds-reset`), `ds-upgrade` ve stejném procesu pod zámkem upgradu, mapy označené jako neaktuální (`MapStore::markStale()`) a obnovené, nakonec Převést vše — cíl se z rozhodnutí postaví znovu i v zamčených oblastech (nález převodu je varování v souhrnu, ne selhání; `--no-convert` fázi vynechá, `tasks/import-areas-locked-convert.md`); položka „Převod dat“ neslibuje, že nastavení zůstává (D71); akce **Začít od začátku** (`Actions\StartOverAction`, id `startOver`, #196 D146–D150) = úloha `startOver` → `shpd-ds import-start-over` (fáze `discard` → `reset` → `upgrade` pod zámkem upgradu; selhání zahození nic nesmaže): **jediné místo, které ví, co jsou rozhodnutí převodu, a maže je, je `Areas\ConversionDiscard`** (`plan()` jen čte, `execute()` v jedné transakci smaže mapy zdroje s položkami a návrhy i AI, vrátí oblasti na nerozhodnuto, zruší první rok a smaže parametry Nastavení z plánu — klíče oblastí `settings` i `modeParameters`); snímky, přílohy, párování, historie úloh, uživatelé, ostatní nastavení a AI zůstávají a převod pak začíná Úvodním nastavením; společný základ obou akcí `Command\ConversionResetCommand` (háčky `prepare()` / `beforeReset()`, běh `runJob()`) a `Actions\ConversionResetActionBase`, Začít od začátku je na stránce Převod dat jen akcí zdroje (`PageActions::START_OVER`), ne radou oblasti; **původ záznamu** (D70, `tasks/import-lineage.md`, § 6): akce Převést zapisuje zakládanému záznamu `source_kind` = `import.<druh zdroje>` a `source_ref` = klíč položky (existující záznam původ nedostává, klíč nad 60 znaků se odmítne), cílová tabulka mapy musí původ umět nést (`MapDefinitionRules`), detail cílových tabulek má štítek „Převzato převodem“ a záložku Převod (`Ui\LineageDetailExtension` přes `detailExtensions`); **plán kroků, oblasti a Převést** (D66–D68, D72, D75, `tasks/import-areas.md`, § 6a): cfgItem `imports.core.conversionPlan` (kroky s `requires` a oblastmi — `Areas\ConversionPlan`, pravidla `ConversionPlanRules`; mapa konektoru patří nejvýš jedné oblasti se stejnou cílovou tabulkou), evidence `imports_core_areas` (v `keepOnReset`, jediný zápis `Areas\AreaStore`, řádky zakládá provisioner `AreasProvisioner`) se **způsobem plnění** (`AreaModes`: ze zdroje / ručně / nepřevádí se — `skip` jen u volitelné oblasti, drží politiku mapy) a zámkem **Hotovo** (`AreaLocks`, odemyká se odzadu; položky mapy zamčené oblasti jsou jen ke čtení — `Maps\MapEntryLockProvider`; **Hotovo zamyká rozhodnutí, ne převod** — zamčená oblast, jejíž cíl rozhodnutím neodpovídá, je `lockedToConvert` a převést ji jde), stav oblastí a kroků se dopočítává (`PlanStatus`, `AreaState`, `StepState` — krok se otevře, až jsou oblasti kroků z `requires` zamčené a převedené), **plán převodu oblasti** je čistý výpočet `AreaDiff` nad položkami mapy a řádky cíle spárovanými podle původu (k rozhodnutí / založit / aktualizovat / archivovat / obnovit / konflikt; čte `AreaDiffReader`), **do tabulek nastavení zapisuje jen `Areas\AreaConverter`** (akce Převést na oblasti, Převést vše na zdroji, `shpd-ds import-convert` a fáze `convert` přestavby; Převést vše jde po krocích a po každém přepočítá stav plánu) — cestou dokumentu cílové tabulky, oblast v jedné transakci, opakovaný běh bez změny nic nezapíše, řádek lidí (bez původu) nikdy nepřepíše a hlásí konflikt; zdroj dat má **nejvýš jeden otevřený zdroj převodu** (D75 — `RawRegistry::createSource()` → `Raw\SourceLimitReached`, `raw-source set` to ověří před zápisem `main.json`); viewer **Oblasti převodu** (`Ui\AreasViewer`), karty kroků stránky Převod dat a „Další krok“ vedený oblastí, na které převod stojí (`Areas\AreaFocus`; víc hotových oblastí k převedení = rada Převést vše, `NextStep::ConvertAll`); **závislé záznamy oblasti a fiskální roky z prvního roku** (D67, D72, `tasks/import-area-children.md`, § 5, § 6a): oblast plánu deklaruje závislé tabulky `children` (`PlanChild {table, foreignKey}` — tabulka s původem a odkazem na tabulku oblasti) a konektor je dodává v `SourceValue::$createChildren` (klíč řádku unikátní v tabulce, bez `id`, cizího klíče a sloupců původu — `Connector\SourceChildrenRules`), záznam, který založit nejde, označí `createBlocked` s důvodem; `AreaDiff` je páruje podle původu pod nadřazeným řádkem (skupiny `ChildCreate` / `ChildUpdate`, nálezy `ChildGone` — převod závislý řádek nemaže — a `Blocked`; oblast s nálezem není vyrovnaná a nejde zamknout), `AreaConverter` je zapisuje po rodičích v téže transakci oblasti cestou dokumentu závislé tabulky; oblast s `decisions: "firstYear"` (fiskální roky) se neschvaluje po položkách — rozhodnutí píše obnova map z čistého pravidla `Maps\FirstYearDecisions` (rok od prvního převáděného = založit, dřívější = nepřevádět, navrhovatel `firstYear`; přepíše i ruční rozhodnutí, zamčenou oblast nemění), položky takové mapy jsou jen ke čtení (`MapStore::readOnlyMaps()` / `readOnlyReason()` — důvod `locked` nebo `derived`, drží ho `MapEntryLockProvider` i `EntryDecisions`) a první rok u zamčené oblasti nejde změnit (`AreaLocks::guardFirstYearChange()` — služba rozsahu, tedy průvodce Co chci převést, i formulář zdroje); nálezy a závislé záznamy počítá řádek oblasti a věta náhledu na stránce Převod dat; **oblast bez tabulky — Parametry zdroje dat** (D73, `tasks/import-setup-params.md`, § 2, § 6a, § 7): oblast plánu druhu `settings` (`PlanArea::isSettings()`, `parameters` = klíče vrstvy C, bez mapy, `children`, `decisions` a volitelnosti; v kroku `setup` před fiskálními roky), návrhy dává volitelné rozhraní konektoru `Connector\SettingsSource` (`settingProposals()` → `SettingProposal {key, value, reason}` z konfiguračního souboru snímku, nikam se neukládají; pravidla `SettingsSourceRules`), plán po parametrech je čistý `Areas\SettingsDiff` (nastavit / beze změny / konflikt `settingDiffers` — **rozhodnutý parametr se nepřepisuje** / chybí `settingMissing` / neplatný návrh `settingInvalid`; ve způsobu „ručně“ nerozhodnutý parametr = k rozhodnutí) a vrací týž `AreaDiff`, čte `SettingsDiffReader` (`SettingsRead` nese plán nebo důvod — oblast je `stale` bez `SettingsSource`, bez snímku a s nečitelným souborem), **zápis parametrů je jedním kódem s Nastavením** — `Core\Settings\LayerCParameterWriter` (`normalize` / `check` / `write`; volá ho `SetupController::saveParameters()` i `AreaConverter::convertSettings()`, provisionery jen controller), akce zdroje **Převzít úvodní nastavení ze zdroje** (`takeSetupFromSource`, `Areas\SetupFromSource`: nerozhodnuté nezamčené oblasti kroku `setup`, které zdroj umí dodat, dostanou způsob „ze zdroje“ a `AreaConverter::convertStep()` krok převede; bez prvního roku odmítne) a rada `NextStep::TakeSetup` před volbou způsobu, detail oblasti a náhled oblasti na stránce Převod dat s tabulkou parametrů (`AreaTelling::settingsTable()`, návrhy vidět i u nerozhodnuté oblasti, důvod nečitelných návrhů v upozornění); **vlastní firma, registrace DPH a návrh způsobu** (D78–D82, `tasks/import-own-person-vat.md`, § 2, § 5, § 6a): oblasti `ownPerson` (osoba s `is_own`, adresy jako `children`) a `vatRegistrations` v kroku `setup` jsou běžné oblasti s tabulkou; **oblast páruje jen řádky s původem položek své mapy** (D79 — `AreaDiffReader` i `AreaDiff`; cizí řádek s původem je nanejvýš `keyTaken`), takže dvě oblasti smějí sdílet cílovou tabulku; `MapDefinition::$proposeUnused` (`false` = mapa bez návrhu „nepoužito“, kandidát stejného kódu se hledá i u nepoužité hodnoty); nálezy posledního Převést, které plán nezná (`failed`, `unsettled`), se ukládají v `imports_core_areas.convert_findings` (`AreaStore::setConvertFindings()`, maže je čistý běh a změna způsobu, čte `AreaStatus::convertFindings()`) a detail oblasti k selhanému založení radí způsob Ručně nebo zmapování na existující záznam; Převzít úvodní nastavení **schvaluje návrhy map převzatých oblastí** (D81, `SetupFromSource::mapsToApprove()` — mapy jen ke čtení přeskakuje, odmítnutí je varování); volitelné rozhraní konektoru `Connector\AreaModeSource` (`areaModeProposals()` → `AreaModeProposal {area, mode, reason}`, pravidla `AreaModeSourceRules` — volitelná oblast, `source` jen s mapou, nebo `skip`, důvod do 250 znaků) počítá **jen celá obnova map**, ukládá `AreaStore::setModeProposals()` do `proposed_mode` / `proposed_reason` a ukazuje řádek oblasti na stránce Převod dat, detail oblasti, rada Další krok a dialog Způsob (výchozí hodnota) — **návrh se nikdy nezapíše sám**; **výchozí data Shipardu, krok Účetní rozvrh a Reset oblasti** (D84–D89, `tasks/import-standard-mode.md`, § 6a): způsob oblasti `standard` („výchozí Shipardu“) — Převést doplní, co chybí z výchozích dat, **plniči** `Areas\Standard\StandardFill` z registru `StandardFills` (`accountChart`, `systemAccounts`, `balances`), které jen volají provisionery modulů (`missing()` = jejich čtecí `plan()`, `fill()` = `provision()`; pravidlo párování patří do provisioneru, řádky plniče nemají původ); vlastnosti oblasti v plánu `standard` / `ensure` (plniče po zápisu ve způsobu „ze zdroje“ i „výchozí“) / `fromSource: false` (oblast bez mapy a způsobu „ze zdroje“ — Saldokonta) / `modeParameters` (parametry vrstvy C podle způsobu — Účty nastavují `economy.accountChartSeed`; rozhodnutý parametr se nepřepisuje, konflikt je nález); krok `chart` = Parametry osnovy (`economy.accountChart`, oblast `settings`), Účty, Saldokonta; co oblasti chybí mimo mapu, čte `StandardReader` → `StandardPlan` (`AreaStatus::$standard`, `operations()` / `findings()` sčítají mapu s výchozími daty) a zapisuje `AreaConverter::applyStandard()` v transakci oblasti; **v oblasti plněné ručně nebo výchozími daty se z mapy nezakládá** (D86 — jediné pravidlo `PlanArea::createsFromMap()`: bez návrhu „založit“, schválení odmítnuté, změna způsobu vrací schválená „založit“ přes `MapStore::revertApprovedCreates()`, položky mapy drží oblast v `toDecide`; oblast s odvozenými rozhodnutími je výjimka); akce **Reset oblasti** (`resetArea`, `Areas\AreaReset` — oblast a zamčené oblasti navazujících kroků zpět na nerozhodnuto, rozhodnutí map ani data nemění; jediná cesta ke způsobu `undecided`); stav **`mismatch`** „Data z jiného způsobu“ (D89 — oblast mimo způsob „ze zdroje“ s řádky s původem z položek své mapy, `AreaDiffReader::lineageRows()`; Převést ani Hotovo nejdou, převod řádky nemaže, srovná ji Přestavět z rozhodnutí — `NextStep::RebuildForMode`); **vlastní záznamy k výchozím datům a akce Rozhodnout položky** (D91, `tasks/import-standard-create-pending.md`, § 6a, § 7): „založit“ řídí dvě pravidla oblasti — `PlanArea::allowsCreate()` (smí se schválit: ze zdroje i **výchozí Shipardu**, ručně ne) a `proposesCreate()` (navrhuje obnova map: jen ze zdroje); Převést ve způsobu `standard` jde v transakci oblasti vlastní plnič → plán z mapy nad schválenými „založit“ (zápis s původem, přežije přestavbu) → plniče `ensure` a parametry způsobu, „založit“ na klíč výchozích dat je konflikt `keyTaken`; vstup do způsobu vrací na návrh jen „založit“ s klíčem výchozích dat (volitelné rozhraní plniče `Standard\StandardKeys`, `StandardReader::keysOf()` — klíče vlastního plniče oblasti; „ručně“ dál všechna); D89 nepočítá řádky schválených „založit“; **která položka čeká na rozhodnutí**, říká jen `Maps\PendingEntries` (predikát pro stav oblasti, podmínka SQL pro filtr „K rozhodnutí“ agendy Položky map) a otevírá je akce **Rozhodnout položky** (`AreaTelling::decideEntriesAction()` — detail oblasti a hlavní tlačítko Dalšího kroku `DecideArea`); **krok Osoby** (D92–D94, `tasks/import-persons.md`, § 5, § 6a): krok `persons` s oblastí `persons` (osoby s adresami a bankovními účty jako `children`; i `ownPerson` nese bankovní účty) vyžaduje krok `chart` a běží souběžně s číselníky; návrh „založit“ jen osobám použitým v převáděném období, mapa osob nemá kandidáta stejného kódu (kód držený jinou osobou je `keyTaken`); **stejný klíč ve dvou mapách nad jednou cílovou tabulkou je chyba obnovy map** (D93 — čisté `Maps\MapKeyCollisions::find()`, výjimka `Maps\MapKeyCollision` před prvním zápisem; celá obnova porovnává právě dodané hodnoty, `--map` proti uloženým položkám ostatních map včetně `present = 0` přes `MapStore::keysOfOtherMaps()`; akce Obnovit mapy a Úvodní nastavení ji hlásí chybou formuláře, text `refresh.keyCollision`); `AreaDiffReader` páruje řádky cíle poddotazem nad `imports_core_map_entries`, ne seznamem klíčů (oblast s tisíci položek); **stránka Převod dat** (D95–D101, `tasks/import-conversion-page.md`, § 6a, § 7): hlavní vstup do převodu je stránka doplňku `imports.core.conversion` (`Ui\ConversionPage` nad `pages` z #194 — bez komponenty frontendu a bez endpointu, jen čte; jediný otevřený zdroj, jinak hláška) — hlavička zdroje, hláška **Další krok** (`Ui\Page\NextStepNotice`) s hlavním tlačítkem, které krok provede, hlášky plánu, akce záznamu zdroje v menu, karta na krok plánu (`Ui\Page\StepCards` — čekající tlumená „Čeká na: …“, hotová sbalená „Dokončeno …“, rozbalený krok, na kterém převod stojí; těla líná) a v ní oblasti se stavem, počty, akcemi (`Ui\Page\PageActions` — jediné místo, kde se rada mění na tlačítko) a náhledem; **rada pro oblast je na jednom místě** `Overview\AreaAdvice` (stav oblasti → rada → akce záznamu; čte ji Další krok, karta i položka), texty o oblasti sdílené s viewery `Ui\AreaTelling`, texty stránky `imports.core.pageTexts`; **náhled oblasti** deklaruje plán (`preview`: `kind` z `Areas\Preview\PreviewKinds` — `parameters` / `table` se sloupci `column` / `count` / `list` / `origin` / `ownPerson` / `persons` / `accounts`, nepovinný `viewer`; pravidla v `ConversionPlanRules`), obsah skládají třídy `Ui\Preview\` (`AreaPreviews::CLASSES`, úvodní věta `PreviewSentence`, čtení cíle hromadně, tabulka nejvýš 20 řádků) a **Účty jsou strom** (`AccountsPreview` + čisté `AccountTree`: rodič podle `g1`–`g3`, sloupce účet / povaha / původ / staré účty z mapy účtů, nad 5 000 účtů hláška); `refreshSeconds` 5 při běžící úloze; stav plánu a definice tabulek stránka po dobu čtení sdílí s akcemi záznamu, kterých se ptá (`Areas\PlanShare::during()` — jen uvnitř čtení, čtení nesmí zapisovat); položka stavového řádku „Převod dat“ vede akcí `open_page` na stránku; **detail zdroje převodu převod neřídí** (D100) — taby Přehled / Roky / Mapy / Snímky / Úlohy, bez Dalšího kroku a tabu Kroky, hlavní tlačítko **Otevřít Převod dat**; integrační testy čtou Další krok a řádky oblastí ze stránky přes trait `ConversionPageHarness`; **odkazy v hodnotách konektoru** (D102–D104, D107, `tasks/import-map-references.md`, § 2, § 5, § 6a): hodnota sloupce v `SourceValue::$createValues` a v závislém řádku smí být místo skaláru odkaz `Connector\ValueReference` — `{"ref": "@klíč"}` (přirozený klíč tabulky sloupce) nebo `{"map", "key"}` (položka jiné mapy téhož zdroje); **id v cíli konektor neposílá a nikam se neukládá**; oblast plánu jmenuje, kam smí odkazovat, polem `references` (jen oblast převedená dřív — krok z `requires` nebo dřívější oblast téhož kroku; `ConversionPlanRules`), pravidla proti plánu a tabulkám hlídá obnova map (`Connector\SourceReferenceRules` — sloupec s `reference`, ne přirozený klíč, cíl v tabulce / mapě odkazované oblasti; sloupec, který tabulka nemá, porušení není); odkaz se na id vyhodnocuje **při čtení plánu převodu** (`Areas\ValueReferences` volaná z `AreaDiffReader::read()`, instance na jedno čtení, dva dotazy na odkazovanou mapu — „zmapovat“ = cíl položky, „založit“ = živý řádek s původem položky), takže změna rozhodnutí v odkazované mapě je aktualizace řádku; čtečka zároveň hodnoty ořízne na sloupce, které tabulka má; co vyřešit nejde (`Areas\UnresolvedReference`: `missing` / `notInSnapshot` / `undecided` / `notConverted` / `notCreated` / `targetMissing` / `notFound` / `ambiguous`), je **nález** — skupiny `AreaDiffGroup::Unresolved` / `ChildUnresolved`, druh `AreaConvertFinding::UNRESOLVED`, text `ConvertTelling::unresolved()` / `unresolvedReason()`; řádek se nezapíše, existující zůstává a blokace konektoru má přednost; nález řeší rozhodnutí v **odkazované** mapě; detail položky mapy odkazy vypisuje ve skupině Založení ve zdroji dat; první uživatel Bankovní účty → Účty (účet v účetnictví z mapy účtů); **krok Položky** (D105, D106, `tasks/import-items.md`, § 6a): krok `items` po `chart` s oblastmi `units` (plnič `units`; vlastní jednotky zdroje mapou, viz D137 níže), `itemKinds` (plnič `itemKinds` + mapa typů položek zdroje; druh má kód `code` jako přirozený klíč a původ) a `items` (`references` na jednotky, druhy a účty; návrh „založit“ podle použití v období, bez kandidáta stejného kódu, duplicitní kód = `keyTaken`), náhled `items` (`ItemsPreview` — souhrn podle typu položky); **druhy „ze zdroje“ a výchozí druh typu položky** (D108, `tasks/item-kinds-default.md`): `ItemKindsProvisioner` má režim `ItemKindsRule` — `ds-upgrade` zakládá systémový druh jen typu položky bez druhu mimo koš (`ByType`), plnič `itemKinds` podle kódu (`ByCode`); zdroj dat systémový druh mít nemusí, proto ho kód nehledá přes `system_code`, ale ptá se `ItemKinds::defaultFor()` (živý systémový druh typu, jinak živý druh typu s nejnižším id — `KindResolver`, `AccountingItemMaterializer`, `ItemsForm`); `kind.code` formátu položky je kód druhu `code` (`modules/economy/items/tables/economy_items_kinds.md`, `docs/exchange-format-items.md` § 5); **vlastní jednotky zdroje** (D137–D139, `tasks/import-units.md`, § 6a): jednotka má přirozený klíč `code` (systémová = systémový kód, ostatním ho dá `UnitCodeGenerator` ze zkratky, doplnění `UnitCodeBackfill` v `ds-upgrade`; `modules/core/units/tables/core_units.md`) a původ záznamu; vlastnost oblasti plánu **`sourceMode: false`** = oblast má mapu, ale **nemá způsob „ze zdroje“** (jediné čtení `PlanArea::allowsSourceMode()`; pravidlo `AreaRuleException::NO_SOURCE_MODE`, návrh konektoru „ze zdroje“ je porušení `AreaModeSourceRules`, jen oblast s tabulkou, `fromSource` a plničem `standard` — `ConversionPlanRules`) — dnes Jednotky: výchozí jednotky doplní plnič `units` (`UnitsFill` dává klíče výchozích dat, „založit“ na kód výchozí jednotky je `keyTaken`), mapa nese jen jednotky zdroje bez protějšku mezi výchozími (pevný překlad shodných je věc konektoru) a žije ve způsobech „výchozí Shipardu“ (zmapovat, nepřevádět, „založit“) a „ručně“; oblast převedená dřív, než zdroj mapu dostal, jen čeká na rozhodnutí; oblasti Doklady a Smlouvy (Budovy) mají `units` v `references` a jednotku z mapy nese pokyn jako **id** — formát dokladu ho bere od #166 D60, formáty zakázky a smlouvy nově (`rows[].unit` text, nebo celé číslo = id aktivní jednotky; `PrescriptionRowImportChecks::resolveUnit()` / `unitOf()`); **krok Příprava dokladů** (D109, D110, D112, `tasks/import-docs-prep.md`, § 6a, § 8): krok `docsPrep` po `codebooks` a `persons` s oblastmi `numberSeries` (číselné řady dokladů — tabulka řad nese původ záznamu; „ze zdroje“ = řady s kódem, typem dokladu, kódem v čísle, vzorcem a restartem počítadla, návrh „založit“ podle použití v období, řada typu dokladu, který cíl nemá, je `createBlocked`; „výchozí Shipardu“ = plnič `numberSeries` nad `NumberSeriesProvisioner::plan()` / `provision()` — řada jen typu dokladu bez živé řady, staré řady se mapují na výchozí; řady vázané na pokladnu a sklad mimo rozsah) a `vatRegistrations` (přesunuté z kroku `setup`, `references: ["persons"]` — správce daně `tax_office_person` odkazem přes mapu osob, nerozhodnutá nebo nepřeváděná osoba je nález `unresolved`; Převzít úvodní nastavení ze zdroje registrace nepřebírá; registrace převedená před přesunem je `lockedToConvert` a další Převést správce daně doplní); zamčená oblast kroku drží zámky oblastí všech dřívějších kroků (odemyká se odzadu); `ds-upgrade` po skončení režimu převodu doplní řadu jen typu dokladu bez řady (otevřený bod: řada účetních dokladů majetku); **oblast záznamů a krok Doklady** (D111, D113–D119, `tasks/import-records.md`, § 6b): třetí druh oblasti plánu `records` (`PlanArea::isRecords()`, `format`, `references`, `skipWhenNotConverted`; bez mapy a rozhodování po záznamech, jen způsob „ze zdroje“) a krok `documents` po `docsPrep` a `items`; konektor dodává záznamy volitelným rozhraním `Connector\RecordSource` (`recordGroups()` včetně skupin „Nepřevádí se“ s důvodem, `recordKeys()`, `records()` → `SourceRecord` = pokyn výměnného formátu bez `source`, nebo `blocked` s důvodem; pravidla `RecordSourceRules`); **převodník v pokynu vyhodnocuje jen odkazy `{map, key}`** (`Areas\Records\RecordReferences` nad `ValueReferences::mapOutcomes()`; `"@klíč"` a `{ref: …}` jsou nativní reference formátu a řeší je aplikátor) — odkaz do volitelné oblasti, která se nepřevádí, je `null` (D115), odkaz do oblasti ze `skipWhenNotConverted` na položku „nepřevádět“ záznam přeskočí bez nálezu (D114), jinak nevyřešený odkaz = nález; `RecordResolver` doplní `source.kind/ref`, formát (`Records\Format\RecordFormat`, registr `RecordFormats`; doklady `DocumentRecordFormat`) dopočte pořadí čísla jen při shodě vzorce cílové řady (D111 — `docs.core` `Numbering\DocNumberFormula`, jinak číslo mimo vzorec) a vyhodnocený pokyn dostane otisk; **do cíle zapisuje jen `Records\RecordConverter`** — `DocumentApplier` v importním módu, každý záznam ve vlastní transakci, nový aplikátor po dávce 200 záznamů (paměť), převedený záznam se nepřepisuje ani nemaže (jiný otisk = `changed`, zmizelý = `gone`, D116; cesta je Přestavět z rozhodnutí), režim kontroly (Zkontrolovat) jde náhledem pokynu a cíl nemění; **výsledek po záznamech** v `imports_core_records` (mimo `keepOnReset`, jediný zápis `Records\RecordStore`, stavy `Records\RecordState` = cfgItem `imports.core.recordStates`; převedený záznam s nálezem = chyba účtování); běží jako úloha `records` (režimy `convert` / `check`, průběh počtem záznamů `Job::progress()`, akce `ConvertAreaAction` u oblasti záznamů a `CheckRecordsAction`, Převést vše ji zakládá po tabulkových oblastech, přestavba má fázi `records`); stav oblasti z výsledků (`Records\RecordsReader` → `RecordsRead`, `AreaState::ofRecords()` — Hotovo jen bez nálezu a bez záznamu k převodu, D119), rady `AreaAdvice` Zkontrolovat / Převést / Vyřešit nálezy, náhled `records` (`Ui\Preview\RecordsPreview`), záložka Nálezy v detailu oblasti a viewer **Doklady převodu** (`Ui\RecordsViewer`, `imports.core.records`); **krok Místa a oblast se stromem** (D121–D123, `tasks/import-places.md`, § 2, § 5, § 6a): krok `places` jen po `setup` (nic na něj nečeká) s oblastmi `placeKinds` (zdroj ji neplní, plnič `placeKinds` nad `PlaceKindsProvisioner::plan()` / `provision()` — typy míst v jazyce zdroje dat, `StandardContext::$dataSourceLanguage`) a `places` (volitelná, `references: ["placeKinds"]`, druh odkazem `@system_code:<typ>`); **oblast se stromem** = `treeColumn` v plánu (`PlanArea::$treeColumn`; jen oblast s tabulkou plněná ze zdroje, sloupec základní definice s `reference` na tutéž tabulku, nullable, ne přirozený klíč — `ConversionPlanRules`): ve sloupci stromu smí konektor odkazovat do **vlastní** mapy (`SourceReferenceRules`), odkaz na položku se schváleným „založit“ bez živého řádku je **čekající** (`Areas\PendingReference`, ne `notCreated`), `AreaDiff::compute()` ho dořeší do ustálení (nadřazená `create` = čeká dál, nadřazená s řádkem = id, nadřazená nevyřešená / blokovaná / konflikt = `parentNotCreated` celým podstromem, řetěz zpět do sebe = `cycle`; `AreaDiffItem::$treeParent`) a `AreaConverter` zapisuje v pořadí čisté `Areas\TreeOrder` — nadřazené před podřízenými (fáze obnova → založení → aktualizace, sourozenci `strnatcasecmp` nad klíčem, `9` před `10`), archivace od listů, při obnově jde sloupec stromu už s prvním přechodem stavu; co plán nepředvídá a odmítne až dokument cíle (archivace nadřazeného se živými podřízenými), je `failed` s vrácenou oblastí — řeší rozhodnutí celého podstromu; kód místa je pro převod klíč celé tabulky (druhé místo se stejným kódem = `keyTaken`); doplněk kvůli původu v detailu místa závisí na `base.places`; **kroky a formáty záznamů z modulů, vstupy založení** (D125–D127, `tasks/import-module-areas.md`, § 2, § 5, § 6, § 6a, § 6b): modul přidá do plánu krok polem `importPlanSteps` (cfgItem `core.imports.planSteps`, krok nese `module`; `ConversionPlan::fromConfig()` ho připojí ke krokům převodníku a pravidla běží nad složeným plánem, porušení jmenuje modul; konektory kroky nepřidávají) — **plán se proto bere z konfigurace zdroje dat, nikdy ze záložního souboru** (`MapRefresher` a služba rozsahu `ScopeSetup` ho mají povinný); mapa, záznamy a návrh způsobu konektoru pro oblast mimo plán zdroje dat (vypnutý modul) nejsou chyba — jediné pravidlo `Connector\PlanScope`, obnova je přeskočí se řádkem souhrnu (`RefreshResult::skippedLines()`) a `ConversionStatus` je nepočítá; rozhraní formátu oblasti záznamů je v `core.exchange` (`Records\RecordFormat` / `RecordOutcome` / `RecordFormatContext`) a formáty se registrují polem `importRecordFormats` (cfgItem `core.imports.recordFormats`, registr `Areas\Records\RecordFormats::fromConfig()` — instance, žádné `IDS`; formát dokladů registruje doplněk stejnou cestou); **vstupy založení** = sloupce cíle, které zdroj nemá a při „založit“ je doplní člověk: `MapDefinition::$createInputs` (`Connector\CreateInput`, pravidla `CreateInputRules` — enum s cfgItem nebo odkaz na tabulku z `references`, konektor sloupec vstupu dodat nesmí), sloupec `create_inputs` položky (rozhodnutí — obnova ho nemění, Nepřevádět a Zrušit rozhodnutí mažou, přežije přestavbu), **jediné místo** `Maps\CreateInputs` (uložení, kontrola `input_required` / `input_invalid` / `input_unknown`, převod na hodnoty založení — nevyplněný nepovinný vstup nullable sloupce je `null`), formulář položky je nese jako virtuální pole `_input_<sloupec>` (`MapEntryForm::virtualFields()`), schválení bez povinného vstupu odmítá `Maps\InputsMissing` a hromadná schválení položku přeskočí s počtem (`SkippedInputs`), „založit“ potřebuje definici mapy od konektoru (`create.noConnector`), `AreaDiffReader` vstupy přidá k hodnotám konektoru před výpočtem plánu (změna vstupu = aktualizace) a schválené „založit“ bez povinného vstupu je konflikt `inputMissing` a položka k rozhodnutí (`PendingEntries` — predikát i podmínka SQL s `MapStore::requiredCreateInputs()`); **oblast Pokladny, záznam založený v archivu a faktura hotově** (D141–D144, `tasks/import-cash-desks.md`, § 2, § 5, § 6a, § 6b): oblast `cashDesks` v kroku `codebooks` za bankovními účty (volitelná, `references: ["accounts"]`, pokladna má původ záznamu); hodnota konektoru smí nést **`SourceValue::$createArchived`** (sloupec položky `create_archived`; jen s `createValues`, tabulka mapy musí mít stav archivu — `Connector\SourceArchiveRules`, porušení je chyba obnovy map) — položka je pak **držená v archivu** (`AreaDiffItem::$archived`): bez řádku `create` (Převést založí V pořádku, aby běžely obsluhy tabulky, a hned přesune do archivu), řádek v archivu `update` / `unchanged`, živý řádek `archive` i se změnami hodnot, řádek v koši `restore` do archivu; `ValueReferences` u držené položky vyřeší odkaz i na řádek v archivu (`forTables()`); **řady vázané na pokladnu vznikají s pokladnou** (D143 — `CashDeskSeriesEventHandler`, `AreaConverter` potřebuje dispatcher událostí), původ nemají a oblast Číselné řady je nevidí; oblast Doklady odkazuje na pokladny a jmenuje je v nové vlastnosti oblasti záznamů **`requiredReferences`** (`PlanArea::$requiredReferences`, pravidla v `ConversionPlanRules`): odkaz do volitelné oblasti, která se nepřevádí, je u ní nevyřešený odkaz, ne `null` (`RecordReferences`) — faktura hotově (`payment.method: cash` + `cashDesk: {map, key}`) bez pokladny nevznikne; faktura vydaná chce vlastní bankovní účet i při hotovosti; testovací konektor `WithCashDesks`; **cíl, který neexistuje** (#195 D151–D155, `tasks/import-map-target-missing.md`, § 5, § 6a, § 7): schválené „zmapovat“ na záznam, který v cílové tabulce není — jediné pravidlo v SQL `Maps\TargetTables::targetMissingCondition()` (totéž co `refProblem()` a `ReferenceResolver`: koš ne, archiv ano, dva řádky s klíčem = neexistuje), nález plánu `AreaDiffGroup::TargetMissing` (`AreaDiffReader` ho čte týmž dotazem na položky, ruční způsob `targetMissingCount()`), odemčená oblast `toDecide` ve všech způsobech s mapou, zamčená `lockedToConvert` — **nejdřív Převést, pak rozhodovat** (`AreaStatus::targetMissingToDecide()` jen bez operací a s doplněnými výchozími daty; `PlanStatus::lockedToConvert()` oblasti držené jen tímto nálezem nepočítá), rada `AreaAdvice::TargetMissing` → akce **Položky bez cíle** (viewer položek s filtrem `targetMissing`) a `TargetMissingLocked` → Odemknout; obnova map vrací schválené „stejný kód“ bez cíle k rozhodnutí (`ProposalRules::isStaleSameCode()`, `MapStore::targetMissingIds()`, souhrn `revertedSameCode`) kromě zamčené oblasti, způsobu výchozí Shipardu, rozhodnutí z prvního roku a fáze `maps` přestavby (`MapRefresher::refresh(…, revertStaleSameCode: false)`); viewer Položky map má filtr, štítek řádku a odznak detailu „Cíl neexistuje“ (`MapEntriesViewer::withTargetLabels()`, jeden dotaz na cílovou tabulku a stránku); **druhy dokladů a pravidla účtování** (#185 D157, D159–D161, `tasks/import-accounting-rules.md`, § 6a): závislá tabulka oblasti smí jmenovat moduly (`children[].requiresModules` — bez nich ji `visibleFor()` vypustí i se sloupci náhledu, oblast si ji pamatuje v `PlanArea::$hiddenChildren` a obnova map její řádky zahodí přes `Connector\PlanScope`), pravidla účtování (`economy_accounting_rules`, jen s `economy.accounting`) jsou závislé záznamy oblastí Druhy položek a nové volitelné oblasti **Druhy dokladů** (`docKinds`, první v kroku Příprava dokladů) — jen u druhu, který převod zakládá, cíl z mapy účtů, zápis cestou `AccountingRuleDocument` (povahu účtu převod neodvozuje, posílá ji konektor); řady (`doc_kind`) a doklady (`kind`) berou druh z mapy druhů; **odkaz do volitelné oblasti, která se nepřevádí, je prázdná hodnota** i v oblasti s tabulkou — jediné místo `ValueReferences::emptiesValue()` (výjimka sloupec stromu do vlastní mapy); sloupec náhledu `list` nad referencí ukazuje odkazovaný záznam; **rozsah převodu** (#225 D2–D8, `tasks/import-scope-rules.md`, § 3, § 4, § 5, § 6a → Rozsah převodu): oblast plánu má roli klíčem `scope` (`Areas\Scope\AreaScope` — volba `choice` / doplněk `extraOf` / vždy `always` / bez klíče **podklad**, `with` = co potřebuje a na co neodkazuje) a **co oblast potřebuje, říká jen `ScopeResolver::needs()`** (`with` + odkazy, které nesmějí zůstat prázdné) — čte ho výpočet rozsahu z voleb (`resolve()` → `ScopePlan` s důvody) i pravidlo způsobu „nepřevádí se“ (`neededBy()` nad skutečnými způsoby: nepřevádět jde oblast `optional` nebo taková, kterou nepotřebuje žádná převáděná oblast, nikdy `always`; `optional` znamená už jen „odkaz do oblasti smí zůstat prázdný“); oblast, která se nepřevádí, je **hotová bez zámku** a krok Osoby čeká jen na Úvodní nastavení; zdroj nese `scope` a `usage_from` (čte jen `Scope\SourceScope`, `scope = NULL` = celý plán jako dřív) a má **dvě období** — `ImportPeriod::ofRecords()` (doklady, první rok) a `ofUsage()` (statistika a návrhy map: od kdy jsou osoby a položky používané; `$period->from` není první převáděný rok); položka mapy má **odvozenou potřebu `need`** (0 / 1 / 2 — jediný výpočet a zápis `Maps\NeededEntries`, na rozhodnutí čeká jen 2, nikdy se podle ní nemaže ani nemění rozhodnutí); návrh **podle předpony klíče** `proposeByPrefix` (`Maps\PrefixProposals`, navrhovatel `samePrefix` — jediný účet pod syntetikou, jen kde se „založit“ nenavrhuje); **odkaz, který smí zůstat prázdný** `emptyReferences: {to, unless}` (`Areas\EmptyReferences` — bez Dokladů se položka převede bez účtu: sloupec se vynechá, ne vynuluje, vyplněný se nepřepisuje, závislý řádek se nezakládá); **rozsah zapisuje jen `Scope\ScopeSetup`** (`plan()` / `apply()` → `ScopeChange`: rozsah a období, způsoby oblastí proti cílovému stavu všech najednou, obnova map; mimo režim převodu odmítne změnu, která by nechala oblast s daty z jiného způsobu) — volá ho `shpd-ds import-scope` a průvodce v aplikaci; **průvodce Co chci převést a výběr v řádku** (#225 D1, D2, D9, `tasks/import-scope-wizard.md`, § 7): akce zdroje `scope` (`Actions\ScopeAction`, **živý dialog** — popis v detailu je jen zástupný `deferred`) nahradila dialog Úvodní nastavení; co dialog ukáže, počítá z rozepsaných hodnot jen `Areas\Scope\ScopeWizard` → `ScopeWizardView` (volby a doplňky z plánu s `description` / `preselected`, vynucená volba zakázaná s důvodem, podklady, obě období, změna z `ScopeSetup::plan()`; ze surové vrstvy čte jen roky zdroje), odeslání `ScopeSetup::apply()` a změna, která něco zahodí, chce potvrzení s otiskem změny; Další krok bez rozsahu a prvního roku radí průvodce (`SourceScope::isSet()` — zdroj rozpracovaný před #225 jde dokončit bez něj) a po dokončení píše „Převod je hotový“; **stránka podle rozsahu** — co vynechá, říká jen `Ui\Page\PageScope` (oblast mimo rozsah, která se nepřevádí; krok jen z nich se nekreslí, karty se číslují bez mezer), poslední karta **Mimo rozsah** s akcí Přidat do převodu; **výběr cíle položky mapy v řádku** — vlastnost oblasti `targetChoice` (`true` | `{label}`, jen oblast s mapou, jejíž cílová tabulka má lookup), pravidlo sdílené seznamem a akcí `Maps\TargetChoices`, akce `chooseTarget` → `EntryDecisions::mapTo()` (id z lookupu → reference `@klíč`, položka rovnou schválená), sloupec „Použito v“ `need_count` (počítá `NeededEntries` s potřebou), filtr Potřeba a odkaz **Rozhodnout účty** ze stránky; **karta Doplnit účty položek** (`Ui\Page\ItemAccountsCard` — účetní položky bez účtu s účtem ve starém systému a výběrem účtu; **není krok plánu**, Další krok ani Ostrý provoz ji nečtou, hotový převod jen řekne, u kolika účet zbývá; účet doplněný na kartě nepřežije Přestavět z rozhodnutí, výběr v mapě účtů ano); **opravy po prokliku rozsahu** (#225 D12, D14, D15, `tasks/import-scope-fixes.md`, § 5, § 6, § 6a, § 7): **„čeká na to převod?“** (`need = 2`, `PendingEntries::isPending()` / `condition()` — stav oblasti) × **„má se to nabídnout?“** (`need > 0`, `isOffered()` / `offeredCondition()`, `MapCounts::$offeredUnmapped` — Rozhodnout účty a filtr Potřeba) se nezaměňují; mapa podkladu, na který odkazuje převáděná oblast záznamů, je potřebná jen v položkách **použitých v období** (má-li statistiku — `NeededEntries` bere konektory povinně); **`scope_added`** na zdroji = oblasti přidané změnou rozsahu, které ještě nejsou hotové (zapisuje `ScopeSetup::apply()`, odebírá Hotovo, čte jen `Overview\ScopeAdded` — jedna hláška stránky místo hlášek o snímku; na převod vliv nemá); **Odemknout i s navazujícími** (`AreaLocks::unlock(…, withDependents: true)` — jedna transakce, obrácené pořadí plánu); **řešení konfliktu klíče**: klíč od člověka `create_key` položky mapy (rozhodnutí — obnova map ho nemění, přežije přestavbu, maže ho každé jiné rozhodnutí) dosazuje do hodnot založení **jen `AreaDiffReader::read()`**, konflikty říká plán mapy přes `Maps\KeyConflicts` (žádné vlastní pravidlo), akce záznamu `resolveConflict` (`Actions\ResolveConflictAction`: jiný klíč `EntryDecisions::renameKey()` jen s volným klíčem a jen v oblasti bez `renameKey: false` — Účty a Fiskální roky ho zakazují —, sloučit = `mapTo()`, nepřevádět = `skip()`); stav oblasti **`conflict`** = odemčená oblast, kde Převést nemá co zapsat a zbývají jen konflikty položek mapy (`AreaDiff::onlyConflicts()`, jediné místo pravidla `AreaStatus::conflictsToResolve()`; rada `ResolveConflicts` → akce **Konflikty (N)** se skrytým filtrem `conflict` Položek map, zamčená `ResolveConflictsLocked` → Odemknout); návrh **`filledIn`** („Doplněno u položek“, `Maps\FilledInProposals`): jakmile `emptyReferences` přestane platit, navrhne se starému účtu hodnota, kterou mají živé řádky odkazujících položek vyplněnou stejnou — pořadí nepoužito → stejný kód → doplněno → předpona → založit, různé hodnoty = bez návrhu); **rozhodování se záložkami** (#225 D10, D11, D13, D16–D18, `tasks/import-decisions-ui.md`, § 5, § 6, § 6a, § 7): seznam Položky map má **záložky nad seznamem** podle toho, co s položkou udělat (Konflikty / S návrhem / K výběru / Vybrané / Nepřevádí se / Ostatní) — **do které záložky položka patří, říká jen `Maps\EntryTabs`** (predikát, podmínka dotazu i počty jedním dotazem; konflikt jen `keyTaken` z `KeyConflicts::ofMap()` a jen s jednou zvolenou mapou), filtry Potřeba / Stav / K rozhodnutí a skrytý Konflikt i sloupec Akce zanikly, odkazy ze stránky nesou `target.tab`, názvy sloupců dává plán (`entryColumns`); **Schválit návrhy (N)** = `Actions\ApproveProposedAction` pod třemi id (oblast / mapa / zdroj), schválí přesně záložku „S návrhem“ a potvrzení říká po druzích návrhu, co se stane; rady `AreaAdvice::ApproveProposals` → `Choose` jdou před Převést i Hotovo a u položek, na které převod nečeká, dává `besides()` vedlejší tlačítko (Převést / Hotovo i bez nich); **sloučené cíle** `Maps\MergedTargets` (vlastnost oblasti `warnMerge`, věta v plánu; akce položky pro celou skupinu `splitMerged` → `EntryDecisions::create()` a `keepMerged` → sloupec mapy `merge_ok`; jen upozornění, Hotovo na něm nestojí); návrh **`sameType`** („Druh téhož typu“, `Maps\ColumnProposals`, vlastnost `proposeByColumn: {column, filled}` — jediný výchozí záznam se stejnou hodnotou sloupce, jen kde se „založit“ nenavrhuje; pořadí nepoužito → stejný kód → doplněno → téhož typu → předpona → založit); **co Převést změní** říká jen `Ui\Page\AreaChanges` (věta řádku oblasti, **Převést změny (N)** a potvrzení akce Převést; jmenuje sloupce, nikdy hodnoty; vedle toho Ukázat rozdíly), řádek oblasti má štítky „Konflikt (N)“ / „Potřebuje dorozhodnout“ / „Nové“ a hotová oblast s novými hodnotami akci Odemknout a rozhodnout; řešení konfliktu je **živý dialog** (volby řádky s větou, tlačítko podle volby, odkaz s náhledem záznamu, který kód drží; tlačítko Vyřešit v řádku záložky Konflikty); vlastnost `modeHint` = věta pod volbou podkladu v průvodci; **opravy po prokliku rozhodování** (#225 D19–D22, `tasks/import-decisions-fixes.md`, § 6, § 6a, § 7): invariant **`toConvert` = Převést má co zapsat** — bez zápisů je odemčená oblast s konfliktem kódu `conflict` (i vedle jiných nálezů) a s jinými nálezy nový stav **`findings`** „Nejde převést“ (blokace, nevyřešený odkaz, zmizelý závislý záznam, `keyChanged` / `noValues` / `inputMissing`, konflikt parametru, nedoplnitelná výchozí data; i oblast `settings` a způsob výchozí Shipardu); počty jen v `AreaStatus` (`conflicts()` / `conflictsToResolve()` / `stuckFindings()` / `findingsToShow()`), rady `AreaAdvice::ShowFindings(Locked)` → **Ukázat, co nejde převést (N)** (plán převodu oblasti, řádek nálezu je odkaz na položku mapy) nebo Odemknout, vedle Převést vedlejší **Vyřešit konflikt (N)**, věta řádku `Ui\Page\AreaFindings`; pravidlo „odemčená nehotová oblast otevřeného kroku má vždy hlavní tlačítko“ hlídá `AreaButtonInvariantTest`; důvod nevyřešeného odkazu jmenuje popisek hodnoty a obě cesty (`ConvertTelling::unresolvedWay()`); vlastnosti oblasti plánu **`warnLostChildren`** (potvrzení Schválit návrhy řekne, kolik „zmapovat“ zahodí závislé záznamy — `Areas\LostChildrenWarning`, `MapStore::proposedMapsWithChildren()`), **`entryNoun`** (jak rady jmenují, co se rozhoduje — „14 účtů“; `Areas\EntryNoun`, na stránce jen `Ui\Page\EntryNouns`) a **`chooseHint`** (věta záložky K výběru podle potřeby, `MapEntriesViewer::chooseHint()`); oblast `settings` s jedním parametrem se jmenuje po něm s hodnotou i před převodem; **kdo hodnotu používá, říká jen `Maps\EntryUsage`** (`need_count` + použití v dokladech jen při převáděné oblasti záznamů, která na oblast odkazuje; `need = 1` → „Převedou se bez ní.“) — potvrzení akce Nepřevádět, věta u volby Nepřevádět v okně konfliktu a sloupec Použito u |
| `docs/mail/outbound.md` | Odchozí pošta — **modul jádra `core.mailOutbound`** (závislost jen `core.system`; má ho i zdroj dat hostingu `install.hosting` — pozvánky a obnova hesla; tabulky, viewer, upozornění a klíč nastavení si nechaly jména `core_mail_*` / `core.mail.*` / `mail.*`, kód služby žije v `src/Core/Mail/`; fronta, log a odesílatelé jsou `adminOnly` — ne-správci je čte jen služba, `GET /_mail/sender-addresses` vrací adresy každému přihlášenému), fronta (`core_mail_outbox` + log), per-sender SMTP transporty, relay konfigurace `mail.relay`, `MailOutboxService`/`TransportResolver`, víc příjemců a kopie (`AddressList`), odesílatel záznamu (`SenderResolver`, `recordSenderProviders`, povolené adresy), posluchač výsledku transportu (`OutboxOriginListener` — modul ho deklaruje polem `mailOutboxListeners` `{prefix, class}`, třída v namespace modulu s konstruktorem `(DataSourceConnection $db)`, `MailServiceFactory` registruje posluchače aktivních modulů přes `Core\Mail\OutboxListeners` a přílohy zprávy dává jen se zapnutým `core.attachments`; původce zprávy ve sloupcích `origin_module` + `origin_ref` — ne `source_*`, #185 D70), **pojistka odchozí pošty** (`mail.safety` v server.json — `MailSafetyConfig`, `MailSafetyGuard`: redirect / allowlist / drop / off, fail-closed výchozí stavy, stopa `safety_action` + `[TEST]`, `doctor`, `/_app/info`, štítek „Pojistka pošty“ ve stavovém řádku a `MailSafetyNotice` v dialogu Odeslat; #95; **pojistka zdroje dat** — #191 D32, D33, `tasks/conversion-outbound-safety.md`: sekce `mail.safety` i v `main.json`, zdroj dat smí pojistku serveru jen zpřísnit, výslednou počítá jen `MailSafetyConfig::forDataSource()` — server ne-`off` → server, jinak sekce zdroje dat (`off` = jako chybějící, neplatná = `drop`), jinak režim převodu = `drop`, jinak `off`; sekci zapisuje jen `shpd-ds ds-mail-safety`); **pojistka platí při odeslání, ne při zařazení** — fronta, která přečká konec režimu převodu, by odešla ven, proto ji přechod do ostrého provozu vyřídí ještě pod pojistkou převodu `MailOutboxService::settleQueue()` (každá čekající, zaseknutá i selhaná zpráva jeden pokus bez ohledu na termín a limit; pod `drop` se při tom nesestavuje, běžný pokus sestavuje vždy), #56 D13), **jednorázový obsah zprávy** (#220 D5, D9: `OutboundMessage::$transientBody` → sloupec `transient_body`; při přechodu do `sent` — i přesměrováno a zachyceno — fronta ve stejném `UPDATE` nahradí `body_text` a smaže `body_html`, neodeslaná zpráva tělo drží; pravidlo jen v `Core\Mail\TransientBody`, řádky z doby před příznakem uklízí provisioner `TransientBodyProvisioner` při `ds-upgrade`; zpráva s jednorázovým odkazem příznak nastavuje vždy), `enqueue()` + `sendNow()` pro zprávu zařazovanou ve vlastní transakci, cron worker, password endpoint, runbook |
| `docs/overview.md` | **Přehled firmy** — obrazovka „jak na tom firma je" (#120 D1–D19): registrace `overviewBlocks` v `module.jsonc` → cfgItem `core.overview.blocks`, sekce `core.overview.sections` (`core.system`), `src/Core/Overview/` (`OverviewBlock`, `OverviewContext`, `OverviewItem` / `OverviewMessage` / `OverviewBlockResult`, `OverviewBlockRegistry`, `OverviewCollector` s izolací per blok), `GET /_ui/overview` jen pro adminy (401 / 403 v `OverviewController`, read-only Allow), bloky banka (`BankBalancesBlock`, práh 35 dní) / pokladna (`CashBalancesBlock`, `JournalAccountBalance`) / pohledávky a závazky (`ReceivablesBlock`, `PayablesBlock` nad `CaseTotals` — jeden výpočet s patičkou vieweru případů, filtry `currency` / `dueWithin`) / DPH (`VatBlock`, `VatPeriodSelector`, `VatPositionReader`, termín `FilingDeadlines` → `CzFilingDeadlineRule` + `world.cz` `CzechHolidays`) / výsledek (`ProfitLossBlock`, klíče řádků `result` / `costs` / `revenues`), pojistka počátečních stavů `OpeningSequenceStatus`, texty `*.overviewTexts` (`FeedTexts`), panel `companyOverview` + `CompanyOverview.svelte`, `formatMoney`, jak přidat blok, odchylky od zadání |
| `docs/mini-apps.md` | **Miniaplikace** — rozhraní na celou obrazovku mimo hlavní aplikaci (#184 D1–D6, U1–U9, `tasks/mini-apps-core.md`): id jedno slovo jedinečné napříč moduly a adresa `/app/<id>/` (rezervovaná `assets`, `icons`; tvar jen `MiniAppDeclaration::isValidId()`), deklarace `miniApps` v `module.jsonc` → cfgItem `core.miniApps` (shoda id dvou modulů = chyba kompilace), pravidla nad stromem `MiniAppRules`, vlastní endpointy — třída `Core\MiniApp\MiniAppApi` (`operations()` + `run()`, chyba vstupu `MiniAppInputException`) a jeden endpoint `GET\|POST /_ui/mini-apps/{id}/op/{operace}` (`MiniAppsController`, izolace `MiniAppRunner` → 500 `MINI_APP_FAILED`; čtení a zápis jsou dvě akce routeru, `ReadOnlyPolicy` povoluje jen `index` a `read`), seznam `GET /_ui/mini-apps`, položka navigace `miniApp` (otevírá nové okno); frontend — adresa `utils/miniAppRoute.js` + `miniApps/route.js`, hostitel `components/miniApps/MiniAppHost.svelte` místo `AppShell` (lišta, přepínač, uživatel, stavový řádek jen k přečtení), přihlášení přes OIDC s `return_to` `?app=<id>`, registr komponent `frontend/src/miniApps/index.js` a rozdělení buildu hlídané `miniAppImports.test.mjs` (§ 6–8), jak přidat miniaplikaci (§ 9); **vzor Kasa** — první skutečná miniaplikace (#222, § 10): třída endpointů jen rozděluje operace, zápis s UUID a revizí smí přijít dvakrát, logika obrazovky jako čisté funkce mimo komponenty, `deviceId` z mostu je nápověda, rozložení podle změřené plochy; co zatím není v § 11. Přečti před přidáním miniaplikace |
| `modules/economy/salesRegistration/docs/sales-registration.md` | **Evidence tržeb** — doplněk `economy.salesRegistration` (#171, EET 2.0; fáze 1 `tasks/sales-registration-phase1.md`): typ evidence = data země `world.cz.salesRegistrationTypes` (`cz.eet2`) × třída engine z `economy.salesRegistration.engines`, jediné čtení `SalesRegistrationTypes` (země = první část id typu); tabulky `economy_sales_registration_registrations` / `_units` (typ `varchar` hlídaný dokumentem, `taxpayer_id` a `cert_*` systémové, bez `exchangeKey`, unikátní (typ, poplatník) jen mezi živými registracemi); certifikát — akce `uploadCertificate` (`Pkcs12Importer`, záložní `openssl pkcs12 -legacy` s heslem jen na stdin, klíč `encrypted_text`), dočasné soubory klíče `KeyFiles` v privátním `tmp/` zdroje dat; **pojistka serveru** `salesRegistration.safety.mode` v `server.json` (off / playground / drop, fail-closed) a jediné rozhodnutí o trase `MessageRouteResolver` (pojistka × režim registrace → prostředí, identita, ověření); **zdroj dat v režimu převodu neposílá nic** (`MessageRoute::DROP_CONVERSION` — před pojistkou serveru i režimem registrace, zahozená tržba je konečná a Odeslat znovu ji nenabízí, #191 D34); sdílená testovací identita `resources/playground/` (test platnosti padá 30 dní před koncem); kontrakt `SalesRegistrationEngine` + `Eet2Engine` nad pinovanou knihovnou `ondrejnov/eet`, `SalesRegistrationSender`, akce `verifyConnection`; upozornění `economy.salesregistration.cert_*`; texty mimo viewer a formulář přes `Texts` (katalog `economy.salesRegistration.texts`, fallback hlídá `SalesRegistrationTextsTest`); živý test `SHIPARD_EET_PLAYGROUND=1`; chybějící body rozšíření v § 8; **fáze 2** (`tasks/sales-registration-phase2.md`, D4–D8, D13, D18–D25, U5–U12, § 10–16): tabulky tržeb a pokusů `economy_sales_registration_sales` / `_attempts` (`systemManaged`, data tržby se po vzniku nemění), evidenční jednotka na číselné řadě (extension `sales_registration_unit` + první skutečné `formTabs` `Series\SeriesUnitFormTab`, kód řady = `id_pokl` hlídá `SeriesUnitHandler`), pravidla `rules` / `timeZone` / maska `amount` v datech typu (`SaleRule`), čisté vyhodnocení dokladu `Evaluation\DocSaleEvaluator` (spadá / nespadá / nejde založit; registrace podle země registrace DPH a platnosti k času tržby, D8d, import podle sloupce hlavičky `imported`, doklad s tržbou zůstává u její registrace), rozdílové zasílání `Sales\SaleSync` pod `GET_LOCK` dokladu + unikátní (doklad, pořadí), handler `DocsHeadsSalesHandler` (stav 40 / 30 → tržba, zákaz koše v `beforeSave`), fronta `Queue\SaleQueue` nad `SaleStore` (zámek odesílatele, pokus před odesláním, stavy podle `SaleOutcome`, backoff 1 min → 1 h bez konce, jistič 60 s, obnova `sending`; handler posílá hned jen mimo transakci — z applieru to nechá cronu), záchranná síť `ReconcileScanner`, agenda `SalesViewer` v sekci Prodej, akce `resend`, upozornění `economy.salesregistration.sale_*` a `doc_unregistrable`; **fáze 3** (`tasks/sales-registration-phase3.md`, D8b–D8d, D13, U13–U25, § 17–18): **Kontaktní platba** — sloupce hlavičky dokladu `contact_payment` / `contact_payment_at` (čas v zóně místa tržby, převod jen `ContactPayment\PaymentTime`) / systémový `contact_payment_changed_at` (extension `docs_core_heads`), kde se příznak nabízí = data typu `contactPayment` čtená jen přes `ContactPaymentPolicy`, vyhodnocení k času platby (`DocEvaluation::$source`), kontroly při uložení `ContactPaymentSaveHandler`, záložka formuláře `ContactPaymentFormTab`, akce záznamu `contactPayment` / `cancelContactPayment` nad `ContactPaymentService` (podmíněný zápis bez přechodu stavu, `Sales\ImmediateSend` sdílený s handlerem), varování D8c `CashPaymentLookup`, čas tržby na jednom místě `SaleSync::saleTime()` a okno záchranné sítě i podle změny příznaku; **evidence na dokladu** — `Docs\DocSalesDetailExtension` (záložka s vyhodnocením a tržbami, štítek = nejhorší stav tržeb `SaleState::worst()`), `Docs\DocSalesRowDecorator` (štítek „EET“, jeden dotaz na stránku), důvody slovy `Evaluation\ReasonTexts`; zdroj dat bez doplňku se nemění (`DocumentsWithoutAddonTest`) |
| `docs/mail/sent.md` | **Odeslaná pošta** — evidence odeslaných zpráv nad libovolnou tabulkou (`core_mail_sent_messages`, #90 D40–D45): pevný obsah (read-only stavy, `systemManaged`, `SentMessageDocument`, strážce příloh), stavy 40 / 70 / 90, `SentMessageTransport`, propsání výsledku z fronty vč. štítku pojistky (`safety_action`, #95), Odeslat znovu, agenda a formulář zprávy, bezpečnost testování; **import** (`POST /_mail/sent/import`, #104 — `SentMessageImportService`, původ zprávy blokem `source: {kind, ref}` → `source_kind` + `source_ref` s unikátním `idx_source` (#185 D70), `send_trigger = import`, stav `unknown`, 409 `IMPORTED`) |

## Architektura — rychlý přehled

```
src/
├── Command/                    # CLI příkazy jádra (Symfony Console); příkazy, které patří
│   │                           # jen modulu, žijí v modules/…/src/Command/ a registrují
│   │                           # se přes `commands` / `serverCommands` v module.jsonc (#172)
│   ├── Server/                 # shpd-server: ds-create, ds-delete, server-init, next-table-id
│   └── DataSource/             # shpd-ds: ds-upgrade
├── Core/
│   ├── Config/                 # ServerConfig, DataSourceConfig, DataClass (free / realCopy), ConfigCompiler, ConfigRuntime
│   ├── Database/               # TableDefinition, ColumnDefinition, IndexDefinition,
│   │                           # ExtensionDefinition, TableMerger, SchemaComparator,
│   │                           # SchemaValidator, SqlGenerator, DatabaseManager
│   ├── Document/               # Document, DefaultDocument, TableGateway, DocumentRegistry,
│   │                           # ValidationResult, ValidationError, DocumentResult
│   ├── I18n/                   # LocalizedFieldResolver, ConfigLocalizer
│   ├── Module/                 # ModuleDefinition, ModuleLoader, ModuleResolver
│   ├── Numbering/              # NumberPattern, NumberContext, SequenceStorage, SequenceCounter
│   │                           # (společný engine čísel řad — doklady, zakázky; #110 D17)
│   └── Utils/                  # JsoncParser, IdGenerator
modules/{skupina}/{modul}/src/  # Document třídy modulů (PersonDocument, IssuedInvoiceDocument...)
                                # src/Command/ = CLI příkazy modulu
                                # Skupiny: core, base, economy, docs, tasks, world, install;
                                # `dev` = vývojářské doplňky — jen s povolením politiky serveru
```

Závislosti tečou shora dolů: Command → Document → Module/Config/Database → I18n/Utils.

## Klíčové konvence

### Tasky a jejich stav

Zadání žijí v `tasks/`, každé má hned za nadpisem H1 řádek `**Stav:**`
(`hotovo` / `částečně` / `naplánováno` / `zrušeno`). Tento řádek je **zdroj pravdy**
o stavu — generuje se z něj souhrn nedokončených tasků v `tasks/README.md`.

**Poslední krok každé implementace je aktualizace `**Stav:**` v příslušném
tasku — ve stejném commitu jako kód.** Poté:

```bash
python3 scripts/tasks-index.py
```

Pre-commit hook ověří, že souhrn odpovídá hlavičkám. Rozpor hlavičky **s kódem** ale
neuhlídá žádný skript — jen tento návyk. Audit v srpnu 2026 našel osm tasků,
které tvrdily „k implementaci“ u věcí dávno v kódu.

Než začneš nový task: ověř v `docs/roadmap.md`, do kterého milníku patří. Otevřená
položka z M0 (věcná správnost) má přednost před vším ostatním.

Podrobnosti: `tasks/README.md` → Hlavička se stavem.

### Odeslání práce (push, pull request, merge)

O odeslání práce **vždy rozhoduje člověk**. `git push`, `gh pr create`
a `gh pr merge` spouštěj **jen na výslovný pokyn v dané konverzaci** — nikdy
z vlastní iniciativy ani „na závěr tasku“; pokyn platí pro ten jeden případ.
Bez pokynu připrav commity a popis PR do souboru. V Claude Code si tyto
příkazy vyžádají potvrzení v každém režimu (`.claude/settings.json`,
`permissions.ask`) — piš je v běžném tvaru, dotaz neobcházej. Viz
`docs/ai-workflow.md` §3 a `docs/dev/claude-code-intro.md` kapitola 8.

### Uživatelská dokumentace (`help/`)

`help/` odpovídá na otázku **„jak to udělám“**, `docs/` na **„jak je to
udělané“**. Do `help/` nepatří názvy tříd, tabulek, endpointů ani hodnoty
`docState` — uživatel pracuje se stavem **V pořádku**, ne s `docState=40`.

Čte to člověk na GitHubu **i** vnitřní AI asistent, proto:

- Názvy sekcí, tlačítek a stavů **ověř ve zdroji** popisků (`module.jsonc`
  `name:cs`, `frontend/src/i18n/cs.js`), neodhaduj je.
- Co nefunguje, patří do `help/co-dnes-nejde.md`. Bez toho si asistent
  chybějící funkci vymyslí.
- Uživatelská stránka se aktualizuje **ve stejném commitu** jako změna
  funkce, kterou popisuje. Poté `python3 scripts/help-index.py`
  (pre-commit hook ověřuje rozcestník i metadata stránek).
- Stránka, která popisuje jen funkci doplňku (nebo jiného modulu mimo
  `install.base`), nese hlavičku `modules: [<id modulu>]`. Asistent ji
  najde ve všech zdrojích dat a bez aktivního modulu ji označí poznámkou
  (`HelpModuleScope`, #178 D13) — neskrývá se, návod na zapnutí doplňku
  proto patří přímo na ni.

Formát hlavičky stránky a šablona: `docs/help-authoring.md`.

### Konfigurace na serveru
- Server config: `/etc/shipard/server.json` (`root:<uživatel Shipardu>`
  0640; za běhu ho zapisuje jen `ServerConfigFile` pod rootem, #201). **Sekce patří
  tam, kde žije kód, který ji čte** (#172 D7, D10,
  `tasks/module-server-config.md`): co čte jádro, má getter v `ServerConfig`
  (klíče `ServerConfig::CORE_KEYS`); co čte jen modul, modul deklaruje
  polem `serverConfig` v `module.jsonc` (`{key, class}`, klíč = cesta
  s tečkami) a načte třída modulu s rozhraním `ServerConfigSection` přes
  `ServerConfig::getSection()` — výchozí hodnoty a chyby jsou věc třídy,
  výjimka padá až při čtení sekce. Nový getter pro sekci modulu do
  `ServerConfig` nepatří. Kolize cest a klíče jádra hlídá
  `ModuleServerConfigRules` nad stromem. Dnes: `exchangeRates`
  (`economy.exchangeRates`), `registry.persons` (`base.persons`),
  `ai.analysis` (`core.mail`), `salesRegistration` (doplněk
  `economy.salesRegistration` — pojistka evidence tržeb). Viz
  `docs/modules.md` kap. 5
- Data sources: `/opt/shipard/data-sources/{id}/config/main.json` (práva 0600)
  — **bez tajemství** (#126 D1–D5): heslo k databázi, heslo relay pošty
  a `clientSecret` OIDC providerů žijí v `secrets/` jako `db.password`,
  `mail-relay.password`, `oidc-<id>.client-secret` (líné čtení
  `DataSourceSecrets`, zápis jen `SecretsFileWriter`, ruční zadání
  `shpd-ds ds-secret`; krok 0 `ds-upgrade` je z `main.json` přesune).
  Hodnota, která v `main.json` zůstala (obnova starší zálohy), se **ignoruje**
  a `doctor` ji hlásí chybou (B2). Nové tajemství = nový soubor v `secrets/`,
  nikdy klíč v `main.json`. **Jak `ds-upgrade` zachází s výchozími daty**,
  říká jen `DataSourceConfig::provisioningMode()` (#185 D65): `standard`,
  `legacyImport` (`skipProvisioning` — import 1:1) a `conversion` (režim
  převodu — jen schéma a systémové věci, zdroj dat jde resetovat i na
  produkci). **Režim zdroje dat** (#56 D11, `docs/ds-mode.md`): jeden klíč
  `operatingMode` (`trial` / `conversion`, chybí = ostrý) čte jen
  `DataSourceConfig::operatingMode()` a zapisuje jen
  `MainConfigPatcher::withOperatingMode()` (`ds-create`, `shpd-ds ds-mode`);
  neplatná hodnota = ostrý režim a chyba v `doctor`. `ds-reset` na produkci
  projde jen ve zkušebním režimu a v převodu a drží zámek zdroje dat od
  kontroly režimu po konec `ds-upgrade`; `enableReset` se už nečte.
  `dataset-seed` má na produkci stejnou pojistku a ověřuje ji pod zámkem
  dřív, než cokoli zapíše — i s `--no-reset` (#56 D13, U20). **Do ostrého
  provozu vede jen `shpd-ds ds-mode live`** (služba
  `Core\DataSource\GoLive`, `docs/ds-mode.md` § 5) — režim se ručním
  odebráním klíče nekončí: fronty pošty a tržeb z doby převodu by po
  zapnutí cronu odešly ven.
  **Sekce modulu** v `main.json` (klíč
  nejvyšší úrovně, `[a-z][a-zA-Z0-9]*`) čte jen třída modulu přes
  `DataSourceConfig::section()` — jádro ji nevykládá a klíče jádra
  (`DataSourceConfig::CORE_KEYS`) tudy číst nejde; zapisuje ji příkaz modulu
  přes `MainConfigFile::patch()`. Dnes `importSources` doplňku importu
  (`docs/modules.md` §9). **Zdroj dat v režimu převodu neposílá nic ven**
  (#191 D32–D34): odchozí pošta je `drop`, dokud zdroj dat nemá vlastní
  sekci `mail.safety` (jen `shpd-ds ds-mail-safety`; zdroj dat pojistku
  serveru smí jen zpřísnit — `MailSafetyConfig::forDataSource()`),
  a evidence tržeb neodešle žádnou zprávu (`docs/mail/outbound.md`
  § Pojistka zdroje dat). **`main.json` smí číst i Claude**; `secrets/`
  nikdy — ani skriptem, který by si soubor otevřel sám.
  Viz `docs/operations/secrets.md` §5
- **Časová zóna zdroje dat** (#179): klíč `timeZone` (jméno IANA) v
  `main.json`, bez něj výchozí zóna země; zapisuje ho `ds-create` a mění jen
  `shpd-ds ds-timezone set` (uložené časy nepřevádí). Neplatná zóna zdroj
  dat zavře (API 503). Zónu určuje a uplatní jen
  `Core\Time\DataSourceTimeZone` — po určení zdroje dat v API a při startu
  `shpd-ds`; `shpd-server`, vývojářský dashboard a testy běží výslovně
  v UTC. `date()` a `new \DateTimeImmutable()` proto v kódu zdroje dat
  dávají jeho místní čas a nemění se. Proces `shpd-server`, který by měl do
  zdroje dat zapisovat čas, zónu uplatní (`DataSourceTimeZone::apply()`),
  nebo práci předá `shpd-ds`. Viz `docs/time-zone.md`

### Soubory zapisované z CLI do adresáře zdroje dat
- CLI příkazy běží i pod rootem (`sudo shpd-ds …`, `shpd-server …`,
  `cron-install`). Soubor, který příkaz zapíše do adresáře zdroje dat, musí
  dostat **vlastníka zdroje dat**: `FileOwnership::matchTo()` na dočasný
  soubor před `rename`, vzor `FileOwnership::dataSourceReference()`. Jinak
  ho PHP-FPM ani cron nepřečtou — `state.json` zavře zdroj dat fail-closed,
  `secrets.key` nic nerozšifruje.
- Nepovede-li se vlastníka nastavit, zápis končí chybou a původní soubor
  zůstává — nikdy tichý úspěch.
- Nový soubor patří i do `PermissionSpec::getDataSourceEntries()`, aby ho
  hlídal `doctor` a opravil `fix-permissions`.
- Viz `docs/operations/permissions.md` → Soubory zapisované pod rootem.

### ID zdroje dat
- Formát: `xxxx-xxxx-xxxx-xxxx` (a-z0-9, 4 skupiny po 4)
- DB name: pomlčky → podtržítka (`abcd_efgh_ijkl_mnop`)
- DB user: `shpd_` + první 2 skupiny bez pomlček (`shpd_abcdefgh`)

### Zdroje dat ve veřejných textech (issues, komentáře, commity, docs, tasks)
Tento repozitář je veřejný. Reálné zdroje dat (zákazníci, migrované firmy) se
v GitHub issues, komentářích, commit messages, `docs/` a `tasks/` **nikdy
nepojmenovávají** — žádné názvy firem, jména osob, domény ani pokladny
„S. XY“. Identifikace výhradně **prefixem ID zdroje**:
- nový Shipard: prvních 6 znaků DS ID (`btpg-p`), nebo celé ID;
- starý Shipard: prvních 6 číslic (`689089`).
Čísla a částky se uvádějí jen agregovaně (počty, součty per účet/období), ne
per doklad s partnerem. Ukázkové/testovací DS (`4l3j-z0bz-kz39-echj`) omezení
nemá. Platí i pro Claude při zakládání issues a komentářů (`gh`). Projektové
soubory mimo repozitář (`alpha.md`, `fix-source/` v soukromém `old_shipard`)
smí názvy nést — tam jsou potřeba k práci.

### Databáze
- MariaDB přes Dibi (`driver: mysqli`)
- `CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci`
- **Volné textové hledání** (viewer, lookup `q`, MCP, CRUD `like`) **vždy přes
  `Shipard\Core\Database\SearchCondition`** — `LIKE %~like~ COLLATE
  utf8mb4_uca1400_ai_ci` na parametru, surový text bez `%`. Strukturální prefixy
  (čísla účtů, symboly) zůstávají v collation sloupce. Viz `docs/table-definitions.md`
  → Vyhledávání
- Žádné FOREIGN KEY — referenční integrita na aplikační úrovni
- Admin účet jen pro CREATE DATABASE / CREATE USER, runtime přes DS uživatele
- **SQL bez funkcí času** (#179 D4): žádné `NOW()`, `CURDATE()`,
  `CURRENT_TIMESTAMP`, `UNIX_TIMESTAMP()` ani jejich varianty v dotazu —
  čas a dnešek jde parametrem z PHP (`date('Y-m-d H:i:s')`, `date('Y-m-d')`),
  které běží v zóně zdroje dat; session MariaDB ne nutně. V databázi je
  **místní čas zdroje dat** ve sloupcích `date` / `datetime`, typ
  `timestamp` do schématu nepatří. Hlídá `SqlTimeFunctionsTest`. Kód závislý
  na „teď“, který má jít testovat, bere čas parametrem (`LocalDateTime::at()`
  udělá z okamžiku místní čas), ne globálními hodinami. Čas ve výměnném
  formátu (pole `date-time`) převádí jen `Core\Time\LocalDateTime`.
  Viz `docs/time-zone.md`

### Modulový systém
- Moduly v `modules/{skupina}/{modul}/`, ID v tečkové notaci (`economy.docs`);
  skupina `[a-z][a-z0-9]*`, modul `[a-z][a-zA-Z0-9]*` — adresář s `module.jsonc`
  a neplatným jménem je chyba při načtení modulů, ne tiché přeskočení
- **Druh modulu** (#170): jádro (bez pole), **doplněk** (`"kind": "addon"`
  v `module.jsonc` — mimo `install.base`, zapíná se ve zdroji dat na
  stránce Doplňky v Nastavení nebo přes `shpd-ds ds-module enable <id>`),
  instalační (skupina `install`). **Jádro
  o doplňku neví**: modul jádra ani `install.base` na doplňku nezávisí
  (`ModuleKindRules`, test nad stromem) a doplněk se napojuje jen přes body
  rozšíření — chybějící bod je změna jádra s vlastní issue, ne úprava na
  míru doplňku. Po změně názvu, popisu nebo druhu modulu
  `php scripts/modules-index.php` (rozcestník `modules/README.md`, hlídá
  pre-commit i `ModulesIndexTest`). Viz `docs/modules.md` §9. První doplněk
  v repozitáři je `facility.buildings` (Budovy — smlouvy s místy, jejich
  periodická fakturace jako zdroj `buildingContracts` a napojení na Místa:
  štítek obsazenosti a záložka Smlouvy u místa přes `rowDecorators`
  a `detailExtensions`, viewer Místa v sekci Budovy nad třídou jádra, #174;
  převod smluv z cizího systému — #185 D128–D130,
  `tasks/buildings-contracts-import.md`: druhy s přirozeným klíčem
  `number_code` a výchozím místem, druhy i smlouvy s původem záznamu,
  výměnný formát `shpd.buildings.contract.v1` se schématem, kontrolou
  a aplikátorem v doplňku (`src/Import/`, páruje se podle `source`, číslo
  podle druhu v cíli, přepisy druhu jen odlišné, bez šablony řádků —
  `ContractDocument::IMPORT_KEY`), formát záznamů `ContractRecordFormat`
  přes `importRecordFormats` a krok Smlouvy v plánu převodu přes
  `importPlanSteps`; kontroly řádku předpisu při importu sdílí se zakázkami
  `Rows\PrescriptionRowImportChecks` enginu periodické fakturace;
  `modules/facility/buildings/README.md`) — vzor pro další: vlastní sekce,
  výchozí data přes `provisioners`, test, že jádro doplněk nejmenuje
  (`BuildingsModuleTest::testCoreDoesNotNameTheAddon`). Druhý doplněk je
  `hosting.legacy` (Staré zdroje dat hostingu, #191 D22–D31,
  `docs/hosting.md` §5.3c, `modules/hosting/legacy/README.md`): zapíná se
  jen na hostingovém zdroji dat a napojuje se přes dva body rozšíření
  `hosting.core` — **registr adresních klíčů** (`hostingAddressKeyOwners`
  → cfgItem `hosting.core.addressKeyOwners`; tabulka
  `hosting_core_address_keys`, jediný zápis `AddressKeyRegistry`,
  dokument vlastníka klíče zapisuje v `afterPersist()`, koš je uvolní,
  kontrola `hosting-address-keys`; předpony `new-` / `old-` ve `web_id`
  hlídá jen samoobsluha portálu — `AddressKeyShape::checkSelfServiceWebId()`,
  správce hostingu jimi zakládá adresy převodu, #191 D9, D18) a **zdroje záznamů lookupu**
  mail-routeru (`hostingMailLookupSources` → cfgItem
  `hosting.core.mailLookupSources`, rozhraní `MailLookupSource`; výjimka
  zdroje = 503 celého lookupu); **převod starého zdroje dat začíná na
  hostingu** (#191 D35–D40, `docs/hosting.md` §5.2, §5.3d,
  `tasks/hosting-conversion-start.md`): akce záznamu **Zahájit převod**
  (`Conversion\StartConversionAction`) založí požadavek na nový zdroj dat
  se sekcí `conversion` — tvar zná jen `Core\Server\ConversionRequest`,
  sekce jde zapsat jen novému požadavku a pak se nemění; fronta ji vydá
  jen agentovi s `capabilities=conversion` (staršímu požadavek uzavře
  `failed`) a `hosting-sync` založí zdroj dat v režimu převodu bez cronu,
  zapne moduly sekce a spáruje zdroj převodu; číselník systémů říká, čím
  se systém převádí (`LegacySystems::conversionOf()`, sekce jmenuje jen
  modul konektoru), starý zdroj dat nese vazbu `conversion_ds` a otevřený
  převod je jen `Conversion\OpenConversion`; **příkazy pro propojení se
  starým serverem** (#191 D41, `tasks/hosting-conversion-connect.md`)
  skládá jen `Conversion\ConnectionCommands` — z údajů hostingu a sekce
  `conversion.gateway` číselníku systémů (`Conversion\SystemGateway`), jen
  z hodnot, které projdou svým tvarem, a nic tajného — a detail starého
  zdroje dat je ukazuje na tabu Propojení v blocích `code` s `copy: true`.
  Doplněk `economy.pos` (Maloobchodní kasa, #222,
  `modules/economy/pos/README.md`) má nastavení — číselník **kas** se
  skupinami a tlačítky — a **prodejní obrazovku**, miniaplikaci `pos` na
  `/app/pos/` (`tasks/pos-sale-screen.md`) s **úhradou**
  (`tasks/pos-payment.md`); nabízí se na stránce Doplňky. **Kasa** je prodejní
  místo, **pokladna** účetní místo hotovosti (kasa má právě jednu), prodej
  se účtuje **prodejkou** — pojmy se nezaměňují. Kasa má **kód** (`code`,
  přirozený klíč; návrh z názvu `RegisterCodeGenerator`, starším řádkům ho
  doplní provisioner doplňku) a jde do datové sady sekcí `posRegisters/`
  (`Dataset\PosRegistersSection`, #224: kasa se skupinami a tlačítky,
  pokladna a položky kódem, nahrání cestou dokumentů, kasa se známým kódem
  se přeskočí; neprodejnou položku pustí na tlačítko jen značka
  `ButtonDocument::DATASET_KEY`, kterou formulář poslat nemůže). Skupiny a tlačítka nemají
  vlastní stavy a jdou měnit jen u kasy v Konceptu a V opravě (zámky podle
  rodiče). Jestli tlačítko dnes jde prodat a za kolik, říká jen
  `ButtonAvailability` (položka, platnost, daňová skupina plátce, cena) —
  seznam, uložení, převzetí tlačítek, prodej i hledání se ptají jí.
  **Rozpracovaný prodej drží server** (tabulka `economy_pos_sales`,
  `systemManaged`, mimo `keepOnReset`; zapisuje jen `Sale\SaleStore`):
  vzniká prvním uložením, ukládá se vždy celý s revizí a UUID z prohlížeče,
  výsledek uložení je stav (`saved` / `conflict` / `missing` / `done`), ne
  chyba, a opakované odeslání téhož je úspěch bez zápisu. Řádky potvrzuje
  jen `Sale\SaleRows` — cena řádku se do konce prodeje nemění a cenu od
  obsluhy server přijme jen tam, kde to kasa nebo tlačítko dovolí.
  **Úhrada** (U29–U38): operace `pay` → `Sale\SalePayment` — pokyn
  prodejky (`SaleDocumentBuilder`, cílový stav V pořádku, `source.kind`
  `pos` + `source.ref` = UUID prodeje) uloží `DocumentApplier` a prodej se
  dokončí **v téže transakci** pod zámkem zdroje pokynu; opakovaná úhrada
  téhož prodeje vrací tutéž prodejku (`paid`), jiná revize nebo jiná částka
  než viděná je `conflict`, odmítnutí dokladu `refused` s důvody u řádků.
  Částku k úhradě dává jen `Sale\Payables` (hotově podle automatického
  zaokrouhlení dokladu, kartou na haléře; karta jen s výchozím terminálem
  pokladny) a po uložení se porovnává s hlavičkou prodejky přesně na haléř.
  Řádek, kterému by pokyn tiše doplnil výchozí kód DPH (položka bez daňové
  skupiny), úhradu zastaví. Přijatá hotovost se neukládá. Obrazovka po
  ztracené odpovědi posílá totéž volání, dokud výsledek nezná
  (`payment.js`); tisk účtenky po zaplacení jde jen jednou na prodej
  (`afterPay.js`, značka v `localStorage`) a **kudy, říká jen
  `receiptPrintPath()`** (#222 U47): zařízení s účtenkovou tiskárnou
  tiskovou úlohou přes most, obyčejný prohlížeč dialogem tisku, nativní
  aplikace bez tiskárny nijak; zásuvka jen tiskovou úlohou. **Účtenku
  v prohlížeči** kreslí sdílená `components/receipt/ReceiptView.svelte`
  (+ `receipt.css`, `utils/receiptRows.js`) ze struktury tisku
  (`format=receipt`, šablona je jedna) v šířce kasy `receipt_width`
  (80 / 58 mm) — na obrazovce i v dokumentu pro tisk
  (`components/receipt/printReceipt.js` nad `utils/browserPrint.js`:
  skrytý rám, list v šířce účtenky a výšce obsahu); výsledek tisku
  prohlížeč neřekne a kasa nic netvrdí (`docs/frontend.md` → Účtenka
  v prohlížeči).
  **Dnešní prodeje** (`Sale\TodaySales`, operace `sales`) čtou dokončené
  prodeje kasy se stavem prodejky; storno se dělá v hlavní aplikaci, kam
  vede adresa záznamu (níže Miniaplikace). Dokončené prodeje se nemažou.
  Operace `PosApi`: `registers`, `open`, `search`, `sales` (čtení), `save`,
  `cancel`, `pay` (zápis); úklid opuštěných prodejů `pos-sales-prune`
  (cron `daily`).
  **Kasa na zařízení** (U22–U24): sloupec `pos_register` přidává doplněk
  rozšířením `core_devices_devices` se záložkou Kasa (`formTabs`)
  a kontrolou proti pokladně zařízení při uložení
  (`Device\DeviceRegisterHandler`); `deviceId` z mostu je **nápověda, ne
  oprávnění** — čte ho jen `Device\DeviceSettings` pro operaci `registers`
  a `open` / `save` / `search` se na zařízení neptají. Frontend
  `frontend/src/miniApps/pos/` má logiku jako čisté funkce (`saleRows.js`,
  `saleSync.js`, `payment.js`, `afterPay.js`, `todaySales.js`,
  `registerChoice.js`, `wedgeScanner.js` — čtečka v režimu klávesnice) a číslo se na dotykové obrazovce zadává sdílenou
  `ui/NumberPad.svelte`; barvy dlaždic jsou tokeny
  `--shpd-color-tile-<klíč>-bg` / `-text` (klíč v datech, ne barva — shodu
  číselníku, tokenů, kontrastu a tříd hlídá `PosModuleTest`). Viz
  `docs/frontend.md` → Miniaplikace Kasa / Číselná klávesnice,
  `docs/design-system.md` §3 Barvy dlaždic a §8 Dotyková obrazovka
- Definiční soubory: `.jsonc` (ručně psané), `.json` (generované)
- Vícejazyčnost: suffix `:lang` (`"name:cs": "Název"`), holé pole povinné jako fallback
- Fallback: požadovaný jazyk → `en` → holé pole
- Závislosti: jednoduché (bez verzí), tranzitivní, cyklické = chyba
- Extensions: jen přidávání sloupců/indexů do cizích tabulek
- **Rozšíření UI cizí tabulky** (#172 D16–D19, `tasks/module-ui-extensions.md`):
  modul přispívá do detailu, formuláře a seznamu tabulky, kterou nevlastní,
  třemi poli `module.jsonc` s položkou `{table, class, order?}` —
  `detailExtensions` (`Core\Viewer\DetailExtension`: taby se sdílenými typy
  obsahu a štítky za taby a štítky vieweru), `formTabs`
  (`Core\Form\ModuleFormTab`: celá záložka na konci formuláře, jen sloupce
  tabulky, ukládá běžné uložení, bez přepočtu), `rowDecorators`
  (`Core\Viewer\RowDecorator`: spany na konec `t2` v seznamu a na konec
  stromové buňky ve stromu, jedno volání na odpověď — stránka řádků, nebo
  celý strom včetně předků v kontextu; grid štítky nemá, #187).
  Jen aktivní moduly zdroje dat (`ModuleUiExtensions` z týchž resolvovaných
  modulů jako viewery a formuláře), třída bez argumentů konstruktoru,
  kontext `ModuleExtensionContext`. Výjimka i výsledek mimo kontrakt = log
  a přeskočení poskytovatele (`ModuleUiExtensions::call()` — jediné místo
  izolace), viewer ani formulář jádra se kvůli modulu nemění. Pravidla hlídá
  `ModuleUiExtensionRules` nad stromem. Viz `docs/modules.md` kap. 5,
  `docs/frontend.md` → Formát detail panelu / Formát řádku,
  `docs/edit-forms.md` kap. 27
- **Akce záznamu s obsluhou v modulu** (#172 D12–D15, D19,
  `tasks/module-record-actions.md`): **nová akce detailu se nepřidává do
  pevného seznamu id ve `Viewer.svelte`** (ten je uzavřený) — modul ji
  deklaruje polem `recordActions` (`{id, table, class, admin?, order?}`,
  globální id `<id modulu>.<id>`) a třídou s rozhraním
  `Core\RecordAction\RecordAction` (`available` / `describe` / `execute`).
  Jádro má jeden endpoint `POST /_ui/record-action/{table}/{id}/{akce}`
  (JSON nebo multipart; chyby polí 422 `RECORD_ACTION_INVALID`
  s `details[]`), jednu obsluhu `kind: "record_action"` ve sdíleném
  spouštěči akcí (`components/actions/ActionHost.svelte`, #194 — detail
  záznamu i stránka modulu) a jeden dialog `RecordActionDialog.svelte`. Pole dialogu jen továrnami
  `RecordActionField` (text, textarea, password, number, date, datetime,
  checkbox, select, file, notice); heslo a soubor jdou jen do `execute()`,
  nelogují se a nevracejí. Akce dostává **holý řádek tabulky** (v detailu
  i při provedení) a kontext `RecordActionContext` (uživatel,
  `ServerConfig`). Akce jsou čtvrtý druh `ModuleUiExtensions` — aktivní
  moduly, izolace `call()`, pravidla `ModuleUiExtensionRules`. Controller
  **není** v `ReadOnlyPolicy` (read_only = 403) a zámky záznamu endpoint
  neuplatňuje — rozhoduje akce. Viz `docs/modules.md` kap. 5 → Pole
  `recordActions`, `docs/rest-api.md`, `docs/frontend.md` → Akce detailu. **Třída
  rozšíření UI smí ležet i v modulu, na kterém deklarující modul
  (tranzitivně) závisí** (#175) — společné akce tak modul deklaruje nad
  svou tabulkou (akce periodické fakturace: třídy v
  `economy.periodicInvoicing`, deklarace u zdroje). Kontext akce nese
  nepovinně i `documents` / `tables` / `dispatcher` pro akce, které
  zakládají doklady (jen při provedení, ne při vykreslení detailu; #175 U3)
  a stejně nepovinně `baseUrl` — základní adresu zdroje dat z požadavku
  pro akci, která skládá odkaz (#220 D7). **Výsledek akce smí nést obsah**
  (`RecordActionResult::withContent()` — bloky sdíleného obsahu, bez
  `actions`): frontend ho místo oznámení ukáže v okně výsledku
  (`RecordActionResultDialog.svelte`, drží ho jen `ActionHost` do zavření),
  server z výsledku loguje jen úroveň a blok mimo kontrakt je výjimka,
  ne tiše zahozený obsah
- **Živý dialog akce a výběr v buňce** (#225 D1, D9,
  `tasks/import-scope-wizard.md`): dialog, jehož podoba závisí na
  rozepsaných hodnotách, je akce s rozhraním
  `Core\RecordAction\LiveRecordAction` (`describeFor()` — nic nezapisuje,
  hodnoty čte shovívavě). **Závislosti počítá jen server**: frontend při
  každé změně pole volá `POST /_ui/record-action/{table}/{id}/{akce}/describe`
  a překreslí dialog podle odpovědi — žádné pravidlo akce se do frontendu
  nekopíruje (`viewer/liveDialog.js` drží jen paměť hodnot, pořadí
  požadavků a podmínku odeslání). Provedení skládá popis znovu pro poslané
  hodnoty a validuje proti němu; u zakázaného pole (`disabledWith()`) platí
  hodnota serveru. Klíče dialogu `size: "wide"`, `side` (sdílený obsah
  vedle polí), `deferred` (popis v detailu jen zástupný, skutečný při
  otevření — pro akci, jejíž popis něco stojí; `describe()` běží při
  každém vykreslení detailu a výjimka v ní akci tiše vynechá)
  a `submitDisabled` (akce týž stav odmítne i při provedení) a — i u dialogu,
  který živý není — **potvrzení před odesláním** `confirm`
  (`RecordActionConfirm`, #225 D23): tlačítko odeslání nejdřív otevře okno
  s textem ze serveru, frontend po potvrzení pošle jeho jméno vedle hodnot
  (`confirm` v těle) a akce se ptá `RecordActionInput::confirmed()`;
  pravidlo drží akce, jméno nese otisk toho, co potvrzení kryje — změnu,
  která něco zahodí, nepotvrzuj zaškrtávátkem na konci dlouhého dialogu
  (chyba pole se kreslí u každého typu včetně zaškrtávátka a dialog na
  první chybu odroluje); pole
  `inGroup()` / `indented()` / `withMeta()` / `segmented()` / `radio()`
  (řádky voleb s větou `description`, #225 D12) a nový typ
  `RecordActionField::lookup()` (id záznamu, `RecordActionInput::int()`).
  **Široký živý dialog má pevnou výšku** (#225 D17 — rozměr jen
  `dialogSize()` ve `viewer/liveDialog.js` nad `contentModalSize()`; akce
  pro to nic nedělá). Řádek tabulky v obsahu akce smí nést `_action` **jen
  druhu `open_detail`** — odkaz otevře náhled záznamu nad dialogem
  (`RecordActionContent::assert()`); obsah akce jinou akci nespouští.
  **Výběr v buňce**: buňka gridu vieweru a bloku `table` smí nést výběr
  záznamu z velké tabulky (`Core\Viewer\ChoiceCell`,
  `TableViewer::choiceCell()` / `PageContext::choiceCell()` — vracejí
  `null`, když uživatel výběr dostat nesmí, viewer pak píše text). Výběr
  **nic nezapisuje sám** — volá akci záznamu s `{<pole>: <id>}`; žádné
  zapisování buněk mimo akce. Viewer s výběrem přepíše
  `gridRecord(int $id)` (řádek bez ohledu na filtry —
  `GET /_ui/viewer/{id}/rows/{recordId}?layout=grid`), takže řádek po
  výběru zůstává na místě. Kreslí ho jediná `ui/ChoiceCell.svelte`
  (nabídka v `Popover`, ne v rolovací oblasti tabulky; celé klávesnicí).
  Dnes: cíl položky mapy převodu a účet účetní položky
  (`economy.accounting.setAccount`; které položky účet nemají, říká jen
  `ItemsWithoutAccount` v `economy.items` — filtr „Účetní bez účtu“,
  tabulka Položek i karta převodu). Cíl akce `open_viewer` smí nést
  `layout`; lišta vieweru smí nést navigační akci (`kind` z
  `NAV_ACTION_KINDS`). Viz `docs/modules.md` kap. 5 → Živý dialog / Výběr
  v buňce, `docs/frontend.md` → Živý dialog akce / Výběr v buňce,
  `docs/viewer-grid.md` § 3.3, `docs/design-system.md` §8 → Výběr v řádku
- **Stránky modulů skládané serverem** (#194 D1–D6,
  `tasks/content-pages.md`): **nová stránka = deklarace + třída v PHP** —
  žádná komponenta frontendu, endpoint ani texty v i18n frontendu na míru
  modulu. Modul ji deklaruje polem `pages` (`{id, name, icon?, navSection,
  navOrder?, adminOnly?, class}`, globální id `<id modulu>.<id>`, cfgItem
  `core.pages`) a třídou s rozhraním `Core\Page\ContentPage`
  (`build(PageContext): PageResult`, `cardBody()` pro líné tělo karty).
  Stránka má hlavičku, hlášky, akce a karty (`PageCard`: tón, `muted`,
  `open`, tělo nebo `lazy`) s položkami (`PageItem` — hlavní akce
  a nejvýš jedno vedlejší tlačítko `secondary`, #225 D11); obsah jen ze
  sdílených typů `DetailContent::SHARED_TYPES` — mezi nimi nově strom jen
  pro čtení `tree` (`TreeContent::block()`, `docs/viewer-tree.md` § 5.5).
  **Stránka jen čte**: co se má stát, je akce (`record_action` z
  `PageContext::recordActions()`, `open_viewer`, `open_detail`,
  `open_page`), kterou provede **sdílený spouštěč akcí**
  `components/actions/ActionHost.svelte` — společný s detailem záznamu;
  nový druh akce patří do něj, ne do `Viewer.svelte` ani do stránky.
  Náhled záznamu otevřený spouštěčem (`open_detail`) je jen ke čtení, ale
  **navigační odkazy z jeho obsahu spustí** (#225 D24: zavře se a naviguje;
  ne nad otevřeným dialogem akce) — odkaz, kterým má člověk něco rozhodnout,
  proto míří `open_viewer` na seznam, ne `open_detail` na další náhled.
  Navigační druh `open_page` (`{pageId}`) umí i detail a stavový řádek.
  Co třída vrátí, hlídá `PageContract` (porušení = výjimka s cestou)
  a **izoluje `PageRunner`**: výjimka, chybějící třída i stránka mimo
  kontrakt = log a 200 s hláškou `danger` místo stránky nebo těla karty —
  třída stránky chybu databáze nechytá. Jádro má dva endpointy
  (`GET /_ui/pages/{id}`, `…/cards/{karta}`; 404 `PAGE_NOT_FOUND` i pro
  vypnutý modul, `adminOnly` 403 — v navigaci je to jen úklid; v
  `ReadOnlyPolicy` povolené) a jednu komponentu
  `components/page/ContentPage.svelte` (rozbalení drží klient,
  `refreshSeconds` = samoobnova). Texty stránky posílá server z katalogu
  modulu (`PageContext::texts()` = `FeedTexts`). Fixtura
  `tests/Fixtures/modules/test/pages`; první skutečná stránka je
  `tasks/import-conversion-page.md`. Viz `docs/modules.md` kap. 5 → Pole
  `pages`, `docs/rest-api.md`, `docs/frontend.md` → Stránka modulu /
  Sdílený spouštěč akcí
- **Miniaplikace** (#184 U1–U9, `tasks/mini-apps-core.md`): rozhraní na
  celou obrazovku **mimo hlavní aplikaci** na adrese `/app/<id>/` — modul
  dodá deklaraci, komponentu frontendu a třídu vlastních endpointů. Co
  patří do hlavní aplikace, je stránka modulu nebo viewer, ne miniaplikace.
  Modul ji deklaruje polem `miniApps` (`{id, name, icon?, component, api?,
  adminOnly?, navSection?, navOrder?}`, cfgItem `core.miniApps`); **id je
  jedno slovo jedinečné napříč moduly** (je v adrese a v návratu z OIDC
  `?app=<id>`; `assets` a `icons` rezervovaná; shoda dvou zapnutých modulů
  = chyba kompilace, nad stromem hlídá `MiniAppRules`). Se serverem mluví
  jen přes operace třídy s rozhraním `Core\MiniApp\MiniAppApi`
  (`operations()` → jméno a metoda, `run()`; chyba vstupu
  `MiniAppInputException` = 422 `MINI_APP_INVALID`) na jednom endpointu
  jádra `GET|POST /_ui/mini-apps/{id}/op/{operace}`. **Operace, která
  zapisuje, je `POST`**: router dává čtení a zápisu různé akce a
  `ReadOnlyPolicy` povoluje jen čtení, takže zápis ve zdroji dat jen ke
  čtení skončí 403 dřív, než se třída vytvoří. Třídu volá a izoluje jen
  `MiniAppRunner` (výjimka i výsledek mimo kontrakt = log a 500
  `MINI_APP_FAILED`) — třída chybu databáze nechytá; čas bere z
  `MiniAppContext::$now`. Kontext nese nepovinně i `documents` / `tables` /
  `dispatcher` pro operaci, která zakládá doklad (#222 — jako kontext akce
  záznamu). **Záznam miniaplikace neukazuje — otevírá ho v hlavní aplikaci**
  adresou záznamu `/app/?viewer=<id vieweru>&record=<id>`
  (`utils/recordLink.js`, `openRecord()` z `miniApps/route.js`; start ji
  přečte, vyčistí a po načtení navigace otevře viewer se záznamem). Miniaplikace s `navSection` je v navigaci
  položka `miniApp`, bez ní v navigaci není; `adminOnly` je v navigaci
  úklid, bariéra je v endpointech. **Frontend:** komponenta žije v
  `frontend/src/miniApps/<klíč>/` a do buildu vstupuje jen řádkem registru
  `miniApps/index.js` (`klíč → () => import(…)`); dostává `app` a `api`
  (`read` / `write` vlastních operací). `App.svelte` načítá `AppShell`
  i hostitele `MiniAppHost` dynamickým importem — **hostitel ani
  miniaplikace neimportují nic z hlavní aplikace** (`AppShell`, `Sidebar`,
  `ContentArea`, `components/shells/`) a vstup aplikace staticky nedosáhne
  na ně ani na miniaplikace; graf importů hlídá
  `tests/Unit/miniAppImports.test.mjs` v `npm test`, hotový build (i
  přednačítání — dva dynamické importy v jednom výrazu sdílejí seznam,
  proto je má `App.svelte` v šabloně každý ve své větvi)
  `scripts/check-chunks.mjs` na konci `npm run build:app`. Položku navigace
  `miniApp` otevírá v novém okně jen `navigationStore.navigate()`. Fixtura
  `tests/Fixtures/modules/test/miniApps`; na živém serveru se vrstva zkouší
  miniaplikací Hodiny (`/app/clock/`) z vývojářského doplňku
  `dev.miniAppDemo` (omezený, jen konzole — `docs/dev/mini-app-demo.md`),
  testy jádra na něm nestojí. Viz `docs/mini-apps.md`,
  `docs/modules.md` kap. 5 → Pole `miniApps`, `docs/rest-api.md`,
  `docs/frontend.md` → Miniaplikace
- **Výchozí data modulu** (#174 D28): seedové záznamy, bez kterých modul
  nejde používat (druhy číselníku), zakládá modul sám — pole `provisioners`
  v `module.jsonc` (`{class, order?}`) a třída s rozhraním
  `Core\Module\ModuleProvisioner` (`provision(ModuleProvisionContext)` →
  počty po skupinách). `ds-upgrade` je volá u aktivních modulů **vždy**,
  i pod `skipProvisioning` a po `ds-reset` — proto idempotentně podle
  stabilního klíče a nikdy migrovaná data. Výjimka ukončí `ds-upgrade`
  chybou. Nový provisioner modulu se **nepřidává do `DsUpgradeCommand`**
  (tam zůstávají jen dosavadní provisionery jádra). Pravidla hlídá
  `ModuleProvisionerRules` nad stromem. **Jazyk výchozích dat** (názvy
  z konfigurace v `ModuleProvisionContext::$config`, druhy míst) říká jen
  `Core\Config\ProvisioningLanguage` (#223 U28): `defaultLanguage`, bez
  klíče hlavní jazyk země, je-li to jazyk rozhraní, jinak `en` —
  `getDefaultLanguage()` (jazyk rozhraní, tisků, sestav) se tím nemění.
  Viz `docs/modules.md` kap. 5 → Pole `provisioners`, → Výchozí jazyk
- **Zapnutí a vypnutí doplňku z aplikace** (#178 D1–D12,
  `tasks/addons-settings-page.md`): stránka **Doplňky** (Nastavení →
  Aplikace, panel `addons`, jen administrátor) jde stejnou cestou jako
  konzole. **Pravidla jsou na jednom místě** — `Core\Module\DataSourceAddons`
  (`snapshot` / `planEnable` / `planDisable` → `AddonPlan` nebo
  `AddonRuleException` s kódem); stránka, API ani příkaz si dostupnost
  nepočítají samy. Tamtéž se uplatňuje **politika modulů serveru** (#201,
  `docs/modules.md` 10.10): modul z dalšího kořene a doplněk s `"restricted":
  true` smí zdroj dat zapnout, jen když mu ho povolí sekce `modulePolicy`
  v `server.json` (výklad jen `Core\Module\ModulePolicy`, co politice podléhá
  říká jen `governs()`; neplatná nebo chybějící sekce = nic povoleno) —
  nepovolený se nenabízí a zapnutí skončí kódem `notAllowed`, vypnutí
  politika neomezuje. **Doplněk nepřinese jádro** (#216 D1–D3,
  `tasks/addons-offer.md`): zapnutím smí přibýt jen modul sám, doplňky
  a moduly z dalších kořenů — doplněk, kterému ve zdroji dat chybí modul
  jádra, se nenabízí a zapnutí končí `missingPrerequisite` (hranice
  v `prerequisites`, i z konzole, bez `--force`); zapnutý zůstává vidět
  a jde vypnout. **Pole `offer`** v `module.jsonc` (`AddonOffer`: `"enable"`
  výchozí | `"none"`; `"request"` rezervované, loader ho odmítne — D7) a
  **kanál volajícího** `AddonChannel`, povinný parametr všech čtyř metod
  služby (`planFinish` je čtvrtá): `App` = stránka Doplňky a `ds-module
  --change`, `Console` = `ds-module` z konzole i agent hostingu. Doplněk
  s `offer: "none"` (dnes `imports.core`, `hosting.legacy`) spravuje jen
  konzole — aplikace ho vypnutý neukáže, zapnutý ukáže jako `managed` bez
  akcí a každou změnu odmítne kódem `notOffered`. Request změnu
  ověří, založí řádek evidence a spustí odpojený `shpd-ds ds-module <akce>
  <id> --change=<id>` (`AddonChangeSpawner`) — `ds-upgrade` uvnitř requestu
  nikdy. **Zámek zdroje dat** `Core\Server\DataSourceUpgradeLock`
  (`/opt/shipard/run/ds-upgrade-<id>.lock`, znovu vstupitelný v procesu,
  otevíraný close-on-exec): `ds-upgrade` pod ním běží celý a čeká nejvýš
  10 minut, `ds-module` ho drží od pravidel po konec upgradu, cron zdroj
  dat se zámkem v tiku přeskočí; kód, který pouští upgrade, zámek sám
  nebere jinak než přes tuto třídu. **Evidence změn**
  `core_system_module_changes` — jediný zápis `Core\Module\ModuleChangeLog`,
  *Přerušeno* se odvozuje při čtení (`ModuleChange::effectiveState()`),
  selhaný upgrade = `incomplete` → **Dokončit** (`ds-module finish`),
  úspěšný `ds-upgrade` nedokončené změny uzavře. Viz `docs/modules.md` §9,
  `docs/rest-api.md` (`/_ui/addons…`), `docs/frontend.md` → Stránka Doplňky
- **Datová sada z modulů** (#224 U2–U5, `tasks/dataset-pos-registers.md`):
  manifest sady smí polem `addons` říct, které doplňky potřebuje —
  kontrolu dělá `Dataset\DatasetAddons` pravidly `DataSourceAddons`
  (kanál `Console`, věty `Core\Module\AddonRuleMessages` sdílené
  s `ds-module`): zdroji dat třídy `free` je `dataset-seed` zapne sám
  (`ds-module enable --no-upgrade` před resetem, pak nová
  `DataSourceConfig`), `realCopy` bez doplňku je chyba preflightu a nic se
  nemění. **Sekci sady přidá modul** polem `datasetSections` (`{id,
  class}`, id = složka v sadě) a třídou s rozhraním
  `Dataset\DatasetSection` (schéma, exportér, seeder) — registr
  `DatasetSections` se čte z definic modulů, ne z cfgItem, sekce modulů
  jdou za všemi sekcemi jádra a pravidla hlídá `DatasetSectionRules` nad
  stromem. Soubor sekce `setup/`, který odkazuje na záznam sady (platební
  terminály → osoba číslem), má v `SetupExporter::TABLES` příznak
  `afterRecords` a nahrává ho druhý průchod `SetupSeeder` za osobami.
  Viz `docs/datasets.md` § 1 a § 3, `docs/modules.md` kap. 5 → Pole
  `datasetSections`. Kasy nese demo sada **`prodejna`** — příběh druhu
  `register` (prodejna bez dokladů; `demo/datasets/README.md`,
  `docs/datasets.md` § 5), generovaná jako `it-servis` a shodná
  s exportem; needituje se ručně. **Průchod sekce v prohlížeči** (#224
  U18–U25, `tasks/dataset-e2e-pos.md`): třída sekce smí implementovat
  i `Dataset\E2e\DatasetWalkthrough` (`specFile()` = spec v `tests/e2e/`,
  `verify()` = kontroly nad databází proti tomu, co spec udělal —
  `performed` z `walkthrough.json`). `dataset-e2e` jím projde sadu bez
  zpráv pošty; který průchod sada dostane, říká jen
  `E2e\WalkthroughSelector` (zprávy → karty, jinak první sekce
  s průchodem a soubory, jinak odmítnutí). Průchod kasy:
  `tests/e2e/pos-walkthrough.spec.mjs` (částky zapsané ručně, ne
  dopočtené aplikací) + `modules/economy/pos/src/Dataset/E2e/`
  (`WalkthroughChecks` — šest kontrol, prodejka navíc je rozdíl). Testovací
  kolo takovou demo sadu řadí za testovací sady na vlastní zdroj dat
  (`Round\RoundWalkthroughs`, `RoundDatasetPlan::$walkthrough`) — jen
  `e2e`, bez `dataset-verify` a evaluace. Viz `docs/test-corpus.md` § 19
  a § 21
- **Kontroly před vypnutím modulu** (#178 D10): co by vypnutím zůstalo
  viset, říká modul sám — pole `disableChecks` v `module.jsonc`
  (`{class, order?}`) a třída s rozhraním `Core\Module\ModuleDisableCheck`
  (`check(ModuleDisableCheckContext)` → `ModuleDisableFinding::block()` /
  `warning()`, text z katalogu modulu v jazyce kontextu). Běží pro každý
  modul, který vypnutím přestane být aktivní, jen přes
  `ModuleDisableChecks::run()`; blok v aplikaci přebít nejde, v konzoli
  `ds-module disable --force`. Výjimka z kontroly = blok (fail-closed) —
  kontrola chybu databáze nechytá. Pravidla hlídá `ModuleDisableCheckRules`
  nad stromem. Viz `docs/modules.md` kap. 5 → Pole `disableChecks`
- **Handlery přechodu do ostrého provozu** (#56 D13, U12, U14): co pro
  modul znamená `shpd-ds ds-mode live`, říká modul sám — pole
  `goLiveHandlers` v `module.jsonc` (`{class, order?}`) a třída s rozhraním
  `Core\DataSource\GoLiveHandler`: `check(GoLiveContext)` jen čte a vrací
  nálezy (`GoLiveFinding::block()` / `warning()` / `info()`),
  `finishPrevious(GoLiveContext)` uzavře, co patří režimu, který končí —
  běží v údržbě, **pod starým režimem** (kontext nese jeho konfiguraci),
  dvakrát po sobě, a co uzavřít nejde, vrací jako blok. **Modul s frontou,
  ze které něco odchází ven, handler potřebuje**: pojistky platí při
  odeslání, ne při zařazení, takže co ve frontě přečká konec převodu,
  odejde skutečným příjemcům (vzor `MailOutboxService::settleQueue()`,
  `SaleQueue::settleAll()`). Běh jen přes `GoLiveHandlers`, výjimka = blok
  (fail-closed), čas z kontextu. Pravidla hlídá `GoLiveHandlerRules` nad
  stromem. Dnes: `core.mailOutbound`, `economy.salesRegistration`,
  `imports.core` (běžící úloha = blok), `economy.periodicInvoicing`. Viz
  `docs/modules.md` kap. 5 → Pole `goLiveHandlers`
- Nastavení v `core_system_settings`, které drží id řádku tabulky zahazované
  resetem (např. id řady dokladů), se deklaruje v `clearSettingsOnReset`
  v `module.jsonc` — `ds-reset` ho smaže spolu s tabulkou a provisioner ho
  nastaví znovu (viz `docs/modules.md`, #131 D42)

### Databázové tabulky
- Pojmenování: `{skupina}_{modul}_{tabulka}` (snake_case)
- Každá tabulka má `tableId` (unikátní SMALLINT, globálně)
- PK: vždy `id INT AUTO_INCREMENT`
- `enumInt` → SMALLINT, `enumString` → CHAR(len) CHARACTER SET ascii
- `numeric(precision, scale)` pro finance
- `ds-upgrade`: CREATE/ADD/bezpečný MODIFY, nikdy nesmaže
- Binární data (bajty, ne text) = typ `mediumblob` (#177 U39) — sloupec
  **musí** být `sensitive: true` (jinak je definice chyba), aby ho generické
  cesty neposlaly do JSON odpovědi; zápis přes Dibi `'sloupec%bin' => $bajty`,
  čte a kóduje ho jen služba, které tabulka patří. Vzor `core_prints_jobs.data`
  (`docs/table-definitions.md` § 6 → Binární typ)
- **Původ záznamu** (#185 D70, `tasks/import-lineage.md`): odkud řádek
  pochází, říká jen dvojice `source_kind` (`enumString(40)`) + `source_ref`
  (`varchar(60)`) — obojí nullable, `system`, skupina `lineage`, index
  `idx_source` nad dvojicí (unikátní jen u Odeslané pošty). **Jiný význam
  pod těmito jmény není dovolený** — sloupec „kdo to zařadil“ nebo
  „z čeho to vzniklo“ dostane jiné jméno (fronta pošty má `origin_*`).
  Pravidlo je `Core\Database\RecordLineage`, hlídá ho
  `RecordLineageContractTest` nad všemi definicemi; čtyři starší tabulky
  jsou v testu vyjmenované výjimky. Import a převodník píšou
  `import.<druh zdroje>` + klíč ve zdroji. Řádek s původem z převodu patří
  převodníku, řádek bez původu lidem (D71). **Původ se zapisuje jen při
  založení řádku** (D92, `tasks/import-persons.md`): aktualizace
  existujícího záznamu — ani pokynem výměnného formátu se `source` — původ
  nemění; jediná výjimka je přegenerování konceptu `replaceConcept`.
  Viz `docs/table-definitions.md` § 9 → Původ záznamu
- **Přirozený klíč záznamu** (#166 D8–D10, `tasks/exchange-key-references.md`):
  který sloupec záznam určuje mimo zdroj dat, říká **jen definice tabulky**
  (`exchangeKey`, pro jmenované hledání `exchangeLookupColumns`) — žádná
  mapa klíčů v PHP ani `exchangeKey` u dimenze. Hledá jediný
  `ReferenceResolver` (modules/core/exchange/src/Resolve/): přesně jeden
  živý záznam, koš se nepočítá, nenalezeno i nejednoznačné je chyba
  (`ReferenceException`), nikdy první nalezený; hodnotu neořezává. Gramatika
  hodnoty (`42` | `"@klíč"` | `"@sloupec:hodnota"`) je `ReferenceValue` —
  formát dokladu ji používá pro každý odkaz na záznam (viz Reference ve
  formátu dokladu níže). Datové sady (`SetupReferences`, přenosná je jen
  tabulka sekce setup) a dimenze dokladů (`DimensionResolver`) jsou fasády
  nad ním; čtenář dimenzí potřebuje definice tabulek. Tabulka s klíčem bez unikátního indexu patří do seznamu
  v `ExchangeKeyDefinitionsTest`. **Číselná řada dokladů a registrace DPH
  mají vlastní kód** `code` (#166 D16, D17,
  `tasks/number-series-vat-registration-codes.md`) — unikátní, nezávislý na
  `doc_number_code` (`%C`); tvar říká jen `Core\Database\RecordCode` (bez
  mezer, `@` a dvojtečky), hodnotu generátor tabulky (`invno`, `invno-2`,
  `cash-<kód pokladny>`, `cz`, `cz-2`), řádkům vloženým mimo `Document`
  ho doplní `RecordCodeBackfill` (provisionery řad hned po vložení,
  `ds-upgrade` vždy, i pod `skipProvisioning`). Viz
  `docs/table-definitions.md` § 4, `docs/exchange-format.md` § 8

### Kódové konvence
- Datové třídy (*Definition): readonly, factory `fromArray()`, validace v konstruktoru
- Příkazy: Symfony Console, testovatelné přes subclassing
- Žádná business logika v datových třídách
- Tvar a platnost IČO, DIČ, čísel účtů, IBAN, BIC, PSČ a telefonu řeší
  `world.validations`, ne vlastní regex ani kontrolní součet v modulu;
  ukládá se kanonický tvar (zápis do adresáře přes `PersonValues`), čitelný
  tvar jen pro zobrazení (`ValueRules::format()`, Twig filtry) a účty se
  párují přes `BankAccountKey` (`docs/exchange-format.md` → Normalizace
  a validace hodnot, #118)

### Dokumentový systém

Ukládání dokladů — kam se podívat podle vrstvy (#166 D56; každé pravidlo je
na jednom místě, ostatní na něj odkazují):

- **doklad** — pole, výchozí hodnoty, validace, výpočet, číslování: `docs/document-system.md` (§ 12c výchozí hodnoty), `docs/vat-calculation.md`
- **formát a ukládací API (pokyn)** — pole formátu, reference, chybějící × `null`, importní mód (úplný seznam § 10), idempotence, REST, „Doklad skriptem“, kódy nálezů pokynu: `docs/exchange-format.md`
- **interpretace (návrh z pošty a ISDOC)** — hledání podle údajů, pravidla DPH přijatých dokladů, volby uživatele `_resolve`, zakládání, učení, heuristiky, kódy nálezů návrhu, `/interpret`: `docs/document-interpretation.md`

- Data vždy jako PHP `array` — žádné property per sloupec (kvůli extensions)
- Hooky: `validate()` → `beforeSave()` → DB → `afterSave()`, `beforeDelete()` → DB → `afterDelete()`, `onLoad()`
- `validate()` vrací `ValidationResult` s chybami (column + message + code), pro UI focus
- Chyby bez vazby na pole (form-level): `column = ValidationError::FIELD_FORM` (`'_form'`) — frontend je vykreslí v banneru formuláře, ne vedle inputu. Kontrakt `field` viz `docs/edit-forms.md` sekce 8
- Chyby v řádcích: tečková notace `rows.0.unit_price`
- Hlavička + řádky: vždy v jedné DB transakci
- **Generované doklady** (periodická fakturace, později faktura ze zakázky / ze zálohy) vznikají i se přegenerovávají **výhradně přes výměnný formát a `DocumentApplier`** (`applyOptions.replaceConcept` = přegenerování konceptu v místě; záznamy, které generátor zná — partner, položky, řada, vlastní účet, dimenze — posílá referencí id, `_resolve` neposílá; applier ukládá v `NestedTransaction`, takže volající smí apply zabalit do své transakce) — žádné skládání hlavičky a řádků mimo applier. Známé výjimky (#112): `VatReturnAccountingService`, `AssetPostingDocuments`. Viz `docs/document-system.md` §12b
- **Pokyn × návrh** (#166 D18–D24, D53, `tasks/doc-apply-instruction-mode.md`, `tasks/doc-interpretation-switch.md`): dvě vstupní třídy, jedno uložení. **`DocumentApplier` ukládá jen pokyn** — `validate()` / `preview()` / `apply()` nemají režim (`ApplyMode` zanikl) ani větve odvozování a na jmenném prostoru interpretace nezávisí. Pokyn (REST `/_exchange/docs/document/*`, sekce `docs/` datových sad, generátory dokladů, import) uloží doklad, jak ho payload říká — reference, výchozí hodnoty jako ve formuláři (níže), validace a výpočet `DocDocument`, **žádné odvozování ze signálů** (místo plnění z DIČ, kód a režim DPH, doklad neplátce, převzetí rekapitulace, odhad zaokrouhlení, vynechání řádků, heuristiky validátoru, učení kódů); hodnoty DPH jsou záměr, `vat.pct` se nepoužije, blok `_resolve` pokyn nečte vůbec (info `resolve_ignored`, #166 D32). **Zaokrouhlení a `totals`** (#166 D25–D28, `tasks/doc-totals-rounding-explicit.md`): mód zaokrouhlení je ve formátu výslovný (`totals.totalRoundingMode`, `vat.roundingMode`; názvy ↔ kódy jen `RoundingModeNames`) — pokyn ho bere z payloadu (chybí = na haléře; při zapnuté automatice platí automatika a jiný uvedený mód dá varování `total_rounding_mode_ignored`), návrh ho odhaduje jen bez uvedené hodnoty. Číselná pole `totals` jsou v pokynu **kontrolní součet**: rozdíl proti hlavičce uloženého dokladu nad 0,01 = 422 `totals_check_failed`, nic se neuloží, náhled hlásí totéž; jediné porovnání je `TotalsCheck`, nikdy vlastní přepočet. Generátor, který částky nepočítá, `totals` neposílá. **Návrh** (pošta — `AnalysisController::previewMessage`, `MessageProposalApplier`, `dataset-verify`; REST jen s `applyOptions.interpret: true`) jde vstupem návrhu `Interpret\DocumentProposal` — interpretace → založení chybějících záznamů → pokyn → učení (další odrážka). Nové odvození patří jen do tříd interpretace, ne do applieru. Chyba `DocDocument::validate()` při uložení je 422 `validation_failed` s nálezy v `_resolve.issues` (cesta v canonicalu přes `DocumentIssuePaths`), ne `internal_error`; náhled pokynu ji ukáže předem. Importní mód (`applyOptions.importNumber`) je vždy pokyn a nese jen historii — **žádné výjimky z validace**; `importNumber` v návrhu = `import_requires_instruction`. Invariant „co uloží formulář, uloží pokyn“ hlídají `DocumentRoundTripMatrixTest` (tvar exportu) a `DocumentInstructionPayloadTest` (tvary, které export nevyrobí). Viz `docs/exchange-format.md` § 3, § 10
- **Interpretace dokladu a vstup návrhu** (#166 D51–D55, D59–D62, `tasks/doc-interpretation-extract.md`, `tasks/doc-interpretation-switch.md`): co návrh odvozuje z papírové podoby, žije v `modules/core/exchange/src/Document/Interpret/` — `VatInterpretation` (kontext DPH návrhu, kódy, doklad neplátce a mimo české DPH, volby DPH), `RecapInterpretation`, `RoundingInterpretation`, `RecordMatching` (hledání podle údajů, volby uživatele, `autoCreateMode`), `PendingRecords` a `SupplierCodeLearning` (zapisují), `ProposalDefaults`, `ProposalReport`, `PaperChecks` (kontroly předlohy; `validate()` je prokládá kontrolami payloadu z `DocumentValidator`). `DocumentInterpreter::interpret()` čte, nezapisuje a vrací `InterpretedDocument`: **hotový doklad** = úplný pokyn (reference číslem, hodnoty DPH a zaokrouhlení uvedené, výchozí hodnoty výslovně včetně `null`, `totals` bez částek, bez signálů a `_resolve` — skládá `FinishedDocument`), zprávu (`report`), `pending`, `rowMap`, `learn`. **Vstup návrhu `DocumentProposal`** (pošta, ISDOC, `dataset-verify`, REST s `interpret: true`): `preview()` = interpretace + náhled pokynu nad hotovým dokladem (`computed`); `apply()` = v jedné transakci založení záznamů z `pending` → `DocumentApplier::apply()` → učení dodavatelských kódů → vazba zprávy na doklad (chyba vrátí i založené osoby; idempotenci podle zprávy pošty a zámek `source.ref` přes commit drží vstup návrhu); `interpret()` = hotový doklad a zpráva bez uložení (REST `POST /_exchange/docs/document/interpret`). Odpověď návrhu = papírová podoba + `_resolve` + `savedDocId`, cesty do původního payloadu (nálezy pokynu přes `rowMap`). **Applier pravidla interpretace nevolá** (D62) — co čtou obě strany, je ve sdílené vrstvě `Document\PayloadContext` (typ, registrace DPH, datum sazby, oprava, kurz, kontext DPH pokynu), `PayloadResolve` (reference, ověření kódu DPH z payloadu, rekapitulace, plán uložení `basePlan()` / `plan()`) a `SourceRefLookup`. **Meze formátu zavřené** (D60, D61): `rows[].unit` text = systémový kód, číslo = id jednotky; `supplier.bankAccount.ref` = id účtu partnera (`null` = bez vazby, bez klíče přesná shoda čísla; účet jiné osoby `bank_account_person_mismatch`; návrh z pošty referenci zahazuje jako `source.ref`). Testy návrhu staví interpretaci nad týmiž mocky v `TestableDocumentApplier` (`InterpreterFixture::proposalOf()`). Viz `docs/document-interpretation.md` (§ 3 hotový doklad, § 4 kroky, § 12 REST), `docs/exchange-format.md` § 3
- **Výchozí hodnoty dokladu na jednom místě** (#166 D40–D50, `tasks/doc-defaults-shared.md`): co formulář předvyplní novému dokladu a řádku, doplní i pokyn, když to payload neuvádí — **jedním kódem** v `docs.core` (`Defaults\DocHeadDefaults`: měna, způsob úhrady, režim DPH, datum vystavení, registrace DPH platná k datu, vlastní účet, automatické zaokrouhlení; `Defaults\DocRowDefaults`: pohyb, text / jednotka z karty položky, množství 1, kód DPH — u prodeje v tuzemsku z **daňové skupiny položky** k datu sazby řádku, jinak první kód nabídky; skupina bez kódu k datu nechá řádek bez kódu — a **po kódu** cena podle režimu dokladu, chybějící dopočtená sazbou kódu řádku, #223, `docs/vat-calculation.md` § 1.2; totéž pravidlo dává cenu řádku předpisu periodické fakturace, kde kód zůstává prázdný a určí ho až faktura). Volá je hook formuláře (`applyNewRecordDefaults`) i `DocumentApplier` přes adaptér `InstructionDefaults` (pracovní kopie payloadu hned po normalizaci — výchozí hodnoty tak vidí kontext DPH i validace cílového stavu). **Nová výchozí hodnota patří do společné třídy**, ne do hooku ani do applieru; rozdíly mezi typy řídí atributy `docTypes` (`vat`, `own_bank_account`, `series_binding`), ne podtřída formuláře. Kontrakt tříd: doplňuje se jen **chybějící klíč**, přítomný vyhrává i s `null`. Ve formátu **chybějící klíč = výchozí hodnota, `null` = záměrně prázdné** (`"vat": {"code": null}`); `DocumentExporter`, generátor demo sady a `CorrectiveDocBuilder` proto píšou `null` výslovně u prázdného pole s výchozí hodnotou. Importní mód nedoplňuje datum vystavení ani obsah řádku (kód DPH, cena, text, jednotka, množství), pohyb ano. Odpověď pokynu nese `_resolve.defaults` (`[{path, value}]`, náhled i uložení; payload vrací, jak přišel). Povinnost polí v pokynu hlídá `DocDocument::validate()` pro cílový stav — validátor jen pokladnu vázaného typu a směr pokladního dokladu. Pohyb: řádek s položkou podle `applyRowOperations` a typu položky, bez položky první pohyb nabídky (výchozí pohyb mapy si drží jen návrh). Invariant „minimální pokyn = formulář bez zásahu uživatele“ hlídá `DocumentFormInstructionInvariantTest` (cesta formuláře přes skutečný `FormController`). Viz `docs/document-system.md` § 12c, `docs/exchange-format.md` § 3 „Výchozí hodnoty pokynu“, § 11
- **Reference ve formátu dokladu** (#166 D30–D39, `tasks/doc-format-references.md`): každý odkaz na záznam v `shpd.docs.document.v1` je **jedno pole s referencí** (`42` | `"@klíč"` | `"@sloupec:hodnota"`) — strany a položky (reference, nebo objekt s `ref`; osoba i přes `"@company_id:…"` / `"@vat_id:…"`), `numberSeries`, `payment.ownBankAccount`, `cashDesk`, `dimensions.<id>`, `rows[].account`, `vat.registration`, `correction.originalDoc`, `partner` (hlavička účetního dokladu a typů vázaných na pokladnu) a `rows[].partner` (`tasks/doc-format-partner-fields.md`: jen přes `ref` v obou režimech; `partner` na faktuře = `partner_not_supported`, u pokladního dokladu má přednost před stranou a jiná osoba než strana je v pokynu `partner_conflict`). Hledá je jen `ReferenceResolver`; tvar referencí formátu (rozbalení strany a položky na objekt s `ref`, identifikující údaje, čtení položky řádku z obou tvarů) drží `Document\CanonicalReferences` — žádné vlastní `$row['item']['ourCode']` ani hledání podle jména mimo resolvery návrhu. **Pokyn** hledá jen přes reference a **nic nezakládá**: nenalezená / nejednoznačná / špatně zapsaná reference je nález s kódem resolveru a 422 `validation_failed`, strana nebo položka jen údaji `reference_missing`, jednotka jen přesný `system_code` (`unit_not_found`), `_resolve` se nečte vůbec — payload s blokem projde s jedním info `resolve_ignored`. **Návrh** hledá podle údajů jako dřív, `ref` má přednost, volby `_resolve.partner` / `_resolve.rows[].partner` platí jen bez pole; obohacení z historie píše `item.ref` a účet `"@číslo"` (`enrichment.suggested` nese holé hodnoty). **Dočasné signály návrhu** (D39): `rows[].item.ourCode`, účet holým číslem a `vat.registrationCountry` zůstávají ve schématu jen pro uložené návrhy z pošty — pokyn je odmítá (`signal_not_allowed`). `DocumentExporter` a generátor sad píšou reference přirozeným klíčem (strana `{ref: "@person_id", …data}` — data jsou dobový snapshot importního módu; partner hlavičky účetního dokladu stejně polem `partner`, partner řádku `"@person_id"`), generátory dokladů id; záznam bez hodnoty klíče = varování dumpu a pole se vynechá. Schéma má dvě kopie (`.jsonc`, `.json`); profil pošty nese jeho papírovou podobu (další odrážka). Viz `docs/exchange-format.md` § 5 „Reference na záznamy“, § 11 „Doklad skriptem“
- **Schéma pro model = papírová podoba dokladu** (#166 D63–D66, `tasks/mail-profile-paper-schema.md`): výstup modelu při analýze pošty se validuje proti **projekci** schématu dokladu bez toho, co papír nenese — reference na záznamy, pole určená skriptům a generátorům, volby uložení. Co to je, říká značka u vlastnosti **v jediném schématu** (`.jsonc` i `.json`): `"x-paper": false` = v papírové podobě není, `"x-paper": { … }` = má tam uvedené schéma (`rows[].unit` jen text, `rows[].account` holé číslo); projekci mechanicky odvodí `Schema\PaperSchema` (core.exchange; strana a položka jen objektem, osiřelé `$defs` pryč), validace formátu značku ignoruje. Signály D39 v projekci zůstávají. Projekci nese `output_schema` profilu pošty (`czech_general.jsonc`, větev dokladu) — **nepíše se ručně**, přepíše ji `php scripts/profile-paper-schema.php`; pole mimo ni ve výstupu modelu je `schema_error` celé analýzy (`OutputParser`), zahazování `source.ref` a reference účtu partnera zůstává jako pojistka. Projekcí se validuje **jen výstup modelu** — uložené návrhy, náhled a hotové doklady nesou pole mimo ni a jdou plným schématem. Model schéma nedostává (řídí se ukázkou v promptu). **Změna schématu, proti kterému se validuje výstup modelu (`output_schema` profilu, tedy i nové pole schématu dokladu bez značky) = nová verze promptu**: `ds-upgrade` synchronizuje profil podle `prompt_version` a profil přežije `ds-reset`, takže bez nové verze se schéma na existující zdroje dat nedostane — `ProfileSchemaDriftTest` má u verze zapsaný otisk celého `output_schema` (`Schema\SchemaFingerprint`) a změnu bez nové verze shodí. Tentýž otisk nese záznam běhu evaluace (`effective.schemaHash`, souhrn běhu, `sameSchema` v porovnání). Viz `docs/exchange-format.md` § 5 „Papírová podoba“, `docs/document-interpretation.md` § 2, `modules/core/mail/docs/ai-prompts.md` → Output schema
- **Idempotence pokynu — `source.ref`** (#166 D7, D46, `tasks/doc-apply-idempotence.md`): doklad nese identifikátor ze zdrojového systému (`source.ref` vedle `source.kind` → sloupce `source_kind` + `source_ref` hlavičky, index `idx_source` — kontrakt původu záznamu, `docs/table-definitions.md` → Původ záznamu) a **opakovaný pokyn se stejnou dvojicí vrátí existující živý doklad beze změny** — 200, `savedDocId`, `_resolve.summary.status = "alreadyApplied"`, info `already_applied` (`docId`, `docNumber`); obsah se neporovnává ani neposuzuje (dohledání běží před validací), doklad v koši neblokuje, víc živých = nejnovější. Klíč čte jen `Document\SourceRef` (obě hodnoty neprázdné řetězce, shoda **přesná** včetně velikosti písmen — collation sloupce dává jen kandidáty); `ref` bez `kind` = `source_kind_missing`, jiný typ dokladu = 422 `source_ref_conflict`. Souběh hlídá pojmenovaný zámek MariaDB podle klíče (`GET_LOCK`, držený přes commit; po 10 s 409 `source_ref_busy`) a druhé dohledání jako první dotaz transakce — ne `FOR UPDATE` (zámek mezery indexu by blokoval souběžné importy sousedních identifikátorů); uvnitř cizí transakce si souběh hlídá volající. `/preview` existující doklad hlásí nálezem, `replaceConcept` cílový koncept z dohledání vylučuje a `source_ref` bere z payloadu, importní mód beze změny. **Návrh z pošty klíč nenese** — papírová podoba schématu pole nemá a `MessageProposalApplier` i náhled zprávy `source.ref` zahazují (pojistka). Druh zdroje pro skripty přes REST je `api`. `DocumentExporter` `source.ref` píše; případy matice round-tripu ho nést nesmí. Viz `docs/exchange-format.md` § 5 „Idempotence pokynu“, § 10 „Idempotence a souběh“, § 11, § 12
- Child tabulky sync: bez `id` = INSERT, s `id` = UPDATE, chybějící = DELETE
- **Zámek záznamu** (`documentLockProviders: [{table, class}]` v `module.jsonc`, #55 D24): providery jedou na `DocumentRegistry` (plní `DocumentLoader`), vynucuje `TableGateway` po `validate()` (chyba `_form` kód `locked`), `deleteDocument` (`DOCUMENT_LOCKED`), generické CRUD, `DocStateTransitionFilter` (žádné přechody) i `reaccount`. Import mód (`Document::isLockExempt`, `_importNumber`) providery nevolá; `_forceUnlock` jen CLI + log. UI dostává `lock {locked, reasons[]}` v `doc_states` / `detail`. Zamykatelná entita = `locked` + `locked_at` + `locked_by` (`LockStamp`, `CurrentUser`). Viz `docs/document-system.md` §16
- **`created_by` a autor dokladu** (#93): auditní `created_by` plní `TableGateway::saveDocument` z `CurrentUser` — jen insert, jen tabulka se sloupcem (gateway k tomu potřebuje `tableDef`), a **přítomný klíč (i `null`) se nepřepisuje**; strojový kontext nechává NULL. Doklady `created_by` nemají — nesou editovatelný `author` („Vystavil“ na tisku), jehož výchozí hodnotu při vzniku určuje `DocAuthorResolver` (docs.core): explicitní klíč → přihlášený ne-systémový uživatel → `auto_author` číselné řady → nastavení `docs.autoAuthor` → NULL. Exchange: `applyOptions.author`. Viz `docs/document-system.md` → Kdo plní `created_by` / Autor dokladu
- Document třídy: registrace v `module.jsonc` (`documentClasses`), polymorfismus přes `typeColumn`. **Třídu při uložení vybírá jen `TableGateway`** (#200 D1–D3): u nového záznamu podle typu v datech (formulář ho u insertu předá z těla požadavku, i když je sloupec `system`), u existujícího podle typu **uloženého záznamu** — payload se pro výběr nečte; po `validate()` musí třída odpovídat efektivnímu typu v datech, jinak chyba `document_type_mismatch` na `_form` a nic se neuloží (výběr bez instancování `DocumentRegistry::documentClass()`). Volající, který zakládá záznam polymorfní tabulky, proto typ do dat dává vždy. Viz `docs/document-system.md` § 8
- **Kód DPH řádku** (#164, `tasks/vat-codebook-revision.md`): položkový řádek dokladu s DPH má tři stavy — kód **v rekapitulaci** (i osvobozený s nulovou daní), kód **„Mimo DPH“** `cz-000` (kategorie `outOfScope`: řádek není plněním, je mimo rekapitulaci a v částce dokladu vždy, i u převzaté rekapitulace) a **bez kódu = nevyplněno** (`vat_code_missing`: varování v rozpracovaném dokladu a při uložení řádku, chyba při potvrzení — i v importním módu, #166 D22; doklad Bez DPH kódy nenese). Jediné místo pravidla je `VatLineScope` (docs.core) — `empty($row['vat_code'])` znamená jen „řádek nemá kód“, otázka „patří do rekapitulace“ jde vždy přes `VatLineScope::inRecap()`; jediný znak „mimo rekapitulaci“ je kategorie kódu (`VatRateResolver::isOutOfScopeCode()`). Kódy „Bez daně“ zanikly: přijatý doklad od neplátce v tuzemsku vzniká v návrhu celý Bez DPH s řádky bez kódu (interpretace `VatInterpretation`, druh `supplierNonPayer`), 0 % v tuzemsku se v návrhu odvodí jako `cz-114` „Osvobozeno“, `cz-000` se neodvozuje; pokyn kód neodvozuje vůbec (#166). **Kód ze skupiny položky platí k datu, ke kterému řádek vznikl** (#223 U37–U42): po změně data se nepřepisuje — řádek prodeje v tuzemsku, jehož kód dává daňová skupina položky v jiném období než k datu sazby řádku, dostane varování `vat_code_group_changed` (vždy jen varování, i při potvrzení; importní mód ne) a stejnou nápovědu pole ve formuláři řádku; jediné místo pravidla je `DocRowDefaults::staleGroupCode()`. Viz `docs/vat-calculation.md` § 1.1, § 1.2, `docs/document-interpretation.md` § 6
- **Datum sazby DPH** (#159 task A, `tasks/vat-rate-date-core.md`): procento DPH řádku dokladu a řádku rekapitulace se **nezadává** — vždy se odvodí z kódu DPH a data sazby (`vat_pct` je jen uložená hodnota; žádné pole procenta ve formuláři). Datum sazby dává přepínač hlavičky `vat_rate_source` (`docs.core.vatRateSources`): 0 automaticky (opravný doklad k datu původního plnění, jinak DPPD → DUZP → datum vystavení), 1 vlastní datum dokladu (`vat_rate_date` hlavičky), 2 vlastní datum na řádcích (`vat_rate_date` řádku dokladu i rekapitulace); data mimo svůj režim se při uložení mažou, nedaňový doklad a doklad bez DPH má vždy 0. Jediné místo pravidel je `VatRateDates` (docs.core) — nikdy vlastní `vat_dppd ?? vat_duzp`. Procento se odvozuje v `DocDocument::computeAmounts()`, `takeOverVatRecapitulation()` a při uložení řádku ze sub-formuláře; `persistRowComputedColumns()` ho propíše i při uložení hlavičky bez řádků. Kód bez sazby k datu (`vat_rate_missing`) je chyba při potvrzení, v importním módu a při uložení řádku, v rozpracovaném dokladu varování. Nabídka kódů (`DocHeadVatContext::vatCodeOptions()`) je k datu sazby řádku s procentem v popisku; kontext hlavičky dává `effective_rate_date`. DPPD dokladu směru prodej následuje změnu DUZP (`VatRateDates::followObligationDate()`). Období DPH, KH a zámky datum sazby nečtou. **Výměnný formát** (task B, `tasks/vat-rate-date-exchange.md`): `vat.rateSource` (`auto` | `document` | `rows`), `dates.vatRateDate`, `rows[].vat.rateDate`, `vatRecap[].rateDate`; `DocumentApplier` skládá hlavičku pro `VatRateDates` (`vatRateHead()`) a kód DPH, sazbu i předmět plnění hledá k datu sazby **řádku** (`lineRateDate()`), místo plnění, registrace k datu a období zůstávají u DUZP (`taxPointDate`); datum mimo režim = info `vat_rate_date_ignored`; exporter vypisuje přepínač jen mimo automatiku a data jen vyplněná. Viz `docs/vat-calculation.md` § 5.2, `docs/exchange-format.md` § 5 „Datum sazby DPH“
- **Druh dokladu** (#197 D7, `tasks/doc-kinds.md`): uživatelské třídění uvnitř typu dokladu — číselník `docs_core_kinds` (přirozený klíč `code`, druh patří jednomu typu), na řadě režim `doc_kind_mode` (`none` / `fixed` / `choose`, cfgItem `docs.core.docKindModes`) a výchozí druh, na hlavičce `doc_kind`. Čte jen `DocKinds` (docs.core) — nabídka, režim řady, výchozí druh; výchozí hodnota je v `DocHeadDefaults` (opravný doklad druh původního dokladu, jinak řada; bez druhu se klíč nepřidává). Režim řady řídí formulář a výchozí hodnotu, **validace dokladu ho nevynucuje** — hlídá jen existenci, koš a typ dokladu (`doc_kind_type_mismatch`). Výměnný formát: pole `kind` (reference, mimo papírovou podobu), chybějící klíč = druh z řady a `_resolve.defaults`, `null` = bez druhu; **návrh druh neodvozuje** a hotový doklad interpretace klíč nepřidává (jediná výjimka z úplnosti hotového dokladu). Druhy nese sekce `setup/` datových sad (`doc_kinds.jsonc`), režim a výchozí druh řady ne. Na zaúčtování druh zatím vliv nemá (pravidla účtování — #197 etapa 2). **Použitý druh nejde do koše** (#197 U8, `tasks/doc-kinds-fixes.md`): přechod do Smazáno odmítne `DocKindDocument` (`in_use`), když druh nese doklad nebo řada mimo koš — archivuj ho; přechody stavů druhů jdou přes dokument. **Číselná řada dokladů smí mít `%C` s prázdným kódem** (#197 U7) — místo pravidla „`%C` vyžaduje kód“ (`NumberPattern::validate(…, codeRequired: false)`; zakázky a druhy smluv ho drží) hlídá `NumberSeriesDocument` kolizi čísel: živá řada nesmí po dosazení kódu (`NumberPattern::withCode()`) dávat stejný vzorec jako jiná živá řada téhož typu (`number_collision`). Viz `docs/docs-mvp.md` § 5.9, `docs/exchange-format.md` § 5
- **Doklad převzatý importem** (#171 U11): trvalý sloupec hlavičky `imported` nastaví `DocDocument` při vzniku dokladu v importním módu (`_importNumber`); pozdější úprava ho nemění a hodnota z payloadu se nebere. Handlery a kontroly, které na převzatou historii reagovat nemají, čtou tenhle sloupec — marker `_importNumber` handler nevidí a `source_kind` import spolehlivě neříká. Viz `docs/document-system.md` § 8b
- **`documentEventHandlers` / `stateChanged`**: handler dostane událost změny stavu, **jen když Document třída tabulky přechod sama naplní** (`$this->stateTransition = [old, new]` v `beforeSave` — sdílený helper `Document::trackStateChange`, volat jako první; gateway nic nedopočítává) — jinak se nikdy nezavolá a nic to nehlásí (učení pravidel odesílatelů tak od července neběželo). U nové registrace ověřit integračním testem přes `TableGateway`; unit test, který handler volá napřímo, to nepokryje. **Insert rovnou mimo Koncept** (import, „Vystavit a uzavřít“) dává přechod `0 → X` — handler, který reaguje na vstup do stavu, musí počítat i se starým stavem 0, jinak tuhle cestu tiše mine (učení pravidel štítků z „Vystavit a uzavřít“ tak od srpna neběželo). Viz `docs/document-system.md` §8b
- PHP třídy modulů: `modules/{skupina}/{modul}/src/`, namespace `Shipard\Module\{Skupina}\{Modul}\`

- **Opravný daňový doklad** (#92 task A, `tasks/corrective-doc-core.md`): faktura vydaná s příznakem `corrective` na hlavičce, ne nový typ — typ s příznakem říká `docTypes[].corrective`, čte jen `DocTypes::isCorrective()`. Skupina sloupců `correction` (odkaz na původní doklad nepovinný, jeho číslo, datum plnění, důvod opravy); `DocDocument::applyCorrectiveColumns` denormalizuje číslo a datum z původního dokladu a na typu bez příznaku / při vypnutém příznaku sloupce nuluje, `validateCorrective` hlídá odkaz (vždy) a při potvrzení stav i partnera původního dokladu a důvod opravy — i v importním módu (#166 D22). **Sazba DPH se hledá k datu plnění původního dokladu** — automatické datum sazby `VatRateDates::automaticDate()` (řádek, rekapitulace, kontrola převzaté rekapitulace); období DPH, KH a zámky dál čtou `vat_duzp`. Kurz z lístku se u opravného dokladu nepřepisuje, formulář ho převezme z původního dokladu. Lookup `DocsHeadsLookup` (jen V pořádku), sekce Oprava v tabu Nastavení FVB, detail s odkazem z obou stran. Saldokonto, účtování ani DPH výstupy se nemění. Viz `modules/docs/core/README.md` → Opravný daňový doklad, `docs/vat-calculation.md` § 5.2. **Task B** (`tasks/corrective-doc-exchange.md`, D6, D10): canonical nese blok `correction` + pin `_resolve.correction`; `DocumentApplier::correctionDecision()` (jedno dohledání původního dokladu per canonical — pin, jinak číslo mezi doklady téhož typu V pořádku) krmí `transform()`, datum sazby (`vatContext()` → `rateDate`), kurz (`exchangeRateDecision()` lístek nečte: kurz původního dokladu nebo prázdný) i náhled; blok na typu bez příznaku = `correction_not_supported`. Exporter blok vyváží a opravné doklady řadí až za běžné doklady typu (seed obnoví odkaz podle čísla). Akce **Vystavit opravný doklad** (`detailActions` jen V pořádku + typ s příznakem) → `POST /_docs/corrective` → `CorrectiveDocService` (`modules/docs/core/src/Corrective/`): `CorrectiveDocBuilder` složí canonical z DB (ne přes exporter; záporná množství, bez `totals` / `vatRecap`, zdroj `correctiveDoc`) a uloží ho applier; frontend otevře koncept ve formuláři, tlačítko je po dobu volání zablokované. **Task C** (`tasks/corrective-doc-outputs.md`, D8, D9): tisk s titulkem opravného dokladu, číslem původního dokladu a důvodem opravy (`docs/prints.md` § 4.1) a ISDOC typ 2 / 3 (`docs/einvoice.md` § 4)

### Editační formuláře — `select` vs `lookup`
- **`select`**: enumy (`enumInt`/`enumString`) a malé cfgItem-based číselníky. Options se předají v `FormDefinition`.
- **`lookup`**: FK na velké tabulky (Osoby, Adresy, Položky…) s typeahead vyhledáváním. Klient volá `GET /_ui/lookup/{table}/search`, server pre-resolvuje vybrané hodnoty do `dataResolved`.
- Registrace lookup tříd v `module.jsonc` → `lookups: [{table, class}]`; konkrétní implementace dědí z `Shipard\Core\Form\Lookup\TableLookup`.
- Cascade filtery (např. partner → adresy partnera) jdou přes existující `recalculate` flow; žádný extra mechanismus.
- Lookup pole podporují inline **edit** (tužka u vybrané hodnoty) a **create** („+ Vytvořit nový“ v dropdownu) přes vnořený `FormDialog`. Opt-in přes `editForm`/`createForm` flagy v lookup definici. Přidaný `editTriggers` flag (default false) ovládá, zda edit detailů triggerne recalculate v rodiči — zapíná se tam, kde edit propisuje data zpět do rodiče (položka → řádek). U Partnera vypnutý, jinak by edit detailů vynuloval adresu/banku přes destruktivní cascade.
- Flag `createDefaults` (opt-in): „+ Vytvořit nový“ se předvyplní podle formuláře, ze kterého se zakládá — `TableLookup::createDefaults($parentRow, $parentHead)` + `POST /_ui/lookup/{table}/create-defaults`; data rodičů bere `LookupInput` ze Svelte contextu `form/formContext.js` (vzor `AssetsLookup` — karta majetku z řádku faktury).
- `lookup` element **nelze** umístit do `inline` skupiny.
- **`multilookup`** (#176, `tasks/form-multilookup.md`): víc záznamů
  z velké tabulky — vazba M:N. Hodnota ve formuláři je seznam id, úložiště
  **child tabulka** rodiče z `childTables` (`column` prvku = její
  `dataKey`), ne JSON sloupec. Vazbu (odkazový sloupec podle `reference`,
  jinak `refColumn`; pořadí `order_pos`) odvozuje `MultiLookupBinding`,
  převod seznam ↔ řádky dělá `FormController` a klíč při uložení pustí jen
  podle prvků aktuální definice formuláře — formulář bez prvku vazby
  nesmaže (chybějící klíč ≠ prázdný seznam). `dataResolved[column]` je
  seznam položek, vždy celý. Ostatní sloupce vazby prvek nespravuje (jejich
  úprava = sub-tabulka); úprava ani založení záznamu z pole není. Hledá
  týmž `TableLookup` jako `lookup`. `TabBuilder::multiLookup()`, frontend
  `MultiLookupInput.svelte`; deklaraci hlídá `FormContractTest`.
  Viz `docs/edit-forms.md` §4.7b a cookbook recept 22.
- Detailně viz `docs/edit-forms.md` kapitola 22.

### Editační formuláře — virtuální pole
- Pole formuláře, které není sloupec tabulky ani pole strukturovaného
  sloupce (JSON sloupec, jehož klíče zná až formulář), dává formulář
  metodou `TableForm::virtualFields(array $data): array` — klíč **začíná
  podtržítkem**, hodnota skalár nebo `null`, vrací se všechna pole i právě
  skrytá. `FormController` je přidá do `data` v `meta`, odpovědi `save`
  i `recalculate` (tam jen chybějící) a při `save` pustí do dat gateway
  **jen klíče, které formulář vyjmenuje**. Frontend se nemění.
- Zapsat je musí **Document třída** tabulky: v `beforeSave()` klíče z dat
  vždy vyjme (gateway data nefiltruje) a hodnotu uloží do skutečného
  sloupce; validační chyba jde na pole `_<název>`.
- Kde klíče říká schéma, patří strukturovaná pole (`<sloupec>.<pole>`),
  ne virtuální. Viz `docs/edit-forms.md` kap. 28, cookbook recept 23.

### Editační formuláře — obsah jen ke čtení (`content`, ne HTML)
- Formulář **HTML neposílá** (#150 D82): prvek `html` a `TabBuilder::html()`
  zanikly, frontend ve formuláři nemá `{@html}`; hlídá `FormContractTest`.
- Jednoduchý obsah (nápověda, text, hláška, vlastnosti, prázdný stav) =
  `TabBuilder::content([bloky])` — bloky kontraktu detailu
  (`DetailContent::SHARED_TYPES`, vč. `hint` = šedá nápověda bez tučného),
  kreslí je sdílená `components/content/ContentBlock.svelte` jako v detailu.
  Složitější obsah = pojmenovaná komponenta (`formComponents.js`; formulář
  dokladu `docVatRecap` nad `VatRecapTable`, `docParties` nad `PartyCard`).
- Texty těchto prvků jdou z katalogu `<modul>.formTexts` přes
  `TableForm::formText(katalog, klíč, anglický fallback, params)` — literální
  argumenty, fallback = holé `name` katalogu (`FormTextsCatalogTest`); názvy
  tabů a sekcí PHP formulářů zůstávají do #154.
- Viz `docs/edit-forms.md` §4.5–4.6 a kap. 11, `docs/design-system.md` §12.

### Editační formuláře — sub-tabulky
- Tab typu `subtable` (`TableForm::subtableTab()`) zobrazuje child tabulku; **sloupce
  i buňky definuje server** přes `GET /_ui/form/{parentTable}/subtable/{tabId}/{parentId}`
  → `TableForm::renderSubtable(FormTab $tab, array $rows, array $parentData)` na
  **rodičovském** formu. Default z `TableDefinition` dětské tabulky (`setTables()`),
  overridy: `DocsHeadsFormBase` (řádky dokladu), `AccountingDocsForm` (kontace),
  `PersonsForm` (kontakty / adresy / účty).
- **Řádek na dvou linkách** (#209 D174): renderer smí vrátit nepovinné
  `title_column` (id sloupce s názvem řádku — řádky dokladu a kontace
  `description`; controller neznámé id zahodí). Sub-tabulka užší než
  `SUBTABLE_STACK_BELOW` (`64rem`, měří `FormSubTable.svelte` svou šířku,
  ne okno) pak kreslí záznam jako vlastní `<tbody>`: název nad ostatními
  sloupci, čísla dál ve sloupcích pod hlavičkou. Rozdělení sloupců jen
  čistými funkcemi `form/subtableStack.js`; `data-testid="subtable-row"`
  je ve dvou linkách na `<tbody>`.
- **Pořadí, zámek a vnoření řádků** (#222, obecná vrstva): pořadí nového
  řádku dává `Document::assignOrderPosition()` (na konec rodiče) — vlastní
  `MAX + 1` se nepíše; řádek bez vlastních stavů, který se řídí rodičem,
  zamyká potomek `Core\Document\AbstractParentStateLockProvider` (řádek ob
  jednu úroveň přes `stateHolderIds()`); `/move` se ptá providerů **dětské**
  tabulky (422 `DOCUMENT_LOCKED`). Formulář řádku smí mít vlastní
  sub-tabulku — nový řádek pak po Přidat zůstane otevřený na uloženém
  záznamu (`form/subtableDialog.js` `afterRowSaved()`) a zavření dialogu
  načte řádky nadřazené sub-tabulky znovu.
- Formát čísel, částek a dat v buňkách **jen** přes `SubtableCellFormatter` — nepřidávat
  další privátní `formatMoney()`; datum bere jazyk formuláře (`$this->language`, #133 D73). Boolean labely z cfgItem `core.system.formDefaults`.
- Read-only rodič → `FormDialog readOnly` (jen Zobrazit); mazání přes `ui/ConfirmDialog`
  → `POST …/subtable/{tabId}/{parentId}/delete` = `TableGateway::deleteDocument` dětské
  tabulky (zámky, `afterDelete` = přepočet hlavičky), **ne** generické `DELETE /{table}/{id}`.
  Detaily `docs/edit-forms.md` kapitola 15.

### Editační formuláře — polymorfismus per typ
- Formuláře nad polymorfní tabulkou (např. `docs_core_heads` s `doc_type`)
  se registrují přes `typeColumn` + `classes` + `defaultClass` v
  `module.jsonc` → `forms[]`. `FormLoader::mergeForms()` slévá registrace
  z více modulů per-table (paralela k `DocumentLoader::mergeDocumentClasses()`).
- Vzor: `docs.core` registruje `DocsHeadsForm` jako defaultClass,
  `docs.invoicesOut` přidává `invno → IssuedInvoiceForm`, `docs.invoicesIn`
  přidává `invni → ReceivedInvoiceForm`, `docs.proformasOut` přidává
  `invpo → ProformaOutForm` (#79 D1), `docs.proformasIn` přidává
  `invpi → ProformaInForm` (#106 D1). Hierarchie tříd:
  `TableForm → DocsHeadsFormBase → {DocsHeadsForm,
  ReceivedInvoiceFormBase → {ReceivedInvoiceForm, ProformaInForm},
  IssuedInvoiceFormBase → {IssuedInvoiceForm, ProformaOutForm}, CashDeskFormBase → …}`;
  `IssuedInvoiceFormBase` / `ReceivedInvoiceFormBase` (docs.core) drží
  sdílený layout hlavičky a tab Nastavení vydaných / přijatých dokladů —
  nekopírovat `buildHeaderTab()` per modul. Document třídy přijatých
  dokladů dědí `ReceivedInvoiceDocumentBase` (docs.core, doporučení
  bankovního spojení dodavatele při Potvrzení).
- **Nedaňový typ dokladu**: `docTypes[].tax_document: false` (`invpo`
  a `invpi`; chybí = daňový). Jediné čtení `DocTypes::isTaxDocument()` /
  `nonTaxDocTypes()` (docs.core) — nikdy `=== 'invpo'` v kódu. Řídí:
  `DocDocument::applyDateDefaults` (DUZP/DPPD null i z payloadu),
  `DocsHeadsFormBase::isTaxDocument()` (skrytá pole, bez defaultu DUZP),
  `VatRateDates` (sazba k datu vystavení, přepínač data sazby vždy 0),
  `DocsHeadsVatPeriodHandler` + `VatPeriodLockProvider` (období DPH null
  i ruční), `VatDocumentSelection` (NOT IN), `DocumentApplier` (ignoruje
  taxPointDate/vatObligationDate).
- Per-typ subclassy jsou tenké — overridují jen, co se má lišit (titulky
  přes `getFormTitle()` / `getNewFormTitle()`, do budoucna jednotlivé
  `buildXxxTab()` metody). Společná logika žije v base.
- Doklady vázané na pokladnu (`docs.cashDocs` → `cash`, `docs.cashRegister`
  → `cashreg`, #59) sdílejí v `docs.core` abstraktní `CashDeskDocumentBase`
  / `CashDeskFormBase` (úhrada jen hotově/kartou, měna pokladny, splatnost =
  vystavení, pokladna z řady — nikdy tichý výběr první řady). Směr `cash`
  per doklad (`cash_dir`), pohyby filtruje `rowOperations[].docTypes.cash.cashDir`.
- `FormRegistry::createForm($table, $data, $db, $config)` dispatchuje podle
  `$data[$typeColumn]`. Existující `{table, class}` registrace fungují beze
  změny (PersonsForm, ItemsForm, …).
- `DocsHeadsFormBase` má hook `buildExtraTabs(array $data, bool $isNew): array`
  pro přidání per-typ tabů na konec formuláře za Přílohy. Default = tab
  „Nastavení“ jen s polem **Vystavil** (`author`, #93); vlastní tab
  Nastavení pole přidává přes `addAuthorElement()` — select z
  `ActiveUsersOptions`, ne lookup (`core_system_users` hlídá `TableAccessGuard`).
  První uživatelé:
  - `ReceivedInvoiceForm` (FPB) — sekce DPH (vat_registration,
    vat_rounding_mode), Bankovní spojení (bank_account), Měna
    (home_currency readOnly), Ostatní (constant_symbol).
  - `IssuedInvoiceForm` (FVB) — sekce Měna (home_currency readOnly),
    Ostatní (bank_account, vat_registration, vat_calc_source,
    total_rounding_mode, vat_rounding_mode, constant_symbol). Hlavička FVB
    nemá partner_bank ani vat_dppd (DPPD odvozuje DocDocument z DUZP).
- Detailně viz `docs/edit-forms.md` kapitola 23.

### Přihlášení v API (fail-closed)
- **Nová routa je bez přihlášení zavřená.** `AuthMiddleware` vrací 401
  každému požadavku bez hlavičky `Authorization` (i s prázdným Bearer),
  pokud routu výslovně nevyjmenuje; kontrola v controlleru je druhá
  pojistka, ne jediná bariéra.
- **Výjimka** = rozhodnutí + řádek v `AuthMiddleware::EXEMPT` (nebo
  `OPTIONAL` — přihlášení nepovinné, dnes jen `devices.challenge`) + úprava
  výčtu v `AuthMiddlewareTest::testExemptRoutesAreAnExplicitList` + tabulka
  v `docs/auth.md`. Hlášení 401 se výjimkou neopravuje.
- **Frontend:** adresa API nesmí do `<img src>`, `<a href>`, `<iframe src>`
  ani `window.open` — prohlížeč k ní hlavičku nepřipojí. Soubor se stáhne
  přes `getBlob()` a zobrazí z object URL (`ui/AttachmentThumb`,
  `ui/AttachmentFile`, `utils/attachmentObjects.js`); výjimky jen
  `brandingUrl()` a `oidcStartUrl()`. Hlídá `apiUrlUsage.test.mjs`.
- Viz `docs/auth.md` → Přihlášení v API je fail-closed, `docs/frontend.md`
  → Soubory z API.

### Citlivá data (encrypted_text)
- Pro nové citlivé sloupce (API klíče, hesla, tokeny) **vždy** typ `encrypted_text` v JSONC schema. Nikdy plain `text`/`varchar`.
- Encrypt/decrypt se **nedělá automaticky v TableGateway** — Document class odpovídá za:
  - `beforeSave()`: pokud je pole dirty a non-null/non-empty, `DsSecretCipher::forConfig($cfg)->encrypt(...)`
  - Controller: `$cipher->decrypt($row['col'])` až těsně před použitím
- Vzor: `tests/Fixtures/Module/Test/Secrets/TestSecretDocument.php`
- **Anti-patterny:** necachuj plaintext (session/cookie/log), neposílej ho do view/template, nepřenášej v URL/query
- Form pro editaci citlivého pole: prázdné pole + placeholder `●●●●●● (zadat pro změnu)`, prázdný submit nemění hodnotu; zápis přes form save povoluje **opt-in whitelist** `TableForm::getEditableSensitiveColumns()` (jinak 400 SENSITIVE_COLUMN) — viz `docs/edit-forms.md` kap. 24
- Backup, migrace, rotace, troubleshooting: `docs/operations/secrets.md`
- **Commitované texty** (tasky, docs, commit messages): nikdy citlivé údaje z reálných dat (jména firem/osob, čísla faktur, reálné částky, názvy DS, id záznamů) — diagnostické příklady anonymizovat se zachováním poměrů; viz `tasks/README.md` → Konvence

### CLI příkazy
- **Příkazy a úlohy cronu modulů** (#172 D1–D6, `tasks/module-commands-cron.md`):
  co patří jen modulu, žije v modulu — třída v `modules/…/src/Command/`
  (namespace `Shipard\Module\<Skupina>\<Modul>\Command\`), deklarace
  `commands` (`shpd-ds`) / `serverCommands` (`shpd-server`) v `module.jsonc`;
  factory (`src/Cli/`) a ručně psaná nápověda znají jen jádro. `shpd-ds`
  nabízí příkazy modulů aktivních ve zdroji dat, příkaz neaktivního modulu
  končí chybou s id modulu (`ShipardApplication`), mimo zdroj dat je jen
  jádro; nápověda vypisuje příkazy modulů po modulech z `setDescription()`.
  Úlohu cronu deklaruje modul polem `cronJobs` (příkaz téhož modulu, slot,
  `order`, `states`) — dispatcher žádnou per-DS úlohu nezná
  (`CronJobRegistry`). Pravidla hlídá `ModuleCommandRules` nad stromem,
  tabulku úloh `CronJobRegistryTest`. Viz `docs/modules.md` kap. 5,
  `docs/cli.md` → Příkazy jádra a příkazy modulů
- `shpd-server`: `version`, `help`, `ds-create --name [--time-zone=<zóna>] [--module] [--ds-id] [--no-cron] [--real-copy] [--trial | --conversion] [--purpose=<text>]` (časová zóna zdroje dat v `main.json` — bez volby výchozí zóna země, u země bez ní povinná, #179 D2; třída dat v `main.json`: ve vývoji `free`, s `--real-copy` a v produkci `realCopy`; `--trial` = zkušební zdroj dat, `--conversion` = režim převodu (#56 D11, #185 D65; obojí najednou je chyba, bez volby ostrý), `--no-server-ai` je zastaralý alias `--real-copy`, #126 D7), `ds-delete <id> [--dry-run] [--yes]` (tvrdé smazání **volného** zdroje dat mimo produkci: granty ostatních účtů z `mysql.db` → surové databáze `<db>__raw_<n>` podle vzoru názvu (#185) → databáze → DB uživatel → adresář; potvrzení opsáním ID, `--yes` pro úlohu dashboardu; reálná kopie bez `ds-class set free`, režim `production` i běžící úloha dashboardu = odmítnuto, žádný `--force`; opakovatelné po částečném selhání; #103 D68–D69, `tasks/ds-delete.md`), `ds-list [--json]` (přehled zdrojů dat: třída, účel, původ, země, časová zóna a odkud je, moduly, cron, stav, ve vývoji serverové AI — jediný zdroj přehledu i pro Clauda, bez tajemství, #126 D10; `--json` nese i `rawDatabases` = počet surových databází podle vzoru názvu, #185), `dev-ai-key --set-key|--status` (serverový AI klíč `/etc/shipard/secrets/dev-ai-<platforma>.key` pro vývojové DS s třídou `free`; jen režim `development`), `dev-update-check [--json]` (zastaralost checkoutu vůči `stable` na GitHubu: anonymní HTTPS fetch z pevné URL do `refs/remotes/origin/stable` / `refs/shipard/upstream/stable` podle `origin`, cache `/opt/shipard/run/dev-update/state.json` pod `flock`, pojistky počítané při každém volání `notStable` / `dirty` / `notFastForward` / `jobRunning` / `missingTool` / `notChecked`; jen `development`, #129 D16–D20), `dev-update [--yes] [--job=<id>]` (kontrola + pojistky → `git -c core.hooksPath=/dev/null merge --ff-only` → `scripts/dev-update.sh` → `ds-upgrade-all` → `cron-install --check` jen varuje → nový `dev-update-check`; po merge žádná nová třída, kroky jako podprocesy s pevným `PATH`; `--job` = vlastní úloha dashboardu; jen `development`, #129 D21–D22), `test-round [--only=code,datasets,videos] [--dataset=<n|adresář>]… [--scenario=<id>]… [--eval=<varianta> --repeat=<n> --max-cost=<USD>] [--base-url=<origin>] [--detach | --follow=<id>] [--json]` (testovací kolo jedním příkazem jako úloha dashboardu `round`: kód → veřejné sady a za nimi demo sady s vlastním průchodem sekce modulu (Prodejna — jen `dataset-e2e`, #224 U25) → videa nad vlastními zdroji dat `testovací kolo — <sada>`, evaluace jen se stropem po odhadu; preflight, spuštění a sledování úlohy, exit 0 / 1 / 2 / 130; `test-round-run` = skrytý orchestrátor; `docs/test-corpus.md` § 21, #103 D130–D135), `server-init`, `cron-install [--dry-run | --check] [--keep-ds-cron]` (generátor `/etc/cron.d/shipard`; první instalace mimo produkci vypne cron všem existujícím zdrojům dat a vypíše je, #115 D10; `--check` = exit 0/1 bez výstupu a bez roota pro skripty), `dev-https [--check]` (https vstupy vývojového serveru podle sekce `devAccess` v `server.json` — výklad jen `Core\Server\DevAccess`: self-signed certifikát pro IP v `/etc/shipard/tls/dev-ip/` přes `openssl`, obnova při méně než 30 dnech nebo když adresa serveru v SAN chybí; https i adresy serveru jen na IPv4, IPv6 výslovně přes `devAccess.ipv6` — dashboard nemá přihlášení, `doctor` hlásí Shipard na globální IPv6 adrese (#183 D8); certifikát pro jméno v `dev-host/` dodává vývojář; site `shipard-https.conf` ze šablony `docs/nginx/development-https.conf`, `nginx -t` + reload s návratem při chybě; rozhodování `Core\Server\DevHttpsPlanner` sdílí `--check` i `doctor`; jen `development`, root; #183, `docs/cli.md`), `next-table-id`, `module-policy [list] [--json] | allow|revoke <modul> <ds>… | '*'` (politika modulů serveru — které zdroje dat smí zapnout modul z dalšího kořene a omezený doplněk; sekce `modulePolicy` v `server.json`, `docs/modules.md` 10.10; `allow` / `revoke` pod rootem, `revoke` modul nevypne, nesoulad hlásí i `doctor`; #201), `einvoice-render --format=isdoc --input=<canonical.json> --output=<soubor> --uuid-name=<text> [--issuing-system=<text>]` (ISDOC z canonicalu bez zdroje dat; ověření proti XSD 6.0.1 i 6.0.2, atomický zápis; exit 1 vstup / 2 schéma, nic se nezapíše — `docs/einvoice.md`, #119 D9), `hosting-sync [--dry-run] [--stats] [--users]` (pull agent hostingu: reconcile → fronta (požadavek se sekcí `conversion` = zdroj dat v režimu převodu bez cronu + `ds-module enable` + `raw-source set`, #191 D37) → stats → **identity**: odpojení zadaná na portálu a snímky identit zdrojů dat se značkou změny `tmp/hosting-identities.changed` nebo na `users_wanted` hostingu → `POST /_hosting/server/ds-users`; hosting podle nich přes `DsUserMirror` přepisuje vazby portálu `hosting_core_ds_users` — jen se zapnutým `hosting.dsUsers.mirror`, jinak vrací plán; `--dry-run` vypíše i plán vazeb, `--users` pošle snímky všech; #44 D12–D14, `docs/hosting.md` §5.2 krok 4, §6.3), `ds-state-check` (daily D8), `ds-cron [--on|--off] [--all | <id>…]` (přehled ID / Name / Cron / State a hromadný přepínač periodických úloh, #115), `doctor`, `cron --slot [--ds=<id>]` (`--ds` = jeden tik pro jeden DS: přepínač ignoruje, stav respektuje, bez zámku a heartbeatu, exit podle úloh)
- `shpd-ds` (z adresáře DS): `version`, `help`, `ds-upgrade`, `ds-setting list|get <key>|set <key> <value> [--unset]`, `ds-state [show|set <state> [--delete-after] [-y]|maintenance --on [--reason]|--off|cron --on|--off]` (`docs/ds-state.md`; `cron` = přepínač periodických úloh per DS, #115), `ds-class [show|set free|realCopy [--purpose=<text>]]` (třída dat v `main.json`; `set free` jen v interaktivním terminálu — z Claude Code ani MCP mostu neprojde, #126 D8), `ds-timezone [show|set <zóna IANA> [--yes]]` (časová zóna zdroje dat — `timeZone` v `main.json`, #179 D2: `show` zóna, původ a místní čas; `set` zapíše zónu a **uložené časy nepřevádí** — změna se ptá a bez terminálu projde jen s `--yes`, zapsání platné výchozí zóny země se neptá; funguje i ve zdroji dat s neplatnou zónou, který ostatní příkazy odmítnou; `docs/time-zone.md`), `ds-mode [show|trial [--yes]|conversion [--yes]|live [--keep-data | --empty] [--dry-run] [--yes]]` (režim zdroje dat — `operatingMode` v `main.json`, #56 D11: `show` režim, od kdy platí, co dělá `ds-upgrade`, jestli projde `ds-reset`, jestli jde resetovat z aplikace a jestli jde pošta ven — neplatná hodnota = exit 1; `trial` = zkušební, jde resetovat i na produkci, jinak jako ostrý; `conversion` = režim převodu, #185 D65, D72 — `ds-upgrade` zakládá jen schéma a systémové věci, zdroj dat jde resetovat i na produkci a akcemi Přestavět z rozhodnutí a Začít od začátku z aplikace a **neposílá nic ven** — pošta `drop`, evidence tržeb nic, #191 D33, D34; z ostrého režimu se na produkci ptá a bez terminálu projde jen s `--yes`, z převodu do zkušebního nevede; `trial` a `conversion` zapisují pod zámkem zdroje dat a nic dalšího nespouštějí; **`live` = přechod do ostrého provozu jedním příkazem**, #56 D13: vypíše plán (co bude s daty, co doplní `ds-upgrade`, pojistka pošty po přechodu, nálezy modulů `[BLOCK]` / `[WARN]` / `[INFO]`) a zeptá se — bez `--empty` `[y/N]`, s `--empty` na produkci opsat ID, `--yes` přeskočí dotaz, kontroly ne, `--dry-run` skončí u plánu; z převodu data vždy zůstávají a `--empty` je chyba, zkušební s ukázkovou sadou jen `--empty`, bez sady se v terminálu zeptá a bez něj je volba povinná; pak údržba → fronty pošty a tržeb z převodu se vyřídí pod jeho pojistkou (zbude-li něco, režim se nezmění) → s `--empty` reset i s nastavením firmy → `main.json` → `ds-upgrade` → cron zapnout, údržbu vypnout; po chybě od změny režimu dál zůstává zdroj dat v údržbě a další `ds-mode live` přechod dokončí; ostrému zdroji dat s vypnutým cronem jen poradí; zpět z ostrého jen `ds-mode trial`; `docs/ds-mode.md`), `ds-conversion [show|on [--yes]|off]` (**zastaralý alias `ds-mode` na jedno vydání**: `show` a `on` totéž co `ds-mode` a `ds-mode conversion` a vypíšou náhradu; **`off` nic nemění a končí chybou** s odkazem na `ds-mode live`), `ds-mail-safety [show [--json] | set redirect|allowlist|drop [--redirect-to=<adresa>] [--allow=<adresa|@doména>]… | unset]` (pojistka odchozí pošty zdroje dat — sekce `mail.safety` v `main.json`, jediný zápis; `show` = pojistka serveru, sekce zdroje dat, režim převodu a výsledná pojistka s původem; `set` sekci ověří a `off` odmítne — zdroj dat smí pojistku serveru jen zpřísnit; sekce, která se nepoužije, je varování; #191 D32, `docs/mail/outbound.md`), `ds-module [list [--json] | enable <id> | disable <id> [--force] | finish <id>] [--no-upgrade] [--change=<id>]` (moduly zdroje dat: `enable` jen doplněk nebo modul z dalšího kořene, `disable` jen přímo zapnutý modul mimo `install.*` a po kontrolách před vypnutím — blok přebije `--force`; zapíše `modules` v `main.json` a spustí `ds-upgrade` ve stejném procesu pod zámkem zdroje dat, tabulky vypnutého modulu zůstávají; změnu zapíše do evidence, `finish` dokončí nedokončenou, `--change` převezme změnu založenou stránkou Doplňky; pravidla ve službě `DataSourceAddons`, #170 D5, #178), `ds-secret [list|set mail-relay.password|set oidc-<id>.client-secret]` (tajemství zdroje dat v `secrets/`; hodnota jen ze skrytého dotazu nebo stdin, nikdy z argumentu; `db.password` nastavit nejde, #126 U4), `ds-secrets-health`, `ds-secrets-rotate [--dry-run]`, `values-normalize [--dry-run] [--json]` (jednorázová normalizace existujících údajů adresáře týmiž pravidly jako uložení — osoby, adresy, kontakty, účty osob a vlastní účty; jen změněné sloupce v jedné transakci, výpis změn a nevalidních hodnot bez osobních údajů; na kopiích reálných dat ostrý běh jen člověk; #118 D22, `docs/cli.md`), `alerts-run [--check=id|--all]`, `alerts-prune [--days=N] [--dry-run]`, `report-run <reportId> --fiscal-year --month-from --month-to | --period <id instance> [--detail] [--param id=hodnota]… [--pretty] [--format=json|xlsx|csv] [--output=<soubor>]` (JSON na stdout; xlsx/csv = export, xlsx vyžaduje `--output`), `report-diff <fileA> <fileB> [--strict] [--json]` (exit 0/1/2), `print-run <printId> [<recordId>] [--format=json|pdf|html|escpos|markup|receipt] [--language=cs|en|sk|de] [--output=<cíl>] [--data=<PrintData.json>] [--profile=<id>]` (tisk nad záznamem; JSON = `PrintData` na stdout, pdf vyžaduje `--output`, html `--output=<adresář>`; `--data` = render hotových dat bez databáze a builderu; u tisku pro účtenkovou tiskárnu `--format=escpos --profile=<id> --output=<soubor>` = bajty ESC/POS — bez profilu záložní s varováním — `--format=markup` = výstup šablony a `--format=receipt` = účtenka jako struktura, `docs/prints.md` §13), `print-escpos-test [--profile=<id>] --output=<soubor>` (zkušební účtenka profilu tiskárny jako bajty ESC/POS — pravítko, diakritika, tučné a dvojité písmo; soubor jde na tiskárnu přes `nc <ip> 9100` nebo do náhledu na stránce Most), `print-jobs-prune [--days=N]` (úklid tiskových úloh účtenkových tiskáren starších než 30 dní — modul `core.prints`, cron `daily`, jen ve stavu `active`; `docs/prints.md` § 14.4), `print-send <printId> <recordId> [--to=<adresa>]… [--cc=…]… [--from=…] [--language=…] [--dry-run]` (odeslání záznamu e-mailem: zpráva v Odeslané poště + řádek fronty; `--dry-run` = návrh jako JSON; bez `--to` jdou příjemci z kontaktů — povinné jen na neprodukčním serveru s vypnutou pojistkou `mail.safety`), `vat-periods-ensure [--date=YYYY-MM-DD]` (denní cron, instance tvrzení), `fiscal-years-ensure [--date=YYYY-MM-DD]` (denní cron modulu `economy.codebooks`: fiskální rok k dnešku i následující týmž pravidlem a za týchž podmínek jako `ds-upgrade` — podmínka jen `FiscalYearsProvisioning`; nerozhodnuté nastavení, režim převodu a `skipProvisioning` = nic a úspěch, rok v koši ani zamčený nevrací, rok kryjící se s jiným nezaloží; doklad uložený před vznikem roku se sám nepřeúčtuje), `vat-filing-compose --period <id instance> [--kind=regular] [--date-found=YYYY-MM-DD] | --recompute <id podání>` (podání DPH), `vat-filing-import --period=<id> --type=return|cs|rs [--kind=…] [--xml=<soubor>] [--attach=<soubor>]… [--dry-run]` (import starého podání z původního XML; `--dry-run` = rollback), `doc-reaccount <docId> [--force]` (přegenerování deníku; `--force` obejde zámek období a zaloguje), `accounting-reaccount [--from] [--to] [--synthetic=NNN | --rule=<id>] [--doc-type]… [--series]… [--dry-run] [-v]` (hromadné přeúčtování dokladů V pořádku — aspoň jeden filtr, zamčené přeskočí, jeden běh na zdroj dat; s `--rule` výsledek na pravidlo — tak ho pouští akce Přeúčtovat doklady, #197 U23), `assets-import-verify [--asset=<číslo>] [--json]` (ověření importu majetku: zlatý test daňových odpisů, účetní okruh × deník od prvního roku s vazbou, kontrola evidence × deník po letech do dnešního roku, uplynulá doba účetního odpisování jen jako upozornění; exit 1 s rozdíly), `periodic-invoicing-run [--date=YYYY-MM-DD] [--source=<id>] [--record=<číslo>] [--dry-run]` (běh periodické fakturace všech zdrojů — koncepty za splatná období; denní cron; `--source` jen jeden zdroj (zakázky `workOrders`), `--record` jen jeden záznam zdroje bez pojistky dohánění a jen se `--source`, `--dry-run` nic nezapíše; `work-orders-invoice-run [--work-order=<číslo>]` je alias `--source=workOrders` na jedno vydání, #175), `exchange-rates-import <soubor|složka> [--replace]` (nahrání kurzovních lístků `shpd.exchangeRates.list.v1`; shodný lístek beze změny, jiný obsah = konflikt, `--replace` přepíše; `docs/exchange-rates.md` §6), `exchange-rate <měna> [<datum>]` (kurz k datu podle resolveru, nebo důvod per typ lístku, proč nenalezen), `sales-registration-run [--limit=N]` (fronta evidence tržeb — doplněk `economy.salesRegistration`, cron `minute`: obnova zaseknutých + splatné tržby, výchozí limit 20; neodeslaná tržba není chyba příkazu), `sales-registration-reconcile [--days=N] [--dry-run]` (záchranná síť evidence tržeb — cron `five-minutes` před `alerts-run`: dorovná chybějící tržby dokladů V pořádku a Storno z posledních 7 dní — okno podle změny stavu i změny příznaku Kontaktní platba — s časem přechodu dokladu, u kontaktní platby s časem platby; `--dry-run` jen vypíše), `device-list [--json]` (registrovaná zařízení nativní aplikace — název, režim, platforma, stav, poslední kontakt, `deviceId`; modul `core.devices`, #177 U22), `device-revoke <deviceId> [--yes]` (zneplatnění zařízení bez UI — konečné, stejná služba jako akce Zneplatnit; neinteraktivně bez `--yes` nic nemění), `device-challenges-prune` (úklid použitých a prošlých výzev zařízení — cron `five-minutes`, i v `read_only`), `raw-load <balík> [--dry-run]` (načtení snímku cizího systému do surové vrstvy — doplněk `imports.core`: validace balíku, samostatná databáze `<db>__raw_<n>` jen pro `SELECT`, vymazání sloupců s tajemstvím z manifestu před přidělením čtení (D39), změření řádků, seznam příloh, atomické přepnutí snímku; zdroj dat `free` přijme jen balík `synthetic`; druhý otevřený zdroj převodu odmítne (D75); `--dry-run` nic nezapíše; potřebuje admin přístup k DB, `docs/raw-layer.md`, #185), `raw-list [--json]` (zdroje převodu, aktivní snímky, stav vymazání tajemství a sloupce, které jako tajemství vypadají, stav příloh, neúspěšné pokusy), `raw-att-check <kód> [--json] [--show=<N>]` (úplnost příloh aktivního snímku proti seznamu, výsledek do evidence; exit 0 kompletní / 1 nálezy / 2 není co kontrolovat), `raw-lock <kód>` (zamkne zdroj převodu — další snímek nepřijme, odemčení není), `raw-drop <kód> [--yes] [--force]` (smaže surové databáze zdroje i `raw/<kód>/`, evidence zůstává; zamčený zdroj jen s `--force`, neinteraktivně bez `--yes` nic), `raw-source list|set <kód> --transport=<druh> [--setting=<klíč>=<hodnota>]…|unset <kód>` (párování zdroje převodu se vzdáleným zdrojem v sekci `importSources` v `main.json` — jediný zápis; `set` jen po kontrole proti nabídce konektoru a registru přenosů, zdroj převodu v evidenci založí; `docs/raw-layer.md` kap. 13, #185 D54), `raw-fetch <kód> [--att] [--dry-run] [--no-maps-refresh] [--job=<id>]` (stáhne a načte snímek spárovaného zdroje jedním příkazem: balík ze zdroje → načtení jako `raw-load` → přílohy → kontrola příloh → obnova map; stažený balík se smaže vždy; `--att` jen přílohy aktivního snímku, `--dry-run` jen párování a spojení bez zápisu, `--no-maps-refresh` mapy nechá; běh se zapisuje do evidence úloh — z konzole s původem `cli`, `--job` převezme úlohu založenou akcí Načíst nový snímek a bez převzetí nic nestahuje; exit 0 hotovo a přílohy kompletní / 1 jinak; bez `--att` a `--dry-run` potřebuje admin přístup k DB), `raw-ssh-key` (veřejný SSH klíč serveru pro zdrojové servery; chybějící klíč v `/etc/shipard/ssh/` vyrobí — první běh pod rootem — a existující nikdy nepřepíše), `raw-remote-check <alias>` (`hello` na bráně zdrojového serveru: verze, jméno klienta, povolené zdroje; exit 0 / 1), `import-maps-refresh <kód> [--map=<id>] [--json]` (obnova map zdroje převodu z aktivního snímku a konektoru — položky, statistika v převáděném období a návrhy; rozhodnutí člověka nemění; exit 1 bez snímku nebo konektoru; `docs/import-converter.md` § 5, #185), `import-convert <kód> [--area=<id>] [--dry-run] [--json] [--job=<id>] [--group=<id>]… [--from=YYYY-MM-DD] [--to=YYYY-MM-DD] [--key=<klíč>]… [--limit=N]` (Převést — srovná cílové tabulky oblastí plánu převodu s rozhodnutími map: zakládá, aktualizuje, archivuje a obnovuje řádky spárované podle původu záznamu, oblast v jedné transakci; bez `--area` všechny oblasti po krocích v pořadí plánu — i zamčené, hotový krok otevře navazující —, `--dry-run` jen plán otevřených kroků a nic nezapíše; exit 0 bez nálezů / 1 nález, vrácená nebo odmítnutá oblast; **oblast záznamů** (`--area=documents`) se převádí jen s `--area`, po záznamech a jako úloha `records` v evidenci — z konzole s původem `cli`, `--job` převezme úlohu aplikace, `--dry-run` = Zkontrolovat (výsledky kontroly se uloží, cíl se nemění), `--group` / `--from` / `--to` / `--key` / `--limit` běh zúží a zúžený běh nehledá zmizelé záznamy; `docs/import-converter.md` § 6a, § 6b, #185 D68, D72, D113, D118), `import-rebuild <kód> [--job=<id>] [--yes] [--no-convert]` (Přestavět z rozhodnutí — jen v režimu převodu: reset zdroje dat (zůstanou uživatelé, nastavení, AI a evidence převodu se snímky, mapami a rozhodnutími) → `ds-upgrade` → obnova map → převod oblastí z rozhodnutí (Převést vše, i zamčené oblasti; nález je varování) → převod záznamů oblastí záznamů (fáze `records`, doklady), jako úloha `rebuild` v evidenci; z konzole se ptá jako `ds-reset` (`--yes`), `--job` převezme úlohu akce Přestavět z rozhodnutí, `--no-convert` skončí obnovou map; selhání při mazání nebo upgradu nechá zdroj dat neúplný; exit 0 hotovo / 1 jinak; `docs/import-converter.md` § 8, #185 D72, #196 D146), `import-start-over <kód> [--job=<id>] [--yes]` (Začít od začátku — jen v režimu převodu: zahození rozhodnutí převodu (`Areas\ConversionDiscard`: mapy zdroje s položkami a návrhy i AI, způsoby a Hotovo oblastí, první převáděný rok, parametry Nastavení z plánu) → reset zdroje dat → `ds-upgrade`, jako úloha `startOver` v evidenci (fáze `discard` → `reset` → `upgrade` pod zámkem upgradu; selhání zahození nic nesmaže); snímky, přílohy, párování, historie úloh, uživatelé, ostatní nastavení a AI zůstávají, převod pak začíná Úvodním nastavením; z konzole se ptá (`--yes`), `--job` převezme úlohu akce; exit 0 hotovo / 1 jinak; `docs/import-converter.md` § 8, #196 D146–D150), `import-scope <kód> [--choices=<a,b,…>] [--accounts=source|standard] [--item-kinds=…] [--number-series=…] [--documents-from=<rok>] [--usage-from=<rok|all>] [--dry-run] [--json]` (rozsah převodu — bez voleb vypíše vybrané volby, obě období a u každé oblasti způsob a důvod, proč v rozsahu je; s volbami rozsah nastaví nebo změní službou `ScopeSetup`: rozsah a období, způsoby oblastí (mimo rozsah „nepřevádí se“ i u hotové, jiná odpověď na podklad = Reset oblasti) a obnova map; v terminálu se ptá, bez něj zapíše rovnou, `--dry-run` jen řekne změnu; mimo režim převodu odmítne změnu, která by nechala v oblasti převedená data; exit 1 se zprávou; `docs/import-converter.md` § 6a → Rozsah převodu, #225 D8), `exchange-rates-download [--from=YYYY-MM-DD] [--to=YYYY-MM-DD] [--type=<id>] [--dry-run]` (stažení chybějících kurzovních lístků ze služby — cron `five-minutes`: okno od předchozího fiskálního roku, nejvýš 6 dotazů, pauza 1 h na měsíc, nic nechybí = žádná síť; `--from` / `--to` ruční okno bez limitu a pauzy; prázdné `exchangeRates.serviceUrl` v `server.json` = vypnuto, exit 0; `docs/exchange-rates.md` §9), `accbal-match --all|--partner=<id>|--fiscal-year=<id> [--dry-run]` (dávkové přeúčtování clearingu), `accbal-regenerate --all|--doc=<id>|--fiscal-year=<id> [--dry-run]` (hromadná re-derivace saldo pohybů z deníku), `mail-outbox-run [--limit=N]`, `mail-outbox-retry --id N`, `mail-send-test --to x@y… [--cc x@y]… [--from ...]` (tři příkazy modulu `core.mailOutbound` — i na zdroji dat hostingu; fronta je první úloha slotu `minute`), `mail-target-backfill [--dry-run] [--limit=N] [--batch=N]` (partner + titulek navázaných zpráv z dokladu), `mail-analyze --message <id> | --sweep` (AI analýza došlé zprávy v procesu, #85 D9: runner `modules/core/mail/src/Analysis/` — spawn po příjmu / nahrání / předzpracování / reanalýze, minutový sweep pro frontu bez claimu; runner po zprávě **dobírá frontu** — každou nejvýš jednou za proces, rozpočet 10 min, pak nástupce (D25); pád po claimu i třetí vypršení claimu za hodinu končí stavem 70 (D26); limit souběhu `ai.analysis.maxConcurrent` v `server.json`, výchozí 2, `0` = vypnuto; selhaná analýza není chyba příkazu), `ai-backend-set-key [--backend <kód>] [--api-key <klíč>] [--base-url <url>]` (klíč AI připojení skrytým vstupem nebo ze STDIN, `--api-key` jen pro provisioning agenta; `ai-analyzer-set-key` je alias na jedno vydání, #85 D21; model a ladění per AI funkce v Nastavení, `docs/ai.md` §5.3), `ai-test [--function <id>] [--json]` (test AI funkcí: rozhodnutí resolveru + minimální volání per funkce — připojení, model, čas, tokeny, cena, nebo věta chyby jako v detailu funkce; exit 1 při selhání; stojí zlomky centu, jen ručně; `docs/ai.md` §5.7), `ai-eval <sada> --variant <soubor> [--only] [--limit] [--repeat] [--save-raw] [--out] [--yes] [--json] [--estimate] [--max-cost <USD>] [--progress-file <soubor>]` (evaluace AI analýzy nad datovou sadou; `--estimate` = jen preflight a odhad bez běhu, `--max-cost` = strop útraty → běh uložený jako neúplný `stoppedBy: maxCost`, `--progress-file` = JSON řádky průběhu pro úlohu dashboardu, SIGTERM = zrušení bez dalšího volání, exit 130, #103 F6b D61, #103 F4: analýza nanečisto přes `AnalysisComputation`, porovnání s očekáváním po polích, soubor výsledků `tests/eval/<sada>/`; jen `development`, čistě naseedovaný zdroj dat; stojí peníze; `docs/test-corpus.md` § 18), `ai-eval-compare <A.json> <B.json> [--json]` (dva běhy vedle sebe: rozdíly metrik, šum opakování, pole zlepšená / zhoršená — součty a odchylky per uzel přepočtené na jedno opakování, změna pole od 0,5 volání; různé sady odmítne), `booking-history --input <soubor> [--report] [--apply-seed] [--tag-items[=offer|usage|auto]] [--backend <id|název>] [--model <ID>] [--model-like <ID>] [--no-llm] …` (historie účtování: report, seed pravidel, otagování položek; `--backend` / `--model` přepisují AI funkci `exchange.bookingHistory`), `registry-extract-texts [--all] [--limit=N]`, `dataset-dump <dir> [--zip] [--force]`, `dataset-seed <dir|zip> [--no-reset] [-y]` (reset + import sady, `docs/datasets.md`; na produkčním serveru jen do zkušebního zdroje dat a do zdroje dat v převodu — režim ověří pod zámkem zdroje dat před dotazem a prvním zápisem, i s `--no-reset`, #56 D13), `dataset-e2e <dir|zip> [--no-reseed] [--base-url <url>] [--output-dir <adresář>] [--json] [--progress-file <soubor>]` (proklikání sady v prohlížeči, #103 F7a: přeseedování → session vyhrazeného uživatele `e2e` jen ve `storageState` → Playwright Test `tests/e2e/` jako podproces → zneplatnění session → `dataset-verify --no-apply` → report; preflight jen `development` + `free` + Node a Chromium pod uživatelem příkazu; exit 0 / 1 nálezy / 2 preflight / 130 zrušeno; z dashboardu akce Proklikat = úloha `e2e`; sada bez zpráv pošty jde **průchodem sekce modulu** — spec sekce a ověření na serveru místo `dataset-verify`, dnes průchod kasy nad `demo/datasets/prodejna`, #224 U18–U24; `docs/test-corpus.md` § 19), `video-run <scénář> [--verb check|build] [--anchor YYYY-MM-DD] [--base-url <url>] [--json] [--progress-file <soubor>]` (video ze scénáře nad demo sadou, #103 F7b D119–D129: sada scénáře sestavená s kotvou = dnešek do mezipaměti `/opt/shipard/run/video-datasets` (per sada a kotva, otisk zdrojů, zámek) → `dataset-seed` vyhrazeného zdroje dat (účel `videa — <sada>`, třída `free`) → session uživatele `video` jen ve `storageState` → video-runner `check`, nebo `record` + `compose` jako podprocesy s `VIDEO_FIXED_TIME` (kotva + `clockTime` scénáře) a `VIDEO_HOST_RESOLVER_RULES` → video a `meta.json` v `/opt/shipard/run/videos/<id>/`, `check.json`; preflight i Gotenberg, ffmpeg, python3 a Chromium runneru; exit 0 / 1 / 2 / 130; z dashboardu oddíl Videa = úloha `video`; `docs/test-corpus.md` § 20), `user-create [--password|--password-stdin] [--if-not-exists] [--identity-issuer/-subject/-provider]` (bez hesla → poslat pozvánku; `--password-stdin` = heslo z prvního řádku stdin, nikdy v argv — používá formulář Nový zdroj dat, #103 D65), `user-set-admin`, `user-identity-list [--login=<login>] [--json]` (účty poskytovatelů přihlášení připojené k uživatelům — id identity, poskytovatel, e-mail při připojení, poslední přihlášení; #44 D10), `user-identity-unlink <id> | --issuer=<url> --subject=<sub> [--via=cli|portal] [--yes] [--json]` (odpojení účtu poskytovatele bez UI — stejná služba `UserIdentities` jako akce Odpojit účet v detailu uživatele: identita zmizí, událost do evidence, uživatel všude odhlášen; poslednímu aktivnímu správci bez hesla poslední účet nevezme; neinteraktivně bez `--yes` nic nemění; podle issueru a subjectu s `--via=portal --json` ho volá agent hostingu — výsledek `ok` / `notLinked` / `refused` + `reason`, #44 D14; cestou `portal` jen účet s issuerem provideru `shipard-id` (`AuthPolicy::HOSTING_PROVIDER_ID`), jinak `refused` / `notHostingAccount`, D16), `hosting-identities [--json]` (snímek identit hostingu ve zdroji dat — issuer poskytovatele a `sub` + role aktivních ne-systémových uživatelů, nic dalšího; čte ho krok identit agenta `hosting-sync`, #44 D12), `auth-emergency-login`, `hosting-oidc-init`, `hosting-oidc-client`, `hosting-server-key`, `hosting-router-key`, `hosting-address-keys check [--json] | rebuild [--dry-run]` (registr adresních klíčů hostingu proti vlastníkům — chybějící, osiřelé, jiný vlastník; `rebuild` doplní a smaže osiřelé, konflikt dvou vlastníků nic nezapíše; #191 D29, `docs/hosting.md` §5.3c), `hosting-legacy-import <soubor> [--dry-run] [--json]` (doplněk `hosting.legacy`: import starých zdrojů dat `shpd.hosting.dataSourcesImport.v1` — celý soubor ověřit, pak zapsat v jedné transakci cestou dokumentu; výpis bez jmen a e-mailů; #191 D22), `hosting-legacy-mail-keys generate [--system] | export --output=<soubor> [--system] [--all] | confirm <potvrzení>… | status [--json]` (poštovní klíče starých zdrojů dat `shpd_mr_…`: klíč se nikdy nevypisuje, ven jdou jen hashe `sha256:<hex>` v souboru 0600, potvrzení nastaví `mail_key_deployed_at`, `status` exit 1 = router by poštu řádku odmítl — pouštět před přidáním domény; #191 D23, D25), `hosting-ai-gw-init`, `hosting-ai-token`, `hosting-stats [--json]`

### Frontend — ikony
- Font Awesome SVG/JS, tree-shaking přes Vite
- Centrální registr: `frontend/src/icons.js` — pojmenování podle významu (`iconAdd`, `iconUser`, `iconListCheck`), ne vzhledu
- Komponenta: `Icon.svelte` (inline SVG), rozšířený `Button.svelte` (prop `icon`)
- Navigace: server posílá `"icon": "klíč"` v JSON, frontend překládá přes `resolveIcon()` s fallbackem `iconTable`
- Nová ikona: import v `icons.js` + export + záznam v `iconMap`
- Viewery dědí default ikonu pro řádky z `module.jsonc` viewers[].icon
  (stejná jako v sidebaru). Per-row override v `renderRow()`
  (např. PersonsViewer podle person_type).

### Viewery — stav v řádku seznamu

- Stav v řádku seznamu vypisuje jen `TableViewer::rowStateTag($docState)`
  (#153 D98): `null` pro Koncept (`stateStyle` `concept`) a pro stav
  s `detailBadge: false` („V pořádku“), jinak span se třídou z jediné mapy
  (`rowStateClass()`, přepsat smí viewer jen třídu jednoho stylu). Viewer
  nemá vlastní `STATE_SPAN_CLASS` ani podmínku `!== 10` / `!== 40` — hlídá
  `TableViewerRowStateTagTest`. Viz `docs/design-system.md` §4 Stav v řádku
  seznamu.

### Viewery — lišta a filtry

- Nad seznamem i detailem je **jedna lišta** `viewer/ViewerBar.svelte`
  (#213 D187–D201): stav · akce · hledání · přepínače · tlačítka filtrů ·
  „+ Filtr“; stejná pro seznam, tabulku i strom. Stav (skupiny stavů) je
  tlačítko s nabídkou, ne záložky. Úzká lišta (měřená, ne breakpoint)
  schová filtry pod jedno tlačítko, telefon má panel zdola
  `ui/BottomSheet`.
- **Akce lišty jsou akce seznamu**: `getToolbarActions()` vrací totéž
  s vybraným řádkem i bez něj (`create` + `edit` vždy; Otevřít bez výběru
  zneaktivní frontend). Akce nad jedním záznamem patří do
  `detailActions()`, ne do lišty.
- **Filtr** = položka `getFilters()` s `type` (`select` / `text` /
  `checkbox` / `lookup` / `period`; `enum` zanikl) a `placement`
  (`ViewerFilter`: `bar` = vlastní tlačítko, **nejvýš tři**; `more` =
  pod „+ Filtr“, výchozí; `hidden` = jen z prokliku). „Vše“ je zrušení
  filtru, ne volba v `options`. Popisek filtru z katalogu /
  `columnLabel()` / `sharedText()`, ne literál. Hlídá
  `ViewerFilterPlacementTest`.
- **Filtr s tlačítkem má klíč pro hledání** (#214 D202–D209): každý
  filtr mimo `hidden` nese `keyword` = anglický klíč (malá písmena,
  číslice, pomlčky; `je` / `is` jsou vyhrazené, klíč zaškrtávacího filtru
  nesmí být slovo skupiny stavů). Slovo v jazyce rozhraní je v katalogu
  `core.system.filterKeywords`, slovo jen jednoho modulu (doplněk,
  hosting) v `<modul>.filterKeywords` — vždy bez diakritiky; nový klíč
  = položka katalogu + `ds-upgrade`. Do `meta.filters` jde `keywords`
  jen přes `ViewerFilter::withKeywords()` v `ViewerController::meta()`,
  viewer nic nevolá. Uživatel pak filtr napíše do hledání (`typ:firma`,
  `obdobi:2026/4q`, `je:po-splatnosti`, `je:archiv`): slovo z pole zmizí
  a rozsvítí tlačítko — jednosměrně. Rozklad a převod hodnot dělá
  frontend (`utils/viewerKeywords.js`, pole `ViewerSearchField.svelte`),
  hledání na serveru se nemění. Hlídá `ViewerFilterPlacementTest`
  a `ViewerFilterKeywordsTest`.
- **Období** je jeden typ filtru sdílený s reporty: definici dává
  `UsesFiscalPeriods::fiscalPeriodFilter()`, hodnotu čte `parsePeriod()`
  → `PeriodSelection` a podmínku `PeriodSelection::condition(sloupec
  roku, sloupec měsíce)` — žádný vlastní select roků a měsíců ani vlastní
  rozklad hodnoty. Neplatná hodnota = Vše, nikdy výjimka.
- **Hodnota, kterou frontend neumí pojmenovat** (id záznamu u `lookup`
  a u skrytého filtru z prokliku): viewer přepíše
  `filterValueLabels()` — odpověď `rows` ji posílá jako `filterLabels`.
- Viz `docs/frontend.md` → Lišta vieweru / Filtry vieweru / Klíčová
  slova v hledání, `docs/design-system.md` §8 → Lišta vieweru a filtry
  / Klíčová slova v hledání.

### Viewery — záložky, obsah nad seznamem a akce řádku

- **Záložky vieweru** (#225 D10): `getBottomTabs()` dává záložky,
  `getBottomTabsPlacement()` jejich místo — `bottom` (výchozí; kam záznam
  patří: řada, šanon) nebo `top` pod lištou (co se záznamem udělat).
  Počty dává `getBottomTabCounts($search, $filters)` — pro hledání
  a filtry **bez** aktivní záložky, jedním dotazem; záložka s
  `hideEmpty` se bez záznamů neukazuje a viewer s
  `opensOnFirstNonEmptyTab()` se otevře na první, která něco má (server
  ji řekne v `bottomTabs.active`). Tvar a výběr jen přes
  `Core\Viewer\ViewerTabs`; cíl `open_viewer` smí záložku určit
  (`target.tab`). **Dělení podle toho, co se záznamem udělat, je záložka,
  ne filtr** — řádky záložky i její počet musí jít z jedné podmínky.
- **Obsah nad seznamem**: `getListHeader($search, $filters)` vrací jeden
  blok sdíleného obsahu (věta, hláška, tlačítka pro celý seznam) — viewer
  jen čte, akce v něm jsou akce záznamu (`recordActionsOf()`) a provede
  je sdílený spouštěč. Blok mimo kontrakt je výjimka. Strom ho nemá.
- **Sloupce gridu podle filtrů**: `getGridColumnsFor($filters)`; první
  stránka je pak posílá jako `columns`.
- **Akce v řádku gridu**: `rowAction` řádku, pro akci záznamu
  `TableViewer::rowRecordAction($id, $akce, $popisek)` (zástupný popis
  `deferred` — skutečný vzniká při otevření dialogu; `null`, když akci
  uživatel nesmí). Jen tam, kde je akce smyslem seznamu (Vyřešit
  v záložce Konflikty); běžné akce záznamu patří do `detailActions()`.
- První uživatel všeho je `MapEntriesViewer` doplňku importu. Viz
  `docs/frontend.md` → Záložky vieweru / Obsah nad seznamem,
  `docs/viewer-grid.md` § 3.3 a § 3.5, `docs/design-system.md` §8.

### Viewery bez tabulky

- Deklarace `viewers[]` bez `table` (`ViewerDefinition::$table === null`;
  vzor `core.ai.modelCatalog` / `ModelCatalogViewer`, #85 D50): řádky
  i detail z konfigurace. Viewer přepisuje
  `TableViewer::loadRecord(int $id): ?array` (syntetický záznam, kladné
  int id, null = 404) a `getToolbarActions()` → `[]`. `ViewerController`
  pro něj přeskočí `TableAccessGuard`, zámky, tisky i Odeslanou poštu.
  Do hlavní navigace nejde — patří do `settingsItems`. Tabulkové viewery
  `loadRecord()` nepřepisují. Viz `docs/frontend.md` → Registrace vieweru.

### Viewery — detail přes builder

- Detail záznamu skládá `TableViewer::renderDetail()` (builder, #136 D18);
  viewer dodává háčky `loadDetailRecord()`, `detailHeader()` (výchozí
  z deklarace `detailHeader` ve `viewers[]` nebo z `displayPattern` tabulky
  přes `RecordPattern`, D19), `detailBadges()`, `detailTabs()`
  (`propertiesTab()` = Přehled nad vlastnostmi), `detailActions()`.
  Štítek stavu přidává builder sám — stav
  s `detailBadge: false` („V pořádku“) ho nemá (D20). Přílohy záznamu
  načítá builder jako `detail.attachments` ze sdílené služby
  `RecordAttachmentSection` (#202 U7: skupiny poskytovatelů
  `attachmentGroups` z modulů — zdrojová pošta dokladu — a vlastní přílohy
  záznamu; viewer háček na skupiny nemá): konec
  Přehledu (výchozí), tab Přílohy (`detailAttachments: "tab"`) nebo nic
  (`content`, D21); frontend je kreslí sdílenou `DetailAttachments.svelte`,
  Odeslaná pošta jen pod prvním tabem (D22). **`renderDetail()` je
  `final`** (task B #136) — viewer ji nepřepisuje, `DetailContractTest` to
  hlídá u každé deklarace; háček `detailHeader()` bez ikony dostane ikonu
  z deklarace (vlastní jen Osoby: firma / osoba), podtitul shodný
  s titulkem builder vynechá. Přílohy a štítek stavu si žádný viewer
  nestaví sám (`content` = přílohy kreslí viewer v obsahu: jen Došlá
  a Odeslaná pošta; Spisovna má přílohy na konci tabu Obsah, #140 D27).
  **Přehled neopakuje hlavičku** (#140 D26): titulek, části podtitulku
  ani štítky se v prvním tabu nevypisují, prázdná skupina mizí
  (`propertiesTab()`); náhradní titulek (pohyb saldokonta bez partnera →
  text) a zkrácený název (jen když se liší) jsou podmíněné položky, volbu
  sdílí hlavička i Přehled jednou privátní metodou (`LedgerViewer::titleOf`).
  Hlídá `ViewerDetailContractTest::testOverviewDoesNotRepeatHeader` nad
  pěti nejnovějšími záznamy každého vieweru; výjimky
  `OVERVIEW_REPEAT_ALLOWED` jen pro jiný údaj se stejnou hodnotou.
  **Široký detail** (#202 D162–D170): detail široký aspoň `70rem`
  (`DETAIL_SPLIT_MIN`, měří `ViewerDetail.svelte`) s přílohou, kterou jde
  zobrazit, kreslí náhled přílohy vedle údajů (`ui/AttachmentPreview.svelte`,
  sdílená s review) a sekci Přílohy ani blok `attachment-grid` prvního tabu
  pak nekreslí — nadpis příloh v obsahu proto nese blok sám v `title`, ne
  samostatný `heading`; kontrakt detailu se nemění, rozhodují čisté funkce
  `viewer/detailPreview.js`. **Editační formulář** má týž náhled vedle polí
  (#202 D165, D166; #209 D171–D175): formulář s tabem Přílohy ho má sám
  (`FormDefinition::$attachmentPreview` to přepíše — Majetek a Úkoly
  `false`, Odeslaná pošta `true`), skupiny bere z
  `GET /_ui/form/{table}/attachment-preview/{id}` (tatáž
  `RecordAttachmentSection`) a kreslí sdílený
  `viewer/AttachmentPreviewColumn.svelte`. **Obsahové modaly** (formulář
  `FormDialog` i detail `ViewerDetailModal`) mají velikost **jen podle
  šířky okna** (#209 D178, D179): od `73rem` velký modal `min(100vw − 3rem,
  120rem)` × `min(100dvh − 3rem, 80rem)`, jinak dosavadní `clamp()` —
  rozměr dává jediná čistá funkce `ui/contentModalSize.js`, nezávisí na
  definici, záznamu ani přílohách a po otevření se nemění (vlastní rozměr
  si obsahový modal nepíše). Formulář se zdrojem náhledu (existující
  záznam, nebo dialog řádku — rodič mu zdroj předá propem `previewSource`,
  lookup ne) má s přílohou k zobrazení náhled jako **sloupec modalu přes
  celou výšku** (`Modal` snippet `side`, × v liště náhledu, sloupce 1 : 1):
  o rozdělení rozhoduje šířka karty modalu (`bind:cardWidth`) —
  **`FormEditor` svou šířku neměří** a sloupec nekreslí, hostiteli jen
  hlásí `onPreviewChange` (jen při změně rozdělení nebo příloh);
  `Modal` hlavičku, tělo a patičku do obalu nedává (podmíněný obal by
  rozepsaný formulář vytvořil znovu). Náhled se při listování řádky ‹ ›
  ani po uložení řádku nenačítá znovu — `AttachmentFile` stahuje podle
  hodnoty id, ne podle nového objektu téže přílohy. Komponenta formuláře
  `attachmentsView` zanikla — náhled příloh se do definice formuláře
  nepíše. Viz
  `docs/frontend.md` → Formát detail panelu, `docs/design-system.md` §12,
  `docs/edit-forms.md` kap. 29.

### Frontend — Navigace (sidebar)

- Sekce hlavního sidebaru pocházejí z cfgItem **`global.navSections`**
  (`modules/install/base/config/navSections.jsonc`), NE z prefixu module ID.
  Analogie k `global.settingsSections`. `NavigationController` (`GET
  /_ui/navigation`) seskupuje viewery/tabulky podle jejich `navSection`,
  řadí sekce dle `navSections.order` a položky dle `navOrder`.
  **Vlastní sekci** modul (typicky doplněk) deklaruje polem `navSections`
  ve svém `module.jsonc`, sekci Nastavení polem `settingsSections` —
  `ConfigCompiler` je připojí k sekcím instalačního modulu, shodné `id` je
  chyba kompilace (#170 D13, `docs/modules.md` → Vlastní sekce modulu).
- `navSection` + `navOrder` se deklarují na vieweru v `module.jsonc`
  `viewers[]` (tabulky bez vieweru v `tables/*.jsonc`). Sentinel
  `navSection: "_top"` = root-level leaf nad sekcemi (Došlá pošta, Úkoly);
  Dashboard a Chat jsou syntetické root leaves (`_order` 20/25) řazené
  společně s `_top` položkami. Panel z `panels[]` s `navSection` vstupuje
  do hlavní navigace jako `{type:'panel'}` (portál hostingu, `_top`/10).
  Bez `navSection` → fallback do sekce `system`.
- Ne-adminovi `NavigationController` strom ořezává (odvozené `adminOnly`:
  prefix `core_system_`, `adminOnly` na TableDefinition — tentýž zdroj
  pravdy jako `TableAccessGuard` — + explicitní `adminOnly: true` na
  deklaraci vieweru/panelu); `$auth === null` filtruje fail-closed.
  Viewer-level `adminOnly` = úklid navigace, ne serverová bariéra
  (vzor `core.alerts.alerts` — ne-admin alerty obsluhuje přes dashboard
  feed). Chat leaf jen s aktivním `core.chat` a ne pro ne-admina na DS
  s aktivním `hosting.core` — výraz identický s capability `chat`
  v `GET /_ui/dashboard`. Landing po přihlášení = první root-level leaf
  stromu (`navigationStore.ensureDefaultActiveItem(navTree)`).
- `hideFromNavigation: true` funguje i na **vieweru** (nejen na tabulce) —
  skryje jen ten viewer; sdílenou tabulku dál zobrazují ostatní viewery
  (souhrnný `docs.core.heads` skrytý, Faktury přijaté/vydané nad sdílenou
  `docs_core_heads` viditelné).
- API tvar odpovědi je shodný se starým prefix-groupingem → `Sidebar.svelte`
  beze změny. Detaily: `docs/frontend.md`, `docs/modules.md`.
- **Sidebar jde skrýt a má nastavitelnou šířku** (#218 D216–D223; jen
  sidebar shell na desktopu): stavy připnutý / skrytý (proužek
  `chrome/SidebarStrip.svelte`, `0.5rem`) / vysunutý (překryv po najetí
  na proužek, nedočasná vrstva `panel`). Trvalý stav a šířku drží
  `stores/sidebarPanel.svelte.js` (`localStorage` pro zařízení a zdroj
  dat, čisté funkce `utils/sidebarPanel.js`), vysunutí a živé tažení
  `SidebarShell.svelte`; zkratka Ctrl+B / ⌘B je v `AppShell`
  (`isSidebarShortcut()`, ne v `contenteditable`). Šířka jde sdíleným
  `PanelResizer` s `collapseBelow` (tažení pod polovinu minima skryje),
  meze `SIDEBAR_*` ve `stores/layout.svelte.js`. Sidebar je jedna
  instance, která se ve skrytém stavu jen nekreslí; pás ikon
  `NavIconStrip` zanikl. Viz `docs/frontend.md` → Sidebar — skrytí,
  vysunutí a šířka, `docs/design-system.md` §8 Sidebar.

### Frontend — Dashboard (feed, fáze 2)

- Home obrazovka, výchozí po loginu (root-level leaf, `type: 'dashboard'`).
  **Prioritizovaný feed akčních karet** (fáze 1 widget mřížka nahrazena;
  widget Úkolů na dashboardu není — úkoly na něj přijdou až kartami
  K vyřízení, #199 D10).
- `GET /_ui/dashboard` → `{summary{aiText,counts}, sections[], cards[],
  readySummary?, capabilities}`.
  Sběr karet dělá `Core\Feed\FeedCollector` (sdílený dashboardem, AI
  shrnutím a `GET /_ui/section-badges`): napevno registrované `FeedSource`
  zdroje (`MailSuggestionsSource`, `AlertsSource` — `src/Core/Feed/`
  + moduly); zdroj se registruje jen při přítomnosti jeho klíčové tabulky
  na DS a výjimka jednoho zdroje feed neshodí (per-source izolace).
  `capabilities {mailUpload, chat}` řídí skrytí tlačítka Nahrát /
  drag&drop / ChatLauncheru na frontendu. **Sekce, řazení a strop dělá
  server** (#101): každá karta nese `feedSection` (newItems / ready /
  review / attention / failed / alerts / other — výchozí z `kind`, zdroj
  smí přepsat; `kind` se nemění), `FeedCollector::sortAndCap` řadí sekce →
  `KIND_ORDER` → interní `sortKey` ASC (K vyřízení = lhůta, #105) →
  `timestamp` DESC a stropuje `MAX_CARDS_PER_SECTION = 30`
  **per sekce**; `sections[] {id,total,shown,archivable?}` nese pravdivé
  počty (`archivable` = řádky Ostatní pro **Archivovat vše**, #105 D5), FE
  kreslí „a N dalších“ (karta „a další…“ zanikla). Zdroje dostávají jen
  pojistný `FeedContext::$sourceLimit` (500), ne strop. County, badge,
  AI digest a `readySummary` (vč. `shown`) jdou z `FeedResult::$allCards`.
- **Badge stavů sekcí** (UI shells Fáze 3, #45): karty nesou volitelný
  `navSection` (mail → `_top`, content-tag → `basic`, alerty per check
  z `alertChecks[].navSection`; setup checky bez pole). `GET
  /_ui/section-badges` → `{sections: {"<id>": {count, severity}}}` — jen
  urgent (danger) / review (warning), jen neprázdné sekce. FE: store
  `sectionBadges.svelte.js` (polling 60 s + focus, startuje AppShell),
  badge na root sekcích `NavTree` (jen app mód; `_top` bez badge). Viz `docs/dashboard.md`, `docs/ui-shells.md` §8.
- Kartový kontrakt `{id, source, kind, feedSection, icon, stateStyle, title, subtitle,
  timestamp, context, actions[]}`. Chování akcí odvozuje frontend z `action.kind`
  (`apply_extracted`/`review_extracted`/`reject_extracted`/`reanalyze`/
  `trash_message`/`archive_message`/`open_viewer`/`open_form`/`open_detail`).
  `open_detail` = read-only detail záznamu v modalu (`ViewerDetailModal` nad
  `GET /_ui/viewer/{viewerId}/detail/{id}`, target `{viewerId, recordId,
  tabId?}`) — mail „Otevřít e-mail" a chip „+N" příloh. Mail akce bez
  `label` (FE lokalizuje dle `action.id`); alert akce nesou vlastní label
  (passthrough).
- **Jednoklik apply** posílá `safe` (`applyExtractedDocument(ndx)` bez
  userActions); `unresolved_required` (422) → **fall-through** do
  `DocumentExchangePreviewModal`. **Undo** = `POST …/unapply` (doklad do koše
  90, extracted → 20, zpráva 40→20). Toast s „Otevřít"/„Vrátit" je lokální
  v `Dashboard.svelte` (tlačítka akcí); oznámení bez akce jde globálním
  `noticeStore` (`stores/notice.svelte.js`, `GlobalToast` v AppShellu).
- `RejectReasonPrompt` je sdílený (feed i `ViewerDetail`).
- **AI shrnutí (fáze 2b)**: `GET /_ui/dashboard/summary` — SSE stream
  (`text`/`done`/`error`) generovaného shrnutí feedu. `DashboardSummaryService`
  (`src/Core/Dashboard/`) staví digest (county + top 6 karet + datum + jazyk),
  cache dle `sha256(digest)` v `core_ai_dashboard_summary` per jazyk (datum
  v hashi = regenerace aspoň denně); LLM přes `AiBackendResolver`
  (`src/Core/Ai/`) + `streamChat` (`temperature=null`, `tools=null`,
  `maxTokens ~300`). Prázdný feed / chybějící backend či klíč / chyba →
  `done{text:null}` = tichá degradace na statické county. FE:
  `streamDashboardSummary()` v `api/dashboard.js` + stream v
  `AiSummaryCard.svelte` (re-open při každém loadu dashboardu).
- Doc-state `.docState_*` třídy globální (`styles/base.css`) — sdílené
  `ViewerRow`/`WidgetRow`/`FeedCard`. Feed ikony (`check/question/warning/info`)
  v `icons.js`.
- Detaily: `docs/dashboard.md`

### Vývojářský dashboard (`/_dev/`)

- Samostatná Svelte SPA (`frontend/dev.html`, `frontend/vite.dev.config.js`,
  `frontend/src/dev/`), sestavená do `public/_dev/`; index servíruje
  `DevDashboardController` jen v módu `development`, JSON API a streamy
  `/_dev/api/*` beze změny kontraktu, prohlížeč Testování čte jen soubory
  (`DevTestingController`, `Eval/Browse/`). Texty ze slovníku dashboardu
  (`src/dev/i18n/`, cs + en); sdílí jen `styles/`, `icons.js`, `Button`, `Icon`,
  čisté jádro formátu data `utils/formatDateCore.js`
  (dialogy dev-lokální `DevDialog` / `DevConfirm`, ne `Modal`).
  Nová stránka = routa v `frontend/src/dev/routes.js` **a** segment
  v `DevDashboardController::SPA_PAGES`. **Vzhled** (#129 fáze 1,
  `tasks/dev-dashboard-look.md`): jen světlý — `src/dev/theme.css`
  přepisuje hodnoty tokenů `--shpd-*` jen v bundlu dashboardu (`data-theme`
  nikdy) a definuje tokeny `--dev-*`; IBM Plex z `@fontsource` jen v
  `src/dev/main.js`; sdílený `Button` má u `secondary` tokeny
  `--shpd-btn-secondary-text` / `-border` s fallbackem (aplikace beze
  změny); **texty česky a anglicky** (#129 D12) z vlastního slovníku
  `src/dev/i18n/` přes `t()` / `label()`, `npm run check:i18n` hlídá
  paritu, použité klíče i ICU; tlačítka `primary` = jediná hlavní akce, `secondary` = ostatní
  vč. akcí v řádcích a tlačítek, která jen otevřou potvrzení, `danger` =
  provede nevratnou akci; pruh + lišta = sticky `.dev-top` (z-index 100,
  lepicí prvky pod ní přes `--dev-top-height`); nedefinovaný token
  ve `var(--x…)`, i s fallbackem, a hex barva mimo `dev/theme.css`
  (i v `dev.css` a komponentách dashboardu, #133 D71) zastaví pre-commit
  (`scripts/check-css-tokens.py`). **Úlohy na pozadí** (#103 F6b
  D58): `src/Core/DevJobs/` (`JobRecord` = `job.json` od API, `JobState`
  = `state.json` jen od obalu, živost přes `flock` na `wrapper.lock`,
  stav odvozený při čtení, `JobLauncher` = jedna aktivní úloha na zdroj
  dat + `setsid -f` obalu `shpd-server dev-job-run` (skrytý), zrušení
  `posix_kill(-pid, 15)` celé skupině, `force` = 9), adresář
  `/opt/shipard/run/dev-jobs/<id>/`, API `DevJobsController`
  (`/_dev/api/testing/jobs…`) a spouštěcí akce `DevEvalController`
  (`/_dev/api/testing/eval/…`: zdroje dat sady, reseed / create / verify
  / estimate / run, editor variant) s pojistkou `DevActionGuard` (jen
  `development` + třída `free` + sada ze seznamu, D60) — argv bez shellu,
  hodnoty jen z výpisů. **Testovací kolo** (#103 F8a D130–D135,
  `tasks/testing-phase8a.md`, `docs/test-corpus.md` § 21): typ úlohy
  `round` = druhá úloha celého serveru, **nevýlučná**
  (`JobRecord::EXCLUSIVE_TYPES = [update]`; `conflictingJob` podle typu —
  kolo blokuje jen druhé kolo), jeden krok `shpd-server test-round-run
  <adresář>` s orchestrací uvnitř (`modules/core/exchange/src/Dataset/Round/`:
  `RoundSelection` v `params`, `RoundPlanner` → `RoundPlan`, `RoundRunner`,
  `RoundResult` = `result.json` psaný průběžně přes `JobStore::writeResult`,
  `CodeSteps` + `CodeStepProcess` + `CodeStepParser` pro vrstvu kódu),
  dílčí úlohy přes recepty `Dataset/Jobs/DatasetJobRecipes` (tytéž argv
  jako `DevEvalController` / `DevVideosController`) s `parent` = id kola,
  `JobLauncher::cancel` kaskáduje na `JobStore::activeChildren`, zámky
  `wrapper.lock` / `.lock` otevřené s `fopen` mód `ce` (close-on-exec);
  vlastní zdroje dat `testovací kolo — <sada>` (`RoundDataSources` nad
  `PurposeDataSources`, O1); CLI `test-round` = preflight + spuštění
  + sledování, API `DevRoundController` (`/_dev/api/testing/round`);
  `ai-eval --estimate` kontroluje jen `EvalPreflight::environmentProblems`.
  **Přehled zdrojů dat** (#103 D70–D71): bez sloupce
  Databáze, akce Otevřít + kebab menu (`dev/components/DevKebabMenu.svelte`
  nad sdíleným `Popover`: Logy, Upgrade, Nahrát datovou sadu, Kopírovat ID,
  Smazat… — neaktivní položky se neukazují); **Smazat…** jen u třídy `free`
  = `DeleteDataSourceDialog` s opsáním názvu → `POST
  /_dev/api/data-sources/{id}/delete` (`DevActionGuard`, 409 při běžící
  úloze) → úloha `delete` = `shpd-server ds-delete <id> --yes` s cwd v kořeni
  repozitáře. **Zastaralost a Aktualizovat** (#129 fáze 3,
  `tasks/dev-dashboard-update.md`): `src/Core/DevUpdate/` (`Upstream` = URL
  a větev napevno + cílová reference podle `origin`, `Git` nad
  `CapturedProcess` s `env`, `UpdateEnvironment` = pevný PATH + git bez
  dotazů, `UpdateStateStore` = cache + `check.lock` + značka
  `check.requested`, `UpdateChecker`, `UpdateGuards` počítané při každém
  dotazu, fasáda `UpdateStatus::snapshot()`, `UpdateStepRunner`), API
  `DevUpdatesController` (`GET /_dev/api/updates` — neplatná cache bez
  běžící kontroly spustí odpojený `dev-update-check`; `POST …/check` 202;
  `POST …/run` 409 `UPDATE_BLOCKED {blockers}`, jinak úloha `update`),
  úloha **bez zdroje dat** (`JobRecord::SERVER_TYPES`, `dataSource: null`,
  v `JobLauncher` vylučuje jakoukoli jinou úlohu a naopak přes
  `JobStore::activeJobs()`, zrušení 409 `JOB_NOT_CANCELLABLE`), UI
  `dev/components/VersionMenu.svelte` (#129 D23–D24: verze v pruhu je
  **vždy tlačítko s bublinou** — uvnitř štítek „N pozadu“ / „nelze ověřit“,
  bublina s verzí, hashem jako odkazem, větví, datem commitu, řádkem stavu
  a vždy **Zkontrolovat teď**; „aktualizuji…“ a **Obnovit stránku** jsou
  samostatné prvky vedle) + store `dev/updates.svelte.js` (polling 5 s při
  kontrole / úloze, focus nejvýš 1× za minutu, viditelná stránka sama každých
  10 minut `IDLE_POLL_MS` — D25, chyba dotazu nechává stav; po doběhnutí
  **Obnovit stránku**), čisté funkce `dev/updates.js` (`statusKind`,
  `chipKind`, `idlePollDue`, `versionAriaLabel`), klíče `updates.*`.
  **Oddíl Videa** (#103 F7b D122, D126, D127, `tasks/testing-phase7b.md`):
  stránka `videos` (`src/dev/pages/videos/`, `src/dev/videos/`, klíče
  `videos.*` / `jobs.videoStep.*`) — scénáře z `demo/scenarios/` se stavem
  posledního ověření a natočení, zdroj dat sady podle účelu `videa —
  <sada>` (založení = úloha `create`: `ds-create` s cronem + `ds-upgrade`,
  bez seedu), akce Ověřit / Natočit = úloha `video` (`shpd-ds video-run
  <scénář> --verb … --json --progress-file --base-url <origin>`, grace
  180 s), neaktivní s nápovědou bez nástrojů nebo zdroje dat, přehrávač
  a stažení přes `GET /_dev/api/videos/{id}/file` (`DevVideosController`,
  `Response::file` + `ByteRange` = HTTP `Range` 206 / 416, jen soubor
  z `meta.json`, jen `development`).
  **Adresa** (#183 D3): `/_dev/api/info` vrací `access` (vstupy serveru, jen
  allowlist `DevAccess::publicEntries()`), `dev/components/AddressMenu.svelte`
  v pruhu přepíná vstup se zachováním cesty, `InsecureContextAlert` na http mimo
  `localhost` (Zdroje dat, Most) odkáže na https vstup; čisté funkce `dev/access.js`.
  Viz `docs/frontend.md` → Vývojářský dashboard, `docs/dev/dev-daily.md` § 1,
  `docs/test-corpus.md` § 18 a § 20.

### Frontend — Settings mód

- Aplikace má tři navigační módy: `app` (běžná práce), `settings` (Nastavení
  aplikace, DS-scoped) a `account` (Nastavení účtu, per-user)
- Mode drží `navigation.svelte.js`, každý mód má vlastní `activeItem`;
  `enterSettings`/`enterAccount`/`exitToApp`
- Sidebar mode-aware načítá `/_ui/navigation` (app), `/_ui/settings/navigation`
  (settings) nebo `/_ui/account/navigation` (account)
- Číselníky určené do Nastavení mají `settingsItems[]` v `module.jsonc`,
  sekce v `modules/install/base/config/settingsSections.jsonc`
- Položky uvedené v `settingsItems[]` se automaticky skrývají z hlavního
  navigačního stromu
- Třetí typ položky: **settings page** (`settingsItems` s `"page"`,
  definice v `settingsPages[]`) — server-driven stránka vlastností,
  hodnoty v `core_system_settings` přes `SettingsStore`. První stránka:
  Aplikace (název, ikona, logo — branding sloty). Viz `docs/app-settings.md`
- Settings page má `scope` (`ds` | `user`, default `ds`). User-scope čte/píše
  přes `UserSettingsStore` (`core_system_user_settings`, scoped na `user_id`,
  klíče `account.*`); `SettingsStore`/`UserSettingsStore` sdílí rozhraní
  `KeyValueStore`. Field typy `theme`/`language` jsou řízené widgety vázané
  na klientské stores
- **Account mód** (`account`): Nastavení účtu — vlastní strom
  (`global.accountSections` + `accountItems[]`), endpoint
  `/_ui/account/navigation`, page `accountBasic` (vzhled + jazyk, scope user).
  Detaily `docs/app-settings.md` sekce 8
- Sub-tabulky spravované výhradně přes parent záznam (např. `economy_codebooks_fiscal_months`)
  mají v JSONC definici `"hideFromNavigation": true` — nezobrazují se ani v hlavním
  sidebaru, ani v Nastavení

### Frontend — Vzhledy (themes)

- Tři režimy: Shipard (`light`) / Tmavý (`dark`) / Vlastní (`custom`);
  `auto` zanikl (migrace na follow)
- Custom barví **jen sidebar** přes runtime inline tokeny na `<html>`
  (`deriveSidebarTokens()` v `utils/themeColor.js`, OKLab/OKLCH) —
  solid barva nebo vertikální gradient + opacity mix k bázi; tělo
  stránky se nebarví nikdy — chrání doc-state systém
- **Dvouúrovňový (Fáze 4):** efektivní vzhled = `follow ? (DS default ??
  Shipard) : user override`. **DS default** = `app.theme` (scope ds,
  Nastavení aplikace → Aplikace, edituje `DsThemeField` přes Uložit), na
  klienta přes `appInfo` → `themeStore.setDsDefault()`. **User
  `account.theme`** (scope user) nese `follow`: `{follow:true}` = sleduj
  DS default, `{follow:false, mode, custom}` = override; legacy bez follow
  = override; nový uživatel/absence = follow. Přepínač „Vlastní vzhled"
  v `ThemeField`. **Dropdown vzhledu v patce sidebaru zanikl** — vzhled je
  nastavení, panel otevírá `ThemeField`
- Persistence: **server je zdroj pravdy** (per-user `account.theme`,
  DS-wide `app.theme`), localStorage = **anti-flash cache** (per-DS klíč
  v dev): override cache `shpd_theme(_custom/_tokens)`, DS default cache
  `shpd_ds_theme(_tokens)`. Po loginu `accountPrefs.load()` + `appInfo.load()`
  sesynchronizují server → store + cache; změny z panelu/stránky Základní
  píší zpět na server (`themeStore.setMode/setCustom/setFollow` přes
  `api/account.js`). **Čtyři synchronizovaná místa** localStorage:
  `theme.svelte.js`, `index.html` bootstrap, `api/config.js`, DS cache
  klíče `shpd_ds_theme*`
- Sdílené komponenty: `ThemeModeSegments` (segmented control),
  `ThemeSwatches` (controlled editor — používá ThemePanel i DsThemeField)
- Detaily: `docs/design-system.md` (sekce 9), `docs/frontend.md` (sekce 11),
  `docs/app-settings.md` (sekce 8)

### Frontend — Vícejazyčnost

- Language store: `frontend/src/stores/language.svelte.js` (mode `cs` / `en` / `auto`)
- Slovníky: `frontend/src/i18n/{cs,en}.js` — ploché objekty, tečková notace klíčů
- Helper `t(key, params?)` přes ICU MessageFormat (`intl-messageformat`), import z `i18n/index.js`
- Volba per-zařízení (localStorage `shpd_language`), `setMode()` reloadne stránku
- Anti-flash bootstrap v `frontend/index.html` nastavuje `<html lang>` před prvním renderem
- Backend dostává volbu přes `Accept-Language` header v `api/client.js`
- Lint: `cd frontend && npm run check:i18n` — kontroluje paritu klíčů cs ↔ en (aplikace i dashboard), u dashboardu navíc existenci staticky použitých klíčů, nepoužité klíče a ICU syntaxi zpráv
- **Vývojářský dashboard** má vlastní slovník a `t()` v `frontend/src/dev/i18n/` (klíč `shpd_dev_language`, jazyk podle prohlížeče, přepínač CS · EN v liště, reload po přepnutí); nikdy neimportuje `i18n/index.js` ani `stores/language.svelte.js` aplikace a naopak. Kódy ze serveru přes `label(prefix, code)` (bez klíče kód, ne klíč). Viz `docs/frontend.md` → Vývojářský dashboard
- **Datum a čas na obrazovce** jen přes `frontend/src/utils/formatDate.js` — `formatDate()` / `formatDateTime()` v jazyce rozhraní (česky `01.01.2026`, anglicky `2026-01-01`, čas `HH:mm`; čisté jádro `formatDateCore.js`, #133 D73). Žádné `toLocaleDateString()` ani `Intl.DateTimeFormat` v komponentách — hlídá `dateFormatUsage.test.mjs` v `npm test`. Viz `docs/design-system.md` §11 → Datum a čas
- Mapování chybových kódů: `frontend/src/i18n/errors.js` `translateError(error)` přeloží `error.code` přes klíče `error.<CODE>`, fallback na server `error.message`

### Backend — Vícejazyčnost server-driven labels

Lokalizace UI textů, které generuje backend (toolbar tlačítka, taby formulářů, taby detailu vieweru), jde **přes cfgItems v jsonc, ne přes hardcoded stringy v PHP**:

- **Toolbar default** (`Add`/`Open`): `core.system.viewerDefaults.toolbarActions` — `TableViewer::getToolbarActions()` z cfgItem; module overrides v `core.mail.viewerDefaults` apod.
- **AutoFormBuilder General tab**: `core.system.formDefaults.generalTabLabel`
- **Detail taby vieweru**: `*.viewerDetailLabels.tabs.*` per-modul (`core.system` má sdílený `overview`, ostatní moduly mají specifické klíče). Helper `TableViewer::detailTabLabel()` / `defaultOverviewLabel()`; texty detailu ze sekce `texts` přes `detailText()` (jiná sekce `detailSectionText()` — popisky polí Spisovny `fields`). Plochý katalog `*.viewerLabels` (`{<klíč>: {name}}`, seznamy a detaily Majetku, Zakázek a AI) čte `TableViewer::labelText()` — báze modulu mají jen tenkou `text()`, náhrada `{param}` a anglický fallback jsou v `TableViewer` jednou
- **Texty viewerů nejsou literály v PHP** (#133 D65–D67): popisek vlastnosti shodný s popiskem sloupce jde z lokalizované definice tabulky přes `TableViewer::columnLabel(sloupec, anglický fallback, ?tabulka)` (`formLabel ?? name`, jako formulář); ostatní texty detailu **i seznamu** (štítky, zástupné texty, prefixy jako celý vzor s parametrem — `"IČO: {value}"`) z katalogu modulu — plochý `*.viewerLabels`, kde ho modul má, jinak `*.viewerDetailLabels` sekce `texts`. Text, který se opakuje ve třech a více modulech (Ano / Ne, „od {date}“, „bez konce“, Identifikace, stavová slova, relativní čas), je jednou v `core.system.viewerDetailLabels` → `texts` a čte ho `TableViewer::sharedText()` / `yesNoText()`. Holé `name` v katalogu = anglická varianta = fallback v PHP znak po znaku. Hlídá `ViewerSourceTextsTest`: žádný literál s českou diakritikou a žádný literál jako popisek (`addItem()`, klíče `'title'` / `'label'` / `'text'`) ve zdrojích viewerů, a žádný dvojjazyčný zápis přímo v PHP — text ve větvi ternáru s podmínkou jazyka (`$cs ? 'česky' : 'anglicky'`) ani pod klíčem `'cs'` / `'en'`; podmínka jazyka smí vybírat jen to, co text není (oddělovač čísla). Texty s počtem se píší bez skloňování („Řádků: {count}“), katalogy nemají ICU
- **Texty prvků formuláře** (#150 D87): nápovědy, prázdné stavy, hlášky a popisky bloků prvku `content` z katalogu modulu `*.formTexts` (sekce `texts`, tvar jako `*.viewerDetailLabels`) přes `TableForm::formText()`; čtení katalogu sdílí s viewery `Core\I18n\CatalogText`. Názvy tabů, sekcí a oddělovačů PHP formulářů zatím česky natvrdo (#154)
- **JSONC form titulky/taby**: `JsoncFormLoader::load($lang)` aplikuje `ConfigLocalizer::localize()` rekurzivně na `:cs`/`:en` varianty v `title`, `titleNew`, `tabs[].label`, `elements[].label` (separátory)
- **Texty karet feedu** (#101 D11): katalog `*.feedTexts` per modul, který kartu vyrábí (`core.mail` / `core.alerts` / `core.exchange`, `config/feedTexts.jsonc`, položka `{text, text:cs, text:en}`), čte `Shipard\Core\Feed\FeedTexts::t(klíč, anglický fallback, params)`. Vzor = ICU MessageFormat jako ve frontendu (plurály `{n, plural, one {# …} few {…} other {…}}`) — uvnitř plurálu **vždy `#`** (PHP intl neumí `{n}` v plurálové větvi), apostrof `''`. Fallback v PHP musí být znak po znaku holé pole katalogu (`FeedTextsCatalogTest` to hlídá). Bez katalogu (DS před `ds-upgrade`) tiše anglicky; warning jen pro chybějící klíč v existujícím katalogu. Viz `docs/dashboard.md` §5
- **Fallback při chybějícím compiled configu**: anglický řetězec přímo v PHP — lokalizace funguje degradovaně, ne crash
- **Datum a čas pro obrazovku** tvoří jen `Shipard\Core\I18n\DisplayDate` (#133 D73): česky `01.01.2026`, anglicky a jinak ISO `2026-01-01`, s časem na minuty. Viewer volá `TableViewer::formatDate()` / `formatDateTime()`, formulář `TableForm::formatDate()` / `formatDateTime()` (jazyk dává `FormRegistry::setLanguage()`, lookupu `LookupRegistry::setLanguage()`), buňka sub-tabulky `SubtableCellFormatter::date()` s jazykem. Česká věta bez jazyka požadavku (validační hláška, zámek) bere jazyk `cs`. Vlastní `format('j. n. Y')` / `'d.m.Y'` smí jen tisk, export a text uložený v datech — `DisplayDateUsageTest` hlídá zdroje `src/` a modulů, výjimky jsou vyjmenované s důvodem. Viz `docs/design-system.md` §11 → Datum a čas

`DataSourceConfig::getDefaultLanguage()` čte volitelné pole `defaultLanguage` z `config/main.json` (default `'en'`); `resolveLanguage()` v `public/index.php` ho použije jako fallback když chybí `Accept-Language`.

Po přidání nové cfgItem registrace v `module.jsonc` je nutný **`vendor/bin/shpd-ds ds-upgrade`** v dev DS, aby se cfgItem dostala do `compiled.<jazyk>.json` (jazyky rozhraní `cs`, `en` a jazyky dokumentů `sk`, `de` — tisk čte konfiguraci v jazyce dokladu).

## Příkazy pro vývoj

```bash
composer install
vendor/bin/phpunit              # všechny testy musí projít
php bin/shpd-server version     # → Shipard v0.1.0
php bin/shpd-server help
php bin/shpd-ds version         # vyžaduje CWD s config/main.json
```

`composer.lock` je verzovaný — změna `composer.json` vždy s přepočtem locku
(`composer require` / `composer update <balík>` / `composer update --lock`)
ve stejném commitu.

## Testování

- Testy v `tests/Unit/`, zrcadlí strukturu `src/`
- DB testy: mockování přes reflexi nebo subclassing (viz `TestableDsCreateCommand`)
- void metody v mocku: jen `->method('foo')` bez `willReturn`
- JSONC parser: testovat komentáře v řetězcích, trailing čárky
- I18n: testovat fallback chain (cs → en → holé pole)

**Sekvence po dokončení tasku:**

1. `php -l` na změněných PHP souborech
2. `vendor/bin/phpunit --filter 'ClassName'` cíleně, pak celá sada
3. `cd frontend && npm run build` — pokud se měnil frontend (staví aplikaci do `public/app/` i vývojářský dashboard do `public/_dev/`; `npm test` pro čisté funkce; `python3 scripts/check-css-tokens.py` — nedefinované CSS tokeny, tokeny hlášek `--shpd-color-alert-*` mimo `Notice` a hex barvy mimo `styles/variables.css` / `dev/theme.css` (#133 D71; tón jako text a ikona bere `--shpd-color-{tón}-text`, značka bez textu — tečka, donut, proužek karty — `--shpd-color-{tón}-mark` (D74), plocha `--shpd-color-{tón}` jen pod `--shpd-color-text-on-fill`, D69); `python3 scripts/check-css-units.py` — px v mezerách, zaoblení, písmu a rozměrech (i prop `width` komponenty a layout tokeny) a breakpointy mimo D42 / D43, meze seznamu vieweru `VIEWER_LIST_WIDTH` / `VIEWER_LIST_MIN_WIDTH` / `VIEWER_DETAIL_MIN_WIDTH` (#212, D58); `python3 scripts/check-contrast.py` — kontrast hlídaných dvojic barevných tokenů v obou vzhledech (#153); všechny tři hlídá i pre-commit)
4. **Aktualizovat `**Stav:**` v task filu** + `python3 scripts/tasks-index.py`

## Otevřené úkoly

Směr a priority řeší **[`docs/roadmap.md`](docs/roadmap.md)** — tady už se seznam nedrží,
rozcházel se se skutečností. Stav jednotlivých zadání je v `tasks/README.md`
(generovaný souhrn) a v hlavičce `**Stav:**` každého task filu.
