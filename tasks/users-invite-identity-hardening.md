# Připojení účtu pozvánkou vázané na prohlížeč a odpojení z portálu jen pro účet hostingu

**Stav:** hotovo — 2026-12-14 (#44 D15, D16; 2 commity); D15 ověřeno v prohlížeči proti mock poskytovateli, D16 příkazem na zdroji dat `4l3j-z`

> Task pro Claude Code (2 commity). Issue #44, nálezy z ověření
> 2026-12-14. Navazuje na hotové tasky `tasks/users-invite-identity.md`
> a `tasks/hosting-ds-users-mirror.md`.

## Problém

1. **Podvržené připojení účtu (střední).** Transakce z
   `POST /_auth/oidc/link-start` není vázaná na prohlížeč, ve kterém
   pozvánka začala. Správce libovolného zdroje dat si pozve vlastního
   uživatele, zavolá `link-start` se svým tokenem a vrácenou authorize URL
   pošle oběti. Oběť přihlášená na hostingu projde tichým SSO
   (`docs/hosting.md` §5.4) bez jediné otázky — callback její Shipard účet
   připojí k útočníkovu uživateli a oběť skončí přihlášená v útočníkově
   zdroji dat. U běžného přihlášení (`start`) je stejná vlastnost neškodná
   (oběť se přihlásí sama sebou), u připojení ne.
2. **Odpojení z portálu mimo účty hostingu (nízká).**
   `user-identity-unlink --via=portal` (volá ho agent podle požadavku
   hostingu) neověřuje, že issuer patří provideru `shipard-id`. Hosting by
   tak mohl ve zdroji dat odpojit i účet jiného poskytovatele (Entra,
   GitHub). Agent kontroluje jen tvar hodnot (odchylka „Důvěra“ v tasku
   hostingu).

## Rozhodnutí (potvrzená 2026-12-14, #44)

- ✓ **D15** — transakce připojení pozvánkou je vázaná na prohlížeč:
  `link-start` nastaví cookie s náhodnou hodnotou, transakce nese jen její
  otisk a callback připojení bez shodné cookie odmítne. Token pozvánky se
  tím nespálí. Běžné přihlášení (`start`) se nemění. Cookie není
  přihlašovací údaj — relace dál žije jen v `localStorage`.
- ✓ **D16** — odpojení s cestou `portal` smí jen účet s issuerem
  provideru `shipard-id` z politiky zdroje dat; jiný účet zdroj dat
  odmítne a hosting dostane výsledek `refused`.

## Před implementací přečti

- `docs/auth.md` → Pozvánka s volbou způsobu přihlášení, OIDC flow,
  chybové kódy, Frontend (relace jen v `localStorage`; API dnes žádnou
  cookie nepoužívá)
- `docs/hosting.md` §5.2 krok 4 (odpojení z portálu), §5.4
- kód: `src/Api/Controller/OidcController.php` (`linkStart`,
  `openTransaction`, `callback`), `src/Api/Request.php`
  (`getHeader`, `getScheme`), `src/Api/Response.php` (`withHeader`),
  `modules/core/system/tables/core_system_auth_transactions.jsonc`,
  `src/Command/DataSource/UserIdentityUnlinkCommand.php`,
  `src/Core/Server/HostingSyncRunner.php` (`PROVIDER_ID`),
  `modules/hosting/core/src/DsUsers/DsUserMirror.php` (`applyLeaveResults`)

## 1. Připojení vázané na prohlížeč (D15)

- Transakce: nový sloupec `browser_binding` (varchar(64) null) —
  SHA-256 hex náhodné hodnoty cookie. Plní ho jen `link-start`.
- `linkStart`: vygeneruje 32 B náhodnou hodnotu (base64url), otisk uloží
  do transakce a odpověď nese hlavičku
  `Set-Cookie: shpd_oidc_link=<hodnota>; Path=<cesta>; Max-Age=600;
  HttpOnly; SameSite=Lax` + `; Secure`, je-li požadavek přes https
  (`Request::getScheme()`). `Path` = cesta callbacku odvozená stejně jako
  `callbackUri()` (v režimu adresování cestou včetně `/{ds-id}`), aby
  cookie nedostávaly jiné požadavky. Max-Age = TTL transakce.
  `SameSite=Lax` cookie pošle i při návratu od poskytovatele (navigace
  nejvyšší úrovně metodou GET); `fetch` z SPA na stejný origin ji uloží
  bez `credentials` navíc — ověřit v prohlížeči.
- `callback` u transakce s `link_token_id`: přečte cookie z hlavičky
  `Cookie` (malá čistá funkce, ne `$_COOKIE` — testovatelné přes
  `Request`), porovná `hash_equals(otisk z transakce, sha256(cookie))`.
  Chybí-li transakci otisk, cookie, nebo se neshodují = nová chyba
  `oidc_link_browser_mismatch`, **před** `InviteIdentityLinker` (token se
  nespálí, identita nevznikne). Odpověď callbacku (úspěch i chyba) cookie smaže
  (`Max-Age=0`, tatáž `Path`).
- Běžný `start` cookie nenastavuje a callback bez `link_token_id` ji
  nečte.
- Frontend: text `login.error.oidc_link_browser_mismatch` cs + en —
  připojení účtu je potřeba dokončit ve stejném prohlížeči, ve kterém
  jste otevřeli odkaz z pozvánky; otevřete odkaz znovu. `npm run check:i18n`.
- `docs/auth.md`: vazba na prohlížeč v popisu pozvánky (proč — tiché SSO
  hostingu), nový chybový kód, poznámka, že jde o jedinou cookie API a není
  přihlašovací.

Testy (`OidcControllerTest`): `link-start` vrací `Set-Cookie` s
`HttpOnly`, `SameSite=Lax`, `Path` callbacku a `Secure` jen u https,
transakce nese otisk, ne hodnotu; callback se shodnou cookie připojí;
bez cookie, s jinou cookie a s transakcí bez otisku =
`oidc_link_browser_mismatch`, token nespálený, žádná identita ani
událost; odpověď callbacku cookie maže; běžný `start` / callback beze
změny.

Commit: `fix(auth): připojení účtu pozvánkou vázané na prohlížeč (#44 D15)`

## 2. Odpojení z portálu jen pro účet hostingu (D16)

- `UserIdentityUnlinkCommand` s `--via=portal`: najde v politice `auth`
  provider `shipard-id` (sdílená konstanta, dnes
  `HostingSyncRunner::PROVIDER_ID` — přesunout tam, kam patří jádru,
  např. `Core\Hosting\HostingUrls` nebo nová konstanta v `Core\Auth`, a
  agent ji čte odtamtud). Zdroj dat bez provideru, nebo issuer z
  `--issuer` (přesná shoda) jiný než issuer provideru = výsledek
  `{"status": "refused", "reason": "notHostingAccount"}`, nic se
  neodpojí. Kontrola běží před hledáním identity (nečekaná hodnota
  issueru tak neprozradí, co ve zdroji dat je).
- `--via=cli` beze změny (správce zdroje dat smí odpojit cokoli).
- Hosting `DsUserMirror::applyLeaveResults()` beze změny — jiný důvod
  než `lastAdmin` už ukládá jako `refused` a karta ukáže obecnou větu.
  Ověřit testem, že `notHostingAccount` tak skončí.
- `docs/hosting.md` §5.2 krok 4 a `docs/cli.md`: pravidlo D16.

Testy (`UserIdentityCommandsTest`, `DsUserMirrorTest`): portal + issuer
provideru projde; portal + jiný issuer a zdroj dat bez provideru =
`refused` / `notHostingAccount`, identita zůstala, žádná událost;
`cli` s jiným issuerem dál odpojí.

Commit: `fix(auth): odpojení z portálu jen pro účet hostingu (#44 D16)`

## Ověření

1. Dev zdroj dat `free` s poskytovatelem: pozvánka → volba poskytovatele
   → připojení projde (cookie se nastaví a callback ji smaže — nástroje
   prohlížeče).
2. Authorize URL z `link-start` otevřená v jiném prohlížeči (nebo
   anonymním okně) → login obrazovka s `oidc_link_browser_mismatch`;
   odkaz pozvánky v původním prohlížeči dál funguje.
3. `user-identity-unlink --issuer=<jiný> --subject=… --via=portal --yes
   --json` → `refused` / `notHostingAccount`.

## Hotovo když

- [x] `link-start` nastaví cookie, transakce nese otisk, callback připojení bez shody odmítne a cookie smaže
- [x] `--via=portal` jen pro issuer provideru `shipard-id`
- [x] texty, `docs/auth.md`, `docs/hosting.md`, `docs/cli.md`, stav tasku, `tasks-index.py`
- [x] cílené testy, pak `vendor/bin/phpunit`, `npm test`, `npm run check:i18n`, `npm run build`

## Mimo rozsah

- Vazba běžného přihlášení (`start`) na prohlížeč — login CSRF tu nemá
  dopad (oběť se přihlásí vlastním účtem).
- Obrazovka souhlasu na OP hostingu pro připojení (`prompt=consent`) —
  D15 problém řeší na straně zdroje dat bez změny OP.

## Odchylky od zadání

- **`link-start` bere jen `application/json`** (415 `UNSUPPORTED_MEDIA_TYPE`)
  — nad rámec D15. Formulář z cizí stránky (`enctype=text/plain`) umí
  poslat platný JSON jako navigaci nejvyšší úrovně; odpověď by oběti
  nastavila cookie a založila transakci s útočníkovým tokenem. Dokončit
  to útočník neumí (authorize URL z odpovědi nepřečte), podmínka cestu
  zavírá úplně.
- **Kontrola cookie běží před voláním poskytovatele**, ne jen před
  `InviteIdentityLinker` — při neshodě neproběhne ani výměna kódu.
  Transakce se nemaže, doexpiruje.
- **Cookie maže callback jen u transakce s `link_token_id`** (všechny
  větve od jejího načtení). Větve před tím (`oidc_denied`, neznámý state)
  transakci neznají; cookie tam doběhne přes `Max-Age` a další
  `link-start` ji přepíše.
- **`--via=portal` s `<id>` identity** se řídí stejným pravidlem: bez
  provideru odmítnutí hned, jinak se porovná issuer nalezené identity.
- **Konstanta provideru** je `AuthPolicy::HOSTING_PROVIDER_ID`
  s `AuthPolicy::getHostingProvider()`; `HostingSyncRunner::PROVIDER_ID`
  zanikla.
- **Rozbitá sekce `auth`** při `--via=portal` je chyba bez řádku
  s výsledkem — agent požadavek zkusí v dalším běhu.
- `help/uzivatele.md` má k nové hlášce řádek v „Na co narazíš“.
