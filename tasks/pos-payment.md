# Maloobchodní kasa — úhrada, prodejka a dnešní prodeje (#222)

**Stav:** hotovo — kód, testy, dokumentace a nápověda hotové 2026-12-24 (6 commitů: kontext miniaplikace a částky k úhradě, operace `pay`, obrazovka úhrady, tisk účtenky a zásuvka, dnešní prodeje s adresou záznamu v hlavní aplikaci, nabídka doplňku a nápověda); ověřeno integračními testy a v headless prohlížeči nad `8yft` (úhrada hotově i kartou, ztracená odpověď po Zaplaceno = jedna prodejka, obnovení stránky, tisk a zásuvka se simulací mostu, dnešní prodeje, vypnutí a zapnutí doplňku ze stránky Doplňky); zbývá ruční proklik na zařízeních a tisk na skutečné tiskárně v nativní aplikaci

> Task pro Claude Code (6 commitů). Design: issue #222 (D1–D14). Třetí ze
> čtyř tasků kasy, navazuje na `pos-registers.md` a `pos-sale-screen.md`.
> Po něm jde na kase prodávat. Čtvrtý přidá účtenku 80 mm pro prohlížeč.

## Proč

Prodej jde složit, ale ne zaplatit. Task dokončí hlavní cestu: vybrat úhradu,
potvrdit zaplacení, založit prodejku V pořádku a vytisknout účtenku.

Nejcitlivější místo je **ztracená odpověď při placení**. Zákazník zaplatil,
spojení spadlo a obsluha neví, jestli prodejka vznikla. Starý Shipard prodej
buď zahodil, nebo založil podruhé; tady nesmí nastat ani jedno.

## Před implementací přečti

- `modules/economy/pos/README.md` — Prodej na serveru, Prodejní obrazovka
- `docs/exchange-format.md` § 5 (Idempotence pokynu, zaokrouhlení),
  § 9–10 (chyby, Apply uvnitř cizí transakce), `cashRegisterDocument`
- `modules/docs/core/src/Corrective/CorrectiveDocService.php` a
  `modules/economy/periodicInvoicing` — vzor volání `DocumentApplier`
- `docs/vat-calculation.md` § 6, `TotalRoundingAuto`, `RoundingModes`
- `docs/prints.md` kap. 14 (tiskové úlohy), `docs/mini-apps.md` § 4
- `src/Core/RecordAction/RecordActionContext.php` — co nese kontext
- `docs/help-authoring.md`

## Schválená rozhodnutí (#222)

- ✓ **D2** — Bez tlačítek úhrady se k úhradě jde klepnutím na částku. Tisk
  účtenky Vždy / Na požádání.
- ✓ **D7** — Prodejka vzniká pokynem rovnou V pořádku, ID prodeje je
  `source.ref`. Neúspěch prodej nezahodí, ceny s DPH, částky potvrzuje
  server.
- ✓ **D8** — Evidenci tržeb odesílá cron do minuty, obsluha nečeká.
- ✓ **D10** — Částka, způsob úhrady, u hotovosti přijato / vrátit s rychlými
  bankovkami. Přijatá částka se na doklad neukládá.
- ✓ **D11** — Tisk po uložení, chyba tisku prodej neruší. Po zaplacení
  částka, kolik vrátit, Vytisknout účtenku a Nový prodej; opakovaný tisk
  z dnešních prodejů.
- ✓ **D12** — V nativní aplikaci tisková úloha, v prohlížeči dialog systému
  (samostatný task).

## Upřesnění (schválená 2026-12-24)

### Úhrada

- **U29 — Cesta k úhradě.** Kasa s tlačítky úhrady má místo Zaplatit přímo
  Hotově a Kartou podle svého nastavení. Kasa bez nich má Zaplatit a stejně
  funguje klepnutí na částku. Obrazovka úhrady ukáže částku a způsob, který
  jde přepnout, a potvrzuje se tlačítkem **Zaplaceno**. Zpět vrátí prodej
  beze změny.
- **U30 — Částka k úhradě přichází ze serveru** pro každý způsob úhrady
  zvlášť, protože hotovost se zaokrouhluje podle pravidel dokladu. Prohlížeč
  zaokrouhlení nepočítá. Platit jde jen uložený prodej; neuložený se nejdřív
  uloží.
- **U31 — Přijato je nepovinné.** Prázdné znamená přesnou částku. Menší než
  částka k úhradě potvrdit nejde. Rychlé bankovky nabízí jen ty, které na
  částku stačí; seznam je v konfiguraci doplňku pro CZK a EUR, jiná měna
  tlačítka nemá.
- **U32 — Karta** se platí na terminálu mimo Shipard. Obsluha potvrdí
  Zaplaceno, až terminál platbu přijme, obrazovka to připomene. Když
  pokladna nemá výchozí terminál s osobou pro saldokonto, je Kartou neaktivní
  a řekne důvod — kasa V opravě tu kontrolu při uložení nemá.

### Vznik prodejky

- **U33 — Prodejka a dokončení prodeje jsou jedna transakce.** Buď vznikne
  doklad a prodej je dokončený s odkazem na něj, nebo se nestane nic. Druhá
  úhrada téhož prodeje, opakovaná i souběžná, vrátí tutéž prodejku.
- **U34 — Ztracená odpověď.** Dokud obrazovka neví, jak úhrada dopadla,
  nejde prodej změnit ani zrušit. Zkouší totéž volání znovu a říká
  „Ověřuji, zda prodejka vznikla“. Stejně to dopadne po obnovení stránky:
  dokončený prodej se otevře s výsledkem, ne jako prázdný.
- **U35 — Kontrola částky.** Úhrada nese revizi prodeje a částku, kterou
  obsluha viděla. Když jiné okno prodej změnilo nebo server spočítá jinou
  částku, prodejka nevznikne a obrazovka ukáže nový stav.
- **U36 — Co na prodejce je.** Datum = dnešek zdroje dat v okamžiku úhrady,
  ne začátku prodeje; autor = přihlášený uživatel; pokladna z kasy; texty,
  množství a ceny z prodeje; režim z ceny celkem, u neplátce bez DPH. Kód
  DPH, jednotku a pohyb doplní pokyn jako u každého dokladu. Druh původu je
  nový: „Prodej na kase“.
- **U37 — Položka, která mezitím přestala mít daňovou skupinu nebo kód DPH,**
  úhradu zastaví s důvodem u řádku. Jinak by se tiše prodala se základní
  sazbou. Ostatní důvody (archiv, konec platnosti, změna ceny) úhradě
  nebrání, řádek už v prodeji je.
- **U38 — Odmítnutá prodejka** (uzavřené období, chybějící fiskální rok nebo
  registrace DPH) ukáže důvody slovy dokladu. Prodej zůstane rozpracovaný
  a po nápravě jde zaplatit.

### Po zaplacení

- **U39 — Výsledek** nahradí řádky prodeje: zaplacená částka, u hotovosti
  přijato a vrátit, číslo prodejky, Vytisknout účtenku, Nový prodej. Tlačítka
  s položkami zůstávají: stisk nebo čtečka **rovnou začne nový prodej**, bez
  klepnutí na Nový prodej.
- **U40 — Tisk.** V nativní aplikaci tisková úloha s rolí účtenkové tiskárny,
  u Vždy sama hned po zaplacení. Chyba ukáže stávající dialog se Zkusit
  znovu. V prohlížeči tlačítko tisku zatím není a Vždy nic netiskne; přidá
  to čtvrtý task, **stejně jako zobrazení účtenky na displeji** (D11), ať
  vzniká podoba účtenky jen jednou.
- **U41 — Pokladní zásuvka.** Kasa dostane volbu **Otevřít zásuvku při
  hotovosti** (výchozí vypnuto). Otevře ji tiskovou úlohou po zaplacení
  hotově. Tiskárna bez této funkce to řekne jen upozorněním, prodej tím
  nijak netrpí.
- **U42 — Dnešní prodeje** jsou dokončené prodeje **této kasy** za dnešek:
  čas, číslo, částka, úhrada a stav prodejky (i stornované a smazané).
  Akce: Vytisknout účtenku a Otevřít v Shipardu (nové okno). Stornuje se
  v Shipardu, vratka je fáze 2, součty dne jsou uzávěrka ve fázi 3.
- **U43 — Dokončené prodeje se nemažou.** Drží vazbu prodejky na kasu, ze
  které bude vycházet uzávěrka. Úklid z U18 se jich netýká.

## Rozsah

**V rozsahu:** úhrada, vznik prodejky, výsledek, tisk a zásuvka v nativní
aplikaci, dnešní prodeje, nabídka doplňku, nápověda.

**Mimo rozsah:** tisk z prohlížeče a účtenka na displeji (čtvrtý task); QR
platba, vratka, odběratel, odložené prodeje (fáze 2); napojení platebního
terminálu, uzávěrka, zákaznický displej (fáze 3); rozdělená úhrada hotově
a kartou; potvrzovací kód evidence tržeb na účtence.

## Co je potřeba udělat

### Commit 1 — kontext miniaplikace a částky k úhradě

- `MiniAppContext` dostane registr dokumentů, tabulky a dispečera událostí
  (vzor `RecordActionContext`), nepovinně a s výchozí `null`. Bez dispečera
  by se prodejka nezaúčtovala a nešla do evidence tržeb, proto je jeho
  chybění při úhradě chyba, ne tichý zápis.
- `Payables`: částka podle způsobu úhrady přes `TotalRoundingAuto::modeFor()`
  a `RoundingModes::apply()`, dostupnost karty přes
  `PartnerBalanceResolver::defaultCashDeskTerminal()`. Nesou ji odpovědi
  `open` a `save`.

### Commit 2 — operace `pay`

- `POST pay`: prodej, kasa, revize, způsob úhrady, viděná částka. Výsledek
  je stav jako u `save`: `paid` s údaji prodejky, `conflict`, `missing`,
  `refused` s důvody. Dokončený prodej vrací `paid` a tutéž prodejku.
- `SalePayment` (bez HTTP) skládá pokyn a volá `DocumentApplier`. Zámek
  `lockSource()` se bere před vlastní transakcí a drží do commitu, uvnitř se
  prodej znovu přečte se zámkem řádku. Viděná částka jde do pokynu jako
  kontrolní součet `totals`.
- `economy_pos_sales`: odkaz na doklad, způsob úhrady, zaplacená částka,
  čas dokončení. Přijatá částka se neukládá nikam (D10).
- Druh původu `pos` do `docs.core.sourceKinds`. Prodejka z kasy v detailu
  dokladu ukáže původ stejně jako ostatní druhy.
- Nálezy pokynu přeložit na řádky prodeje, kde to jde.

### Commit 3 — obrazovka úhrady

- Stav úhrady jako čisté funkce vedle `saleSync.js` (U34, U35), testy nad
  výpadkem v každém okamžiku. Obrazovka s `NumberPad`, rychlými bankovkami
  a částkou vrátit; částky v haléřích.
- Během úhrady nereaguje čtečka ani tlačítka s položkami. Enter potvrzuje
  jen, když je fokus na úhradě, ne ze čtečky.

### Commit 4 — výsledek, tisk, zásuvka

- Tisk přes stávající `submitPrintJob()` a `PrintJobErrorDialog`; v
  `docs/mini-apps.md` doplnit, že tiskové úlohy patří mezi společné
  endpointy, které miniaplikace smí volat. Hranici importů hlídá
  `miniAppImports.test.mjs`.
- Sloupec `open_drawer` na kase s prvkem ve formuláři.
- Automatický tisk nesmí po obnovení stránky proběhnout podruhé.

### Commit 5 — dnešní prodeje

- `GET sales` nad dokončenými prodeji kasy, jeden dotaz se stavem dokladu.
  Hranice dne je v zóně zdroje dat.

### Commit 6 — nabídka doplňku, dokumentace, nápověda

- Zrušit `"offer": "none"`. Kontrola před vypnutím není potřeba, hotové
  prodejky na doplňku nezávisí; ověřit, že jejich detail funguje i s ním
  vypnutým.
- Nápověda: `pokladna/kasa-nastaveni.md` (kasa, tlačítka, zařízení)
  a `pokladna/kasa-prodej.md` (prodej, úhrada, tisk, dnešní prodeje, co dělat
  po výpadku); `co-shipard-umi.md`, `co-dnes-nejde.md`, `doplnky.md`, odkaz
  z `prodejka.md`. Pak `python3 scripts/help-index.py`.
- `modules/economy/pos/README.md`, `docs/features.md`, `docs/exchange-format.md`
  (druh původu), `CLAUDE.md`. **Stav** a `python3 scripts/tasks-index.py`.

## Testy

- `Payables`: hotovost v CZK a EUR, karta bez terminálu a bez osoby.
- `SalePayment`: hotově a kartou, plátce a neplátce, dvě sazby, cena od
  obsluhy, desetinné množství, položka Mimo DPH; ztracená daňová skupina;
  stará revize; jiná částka; prázdný prodej; kasa v archivu.
- Selhání mezi vznikem dokladu a dokončením prodeje nezanechá ani jedno.
- Opakovaná a souběžná úhrada: jedna prodejka, jedno číslo řady.
- Integrační nad zdrojem dat třídy `free`: prodejka je zaúčtovaná, částka
  prodejky = viděná částka, tržba se zařadí k odeslání, je-li evidence
  zapnutá.
- Dnešní prodeje: hranice dne, jiná kasa, storno a koš.
- Frontend: ztracená odpověď, obnovení stránky, konflikt, vrátit,
  jednorázový automatický tisk; `check:i18n`, kontrola chunků.

## Hotovo když

- [ ] cílené PHPUnit, integrační testy, `npm test`, `npm run build`, celá sada
- [ ] výpadek spojení po stisku Zaplaceno: po návratu jediná prodejka
      a obrazovka s výsledkem
- [ ] doklad vystavený kasou má stejné součty jako obrazovka, u hotovosti
      včetně zaokrouhlení
- [ ] simulace mostu: účtenka Vždy i Na požádání, chyba tiskárny, zásuvka
- [ ] stránka Doplňky kasu nabízí, zapnutí a vypnutí projde
- [ ] ruční proklik na počítači, tabletu a telefonu; tisk na skutečné
      tiskárně, je-li po ruce
- [ ] dokumentace a nápověda aktualizované, **Stav** a index tasků
