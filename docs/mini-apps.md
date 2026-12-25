# Miniaplikace

Miniaplikace je rozhraní Shipardu **na celou obrazovku mimo hlavní
aplikaci** — jedna úloha pro jedno místo (kasa, úhrada dlužných částek,
terminál ve skladu). Má vlastní adresu, vlastní komponentu ve frontendu
a se serverem mluví jen přes vlastní endpointy. Dodává ji modul; jádro
o žádné konkrétní miniaplikaci neví.

Design: issue #184 (D1–D15), upřesnění U1–U9 v `tasks/mini-apps-core.md`.
Tento dokument popisuje obecnou vrstvu. PWA miniaplikací, vazba na záznam
zařízení a displeje jsou navazující práce (§ 11).

První skutečná miniaplikace je **Kasa** doplňku Maloobchodní kasa
(`/app/pos/`, #222); co z ní platí pro každou další, shrnuje § 10.

## 1. Pojem a hranice

| | Miniaplikace | Stránka modulu (`pages`) | Viewer |
|---|---|---|---|
| Kde žije | vlastní okno na `/app/<id>/` | obsah hlavní aplikace | obsah hlavní aplikace |
| Co dodá modul | deklaraci, komponentu frontendu, třídu endpointů | deklaraci a třídu v PHP | deklaraci a třídu v PHP |
| Kdy ji zvolit | jedna úloha na celou obrazovku, často na vyhrazeném zařízení | přehled a rozcestník | agenda nad tabulkou |

Miniaplikace **není** způsob, jak přidat obrazovku do hlavní aplikace —
na to jsou stránky modulů a viewery, které komponentu frontendu
nepotřebují.

**Oddělení je jen uživatelské** (D6): uživatel miniaplikace má běžnou
relaci a obecné API mu zůstává dostupné. Miniaplikace sama ale smí volat
jen své operace (§ 4), společné endpointy hostitele (informace
o aplikaci, položky stavového řádku, seznam miniaplikací) a **tiskové
úlohy účtenkových tiskáren** (`/_print-jobs`, [prints.md](prints.md)
kap. 14) — tisk a zásuvka jsou služba zařízení, ne věc jednoho modulu.
Volá je sdíleným klientem `api/printJobs.js`, ne vlastní operací. Mezi
společné patří i **tisk záznamu** (`GET /_prints/{tisk}/{záznam}`,
[prints.md](prints.md) § 6): účtenku jako strukturu čte miniaplikace přes
`fetchReceipt()` z `api/prints.js` s právy uživatele jako PDF — vlastní
operaci, která by tisk obalila, nepíše.

## 2. Id a adresa

- **Id** je jedno slovo `[a-z][a-zA-Z0-9]*`, **jedinečné napříč moduly**
  — ne `<id modulu>.<id>`. Je v adrese a v návratu z přihlášení.
- **Adresa** je `/app/<id>/`, na vývojovém serveru
  `/<ID zdroje dat>/app/<id>/`. nginx kvůli tomu nepotřebuje změnu:
  `location /app/` vrací `index.html` pro každou cestu, která není soubor.
- **Rezervovaná id** jsou `assets` a `icons` — skutečné adresáře
  v `public/app/` (`MiniAppDeclaration::RESERVED_IDS`).
- **Návrat z OIDC** nese `?app=<id>`; tvar id proto musí projít pravidlem
  `OidcController::isValidReturnTo()` (`[A-Za-z0-9_-]`).

Tvar id je na jednom místě: `MiniAppDeclaration::ID_PATTERN` /
`isValidId()`.

## 3. Deklarace

Pole `miniApps` v `module.jsonc`:

```jsonc
"miniApps": [
    {
        "id": "clock",
        "name": "Clock", "name:cs": "Hodiny", "name:en": "Clock",
        "icon": "clock",
        "component": "clock",
        "api": "Shipard\\Module\\Dev\\MiniAppDemo\\ClockApi",
        "navSection": "system", "navOrder": 900
    }
]
```

| Klíč | Povinný | Význam |
|------|---------|--------|
| `id` | ano | id miniaplikace (§ 2) |
| `name` | ano | název (vícejazyčný — `name:cs`, `name:en`, …) |
| `icon` | ne | klíč ikony z registru frontendu (`[a-z][a-z0-9-]*`) |
| `component` | ano | klíč komponenty v klientském registru miniaplikací (`[a-z][a-zA-Z0-9]*`) |
| `api` | ne | FQCN třídy s rozhraním `Shipard\Core\MiniApp\MiniAppApi` (§ 4); bez ní miniaplikace vlastní operace nemá |
| `adminOnly` | ne | miniaplikace jen pro správce (výchozí `false`) |
| `navSection` | ne | sekce hlavní navigace, nebo `_top`; **bez ní miniaplikace v navigaci není** (třeba kasa jen pro zařízení) |
| `navOrder` | ne | pořadí v sekci, výchozí 1000 |

Neznámý klíč je chyba načtení modulu (`ModuleDefinition`).
`ConfigCompiler` složí deklarace aktivních modulů do cfgItem
**`core.miniApps`** (klíč = id miniaplikace, hodnota deklarace + `module`);
**shoda id ve dvou modulech zapnutých spolu je chyba kompilace** se jmény
obou modulů. Po přidání miniaplikace je potřeba `ds-upgrade`. cfgItem čte
jen `MiniAppRegistry::fromConfig()` — miniaplikaci tak vidí jen zdroj dat
se zapnutým modulem.

Pravidla deklarace nad celým stromem modulů hlídá `MiniAppRules`
(`MiniAppRulesTest`): tvar id, rezervovaná id, shoda id napříč moduly
(i těmi, které dnes spolu zapnuté nejsou), `navSection` existuje a třída
`api` existuje, má rozhraní, jde vytvořit bez argumentů a leží
v namespace modulu nebo modulu, na kterém závisí.

**Navigace.** `NavigationController` přidá miniaplikaci s `navSection`
jako položku `{id: "miniApp:<id>", label, type: "miniApp", miniAppId,
icon?}` a řadí ji mezi ostatní položky sekce podle `navOrder`. Klient
položku otevře v novém okně na adrese miniaplikace. Miniaplikaci
`adminOnly` ne-správce v navigaci nemá — to je úklid, bariéra je
v endpointech (403).

## 4. Vlastní endpointy

Miniaplikace mluví se serverem přes **operace** své třídy. Jádro má jeden
endpoint pro všechny miniaplikace všech modulů:

```
GET  /api/v1/_ui/mini-apps/{id}/op/{operace}    čtení — vstup jsou query parametry
POST /api/v1/_ui/mini-apps/{id}/op/{operace}    zápis — vstup je JSON tělo
```

```php
final class ClockApi implements MiniAppApi
{
    public function operations(): array
    {
        return ['now' => 'GET', 'echo' => 'POST'];
    }

    public function run(string $operation, array $input, MiniAppContext $ctx): array
    {
        return match ($operation) {
            'now'  => ['now' => $ctx->now->format('Y-m-d\TH:i:s')],
            'echo' => ['echo' => $input],
        };
    }
}
```

- **`operations()`** vyjmenuje operace (`[a-z][a-zA-Z0-9]*`) a metodu,
  kterou se volají. Jinou metodou je operace 405, neznámá operace 404.
- **`run()`** vrací pole dat odpovědi. Chybu vstupu hlásí
  `MiniAppInputException` (`MiniAppInputException::field(pole, kód,
  zpráva)`) → 422 s `details[]`.
- **`MiniAppContext`** nese id miniaplikace, připojení, konfiguraci
  v jazyce požadavku, konfiguraci zdroje dat, uživatele (`userId`,
  `isAdmin`), **okamžik volání `now`** v zóně zdroje dat (čas jde
  parametrem, `docs/time-zone.md`) a délku těla požadavku `bodyLength`.
  `texts(<cfgItem>)` dává katalog textů modulu (`FeedTexts`).
- **Operace, která zakládá doklad**, k tomu v kontextu najde registr
  dokumentů `documents`, definice tabulek `tables` a dispečera událostí
  `dispatcher` — totéž, co nese kontext akce záznamu. Jsou nepovinné
  (`null` / prázdné pole mimo API, v testech). Doklad vzniká pokynem
  výměnného formátu přes `DocumentApplier`, ne skládáním hlavičky a řádků;
  bez dispečera by se nezaúčtoval, proto má operace jeho chybění ohlásit
  výjimkou, ne doklad zapsat bez něj.
- Třída se vytváří bez argumentů konstruktoru.

**Pořadí kontrol** (`MiniAppsController`): 401 bez přihlášení → 404
`MINI_APP_NOT_FOUND` (miniaplikaci žádný aktivní modul zdroje dat
nedeklaruje — i vypnutý modul) → 403 `adminOnly` → operace.

**Izolace** (`MiniAppRunner` — jediné místo, které třídu volá): výjimka
z konstruktoru, z `operations()` i z `run()`, chybějící třída, třída bez
rozhraní, výčet operací mimo kontrakt a výsledek, který nejde poslat jako
JSON, se zapíšou do logu a odpověď je 500 `MINI_APP_FAILED` **bez
podrobností**. Třída proto chybu databáze nechytá a nezakrývá.

**Zdroj dat jen ke čtení.** Router dává čtení a zápisu dvě různé akce
(`read`, `write`) a `ReadOnlyPolicy` povoluje jen `index` a `read`.
Operace `POST` tak ve zdroji dat jen ke čtení skončí 403 `DS_READ_ONLY`
dřív, než se třída vytvoří — bez ohledu na to, co dělá. Z toho plyne
pravidlo pro autora: **operace, která cokoli zapisuje, je `POST`**.

**Seznam.** `GET /api/v1/_ui/mini-apps` vrací miniaplikace dostupné
přihlášenému uživateli — `[{id, name, icon, component}]` v jazyce
požadavku, řazené podle názvu. Čte ho hostitel (přepínač miniaplikací
a zjištění, zda miniaplikace z adresy existuje).

Přihlášení je fail-closed jako u každé routy (`AuthMiddleware`, žádná
výjimka). Kódy a tvary odpovědí: [rest-api.md](rest-api.md) →
`/_ui/mini-apps`.

## 5. Třídy na serveru

`src/Core/MiniApp/`:

| Třída | Co dělá |
|-------|---------|
| `MiniAppDeclaration` | deklarace z cfgItem (`fromArray()`), tvar id, položka seznamu |
| `MiniAppRegistry` | miniaplikace aktivních modulů zdroje dat, `availableTo(isAdmin)`, vytvoření třídy `api` |
| `MiniAppApi` | rozhraní třídy vlastních endpointů |
| `MiniAppContext` | kontext jednoho volání |
| `MiniAppInputException` | chyba vstupu → 422 |
| `MiniAppRunner` | volání třídy, kontrola výsledku, izolace |
| `MiniAppOutcome` | výsledek volání pro controller |

`src/Core/Module/MiniAppRules` (pravidla nad stromem),
`src/Api/Controller/MiniAppsController`.

Fixtura pro testy jádra: `tests/Fixtures/modules/test/miniApps`
(miniaplikace s operacemi čtení, zápisu, chyby vstupu, výjimky a výsledku
mimo kontrakt; miniaplikace jen pro správce, bez navigace, s chybějící
třídou). Testy jádra na vývojářském doplňku s Hodinami nezávisí.

## 6. Hostitel

Dokument na adrese miniaplikace je táž SPA jako hlavní aplikace; pro
přihlášeného uživatele ale `App.svelte` místo obalu hlavní aplikace načte
**hostitele miniaplikací** (`components/miniApps/MiniAppHost.svelte`):

- lišta s ikonou a názvem miniaplikace, **přepínač miniaplikací** (jen když
  jich uživatel má víc) a uživatel s nabídkou **Otevřít Shipard** (nové
  okno na `/app/`) a **Odhlásit**;
- obsah = komponenta miniaplikace na celou zbylou plochu;
- pod obsahem **stavový řádek**, nad vším globální oznámení.

Vzhled a jazyk jdou z preferencí uživatele jako v aplikaci. Položky
stavového řádku jsou v miniaplikaci **jen k přečtení** — jejich navigační
akce vedou na obrazovky hlavní aplikace, proto se nenabízejí.

Miniaplikace, kterou uživatel nemá (neznámé id, vypnutý modul, jen pro
správce), dostane hlášku s tlačítkem do Shipardu. Adresa s id, které nemá
platný tvar, je adresa hlavní aplikace.

**Odhlášení z miniaplikace odhlásí i hlavní aplikaci** v tomtéž prohlížeči:
relaci sdílí celý origin. Je to záměr (D2).

## 7. Přihlášení

Přímé otevření adresy bez přihlášení ukáže běžnou přihlašovací obrazovku.

- **Heslem** — adresa se nemění, po přihlášení je uživatel v miniaplikaci.
- **Přes poskytovatele (OIDC)** — přihlášení posílá `return_to`
  `?app=<id>`; poskytovatel vrací na `/app/?login=oidc&code=…&app=<id>`
  a start aplikace po úspěšné výměně kódu přepíše adresu zpět na
  miniaplikaci. Server kvůli tomu změnu nepotřeboval.

Známá mez: **chyba** přihlášení přes poskytovatele se vrací na `/app/` —
návrat bez transakce miniaplikaci nezná. Uživatel se přihlásí znovu
a miniaplikaci otevře z navigace.

Manifest hlavní aplikace miniaplikace nemá (start odkaz odebere) —
„Nainstalovat“ by z ní nainstalovalo hlavní aplikaci. Vlastní manifest
přinese `tasks/mini-apps-pwa.md`.

## 8. Rozdělení buildu

Miniaplikace nestahuje hlavní aplikaci a hlavní aplikace nestahuje
miniaplikace:

- **vstupní chunk** — jen společné: přihlášení, API klient, i18n, vzhled,
  most nativní aplikace, stores;
- **`AppShell`** — obal hlavní aplikace se vším, co z něj vede;
- **`MiniAppHost`** — hostitel miniaplikací;
- **jedna komponenta miniaplikace = jeden chunk**, načtený z registru
  `frontend/src/miniApps/index.js`, až když ji někdo otevře.

Hranici drží dvě věci a každou hlídá jiná kontrola:

- **graf statických importů** — test
  `frontend/tests/Unit/miniAppImports.test.mjs` (`npm test`): hostitel ani
  miniaplikace nesmí staticky dosáhnout na `AppShell`, `Sidebar`,
  `ContentArea` ani `components/shells/`, vstup aplikace nesmí staticky
  dosáhnout na nic z toho ani na miniaplikace a komponentu miniaplikace
  smí načíst jen registr dynamickým importem;
- **přednačítání v hotovém buildu** — `frontend/scripts/check-chunks.mjs`
  na konci `npm run build:app`: se vstupem miniaplikace se nesmí stahovat
  chunk `AppShell` (ani jako přednačtení k dynamickému importu) a s hlavní
  aplikací hostitel ani komponenta miniaplikace. Graf importů na to
  nestačí — dva dynamické importy sloučené do jednoho výrazu sdílejí seznam
  přednačítání, proto je má `App.svelte` v šabloně každý ve své větvi.

Podrobnosti frontendu: [frontend.md](frontend.md) → Miniaplikace.

## 9. Jak přidat miniaplikaci

1. **Deklarace** v `module.jsonc` modulu (§ 3). Id zvol s vědomím, že je
   v adrese a musí být jedinečné napříč všemi moduly.
2. **Třída endpointů** (§ 4) v `src/` modulu, když miniaplikace potřebuje
   data: `operations()` + `run()`. Co zapisuje, je `POST`. Čas ber z
   `$ctx->now`, chybu vstupu hlas `MiniAppInputException`, chybu databáze
   nechytej.
3. **Komponenta** `frontend/src/miniApps/<klíč>/<Název>.svelte` a řádek
   v registru `frontend/src/miniApps/index.js`:
   `<klíč>: () => import('./<klíč>/<Název>.svelte')`. Klíč = `component`
   z deklarace a jméno adresáře. Komponenta dostává `app` a `api`
   (`api.read(operace, parametry)`, `api.write(operace, tělo)`) a ze
   serveru volá jen své operace. Z hlavní aplikace neimportuje nic —
   sdílené prvky z `components/ui/`, `utils/` a `stores/` ano.
4. **Texty** komponenty do `frontend/src/i18n/cs.js` a `en.js`
   (`npm run check:i18n`), texty ze serveru z katalogu modulu
   (`$ctx->texts()`).
   Nejmenší vzor celé cesty je miniaplikace Hodiny vývojářského doplňku
   ([dev/mini-app-demo.md](dev/mini-app-demo.md)); skutečná miniaplikace
   se stavem na serveru je Kasa (§ 10).
5. **Ověření:** `php scripts/modules-index.php` po změně `module.jsonc`,
   `MiniAppRulesTest` (pravidla nad stromem), `npm test` (graf importů),
   `npm run build` (na konci kontrola chunků), pak `ds-upgrade` ve zdroji
   dat se zapnutým modulem.

## 10. Vzor: Kasa

Kasa (`modules/economy/pos/`, `frontend/src/miniApps/pos/`; popis v
[README doplňku](../modules/economy/pos/README.md)) je první miniaplikace,
která drží stav na serveru a běží na vyhrazeném zařízení. Obecná vrstva se
kvůli ní rozšířila jen o to, co kontext operace nese (§ 4 — registr
dokumentů, definice tabulek a dispečer událostí pro operaci, která zakládá
doklad). Další miniaplikace stejného druhu z ní berou tyto vzory:

- **Třída endpointů jen rozděluje operace.** `PosApi::run()` čte tvar
  vstupu a volá služby bez HTTP (`Sale\`); pravidla, která by šla testovat
  jen přes endpoint, v ní nejsou.
- **Zápis, který smí přijít dvakrát.** Obrazovka po ztracené odpovědi
  pošle totéž znovu, proto je zápis idempotentní: záznam má UUID
  z prohlížeče a revizi, opakované odeslání téhož je úspěch bez zápisu
  a souběh dvou oken není chyba, ale stav v odpovědi (`saved` / `conflict`
  / `missing` / `done`). Chyba vstupu zůstává 422 `MINI_APP_INVALID`.
- **Zápis, který nejde vzít zpět, se po výpadku ověřuje.** Úhrada vystaví
  doklad; obrazovka proto po stisku neodejde, dokud neví, jak dopadla —
  posílá totéž volání znovu a server na opakování vrací týž výsledek
  (doklad nese UUID prodeje jako identifikátor ze zdrojového systému).
  Vedlejší akce po úspěchu (tisk účtenky, zásuvka) se nesmí při opakování
  ani po obnovení stránky stát podruhé — značku si drží prohlížeč
  (`miniApps/pos/afterPay.js`).
- **Tisk přes most.** `submitPrintJob()` a dialog chyby
  `components/native/PrintJobErrorDialog.svelte` jsou sdílené s hlavní
  aplikací; jestli stránka tisknout smí, říká `pageCanPrintPos()` z
  `api/printJobs.js` nad stavem mostu (`nativeStore`). Stránka s mostem,
  která tisknout nesmí, tlačítko tisku nekreslí.
- **Tisk přes dialog prohlížeče.** Stránka bez mostu tiskne účtenku
  sdíleným `printReceiptInBrowser()` (`components/receipt/printReceipt.js`
  nad `utils/browserPrint.js`): vlastní dokument ve skrytém rámu, list
  v rozměru účtenky. Výsledek tisku prohlížeč neřekne — miniaplikace po
  zavření dialogu nic netvrdí. Kterou cestou stránka tiskne, rozhoduje
  jedna čistá funkce miniaplikace (Kasa: `receiptPrintPath()`), ne
  podmínky rozeseté po komponentách.
- **Účtenka na obrazovce.** Náhled účtenky kreslí sdílená
  `components/receipt/ReceiptView.svelte` ze struktury tisku
  ([frontend.md](frontend.md) → Účtenka v prohlížeči); miniaplikace dodá
  jen dialog a šířku papíru ze svého nastavení.
- **Výpadek spojení práci nezastaví.** Obrazovka ukazuje, že není uloženo,
  a zkouší to znovu; co obsluha mezitím změní, jde dalším uložením.
  `api.write()` ve zdroji dat jen ke čtení vrací 403 — to se neopakuje.
- **Logika mimo komponenty.** Stav obrazovky a jeho přechody jsou čisté
  funkce v souborech `.js` vedle komponent (síť a časovače dostávají
  zvenku) s testy v `frontend/tests/Unit/<klíč>/`; komponenty Svelte jsou
  tenké. Bez toho nejde souběh a výpadek otestovat.
- **Zařízení je nápověda, ne oprávnění.** Miniaplikace si z mostu přečte
  `deviceId` (`native/bridge.js`, s časovým limitem — most nemusí
  odpovědět) a pošle ho jako parametr čtení; server podle záznamu zařízení
  upraví nabídku. Uživatel má plnou relaci (§ 1), takže co nesmí, musí
  odmítnout operace sama podle uživatele, ne podle `deviceId`. Sloupec na
  záznamu zařízení přidává modul rozšířením tabulky a záložkou `formTabs`.
- **Čtečka.** Událost mostu odebírá `native/scanRouter.js` (`onScan()`)
  jen po dobu, kdy ji obrazovka umí zpracovat; čtečku v režimu klávesnice
  čte `miniApps/pos/wedgeScanner.js` ([frontend.md](frontend.md) →
  Miniaplikace Kasa); druhá miniaplikace se čtečkou ho přesune mezi
  sdílené `utils/`.
- **Rozložení podle změřené plochy.** Komponenta nedostává celé okno —
  lištu a stavový řádek drží hostitel — a rozhoduje se podle své plochy,
  ne podle `@media` ([design-system.md](design-system.md) § 8 →
  Responzivita).
- **Co si pamatuje prohlížeč**, ukládá do `localStorage` pod klíčem se
  zdrojem dat (ve vývoji sdílí víc zdrojů dat jeden origin).
- **Dotyk bez systémové klávesnice.** Čísla se zadávají sdílenou
  `components/ui/NumberPad.svelte`; pole `<input>` by na tabletu vysunulo
  klávesnici přes půl obrazovky.
- **Položka v navigaci.** Kasa má `navSection`, takže ji uživatel otevře
  z hlavní aplikace v novém okně; na zařízení se otevírá přímo adresou.
- **Odkaz na záznam vede do hlavní aplikace.** Miniaplikace záznam sama
  neukazuje ani neupravuje — otevře ho v novém okně adresou záznamu
  (`openRecord(viewerId, recordId)` z `miniApps/route.js`,
  [frontend.md](frontend.md) → Adresa záznamu). Kasa tak vede z dnešních
  prodejů na prodejku, kde se stornuje.
- **Doklad vzniká pokynem.** Operace, která zakládá doklad, skládá pokyn
  výměnného formátu a ukládá ho `DocumentApplier` — s `source.kind`
  a `source.ref` jako klíčem idempotence a s navazujícím zápisem ve stejné
  transakci ([document-system.md](document-system.md) § 12b).

## 11. Co zatím není

- **PWA miniaplikace** (D7) — vlastní manifest a instalace:
  `tasks/mini-apps-pwa.md`.
- **Zařízení** — výchozí a povolené miniaplikace na zařízení, kiosk (D6)
  a nativní aplikace (D8) čekají na nové promyšlení nativní aplikace
  (#177). Kasa si zatím sama čte z mostu `deviceId` a na záznamu zařízení
  má vlastní pole (§ 10).
- **Displeje** (D10–D15) mají vlastní tasky.
- **Vynucení oddělení na serveru** — uživatel miniaplikace má plnou
  relaci (§ 1).
