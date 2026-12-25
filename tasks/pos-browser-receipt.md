# Maloobchodní kasa — účtenka v prohlížeči a na displeji (#222)

**Stav:** hotovo — 2026-12-25 v pěti commitech (oprava úhrady U44, účtenka jako struktura `format=receipt`, zobrazení na kase v šířce 80 a 58 mm, tisk z prohlížeče, nápověda); ověřeno v headless Chromiu s podvrženým API a tiskem do PDF; zbývá ruční tisk na skutečné tiskárně 80 a 58 mm z Chrome a dalšího prohlížeče a průchod se simulací mostu

> Task pro Claude Code (5 commitů). Design: issue #222 (D11, D12). Poslední
> ze čtyř tasků fáze 1, navazuje na `pos-payment.md`.

## Proč

Kasa v obyčejném prohlížeči prodává, ale účtenku nevytiskne ani neukáže —
tisk jde jen přes nativní aplikaci. Kdo má pokladnu na počítači s tiskárnou
nainstalovanou v systému, zákazníkovi účtenku nedá.

Účtenka pro ESC/POS už existuje a nese všechny údaje daňového dokladu.
Druhá šablona vedle ní by se časem rozešla, proto má prohlížeč vykreslit
**tutéž účtenku ze stejných značek**.

## Před implementací přečti

- `docs/prints.md` § 6 a kap. 13 (značky, sazba, kódová stránka), § 14.5
- `src/Core/Prints/EscPos/ReceiptMarkupParser.php`, `ReceiptElement.php`,
  `src/Core/Prints/PrintFormat.php`, `src/Api/Controller/PrintsController.php`
- `modules/docs/cashRegister/prints/receiptPos/`
- `modules/economy/pos/README.md`; `frontend/src/miniApps/pos/afterPay.js`,
  `PosResult.svelte`, `PosTodaySales.svelte`
- `modules/economy/pos/src/Sale/SalePayment.php` (oprava U44)

## Schválená rozhodnutí (#222)

- ✓ **D11** — Účtenku jde zobrazit i na displeji a vytisknout znovu
  z dnešních prodejů. Chyba tisku prodej neruší.
- ✓ **D12** — V prohlížeči tisk přes dialog systému s účtenkou šířky 80 mm.
  Tisk ze serveru na adresu tiskárny ani WebUSB ne.
- ✓ **U40** (`pos-payment.md`) — Vždy v prohlížeči zatím netiskne; doplní to
  tento task.
- ✓ **Šířka 58 mm** vedle 80 mm hned v téhle fázi (rozhodnuto 2026-12-25,
  rozšiřuje D12).

## Upřesnění (schválená 2026-12-25)

- **U44 — Oprava úhrady.** `SalePayment::pay()` ověřuje kasu dřív, než se
  podívá, jestli prodej už není zaplacený. Když se odpověď na úhradu ztratí
  a někdo mezitím dá kasu do archivu, opakování vrátí chybu kasy místo
  prodejky a obrazovka ukáže prodej jako nezaplacený. Dokončený prodej té
  kasy musí vrátit prodejku vždy, bez ohledu na stav kasy.
- **U45 — Jedna šablona.** Server pošle přečtené značky účtenky jako
  strukturu a prohlížeč z ní složí obraz. Nová šablona ani nový tisk
  nevzniká; změna účtenky se projeví na tiskárně, displeji i v prohlížeči.
  Text jde bez náhrad kódové stránky, takže česky a s typografií.
- **U46 — Zobrazit účtenku** je ve výsledku úhrady i v dnešních prodejích,
  v prohlížeči i v nativní aplikaci. Otevře náhled účtenky, z něj jde
  vytisknout. Účtenka je černá na bílé i v tmavém vzhledu.
- **U47 — Která cesta tisku platí.** Zařízení, které smí tisknout na
  účtenkovou tiskárnu, používá jako dosud tiskovou úlohu. Obyčejný prohlížeč
  dialog systému. Nativní aplikace bez účtenkové tiskárny účtenku jen
  zobrazí, tlačítko tisku nemá — systémový dialog v ní nefunguje.
- **U48 — Vždy v prohlížeči** otevře po zaplacení dialog tisku samo, jednou
  za prodej (stejná značka jako u nativního tisku). Prohlížeč spuštěný
  v režimu tisku bez dotazu tak tiskne rovnou; jak ho nastavit, popíše
  nápověda.
- **U49 — Rozměr stránky.** Šířka **80 mm, nebo 58 mm** podle volby **Šířka
  účtenky** na kase (výchozí 80 mm); platí pro tisk z prohlížeče i pro
  zobrazení. Tisk přes nativní aplikaci se jí neřídí, tam šířku dál určuje
  profil tiskárny. Výška je podle obsahu, změřená před tiskem, aby se účtenka
  nerozdělila na víc listů. Úzká účtenka nese stejné údaje, jen se víc láme.
  Rozměr je pro prohlížeč doporučení: rozhoduje ovladač tiskárny a volba
  uživatele v dialogu. Na tiskárnu A4 vyjde účtenka vlevo nahoře.
- **U50 — Tiskne se jen účtenka,** ne obrazovka kasy, a název dokumentu je
  číslo prodejky. Výsledek tisku prohlížeč neprozradí, takže kasa po zavření
  dialogu nic netvrdí a tlačítko zůstává.
- **U51 — Ořez a zásuvka** se v prohlížeči vynechají; zásuvku přes systémový
  tisk otevřít nejde a kasa to při zapnuté volbě nehlásí po každém prodeji,
  jen v nápovědě. QR kód žádná účtenka dnes nenese — vypíše se jako text,
  stejně jako u tiskárny bez téhle funkce.
- **U52 — Stornovaná prodejka** jde zobrazit i vytisknout s výrazným
  označením storna, jako na tiskárně. Prodejka v koši, v opravě a zmizelá ne.
- **U53 — Jen kasa.** Účtenka v detailu prodejky v hlavní aplikaci se
  nemění: v prohlížeči tam dál je A4 prodejka.

## Rozsah

**V rozsahu:** oprava U44, výstup značek přes REST, zobrazení a tisk účtenky
na kase v šířce 80 a 58 mm, nápověda.

**Mimo rozsah:** účtenka v detailu dokladu; jiné šířky; odeslání účtenky e-mailem;
logo a vlastní texty na účtence; potvrzovací kód evidence tržeb; zákaznický
displej.

## Co je potřeba udělat

### Commit 1 — oprava úhrady (U44)

- Nejdřív prodej: dokončený prodej uvedené kasy vrátí `paid`, teprve potom
  se ověřuje, jestli kasa smí prodávat. Prodej jiné kasy zůstává chybou.
- Test: zaplaceno, odpověď ztracena, kasa v archivu, opakování → tatáž
  prodejka.

### Commit 2 — účtenka jako struktura

- `PrintFormat::Receipt` jen pro tisky `output: escpos`: prvky z
  `ReceiptMarkupParser`, bez sazby a kódové stránky, spolu s jazykem, názvem
  souboru a varováními. `GET /_prints/{tisk}/{záznam}?format=receipt`,
  stejná práva a chyby jako PDF, na zdroji dat jen pro čtení povoleno.
- `markup` a `escpos` přes REST dál ne. Tvar odpovědi popsat v
  `docs/prints.md` a `docs/rest-api.md`; hlídá ho test nad fixturami
  `tests/Fixtures/Prints/receiptPos*.json`.

### Commit 3 — zobrazení

- Sloupec `receipt_width` na kase (cfgItem `80` / `58`, výchozí `80`), prvek
  ve formuláři a hodnota v odpovědi `open`.
- Čistá funkce struktura → řádky pro vykreslení a komponenta
  `ReceiptView` ve sdílených komponentách. Text se vkládá jako text, nikdy
  jako HTML. Neznámý prvek se přeskočí a zapíše do konzole.
- Zalamování: levá část řádku se láme, částka vpravo zůstává na posledním
  řádku a nezlomí se; sloupce čísel zarovnané. Dvojitá šířka písma (titulek,
  Celkem) se na 58 mm musí vejít i s částkou v desítkách tisíc.
- Dialog v kase; v `docs/mini-apps.md` doplnit endpoint tisku mezi společné.

### Commit 4 — tisk z prohlížeče

- Vlastní dokument v odděleném rámu s vlastním stylem, aby se styl kasy
  nepletl do účtenky. Šířka `@page` je podle kasy, výška se dosadí po
  vykreslení a načtení písma. Počítat s tím, že tisková plocha je užší než
  papír (u 80 mm asi 72 mm, u 58 mm asi 48 mm) — obsah nesmí sahat ke kraji.
- Napojení na `afterPay.js`: plán po zaplacení rozlišuje tiskovou úlohu
  a dialog systému. Účtenka, která se nenačte, ukáže chybu a tlačítko, prodej
  zůstává zaplacený.
- Po zavření dialogu se vrátí fokus kase, aby čtečka v režimu klávesnice
  fungovala dál.

### Commit 5 — nápověda, dokumentace, stav

- `help/pokladna/kasa-prodej.md` a `kasa-nastaveni.md`: tisk v prohlížeči,
  výběr tiskárny a papíru, vypnutí záhlaví a okrajů, tisk bez dotazu.
  `co-dnes-nejde.md`: opravit oddíl o účtence z pokladní tiskárny. Pak
  `python3 scripts/help-index.py`.
- `modules/economy/pos/README.md`, `docs/prints.md`, `docs/frontend.md`,
  `CLAUDE.md`. **Stav** a `python3 scripts/tasks-index.py`.

## Testy

- `SalePayment` podle U44, i u kasy v koši a smazané.
- Struktura účtenky: plátce, neplátce, storno, odběratel; značky v textu
  položky (`<`, `&`) projdou jako text; práva, neznámý záznam, prodejka
  v koši.
- Frontend: řádky ze struktury, obě šířky, volba cesty tisku (U47), automatický tisk
  jednou i po obnovení stránky, nedostupná paměť prohlížeče.
- `miniAppImports`, `check:i18n`, kontrola chunků.

## Hotovo když

- [x] cílené PHPUnit, integrační testy, `npm test`, `npm run build`, celá sada
- [x] stejná prodejka má na displeji, v tisku z prohlížeče a v náhledu
      ESC/POS stejné údaje
- [x] tisk do PDF z Chrome v obou šířkách: jedna stránka bez prázdného
      konce a bez uříznutého kraje, i u prodejky se třiceti řádky
- [x] Vždy v prohlížeči otevře dialog jednou, po obnovení stránky už ne
- [ ] simulace mostu: nativní tisk se nezměnil
- [ ] ruční tisk na skutečné tiskárně 80 mm i 58 mm z Chrome a z jednoho
      dalšího prohlížeče
- [x] dokumentace a nápověda aktualizované, **Stav** a index tasků

## Poznámky k implementaci

- **Vzory struktury** jsou u společných vzorů účtenek
  (`tests/Fixtures/EscPos/*.receipt.json`), ne v `tests/Fixtures/Prints/` —
  generuje je týž `regenerate.php` a čtou je testy PHP i frontendu.
- **Písmo je proporcionální**, ne neproporcionální jako na tiskárně: šířku
  řádku určuje CSS, ne počet znaků. Údaje a pořadí jsou stejné, zalomení
  se od tiskárny liší.
- **Návod na tisk z prohlížeče má vlastní stránku**
  `help/pokladna/kasa-tisk-uctenky.md`; `kasa-prodej.md`
  a `kasa-nastaveni.md` na ni odkazují (jedna stránka = jedna úloha).
- **Tlačítko Vytisknout účtenku v dnešních prodejích** je nově i u
  stornované prodejky, také v nativní aplikaci (U52).
- **Tisk do PDF** je ověřený v headless Chromiu nad dokumentem, který by
  šel do dialogu tisku; skutečný dialog, Firefox, Safari a tiskárna zbývají
  na ruční ověření. Nativní cesta je ověřená podvrženým mostem, ne
  simulací ze stránky Most.
- **Otevřené:** po obnovení stránky na kase, která mezitím přestala
  prodávat, operace `open` selže a výsledek zaplaceného prodeje se neukáže
  (prodejka je v Shipardu). U44 řeší opakování úhrady, ne tohle.
