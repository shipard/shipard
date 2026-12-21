# Pozvánka odkazem, historie pozvánek a pozvánka pod pojistkou pošty

**Stav:** hotovo — 2026-12-21 (#220 D1–D10; 4 commity); ověření 1–5 prošlo v prohlížeči na zdroji dat `4l3j-z` pod pojistkou `drop` (přijetí účtem poskytovatele proti místnímu hostingu), režimy přesměrování a vypnuté pojistky jen testy; nasazení vyžaduje `ds-upgrade` (nové sloupce `core_system_auth_tokens` a `core_mail_outbox`, texty a akce v konfiguraci)

> Task pro Claude Code (4 commity). Issue #220. Navazuje na hotové tasky
> `tasks/users-invite-identity.md`, `tasks/users-invite-confirm.md`
> a `tasks/conversion-outbound-safety.md` (#191 D32, D33).

## Problém

1. **Pozvánka ze zdroje dat s pojistkou pošty nedojde a správce to neví.**
   Zdroj dat v režimu převodu má výslednou pojistku `drop` (#191 D33),
   dev server pojistku serveru. Správce uživatele založí a aktivuje,
   klikne na **Poslat pozvánku**, aplikace hlásí „Pozvánka byla
   odeslána.“ — `POST /_users/{id}/invite` vrací `ok`, i když pojistka
   zprávu zahodila.
2. **Pozvánku nejde předat jinak než e-mailem.** Token je v DB jen jako
   SHA-256 a plaintext jde jen do mailu.
3. **Historie pozvánek není.** `AuthTokenService::issue()` předchozí
   nepoužité tokeny téhož účelu maže a `prune()` maže tokeny prošlé před
   víc než 30 dny. Správce nevidí, kdy a komu pozvánku poslal, jestli
   došla a jestli ji pozvaný přijal.
4. **Jednorázový odkaz leží ve frontě.** Odeslaná i zachycená pozvánka
   a obnova hesla zůstávají v `core_mail_outbox` s celým odkazem v těle,
   dokud frontu neuklidí provozovatel. Pozvánka platí 7 dní.

## Rozhodnutí

Potvrzená 2026-12-21 (#220):

- ✓ **D1** — pojistka pošty **bez výjimek**. Pozvánka ani jiná systémová
  pošta ji neobchází. Z převáděného zdroje dat poštu pouští jen sekce
  `mail.safety` zdroje dat (#191 D32, D33).
- ✓ **D2** — akce **Vytvořit odkaz pozvánky** v detailu uživatele. Vydá
  token pozvánky (stejný účel, TTL 7 dní, předchozí čekající nahradí),
  mail neposílá. URL ukáže **jednou** s tlačítkem Kopírovat
  a upozorněním, že kdo má odkaz, dostane účet. Dostupná vždy, ne jen při
  zapnuté pojistce. Pravidla jako u pozvánky e-mailem: aktivní,
  ne-systémový uživatel **s e-mailem** (e-mail zůstává povinný).
- ✓ **D3** — **Poslat pozvánku** zná výslednou pojistku zdroje dat.
  Předem upozorní, že pozvánka nedojde nebo půjde jinam. Výsledek říká,
  co se stalo (odesláno / přesměrováno / zachyceno / čeká ve frontě),
  a při zachycení odkáže na Vytvořit odkaz pozvánky.
- ✓ **D4** — tab **Pozvánky** v detailu uživatele: historie **bez URL**
  (kdy, kdo, kanál, doručení, platnost, stav). Akce **Zrušit pozvánku**.
  Tokeny pozvánek se nemažou, ale ruší. Plaintext se neukládá, ani
  šifrovaně — platné vstupy by byly v každé kopii a záloze DB; ztracený
  odkaz nahradí nová pozvánka.
- ✓ **D5** — tělo zpráv s jednorázovým odkazem (pozvánka, obnova hesla)
  po odeslání nebo zachycení pojistkou odkaz neobsahuje.

Potvrzená 2026-12-21 (#220), implementační kontrakty:

- ✓ **D6 — Pozvánky jsou akce záznamu.** Modul `core.system` deklaruje
  v `recordActions` tři akce nad `core_system_users`, všechny `admin`:
  `sendInvitation` (nahrazuje pevné id `invite` ve `Viewer.svelte`),
  `createInvitationLink` a `revokeInvitation`. Logika je v jedné službě
  jádra `Shipard\Core\Auth\Invitations`. Endpoint `POST /_users/{id}/invite`
  zůstává pro API, volá tutéž službu a odpověď nese výsledek doručení.
- ✓ **D7 — Kontrakt akcí záznamu (#172 D14) se rozšiřuje o dvě věci.**
  (a) `RecordActionResult` smí nést **obsah** — seznam bloků sdíleného
  obsahu (#194). S obsahem frontend výsledek ukáže v okně (zpráva jako
  `Notice` podle úrovně, pod ní bloky) místo oznámení. Obsah se nikdy
  neloguje. (b) `RecordActionContext::$baseUrl` — adresa zdroje dat
  z požadavku (`RequestBaseUrl`), vyplní ji endpoint při provedení;
  v detailu je `null`. Jádro akcí `Request` nezná, odkaz pozvánky
  ji potřebuje.
- ✓ **D8 — Doručení se zapisuje na token.** Pozvánka e-mailem jde do
  fronty s `origin_ref` **`auth:invitation:<id tokenu>`** — nový prefix,
  aby se se staršími řádky `auth:invite:<id uživatele>` nikdy nespletl.
  Posluchač výsledku transportu modulu `core.system`
  (`mailOutboxListeners`) zapíše na řádek tokenu stav doručení. Obnova
  hesla posluchače nemá.
- ✓ **D9 — D5 obecně ve frontě.** `OutboundMessage` dostane příznak
  jednorázového obsahu, fronta ho drží ve sloupci řádku. Při přechodu do
  `sent` (i přesměrováno a zachyceno) fronta tělo nahradí pevným textem
  a HTML smaže. `failed` tělo drží, `mail-outbox-retry` ho potřebuje.
  Příznak nastaví pozvánka i obnova hesla. Dosavadní řádky `auth:%`
  ve stavu `sent` vyčistí jednou `ds-upgrade`.
- ✓ **D10 — Evidence tokenů.** `issue()` předchozí čekající token téhož
  uživatele a účelu **zruší** (`revoked_at`, důvod `replaced`), nemaže.
  Zrušit pozvánku = důvod `revoked`. Všechny kontroly platnosti
  (`find`, `findById`, `consume`, `consumeById`) navíc vyžadují
  `revoked_at IS NULL`. Spálení zapíše způsob přijetí (`password` /
  `identity`). `prune()` maže jen tokeny obnovy hesla; tokeny pozvánek
  zůstávají jako evidence.

## Před implementací přečti

- `docs/auth.md` → Samoobsluha účtů (jednorázové tokeny D19, Pozvánka),
  Pozvánka s volbou způsobu přihlášení, Uživatel ↔ Osoba
- `docs/mail/outbound.md` → Pojistka odchozí pošty a Pojistka zdroje dat,
  Posluchač výsledku transportu, stavy fronty
- `docs/modules.md` → Pole `recordActions` (kontrakt akcí záznamu),
  `mailOutboxListeners`, sdílený obsah bloků (#194)
- `docs/rest-api.md` (řádek `/_users/{id}/invite`)
- `help/uzivatele.md`
- kód: `src/Core/Auth/AuthTokenService.php`,
  `src/Core/Auth/InviteIdentityLinker.php`,
  `src/Api/Controller/PasswordController.php` (`invite`, `reset`,
  `sendTokenMail`, `tokenUrl`, `findByToken`),
  `src/Api/RequestBaseUrl.php`,
  `src/Core/Mail/MailOutboxService.php` (`enqueue`, `attemptSend`,
  `recordSafety`, `notifyOrigin`), `src/Core/Mail/OutboundMessage.php`,
  `src/Core/Mail/MailSafetyConfig.php` (`forServer`, `forDataSource`,
  `allows`), `src/Core/Mail/MailSafetyResult.php`,
  `src/Core/Mail/OutboxOriginListener.php`, `src/Core/Mail/OutboxListeners.php`,
  `src/Core/RecordAction/` (`RecordActionResult`, `RecordActionContext`,
  `RecordActionDescriptor`), `src/Api/Controller/RecordActionController.php`,
  `modules/core/system/src/UsersViewer.php`,
  `modules/core/system/src/Actions/UnlinkIdentityAction.php` (vzor akce),
  `modules/core/system/module.jsonc`,
  `modules/core/system/config/viewerDetailLabels.jsonc`,
  `modules/core/system/tables/core_system_auth_tokens.jsonc`,
  `modules/core/mailOutbound/tables/core_mail_outbox.jsonc`,
  `modules/core/devices/src/DevicesViewer.php` (tab s obsahem `table`),
  `frontend/src/components/viewer/Viewer.svelte` (pevné id `invite`),
  `frontend/src/components/actions/ActionHost.svelte`,
  `frontend/src/components/viewer/RecordActionDialog.svelte`,
  `frontend/src/components/viewer/recordActionRequest.js`
  (`applyActionResult`), `frontend/src/components/content/ContentBlock.svelte`
  a `codeCopy.js` (blok `code` s `copy`), `frontend/src/api/security.js`

## 1. Evidence pozvánek a služba `Invitations` (D8, D10, D6 část služby)

**Schéma `core_system_auth_tokens`** (nové sloupce, všechny nullable;
typ podle konvence sousedních sloupců):

| Sloupec | Význam |
|---|---|
| `created_by` | kdo token vydal (uživatel; `NULL` = systém nebo zapomenuté heslo) |
| `channel` | jen pozvánka: `email` / `link` |
| `delivery` | jen pozvánka e-mailem: `queued` / `sent` / `redirected` / `dropped` / `failed` |
| `delivery_at` | čas posledního zápisu `delivery` |
| `used_via` | jak byl token spálen: `password` / `identity` |
| `revoked_at`, `revoked_by`, `revoke_reason` | zrušení: `replaced` (nový token) / `revoked` (Zrušit pozvánku) |

Tabulka je `keepOnReset` — ověř, že zůstává.

**`AuthTokenService`** (D10):
- `issue(userId, purpose, ttl, createdBy, channel)` — čekající tokeny
  téhož uživatele a účelu (`used_at IS NULL AND revoked_at IS NULL`)
  zruší s důvodem `replaced` místo smazání. Vrací plaintext **a id**
  řádku (id potřebuje `origin_ref`, D8) — tvar návratu zvol tak, aby
  plaintext nikde nezůstal déle, než je nutné.
- `find`, `findById`, `consume`, `consumeById`: podmínka navíc
  `revoked_at IS NULL`. `consume` / `consumeById` dostanou způsob
  přijetí a zapíší `used_via` ve stejném `UPDATE`.
- `revoke(userId, purpose, by)` — zruší čekající token (`revoked`),
  vrací, jestli nějaký byl.
- `prune()` maže jen `password_reset`.
- Volající: `PasswordController::reset()` → `password`,
  `InviteIdentityLinker::link()` → `identity`.

**Služba `Shipard\Core\Auth\Invitations`** — jediné místo logiky
pozvánek; používají ji akce (část 4) i endpoint:
- `send(userId, createdBy, baseUrl): InvitationDelivery` — kontroly
  (aktivní, ne-systémový, s e-mailem — dnešní chyby endpointu),
  `issue(…, channel: email)`, `delivery = queued`, šablona pozvánky
  (přesun z `PasswordController::sendTokenMail`), zpráva s `origin_ref`
  `auth:invitation:<id tokenu>` a příznakem jednorázového obsahu (D9),
  `enqueueAndSend()`. Výsledek doručení přečte z řádku tokenu po
  synchronním pokusu (zapsal ho posluchač). Chybějící `mail.defaultFrom`
  dál = výjimka → `MAIL_NOT_CONFIGURED`.
- `createLink(userId, createdBy, baseUrl): {url, expires}` — tytéž
  kontroly, `issue(…, channel: link)`, mail neposílá.
- `revoke(userId, by): bool`, `pending(userId)` (čekající platná
  pozvánka, pro `available()`), `history(userId)` (řádky pro tab, bez
  `token_hash`).
- `safetyFor(email, serverConfig, dsConfig)` — výsledná pojistka zdroje
  dat (`MailSafetyConfig::forServer()` → `forDataSource()`) a co udělá
  s touto adresou: nic / přesměruje (s cílem) / zachytí. U `allowlist`
  rozhoduje `allows()` a `redirectTo`.
- Adresu odkazu skládá jedna funkce pro pozvánku i obnovu hesla
  (dnešní `tokenUrl`) z `baseUrl` — ne z `Request`.

**Posluchač doručení** (D8) — `modules/core/system/src/…`, deklarace
`mailOutboxListeners` s prefixem `auth:invitation:` v `module.jsonc`:
- `sent` + pojistka nezasáhla → `sent`; `redirected` → `redirected`;
  `dropped` → `dropped`; `failed` → `failed`; `requeued` → `queued`.
- Řádek tokenu podle id z `origin_ref`, jen účel `invite`; neznámé id
  nebo jiný účel = nic (žádná výjimka).

**Endpoint `POST /_users/{id}/invite`** (D6) — tenký obal nad
`Invitations::send()`. Odpověď `{status: "ok", delivery}`. Chybové kódy
beze změny.

Testy:
- `AuthTokenServiceTest`: `issue` ruší místo mazání (`replaced`),
  zrušený token neprojde `find` / `findById` / `consume` /
  `consumeById`, `used_via`, `revoke`, `prune` nechá pozvánky.
- `InvitationsTest`: kontroly uživatele, `send` zapíše kanál a doručení
  podle pojistky (`off`, `redirect`, `allowlist` povolená i nepovolená
  adresa, `drop`), `origin_ref` s id tokenu, `createLink` mail
  nevytvoří a vrátí URL s `auth_action=invite` (adresování cestou
  i doménou), `history` bez hashe.
- Posluchač: mapování stavů, cizí prefix a neznámé id.
- `PasswordControllerTest`: invite odpověď s `delivery`, reset zapíše
  `password`. `InviteIdentityLinkerTest`: `identity`.

Commit: `feat(auth): evidence pozvánek — rušení tokenů, doručení a způsob přijetí (#220 D8, D10)`

## 2. Jednorázový obsah zprávy ve frontě (D5, D9)

- `OutboundMessage`: nepovinný příznak (např. `transientBody`, výchozí
  `false`). `core_mail_outbox`: nový sloupec příznaku.
- `MailOutboxService::attemptSend()`: při zápisu `sent` (včetně
  zachycení pojistkou) u řádku s příznakem nahradí `body_text` pevným
  textem (anglicky, např. `[one-time link removed after sending]`)
  a `body_html` nastaví na `NULL` — ve stejném `UPDATE` jako stav.
  `failed` a další pokus tělo drží.
- `PasswordController` (obnova hesla) a `Invitations::send()` příznak
  nastaví.
- **Dosavadní řádky**: `ds-upgrade` jednou vyčistí řádky `origin_ref
  LIKE 'auth:%'` ve stavu `sent` stejným pravidlem. Krok musí běžet i pod
  `skipProvisioning` a v režimu převodu (údržba existujících dat).
  Najdi vzor takového kroku; když žádný není, napiš to do odchylek
  a navrhni místo. Idempotentní, výpis `[FILL]` / `[INFO]` jen když se
  něco změnilo.
- `docs/mail/outbound.md`: příznak, co se po odeslání stane s tělem
  a proč.

Testy (`MailOutboxServiceTest`): po `sent` je tělo nahrazené, HTML
`NULL`; po zachycení pojistkou totéž; po selhání tělo zůstává a druhý
pokus ho má; zpráva bez příznaku beze změny. Krok `ds-upgrade` na
fixturách (vyčistí jen `auth:%` ve stavu `sent`, druhý běh nic).

Commit: `feat(mail): jednorázový obsah zprávy se po odeslání z fronty odstraní (#220 D5, D9)`

## 3. Kontrakt akcí záznamu — obsah výsledku a adresa zdroje dat (D7)

- `RecordActionResult`: nepovinný seznam bloků obsahu (`withContent()`
  nebo pojmenovaný argument). Bloky validuj stejně, jako je validuje
  sdílený obsah (#194) — neplatný blok je výjimka v akci, ne tichý
  zahozený obsah. `toArray()` přidá `content` jen když je.
- `RecordActionController`: loguje dál jen úroveň (ověř, že obsah ani
  zpráva do logu nejdou).
- `RecordActionContext`: `?string $baseUrl = null` (poslední argument).
  `RecordActionController` ho vyplní z `RequestBaseUrl` při provedení.
  `TableViewer` a `PageContext` ho nevyplňují — `available()`
  a `describe()` na něm nesmí záviset.
- Frontend: `applyActionResult` (a všechna místa, která ho volají —
  `ActionHost`, dialog akce) — s `content` neukáže oznámení, ale okno
  výsledku: titulek = popisek akce, zpráva jako `Notice` podle úrovně,
  bloky přes `ContentBlock` (blok `code` s `copy` má tlačítko
  Kopírovat), tlačítko Zavřít. Obnova pohledu a stavového řádku
  beze změny. Obsah se drží jen v okně — po zavření zmizí, do žádného
  store ani `localStorage` nejde.
- `docs/modules.md` (Pole `recordActions`): obsah výsledku, `baseUrl`.

Testy: `RecordActionResultTest` (obsah, neplatný blok), test
kontroleru (`content` v odpovědi, `baseUrl` v kontextu při adresování
cestou i doménou, log bez obsahu), JS test `applyActionResult` (s obsahem
okno místo oznámení, bez obsahu beze změny).

Commit: `feat(core): výsledek akce záznamu s obsahem a adresa zdroje dat v kontextu (#220 D7)`

## 4. Akce pozvánek a tab Pozvánky (D2, D3, D4, D6)

**Akce** (`modules/core/system/src/Actions/`, deklarace v `module.jsonc`,
`admin: true`, pořadí před `unlinkIdentity`):

- `sendInvitation` — **Poslat pozvánku**. `available()`: aktivní,
  ne-systémový, s e-mailem (dnešní pravidlo `UsersViewer::detailActions`).
  `describe()`: když pojistka s adresou uživatele něco udělá
  (`Invitations::safetyFor`), potvrzení s textem — zachycení:
  „Pojistka pošty na tomto zdroji dat poštu zadržuje. Pozvánka
  uživateli nedorazí. Odkaz můžete vytvořit akcí Vytvořit odkaz
  pozvánky a předat ho jinak.“; přesměrování: „Pojistka pošty pozvánku
  přesměruje na {adresa}.“ Bez zásahu pojistky bez potvrzení (jako dnes).
  `execute()`: `Invitations::send()`, výsledek podle doručení —
  `sent` success „Pozvánka byla odeslána na {e-mail}.“, `redirected`
  info „Pojistka pošty pozvánku přesměrovala na {adresa}.“, `dropped`
  warning „Pojistka pošty pozvánku zachytila, uživateli nedorazí.
  Použijte Vytvořit odkaz pozvánky.“, `queued` info „Pozvánka čeká ve
  frontě odchozí pošty.“
- `createInvitationLink` — **Vytvořit odkaz pozvánky**. Stejné
  `available()`. `describe()`: potvrzení „Vytvoří se nový odkaz
  pozvánky; předchozí čekající pozvánka přestane platit.“ `execute()`:
  `Invitations::createLink()` s `$context->baseUrl` (bez něj chyba
  serveru, ne odkaz bez adresy), výsledek success s obsahem: blok
  `code` s URL a `copy: true`, pod ním `hint`/`notice`: „Odkaz platí do
  {datum} a jde použít jednou. Kdo ho má, získá přístup k účtu — pošlete
  ho jen uživateli. Odkaz se už nikde znovu nezobrazí.“
- `revokeInvitation` — **Zrušit pozvánku**, varianta `danger`.
  `available()`: uživatel má čekající platnou pozvánku
  (`Invitations::pending`). Potvrzení „Pozvánka přestane platit. Odkaz
  z e-mailu ani předaný odkaz už nepůjde použít.“ `execute()`:
  `revoke`; nic čekajícího (mezitím přijatá) = chyba formuláře.

**`Viewer.svelte`**: odstraň pevné id `invite` a jeho texty
(`viewer.detail.inviteSent`, `inviteFailed`); `inviteUser` ze
`security.js`, když ho už nic nevolá. `UsersViewer::detailActions()`
vrací prázdno (akce přijdou z `recordActions`) — ověř, že detail akce
z obou zdrojů skládá a pořadí sedí.

**Tab Pozvánky** (`UsersViewer::detailTabs`, druhý tab za Přehledem,
id `invitations`), obsah `table` z `Invitations::history()`, nejnovější
nahoře:

| Sloupec | Hodnota |
|---|---|
| Vytvořeno | datum a čas |
| Vytvořil | celé jméno uživatele z `created_by`; bez něj „—“ |
| Kanál | E-mail / Odkaz; starší řádky bez kanálu „—“ |
| Doručení | Odesláno / Přesměrováno / Zachyceno pojistkou / Ve frontě / Selhalo; u odkazu „—“ |
| Platí do | datum a čas `expires` |
| Stav | Čeká / Přijata — heslem / Přijata — účtem poskytovatele / Přijata (starší řádek bez `used_via`) / Prošlá / Nahrazená / Zrušená |

Stav se odvozuje: `used_at` → přijata; `revoked_at` → podle důvodu;
`expires` v minulosti → prošlá; jinak čeká. Bez pozvánek prázdný stav
„Uživatel zatím nedostal žádnou pozvánku.“ Tab je i u neaktivního
uživatele (historie). Texty v `core.system.viewerDetailLabels` cs + en.

Testy: akce (`available` podle stavu uživatele a čekající pozvánky,
`describe` s potvrzením pojistky jen když zasahuje, `execute` výsledky
všech doručení, odkaz v obsahu výsledku, zrušení), `UsersViewer` tab
(stavy včetně starších řádků bez nových sloupců, prázdný stav),
kontraktní testy akcí a detailu, `npm run check:i18n`.

Commit: `feat(users): pozvánka odkazem, pozvánka pod pojistkou pošty a tab Pozvánky (#220 D2–D4, D6)`

## 5. Dokumentace a nápověda

Do commitů 1–4 podle obsahu, nebo samostatně:
- `docs/auth.md`: tokeny (rušení, `used_via`, `prune` jen obnova hesla),
  Pozvánka (akce, služba `Invitations`, odkaz, doručení, `origin_ref`),
  tabulka Soubory.
- `docs/mail/outbound.md`: jednorázový obsah (část 2), poznámka
  u pojistky zdroje dat, že pozvánku pod pojistkou předá odkaz (D1).
- `docs/modules.md`: kontrakt akcí (část 3).
- `docs/rest-api.md`: odpověď `/_users/{id}/invite`.
- `help/uzivatele.md`: Poslat pozvánku s hláškami pojistky, Vytvořit
  odkaz pozvánky (kdy ho použít, odkaz se ukáže jen jednou), tab
  Pozvánky a stavy, Zrušit pozvánku; opravit větu „Aplikace potvrdí
  hláškou „Pozvánka byla odeslána.““; klíčová slova (odkaz pozvánky,
  pozvánka nedorazila, pojistka pošty, zrušit pozvánku).
  `python3 scripts/help-index.py`.
- `CLAUDE.md` jen pokud se mění řádek tabulky dokumentace.
- Stav tasku, `python3 scripts/tasks-index.py`.

## Ověření

Na dev zdroji dat třídy `free` (dev server má pojistku serveru `drop`,
pravidlo 1 — pozvánka e-mailem se tam vždy zachytí):

1. Poslat pozvánku → potvrzení o zadržení → výsledek warning; tab
   Pozvánky: E-mail, Zachyceno pojistkou, Čeká. Řádek fronty má
   `safety_action = dropped` a tělo bez odkazu.
2. Vytvořit odkaz pozvánky → okno s URL a Kopírovat; tab: předchozí
   pozvánka Nahrazená, nová Odkaz / Čeká. Odkaz v anonymním okně →
   stránka pozvánky s pozvaným → heslo → tab: Přijata — heslem.
3. Nový odkaz → Zrušit pozvánku → odkaz hlásí neplatnou pozvánku;
   tab: Zrušená.
4. Přijetí účtem poskytovatele (mock jako v `users-invite-confirm.md`)
   → Přijata — účtem poskytovatele.
5. `ds-upgrade` vyčistí dosavadní řádky `auth:%` ve frontě, druhý běh
   nic. Obnova hesla (zapomenuté heslo) → řádek fronty bez odkazu.
6. Přesměrování (`redirect`) a odeslání (`off`) jdou na dev serveru jen
   testy — skutečný `server.json` se kvůli zkoušce nemění.

## Hotovo když

- [x] tokeny se ruší místo mazání, kontroly platnosti znají zrušení, `used_via`, pozvánky přežijí `prune`
- [x] služba `Invitations`, posluchač doručení s `auth:invitation:<id>`, endpoint vrací `delivery`
- [x] jednorázový obsah zprávy ve frontě, vyčištění dosavadních řádků v `ds-upgrade`
- [x] výsledek akce záznamu s obsahem v okně, `baseUrl` v kontextu
- [x] akce Poslat pozvánku / Vytvořit odkaz pozvánky / Zrušit pozvánku, pevné id `invite` pryč, tab Pozvánky
- [x] `docs/auth.md`, `docs/mail/outbound.md`, `docs/modules.md`, `docs/rest-api.md`, nápověda, stav tasku, `tasks-index.py`, `help-index.py`
- [x] cílené testy, pak `vendor/bin/phpunit`, `npm test`, `npm run check:i18n`, `npm run build`
- [x] ověření 1–5 na dev zdroji dat `free`

## Odchylky při implementaci

Commit 1:

- `AuthTokenService::issue()` vrací objekt `IssuedToken` (id, plaintext,
  konec platnosti). Služba má navíc `pending()`, `history()`,
  `recordDelivery()` a `deliveryOf()` — do tabulky tokenů tak zapisuje
  a čte ji jediná třída; `Invitations` je volá s účelem `invite`.
- `Invitations::send()` vydá token a zařadí zprávu v jedné transakci
  a pošle ji až po ní — nová metoda `MailOutboxService::sendNow()` (druhá
  půlka `enqueueAndSend()`). Chybějící `mail.defaultFrom` tak nezruší
  předchozí pozvánku ani nenechá v evidenci řádek „čeká ve frontě“.
- `safetyFor()` nerozhoduje vlastní podmínkou, ale tou samou
  `MailSafetyGuard::apply()`, která zprávu zpracuje ve frontě.
- Posluchač pozvánek má i zdroj dat hostingu (`core.system` je všude),
  fronta tam už není bez posluchačů.

Commit 2:

- Úklid dosavadních řádků je **provisioner modulu** `core.mailOutbound`
  (vzor `JobsProvisioner` doplňku importu) — běží s každým `ds-upgrade`
  i pod `skipProvisioning` a v režimu převodu. Výpis je proto tvar
  provisionerů `[CREATE] … — created: N, existing: 0`, ne `[FILL]` /
  `[INFO]`; bez změny se nevypíše nic.
- Úklid navíc **označí příznakem neodeslané** zprávy `auth:…` (čekající
  na další pokus, `failed`) — tělo drží a přijdou o něj, až odejdou.
- Pravidlo (text náhrady, sloupce, úklid) je v jedné třídě
  `Core\Mail\TransientBody`.

Commit 3:

- Blok `actions` výsledek akce odmítá (výjimka jako u bloku mimo
  kontrakt) — výsledek další akci nespouští a okno výsledku bloky kreslí
  jen ke čtení.
- `RecordActionController` dostává příznak adresování cestou novým
  posledním argumentem konstruktoru; kontext nese `baseUrl` po celý
  průchod endpointem (i pro `available()` a `describe()` volané v něm) —
  `null` zůstává v detailu vieweru a na stránce modulu.
- Čisté složení okna je `actionResultWindow()` vedle `applyActionResult()`;
  ta dostává akci třetím argumentem (titulek okna).

Commit 4:

- Tab Pozvánky čte historii přímo z `AuthTokenService::history()`, ne přes
  `Invitations::history()` — viewer nemá konfiguraci serveru, kterou
  služba pozvánek potřebuje jen pro poštu.
- Tři akce mají společný základ `Actions\InvitationAction` (podmínka „jde
  pozvat“, služba, texty, převod `InvitationException` na chybu
  formuláře). Konstruktor bere nepovinnou továrnu služby — testy jí
  podstrčí frontu pošty, deklarace v `module.jsonc` argument nedává.
- Poslat pozvánku bez nastaveného odesílatele (`mail.defaultFrom`) končí
  chybou formuláře s radou vytvořit odkaz, ne chybou serveru.
- Výsledek Vytvořit odkaz pozvánky má zprávu „Odkaz pozvánky je
  vytvořený.“ a upozornění o platnosti jako blok `notice` (tón `warning`),
  ne `hint`.
- Testovací fronta pošty `InvitationQueue` je sdílená fixtura
  (`tests/Fixtures/Core/Auth/`) pro testy služby i akcí.

## Mimo rozsah

- Výjimka z pojistky pro systémovou poštu (D1).
- Uložení nebo opakované zobrazení URL pozvánky (D4).
- Pozvánka uživateli bez e-mailu.
- Zapínání `autoLinkEmail` na zdrojích dat z hostingu (záměrně `false`,
  U2 — #220).
- Cíl přesměrování v historii pozvánky (zůstává jen ve frontě).
- Hromadné pozvánky.
