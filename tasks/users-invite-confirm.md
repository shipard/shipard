# Pozvánka: koho zve, potvrzení připojení účtu a přednost před přihlášením v prohlížeči

**Stav:** hotovo — 2026-12-16 (#44 D17–D19; 3 commity); všechny scénáře ověřené v prohlížeči proti mock poskytovateli, proti skutečnému hostingu s tichým SSO zatím ne

> Task pro Claude Code (3 commity). Issue #44, nálezy z ručního ověření
> na testovacím hostingu 2026-12-16. Navazuje na hotové tasky
> `tasks/users-invite-identity.md`, `tasks/hosting-ds-users-mirror.md`
> a `tasks/users-invite-identity-hardening.md`.

## Problém

1. **Připojí se cizí účet a nikdo si toho nevšimne.** Při volbě
   poskytovatele v pozvánce se připojí účet, který je u poskytovatele
   v prohlížeči právě přihlášený. U hostingu to proběhne tichým SSO bez
   jediné otázky. Typicky: správce zkouší pozvánku kolegy u sebe, nebo
   sdílený počítač. Pozvaný pak má ve zdroji dat připojený účet jiného
   člověka a ten se do zdroje dat přihlašuje jako on. Shodu e-mailů
   vynucovat nejde, D2 záměrně dovoluje jiný e-mail.
2. **Stránka pozvánky neví, komu pozvánka patří, a neplatný odkaz pozná
   až po odeslání.** Použitý, prošlý nebo nahrazený odkaz ukáže formulář
   hesla i tlačítka poskytovatelů. Hláška „Odkaz je neplatný nebo
   vypršel.“ přijde až po odeslání. Na stránce chybí jméno a uživatelské
   jméno, které e-mail pozvánky uvádí. Stejně se chová stránka
   zapomenutého hesla (`set-password`).
3. **Pozvánka a hlášky se ztratí, když je v prohlížeči přihlášený jiný
   uživatel téhož zdroje dat.** Ruční test: účet A je připojený k U1, U2
   dostane pozvánku a v prohlížeči, kde test U1 proběhl, se zvolí účet A.
   Hláška „Tento účet je už připojený k jinému uživateli…“ se neukáže,
   prohlížeč skončí přihlášený jako U1 a pozvánka zůstane nepoužitá.
   Pravděpodobné příčiny v kódu, obě je potřeba opravit:
   - `App.svelte` zkouší `authStore.isAuthenticated` **před**
     `authAction`. S relací v `localStorage` se stránka pozvánky vůbec
     neukáže a otevře se aplikace dosavadního uživatele.
   - `?login_error=…` čte jen `LoginScreen` (`loginNotice`). S platnou
     relací se login obrazovka nevykreslí a chyba z callbacku se ztratí.

   Nejdřív to zreprodukuj (jedna relace U1 v `localStorage`, pozvánka U2,
   účet poskytovatele připojený k U1) a zapiš, která cesta to byla.

## Rozhodnutí (potvrzená 2026-12-16, #44)

- ✓ **D17** — připojení účtu pozvánkou **vždy potvrzuje uživatel**.
  Po návratu od poskytovatele zdroj dat účet nepřipojí hned. Ukáže, který
  účet poskytovatele (jméno, e-mail) se připojí ke kterému uživateli
  (celé jméno, přihlašovací jméno) a v jakém zdroji dat. Tlačítka jsou
  **Připojit** a **Zrušit**. Když e-mail účtu chybí nebo se liší od
  e-mailu pozvaného uživatele, je nad tlačítky výrazné varování. Bez
  potvrzení se nic nepřipojí a token pozvánky se nespálí. Platí pro
  všechny poskytovatele.
- ✓ **D18** — stránka pozvánky i stránka nastavení hesla ověří token
  **při otevření**, bez spotřebování. Platný token ukáže, pro koho
  stránka je (celé jméno a přihlašovací jméno, jako e-mail pozvánky).
  Neplatný token ukáže rovnou hlášku bez formuláře a bez tlačítek.
- ✓ **D19** —
  stránka s tokenem a potvrzení připojení mají **přednost před relací
  v prohlížeči**. Je-li přihlášený jiný uživatel téhož zdroje dat,
  stránka to napíše („V tomto prohlížeči jste přihlášeni jako …“).
  Dokončení pozvánky jeho relaci ukončí (odhlášení na serveru i lokálně).
  Je-li přihlášený právě pozvaný uživatel (přidává si druhý způsob),
  žádná poznámka ani odhlášení. Chyby z callbacku připojení se ukážou
  vždy, ne jen na login obrazovce.

## Před implementací přečti

- `docs/auth.md` → Pozvánka s volbou způsobu přihlášení, OIDC flow,
  vazba na prohlížeč (D15), chybové kódy, Frontend
- `help/uzivatele.md`
- kód: `src/Api/Controller/OidcController.php` (`linkStart`,
  `completeCallback`, `linkCookie`, `browserMatches`, `redirectError`),
  `src/Core/Auth/InviteIdentityLinker.php`,
  `src/Core/Auth/AuthTokenService.php` (`find`, `validate`),
  `src/Api/Controller/PasswordController.php`,
  `src/Core/Auth/OidcIdentity.php`,
  `modules/core/system/tables/core_system_auth_transactions.jsonc`,
  `src/Api/Middleware/AuthMiddleware.php` (`EXEMPT`) a limit požadavků
  přihlášení (`RateLimitMiddleware`),
  `frontend/src/main.js`, `frontend/src/App.svelte`,
  `frontend/src/components/auth/SetPasswordScreen.svelte`,
  `frontend/src/api/authActions.js` (`tokenScreenContent`),
  `frontend/src/api/oidc.js`, `frontend/src/stores/loginNotice.svelte.js`,
  šablona e-mailu pozvánky (co uvádí o pozvaném)

## 1. Token ověřený při otevření a přednost před relací (D18, D19)

- **Endpoint** `POST /_auth/token-info` `{token}`. Token jde v těle, ne
  v URL. Výjimka v `AuthMiddleware::EXEMPT` (řádek, výčet
  v `AuthMiddlewareTest`, tabulka v `docs/auth.md`), bucket přihlášení
  v limitu požadavků, povolený v `ReadOnlyPolicy` jako `password/reset`.
  Token **nespotřebuje** (`AuthTokenService::find()` s účely pozvánky
  a resetu). Platný token vrací
  `{kind: "invite"|"setPassword", user: {fullName, login}, dataSource:
  {name}}`. Neplatný, použitý, prošlý a nahrazený token stejně jako
  neaktivní a systémový uživatel vrací chybu `INVALID_TOKEN`, tutéž
  jako `password/reset`. E-mail ani id uživatele odpověď nenese.
- **Frontend**: `SetPasswordScreen` zavolá `token-info` po připojení.
  Do odpovědi ukazuje stav načítání bez formuláře. Platný token: pod
  nadpisem řádek „Pozvánka pro <celé jméno> (<přihlašovací jméno>)“,
  u nastavení hesla „Nastavení hesla pro …“. Neplatný: rovnou hláška
  `setPassword.invalidToken`, bez formuláře a tlačítek. Chyba sítě:
  obecná chyba s možností zkusit znovu. Formulář dál zvládá
  `INVALID_TOKEN` při odeslání (token mezitím použitý jinde).
- **Přednost před relací (D19)**: v `App.svelte` jde větev `authAction`
  (a obrazovka potvrzení z části 2) **před** `authStore.isAuthenticated`.
  `token-info` vrací `login` pozvaného a frontend ho porovná s loginem
  přihlášeného uživatele (z `authStore`; ověř, co store o uživateli drží).
  Jiný uživatel = poznámka „V tomto prohlížeči jste přihlášeni jako
  <celé jméno>. Dokončením se odhlásíte.“ Po úspěšném nastavení hesla
  frontend nejdřív ukončí dosavadní relaci (stávající odhlášení, server
  i `localStorage`) a pak ukáže login obrazovku s dosavadní zprávou
  o úspěchu. Tentýž uživatel = beze změny chování.
- **Chyba z callbacku při platné relaci**: `?login_error=…` se
  s relací ukáže globální hláškou (`noticeStore` / `GlobalToast`) místo
  tichého zahození. Chyby připojení pozvánkou ale jdou vlastní cestou
  (část 2).
- Texty cs + en, `npm run check:i18n`.

Testy:
- PHP (`PasswordControllerTest` nebo nový `TokenInfoTest`): platná
  pozvánka a reset, použitý, prošlý, nahrazený token, neaktivní uživatel
  = `INVALID_TOKEN`; po `token-info` jde token pořád použít; odpověď
  nenese e-mail.
- Výjimka: výčet v `AuthMiddlewareTest`.
- JS (čisté funkce): výběr obrazovky podle `authAction`, potvrzení
  a relace (vytáhni ho z `App.svelte` do funkce, je-li to potřeba
  k testu) a obsah poznámky o jiném přihlášeném uživateli.

Commit: `feat(auth): pozvánka ukáže pozvaného a ověří odkaz při otevření (#44 D18, D19)`

## 2. Potvrzení připojení účtu (D17)

**Tok:**
`link-start` → poskytovatel → callback (účet **nepřipojí**, uloží ho do
transakce) → `?link_confirm=<kód>` → obrazovka potvrzení → Připojit →
`InviteIdentityLinker::link()` (token se spálí, vznikne identita
a relace) → aplikace.

- **Transakce** (`core_system_auth_transactions`): nové sloupce pro
  čekající účet. Výměna kódu je hotová, uloží se jen ověřená identita:
  issuer, subject, e-mail, `emailVerified`, jméno, ideálně jeden sloupec
  JSON. K tomu jednorázový kód potvrzení (32 B, stejně jako
  `handoff_code`). Lhůta potvrzení je 10 minut od callbacku a
  přepisuje `expires`. Tokeny poskytovatele se neukládají.
- **Callback u transakce s `link_token_id`** (po kontrole D15 a výměně
  kódu):
  - Předběžná kontrola bez zápisu: token pozvánky je pořád platný
    (`find`) a identita (issuer, subject) nepatří jinému uživateli. Když
    neprojde, nic neukládej a přesměruj s chybou (viz níže).
  - Když projde, ulož čekající identitu a kód. Cookie `shpd_oidc_link`
    **nemaž**, potvrzení ji potřebuje. Pak přesměruj na
    `?link_confirm=<kód>`.
  - Bez `link_token_id` je callback beze změny.
- **Endpointy pod cestou callbacku**, aby je cookie D15 (Path = cesta
  callbacku) dostala, např. `POST …/_auth/oidc/callback/pending`,
  `…/callback/confirm` a `…/callback/cancel`, všechny s `{code}` v těle.
  Jsou ve výjimkách přihlášení (výčet, test, `docs/auth.md`), v bucketu
  přihlášení a berou jen `application/json` (jako `link-start`). Každý
  nejdřív ověří: kód existuje, transakce neprošla a čeká na potvrzení,
  shodná cookie (`browserMatches`). Jinak vrací `oidc_link_browser_mismatch`
  nebo `oidc_invalid_state`.
  - `pending` → `{account: {provider: <popisek>, name, email},
    user: {fullName, login, email}, dataSource: {name}, emailMismatch:
    bool}`. `emailMismatch` = e-mail účtu chybí, nebo se po `trim`
    a převodu na malá písmena liší od e-mailu uživatele. E-mail
    uživatele tu smí být, je na stránce potřeba k varování a token
    holder ho zná z pozvánky.
  - `confirm` → `InviteIdentityLinker::link()` s uloženou identitou
    (stávající transakce a pravidla, chyby `oidc_invite_invalid`
    a `oidc_identity_taken` beze změny) → relace → odpověď
    `{handoffCode}` nebo rovnou tělo jako `exchange`. Vyber to, co líp
    sedí na stávající frontend (`exchangeOidc`). Kód potvrzení se tím
    spálí, transakce už nejde potvrdit znovu, cookie se smaže.
  - `cancel` → čekající identitu a kód smaže, cookie smaže. Pozvánka
    platí dál, nic se nezapíše do evidence událostí.
- **Chyby připojení pozvánkou** (callback i potvrzení) nejdou na login
  obrazovku. Callback přesměruje s `?invite_error=<kód>` (nový parametr,
  `parseOidcRedirect`). Frontend je ukáže na obrazovce pozvánky ve stavu
  chyby, nezávisle na relaci (D19): text chyby, rada „Otevřete pozvánku
  znovu z e-mailu“ a tlačítko do aplikace nebo na přihlášení podle toho,
  jestli relace je. Kódy `oidc_identity_taken`, `oidc_invite_invalid`,
  `oidc_link_browser_mismatch` a ostatní chyby poskytovatele.
- **Obrazovka potvrzení** (`LinkConfirmScreen.svelte` nebo stav
  `SetPasswordScreen`, ale bez kopírování layoutu):
  - Nadpis „Připojit účet“.
  - Blok účtu poskytovatele: popisek poskytovatele, jméno, e-mail
    (chybí-li, „bez e-mailu“).
  - Věta „bude připojen k uživateli <celé jméno> (<přihlašovací jméno>)
    ve zdroji dat <název>“.
  - Při `emailMismatch` `Notice` tónu warning: e-mail účtu se liší od
    e-mailu, na který přišla pozvánka (<e-mail>). Když to není váš účet,
    klikněte na Zrušit, u poskytovatele se odhlaste (nebo použijte
    anonymní okno) a pozvánku otevřete znovu.
  - Tlačítka **Připojit** (primary) a **Zrušit** (secondary).
  - Při D19 poznámka o jiném přihlášeném uživateli. Po Připojit se jeho
    relace nejdřív ukončí.
  - Po Zrušit: „Připojení zrušeno. Pozvánku můžete otevřít znovu
    z e-mailu.“
  - `?link_confirm=` čte `main.js` stejně jako ostatní větve: kód do
    in-memory store a URL hned vyčistit.
- Evidence událostí identit beze změny (připojení zapíše `linked` až
  při potvrzení).

Testy (`OidcControllerTest`):
- Callback s pozvánkou nic nepřipojí ani nespálí a uloží čekající
  identitu a kód. Cookie zůstane. Přesměruje na `link_confirm`.
- Předběžná kontrola: identita jiného uživatele a neplatný token
  přesměrují na `invite_error`, nic neuloží.
- `pending` vrací data, `emailMismatch` pro shodný (i jinou velikostí
  písmen), jiný a chybějící e-mail.
- `confirm` připojí, spálí token, vytvoří relaci. Druhý `confirm` se
  stejným kódem = chyba. Bez cookie nebo s jinou cookie = mismatch a nic
  se nestane. Po lhůtě = `oidc_invalid_state`.
- `cancel` smaže čekající stav, token platí dál.
- Souběh: mezi callbackem a potvrzením si účet připojí jiný uživatel =
  `oidc_identity_taken` z linkeru.
- Běžný `start` / callback beze změny.

Commit: `feat(auth): připojení účtu pozvánkou potvrzuje uživatel (#44 D17)`

## 3. Dokumentace a nápověda

- `docs/auth.md`: tok pozvánky s potvrzením (proč — tiché SSO, D2 bez
  shody e-mailu), `token-info`, endpointy potvrzení, `invite_error`,
  přednost obrazovek před relací.
- `help/uzivatele.md`: kroky pozvaného (stránka ukáže, pro koho je;
  po návratu od poskytovatele potvrzení s varováním), „Na co narazíš“
  pro varování o jiném e-mailu, Zrušit a přihlášení jiným uživatelem
  v prohlížeči. Opravit odrážku „Tento účet je už připojený…“, ať sedí
  s novou obrazovkou. `python3 scripts/help-index.py`.
- `CLAUDE.md` jen pokud se mění řádek tabulky dokumentace (`docs/auth.md`).
- Stav tasku, `python3 scripts/tasks-index.py`.

Commit: `docs(auth): potvrzení připojení účtu a stránka pozvánky (#44)`
(smí být součástí commitu 2, když je malý)

## Ověření

Na dev zdroji dat `free` s poskytovatelem (mock jako u D15):
1. Pozvánka otevřená bez relace → jméno a login pozvaného; použitý odkaz
   → rovnou hláška bez formuláře.
2. Volba poskytovatele → obrazovka potvrzení se správným účtem
   a uživatelem; jiný e-mail → varování; Zrušit → pozvánka dál platí;
   Připojit → přihlášený pozvaný, identita v detailu.
3. Relace U1 v prohlížeči, pozvánka U2 → stránka pozvánky s poznámkou
   o U1; účet připojený k U1 → obrazovka chyby „už připojený k jinému
   uživateli“, ne aplikace U1; heslo → U1 odhlášený, login obrazovka.
4. Nastavení hesla (zapomenuté heslo) ukazuje jméno a login.

## Hotovo když

- [x] `token-info` a stránka pozvánky i nastavení hesla ukazují pozvaného a neplatný odkaz poznají při otevření
- [x] obrazovky s tokenem a potvrzení mají přednost před relací, jiný přihlášený uživatel se po dokončení odhlásí, chyby z callbacku se neztrácejí
- [x] callback pozvánky nepřipojuje, potvrzení s varováním o e-mailu, Zrušit, `invite_error`
- [x] `docs/auth.md`, nápověda, stav tasku, `tasks-index.py`, `help-index.py`
- [x] cílené testy, pak `vendor/bin/phpunit`, `npm test`, `npm run check:i18n`, `npm run build`

## Mimo rozsah

- Výběr účtu nebo souhlas přímo na OP hostingu (`prompt=select_account`,
  `prompt=consent`). Potvrzení ve zdroji dat funguje pro všechny
  poskytovatele bez změny OP.
- Vynucení shody e-mailu (D2 zůstává).
- Žádost uživatele o připojení tlačítkem (D3, další fáze).

## Reprodukce (bod 3 problému)

Na kódu před úpravou, zdroj dat `060z-b`, mock poskytovatel:

- **Hlavní příčina je pořadí větví v `App.svelte`.** S relací U1
  v `localStorage` otevřel odkaz pozvánky U2 rovnou aplikaci U1 — stránka
  pozvánky se nevykreslila, token zůstal nepoužitý. K volbě účtu ani
  k callbacku se člověk nedostal.
- **`?login_error=` s platnou relací** se ztratilo také: adresa se
  vyčistila a zůstala aplikace U1 bez hlášky.
- Bez relace U1 fungovala hláška `oidc_identity_taken` správně.

## Odchylky od zadání

- **Cookie vazby se po úspěšném callbacku nejen nemaže, ale prodlouží.**
  Platí 10 minut od `link-start`, potvrzení 10 minut od callbacku — bez
  nového `Max-Age` by vypršela dřív než lhůta potvrzení.
- **`?error=` od poskytovatele** dohledá transakci podle `state`, aby
  odmítnuté přihlášení skončilo na obrazovce pozvánky, ne na přihlašovací.
- **`confirm` vrací rovnou tělo jako `exchange`** a transakci maže před
  `link()`. Když připojení neprojde, kód je spálený a pozvánka platí dál.
- **Chybové kódy endpointů potvrzení** jsou kódy `oidc_*`, aby měl callback
  i API stejné texty (`invite.error.*`). Z `login.error.*` tři kódy
  připojení zmizely. U `oidc_invite_invalid` se neradí otevřít pozvánku
  znovu — pomůže jen nová.
- **Preference relace (jazyk) se u obrazovek pozvánky při startu nečtou** —
  jiný jazyk na serveru stránku načte znovu a token v paměti by zmizel.
- **`password/reset` nově odmítne i systémového uživatele** — sdílí
  pravidlo s `token-info`.
- **Tentýž uživatel po nastavení hesla** skončí na přihlašovací obrazovce:
  server mu relace ruší vždy, frontend jen zahodí neplatný token.
- Společný rám přihlašovacích obrazovek `AuthScreen.svelte` a styly
  `authScreen.css` místo čtvrté kopie.
