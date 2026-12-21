# Odchozí pošta jako samostatný modul jádra a fronta jen pro správce (#??? D1–D8)

**Stav:** částečně — commit 1 (D5: fronta, log a odesílatelé jen pro správce) hotový 2026-12-21; zbývá jeho nasazení a issue, commity 2–3 (D1–D4, D6–D8) čekají na schválení návrhu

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
  `core.mail`; `CronJobRegistry` řadí podle `order` a pořadí modulů.

## Rozhodnutí k designu (návrh)

- **D1 — Nový modul jádra `core.mailOutbound`** (cs „Odchozí pošta“),
  závislosti `core.system`, `core.attachments`. Na něm závisí `core.mail`
  a `install.hosting` (výslovně v `dependencies`). Druh: jádro (bez `kind`).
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
  stejně jako loader.
- **D5 — Fronta, log a odesílatelé jsou `adminOnly`** (bezpečnostní oprava,
  všechny zdroje dat, commit 1 — nezávislý na D1–D4, nasadit hned).
  `GET /_mail/sender-addresses` dostane vlastní pravidlo: každý přihlášený
  uživatel (odpověď nese jen adresy, ne SMTP údaje) — výjimka s důvodem
  v komentáři a v `docs/mail/outbound.md`. Zápis hesla odesílatele
  (`POST /_mail/senders/{id}/password`) zůstává jen pro správce. Ověřit, že
  nic, co dělá ne-správce, nečte tyto tabulky přes `TableAccessGuard`
  (Odeslaná pošta čte frontu službou napřímo — `SentMessageTransportInfo`).
- **D6 — Kontroly podle modulu.** `doctor` sekci odchozí pošty pouští jen
  u zdroje dat s aktivním `core.mailOutbound` (jinak řádek „outbound mail
  module not active“, ne chyba). `mail-outbox-run` zůstává první úlohou
  slotu `minute` (nastavit `order`, pokud by ho přesun posunul za úlohy
  analýzy).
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
  přes `php scripts/modules-index.php`.

## Co je potřeba udělat

### Commit 1 — `fix(mail): fronta a odesílatelé odchozí pošty jen pro správce (#??? D5)`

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

- `modules/core/mailOutbound/module.jsonc` podle D1–D2 (vč. `name:cs/en`,
  `description`), přesun deklarací z `core.mail`, přesun tříd příkazů
  a `SendersViewer` (upravit importy a testy, které je referencují).
- `core.mail` → `dependencies` + `core.mailOutbound`;
  `install.hosting` → `dependencies` + `core.mailOutbound`.
- D4: pole `mailOutboxListeners` v `ModuleDefinition::fromArray()`, loader,
  `MailServiceFactory`, deklarace v `core.mail`; pravidla nad stromem
  (třída existuje a implementuje rozhraní) do existujících pravidel modulů.
- D6: `DoctorCommand`, pořadí úlohy cronu (`CronJobRegistryTest`,
  `CronCommandTest` — úloha patří `core.mailOutbound`).
- Testy:
  - zdroj dat s `install.hosting`: resolvované moduly obsahují
    `core.mailOutbound`, ne `core.mail` ani `base.persons`; schéma obsahuje
    tři tabulky; `shpd-ds` nabízí `mail-outbox-run`;
  - pozvánka na zdroji dat `install.hosting` (`PasswordController::invite`)
    zařadí zprávu do fronty (integrační, vzor existujících testů pozvánky);
  - `MailServiceFactory` bez `core.mail` posluchač Odeslané pošty
    neregistruje, s ním ano; odeslání záznamu (`RecordSendTest`) dál
    propisuje výsledek do Odeslané pošty;
  - Nastavení hostingu má v pododdílu Pošta položky odchozí pošty
    (`/_ui/settings/navigation` pro správce).
- `HelpDriftTest` / nápověda CLI podle přesunu příkazů.

### Commit 3 — `docs(mail): odchozí pošta jako samostatný modul (#??? D8)`

- Dokumentace podle D8, `php scripts/modules-index.php`,
  `python3 scripts/tasks-index.py`, hlavička `**Stav:**`.

## Mimo rozsah

- Příjem pošty na hostingu (schránky, mail-router pro hosting DS).
- Nastavení relay a domén pro ostrý provoz — #204.
- Přejmenování tabulek `core_mail_outbox*` / `core_mail_senders` (D3).
- Úklid fronty (prune starých zpráv) a vymazání těla zpráv s tokenem po
  odeslání — samostatné téma, pokud se ukáže potřeba.

## Hotovo když

- [ ] Ne-správce dostane na CRUD, viewer i formulář fronty, logu
      a odesílatelů 403; dialog Odeslat mu dál nabídne adresy odesílatele.
- [ ] Na zdroji dat `install.hosting` (volný, dev server) `ds-upgrade` založí
      tři tabulky, Nastavení → Ostatní → Pošta ukazuje Odesílatele pošty,
      frontu, log a stránku Odchozí pošta, pozvánka uživatele odejde do
      fronty (s pojistkou `mail.safety` dev serveru) a `mail-outbox-run` ji
      zpracuje.
- [ ] Běžný zdroj dat (`install.base`): beze změny chování — odeslání faktury
      e-mailem, Odeslaná pošta s výsledkem transportu, `doctor` bez nových
      nálezů.
- [ ] `vendor/bin/phpunit` (cíleně, pak celá sada) a pre-commit kontroly
      prošly; hlavička `**Stav:**` aktualizovaná.
