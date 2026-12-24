# Modul: Maloobchodní kasa (economy.pos)

**Doplněk** (`"kind": "addon"`, #170) — maloobchodní prodej přes kasu
s tlačítky položek (#222). Hotové jsou dva celky:

- **nastavení** (`tasks/pos-registers.md`) — číselník kas a jejich skupin
  s tlačítky;
- **prodejní obrazovka** (`tasks/pos-sale-screen.md`) — miniaplikace `pos`
  na `/app/pos/`: obsluha vybere kasu a tlačítky, hledáním nebo čtečkou
  skládá prodej, který je průběžně uložený na serveru.

**Zaplatit ještě nejde** — úhrada, prodejka a účtenka 80 mm přijdou dalším
taskem; tlačítko Zaplatit je na obrazovce neaktivní.

Dokud nejde zaplatit, doplněk se **nenabízí** (`"offer": "none"`, U1):
stránka Doplňky ho neukáže a zapíná ho jen správce serveru z konzole:

```bash
shpd-ds ds-module enable economy.pos
```

Pole `offer` zruší task s úhradou. Návod pro uživatele vznikne, až půjde
zaplatit; `help/` doplněk zatím neuvádí — ani záložku Kasa ve formuláři
zařízení, kterou bez zapnutého doplňku nikdo neuvidí.

## Pojmy

Tři slova, která se pletou — v kódu i textech se drží takhle:

| Pojem | Co to je | Kde žije |
|---|---|---|
| **Pokladna** (cash desk) | Účetní místo hotovosti: měna, účet, číselné řady, výchozí platební terminál | `economy_codebooks_cash_desks` (jádro) |
| **Kasa** (register) | Prodejní místo — nastavení obrazovky, na které obsluha prodává: které úhrady bere, co smí obsluha, skupiny a tlačítka | `economy_pos_registers` (tento doplněk) |
| **Prodejka** | Doklad, kterým se prodej zaúčtuje (typ `cashreg`) | `docs_core_heads` (`docs.cashRegister`) |

Kasa má **právě jednu pokladnu**; jedna pokladna smí mít víc kas (dva
tablety u jedné zásuvky, U3). Kasa nemá kód — jinde se neodkazuje
a rozlišuje ji název, jedinečný mezi nesmazanými kasami (U12).

## Závislosti

- `core.system`
- `economy.codebooks` — pokladny a platební terminály
- `economy.items` — položky, jejich daňové skupiny a ceny
- `docs.cashRegister` — prodejky, kam se prodej bude účtovat
- `core.exchange` — gateway bez vlastní transakce pro převzetí tlačítek
- `core.devices` — záznam zařízení, kterému doplněk přidává kasu

Všechno je v `install.base`, doplněk tedy nepřinese jádro (#216). Jádro
o doplňku neví (`ModuleKindRules`).

## Tabulky

| Tabulka | Popis |
|---|---|
| [economy_pos_registers](tables/economy_pos_registers.md) | Kasy: pokladna, povolené úhrady, co smí obsluha, tisk účtenky |
| [economy_pos_groups](tables/economy_pos_groups.md) | Skupiny tlačítek kasy (záložky prodejní obrazovky) |
| [economy_pos_buttons](tables/economy_pos_buttons.md) | Tlačítka skupiny: položka, text, barva, dotaz |
| [economy_pos_sales](tables/economy_pos_sales.md) | Prodeje kasy: jeden záznam na prodej, řádky jako JSON, revize |

Skupiny a tlačítka nemají vlastní seznam ani stavy (`hideFromNavigation`) —
spravují se z formuláře kasy a řídí se jejím stavem.

Tabulce zařízení `core_devices_devices` přidává doplněk sloupec
`pos_register` ([extension](extensions/core_devices_devices.jsonc)) — viz
[Kasa na zařízení](#kasa-na-zařízení).

## Kde to uživatel najde

**Prodej → Kasa** v hlavní navigaci otevře prodejní obrazovku v novém okně
(`/app/pos/`).

**Nastavení → Maloobchodní kasa → Kasy** (vlastní sekce doplňku, U2):

- **Seznam** (`RegistersViewer`): název, pokladna, úhrady, počet tlačítek.
- **Detail**: Přehled a záložka **Tlačítka** — skupiny s tlačítky, cenou,
  dotazem a důvodem, proč tlačítko dnes nejde prodat.
- **Formulář kasy** (`RegistersForm`): Základní údaje a záložka
  **Tlačítka** se sub-tabulkou skupin. Formulář skupiny (`GroupsForm`) má
  vlastní sub-tabulku tlačítek (`ButtonsForm`) — první vnořená sub-tabulka
  v dialogu sub-tabulky ([docs/edit-forms.md](../../../docs/edit-forms.md)
  kap. 15.4). Nová skupina po **Přidat** zůstane otevřená, aby se pod ní
  hned zakládala tlačítka; pořadí skupin i tlačítek se mění šipkami.

**Nastavení → Zařízení → záložka Kasa** ve formuláři zařízení — která kasa
se na zařízení otevře ([Kasa na zařízení](#kasa-na-zařízení)).

## Pravidla kasy (`RegisterDocument`)

Platí pro kasu v Konceptu, V opravě a V pořádku; odchod do archivu a koše
hlídá jen název.

| Pravidlo | Kód chyby |
|---|---|
| Název je povinný a jedinečný mezi nesmazanými kasami (U12) | `required`, `duplicate` |
| Pokladna je povinná, existuje a není v archivu ani v koši | `required`, `invalid`, `cash_desk_not_live` |
| Pokladna je v domácí měně — ceny položek jinou měnu nemají (U3) | `cash_desk_currency` |
| Aspoň jedna úhrada: hotově nebo kartou (U4) | `no_payment` |
| Kartou jen s výchozím terminálem pokladny V pořádku, který má osobu pro saldokonto — hlídá se **až při přechodu do V pořádku** (U4) | `card_terminal_missing`, `card_terminal_partner` |

Výchozí terminál čte `PartnerBalanceResolver::defaultCashDeskTerminal()`
(`docs.core`) — totéž pravidlo, podle kterého se úhrada kartou účtuje; kasa
dotaz neopisuje.

## Stav kasy řídí skupiny a tlačítka

Kasa má stavy číselníku (`core.system.docStatesArchive`). Skupiny
a tlačítka jdou měnit **jen u kasy v Konceptu a V opravě** (U8):
`GroupLockProvider` a `ButtonLockProvider` (potomci
`Core\Document\AbstractParentStateLockProvider`; tlačítko hledá kasu ob
jednu úroveň přes skupinu) odmítnou uložení, smazání i přesun řádku —
chyba `locked`, u přesunu 422 `DOCUMENT_LOCKED`. Prodejní obrazovka bude
nabízet kasu V pořádku i V opravě, takže úprava tlačítek provoz nezastaví.

Skupina ani tlačítko nejde přesunout pod jiného rodiče (`invalid`). Pořadí
nového řádku dává `Document::assignOrderPosition()` — na konec rodiče.
Smazání skupiny smaže její tlačítka v téže transakci (`childTables`).

## Tlačítko a prodejnost položky

Tlačítko nese **položku**; cena je na položce (D13), tlačítko ji nedrží.

- **Text** je nepovinný, nejvýš 40 znaků; prázdný = název položky, takže
  přejmenování položky se projeví samo (U6).
- **Dotaz** je jedna volba (`economy.pos.buttonAsks`): nic / množství /
  cena. Nezávisí na tom, jestli obsluha smí cenu měnit (U5).
- **Barva** je klíč z osmi (`economy.pos.buttonColors`, výchozí šedá).
  Odstíny pro světlý a tmavý vzhled přidá task prodejní obrazovky (U7).
- Stejná položka smí být na víc tlačítkách téže kasy (U11).

**Jestli tlačítko dnes jde prodat, říká jen `ButtonAvailability`** —
seznam tlačítek, uložení tlačítka, převzetí a příště prodejní obrazovka se
ptají jí, pravidlo se nikde neopisuje. Vrací `ButtonItemState` s cenou
k dnešku a nejvýš jedním důvodem (první, který platí):

| Důvod | Kdy |
|---|---|
| `itemMissing`, `itemTrashed`, `itemArchived` | položka neexistuje, je v koši, v archivu |
| `notYetValid`, `expired` | dnešek je mimo platnost položky |
| `noVatGroup` | plátce a položka nemá daňovou skupinu |
| `noVatCode`, `noVatRate` | skupina nemá k dnešku kód DPH / kód nemá sazbu |
| `noPrice` | položka nemá cenu a tlačítko se na ni neptá |

- **Plátce** je zdroj dat, kde `economy.vatAgenda` není výslovně vypnutá.
  U neplátce se daňová skupina neřeší (D13).
- **Cena**: u plátce cena s DPH — uložená, jinak dopočtená z ceny bez DPH
  sazbou skupiny k dnešku; u neplátce cena položky, jak je.
- Položky se čtou **hromadně** (`preload()` = jeden dotaz na seznam), ne
  dotazem na tlačítko.

**Při uložení** (`ButtonDocument`) se prodejnost hlídá jen u **nové nebo
změněné položky** — chyba na poli `item` s kódem `item_<důvod>`. Změna
dotazu u položky bez ceny dá `item_noPrice` na poli `ask`.

**Položka, která přestala být prodejná** (archiv, konec platnosti, odebraná
skupina nebo cena), kase v ničem nebrání (U9): tlačítko zůstane, jde dál
upravovat, v seznamu tlačítek má štítek s důvodem a prodejní obrazovka ho
nenabídne.

## Převzetí tlačítek z jiné kasy

Akce záznamu `copyButtons` (`Actions\CopyButtonsAction`, U10) — tlačítko
**Převzít tlačítka** v detailu kasy v Konceptu a V opravě, pokud existuje
jiná kasa mimo koš s aspoň jednou skupinou.

- Dialog nabídne zdrojové kasy s počty skupin a tlačítek. Má-li kasa už
  skupiny, upozorní, že opakované převzetí je zdvojí.
- Skupiny s tlačítky **přibudou za stávající** v pořadí zdroje. Nic se
  nepřepisuje ani nemaže a vazba mezi kasami nevzniká (D5) — pozdější
  změna zdroje se do cíle nepropíše.
- Zapisuje cestou dokumentů skupiny a tlačítka v **jedné transakci**
  (`NestedTransaction` + gateway bez vlastní transakce): platí pořadí,
  pravidla i zámek podle stavu kasy a chyba uprostřed nezapíše nic.
- Tlačítko, které by dnes založit nešlo, se nepřevezme; výsledek řekne
  kolik a proč („Nepřevzatých tlačítek: 2 — bez ceny (1×), položka je
  v archivu (1×)“). Skupina vznikne i bez tlačítek.

## Texty

| Katalog | Co nese | Čte |
|---|---|---|
| `economy.pos.texts` | důvody neprodejnosti (`reason.*` štítek, `refuse.*` věta chyby), texty akce převzetí (`copy.*`), chyby prodeje (`sale.*`) a úhrady (`pay.*`) | `Texts::of()` |
| `economy.pos.viewerDetailLabels` | seznam a detail kasy | `RegistersViewer` |
| `economy.pos.formTexts` | nápovědy a popisky formulářů | `TableForm::formText()` |

`PosTextsTest` hlídá, že každý klíč `economy.pos.texts` má použití, česky
i anglicky stejné parametry a fallback v PHP shodný s holým `name`.

## Životní cyklus prodeje

```
otevření kasy ──▶ první řádek ──▶ průběžné ukládání ──▶ Zrušit prodej (záznam zmizí)
   (nic na serveru)   (UUID v prohlížeči,      (celý prodej + revize)   úklid po 7 dnech beze změny
                       první uložení ho založí)                          dokončení — až task s úhradou
```

- **Prodej patří prohlížeči a kase** (U17): UUID vzniká v prohlížeči, který
  si ho pro kasu pamatuje (`localStorage`, na zařízení a zdroj dat). Po
  obnovení stránky se prodej vrátí ze serveru; jiný prohlížeč nebo jiná
  kasa ho nevidí.
- **Na serveru vznikne až prvním uložením** (U13), ne otevřením kasy —
  prázdná obrazovka nic nezakládá.
- **Ukládá se průběžně a celý** (D6, U14): každá změna řádků pošle celý
  prodej s revizí, ze které okno vychází. Běží nejvýš jedno uložení; co se
  mezitím změní, jde dalším.
- **Výpadek prodej nezastaví** (D7): obrazovka ukáže „neuloženo“, zkouší to
  znovu (2 s, 5 s, 10 s, pak po 30 s) a obsluha pokračuje. Opakované
  odeslání týchž řádků server přijme bez zápisu.
- **Dvě okna nad jedním prodejem se nepřepíšou** (U15): okno se starou
  revizí a jinými řádky dostane stav ze serveru a obsluha oznámení.
- **Cena řádku se do konce prodeje nemění** (U16): server ji určí při
  vzniku řádku a podle klíče řádku ji dál drží.
- **Konec:** Zrušit prodej (po potvrzení, záznam zmizí — U21), úklid
  opuštěných prodejů po 7 dnech (U18), nebo dokončení úhradou (stav `done`
  nastaví až task s úhradou — do té doby prodej dokončit nejde).

## Prodej na serveru (`Sale\`)

Rozpracovaný prodej drží **server** (`tasks/pos-sale-screen.md`, #222 D6,
D7, U13–U21); prodejní obrazovka je miniaplikace `pos` a se serverem mluví
jen přes operace `PosApi` (`GET|POST /_ui/mini-apps/pos/op/<operace>`).
Třída `PosApi` jen rozděluje operace a čte tvar vstupu, pravidla jsou ve
službách bez HTTP.

| Operace | Metoda | Co dělá |
|---|---|---|
| `registers` | GET | kasy k výběru podle zařízení (`deviceId` z mostu, nepovinné) — jen ty, na kterých jde prodávat |
| `open` | GET | kasa, skupiny s **prodejnými** tlačítky, rychlé bankovky měny a rozpracovaný prodej podle UUID |
| `save` | POST | celý prodej s revizí → potvrzený stav s částkami k úhradě, nebo stav ze serveru |
| `cancel` | POST | zrušení rozpracovaného prodeje (záznam zmizí) |
| `search` | GET | hledání položek: `q` = text, `exact=1` = přesná shoda EAN, kódu nebo SKU (čtečka) |

- **Kasa prodává V pořádku i V opravě** (`RegisterDocument::SELLING_STATES`,
  čte `Sale\Registers`); jiná se neotevře ani neuloží.
- **Řádky potvrzuje `Sale\SaleRows`** — čistá třída nad vstupem obrazovky,
  uloženými řádky a `ButtonAvailability`. Řádek nese klíč od prohlížeče:
  známý řádek si drží položku, text, jednotku i cenu z okamžiku vzniku
  (cena se do konce prodeje nemění, ani když položka zdraží nebo přestane
  jít prodat), nový dostane cenu položky k dnešku a položka musí jít prodat.
  Cenu od obsluhy server přijme jen na kase s `allow_price_change`,
  u tlačítka s dotazem na cenu a u položky bez ceny; jinak vstup odmítne.
  Nový řádek bez tlačítka (z hledání a čtečky) přijme jen kasa se zapnutým
  hledáním (`button_required`).
  Množství je kladné, nejvýš 3 desetinná místa; částku řádku počítá
  `DocRowCalculator::computePrice()`.
- **Uložení (`Sale\SaleService`) není chyba, ale stav:** `saved`,
  `conflict` (na serveru je jiná revize s jinými řádky — nic se nepřepsalo,
  odpověď nese stav ze serveru), `missing` (prodej zrušilo jiné okno nebo
  úklid) a `done` (dokončený prodej uložit ani zrušit nejde). Opakované
  odeslání týchž řádků je `saved` bez zápisu. Chyba vstupu (neplatný řádek,
  nedovolená cena, cizí kasa `sale_register_mismatch`) je 422.
- **Částku k úhradě dává server (`Sale\Payables`, U30, U32).** Rozpracovaný
  prodej v odpovědi `open` i `save` nese `payables` — pro hotovost a kartu,
  jestli způsob jde použít, a částku. Zaokrouhlení je pravidlo dokladu
  (`TotalRoundingAuto::modeFor()` + `RoundingModes::apply()`: hotovost
  v korunách na celé koruny, karta na haléře), prodejní obrazovka ho
  nepočítá. Karta jde použít, jen když ji kasa přijímá a pokladna má výchozí
  platební terminál V pořádku s osobou pro saldokonto — kasa V opravě tu
  kontrolu při uložení nemá, proto se dělá při každém otevření a důvod jde
  slovy (`register.cardRefusal`, `payables.card.reason`). Rychlé bankovky
  (`quickCash` v odpovědi `open`) jsou z cfgItem `economy.pos.quickCash`
  podle měny; měna bez záznamu je nemá.
- **Hledání (`Sale\ItemSearch`, U25, U26)** je jedno pro psaní obsluhy i pro
  čtečku. Text hledá přes `SearchCondition` v názvu, kódu, SKU a EAN mezi
  živými položkami (přesná shoda kódu první); `exact=1` porovnává EAN, kód
  a SKU celé a najde i položku v archivu, aby obrazovka řekla důvod. Účetní
  položky a koš se nehledají nikdy. Cenu a prodejnost dává
  `ButtonAvailability` hromadně — dotaz na nalezená id a načtení položek,
  počet dotazů nezávisí na počtu výsledků; neprodejná položka se vrací
  s důvodem, položka bez ceny jako prodejná s `price: null` (cenu zadá
  obsluha). Nejvýš 30 položek, víc hlásí `more`. Kasa s vypnutým hledáním
  operaci odmítne (`search_disabled`).
- **Zapisuje jen `Sale\SaleStore`:** první uložení hlídá unikátní UUID,
  další je jeden podmíněný `UPDATE … WHERE revision = <výchozí> AND state =
  'open'`. Prodej patří kase, kterou vznikl.
- **Úklid:** `shpd-ds pos-sales-prune [--days=7]` (cron `daily`, jen ve
  stavu `active`) maže rozpracované prodeje beze změny 7 dní.

## Prodejní obrazovka (frontend)

Komponenta miniaplikace `pos` — vstup `frontend/src/miniApps/pos/Pos.svelte`,
řádek registru `miniApps/index.js`. Texty jsou ve slovníku frontendu pod
klíči `posApp.*`; texty ze serveru (důvody, chyby) v katalogu doplňku.

**Logika obrazovky bez DOM** je ve frontendu v `frontend/src/miniApps/pos/`
(testy `frontend/tests/Unit/pos/`): `money.js` (částky v haléřích a množství
v tisícinách — místní celek je předběžný, platí server), `saleRows.js`
(slučování řádků, − / +, úprava), `saleSync.js` (stav prodeje, fronta
ukládání a převzetí stavu ze serveru), `registerChoice.js` (pořadí výběru
kasy a paměť prohlížeče), `wedgeScanner.js` (čtečka v režimu klávesnice)
a `itemSearch.js` (co s načteným kódem, běh hledání se zdržením psaní
a zahozením staršího výsledku).
**Obrazovka** je `Pos.svelte` s dílčími komponentami tamtéž: výběr kasy
(`PosRegisterChoice`), dlaždice tlačítek po skupinách (`PosTiles`), řádky
prodeje s − / + (`PosRows`), celkem se Zrušit prodej a zatím neaktivním
Zaplatit (`PosTotal`), dotaz tlačítka na množství nebo cenu (`PosAskDialog`)
a úprava řádku (`PosRowDialog`). Množství a cena se zadávají sdílenou
číselnou klávesnicí `components/ui/NumberPad.svelte` (logika
`utils/numberPad.js`), hardwarová klávesnice funguje také. Rozložení řídí
změřená plocha (`screenLayout.js`): dva sloupce od šířky `48rem`, když je
plocha širší než vyšší, jinak řádky nahoře a tlačítka dole. Tlačítka
a prodej se obnovují při návratu do okna a jednou za 5 minut; rozepsané
řádky ani otevřený dialog obnova nepřepíše. Barvy dlaždic jsou tokeny
`--shpd-color-tile-<klíč>-bg` / `-text` ve `styles/variables.css` pro oba
vzhledy — klíče číselníku `buttonColors`, tokeny, dvojice v
`scripts/check-contrast.py`, `tileColors.js` a třídy dlaždic drží pohromadě
`PosModuleTest`.

**Hledání a čtečka** (jen kasa se zapnutým hledáním): tlačítko Hledat otevře
`PosSearchDialog` — psaní hledá text, Enter zkusí přesnou shodu kódu.
Čtečka vede do téhož hledání dvěma cestami: událost mostu `shipard:scan`
(`onScan()` je přihlášený jen při otevřené kase s hledáním) a režim
klávesnice (rychlý sled znaků zakončený Enterem mimo textové pole; Enter
čtečky se spolkne, aby nestiskl tlačítko s fokusem). Jediná prodejná shoda
se přidá, jediná neprodejná řekne důvod, víc shod nebo žádná otevře hledání
s načteným textem. V otevřeném dialogu množství, ceny nebo zrušení prodeje
čtečka nic nepřidá. Položka z hledání jde stejnou cestou jako tlačítko
(`itemAsButton()`): bez ceny se zeptá na cenu, stejná položka se slučuje
do řádku.

## Kasa na zařízení

Která kasa se otevře, říká pořadí (U24): **kasa zařízení → naposledy použitá
v prohlížeči → jediná kasa → obrazovka s výběrem**. Kasu jde přepnout jen
s prázdným prodejem a jen když ji neurčilo zařízení.

- **Nastavení → Zařízení → záložka Kasa** (`Device\DeviceRegisterFormTab`,
  bod rozšíření `formTabs`): výběr kasy do sloupce `pos_register`. Nabízí
  kasy mimo archiv a koš; vybraná kasa v nabídce zůstává, i když už
  neprodává. Bez jediné kasy se záložka neukáže.
- **Kasa zařízení je pevná** (U22): operace `registers` vrátí jen ji
  a `fixed` — obrazovka ji otevře a jinou vybrat nedá.
- **Pokladna zařízení kasu nepřebíjí** (U23, `cash_desk` z
  `economy.codebooks`): bez vyplněné kasy jen zúží nabídku na kasy té
  pokladny (`deviceCashDesk` = název pokladny; jediná kasa se otevře, ale
  nezamkne). Pokladna, která neexistuje nebo je v koši, se nepočítá.
- **Kasa a pokladna zařízení si nesmí odporovat:** uložení zařízení s kasou
  jiné pokladny odmítne `Device\DeviceRegisterHandler` (`beforeSave`,
  hláška nad poli). Kontroluje se jen změna kasy nebo pokladny — zařízení,
  kterému kasa zmizela, jde dál ukládat. Opačný směr (změna pokladny u kasy,
  na kterou zařízení ukazuje) se nehlídá; při otevření pak platí kasa.
- **Kasa, na které nejde prodávat** (Koncept, archiv, koš, zmizela resetem
  zdroje dat — zařízení reset přežívají, kasy ne), platí jako nevyplněná
  a nabídka to říká (`fixedUnavailable`): výběr kasy ukáže upozornění, při
  otevření jediné kasy bez výběru oznámení.
- **`deviceId` je nápověda, ne oprávnění:** čte ho jen `Device\DeviceSettings`
  podle aktivního zařízení; neznámé, zneplatněné nebo špatně zapsané
  zařízení nabídku nemění a není chyba. `open`, `save` ani `search` se na
  zařízení neptají — kasu smí otevřít každý přihlášený uživatel.
- **Frontend:** `deviceIdFromBridge()` v `registerChoice.js` čte `deviceId`
  z `info` mostu; bez mostu, při chybě a po 2 s bez odpovědi pokračuje bez
  zařízení. V prohlížeči bez nativní aplikace se tedy nic neposílá.

## Co zatím není

- Úhrada, prodejka, účtenka a tisk — další task; do té doby je Zaplatit
  neaktivní a prodej nejde dokončit.
- Vynucení kasy zařízení na serveru — `deviceId` je nápověda (výše).
- Návod pro uživatele v `help/`.
- Datové sady a převod nastavení kasy ze starého Shipardu — kasa nemá
  přirozený klíč ani původ záznamu.

## Testy

- `tests/Unit/Module/Economy/Pos/` — modul a tabulky, dokumenty, zámky,
  prodejnost, viewer, formuláře, texty, akce převzetí, operace miniaplikace
  a úklid; `Sale/` — řádky prodeje, uložení a souběh, otevření kasy, zápis,
  hledání položek; `Device/` — čtení kasy a pokladny zařízení, kontrola
  při uložení zařízení, záložka Kasa.
- `tests/Integration/Pos/` — smazání skupiny s tlačítky, pořadí a přesun,
  zámek potvrzené kasy, převzetí tlačítek, prodej přes runner miniaplikací
  (`SalesTest`), kasa na zařízení přes formulář zařízení a operaci
  `registers` (`DeviceRegisterTest`). Zapisují, proto jen nad zdrojem dat
  třídy `free` se zapnutým doplňkem; jinak se přeskočí.
- `frontend/tests/Unit/pos/` — čisté funkce obrazovky (částky, řádky,
  ukládání a souběh, výběr kasy, rozložení, čtečka v režimu klávesnice,
  hledání); `frontend/tests/Unit/numberPad.test.mjs` — číselná klávesnice.
