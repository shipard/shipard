# Odchozí pošta jako samostatný modul jádra a fronta jen pro správce (#??? D1–D13)

**Stav:** částečně — kód i dokumentace hotové 2026-12-21 ve třech commitech (D1–D13); zbývá odeslání a nasazení, issue (až po nasazení commitu 1) a proklik v aplikaci s ne-správcem a na zdroji dat hostingu

> Task pro Claude Code (3 commity). Design: issue #??? (založit po nasazení
> commitu 1 — D5 je bezpečnostní oprava, veřejný text ji popíše až po
> nasazení, stejně jako `auth-fail-closed.md`). Navazuje na #191 D8 a D11
> (zdroj dat hostingu), #204 (odchozí pošta v ostrém provozu), #90 D39–D45
> (odesílatelé a Odeslaná pošta).

## Proč

1. **Zdroj dat hostingu nepošle pozvánku ani obnovu hesla.** `install.hosting`
   závisí jen na `core.system`, `core.alerts` a `hosting.core`. Fronta
   odchozí pošty (`core_mail_outbox`, `core_mail_outbox_log`), odesílatelé
   (`core_mail_senders`), stránka Odchozí pošta, úloha `mail-outbox-run`
   i upozornění `outbox_health` patří modulu `core.mail`. `PasswordController`
   (pozvánka, zapomenuté heslo) přitom zapisuje do `core_mail_outbox` přes
   `MailServiceFactory` → na hostingu chybí tabulka a pozvánka končí 500.
   #191 D8 přitom říká, že pozvánky a reset na hostingu „fungují beze změny“,
   a účty na ostrém hostingu jsou jen na pozvánku. V Nastavení hostingu je
   pododdíl Pošta (`install.hosting/config/settingsSections.jsonc`), ale nic
   do něj nepřispívá.
2. **Přidat `core.mail` do `install.hosting` nejde**: přitáhne `core.ai`,
   `base.persons` a viewery Došlá pošta, Odeslaná pošta a Osoby. Ty tabulky
   nejsou `adminOnly`, takže by je v navigaci viděl a mohl zapisovat každý
   zákazník přihlášený do portálu (#191 D10). `ds-module enable core.mail`
   odmítne pravidlo `CORE_MODULE`.
3. **Fronta je čitelná pro každého přihlášeného** (všechny zdroje dat).
   `core_mail_outbox` ani `core_mail_outbox_log` nemají `adminOnly` a generické
   CRUD (`GET /api/v1/core_mail_outbox`, `CrudController::list()`) vrací
   `body_text` / `body_html`. Tělo mailu pozvánky a obnovy hesla nese odkaz
   s tokenem v čitelné podobě (v `core_system_auth_tokens` je jen hash).
   Běžný uživatel tak může spustit zapomenuté heslo pro login správce
   (`password.forgot` je bez přihlášení) a odkaz si přečíst z fronty.
   `core_mail_senders` je stejně otevřená i pro zápis — uživatel může založit
   odesílatele s vlastním SMTP a přesměrovat odchozí poštu.

## Kontext

- Kód odchozí pošty je už v jádře — `src/Core/Mail/` (`MailOutboxService`,
  `MailServiceFactory`, `TransportResolver`, `MailComposer`,
  `MailOutboxAlertCheck`, `AllowedSenders`, `MailSafety*`). V `core.mail`
  jsou jen deklarace a tři příkazy.
- Deklarace v `modules/core/mail/module.jsonc`, které jdou pryč (D2):
  `tables` (`core_mail_outbox`, `core_mail_outbox_log`, `core_mail_senders`),
  `keepOnReset` (`core_mail_senders`), `settingsItems` (viewer
  `core.mail.senders`, tabulky fronty a logu, stránka `mailOutbound`),
  `settingsPages` (`mailOutbound`, klíč `mail.defaultFrom`), viewer
  `core.mail.senders` (`SendersViewer`), `commands`
  (`MailOutboxRunCommand`, `MailOutboxRetryCommand`, `MailSendTestCommand`),
  `cronJobs` (`mail-outbox-run`), `alertChecks` (`core.mail.outbox_health`).
- `MailServiceFactory::create()` napevno registruje
  `SentMessageOutboxListener` z `core.mail` (Odeslaná pošta si propisuje
  výsledek transportu, #90 D43) a `MailComposer` používá `AttachmentService`
  z `core.attachments`.
- `GET /_mail/sender-addresses` (`MailController::senderAddresses()`, nabídka
  adres v dialogu Odeslat) dnes kontroluje práva jako čtení
  `core_mail_senders` — s D5 by ji ne-správce ztratil.
- Místa, která dnes hlídají `core.mail`: `DsUpgradeCommand` (schránka routeru,
  pravidla předzpracování, AI pošty — zůstávají u `core.mail`),
  `HostingSyncRunner::mintMailToken()` (příjem — zůstává). `doctor`
  (`DoctorCommand`, sekce odchozí pošty) se ptá `core_mail_senders`
  a `core_mail_outbox` každého zdroje dat bez ohledu na moduly.
- Vzor načítání registrací z modulů: `src/Api/RecordSenderProviderLoader.php`.
- Pořadí úloh slotu `minute`: dnes `mail-outbox-run` jako první úloha
  `core.mail`; `CronJobRegistry` řadí podle `order`, pak podle **id modulu**
  (`ksort`), pak podle pořadí deklarace. `core.mail` je v tom řazení před
  `core.mailOutbound`, takže přesun bez `order` úlohu posune za tři úlohy
  `core.mail` (výchozí `order` je 500).
- Na `core.mail` zůstávají navázané dvě věci odchozí pošty, které deklarace
  výše nejmenují (průzkum 2026-12-21):
  - katalog `core.mail.safetyActions` (`config/safetyActions.jsonc`) — čte ho
    sloupec `core_mail_outbox.safety_action` (`cfgItem`), vedle něj
    `core_mail_sent_messages.safety_action` a `SentMessageTransportInfo`;
  - texty `SendersViewer` ze sekce `texts` katalogu
    `core.mail.viewerDetailLabels` (`smtp`, `username`, `password`,
    `valueSet`, `valueNotSet`, `passwordSet`, `noPassword`, `setPassword`).
- `core_mail_outbox.recipient_person_id` má `reference` na
  `base_persons_persons` — tabulku, kterou zdroj dat hostingu nemá.
- `SentMessageOutboxListener` bere v konstruktoru `SentMessageStore`, ne
  spojení; `src/Core` loadery z `Shipard\Api` nikde neimportuje.
- `MailServiceFactory::create()` volá sedm míst: `PasswordController`, tři
  příkazy fronty, `RecordSendServiceFactory`, `dispatchSentMessages()`
  v `public/index.php` a `RecordSendTest`. Cesty modulů (`ModulePathResolver`)
  má po ruce jen `RecordSendServiceFactory` a `public/index.php`.
- Testy, které dnes tvrdí opak cílového stavu: `HelpDriftTest` (konstanta
  `HOSTING_MODULES` a tvrzení, že hosting `mail-outbox-run` nenabízí),
  `CronJobRegistryTest` a `CronCommandTest` (úloha patří `core.mail`).
- Testy pozvánky jsou jen jednotkové (`PasswordControllerTest` s podvrženou
  frontou); integrační sada běží nad zdrojem dat `install.base`
  (`SHIPARD_INTEGRATION_DS_PATH`), zdroj dat `install.hosting` v ní není.
- API příloh (`/_attachments…`) je dostupné každému přihlášenému
  a `core_attachments_files` není `adminOnly`; zdroj dat hostingu dnes
  `core.attachments` nemá.

## Rozhodnutí k designu (návrh)

- **D1 — Nový modul jádra `core.mailOutbound`** (cs „Odchozí pošta“),
  závislost jen `core.system` (bez `core.attachments` — D12). Na něm závisí
  `core.mail` a `install.hosting` (výslovně v `dependencies`). Druh: jádro
  (bez `kind`).
- **D2 — Modul převezme odchozí poštu celou**: tabulky fronty, logu
  a odesílatelů, viewer odesílatelů, položky Nastavení, stránku Odchozí pošta,
  příkazy `mail-outbox-run`, `mail-outbox-retry`, `mail-send-test`, úlohu
  cronu a upozornění zdraví fronty. Třídy příkazů a `SendersViewer` se
  přesunou do `modules/core/mailOutbound/src/` (namespace
  `Shipard\Module\Core\MailOutbound\…`). Kód v `src/Core/Mail/` zůstává.
  Odeslaná pošta (`core_mail_sent_messages`), schránky, došlá pošta a AI
  zůstávají v `core.mail`.
- **D3 — Žádná migrace dat ani přejmenování.** Tabulky dál `core_mail_*`
  se svým `tableId`, id vieweru `core.mail.senders`, upozornění
  `core.mail.outbox_health`, klíč `mail.defaultFrom` a jména příkazů se
  nemění. Pojmenování `{skupina}_{modul}_` tu je výslovná výjimka, zapsaná
  v `docs/table-definitions.md` (kapitola o pojmenování) a komentářem
  v `module.jsonc` nového modulu. Pozor na kontroly, které by z prefixu id
  odvozovaly modul — žádná dnes není (ověřeno 2026-12-21), nepřidávat.
- **D4 — Posluchač výsledku transportu se registruje deklarací.** Pole
  `mailOutboxListeners` v `module.jsonc` (`{prefix, class}`, třída
  s rozhraním `Core\Mail\OutboxOriginListener`), sběr jako
  `RecordSenderProviderLoader` (shodný prefix dvou modulů = chyba
  konfigurace). `core.mail` deklaruje `SentMessageOutboxListener` s prefixem
  `SentMessageStore::ORIGIN_REF_PREFIX`. `MailServiceFactory` napevno nic
  z `core.mail` nezná. Kde factory nemá k dispozici moduly zdroje dat
  (volání z `PasswordController`, příkazy), vezme je z `DataSourceConfig`
  stejně jako loader. Upřesnění v D11.
- **D5 — Fronta, log a odesílatelé jsou `adminOnly`** (bezpečnostní oprava,
  všechny zdroje dat, commit 1 — nezávislý na D1–D4, nasadit hned).
  `GET /_mail/sender-addresses` dostane vlastní pravidlo: každý přihlášený
  uživatel (odpověď nese jen adresy, ne SMTP údaje) — výjimka s důvodem
  v komentáři a v `docs/mail/outbound.md`. Zápis hesla odesílatele
  (`POST /_mail/senders/{id}/password`) zůstává jen pro správce. Ověřit, že
  nic, co dělá ne-správce, nečte tyto tabulky přes `TableAccessGuard`
  (Odeslaná pošta čte frontu službou napřímo — `SentMessageTransportInfo`).
  **Ověřeno 2026-12-21:** přes strážce je nečte nic — `SentMessageTransportInfo`,
  `NumberSeriesForm` a `NumberSeriesDocument` (`AllowedSenders`) jdou službou,
  nástroje MCP ani frontend tabulky přímo nečtou.
- **D6 — Kontroly podle modulu.** `doctor` sekci odchozí pošty pouští jen
  u zdroje dat s aktivním `core.mailOutbound` (jinak řádek „outbound mail
  module not active“, ne chyba); moduly zjišťuje `DataSourceModules::activeIds()`
  a když je určit nejde (`null`), sekce běží jako dnes. `mail-outbox-run`
  zůstává první úlohou slotu `minute` — přesun by ho posunul za úlohy
  analýzy (viz Kontext), úloha proto dostane `"order": 100`.
- **D7 — Přechod.** `ds-upgrade` založí tabulky na zdroji dat hostingu
  (nový modul je v uzávěru `install.hosting`). Ostatní zdroje dat: beze změny
  dat (tytéž tabulky, jiný vlastník). Zdroj dat, který má `core.mail`
  zapsaný v `modules` ručně, funguje dál; odebrání je věc správce.
- **D8 — Dokumentace.** `docs/mail/outbound.md` (modul, D4, D5),
  `docs/hosting.md` (poznámka u D8/D11: hosting má odchozí poštu, ne
  příjem), `docs/cli.md` (věta „Zdroj dat hostingu nemá … `mail-outbox-run`“
  a řádky „Modul:“ u tří příkazů), `docs/modules.md` (pole
  `mailOutboxListeners`), `docs/table-definitions.md` (výjimka D3),
  `CLAUDE.md` (tabulka `docs/mail/outbound.md`), `modules/README.md`
  přes `php scripts/modules-index.php`. Navíc `docs/cli.md` → tabulka
  slotů cronu (řádek `minute`: modul úlohy).

### Doplnění z průzkumu kódu (2026-12-21, návrh)

- **D9 — Katalog `core.mail.safetyActions` jde s frontou.** Soubor
  `config/safetyActions.jsonc` a jeho registrace se přesunou do
  `core.mailOutbound`; id katalogu se nemění (D3). `core_mail_sent_messages`
  a `SentMessageTransportInfo` ho čtou dál — `core.mail` na novém modulu
  závisí. Bez přesunu by sloupec `safety_action` fronty na hostingu neměl
  hodnoty výčtu.
- **D10 — Texty vieweru odesílatelů v katalogu nového modulu.** Nový katalog
  `core.mailOutbound.viewerDetailLabels` (sekce `texts`) s osmi klíči
  `SendersViewer`; z `core.mail.viewerDetailLabels` se odeberou jen klíče,
  které už nic v `core.mail` nečte (ověřit `grep` před smazáním —
  `ViewerDetailLabelsCatalogTest`). Katalogy se mezi moduly neslučují, proto
  nový, ne rozšíření starého. Bez toho by viewer na hostingu mluvil tiše
  anglicky.
- **D11 — Jak se posluchač (D4) vytvoří a kde žije loader.** Třída
  z `mailOutboxListeners` se vytváří `new $class($db)` — jediný povinný
  argument konstruktoru je `DataSourceConnection`; pravidlo nad stromem to
  hlídá spolu s rozhraním. `SentMessageOutboxListener` si
  `SentMessageStore` vytvoří sám (nepovinný druhý argument pro test).
  Loader patří do `src/Core/Mail/` nad `ModuleLoader` + `ModuleResolver`
  (ne do `Shipard\Api` — `src/Core` na něm nezávisí).
  `MailServiceFactory::create()` dostane nepovinný `?ModulePathResolver`;
  bez něj si ho složí ze `ServerConfig` (`fromServerConfig()` s hlavním
  kořenem `modules/`), a když `server.json` přečíst nejde, jen z hlavního
  kořene. Prefix je v `module.jsonc` literál `sentMessage:` — test ho
  porovná s `SentMessageStore::ORIGIN_REF_PREFIX`. Chyba konfigurace
  (shodný prefix, třída mimo kontrakt) je výjimka při skládání služby, ne
  tiché vynechání posluchače.
- **D12 — Odchozí pošta na `core.attachments` nezávisí** (rozhodnuto
  2026-12-21). Závislost by na zdroj dat hostingu přinesla tabulku
  `core_attachments_files` a s ní funkční API příloh pro každého
  přihlášeného, tedy i pro zákazníka portálu (#191 D10) — stejná vlastnost,
  kvůli které na hosting nesmí `core.mail`. `MailServiceFactory` proto dá
  `MailComposer` přílohovou službu jen tam, kde je `core.attachments` mezi
  aktivními moduly zdroje dat; zpráva s přílohou bez modulu je chyba složení
  zprávy s jasnou hláškou (pozvánka ani obnova hesla přílohy nemají).
  `core.mail` závisí na `core.attachments` dál sám.
- **D13 — Odkaz fronty na osoby.** Sloupec `recipient_person_id` s referencí
  na `base_persons_persons` zůstává (D3: žádná změna schématu). První krok
  commitu 2 ověří na zdroji dat hostingu, že detail a automatický formulář
  fronty s referencí na chybějící tabulku nespadnou; kdyby spadly, řeší se
  to obecně v místě, které referenci vykládá (chybějící tabulka = pole bez
  dohledání), ne úpravou na míru frontě.

## Co je potřeba udělat

### Commit 1 — `fix(mail): fronta a odesílatelé odchozí pošty jen pro správce (#??? D5)`

**Hotovo 2026-12-21.** Testy práv jdou nad skutečnými definicemi tabulek
(`MailOutboundTablesAccessTest`); `MailControllerSenderAddressesTest` měl
test, který pro ne-správce čekal 403 — je obrácený. Zbývá nasazení, issue
a proklik s ne-správcem v aplikaci.

- `"adminOnly": true` v `core_mail_outbox.jsonc`, `core_mail_outbox_log.jsonc`,
  `core_mail_senders.jsonc` (+ zmínka v příslušných `.md`).
- `MailController::senderAddresses()`: místo `guardTable` jen přihlášený
  uživatel (fail-closed middleware to už zajišťuje), komentář s důvodem.
- Testy: CRUD `list` / `show` / `create` nad třemi tabulkami → 403
  `FORBIDDEN_ADMIN_ONLY` pro ne-správce, 200 pro správce;
  `sender-addresses` 200 pro ne-správce; viewer a formulář odesílatelů pro
  ne-správce 403.
- `docs/mail/outbound.md` — práva u `sender-addresses` a tabulek.

### Commit 2 — `refactor(mail): odchozí pošta jako modul core.mailOutbound (#??? D1–D4, D6, D7)`

**Hotovo 2026-12-21.** Jak to dopadlo proti zadání:

- **D13 ověřeno:** `reference` sloupce čte jen číselné formátování
  sub-tabulky, vazba `multilookup` a `MetaController` (pošle řetězec
  klientovi) — automatický formulář ani viewer ji nevykládají. Na volném
  zdroji dat hostingu (`gn5c-m`, bez tabulky osob) definice formuláře fronty,
  logu i odesílatelů vrací 200. Žádná obecná úprava nebyla potřeba.
- **D11:** deklarace i pravidla jsou v jedné třídě `Core\Mail\OutboxListeners`
  (`declared()` / `register()` / `violations()` / `problemOf()`) — kontrakt
  konstruktoru je jiný než u tříd bez argumentů, proto ne `ModuleClassRules`.
  Nad stromem ji pouští `OutboxListenersTest`. Stejný prefix ve dvou
  aktivních modulech a třída mimo kontrakt jsou výjimka při skládání služby.
- **Původce zkušební zprávy:** `mail-send-test` zařazuje s `origin_module`
  `core.mailOutbound` (příkaz se přestěhoval; hodnotu nic nečte). Odeslaná
  pošta zařazuje dál jako `core.mail`.
- **Zdroj dat bez seznamu modulů** v `main.json` nemá posluchače ani přílohy
  (továrna jde podle resolvovaných modulů). Takový zdroj dat nemá ani
  tabulky Odeslané pošty.
- **Oprava mimo zadání:** `RecordSendTest` (integrační) četl sloupec fronty
  `source_ref`, který se od #185 D70 jmenuje `origin_ref` — test selhával už
  před přesunem.
- **Ověřeno naživo** na `gn5c-m` (`install.hosting`, pojistka serveru
  `drop`): `ds-upgrade` založil tři tabulky; Nastavení → Ostatní → Pošta má
  čtyři položky; pozvánka bez `mail.defaultFrom` končí `MAIL_NOT_CONFIGURED`
  (dřív chybějící tabulka), s nastavenou adresou jde do fronty a skončí
  `sent` se `safety_action = dropped` (pozvánka se odesílá hned při
  zařazení); zpráva zařazená bez odeslání počká na `mail-outbox-run`, který
  ji zpracuje — příkaz je v nabídce `shpd-ds` i v tiku
  `cron --slot minute --ds`. Na `jfpl-7` (`install.base`) `ds-upgrade` beze
  změny tabulek pošty, `RecordSendTest` nad `blkm-i` zelený.
  Neověřeno: proklik v prohlížeči (Nastavení hostingu, dialog Odeslat).

- **První krok:** ověření D13 na volném zdroji dat `install.hosting`.
- `modules/core/mailOutbound/module.jsonc` podle D1–D2 (vč. `name:cs/en`,
  `description`), přesun deklarací z `core.mail`, přesun tříd příkazů
  a `SendersViewer` (upravit importy a testy, které je referencují —
  `tests/Unit/Module/Core/Mail/Command/Mail{OutboxRun,OutboxRetry,SendTest}CommandTest.php`
  jdou do `tests/Unit/Module/Core/MailOutbound/`). S tabulkami se stěhují
  i jejich `.md` a odkazy na ně v dokumentaci.
- D9: `config/safetyActions.jsonc` a registrace katalogu do nového modulu.
- D10: katalog `core.mailOutbound.viewerDetailLabels`, `SendersViewer` čte
  z něj.
- `core.mail` → `dependencies` + `core.mailOutbound`;
  `install.hosting` → `dependencies` + `core.mailOutbound`.
- D4, D11: pole `mailOutboxListeners` v `ModuleDefinition::fromArray()`,
  loader v `src/Core/Mail/`, `MailServiceFactory` s nepovinným
  `ModulePathResolver` (sedm volajících — viz Kontext), deklarace
  v `core.mail`; pravidla nad stromem (třída existuje, implementuje rozhraní,
  konstruktor podle D11) do existujících pravidel modulů.
- D6: `DoctorCommand`, `"order": 100` u úlohy cronu (`CronJobRegistryTest`,
  `CronCommandTest` — úloha patří `core.mailOutbound` a je ve slotu první).
- D12: závislost nového modulu jen `core.system`; přílohová služba
  v `MailServiceFactory` podle aktivního modulu, `MailComposer` bez ní
  zprávu s přílohou odmítne.
- Testy:
  - zdroj dat s `install.hosting`: resolvované moduly obsahují
    `core.mailOutbound`, ne `core.mail` ani `base.persons`; schéma obsahuje
    tři tabulky; `shpd-ds` nabízí `mail-outbox-run`;
  - pozvánka na zdroji dat `install.hosting` (`PasswordController::invite`)
    zařadí zprávu do fronty: existující testy pozvánky jsou jednotkové
    a integrační sada hostingový zdroj dat nemá (viz Kontext), proto test
    nad stromem modulů se skutečnou `MailServiceFactory` (moduly
    `install.hosting`, bez `core.mail`) a ověření naživo podle „Hotovo když“;
  - `MailServiceFactory` bez `core.mail` posluchač Odeslané pošty
    neregistruje, s ním ano; odeslání záznamu (`RecordSendTest`) dál
    propisuje výsledek do Odeslané pošty;
  - Nastavení hostingu má v pododdílu Pošta položky odchozí pošty
    (`/_ui/settings/navigation` pro správce).
- `HelpDriftTest`: `HOSTING_MODULES` doplnit o nový modul (a jeho
  závislosti) a obrátit tvrzení o `mail-outbox-run`; nápověda CLI podle
  přesunu příkazů.
- Test definice nového modulu (vzor `MailModuleDefinitionTest`):
  `keepOnReset` odesílatelů, prefix posluchače = konstanta.

### Commit 3 — `docs(mail): odchozí pošta jako samostatný modul (#??? D8)`

**Hotovo 2026-12-21.** Navíc proti D8: `modules/core/mailOutbound/README.md`,
odkaz z README modulu `core.mail` a řádek `doctor` v `docs/cli.md` (zdroj
dat bez modulu). Oddíl Práva říká, proč jsou tabulky jen pro správce
(fronta drží těla zpráv s jednorázovými odkazy, odesílatel určuje cestu
pošty); dřívější stav nepopisuje — to patří do issue po nasazení.

- Dokumentace podle D8, `php scripts/modules-index.php`,
  `python3 scripts/tasks-index.py`, hlavička `**Stav:**`.
- `docs/mail/outbound.md` → oddíl Práva: doplnit plné zdůvodnění D5
  (commit 1 ho záměrně nechal stručné — repozitář je veřejný a oprava
  ještě nebyla nasazená).

## Mimo rozsah

- Příjem pošty na hostingu (schránky, mail-router pro hosting DS).
- Nastavení relay a domén pro ostrý provoz — #204.
- Přejmenování tabulek `core_mail_outbox*` / `core_mail_senders` (D3).
- Úklid fronty (prune starých zpráv) a vymazání těla zpráv s tokenem po
  odeslání — samostatné téma, pokud se ukáže potřeba.

## Hotovo když

- [ ] Ne-správce dostane na CRUD, viewer i formulář fronty, logu
      a odesílatelů 403; dialog Odeslat mu dál nabídne adresy odesílatele.
- [x] Na zdroji dat `install.hosting` (volný, dev server) `ds-upgrade` založí
      tři tabulky, Nastavení → Ostatní → Pošta ukazuje Odesílatele pošty,
      frontu, log a stránku Odchozí pošta, pozvánka uživatele odejde do
      fronty (s pojistkou `mail.safety` dev serveru) a `mail-outbox-run` ji
      zpracuje.
- [x] Běžný zdroj dat (`install.base`): beze změny chování — odeslání faktury
      e-mailem, Odeslaná pošta s výsledkem transportu, `doctor` bez nových
      nálezů.
- [x] `vendor/bin/phpunit` (cíleně, pak celá sada) a pre-commit kontroly
      prošly; hlavička `**Stav:**` aktualizovaná.
