# Tasks — pracovní zadání pro Claude Code

Tato složka obsahuje zadání (PRD, task prompts) pro implementační práce.
Každý soubor je samostatný úkol pro jednu Claude Code session, případně
PRD popisující větší fázi rozdělenou na sub-tasky.

Tasky se po dokončení **nemažou** — slouží jako historický záznam designu
a rozhodnutí. Když narazíš na nesoulad mezi taskem a aktuálním stavem
kódu, věř kódu (kód je živý, task je momentka).

Níže je **kompletní index podle oblastí**. Řídící / designové dokumenty
jednotlivých subsystémů žijí v [`docs/`](../docs/README.md).

---

<!-- STAV:BEGIN — generováno scripts/tasks-index.py, needituj ručně -->

## Stav

Celkem 610 tasků: **naplánováno** 6 · **částečně** 38 · **zrušeno** 1 · **hotovo** 565.

Zdroj pravdy je řádek `**Stav:**` v hlavičce každého tasku; tato
tabulka je generovaná (`scripts/tasks-index.py`). Hotové tasky se
nevypisují — níže je jen to, co není dokončené.

| Task | Stav | Poznámka |
|------|------|----------|
| `ai-profile-sync-in-ds-upgrade.md` | naplánováno | sync není v `DsUpgradeCommand` |
| `auth-phase0a-hardening.md` | naplánováno | rate limiting a evidence neúspěšných přihlášení chybí |
| `backup-data-source.md` | naplánováno | zadání 2026-12-27 (#203 D1–D3, D6, D9) |
| `dashboard-alert-grouping.md` | naplánováno | design schválen 2026-07-16, neimplementováno |
| `import-dialog-confirm.md` | naplánováno | 2026-12-30 |
| `migration-check.md` | naplánováno | návrh, čeká na schválení rozhodnutí M1–M7, pak implementace |
| `accbal-operation-first.md` | částečně | kód, testy a docs hotové 2026-09-22 (5 commitů); ověřeno na `btpg-p` po resetu + reimportu 2026-09-22 (rok 2026: 104 dluhů, přeplatky 0, uzávěrkové řádky 0, nastavení `legacy`; zbývajících 8 párů proti starému = proformy → #69 D21); zbývá `ds-upgrade` + reset/reimport a srovnání `e8w1-i` |
| `accbal-payment-side.md` | částečně | generátor, viewer, testy a docs hotové 2026-09-22 (3 commity, bez změny schématu); zbývá `btpg-p` po `old_shipard` task 41 + reimportu: `accbal-regenerate --all`, kontrola Přijaté zálohy 2026 (bankovní 324 jako předpisy, `bal_side` 0, +) a Poskytnuté zálohy ≈ starý 17 / 178 078, výsledek do #69 |
| `accbal-prefix-precedence.md` | částečně | generátor, testy a docs hotové 2026-09-22 (2 commity, bez změny schématu); lookup přednost neuplatňuje (skupinu nese `balance` v klíči, `docs/accbal.md` §5.1); zbývá `btpg-p`: přesun 325201/325202 do Přijatých záloh (nastavení, David) + `accbal-regenerate --all` + kontrola 13 / ≈86 a výsledek do #69 |
| `accbal-proforma-closure.md` | částečně | kód hotový 2026-09-23 (5 commitů, #79 D3b/D3c): |
| `accbal-proformas-out.md` | částečně | kód hotový 2026-09-23 (4 commity, #79 D2/D3a); |
| `addons-settings-page.md` | částečně | kód, testy a dokumentace hotové 2026-11-29 (6 commitů); zbývá proklik stránky s přihlášením (ne-admin, read-only, blok s neodeslanou tržbou, Nedokončeno naostro) a `ds-upgrade` zdrojů dat |
| `ai-bedrock-eu.md` | částečně | kroky 1–5 hotové 2026-10-11 (5 commitů, celá sada 9 027 testů; `ds-upgrade` jen `4l3j`); ověření 1–7 s reálným klíčem odloženo: přihlášení klíčem i tvar chyb ověřeny, ale testovací účet AWS nemá přístup k žádnému modelu Anthropicu (403 „not available for this account“ i přímo v konzoli AWS) — řeší se na straně AWS; po zpřístupnění stačí `shpd-ds ai-test` a body 2–5, 7, výsledek do #85 |
| `auth-fail-closed.md` | částečně | kód, testy a dokumentace hotové 2026-11-30 (3 commity); ověřeno 2026-11-30 (body 1–3 na zdroji dat `free` vlastní maticí požadavků, body 4–6 ručně v Chromu, Safari a aplikaci na Macu); zbývá nasazení a veřejná issue (D5) |
| `dev-https.md` | částečně | kód, testy a dokumentace hotové 2026-11-27 (6 commitů, celá sada 13 686 testů); na dev serveru ověřeno 2026-11-27: `sudo shpd-server dev-https`, https na IP i na jméno v prohlížeči, `doctor`, testovací kolo přes https na IP (20/20 karet); IPv6 jen na vyžádání v `tasks/dev-https-ipv6.md` (#183 D8); zbývá vypnutí všech https vstupů na serveru (odstranění site) a bootstrap na čisté VM a ve WSL |
| `doc-number-release-on-data-save.md` | částečně | kód + testy hotové 2026-08-13; zbývá D2 (reset test DS), ruční proklik a read-only verifikace na alfě |
| `doc-proforma-out.md` | částečně | kód hotový 2026-09-23 (4 commity, #79 D1), `ds-upgrade` |
| `docs-import-party-snapshots.md` | částečně | kód, testy a docs hotové 2026-09-01; zbývá ověření po re-importu qrce (task 29 old_shipard, ops) — poslední dva body checklistu |
| `ds-go-live.md` | částečně | kód, testy a dokumentace hotové 2026-12-27 (7 commitů: U20 `dataset-seed` na produkci; U12, U14 `goLiveHandlers` a handlery čtyř modulů; U18 reset s nastavením firmy; U11, U13–U17 služba `Core\DataSource\GoLive`; U10, U19 `shpd-ds ds-mode live` a `ds-conversion off` jako chyba; `docs/` a `help/`), ověřeno příkazem nad jednorázovými zdroji dat třídy `free` (převod s frontou pošty, dokončení přerušeného přechodu, zkušební s ukázkovou sadou a `--empty`); zbývá ověření člověkem na ostrém hostingu (`--dry-run` a přechod s `--keep-data` nad zkušebním zdrojem dat, `--dry-run` nad zdrojem dat v převodu) |
| `exchange-received-foreign-vat.md` | částečně | commity 1/3–3/3 hotové 2026-11-11 (D1–D4, náhled, help, varianta korpusu 11); ověřeno na dev zdroji 2026-11-11 datovou sadou plátce (body 1, 5, 6; `dataset-verify` 6× `ok`), body 2–4 jen testy; zbývá ruční proklik náhledu (body 2–4); navazuje `mail-card-band-special-place.md` (D17, D18) |
| `help-inactive-modules.md` | částečně | kód, testy a dokumentace hotové 2026-11-29 (2 commity); zbývá ověřit v chatu ve zdroji dat bez doplňku, že model poznámku respektuje (jinak doplnit `systemPrompt`) |
| `hosting-09-federated-login.md` | částečně | kód + testy + docs hotové 2026-08-14 (commity 1–3); zbývá ds-upgrade na hostingu, zapnutí Google/GitHub na alfě dle runbooku (mutace — David) a ruční E2E řetěz |
| `import-accounting-rules.md` | částečně | implementace hotová 2026-12-09 (U1–U7); ověřeno 2026-12-10 kódem, cílenými testy a převodem v `kb33-r…` (kap. Výsledek ověření): od 2024 rozpad 602 po analytikách přesně, starší roky jen součty (známé omezení D11, varianta A); zbývá ověření na dalších zdrojích dat — #185 D156–D161 (#197 D11, etapa 3) |
| `items-vat-groups-exchange.md` | částečně | kód, testy, dokumentace a nápověda hotové 2026-12-24 (4 commity; unit sada, integrační testy sad a dokladů na `blkm-i`, převodu na `vlm9-y`); zbývá ruční proklik (krok Položky převodu, výběr skupiny Mimo DPH na položce) |
| `local-dev-bootstrap.md` | částečně | skripty, cloud-init a docs hotové 2026-10-03 (4 commity, #96 D17–D25); ověřeno na čisté Multipass VM 26.04 (aarch64) podle `docs/local-dev.md`: cloud-init bootstrap, opakovaný běh s `--with-render --with-ssh`; zbývá WSL na Windows (čeká na Windows build `remote-dev-bridge`) |
| `mail-import-partner-title.md` | částečně | implementace, testy a dokumentace hotové 2026-09-10 (5 commitů), backfill ověřen na dev DS; zbývá nasazení na alfu, re-import a SQL kontroly ze sekce „Ověření na alfě“ |
| `mail-message-centric.md` | částečně | Fáze A–D v tomto repozitáři hotové (schéma, /result v4, |
| `mail-outbound-module.md` | částečně | kód i dokumentace hotové 2026-12-21 ve třech commitech (D1–D13); zbývá odeslání a nasazení, issue (až po nasazení commitu 1) a proklik v aplikaci s ne-správcem a na zdroji dat hostingu |
| `mail-preprocess.md` | částečně | Fáze 1 hotová (2026-08-29, 6 commitů), otevřený jen Bolt E2E na alfě (živý odkaz ze vzorku); Fáze 2 (`renderBodyToPdf`, `renderIfHtml`, aktivace Apple/Google) hotová 2026-08-29 — `tasks/mail-preprocess-phase2.md` |
| `mail-safety.md` | částečně | implementace, testy a docs hotové 2026-10-05 (3 commity); `drop` ověřen na dev serveru (CLI i proklik UI); zbývá ověřit `redirect` proti skutečnému SMTP a nastavit `mail.safety` na testovacím serveru (člověk), `ds-upgrade` zdrojů dat při nasazení |
| `markdown-editor-phase1.md` | částečně | kód, testy a dokumentace hotové 2026-12-02 (6 commitů), ručně proklikané texty na tiscích, okno Odeslat, telefon a tmavý vzhled; zbývá skutečné odeslání a vzhled v poštovních klientech, detail a formulář Odeslané pošty, převod D15 na zdroji dat se stávajícím textem e-mailu a nasazení (`ds-upgrade` všech zdrojů dat, `npm run build`) — checklist v #192 |
| `native-escpos-render.md` | částečně | kód, testy, vzory a dokumentace hotové 2026-11-28 v sedmi commitech, ověřeno na dev zdroji dat (CLI + náhled); zbývá ruční ověření na skutečné tiskárně, úzké i široké (odchylky od zadání v oddílu Odchylky) |
| `native-print-jobs.md` | částečně | kód, testy a dokumentace hotové 2026-11-28 (#177 D4, D11, D25, D33, U8, U19, U36–U43), celý postup ověřený se simulací mostu v headless prohlížeči; zbývá ruční proklik přihlášeným administrátorem (přehled Tiskové úlohy, přiřazení role ve formuláři zařízení, `DS_READ_ONLY` naživo) — viz Hotovo když |
| `pos-sale-screen.md` | částečně | kód, testy a dokumentace hotové 2026-12-24 (6 commitů: prodej na serveru, logika obrazovky bez DOM, obrazovka `Pos.svelte` se sdílenou `NumberPad` a tokeny dlaždic, hledání a čtečka, kasa na zařízení, dokumentace); ověřeno integračními testy a v headless prohlížeči se simulací mostu nad `8yft` (obnovení stránky, výpadek spojení, dvě okna, čtečka, kasa zařízení, šířka telefonu a tabletu, tmavý vzhled); zbývá ruční proklik, zkouška se skutečnou čtečkou v režimu klávesnice a se zařízením v nativní aplikaci |
| `prints-languages.md` | částečně | implementace hotová (4 commity); čeká na revizi formulací `sk` / `de` kolegy (sekce „Formulace k revizi“ na konci) a `ds-upgrade` zdrojů dat při nasazení |
| `prints-look-fixes.md` | částečně | implementace hotová 2026-11-20 (3 commity, #162 D135–D140), ručně proklikané 2026-11-20 (výsledek v #162), doplněk D141 hotový 2026-11-20; zbývá ověření světlé čáry řádků na tiskárně |
| `prints-look.md` | částečně | implementace hotová 2026-11-20 (5 commitů, #162 D125–D134), ručně proklikané 2026-11-20; úpravy po prokliku v `tasks/prints-look-fixes.md`; #100 zavřené; zbývá revize `sk` / `de` popisku datové schránky kolegou (sekce „Formulace k revizi“) |
| `prints-phase3.md` | částečně | kód, dokumentace a nápověda hotové 2026-10-05 (#90 D46–D52; podklad loga z D46 po prokliku zrušen); ověřeno na ukázkovém zdroji včetně ručního prokliku nastavení a výsledného tisku, `ds-upgrade` jen tam; zbývá nasazení na alfu (`ds-upgrade` všech zdrojů — bez něj se tiskne bez textů a s výchozím vzhledem) a komentář do #90 |
| `prints-phase4.md` | částečně | implementace hotová (7 commitů); zbývá ověření skutečného odeslání přes SMTP (dev server nemá relay), ruční proklik dialogu a náhledů PDF, `ds-upgrade` zdrojů dat při nasazení a revize `sk` / `de` textů e-mailu (`tasks/prints-languages.md`) |
| `sales-registration-phase2.md` | částečně | kód, testy a dokumentace hotové 2026-11-26 v sedmi commitech (#171 D4–D8, D13, D18–D25, U5–U12), ověřeno živě proti playgroundu a ručním proklikem 2026-11-26, úpravy po prokliku hotové 2026-11-26 (`tasks/sales-registration-phase2-fixes.md`); zbývá nasazení |
| `sales-registration-phase3.md` | částečně | kód, testy a dokumentace hotové 2026-11-26 v pěti commitech (#171 D8b–D8d, D13, U13–U25), ověřeno živě proti playgroundu a ručním proklikem 2026-11-27, U23–U25 schválená a zapsaná v #171; zbývá nasazení |
| `testing-clean-server.md` | částečně | kód a docs hotové 2026-10-27 (#146 D1–D9); nálezy z běhu 1 na Macu N3, N5–N10 opravené 2026-10-28 (N7 = D10 `bcmath`), N4 až po běhu na QEMU; `php8.5-bcmath` na testovacím serveru doinstalovaný 2026-10-28; zbývá ruční ověření 1–4 na AVF i QEMU, časy do § 22 a výsledek do #146 |
| `testing-phase3.md` | částečně | implementace hotová 2026-10-15 (nálezy A–E opravené, D33); kontroly 1–5 `ok` u plátce a neplátce, snímky schválené s výhradou účetní revize (#123); snímek spolku schválený 2026-10-15 po #122 (kontrola 5 `ok` u všech tří sad); zbývá alfa |
| `vat-reverse-charge-subjects.md` | částečně | kód, korpus, schválené snímky sad a ověření na dev zdroji hotové 2026-11-12 (8 commitů); nezávislé ověření a legislativní ověření číselníku 2026-11-12, výsledek v #89; zbývá kontrola XML s kódem `4a` na portálu, `ai-eval` po změně promptu a kontrola stavu předmětů 11–21 k 1. 1. 2027 (prosinec 2026) |
| `video-publish.md` | zrušeno | galerie přes nginx a `gallery.mjs` odstraněny 2026-10-27 (#103 F7b D122, D129); videa se prohlížejí a stahují v oddílu **Videa** vývojářského dashboardu (`tasks/testing-phase7b.md`). Text níže je historie D15–D17. |

<!-- STAV:END -->

## Server, CLI a provoz

Nasazení, oprávnění, správa datových zdrojů, dev workflow, logování,
šifrování. Centrální CLI reference v [`docs/cli.md`](../docs/cli.md).

| Task | Co řeší |
|------|---------|
| `server-setup-permissions.md` | Server setup, módy (development/production), model oprávnění a uživatelů |
| `server-setup-doctor-improvements.md` | `doctor`: nginx/FPM kontroly + fix install skriptu |
| `install-for-developers.md` | `DEVELOPERS.md` + `scripts/install-packages.sh` |
| `dev-install-fixes.md` | Instalace na čistém Ubuntu 24.04 / 26.04 — opravy `install-packages.sh` a `DEVELOPERS.md` (#96 D5, D9) |
| `upgrade-extra-roots.md` | `shpd-server upgrade` aktualizuje i repozitáře dalších kořenů modulů před `ds-upgrade-all`, deploy klíče privátních repozitářů v `docs/operations/production.md` (#201 D7–D8) |
| `dev-install-home-traverse.md` | Průchod nginx ke checkoutu v domovském adresáři (`HOME_MODE 0750`) — install skript, `doctor`, `fix-permissions` (#96 D11) |
| `dev-small-fixes.md` | Drobnosti z ověření lokální instalace — administrátor z dev dashboardu, adresáře DS s právy podle kontraktu (`PermissionSpec::ensureDsDir`), `composer.lock` (#96 D13, D14) |
| `dev-install-followups.md` | Práva logu podle kontraktu (`ErrorLogger`: adresář `0750`, `shipard.log` `0640`) a Ubuntu 26.04 jako doporučená verze pro nové instalace (#96 D15, D16) |
| `local-dev-bootstrap.md` | Lokální vývoj na macOS a Windows — `scripts/dev-bootstrap.sh`, cloud-init pro Multipass, WSL, `docs/local-dev.md` (#96 D17–D25) |
| `claude-code-settings.md` | Sdílené `.claude/settings.json` — potvrzení odeslání (`git push`, `gh pr create`, `gh pr merge`) a zákaz čtení konfigurace a secrets zdrojů dat v každém režimu Claude Code (#96 D27, D30) |
| `dev-docs-intro.md` | Dokumentace pro vývojáře — `DEVELOPERS.md` jako úvod a rozcestník, návody v `docs/dev/` (ruční instalace na Linuxu, každodenní práce), `docs/README.md` podle čtenáře (#108 D1–D9) |
| `dev-update-script.md` | `scripts/dev-update.sh` + git hooks (post-pull workflow) |
| `ds-upgrade-all.md` | `shpd-server ds-upgrade-all` + kompletní `docs/cli.md` |
| `ds-upgrade-quiet-default.md` | Tichý default `ds-upgrade`, plný výpis jen s `-v` |
| `ds-upgrade-skip-provisioning.md` | Vypnutelný provisioning přes `config/main.json` |
| `ds-create-install-module.md` | `ds-create --module` + UI výběr instalačního modulu |
| `ds-reset.md` | `ds-reset` — čistý stav DS pro opakované testování importů |
| `backup-data-source.md` | Záloha a obnova jednoho zdroje dat: `shpd-server ds-backup` (konzistentní dump a soubory šifrované `age` proudem, přílohy zvlášť), `ds-restore` jako kopie bez přístupů ven, nebo ostrá obnova (#203 D1–D3, D6, D9) |
| `ds-operating-mode.md` | Režim zdroje dat `trial` / `conversion` / `live` v `main.json` (`operatingMode`), `shpd-ds ds-mode`, `ds-create --trial`, nový zdroj dat z hostingu jako zkušební, konec `enableReset`, ověření režimu pod zámkem před resetem (#56 D11, etapa 1a) |
| `ds-go-live.md` | Spustit ostrý provoz: `shpd-ds ds-mode live` ze zkušebního režimu i z převodu, bod rozšíření `goLiveHandlers`, vyřízení front z převodu pod jeho pojistkou, reset včetně nastavení firmy (#56 D13, etapa 1b) |
| `cron-ds-switch.md` | Přepínač periodických úloh per zdroj dat: klíč `cron` v `state.json`, `ds-state cron`, `ds-create --no-cron`, `cron --ds`, `shpd-server ds-cron`, `doctor`, pruh v aplikaci (#115 fáze 1) |
| `ds-state-file-ownership.md` | `state.json` zapsaný pod rootem patří vlastníkovi zdroje dat (`DataSourceState::save`), soubor v kontraktu práv (`PermissionSpec`) — jinak se zdroj dat fail-closed zavře (#56, #115) |
| `cron-module-aware.md` | Dispatcher periodických úloh pouští úlohu jen na zdroji dat s aktivním modulem (mapa úloha → modul v `CronCommand`), výpis vynechaných úloh u `cron --ds` (#115 D15) |
| `hosting-sync-main-json-owner.md` | `main.json` přepsaný agentem `hosting-sync` pod rootem patří vlastníkovi zdroje dat (`HostingSyncRunner::patchAuthProvider`, `FileOwnership`) |
| `cron-dev-install.md` | Cron ve vývojové instalaci: první `cron-install` mimo produkci vypne cron existujícím zdrojům dat, `cron-install --check`, `doctor` mimo produkci, `dev-bootstrap.sh`, `dev-update.sh`, rotace logů, návody (#115 fáze 2) |
| `ds-data-class.md` | Třída dat zdroje dat (`free` / `realCopy`, účel, původ) v `main.json`, `shpd-ds ds-class`, `shpd-server ds-list`, serverové AI podle třídy, třída v dotazu `ds-reset` a pruh „Kopie reálných dat“ (#126 D6–D12) |
| `ds-secrets-split.md` | Tajemství zdroje dat z `main.json` do `secrets/` (heslo k databázi, relay pošty, OIDC `clientSecret`), přechodné čtení, migrace v `ds-upgrade`, `shpd-ds ds-secret`, sekce `doctor` (#126 B1, D1–D4) |
| `ds-secrets-transition-end.md` | Konec přechodného čtení tajemství z `main.json` (hodnota se ignoruje, `doctor` chyba), migrátor podle `id` a hodnoty, fixtury, uvolnění pravidla pro AI — `main.json` číst smí, `secrets/` nikdy (#126 B2, D4–D5) |
| `ds-timezone.md` | Časová zóna zdroje dat: klíč `timeZone` v `main.json` s výchozí zónou země, uplatnění v API a `shpd-ds` (procesy mimo zdroj dat v UTC), `ds-timezone`, SQL bez funkcí času, výměnný formát s posunem, dnešek ve frontendu (#179 D1–D9) |
| `dev-https.md` | HTTPS na vývojovém serveru, fáze 1: adresování cestou podle režimu serveru (i `localhost` a jména), adresa ze schématu požadavku, tři vstupy (`http`/`https` na IP, `https` na jméno), `shpd-server dev-https` s certifikátem pro IP, nginx šablony a TLS bez HSTS, `doctor` hlídá certifikáty, přepínač Adresa v dashboardu (#183 D1–D6, U1) |
| `dev-https-ipv6.md` | HTTPS na vývojovém serveru: IPv6 jen na vyžádání (`devAccess.ipv6`), certifikát pro IP bez IPv6 adres, `doctor` hlásí Shipard na globální IPv6 adrese — dashboard je bez přihlášení (#183 D8) |
| `unified-logging.md` | Produkční `ErrorLogger` (JSON řádky, úrovně, deploy guide, migrace `error_log()`) |
| `ds-encrypted-secrets.md` | Šifrování citlivých sloupců (`encrypted_text`, per-DS klíč, rotace) |
| `secrets-openssl-cipher.md` | AES-256-GCM přes OpenSSL místo libsodium — podpora ARM, formát beze změny (#96 D12) |
| `add-user.md` | CLI `shpd-ds user-create` |
| `api-key-cli.md` | CLI příkazy pro správu API klíčů |
| `auth-fail-closed.md` | Přihlášení v API fail-closed: bez hlavičky jen výjimky z `isExempt()`, `devices.challenge` mezi výjimkami, přílohy ve frontendu přes `fetch` a object URL, testy proti návratu (bezpečnostní oprava, D1–D5) |
| `users-invite-identity.md` | Pozvánka s volbou způsobu přihlášení (heslo nebo účet poskytovatele), připojení identity v OIDC callbacku se spálením tokenu, služba `UserIdentities` a evidence událostí identit, způsoby přihlášení a Odpojit v detailu uživatele, CLI `user-identity-list` / `-unlink` (#44 D8–D11) |
| `hosting-ds-users-mirror.md` | Vazby portálu hostingu podle snímku identit zdrojů dat: `shpd-ds hosting-identities`, `POST /_hosting/server/ds-users` a `DsUserMirror`, agent se značkou změny a `users_wanted`, přepínač `hosting.dsUsers.mirror`, vazby `systemManaged` bez ručního formuláře, odpojení z portálu přes agenta, limit vlastněných zdrojů dat podle vlastníka (#44 D12–D14) |
| `hosting-legacy-data-sources.md` | Doplněk hostingu `hosting.legacy` (staré zdroje dat, import, poštovní klíče, lookup s cílem `legacy`) a registr adresních klíčů `hosting_core_address_keys` se zdroji záznamů lookupu (#191 D22–D31) |
| `conversion-outbound-safety.md` | Pojistka pošty na zdroji dat (`mail.safety` v `main.json` jen zpřísňuje, `ds-mail-safety`), režim převodu = `drop` pošty i evidence tržeb, předpony `new-` / `old-` ve `web_id` jen pro portál (#191 D32–D34) |
| `hosting-conversion-start.md` | Akce Zahájit převod na starém zdroji dat: sekce `conversion` požadavku v jádře hostingu, agent zakládá zdroj dat v režimu převodu bez cronu se zapnutými moduly a spárovaným zdrojem převodu, fronta jen pro agenta s `capabilities=conversion`, vazba starý ↔ nový (#191 D35–D40) |
| `hosting-conversion-connect.md` | Příkazy pro propojení se starým serverem v detailu starého zdroje dat (tři bloky s tlačítkem Kopírovat, příkaz pro jeden server vypíše příkaz pro druhý, údaje brány v číselníku systémů), blok `code` s `copy`, štítek Převod dat v režimu převodu před prvním snímkem (#191 D41, #185 D42) |
| `users-invite-identity-hardening.md` | Připojení účtu pozvánkou vázané na prohlížeč (cookie s otiskem v OIDC transakci, `oidc_link_browser_mismatch`) a odpojení z portálu jen pro účet hostingu (`notHostingAccount`) — nálezy z ověření (#44 D15, D16) |
| `users-invite-confirm.md` | Pozvánka ukáže pozvaného a neplatný odkaz pozná při otevření (`token-info`), připojení účtu pozvánkou potvrzuje uživatel s varováním o jiném e-mailu, obrazovky pozvánky mají přednost před relací v prohlížeči (#44 D17–D19) |
| `users-invite-link.md` | Pozvánka odkazem a pod pojistkou pošty: akce Poslat pozvánku / Vytvořit odkaz pozvánky / Zrušit pozvánku jako akce záznamu, služba `Invitations`, tab Pozvánky s historií, tokeny se ruší místo mazání (`used_via`, doručení přes posluchač fronty), jednorázový obsah zprávy ve frontě, výsledek akce záznamu s obsahem a `baseUrl` v kontextu (#220 D1–D10) |

## Doplňky a moduly třetích stran

Druhy modulů a moduly mimo `install.base`: doplňky v hlavním stromu
(`kind: addon`, zapínání `shpd-ds ds-module`) a podpora modulů mimo hlavní
strom — `ModulePathResolver`, `extraModulesPath` v `server.json`, autoloader,
alokace `tableId` napříč rooty.

| Task | Fáze | Co řeší |
|------|------|---------|
| `third-party-modules-phase1.md` | 1 | `ModulePathResolver` |
| `third-party-modules-phase2.md` | 2 | Refactor callsites na `ModulePathResolver` |
| `third-party-modules-phase3a.md` | 3a | Čtení `extraModulesPath` ze `server.json` |
| `third-party-modules-phase3b.md` | 3b | Autoloader custom module tříd |
| `third-party-modules-phase4.md` | 4 | `next-table-id` napříč rooty + `--range` |
| `third-party-modules-phase5.md` | 5 | Dokumentace (finální) |
| `addon-modules.md` | — | Doplňkové moduly (#170): druh modulu `kind: addon` a pravidla druhů, neplatné jméno v kořeni modulů je chyba, `shpd-ds ds-module`, generovaný rozcestník `modules/README.md`, vlastní sekce sidebaru a Nastavení z `module.jsonc` |
| `buildings-phase1.md` | 1 | Doplněk Budovy (`facility.buildings`, #174): typy a druhy smluv, smlouva s místy (`multilookup`), číslování, stavy, varování překryvu míst, filtr `types` v `PlacesLookup`, ověření `ds-module` naostro (#174 D1–D27) |
| `buildings-phase2.md` | 2 | Doplněk Budovy — fakturace smluv: nastavení fakturace na druhu a smlouvě, řádky předpisu a šablona řádků na druhu, zdroj `buildingContracts`, záložka Fakturace; společný základ řádku předpisu v enginu (#174 D29–D38) |
| `buildings-contracts-import.md` | — | Doplněk Budovy — výchozí místo druhu smlouvy (nová smlouva bez míst ho dostane), původ záznamu a přirozený klíč druhu, výměnný formát `shpd.buildings.contract.v1` s aplikátorem (Koncept → místa a řádky → cílový stav, bez šablony řádků, přepisy jen odlišné od druhu), formát záznamů a krok Smlouvy v plánu převodu z `importPlanSteps` (#185 D128–D130) |
| `help-inactive-modules.md` | — | Nápověda a moduly zdroje dat: hlavička `modules:` na stránkách nápovědy s kontrolou, lokalizované názvy modulů v `ModuleDefinition`, asistent označí stránky nezapnutých doplňků poznámkou místo skrytí (#178 D13, nahrazuje #170 D7 v části o asistentovi) |
| `addons-settings-page.md` | — | Stránka Doplňky v Nastavení: zapnutí a vypnutí doplňku administrátorem na pozadí přes `ds-module`, pravidla ve službě, zámek upgradu zdroje dat, evidence změn, kontroly před vypnutím `disableChecks`, `ds-module finish` (#178 D1–D12) |
| `module-policy.md` | — | Politika modulů serveru: allowlist `modulePolicy` v `server.json` pro moduly z dalších kořenů a doplňky s `restricted`, `shpd-server module-policy`, pravidlo `notAllowed` v `DataSourceAddons`, nálezy v `doctor` (#201 D1–D6) |
| `addons-offer.md` | — | Doplňky — předpoklad zapnutí odvozený ze závislostí (doplněk nepřitáhne modul jádra, `missingPrerequisite`) a pole `offer` (`none` = jen konzole, v aplikaci spravovaný správcem serveru, `notOffered`; `request` rezervované) (#216 D1–D7) |

## Frontend — shell, navigace, viewery

| Task | Co řeší |
|------|---------|
| `frontend-phase1-tasks.md` | Skeleton SPA, routing, layout, login |
| `frontend-phase1-viewer.md` | `TableViewer` komponenta |
| `frontend-phase3-app-sidebar.md` | Dynamická navigace generovaná ze serveru |
| `frontend-phase5-viewers.md` | Viewer systém (formátované řádky, fulltext, infinite scroll) |
| `viewer-row-icons-and-numbers.md` | Ikony a pořadová čísla v řádcích vieweru |
| `viewer-number-series-tabs.md` | Spodní taby číselných řad v per-type doc viewerech |
| `viewer-bottom-tabs.md` | Obecné spodní taby vieweru (`getBottomTabs`, `filter[bottomTab]`, výchozí hodnoty nového záznamu per tab) — nahrazuje vazbu na číselné řady |
| `sidebar-sections.md` | Sémantické sekce sidebaru (Nákup/Prodej/Účtárna) přes `navSection` |
| `sidebar-collapsed-icons.md` | Ikony položek ve sbaleném sidebaru (48 px) |
| `status-bar.md` | Stavový řádek dole přes celou šířku okna místo pruhů nad obsahem: položky z modulů (`statusItems` v `module.jsonc`, `GET /_ui/status-items`), čtyři stavy jádra, položky z klienta, indikátor na telefonu, konec `PageBanner` (#128 D1–D9) |
| `content-pages.md` | Stránky modulů skládané serverem (#194): bod rozšíření `pages` (třída skládá stránku, položka navigace `contentPage`), kontrakt s hlavičkou, hláškami, akcemi a kartami s položkami, líná těla karet, sdílený spouštěč akcí s Viewerem a akce `open_page`, sdílený typ obsahu `tree` (strom jen pro čtení nad `ViewerTree`) |

## Frontend — i18n

| Task | Fáze | Co řeší |
|------|------|---------|
| `frontend-i18n-phase1a.md` | 1A | Kostra vícejazyčnosti |
| `frontend-i18n-phase1b.md` | 1B | Překlad UI chrome + LoginScreen |
| `frontend-i18n-phase1c.md` | 1C | Backend i18n — lokalizace server-driven labelů |

## Editační formuláře

Server-driven formuláře, generický klient. Reference
[`docs/edit-forms.md`](../docs/edit-forms.md) + [`edit-forms-cookbook.md`](../docs/edit-forms-cookbook.md).

| Task | Co řeší |
|------|---------|
| `edit-forms-phase1.md` | Backend jádro (`FormController`, `FormDefinition`, `AutoFormBuilder`) |
| `edit-forms-phase2.md` | JSONC loader, PersonsForm, sub-formy, recalculate hook |
| `edit-forms-phase3.md` | Frontend (`FormRenderer`, `FormDialog`) |
| `frontend-phase4-forms.md` | Frontend formuláře generované z metadat |
| `new-forms-01.md` | Nový layout system (sekce, sloupce, label-left, auto-šířka labelů) |
| `form-builder-hardening.md` | Whitelist `inputType`, dedikované buildery (`addTextArea`, `addDate`, …) |
| `form-header-info.md` | Strukturované info v hlavičce formuláře (`HeaderInfo`) |
| `form-lookup-fields.md` | Typeahead lookup pro FK na velké tabulky |
| `form-multilookup.md` | Prvek `multilookup` — výběr více záznamů z tabulky do child tabulky rodiče (`childTables`), převod seznam id ↔ řádky ve `FormController`, štítky s hledáním (#176 D1–D10) |
| `form-modal-unified-size.md` | Sjednocení velikosti editačních modalů |
| `form-validation-errors.md` | Zobrazení a kontrakt validačních hlášek |
| `persons-form-restructure.md` | Restrukturalizace formuláře osob |
| `items-form-restructure.md` | Restrukturalizace formuláře položek |
| `subtable-phase1.md` | Sub-tabulky: sloupce ze serveru, read-only prohlížení, `ConfirmDialog`, filtr (issue #53) |
| `subtable-phase2.md` | Dialog sub-záznamu: Přidat / Přidat a pokračovat, šipky Předchozí/Další |
| `subtable-phase3.md` | Přesun řádků sub-tabulky (`/move`) a automatické `order_pos` |
| `subtable-delete-gateway.md` | Mazání řádku sub-tabulky přes endpoint formuláře `…/delete` a `TableGateway` — přepočet hlavičky dokladu, zámky, guard rodiče (#113 bod 2) |
| `markdown-editor-phase1.md` | Vizuální editor textu, fáze 1: pole v Markdownu (`format` sloupce, `input_type: markdown`, typ obsahu `markdown`), editor ProseMirror se zkratkami a tabulkami GFM, renderer jádra s profily Tisk a E-mail, texty tisků a tělo e-mailu k dokladu v Markdownu (#192 D1b–D16) |

## Nastavení aplikace a vlastní vzhledy

Režim Nastavení (`docs/app-settings.md`) + custom vzhled sidebaru.

| Task | Co řeší |
|------|---------|
| `frontend-settings-app.md` | Režim Nastavení — číselníky jako settings |
| `app-settings-pages.md` | Settings pages + branding (název, ikona, logo) |
| `settings-subsections.md` | Dvouúrovňové sekce v Nastavení + přesun položek |
| `custom-theme-phase1.md` | Custom téma sidebaru (presety, color picker, OKLCH, per-DS) |
| `custom-theme-phase2.md` | Gradienty, opacity slider, stránkování presetů |
| `custom-theme-phase3.md` | Per-user persistence + režim Nastavení účtu |
| `custom-theme-phase4.md` | DS-wide default vzhledu + `follow` flag |

## Design system (vzhled)

Pravidla vzhledu a úklid CSS — zastřešující issue #133, pravidla
v [`docs/design-system.md`](../docs/design-system.md).

| Task | Co řeší |
|------|---------|
| `design-system-foundations.md` | Mezery, odsazení, zaoblení a písmo v rem, `--shpd-radius-full`, kontrola px v pre-commitu (`check-css-units.py`) — vizuálně neutrální převod (#134) |
| `design-system-detail-pilot.md` | Typografické role v tokenech, detail dokladu podle návrhu, hlavička s partnerem bez štítku typu, sdílená hlavička a obecný obsah detailu, kapitoly Typografie a Detail záznamu (#135, D13–D16) |
| `design-system-detail-contract.md` | Kontrakt detailu, task A: builder detailu v `TableViewer` (hlavička z deklarace / `displayPattern`, štítek stavu bez „V pořádku“, přílohy obecně), sdílená sekce příloh, Odeslaná pošta jen v Přehledu, kontraktní test, převod dokladů, Majetku a Zakázek (#136, D18–D24) |
| `design-system-detail-contract-rollout.md` | Kontrakt detailu, task B: převod zbývajících 49 viewerů na builder (deklarace hlavičky, štítky navíc v háčcích, obecné přílohy), `renderDetail()` jako `final`, kontraktní test bez výjimek, úklid z tasku A (#136, D18–D24) |
| `design-system-overview-no-repeat.md` | Přehled detailu neopakuje hlavičku — odstranění opakovaných údajů ve všech detailech, kontrola v integračním kontraktu, přílohy Spisovny v tabu Obsah (#140, D26, D27) |
| `design-system-shared-sections.md` | Sdílený nadpis sekce (bez linky) a seznam vlastností — skupiny ve dvou sloupcích, `wide` přes celou šířku; obecný detail i detail dokladu na stejných komponentách (#137 task 1, D28, D29) |
| `design-system-cards.md` | Sdílená karta a mřížka karet (`Card`, `CardGrid`) — stejná výška karet v řádku, karty v Nastavení se zaoblením md, Přehled firmy na typografických rolích, dashboard, detail, náhled importu (#137 task 2, D33–D35) |
| `design-system-card-titles.md` | Nadpisy karet podle místa (title / heading) s ikonou tématu — Přehled firmy s ikonami sekcí z konfigurace, karty Nastavení na nadpisu `Card`, karta feedu na typografických rolích (#137 task 2b, D36–D38) |
| `design-system-content-types.md` | Typy obsahu detailu místo HTML z backendu (`notice`, `badges`, `empty`, `text`, `code`; `html` pryč, hlídá kontrakt), sdílená hláška `Notice`, štítek `Badge`, pruh nad obsahem `PageBanner` (#137 task 3, D30, D40, D41) |
| `design-system-breakpoints.md` | Breakpoint shellu `48rem` v CSS i JS, obsahové media queries jako container queries `30rem`, kontrola breakpointů v pre-commitu (#138 task 1, D42, D43, D47) |
| `design-system-document-parts.md` | Sdílené části dokladu (`DetailHeader`, `PartyCard`, `DocRows`, `DocTotals`) a obal tabulky `TableScroll`, adaptér detailu, detail dokladu na nich, složený řádek pod `36rem` (#139 task 1, D44, D45, D48, D50, D52, D55) |
| `design-system-review-modal.md` | Review modal a náhled Spisovny na sdílených částech dokladu — adaptér z canonical, hlavička s typem a souhrnným stavem, hlášky jako `Notice` nahoře, `PropertyList` se snippetem a „—“, hromadné akce v řádku nadpisu, typografie review jen v rolích, proklikání sady jen nad viditelnými odznaky (#139 task 2, D49–D55) |
| `design-system-header-subtitle.md` | Podtitul hlavičky detailu (`DetailHeader`) v roli body místo meta — detail záznamu i review, drobnost z ověření #139 (#139 task 3, D56) |
| `design-system-tables.md` | Tabulky v obalu: `TableScroll` s režimem `fill`, tabulky v toku obsahu (aplikace i vývojářský dashboard) v obalu, report a sub-tabulka formuláře jako datová mřížka s držící hlavičkou (#138 task 3, D44, D57) |
| `design-system-dimensions.md` | Pevné rozměry, šířky modalů a popoverů (i propy) a layout tokeny v rem 1 : 1, kontrola rozměrů v pre-commitu, drobnosti z ověření tabulek (#138 task 4, D46, D47) |
| `design-system-narrow-detail.md` | Úzký detail vedle seznamu: viewer se seznamem měří svou šířku a pod `55rem` otevírá detail v draweru jako tabulkové seznamy, seznam přes celou šířku (#138 task 5, D58) |
| `design-system-small-fixes.md` | Drobnosti z checklistu #133: nedefinované CSS tokeny i s fallbackem v pre-commitu, token textu na plné barvě, text z katalogu popisků na jednom místě v `TableViewer`, popisky a data metadat v detailu Spisovny, sdílená obrazovka s kartou uprostřed (#133, D59) |
| `design-system-chat-page-height.md` | Stránka chatu: seznam konverzací a vlákno rolují každé zvlášť, pole zprávy vždy vidět — nejdřív měření řetězu výšky v Chromiu, pak oprava; `ChatThread` jako flex item bez přebití v `ChatPanel` (#133) |
| `design-system-notices.md` | Hlášky formulářů, dialogů a panelů na `Notice`, chyba načtení místo obsahu jako `Notice` s „Zkusit znovu“ (D60), zprávy Přehledu firmy jako `Notice`, tokeny `--shpd-color-alert-*` jen v `Notice` / `PageBanner` s kontrolou (D61) (#133) |
| `design-system-report-table.md` | Tabulka reportu: číslo účtu ve vlastním sloupci jako v exportu, bez odsazení názvu v účtových reportech (D63); stav reportu jako `Notice`, řádek se zprávou barvou textu a ikonou, zprávy pod čarou bez `alert-*`, konec výjimky v kontrole tokenů (D64) (#133) |
| `design-system-viewer-texts.md` | Texty viewerů (detail i seznam) z katalogů místo literálů v PHP: popisek sloupce z definice tabulky (`columnLabel()`), ostatní `*.viewerDetailLabels` / `*.viewerLabels`, sdílené stavy v `core.system`; test proti literálům (D65–D67, F1, #133) |
| `design-system-viewer-texts-bilingual.md` | Dvojjazyčný zápis ve viewerech (`$cs ? … : …`, `['cs' => …, 'en' => …]`, `sprintf` podle jazyka) na katalogy a existující zdroje; výjimka v `ViewerSourceTextsTest` zmizí a dvojjazyčný zápis s textem je porušení (D65–D67, F2, #133; až po D73) |
| `design-system-report-account-label.md` | Report: popisek sloupce s číslem podle definice reportu (`accountColumn`), výchozí „Účet“; Přiznání k DPH „Řádek“, Kontrolní hlášení „Oddíl“ — obrazovka i export (D68, #133) |
| `design-system-tone-colors.md` | Tónové barvy jako plocha a `-text` token s kontrastem 4,5 : 1 v obou vzhledech, hex jen v definicích tokenů s kontrolou v pre-commitu, varování v reportu i textem (D69–D72, #133) |
| `design-system-mark-colors.md` | Značky bez textu (tečky, donut jistoty, proužek karty) vlastním tokenem `-mark` s prahem 3 : 1 — ve světlém vzhledu světlejší než `-text`, tmavý beze změny (D74, #133) |
| `design-system-date-format.md` | Jeden formát data na obrazovce podle jazyka — cs `01.01.2026`, en ISO `2026-01-01`; sdílený `DisplayDate` v backendu a `utils/formatDate.js` ve frontendu místo ~30 + 7 kopií, kontrola testy (D73, #133) |
| `navigation-reports-group-id.md` | Navigace: skupina Reporty s id podle sekce (`reports:<sekce>`) — v sidebaru se podskupiny pod Majetkem a Účtárnou rozbalovaly spolu; test jedinečnosti id skupin (#133) |
| `design-system-shared-controls.md` | Sdílený panel, volitelný řádek, segmentový přepínač a nadpis stránky (`Panel`, `OptionRow`, `SegmentedControl`, `PageHeader`) — převod všech výskytů, barva výběru `primary`, typografická role `page` (#149, D75–D78) |
| `design-system-shared-controls-fixes.md` | Opravy z ověření: segmentový přepínač vybírá až potvrzením (šipky jen přesouvají fokus), popis volitelného řádku body barvou textu, tlačítko „Vytvořit z registru“ se zalomí (`Button` `wrap`) (#149, D79, D80) |
| `design-system-option-row-narrow.md` | Volitelný řádek na úzké šířce — obsah vpravo (štítky) pod popis, text přes celou šířku řádku; pojmenovaný kontejner `option-row` (#149, D81) |
| `design-system-form-content.md` | Prvek `content` s bloky detailu místo `html` ve formulářích, blok `hint`, katalog textů formulářů `formTexts`; rekapitulace DPH ve formuláři jako rozšířená sdílená tabulka, fakturační údaje na `PartyCard` (#150, D82–D87) |
| `design-system-contrast.md` | Kontrast tónů mimo pozadí stránky: token `primary-text` a `info-mark` v tmavém vzhledu, značky s obrysem na sidebaru a chipu, ikona chyby v barvě sidebaru, text na tónovaném podkladu jen přes `Badge`, vybraný řádek bez tónových textů, obrys fokusu v tmavém vzhledu, skript `check-contrast.py` v pre-commitu (#153, D88–D95) |
| `design-system-contrast-fixes.md` | Opravy z ověření kontrastu: tenčí obrys teček odznaků, mezera odznaku v horním menu, klidná lhůta na kartě feedu bez pilulky (#153, D96, D97) |
| `design-system-row-states.md` | Stavy a štítky v řádcích seznamů: stav jednou sdílenou metodou bez Konceptu a V pořádku, klidný tón tečkou, tlumený text bez průhlednosti, Koš a Archiv bez přeškrtnutí šedým textem, bez štítku `accent`, rámeček výběru `primary-text` (#153, D98–D103) |
| `design-system-trash-role.md` | Koš výraznější než Archiv v obou vzhledech (proužek, plný štítek Smazáno), role v mřížce Salda pohybů prostým textem (#153, D104, D105) |
| `design-system-controls.md` | Jednotná výška, písmo a rámeček ovládacích prvků: tokeny výšky (běžná, kompaktní, telefon), písmo `body` (pole na telefonu 16 px), rámeček `border-control` nad 3 : 1, velikosti `Button`, spouštěče, segmenty, filtr feedu (#156, D106–D109) |
| `design-system-controls-fixes.md` | Ovládací prvky 36 px s písmem 16 px (kompaktní 14 px), rámeček ve světlém vzhledu zpět jemný, výjimky rámečku a plných `primary` prvků v kontrole kontrastu (#156, D110–D112) |
| `design-system-review-footer-mobile.md` | Patička náhledu dokladu na telefonu s kebabem, sdílený kebab `ui/`, zavírací tlačítko patičky modalu na telefonu skryté (výjimka potvrzovací dialogy), popisek tlačítek panelu rozhodnutí uprostřed (#155, D113–D116) |
| `design-system-form-labels.md` | Popisky nad pole pod 30rem šířky sekce, sloupec popisků nejvýš 40 % se zalomením a zarovnáním nahoru, skupina `inline` podle šířky sekce; Nastavení, změna hesla a dialogy (#157, D117–D119) |
| `design-system-escape-layers.md` | Jeden zásobník vrstev pro Esc (modal, bubliny, nabídky polí, drawer, panely, menu, paleta, boční chat), klik mimo jen u dočasných vrstev, boční chat se zavírá Esc (#160, D121–D123) |
| `design-system-iframe-layers.md` | Klepnutí do vloženého dokumentu (PDF, text e-mailu, náhled tisku) zavře otevřenou dočasnou vrstvu; dočasnost vrstvy výslovně v zásobníku (#160, D124) |
| `design-system-detail-preview.md` | Široký detail s náhledem přílohy vedle údajů: rozdělení od šířky detailu `70rem` (měření v JS, `DETAIL_SPLIT_MIN`), náhled na všech tabech, pořadí příloh z pošty první, Skrýt / Zobrazit náhled, sdílený `AttachmentPreview` s review, nadpis v bloku `attachment-grid` (Došlá a Odeslaná pošta) (#202, D162–D164, D167, D168, D170) |
| `design-system-form-preview.md` | Editační formulář s náhledem přílohy vedle polí: bod rozšíření `attachmentGroups` a služba `RecordAttachmentSection` pro detail i formulář (přílohy došlé pošty u dokladu), endpoint `attachment-preview`, panel nad všemi taby 60 : 40, Spisovna a pošta místo prvku `attachmentsView` (#202, D165, D166) |
| `design-system-form-preview-layout.md` | Formulář s přílohou přes celou výšku: velký modal skoro přes celé okno, sloupec náhledu přes celou výšku s křížkem v liště (`Modal` `side`), sloupce 1 : 1, rozdělení podle šířky karty, náhled dokladu v dialogu řádku, řádky dokladu s popisem nad čísly pod `64rem` (`title_column`) (#209, D171–D175, D177) |
| `viewer-filter-bar.md` | Lišta vieweru přes seznam i detail: stav v rozbalovacím tlačítku, akce seznamu nezávislé na výběru řádku, filtry jako tlačítka s umístěním (`placement`) a „+ Filtr“, období z reportů (typ `period`), úzká lišta a panel filtrů na telefonu, nové filtry doklady a Osoby (#213, D187–D201) |
| `viewer-search-keywords.md` | Klíčová slova v hledání vieweru: klíče v definicích filtrů s překladem a anglickým aliasem (`keyword`, katalog `filterKeywords`), `je:` pro zaškrtávací filtry a stavy, slovo nastaví filtr a z pole zmizí, nabídka klíčů a hodnot, nápovědný řádek (#214, D202–D209) |
| `viewer-search-focus.md` | Focus v hledání vieweru po otevření z navigace (ne po prokliku a návratu, ne na dotykovém zařízení, ne při vrstvě), jednorázový hint `pendingSearchFocus`, zkratka `/` (#215, D210–D215) |
| `design-system-dark-sidebar.md` | Tmavý vzhled: světlejší sidebar, světlá hrana mezi sidebarem a obsahem (vlastní vzhled bez ní), výraznější stín jen u vysunutého sidebaru, tlumený text sidebaru v kontrole kontrastu (#221, D224–D227) |

## Mobilní (responzivní) UI

Responzivní design pro telefon (~380px).

| Task | Fáze | Co řeší |
|------|------|---------|
| `mobile-app-chrome-phase1.md` | 1 | Drawer sidebar + top bar |
| `mobile-viewer-phase2.md` | 2 | List/detail přepínání + akce v top baru |
| `mobile-forms-phase3a.md` | 3a | Editační modál fullscreen |
| `mobile-forms-phase3b.md` | 3b | Inline skupiny pod sebe |
| `mobile-forms-phase3c.md` | 3c | Footer kebab pro vedlejší akce |

## Osoby a číselníky

Základ pro dokladový systém — osoby, měna/země, položky, období.

| Task | Co řeší |
|------|---------|
| `persons-is-own-extension.md` | `base.persons`: `is_own` (vlastní firma) + obchodní rejstřík |
| `world-vat-cz.md` | Modul `world.vat` — CZ DPH kódy a procenta |
| `vat-reverse-charge-subjects.md` | Předmět plnění tuzemského přenesení daňové povinnosti jako samostatný údaj řádku a rekapitulace — číselník předmětů s platností, obecné kódy přenesení (zrušení `cz-117` / `cz-152`), kontrolní hlášení A.1 / B.1 z rekapitulace, volba v náhledu návrhu; prompt v4.12.0 (#89 D6–D16) |
| `economy-items-phase1.md` | Položky + měrné jednotky |
| `items-vat-groups.md` | Daňová skupina a cena s DPH na položce — základní skupiny v `world.vat`, číselník s platností kódů, `VatGroupResolver`, formulář položky (#223 D1–D6, D10–D12) |
| `items-vat-groups-docs.md` | Daňová skupina a cena s DPH na dokladech (`DocRowDefaults`, formulář řádku, pokyn) a v periodické fakturaci, jazyk výchozích dat modulů (#223 D7, D8, D10, D12) |
| `items-vat-groups-exchange.md` | Daňová skupina a cena s DPH ve výměnném formátu položek, datových sadách a oblasti převodu, základní skupina Mimo DPH (#223 D9, D13) |
| `items-vat-groups-date-change.md` | Varování, když kód DPH řádku po změně data neodpovídá daňové skupině položky (#223 U37–U42) |
| `economy-cash-and-bank.md` | Pokladny + vlastní bankovní spojení |
| `economy-fiscal-periods.md` | Fiskální období (roky/měsíce) |
| `fiscal-years-ensure.md` | Účetní roky zakládá i denní úloha `fiscal-years-ensure`, ne jen `ds-upgrade` |
| `economy-vat-periods.md` | Období DPH (registrace + období) |
| `codebooks-currency-select.md` | Roletky měny/země + sdílený `EnumOptionsHelper` |
| `places-model.md` | Místa, task A: modul `base.places` — typy (cfgItem) × druhy, místa s hierarchií, pořadím a adresou, validace úrovní, cyklu, kódu mezi sourozenci a koše s podřízenými, formuláře, lookup s cestou, sekce Místa v Nastavení (#169 D1–D18) |
| `viewer-tree-layout.md` | Místa, task B: generický layout `tree` vieweru — kontrakt v `TableViewer`, `TreeRowsBuilder` s předky jako kontextem, `ViewerTree.svelte` s pamětí rozbalení a drawerem, pilot Místa s akcí Přidat podřízené (#169 D8–D12, D20–D25) |

## Dokladový systém (doklady, faktury)

Polymorfní jádro `docs.core` + per-typ faktury. Řídící dokument
[`docs/docs-mvp.md`](../docs/docs-mvp.md).

| Task | Co řeší |
|------|---------|
| `docs-core-phase1.md` | Skeleton `docs.core` (tabulky, cfgItem, číselné řady) |
| `docs-core-phase2.md` | Výpočty cen/DPH, rekapitulace, snapshoty, atomické číslo |
| `docs-core-phase3.md` | Formulář a viewer dokladu |
| `docs-invoices.md` | Per-typ moduly `docs.invoicesOut` / `docs.invoicesIn` |
| `docs-invoices-split-forms.md` | Rozdělení editačního formuláře na per-typ varianty |
| `docs-detail-document.md` | Detail jako „textová faktura" (content type `document`) |
| `docs-source-mail-attachments.md` | Přílohy navázaných došlých zpráv v detailu dokladu |
| `docs-payment-reference-rename.md` | `variable_symbol` → `payment_reference` |
| `doc-states-main-persistence.md` | Centralizace dopočtu `docStateMain` do persistenční vrstvy |
| `document-class-by-stored-type.md` | Třída dokumentu při uložení: update podle uloženého `typeColumn`, nový záznam z formuláře s typem z těla požadavku, nesoulad typu po validaci = `document_type_mismatch` — falešné „Partner je povinný“ ve stavu V opravě (#200 D1–D3) |
| `doc-author-users.md` | Autor dokladu („Vystavil“), `created_by` v gateway, uživatel ↔ Osoba, import uživatelů (#93 D1–D13) |
| `number-series-engine.md` | Společný engine čísel (`src/Core/Numbering/`) vytažený z číselných řad dokladů — vzorec, čítač, import, uvolnění; předpoklad číselných řad zakázek (#110 D17, N1–N3) |
| `exchange-rates-core.md` | Kurzy cizích měn, task A: typy lístků `world.cz`, formát `shpd.exchangeRates.list.v1`, modul `economy.exchangeRates` (lístky, importer, resolver), CLI, kurz v dokladech, applieru a bance, datové sady (#121 D1, D4–D7, D10) |
| `exchange-rates-download.md` | Kurzy cizích měn, task B: stahování lístků ze služby (`server.json`, okno od předchozího fiskálního roku, `five-minutes`, limit a pauza), CLI `exchange-rates-download`, upozornění na chybějící lístek, neznámá měna při importu přeskočena (#121 D2, D3, D9, U1–U7) |
| `doc-row-unit-price-negative-qty.md` | Jednotková cena řádku z celkové ceny při záporném množství — `DocRowCalculator::computePrice()` (#98) |
| `doc-total-rounding-auto.md` | Automatické zaokrouhlení částky podle způsobu úhrady, měny a země — sloupec `total_rounding_auto`, konfigurace hotovosti `world.base.cashRounding`, formuláře prodejních dokladů, varování, výměnný formát (#73 D1–D8) |
| `vat-rate-date-core.md` | Datum sazby DPH, task A: procento DPH odvozené z kódu a data sazby (needituje se), přepínač „Sazby DPH podle“ (automaticky DPPD / vlastní datum dokladu / vlastní datum na řádcích), nabídka kódů podle data s procentem, kontroly, stopa v sub-tabulce a detailu (#159 D1–D10, D13–D15) |
| `vat-rate-date-exchange.md` | Datum sazby DPH, task B: přepínač a data sazby ve výměnném formátu (`vat.rateSource`, `dates.vatRateDate`, `rows[].vat.rateDate`, `vatRecap[].rateDate`), applier určuje kód, sazbu a předmět k datu sazby řádku, export a datové sady (#159 D11) |
| `vat-codebook-revision.md` | Revize číselníku DPH: kód `cz-000` „Mimo DPH“ (mimo rekapitulaci, v částce dokladu), řádek bez kódu = nevyplněno (chyba při potvrzení), vstupní „Osvobozeno“ `cz-114` / `cz-214` / `cz-414`, zrušení `cz-112` / `cz-122` a kategorie `zero`, doklad od neplátce celý Bez DPH, nové kódy pro ř. 26, 30 a 31 přiznání (#164 D1–D10) |

## Tisky (doména print)

PDF nad jedním záznamem — doklady, karta majetku, … Design issue #90,
referenční dokument `docs/prints.md` (od Fáze 1).

| Task | Fáze | Co řeší |
|------|------|---------|
| `prints-phase1.md` | 0 + 1 | Kontrakt `PrintData`, deklarace `prints`, registr a runner, Twig v sandboxu, SPAYD, faktura vydaná a zálohová, REST `/_prints`, akce Tisk v detailu, CLI `print-run` (#90 D1–D21) |
| `prints-phase2.md` | 2 | Nástroje pro šablony (`print-run --format=html`, `--data`), vodoznak storna, strany bez partnera, pokladní doklad, prodejka, Kontace (#90 D22–D28) |
| `prints-languages.md` | 2b | Jazyky tisku `sk` a `de`, formátování přes intl, tiskové zkratky jednotek, přepínač jazyka v náhledu (#90 D29–D33, navazuje na #94) |
| `prints-phase4.md` | 4 | Odesílání e-mailem: účely na kontaktech, resolver příjemců a odesílatele, Odeslaná pošta nad libovolnou tabulkou (pevný obsah, Odeslat znovu), dialog Odeslat (#90 D34–D45) |
| `prints-look.md` | — | Vzhled tisku dokladů podle typografických rolí designového systému, bez rámečku Odběratele, kontakty vlastní firmy v zápatí s přepínači na stránce Tisky, typ pole `checkbox` v nastavení, web a datová schránka ve snapshotu strany (#162 D125–D134, přebírá #100) |
| `prints-look-fixes.md` | — | Úpravy vzhledu tisku po prokliku: světlejší čáry, tučná hodnota splatnosti a VS, větší nadpisy stran, mezinadpis `section` na stránkách nastavení, web a datová schránka vedle sebe ve formuláři Osoby (#162 D135–D140) |
| `persons-document-options.md` | — | Jazyk dokumentů na osobě (odvození podle země, živě), spojování příloh, příznak přílohy „odeslat s dokladem“ (#94 D1–D11) |

## Nativní aplikace (#177)

Nativní aplikace Shipardu pro macOS, iPadOS a iOS: okno s WebView, ve
kterém běží běžný Shipard, a device hub pro periferie (POS tiskárny,
čtečky, sdílená pracoviště s PINem). Aplikace žije v repu `shipard-app`,
webová strana a server tady. Design issue #177, kontrakt mezi oběma
stranami `docs/native-bridge.md`.

Tasky aplikace žijí v `shipard_app:tasks/` (řada `apple-phase<N>`: 5a
kostra, most a identita; 5b síťové tiskárny; 5c Bluetooth a čtečky).
Tady zůstávají tasky kontraktu a serverové strany.

| Task | Č. | Co řeší |
|------|----|---------|
| `native-bridge-contract.md` | 1 | Kontrakt mostu a zařízení verze 1, kategorie Klientská aplikace ve standardu komponent, roadmapa a přehled funkcí (#177 D21–D32, U1–U10, U16) |
| `native-frontend-bridge.md` | 2 | Most ve frontendu: obálka `window.shipardNative`, odběr čteček, validátory kontraktu, náhled ESC/POS a zkušební účtenka, simulace mostu pro vývoj, stránka Most ve vývojářském dashboardu, jednořádková pole bez automatických oprav (#177 D6, D10, D21, D29, D33, U11–U15) |
| `native-devices-registration.md` | 3 | Modul `core.devices`: zařízení, periferie a výzvy, registrace a podepsaná volání bez session (`/_devices/challenge`, `register`, `self`, `self/peripherals`), politika PINu `auth.pin`, Nastavení → Zařízení s panelem Toto zařízení, pokladna zařízení z `economy.codebooks`, CLI `device-list` / `device-revoke`, úklid výzev (#177 D5, D13, D24, D27, D32, U16–U26) |
| `native-escpos-render.md` | 4a | Skládání ESC/POS na serveru: ovladač a kódová stránka CP852, šablonový jazyk a sazba účtenky, katalog profilů tiskáren a `GET /_devices/printer-profiles`, výstup `escpos` v `PrintRunner` a CLI, účtenka prodejky `docs.cashRegister.receiptPos`, zkušební účtenka, náhled s `FS .` a malým písmem, společné vzory (#177 D26, U5, U13, U27–U35) |
| `native-print-jobs.md` | 4b | Tiskové úlohy: tabulka `core_prints_jobs` s binárními daty (nový typ sloupce `mediumblob`), směrování podle role (`PrintJobRouter`), REST `/_print-jobs` s výsledkem a Zkusit znovu, úklid `print-jobs-prune`, akce Tisk na účtenkovou tiskárnu v detailu, Zkušební tisk a Otevřít šuplík v panelu Toto zařízení, dialog chyby tisku, přehled Tiskové úlohy, simulace s druhou tiskárnou, chybou tiskárny a katalogem profilů ze serveru (#177 D4, D11, D25, D33, U8, U19, U36–U43) |
| `native-app-prep.md` | — | Příprava na aplikaci: platforma `ios` (iPhone) v kontraktu, na serveru a ve webu, minimum systémů macOS 26, iPadOS 26 a iOS 26, repo `shipard-app` v mapě projektů, standardu komponent a `docs/ai-workflow.md` (#177 D34, D36, D41) |
| `native-app-fixture.md` | — | Fixture podpisu z CryptoKitu na serveru: kopie `cryptokit-es256.json` z repa aplikace, `DeviceKeyTest` ověřuje fixtures obou klientů, pravidla kopií v `tests/Fixtures/Devices/README.md`; stav tasku 5a v kontraktu mostu (#177 D34, U48) |
| `native-data-sources-list.md` | 9a | Seznam zdrojů dat z hostingu pro nativní aplikaci: metoda `hosting.dataSources`, originy jen `https`, vyhrazené klávesové zkratky (#177 D50–D58, U59–U65) |
| `native-auth-external.md` | 7a | Přihlášení přes externího poskytovatele v aplikaci, server a web: start s výzvou `native`, návrat na `shipard://auth`, exchange s `verifier` (#177 U79–U83) |

## Výměnný formát a import ze starého Shipardu

Kanonický `shpd.docs.document.v1` + resolvery + apply pipeline; import
historických dat. Reference [`docs/exchange-format.md`](../docs/exchange-format.md).

| Task | Co řeší |
|------|---------|
| `exchange-format-phase1.md` | Core modul + apply pipeline (doklady) |
| `exchange-format-phase2.md` | Napojení AI analyzeru |
| `doc-saving-safety-net.md` | Pojistka před přestavbou ukládání dokladů: integrační matice round-tripu uložený doklad → export → apply → uložený doklad nad všemi sloupci z definic tabulek, známé mezery s přesným rozdílem (#166 etapa 1) |
| `exchange-key-references.md` | Přirozený klíč tabulky `exchangeKey` v definici tabulky, parser gramatiky reference (`42`, `"@klíč"`, `"@sloupec:hodnota"`) a obecný `ReferenceResolver`; přechod datových sad a dimenzí, formát dokladu beze změny (#166 etapa 2, D8–D10) |
| `number-series-vat-registration-codes.md` | Kód číselné řady dokladů a registrace DPH jako přirozený klíč: sloupec `code` s unikátním indexem, generátor (`invno`, `cash-<pokladna>`, `cz`), doplnění existujícím záznamům v `ds-upgrade`, formuláře; datové sady odkazují řadu kódem místo `{docType, code}` (#166 D16, D17) |
| `doc-apply-instruction-mode.md` | Pokyn × návrh: režim applieru jako parametr volání, pokyn bez odvozování ze signálů (místo plnění, kód a režim DPH, rekapitulace, zaokrouhlení), chyby dokladu jako 422, importní mód jen pro historii, test payloadů importu; REST, datové sady a generátory na pokyn (#166 etapa 3, D18–D24) |
| `doc-totals-rounding-explicit.md` | `totals` jako kontrolní součet pokynu (`totals_check_failed`) a výslovný mód zaokrouhlení ve výměnném formátu (`totals.totalRoundingMode`, `vat.roundingMode`), export nevýchozích hodnot; zavírá poslední mezeru matice round-tripu (#166 etapa 3, D4) |
| `doc-format-references.md` | Reference ve formátu dokladu: strana, položka, řada, vlastní účet, pokladna, dimenze, účet řádku, registrace DPH a původní doklad jako jedno pole s referencí; pokyn hledá jen přes `ReferenceResolver`, nic nezakládá a nenalezená reference je chyba; export, generátory a sady na referencích (#166 etapa 3, D30–D39) |
| `doc-format-partner-fields.md` | Pole `partner` na hlavičce účetního a pokladního dokladu a `rows[].partner` ve formátu dokladu; pokyn přestane číst `_resolve`; sady přenášejí partnera účetního dokladu (#166 etapa 3, D30, D32) |
| `doc-defaults-shared.md` | Výchozí hodnoty dokladu a řádku na jednom místě v `docs.core` — formulář i pokyn doplní totéž (datum, režim DPH, vlastní účet, hodnoty z položky, kód DPH); `_resolve.defaults`, povinnost polí hlídá jen doklad, výslovné `null` = záměrně prázdné (#166 etapa 4, D40–D45, D48–D50) |
| `doc-apply-idempotence.md` | Idempotence pokynu: `source.ref` + sloupec `source_ref` na hlavičce, opakovaný pokyn vrátí existující doklad beze změny (#166 etapa 4, D46) |
| `doc-interpretation-extract.md` | Interpretace dokladu jako samostatná část `core.exchange`: kód návrhu ven z `DocumentApplier`, `interpret()` vrací hotový doklad (payload platný jako pokyn), zprávu a záznamy k založení; stínový test proti dnešní cestě návrhu (#166 etapa 5, D51, D52) |
| `doc-interpretation-switch.md` | Návrh = interpretace → pokyn: přepnutí pošty, ISDOC a REST na novou cestu, `DocumentApplier` bez režimu a větví odvozování, endpoint `/interpret` (#166 etapa 5, D53–D55) |
| `doc-layers-documentation.md` | Dokumentace ukládání dokladů po vrstvách: doklad, formát a ukládací API, nový `docs/document-interpretation.md`; importní mód na jednom místě, obrázek cílového modelu, úklid schématu (#166 etapa 5, D56) |
| `doc-source-kind-old-shipard.md` | Druh zdroje dokladu `import.oldShipard` v `docs.core.sourceKinds` — popisek a filtr zdroje u dokladů z importu ze starého Shipardu (#166 etapa 6) |
| `mail-profile-paper-schema.md` | Schéma pro model = papírová podoba dokladu: projekce schématu dokladu bez referencí a polí pokynu, nová verze promptu a strážce „změna schématu bez verze“, otisk schématu v záznamu evaluace (#166, D63–D66) |
| `exchange-format-phase3a.md` | Vizualizace canonical + PDF split-view |
| `exchange-format-phase3b.md` | Interakce s `_resolve` |
| `exchange-resolve-decision-ui.md` | Rebuild rozhodování canCreate/ambiguous/notFound + smart totals |
| `exchange-row-text.md` | Text řádku z kanonického formátu — jeden helper pro applier, náhled a porovnávání; prompt v4.4.0 (#84) |
| `exchange-preview-matched-item.md` | Review přijaté faktury: napárovaná položka viditelně v řádku, změna napárování, účet podle položky, přepis mapování kódu dodavatele (#111) |
| `exchange-preview-matched-item-fixes.md` | Doplněk k #111: vynechaný řádek mimo součty náhledu, automatické napárování s názvem v panelu, oprava helpu |
| `exchange-contact-name.md` | Kontaktní osoba strany dokladu (`contact.name`) — schéma, ISDOC, náhled; prompt v4.5.0 |
| `exchange-received-reverse-charge.md` | Přenesení daňové povinnosti u přijatých dokladů — kód DPH odvozený ze signálů AI, registrace z naší DPH, přepočítaná rekapitulace; prompt v4.6.0 (#86) |
| `exchange-received-vat-place.md` | Místo plnění přijatého dokladu podle DIČ dodavatele (`world.trade.unions`), ne podle adresy; prompt v4.6.1 (#86) |
| `exchange-received-non-vat-payer.md` | Přijatý doklad u neplátce DPH — Bez DPH s daní dodavatele v cenách řádků, plátcovství k datu, ceny s daní z ISDOC (#97) |
| `exchange-received-foreign-vat.md` | Přijatý doklad se zahraniční DPH nebo zvláštním místem plnění — vznikne Bez DPH s daní dodavatele v cenách řádků, ruční Bez DPH mimo tuzemsko platí (#89 D1–D5) |
| `mail-card-band-special-place.md` | Karta návrhu se zvláštním místem plnění jde do kontroly (strop pásma), varování applieru v odpovědi `mail_draft_document` (#89 D17, D18) |
| `exchange-special-place-covered-rows.md` | Zvláštní místo plnění u řádku pokrytého položkou — štítky položky ve třech stavech (`special` / nejednoznačné / nic), varování a strop pásma u nejednoznačné položky (#89 D19–D21) |
| `exchange-format-persons-phase1.md` | Výměnný formát osob (`shpd.persons.person.v1`) |
| `exchange-format-items-phase1.md` | Výměnný formát položek (`shpd.items.item.v1`) |
| `docs-import-number-mode.md` | Import-mód čísla dokladu + fix validace bank. spojení |
| `docs-import-series-states.md` | Výběr číselné řady + cílové stavy 40/30 při importu |
| `mail-phase4-import-endpoint.md` | Import endpoint pro importer ze starého Shipardu |
| `mail-sent-import.md` | Import Odeslané pošty — `POST /_mail/sent/import` (zpráva a přílohy atomicky), `send_trigger = import`, `import_ref`, stav transportu Nezjištěno, bez Odeslat znovu (#104 D1–D5) |
| `einvoice-phase1.md` | Strukturovaná e-faktura, fáze 1: generátor ISDOC z canonicalu (`IsdocWriter`), XSD 6.0.1 / 6.0.2 a validace, UUIDv5, rozšíření čtečky o přenesení daňové povinnosti, CLI `shpd-server einvoice-render`, soubory ISDOC a round-trip v korpusu, ISDOC jen mezi českými subjekty s IČO (#119 D1–D10) |
| `einvoice-reader-reverse-charge.md` | Čtečka ISDOC: `vat.reverseCharge: false` jen u plnění se stejnou zemí dodavatele a odběratele, jinak `null` — došlý ISDOC od dodavatele z EU nesmí zablokovat kód DPH z historie (#119, oprava fáze 1) |
| `value-rules.md` | Normalizace a validace hodnot canonicalu, fáze 1: pravidla per stát `world.validations` (PSČ, IČO, DIČ, účet, IBAN, BIC, telefon), normalizace na vstupu AI a ISDOC i v applieru, oprava IBAN ↔ číslo účtu, nálezy v náhledu a strop pásma, resolvery přes normalizované tvary, porovnávač evaluace na téže knihovně (#118 D1–D17) |
| `value-rules-phase2.md` | Normalizace a validace hodnot, fáze 2: adresář ukládá kanonický tvar ze všech cest zápisu (třídy dokumentů adres a účtů, appliery), IBAN ze sloupce čísla účtu do `iban`, varování / chyby ve formulářích, čitelný tvar PSČ, IBAN a telefonu na tiscích a v detailu osoby, účty, QR platba a import výpisů na `world.validations` (#118 D18–D21, D23) |
| `value-rules-backfill-review.md` | `values-normalize --verbose` (změny před → po s osobou, nálezy s důvodem a návrhem opravy) a `--only` po druzích hodnot; účet osoby s číslem účtu nebo IBAN; QR platba jen s platným IBAN — před ostrým během na kopiích (#118 D27–D29) |
| `value-rules-mod11.md` | Mod 11 jako podezření: IBAN s platnou kontrolní číslicí je platný, nový nález `account_number_checksum` (varování i u vlastních účtů), oprava a dopočet IBAN jen z čísla, které projde vším (#118 D30) |
| `value-rules-phone-guard.md` | Telefon se normalizuje jen jako jedno číslo (dvě čísla v poli, linka, nestandardní délka zůstávají beze změny) — před ostrým během `values-normalize` (#118 D26) |
| `value-rules-backfill.md` | `shpd-ds values-normalize [--dry-run] [--json]` — normalizace existujících údajů adresáře stejnými pravidly jako uložení, výpis změn a nevalidních hodnot bez osobních údajů (#118 D22) |

## Import z jiných systémů (#185)

Převod dat z jiných systémů (starý Shipard, typizované systémy) do nového
zdroje dat přes převodník místo kopie 1:1. Surová vrstva (kompletní snímek
zdroje jen ke čtení), materializace uzavřených období, převedená historie
v deníku. Reference [`docs/raw-layer.md`](../docs/raw-layer.md).

| Task | Co řeší |
|------|---------|
| `raw-layer-core.md` | Surová vrstva, doplněk `imports.core`: balík (manifest + dump + seznam příloh) a obecný balič pro zdroje na MariaDB/MySQL, `raw-load` do samostatné databáze jen pro `SELECT` s atomickou výměnou snímku, přílohy mimo balík synchronizované do `raw/` (rsync) a `raw-att-check`, evidence snímků, `raw-list` / `raw-lock` / `raw-drop`, vazby na `ds-delete` / `ds-reset` (#185 D17–D24, D26–D28) |
| `import-maps-core.md` | Převodník, část 1: bod rozšíření `importConnectors` a rozhraní konektoru, mapy a položky map v `keepOnReset` (cíl přirozeným klíčem), úvodní nastavení zdroje (první převáděný rok), obnova map s návrhy „stejný kód“ / „nepoužito“ / „založit“, schvalování a „založit v cíli“, sekce „Import dat“ se standardními viewery (#185 D29–D35, D38) |
| `raw-redact-columns.md` | Surová vrstva: sloupce s tajemstvím jmenované v profilu (`redactColumns`) jdou do manifestu a `raw-load` je po nahrání vynuluje před přidělením práv, s kontrolou a záznamem v evidenci; varování na podezřelé sloupce v baliči i loaderu, stav v `raw-list` (#185 D39) |
| `import-overview.md` | Převodník, část 3: detail zdroje převodu jako přehled převodu (další krok, souhrn, taby Roky a Mapy), úvodní nastavení jako akce s dialogem (první rok, volitelné mapy přes `MapDefinition::$optional`, obnova map), hromadná schválení napříč mapami zdroje (#185 D33, D40, D41) |
| `import-status-item.md` | Položka stavového řádku „Převod dat“ (`statusItems` z #128) dokud je otevřený zdroj převodu: převedená data se obnovují, nastavení zůstává; akce do přehledu převodu jen pro správce (#185 D36, D42) |
| `import-account-bridge.md` | Převodní můstek účtů jako report doplňku `imports.core`: obraty starých účtů v období seskupené podle nového účtu z mapy, skupiny Nezmapováno a Nepřevádí se, kontroly součtů; rozhraní konektoru `AccountTurnoverSource` (#185 D43) |
| `raw-export-gateway.md` | SSH brána `shpd-raw-export` na zdrojovém serveru vedle baliče (Python): registr zdrojů a povolení per klient, vynucený příkaz v `authorized_keys`, operace `hello` / `pack` (profil na stdin) / stažení přes `rrsync -ro` / `clean`, úklid spoolu, verze baliče a brány (#185 D49, D52, D53) |
| `raw-transport-core.md` | Automatický přenos snímku: registr přenosů `importTransports`, nabídka konektoru `TransportOffering`, párování `importSources` v `main.json` přes `raw-source`, přenos `sshGateway` se SSH identitou v `/etc/shipard/ssh/`, `raw-fetch` (balík → `raw-load` → přílohy → kontrola) se znovuvstupitelným zámkem zdroje (#185 D49–D51, D54, D55) |
| `import-fetch-job.md` | Načtení snímku z aplikace jako úloha na pozadí: akce Načíst nový snímek a Ověřit spojení na zdroji převodu, odpojený `raw-fetch --job`, obecná evidence úloh převodu `imports_core_jobs` (odvozené Přerušeno), fáze a průběh `rsync` ve stavovém řádku pro správce, automatická obnova map po snímku, poslední úloha a tab Úlohy v detailu, selhání v dalším kroku (#185 D57–D63) |
| `detached-process-path.md` | Oprava z ověření úlohy převodu: odpojené procesy z requestu PHP-FPM (`clear_env`) dostanou pevný systémový `PATH`, hledání nástrojů v PHP přes jediné `Core\Process\SystemPath` (klient databáze v `raw-load`, `doctor`, aktualizace, cron); integrační test úlohy s rodičem bez `PATH` (#185 D64) |
| `import-conversion-mode.md` | Etapa 1 přestavby převodníku: režim převodu zdroje dat (`conversion` v `main.json`, `ds-create --conversion`, `ds-conversion`) — `ds-upgrade` nezakládá referenční data ani výjimky importu 1:1; služba `DataSourceReset` z `ds-reset`, pojistka na produkci; akce Začít znovu jako úloha `restart` (`import-restart`: reset, `ds-upgrade`, obnova map), stavový řádek a další krok (#185 D65, D71, D72) |
| `import-areas.md` | Etapa 3a: plán kroků v JSON (`imports.core.conversionPlan`), oblasti se způsobem a zámkem Hotovo (`imports_core_areas`), dopočítaný stav, schválení už nezakládá (D68), Převést a Převést znovu podle původu (založit, aktualizovat, archivovat, obnovit, konflikt), `import-convert`, nejvýš jeden otevřený zdroj (D75), tab Kroky a viewer oblastí (#185 D66–D68, D72, D75) |
| `import-setup-params.md` | Etapa 3c-1: konfigurační soubory zdroje v balíku (`configFiles` v profilu, `--config-root`, manifest, `raw-load`, `RawSnapshotReader::configJson()`), oblast bez tabulky Parametry (vrstva C) s návrhy konektoru (`SettingsSource`), konflikty a zápisem cestou Nastavení, akce Převzít úvodní nastavení ze zdroje (#185 D73, D74) |
| `import-area-children.md` | Etapa 3b: závislé záznamy oblasti (`children` v plánu, `SourceValue::$createChildren` a `$createBlocked`), Převést je zakládá a srovnává podle původu, zmizelé a blokované jsou nálezy; rozhodnutí fiskálních roků odvozená z prvního převáděného roku a jen ke čtení (#185 D67, D72) |
| `import-areas-locked-convert.md` | Oprava z ověření etapy 3a: Hotovo zamyká rozhodnutí, ne převod — zamčená oblast s nevyrovnaným cílem je `lockedToConvert` a jde převést, krok je hotový až zamčený a převedený, Převést vše po krocích, Začít znovu končí fází `convert` (#185 D67, D72) |
| `import-lineage.md` | Etapa 2: jednotný původ záznamu `source_kind` + `source_ref` (kontrakt a test, nově v cílových tabulkách map a fiskálních měsících, sjednocení dokladů, osob a položek bez `source_imported_at`), Odeslaná pošta místo `import_ref`, Odchozí pošta `origin_*`; zápis původu při „založit v cíli“, štítek Převzato převodem; jednorázový krok `ds-upgrade` bez migrací dat (#185 D70, D77) |
| `import-own-person-vat.md` | Etapa 3c-2: oblasti kroku 1 Vlastní firma (osoba se všemi adresami jako závislými záznamy) a Registrace DPH, sloupce původu u adres a registrací DPH, oblast páruje jen řádky s původem z vlastní mapy, `proposeUnused` u mapy, Převzít úvodní nastavení schvaluje návrhy, návrh způsobu volitelné oblasti od konektoru (`AreaModeSource`) (#185 D78–D83) |
| `account-chart-seed.md` | Etapa 3d, D90: druh osnovy (`economy.accountChart` jen `default` / `npo`) a doplňování výchozí osnovy (`economy.accountChartSeed`) jako dva parametry vrstvy C, převod hodnoty `none` v `ds-upgrade`, Nastavení zdroje dat, O zdroji dat, setup check, datové sady (#185 D90) |
| `import-standard-mode.md` | Etapa 3d: způsob oblasti „výchozí Shipardu“ (plniče výchozích dat nad provisionery s čtecím `plan()`), krok Účetní rozvrh (Parametry osnovy, Účty se systémovými účty a `modeParameters`, Saldokonta), mapa v oblasti, kterou nestaví převod, jen zmapovat / nepřevádět, Reset oblasti, stav „Data z jiného způsobu“ (#185 D84–D89) |
| `import-standard-create-pending.md` | Nálezy z ověření 3d: ve způsobu „výchozí Shipardu“ smí položka mapy dostat „založit“ (vlastní analytiky s původem přežijí Začít znovu; `allowsCreate` / `proposesCreate`, vstup do způsobu vrací jen „založit“ s klíčem výchozích dat, D89 jen pro řádky bez „založit“), akce Rozhodnout položky s filtrem položek k rozhodnutí v detailu oblasti a Dalším kroku (#185 D91) |
| `import-persons.md` | Krok Osoby: původ se zapisuje jen při založení (D92, všichni zapisovatelé), kolize klíčů mezi mapami nad stejnou tabulkou je chyba obnovy (D93), párování podle původu přes tabulku položek mapy, původ u bankovních účtů osob, krok a oblast Osoby s adresami a bankovními účty, bankovní účty i u vlastní firmy (#185 D92–D94) |
| `import-conversion-page.md` | Stránka Převod dat nad #194 (D95–D101): hlavička zdroje a Další krok, karty kroků se stavem, radou a hlavní akcí, oblasti s počty, akcemi a náhledy cíle (tabulka, vlastnosti, souhrn), Účty jako strom se starými účty, rada pro oblast na jednom místě, detail zdroje bez tabu Kroky, stavový řádek s `open_page` |
| `import-map-references.md` | Odkazy v hodnotách konektoru (D102–D104): `{"ref": "@…"}` přes přirozený klíč a `{"map", "key"}` přes rozhodnutí jiné mapy, vyhodnocení při čtení plánu převodu, nevyřešený odkaz jako nález (`Unresolved`, `ChildUnresolved`), `references` v plánu s pravidly, odkaz čitelně v detailu položky mapy; Bankovní účty dostanou účet v účetnictví přes mapu účtů (D107) |
| `import-items.md` | Krok Položky (D105, D106): kód druhu položky jako přirozený klíč (generátor, doplnění v `ds-upgrade`), původ u druhů, hledání jednotek podle `system_code`, plniče výchozích dat `units` a `itemKinds`, oblasti Jednotky, Druhy položek a Položky s odkazy, náhled `items` |
| `item-kinds-default.md` | Nález z ověření kroku Položky (D108): systémový druh položky v `ds-upgrade` jen pro typ bez druhu (vzor číselných řad), plnič převodu podle kódu, výchozí druh typu položky na jednom místě (výměnný formát, účetní položky), `kind.code` i v přirozeném klíči `code` |
| `import-docs-prep.md` | Krok Příprava dokladů (D109, D110, D112): původ u číselných řad, `plan()` provisioneru řad a plnič `numberSeries`, oblast Číselné řady (ze zdroje / výchozí Shipardu), Registrace DPH přesunuté z Úvodního nastavení se správcem daně odkazem přes mapu osob |
| `import-records.md` | Oblast záznamů a krok Doklady (D111, D113–D119): druh oblasti `records` v plánu, rozhraní konektoru `RecordSource`, vyhodnocení pokynu (odkazy, nepřevedené volitelné oblasti, `skipWhenNotConverted`, pořadí čísla podle vzorce, otisk), výsledky po záznamech, Převést a Zkontrolovat jako úloha na pozadí s průběhem, Převést vše a Začít znovu s doklady, stav oblasti, náhled, viewer Doklady převodu |
| `import-module-areas.md` | Kroky plánu z modulů (`importPlanSteps`, mapy a záznamy konektoru pro oblast mimo plán se přeskočí), rozhraní formátu záznamů v `core.exchange` a registr `importRecordFormats`, vstupy založení v mapách (`createInputs` — enum nebo odkaz `@klíč`, součást rozhodnutí, schálení a Převést, formulář a seznam položek) (#185 D125–D127) |
| `import-convert-finding-labels.md` | Nález z testování: nálezy zápisu Převést (založit, aktualizovat, archivovat, obnovit, závislé řádky, stále se liší) jmenují položku popiskem a klíčem zdroje, klíč v cíli jen při rozdílu; problémy názvem sloupce; konzole bez zdvojení |
| `import-units.md` | Vlastní jednotky (D137–D139): přirozený klíč jednotky `code` (generátor, doplnění v `ds-upgrade`) a původ záznamu, oblast Jednotky s mapou bez způsobu „ze zdroje“ (`sourceMode`), plnič `units` s klíči výchozích dat, Doklady a Smlouvy odkazují na Jednotky, formáty smlouvy a zakázky přijmou id jednotky |
| `import-cash-desks.md` | Pokladny (D141–D144): původ záznamu u pokladen, oblast Pokladny v kroku Číselníky s účtem přes mapu účtů, hodnota konektoru „založit v archivu“ (`SourceValue::$createArchived` — Převést založí v archivu a archivovaný neobnovuje), řady pokladen vznikají s pokladnou, Doklady odkazují na Pokladny (faktura hotově) |
| `import-rebuild-start-over.md` | „Začít znovu“ přejmenované na Přestavět z rozhodnutí (akce, úloha `rebuild`, CLI `import-rebuild`, přejmenování starých úloh v `ds-upgrade`) a nová akce Začít od začátku (`startOver`, `import-start-over`): zahození rozhodnutí převodu `ConversionDiscard` — mapy zdroje, způsoby a zámky oblastí, první rok, parametry Nastavení —, fáze `discard` → `reset` → `upgrade`, dialogy s počty, Další krok `StartOverFailed` (#196 D146–D150) |
| `import-map-target-missing.md` | Schválené „zmapovat“ na cíl, který v datech není (#195 D151–D155): jediné pravidlo existence cíle v `TargetTables` (SQL fragment, pravidlo `ReferenceResolver`), nález plánu `TargetMissing` (oblast nejde zamknout, souhrn Převést), stav K rozhodnutí až po Převést a rada / Další krok `TargetMissing`, obnova map vrací schválené „stejný kód“ bez cíle (jen odemčená oblast, mimo výchozí Shipardu a fázi `maps` přestavby), filtr a odznak „Cíl neexistuje“ v položkách map |
| `import-scope-rules.md` | Rozsah převodu, pravidla (#225 D2–D8): role oblastí v plánu a výpočet, co výběr potřebuje, „nepřevádí se“ pro každou nepotřebnou oblast, jen potřebné položky map, návrh účtu podle syntetiky, rok dokladů a rok používaných zvlášť, účetní položka bez účtu bez Dokladů, příkaz `import-scope` |
| `import-scope-wizard.md` | Průvodce „Co chci převést“ a výběr účtu v řádku (#225 D1, D9): živý dialog akce záznamu a výběr v buňce v jádru, Převod dat podle rozsahu s kartou Mimo rozsah, rozhodnutí účtů v Položkách map, karta Doplnit účty položek a filtr „Účetní bez účtu“ v Položkách |
| `import-scope-fixes.md` | Opravy po prokliku rozsahu (#225 D12, D14, D15): výběr účtů i bez převodu dokladů, s Doklady jen používané hodnoty a pravý důvod na stránce, odemčení i s navazujícími oblastmi, řešení konfliktu klíče (jiný kód, sloučit, nepřevádět), ručně doplněný účet jako návrh |
| `import-decisions-ui.md` | Rozhodování se záložkami (#225 D10, D11, D13, D16–D18): záložky vieweru nad seznamem s počty, jedno Schválit návrhy, upozornění na sloučené účty, druh položky podle typu, co se změní dalším Převést, pevná výška průvodce, psaní rovnou do výběru v buňce |
| `import-decisions-fixes.md` | Opravy po prokliku rozhodování (#225 D19–D22): konflikt a ostatní nálezy oblasti mají na stránce Převod dat vždy tlačítko a důvod, Schválit návrhy řekne o ztracených pravidlech účtování druhů, Nepřevádět upozorní na použitou hodnotu, srozumitelnější texty |
| `import-dialog-confirm.md` | Dvě tichá místa převodu (#225 D23, D24): změnu výběru, která něco zahodí, potvrzuje okno a chyba zaškrtávátka v dialogu akce je vidět; z okna Ukázat, co nejde převést se jde dostat na položku |

## Účetnictví

Automatické účtování dokladů ([`docs/accounting.md`](../docs/accounting.md)),
účtový rozvrh a účetní doklady `cmnbkp`.

| Task | Co řeší |
|------|---------|
| `economy-accounting-accounts.md` | Účtový rozvrh (modul `economy.accounting`, Fáze 1) |
| `account-chart-none-variant.md` | `accountChart: "none"` — přeskočení seedu standardní osnovy |
| `accounting-phase1.md` | Pohyby a `_dom` sloupce |
| `accounting-phase2.md` | Deník + účtovací engine |
| `accounting-phase3.md` | UI účtování |
| `accounting-vat-analytics.md` | DPH analytiky per `vatCode` |
| `accounting-rules-chart-variants.md` | Účetní předpisy podle varianty osnovy — přepisy masek pro NNO (`chartOverrides`), bankovní poplatky jako samostatná analytika (#122) |
| `accounting-docs-phase1.md` | `cmnbkp` — schéma řádků + typ dokladu |
| `accounting-docs-phase2.md` | `cmnbkp` — účetní backend (engine + předpis + subclass) |
| `accounting-docs-phase2-balance-ops.md` | `cmnbkp` — saldokontní operace (operation-default účet) |
| `accounting-docs-phase3.md` | `cmnbkp` — UI (viewer, form, sekce Účtárna) |
| `accounting-docs-phase4-import.md` | `cmnbkp` — exchange + applier (import ze starého Shipardu) |
| `reports-export.md` | Export všech reportů do XLSX / CSV (OpenSpout): REST `format`, tlačítko Export, CLI `report-run --format` (#83 D72) |
| `dimensions-core.md` | Standardní dimenze v jádru — majetek a středisko: sloupce v tabulkách jádra, deklarace v `economy.accounting`, nastavení „Dimenze na dokladech“, dimenze ve výměnném formátu (#110 D20, D21, D23) |

## Banka

Modul `economy.bank`. Referenční spec [`docs/bank.md`](../docs/bank.md).

| Task | Fáze | Co řeší |
|------|------|---------|
| `bank-phase1.md` | 1 | Datový model + generalizace deníku |
| `bank-phase2.md` | 2 | Import výpisu ze souboru + deduplikace |
| `bank-phase3.md` | 3 | Účetní mikroengine + UI účtování |
| `bank-phase4.md` | 4 | Výměnný formát + applier pro migraci výpisů |

## Saldokonto (economy.accbal)

Saldokonto nad účetním deníkem. Designový dokument
[`docs/accbal.md`](../docs/accbal.md).

| Task | Fáze | Co řeší |
|------|------|---------|
| `accbal-phase0-payment-identity.md` | 0 | Platební identita v účetním deníku |
| `accbal-phase1-settings.md` | 1 | Nastavení saldokont (skupiny + účty, seed + provisioner) |
| `accbal-phase2a-journal-event.md` | 2a | Core událost `journalWritten` |
| `accbal-phase2b-ledger-generator.md` | 2b | Generátor saldo pohybů z deníku + allocations |
| `accbal-phase3-matcher.md` | 3 | Matcher — párování úhrad (FIFO alokace, ruční úprava) |
| `accbal-clearing-infrastructure.md` | — | Clearing účty + saldo skupina pro migrovaný DS |
| `accbal-ledger-viewgroup-chips.md` | — | Saldo pohyby: chip bar saldokont místo roletky (viewGroups z dat) |
| `accbal-nav-items.md` | — | Saldokonta v sidebaru — navigation providery + `show_in_navigation` |
| `accbal-ledger-grid.md` | — | Saldo pohyby: grid layout se skupinami per partner + footer v HC |
| `bank-payment-routing.md` | #69 T1 | Účet úhrady dohledáním otevřeného předpisu (D3), přeúčtování clearingu po vzniku předpisu (D4), matched operace pryč |
| `bank-payment-routing-accounts.md` | #69 T1 oprava | Lookup otevřeného předpisu přes všechny předpisové účty skupiny (336, 331, 315…), ne jen 311/321 |
| `accbal-symbol-key.md` | #69 T2 | Případ = párovací klíč (agregát z ledgeru), odstranění alokační vrstvy a matcheru, viewer po případech, přepis `accbal.md` |
| `viewer-filter-defaults-fiscal-year.md` | — | Výchozí hodnoty filtrů ve frameworku; období (fiskální rok) v saldokontu a deníku s výchozím aktuálním rokem |
| `accbal-ledger-identity-key.md` | #69 D13 | Pohyb ledgeru per platební identita řádku (partner, VS, SS, měna), ne per doklad; `movement_key`; CLI `accbal-regenerate` |
| `doc-partner-balance.md` | #72 D1–D6 | Osoba pro saldokonto na hlavičce (plátce); číselníky platebních terminálů/bran a způsobů dopravy; karta/brána/dobírka → 311 za plátcem místo 261400; 315 v saldokontu |
| `accbal-operation-first.md` | #69 D17–D20 | Skupina pohybu z operace řádku, dobropis na druhou stranu jen ze seedu (`legacy` varianta pro import), lookup podle směru platby (vratky), uzávěrkové období mimo ledger; `fiscal_period_type` |
| `accbal-prefix-precedence.md` | #69 D22 | Nejdelší shodný prefix účtu vyhrává (per strana účtu) v generátoru i lookupu; podúčty do jiné skupiny per DS (325.2xx = přijaté zálohy) |
| `accbal-payment-side.md` | #69 D23 | `payment.*` = předpis/úhrada podle strany řádku proti předpisové straně skupiny (bankovní záloha na 314/324 je předpis), viewer popisuje bankovní pohyb jako platbu |
| `doc-proforma-out.md` | #79 D1 | Zálohová faktura vydaná (`invpo`): nový typ dokladu a modul `docs.proformasOut`, atribut `tax_document` — DPH jen informativně, bez DUZP a období DPH, kanonický typ `proformaIssued` |
| `accbal-proformas-out.md` | #79 D2, D3a | Proforma na podrozvahu `756100/799100` (účty, povaha 75–79, provisioner), předpis `invpo`, skupina saldokonta `proformas_out`, úhrada nalezená v ní se účtuje na přijatou zálohu (`payment_category`) |
| `accbal-proforma-closure.md` | #79 D3b, D3c | Core rozhraní `JournalContributor` volané oběma enginy před zápisem deníku; `CaseClosureContributor` uzavře případ proformy (`799/756`) úhradou na 324 z banky i pokladny, kurzem proformy, do výše rezidua; reroute pokladní platby dřív než proforma |
| `doc-proforma-in.md` | #106 D1, D2 | Zálohová faktura přijatá (`invpi`): typ dokladu a modul `docs.proformasIn`, báze přijatých faktur v `docs.core`, podrozvaha `799100/757100`, skupina saldokonta `proformas_in`, úhrada jako poskytnutá záloha a uzavření stávajícím contributorem |

## Majetek (economy.assets)

Evidence majetku, odpisy a jejich zaúčtování. Designový dokument
[`docs/assets.md`](../docs/assets.md), issue #83.

| Task | Fáze | Co řeší |
|------|------|---------|
| `assets-phase1.md` | 1 | Karta majetku, typy, skupiny typů, účetní skupiny, inventární čísla, sekce Majetek (D18–D26) |
| `assets-phase2a.md` | 2a | Pravidla daňových odpisů per stát (`world.assets`, CZ vč. §30a) a čistý odpisový engine `DepreciationPlanner` (D27–D45) |
| `assets-phase2b.md` | 2b | Tabulka událostí, odpisové nastavení karty, plán na kartě, vyřazení s polovinou, Odpisy za období, četnost účetních odpisů, krátké zdaňovací období (D27–D46) |
| `assets-phase3.md` | 3 | Zaúčtování majetku: obecné dimenze deníku (`asset`), operace `asset.*`, jeden doklad za období, zrušení zaúčtování, řada dokladů, zrušené vyřazení (D47–D56) |
| `assets-phase4.md` | 4 | Vazba na doklady: nastavení Sledovat náklady na majetek, dimenze na hlavičce a řádcích dokladů, karta na řádku pořízení a její založení z řádku, zařazení z pořízení, tab Náklady a výnosy, alerty, validace účetní skupiny a data událostí (D57–D64) |
| `assets-phase5.md` | 5 | Přehledy a kontroly: hromadné načítání plánů, sestava odpisů, přírůstky a úbytky, daňové odpisy pro DPPO, kontrola evidence × deník s alerty, soupis majetku, drill-down (D65–D72) |
| `assets-phase6.md` | 6 | Import — nový Shipard: výměnný formát karty s historií `shpd.assets.asset.v1`, importované události zaúčtované mimo modul, karta na importovaných dokladech, `assets-import-verify`, účet pořízení v kontrole jen varováním (D73–D82) |
| `assets-import-fixes.md` | 6+ | Opravy po prvním ostrém importu: varování plánu při uplynulé účetní době, kontrola a ověření bez neotevřeného roku a let bez vazby, `doc-links` pro řádky bez účtu, nulový účetní odpis v importu (D83–D86) |

## Zakázky (economy.workOrders)

Evidence zakázek, periodická fakturace a zakázka jako dimenze deníku.
Designový dokument [`docs/work-orders.md`](../docs/work-orders.md),
issue #110. Předpoklady: `dimensions-core.md` (Účetnictví),
`number-series-engine.md` (Dokladový systém).

| Task | Fáze | Co řeší |
|------|------|---------|
| `work-orders-phase1.md` | 1 | Modul `economy.workOrders`: druhy s typem zakázky, číselné řady nad společným enginem čísel, hlavička všech typů, stavy Ukončeno / Zrušeno, nadřazená zakázka, dimenze zakázka na dokladech, detail s Deníkem (#110 D14–D18, D22, D23) |
| `work-orders-phase2.md` | 2 | Periodická fakturace: předpis na druhu a zakázce, řádky s platností, evidence období, denní běh a CLI s náhledem, koncept přes výměnný formát, Přegenerovat (`replaceConcept`) a Obnovit, záložka Fakturace, rozhraní přispěvatelů, upozornění (#110 D2–D7, D10–D12, D24; Q1–Q7) |
| `work-orders-rows-readonly.md` | 2 | Oprava: řádky předpisu se řídí stavem zakázky (bez `independentRows` — V pořádku jen ke čtení, Přidat / Smazat v Konceptu a V opravě), backend guard `parent_read_only` |
| `work-orders-import.md` | — | Výměnný formát zakázky `shpd.workOrders.workOrder.v1` (hlavička, předpis, řádky, *fakturovat od*, cílový stav, převzaté číslo) a endpointy validate / apply pro import ze starého Shipardu (#110 D9, D25, D26) |
| `periodic-invoicing-sources.md` | — | Periodická fakturace jako modul jádra `economy.periodicInvoicing` se zdroji fakturace: registrace `periodicInvoicingSources`, evidence období per zdroj, společní přispěvatelé, jeden běh a upozornění, záložka Fakturace a akce jako `recordActions`; Zakázky první zdroj (#175 D1–D9) |

## Maloobchodní kasa (economy.pos, #222)

Doplněk s miniaplikací pro prodej na dotykovém zařízení. Předpokladem je
daňová skupina a cena s DPH na položce (#223, oblast Osoby a číselníky).

| Task | Co řeší |
|------|---------|
| `pos-registers.md` | Doplněk `economy.pos`: číselník kas, skupiny a tlačítka s položkami, prodejnost položky, převzetí tlačítek z jiné kasy (#222 D1–D3, D5, D13) |
| `pos-sale-screen.md` | Miniaplikace `pos`: prodejní obrazovka, rozpracovaný prodej na serveru, hledání a čtečka, výběr kasy podle zařízení (#222 D1, D4, D6, D7, D9) |
| `pos-payment.md` | Úhrada hotově a kartou, vznik prodejky pokynem v jedné transakci s prodejem, tisk účtenky a zásuvka v nativní aplikaci, dnešní prodeje, nabídka doplňku a nápověda (#222 D2, D7, D8, D10–D12) |
| `pos-browser-receipt.md` | Účtenka na displeji a tisk z prohlížeče dialogem systému (80 a 58 mm) ze stejné šablony jako účtenková tiskárna, oprava opakované úhrady po archivaci kasy (#222 D11, D12) |

## Došlá pošta (core.mail)

Evidence → API endpoint → AI analýza do dokladů. Kontrakt endpointu
[`docs/mail/api-contract.md`](../docs/mail/api-contract.md).

| Task | Co řeší |
|------|---------|
| `mail-phase1.md` | Evidence došlé pošty (tabulky, viewer, editor, fake data) |
| `mail-phase2a.md` | API endpoint `/_mail/incoming` (idempotency, auto-provisioning) |
| `mail-phase3a.md` | AI analýza (shpd strana): backendy, profily, claims, extrahované doklady |
| `mail-states-and-classification.md` | Oddělení `analysis_state` od `docState` + AI klasifikace `primary_type`, karta „Není faktura“ |
| `mail-isdoc-import.md` | Deterministický import ISDOC příloh místo AI analýzy |
| `mail-isdoc-content-tags.md` | Obsahové štítky u ISDOC importu: `enrichAtResult` + `content_tag`, import v runneru předzpracování, inline jen detekce (#81) |
| `content-tag-row-exceptions.md` | Obsahové štítky: karty Položky k založení i ze řádkových výjimek (`rowExceptions`), pravidlo dodavatele se neučí z dokladu s výjimkami |
| `mail-message-title-partner.md` | Partner dokumentu (`partner_person`/`partner_name`) a titulek zprávy z AI (`ai_title`) — zobrazení v seznamu, fulltext, ruční partner má přednost (#43) |
| `mail-import-partner-title.md` | Partner a titulek u zpráv navázaných na doklad (import, Použít před #43) — odvození při `POST /_mail/import` + backfill `mail-target-backfill` (#43 D6) |
| `mail-analysis-schema-fixes.md` | Opravy AI analýzy: schema_error (kind/vat/courtRegistration), prompt v2.3.0, frontování dle docState + data fix |
| `mail-config-viewers.md` | Viewery a formuláře pro mailové konfigurační tabulky |
| `mail-invoice-rounding.md` | Zaokrouhlení celkové částky faktur: derivace `total_rounding_mode` v applieru, rounding-aware validace součtů, módy nahoru/dolů, prompt v3.1.0 |
| `mail-analysis-error-messages.md` | Srozumitelné hlášky selhané AI analýzy — katalog + helper, tab Návrh / Analýzy, Dashboard, chytřejší „Znovu analyzovat“ |
| `mail-preprocess-error-messages.md` | Srozumitelné hlášky selhaného předzpracování — kódy selhání akcí, katalog + helper, karta v Obsahu, upozornění v Návrhu a na Dashboardu |
| `ai-profile-reload.md` | CLI `ai-profile-reload` — reload promptu/schématu profilu z JSONC |
| `ai-profile-sync-in-ds-upgrade.md` | Automatický sync AI profilu ze šablony v rámci `ds-upgrade` (upgrade-only) |
| `enrichment-row-text-candidates.md` | Enrichment řádků z historie: matchování přes více kandidátních textů (description → item.description → item.name, tier-major) |
| `enrichment-dominant-item.md` | Enrichment řádků z historie: úroveň „dominantní položka dodavatele“ (statistika bez textu, confidence low, guard přes částku) |
| `mail-safety.md` | Pojistka odchozí pošty na dev a testovacích serverech: `mail.safety` v `server.json` (redirect / allowlist / drop), stopa ve frontě a v Odeslané poště, `doctor` (#95) |
| `mail-sender-rules-after-analysis.md` | Pravidla odesílatelů: dispozice `archiveIfOther` (archiv až po analýze, jen zprávy bez dokladu — `PostAnalysisDisposer`), pojistka učení u smíšených odesílatelů, potvrzení pravidla odklidí čekající Ostatní |
| `mail-other-attention.md` | Ostatní pošta k vyřízení: prompt v4.7.0 vrací pozornost (`action` / `info` / `promo`), poznámku, lhůtu a protistranu u zprávy bez dokladu; sekce feedu K vyřízení, Archivovat vše v Ostatních, `archiveIfOther` vynechá akční zprávy (#105) |
| `mail-analysis-inprocess.md` | AI analýza v `shpd` místo démona `ai-analyzer`: služby z `AnalysisController`, příprava příloh, prompt přes Twig, runner a CLI `mail-analyze` (spawn + sweep), limit souběhu per server (#85 D9–D19) |
| `mail-analysis-queue-drain.md` | Runner AI analýzy dobírá frontu (rozpočet 10 min, nástupce), strop tří pádů za hodinu v runneru i reaperu, 401/403/404 jako chyba nastavení, nová hláška `configError` (#85 D25, D26) |

Démon volající endpoint žije v jiném repu: `mail_router:tasks/phase1.md`
(mail-router, Python). Externí AI analyzer (`ai_analyzer`) byl zrušen
(#85 D20–D24, `ai-analyzer-removal.md`) — analýzu dělá `shpd` v procesu.

## AI — MCP server a chat

Sdílené LLM backendy, MCP nástroje, vnitřní chat. Přehled
[`docs/ai.md`](../docs/ai.md), [`docs/mcp-server.md`](../docs/mcp-server.md),
[`docs/chat.md`](../docs/chat.md).

| Task | Co řeší |
|------|---------|
| `core-ai-extract-backends.md` | Extrakce AI backendů do `core/ai` (sdíleno analyzer/chat) |
| `ai-models-phase0.md` | Odchod ze Sonnetu 4.5 (končí 30. 11. 2026): přemostění přes Sonnet 4.6, volitelná teplota, thinking/effort, kontrola `stop_reason`, vyšší stropy `max_tokens`, oprava ceníku (#85 F0-D1–D9) |
| `ai-model-catalog.md` | Katalog modelů (`core.ai.models`: úroveň, schopnosti, ceny, životní cyklus), tvarování požadavku podle schopností modelu, ceník a přepis vyřazených modelů z katalogu, pojistka chatu (#85 fáze 1a, D30–D35) |
| `ai-functions.md` | Připojení vs. model, deklarace AI funkcí (`aiFunctions`), mapa úrovní, tabulka nastavení funkcí, `AiFunctionResolver`, převod pěti volajících a dat, přepsání v profilu pošty, upozornění „AI model brzy končí“, vlastní ID modelu (#85 fáze 1b, D36–D43) |
| `ai-settings-section.md` | Sekce AI v Nastavení (připojení, funkce, přehled modelů), detail funkce s úpravami požadavku a stavem resolveru, příkaz `ai-test`, nápověda pro správce (#85 fáze 1c, D49–D52) |
| `chat-thinking-blocks.md` | Asistent na modelech s thinkingem: sběr thinking bloků ze streamu, vracení v rámci jedné tool smyčky (do databáze se neukládají), zánik pojistky chatu a `chatToolLoop`, strop tokenů 16 000, indikace „Přemýšlím…“ (#85 fáze 4, D53–D56) |
| `ai-bedrock-eu.md` | Zpracování v EU: platforma „Amazon Bedrock (EU)“ (`bedrock-runtime`, geografický profil `eu.`), modely úrovní per platforma, cena s násobitelem, čitelné chyby Bedrocku, nápověda (#85 fáze 3a, D57–D61) |
| `mcp-server-01-skeleton.md` | Skeleton MCP serveru + `persons_search` |
| `mcp-server-02-read-tools.md` | Zbývající čtecí nástroje (`documents_search`, `mail_list_pending`, …) |
| `mcp-server-03-draft-tool.md` | Draft nástroj `mail_draft_document` (první zápisový) |
| `chat-phase1-persistence.md` | Perzistenční skelet konverzací |
| `chat-phase2a-streaming.md` | Streamovaný chat bez nástrojů (`LlmClient::streamChat`) |
| `chat-phase2b-tools.md` | Tool-use smyčka |
| `chat-phase3-ui.md` | Svelte UI chatu |
| `ai-analyzer-removal.md` | Zrušení pull protokolu `/_mail/analysis/*`, uživatele `_ai_analyzer`, registru analyzerů na hostingu a démona `ai-analyzer`; příkaz `ai-backend-set-key`; upozornění „Analýza pošty stojí“ (#85 D20–D24) |

## Upozornění (core.alerts)

Systém upozornění s akcemi. Reference [`docs/alerts.md`](../docs/alerts.md).

| Task | Co řeší |
|------|---------|
| `alerts-01.md` | Modul `core.alerts` MVP (checks, reconciliation, snooze/dismiss) |
| `alerts-02.md` | `detail.actions` ve Vieweru (alerts první konzument akcí) |
| `alerts-03.md` | Check `docs.core.stale_in_repair` |
| `alerts-group-per-section.md` | Skupinová karta feedu per check a sekce z nálezu — odznak každé sekce, které se nálezy checku týkají (#181) |

## Dashboard a Úkoly

Home obrazovka + modul úkolů. Reference [`docs/dashboard.md`](../docs/dashboard.md).

| Task | Co řeší |
|------|---------|
| `01-module-tasks.md` | Modul `tasks.core` — Úkoly / To-Do list |
| `dashboard-phase1.md` | Widget MVP (3 widgety, agregovaný endpoint `/_ui/dashboard`) |
| `dashboard-phase2.md` | Přestavba na feed (kartový kontrakt, 2 zdroje, inline akce, undo) |
| `dashboard-phase2b.md` | Generované AI shrnutí (SSE endpoint, cache dle hashe feedu) |
| `dashboard-row-edit-modal.md` | Edit z řádku widgetu Úkoly |
| `dashboard-card-attachments.md` | Tlačítka příloh na mail kartách feedu (chip + hover náhled) |
| `dashboard-feed-filter.md` | Filtr kategorií karet feedu (chip bar; Přijaté faktury / Spisovna / Ostatní) |
| `dashboard-feed-redesign.md` | Redesign karet feedu (grid, strukturovaná hlavička, expander detailu, horní proužek) |
| `dashboard-alert-grouping.md` | Agregace alertů jednoho checku do skupinové karty feedu (práh > 3) |
| `dashboard-chat-panel.md` | Plovoucí chat launcher + boční AI chat panel (AppShell overlay zprava) |
| `dashboard-feed-workflow-sections.md` | Sekce feedu podle toku práce (Položky k založení → … → Ostatní), `feedSection` ze serveru, strop a pravdivé počty per sekce (#101) |
| `dashboard-other-row-title.md` | Řádek sekce Ostatní s titulkem podle obsahu zprávy (`ai_title`), fallback „Neobsahuje doklad ani dokument“, předmět jen když se liší |
| `feed-texts-catalog.md` | Texty karet feedu z katalogu modulu (`*.feedTexts` cfgItem, `FeedTexts`, ICU MessageFormat pro plurály), fallback anglicky v PHP (#101 D11–D17) |
| `company-overview.md` | Přehled firmy — obrazovka „jak na tom firma je“: bloky Peníze, Pohledávky, Závazky, DPH, Výsledek hospodaření z existujících výpočtů, registrace `overviewBlocks`, `GET /_ui/overview`, jen pro adminy (#120) |

## Dev dashboard

Vývojářský nástroj v development módu (`/_dev/`).

| Task | Co řeší |
|------|---------|
| `dev-dashboard-mvp.md` | Seznam datových zdrojů |
| `dev-dashboard-log-viewer.md` | Log viewer `/_dev/logs/` |
| `dev-dashboard-create-ds.md` | Vytvoření DS přes UI |
| `dev-dashboard-actions.md` | Server akce + per-DS upgrade |
| `dev-dashboard-empty-state.md` | Prázdný seznam DS odkazuje na + New DS |
| `dev-dashboard-look.md` | Vzhled podle shipard.dev — vrstva tokenů `theme.css`, IBM Plex, logo, ikony, významové barvy tlačítek, lepicí pruh DEVELOPMENT DASHBOARD s verzí, prázdný stav, kontrola CSS tokenů (#129 fáze 1) |
| `dev-dashboard-update.md` | Zastaralost a Aktualizovat — štítek „N commitů pozadu“ s bublinou, kontrola anonymním HTTPS fetchem, úloha `update` se zámkem na celý server, `shpd-server dev-update-check` a `dev-update` (#129 fáze 3, D16–D22) |
| `dev-dashboard-i18n.md` | Čeština a angličtina dashboardu — vlastní slovníky a `t()`, jazyk podle prohlížeče, přepínač v liště, `shpd_dev_language`, `check:i18n` i pro dashboard (#129 D12, fáze 2) |

## Testování a datové sady

Datové sady (`dataset-dump` / `dataset-seed`, [`docs/datasets.md`](../docs/datasets.md))
a nové testování podle issue #103 — korpus dokladů, profily, ověření
zaúčtování a evaluace AI.

| Task | Fáze | Co řeší |
|------|------|---------|
| `dataset-phase1.md` | — | Datové sady: `dataset-dump` / `dataset-seed`, snapshot mode došlé pošty (#40 D1–D5) |
| `demo-invoices.md` | — | Generátor fiktivních přijatých faktur (PDF) pro demo video |
| `demo-dataset-phase1.md` | — | Demo sada „IT servis“: generátor sad z příběhu firmy nad `invoicegen`, sada `demo/datasets/it-servis/` bajtově shodná s dumpem, dump umí pokladní doklady, `provision` a pozornost zpráv (#131 D1–D15) |
| `testing-phase1.md` | F1 | Korpus testovacích dokladů: sdílený generátor, 10 variant × 2 podoby (PDF, PDF + ISDOC), tři profily vlastní firmy, očekávaný výsledek jako papírová projekce canonicalu, tvary hodnot (#103 D12–D18) |
| `testing-phase2.md` | F2 | Profily a datové sady z korpusu: základ profilu, sady `tests/datasets/cz/` s ideální analýzou (snapshot), manifest `country` / `profile` / `provision`, seed zakládá fiskální roky a účetní položky z nabídky (#103 D19–D25) |
| `testing-phase3.md` | F3 | Ověření zaúčtování a DPH: `dataset-verify` (apply + kontroly), porovnávač canonicalu v PHP, očekávání DPH a nákladů nezávisle na Shipardu, schválený snímek deníku (#103 D26–D30) |
| `testing-phase4.md` | F4 | Evaluace AI analýzy: serverové AI připojení pro vývoj (opt-in), analýza nanečisto, varianty, `ai-eval` s opakováním, výsledky v `tests/eval/`, `ai-eval-compare` (#103 D34–D41) |
| `testing-phase4b.md` | F4 | Oprava očekávání (štítek dlouhých dokladů), prompt v4.8.0, nástroje evaluace, srovnání Sonnet 4.6 / Sonnet 5.5 / Opus 5.5 / Haiku 5.5 / Fable 5.1 (#103 D42–D46) |
| `ai-tiers-series5.md` | M4 | Výchozí modely úrovní na řadu 5: `fast` a `balanced` Sonnet 5.5, `strong` Opus 5.5, ověřovací běhy (#103 D47–D50) |
| `testing-phase6a.md` | F6 | Vývojářský dashboard ve Svelte (port beze změny API) a prohlížeč výsledků evaluací: běhy, detail dokladu s PDF, porovnání (#103 D51–D53, D57) |
| `testing-phase6b.md` | F6 | Spouštění z dashboardu: úlohy na pozadí, evaluační zdroje dat (pole `dataset`), evaluace s odhadem a stropem útraty, `dataset-verify`, editor variant, cena štítků (#103 D54–D56, D58–D63) |
| `testing-phase6c.md` | F6 | Datová sada při zakládání zdroje dat a akce „Nahrát datovou sadu“ v seznamu, heslo admina přes stdin, zrušení starých `seed-*` (#103 D64–D67) |
| `ds-delete.md` | M5 | `shpd-server ds-delete` pro volné zdroje dat mimo produkci, mazání z dashboardu, přehled zdrojů dat bez sloupce Databáze a s kebab menu (#103 D68–D71) |
| `testing-rates-isdoc.md` | F3/F4 | Kurzy a ISDOC v datových sadách: lístky ČNB v korpusu, očekávání v Kč, `dataset-verify` bez přeskakování cizí měny, ISDOC jako příloha, evaluace zpráv s ISDOC produkční cestou (#103 D72–D77) |
| `corpus-phones.md` | F3/F4 | Telefonní čísla fiktivních identit korpusu z nepřidělitelného rozsahu (`000` za kódem země), kontrola v buildu, přegenerované sady a výsledky evaluací (#132, #103 D90) |
| `testing-phase7a.md` | F7a | Proklikání datových sad: Playwright Test v `tests/e2e/`, `shpd-ds dataset-e2e` (přeseedování, krátkodobá session, proklikání karet, `dataset-verify --no-apply`), akce Proklikat ve vývojářském dashboardu (#103 D86–D89, D91–D96) |
| `testing-phase7a-fixes.md` | F7a | Opravy nálezů proklikání: proklikání jen proti lokální adrese serveru, rozhodnutí u bankovního účtu strany v kontrole, osoba z kontroly s adresou, neznámé IČO v registru, chyba JS v popoveru (#103 D97–D101) |
| `testing-phase7b.md` | F7b | Videa nad demo sadou: scénář nese sadu, `shpd-ds video-run` (kotva = dnešek, přeseedování, session, `check` / `build`), oddíl Videa ve vývojářském dashboardu, galerie přes nginx zrušena (#103 D119–D129) |
| `testing-phase8a.md` | F8 | Testovací kolo jedním příkazem: `shpd-server test-round` — kód, veřejné sady (`dataset-verify`, `dataset-e2e`), videoscénáře (`video-run check`), evaluace jen na vyžádání s limitem ceny; dílčí úlohy dashboardu, souhrn (#103 D130–D135) |
| `testing-clean-server.md` | F8b | Testovací kolo na čisté Multipass VM: `scripts/multipass/test-round.sh` (instalace cestou nováčka, kolo, volitelně evaluace, výsledky na hostiteli), `dev-bootstrap.sh --with-testing` (#146 D1–D9) |
| `corpus-print-fidelity.md` | F3/F4 | Věrnost tisku korpusu: kódy položek a EAN na PDF, spisová značka bez popisku, jednoznačné položky dlouhého dokladu, build hlídá identifikátory očekávání v textu PDF (#103 D102–D105) |
| `eval-tests-fixtures.md` | F4 | Testy katalogu a prohlížeče evaluací nad vlastní fixturou — commit nového běhu do `tests/eval/` žádný test nerozbije (#103 D106) |
| `prompt-projection-coverage.md` | F4 | Prompt `czech_general` v4.9.0: ukázka dokladu pokrývá celou papírovou projekci (web, období plnění, EAN), test pokrytí ukázky proti `projection.jsonc` (#103 D107, D108) |
| `corpus-field-semantics.md` | F3/F4 | Význam sporných polí projekce v korpusu: platební reference podle pokynu dokladu, období dokladu z řádků, jednoznačné texty řádků 0402 a 0702, kontrola netištěných hodnot (#103 D110, D112, D113) |
| `prompt-field-rules.md` | F4 | Prompt `czech_general` v4.10.0: poznámka bez zákonných doložek DPH, platební reference a DUZP jen z dokladu, aritmeticky správná ukázka (#103 D109–D111) |
| `eval-final-definitions.md` | F3/F4 | Doladění sad: poznámka jako informativní uzel projekce (mimo shodu polí, `metricsVersion` 2), `taxId` jako národní daňové číslo + prompt v4.11.0, strážce kopií schválených snímků v sadách (#103 D114–D116) |
| `demo-dataset-phase2a-bank.md` | — | Demo sada „IT servis“, fáze 2a: sekce bankovních výpisů v sadě (exportér, seeder, účet kódem, partner a párování dopočítá aplikace), platby v příběhu, vyrovnání mezd a odvodů interním dokladem, eurový účet (#131 D16–D18, D21, D22) |
| `demo-dataset-economy.md` | — | Demo sada „IT servis“: ekonomika příběhu (zisk, podíl zahraničí, marže hardwaru), oprava přepočtu ceny položky na faktuře v EUR, převody EUR → CZK mezi vlastními účty, dodavatel v EUR (#131 D25–D28) |
| `dataset-pos-registers.md` | — | Datová sada: zapnutí doplňků (`addons`), sekce doplňků (`datasetSections`), platební terminály, kasy se skupinami a tlačítky; kód kasy (#224 D4) |
| `demo-dataset-prodejna.md` | — | Demo sada „Prodejna“: malý obchod se dvěma kasami, 40 položkami a čárovými kódy; druh příběhu `register` v generátoru, stránka s čárovými kódy k tisku (#224 D1–D3) |
| `dataset-e2e-pos.md` | — | Automatický průchod kasy v prohlížeči nad sadou „Prodejna“ s ověřením prodejek a deníku, součást testovacího kola (#224 D5) |
| `integration-tests-stale-expectations.md` | Dva integrační testy se zastaralým očekáváním: snímek kontraktu tisku Kontace bez `web` a ID datové schránky (#162), zaúčtování přiznání DPH s variabilním symbolem natvrdo podle DIČ jednoho zdroje dat (#167) |

## Drobné

| Task | Co řeší |
|------|---------|
| `add-reference.md` | Přidání `reference` (FK) + `displayPattern` do schema |
| `search-accent-insensitive.md` | Hledání bez ohledu na diakritiku — `SearchCondition`, `COLLATE utf8mb4_uca1400_ai_ci` (#18) |

---

## Konvence

### Hlavička se stavem

Každý task má hned za nadpisem H1 řádek:

```
**Stav:** hotovo
**Stav:** částečně — krátká poznámka, co zbývá
**Stav:** naplánováno — krátká poznámka
**Stav:** zrušeno — proč
```

Tento řádek je **zdroj pravdy**. Souhrnná tabulka na začátku tohoto
souboru se z něj generuje:

```bash
python3 scripts/tasks-index.py          # přegeneruje souhrn
python3 scripts/tasks-index.py --check  # jen ověří
```

`--check` běží v `pre-commit` hooku, takže se index nemůže rozejít
s hlavičkami. Rozejit se **může** hlavička s kódem — to žádný
skript neuhlídá. Proto: **poslední krok každé implementace je aktualizace
hlavičky tasku**, ve stejném commitu jako kód. Audit v srpnu 2026 našel osm
tasků, které tvrdily „k implementaci“ u věcí, co byly dávno v kódu.

### Pojmenování souborů

- **Fázové PRD:** `<oblast>-phase<N>[<sub>].md` (`mail-phase2a.md`,
  `edit-forms-phase3.md`)
- **Jednorázové úkoly:** popisný kebab-case (`form-builder-hardening.md`,
  `add-user.md`)
- Všechny v ASCII (žádná diakritika v názvech), aby šly snadno tab-completit

### Struktura PRD

Větší PRD typicky obsahují:

- **Status / Cíl fáze** — krátká věta, co tato fáze přidává
- **Návaznost** — odkazy na předchozí PRD a externí závislosti
- **Scope** — V rozsahu / Mimo rozsah, přesně vymezené
- **Datový model** — JSONC tabulky, FK, indexy
- **API / kontrakty** — endpointy, request/response, error paths
- **Task breakdown** — commitovatelné jednotky s akceptačními kritérii
- **Rozhodnutí k designu** — body s `✓ potvrzeno` po finalizaci

Menší tasky stačí jako jednostránkové prompty s nadpisem „Co je potřeba
udělat" a check-listem „Hotovo když".

### Citlivé údaje z reálných dat

Task fily (a jakékoli commitované soubory — docs, commit messages)
**nikdy nesmí obsahovat citlivé údaje z reálných dat** testovacích ani
produkčních prostředí: jména firem a osob, čísla dokladů/faktur, reálné
částky, e-mailové adresy, identifikátory zdrojů dat (DS ID, názvy DS)
ani přímé odkazy na konkrétní záznamy (id řádků). Tasky jsou trvalý
záznam v gitu (GitHub) a po dokončení se nemažou.

Diagnostické příklady **anonymizuj se zachováním poměrů** (např.
Σ řádků 1 000,05 → částka 1 000,00, zaokrouhlení −0,05) — vypovídací
hodnota pro implementaci zůstane, identifikace zdroje ne. Konkrétní
testovací případ (DS, id záznamu) si drž mimo repo (chat, lokální
poznámky).

### Automatická kontrola citlivých údajů

`pre-commit` hook spouští `scripts/check-sensitive.py`, který hlásí:

- **vzor ID datového zdroje** (`xxxx-xxxx-xxxx-xxxx`), pokud nevypadá syntetické
  (všechny čtyři skupiny z `DUMMY_GROUPS` — např. `test-test-test-test`)
- **vlastní termíny** ze souboru `.git/sensitive-terms` — jeden na řádek,
  `#` je komentář

`.git/sensitive-terms` **není v gitu** — právě proto do něj patří skutečné
názvy firem, datových zdrojů a dodavatelů. Kdyby byl commitovaný, vrátil
by ty názvy do veřejného repozitáře. Nový klon si ho musí vytvořit znovu —
bez něj se kontrola názvů přeskakuje a skript to oznámí.

Rozsah kontroly:

```bash
python3 scripts/check-sensitive.py        # staged soubory (hook)
python3 scripts/check-sensitive.py --all  # celý strom (audit)
```

Kontrola **nezachytí** názvy produktů, tarifů a předměty zpráv — ty nejdou
odlišit od obecných pojmů. Ty hlídej očima při psaní diagnostiky.

### Referencování externích repozitářů

Když task odkazuje na něco v jiném repu, používej prefix `<projekt>:cesta`,
kde `<projekt>` je `project_id` z mapy projektů níže:

- `mail_router:tasks/phase1.md`
- `shipard:docs/mail/api-contract.md` (zpětný odkaz z jiných repo tasků)

### Otevřené otázky

V `## Otevřené otázky` (nebo `## Rozhodnutí k designu`) sekci na konci
PRD. Po finalizaci přepsat na **`## Rozhodnutí k designu (potvrzená)`**
s `✓` na začátku každého bodu — ať příští čtenář ví, že to není
otevřené.

---

## Mapa projektů

| `project_id` v `remote-dev-bridge` | Repo | Role |
|------------------------------------|------|------|
| `shipard` | `shipard/shipard` | Hlavní aplikace (PHP backend + Svelte frontend) |
| `old_shipard` | `shipard/shipard-old` (soukromé) | Starý Shipard + migrační pipeline do nového |
| `dev_env` | `shipard/dev-env` (soukromé) | Přístupy a prostředí týmu (`docs/ai-workflow.md` §6) |
| `mail_router` | `shipard/mail-router` | Mail-router daemon (Python) |
| `shipard_app` | `shipard/shipard-app` | Nativní aplikace (Swift; macOS, iPadOS, iOS) — v `remote-dev-bridge` není, checkout je na Macu vývojáře |
| `ai_analyzer` | `shipard/ai-analyzer` | AI analyzer daemon (Python) — **zrušen** #85 D24 (2026-10-10), repozitář archivován |

Úplný seznam včetně testovacího serveru je v `dev-env.md` §3. Lokální
adresář checkoutu se může jmenovat jinak (`shpd`); `project_id` se řídí
touto tabulkou.

Tasky obvykle žijí v repu, kterého se týkají primárně. Cross-repo
změny dělej tak, že nejdřív stabilizuješ jeden repo (typicky `shipard`
jako „server"), pak proti němu vyvíjíš klienty.

---

## Když se vracíš po pauze

1. Najdi v **indexu podle oblastí** oblast, které se chceš věnovat
2. Poslední commitnutý PRD v dané oblasti napoví, kde práce skončila
   (kód je zdroj pravdy — task je momentka)
3. Čti `CLAUDE.md` v kořeni repa pro celkový architektonický přehled
4. Při startu nové fáze: nejdřív design diskuze (otevřené otázky), pak
   PRD, pak implementace
