# Modul: Maloobchodní kasa (economy.pos)

**Doplněk** (`"kind": "addon"`, #170) — maloobchodní prodej přes kasu
s tlačítky položek (#222). Hotové jsou čtyři celky:

- **nastavení** (`tasks/pos-registers.md`) — číselník kas a jejich skupin
  s tlačítky;
- **prodejní obrazovka** (`tasks/pos-sale-screen.md`) — miniaplikace `pos`
  na `/app/pos/`: obsluha vybere kasu a tlačítky, hledáním nebo čtečkou
  skládá prodej, který je průběžně uložený na serveru;
- **úhrada** (`tasks/pos-payment.md`) — hotově nebo kartou; potvrzení
  založí prodejku V pořádku a prodej dokončí v jedné transakci, účtenka
  a zásuvka jdou přes nativní aplikaci, dnešní prodeje jsou na obrazovce;
- **účtenka v prohlížeči** (`tasks/pos-browser-receipt.md`) — náhled
  účtenky na kase a tisk přes dialog prohlížeče v šířce 80 nebo 58 mm,
  z téže šablony jako účtenka pro tiskárnu.

Doplněk se **nabízí na stránce Doplňky** (Nastavení → Aplikace) a zapíná
ho administrátor zdroje dat; z konzole `shpd-ds ds-module enable
economy.pos`. Kontrolu před vypnutím nemá: hotové prodejky jsou běžné
doklady modulu `docs.cashRegister` a na doplňku nezávisí, kasy, tlačítka
i prodeje zůstávají v databázi a po zapnutí jsou zpět. Rozpracované prodeje
po vypnutí nikdo neuklízí (úloha `pos-sales-prune` patří doplňku) — uklidí
se po opětovném zapnutí.

Návod pro uživatele: `help/pokladna/kasa-nastaveni.md`,
`help/pokladna/kasa-prodej.md` a `help/pokladna/kasa-tisk-uctenky.md`.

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
- `docs.cashRegister` — prodejky, kterými se prodej účtuje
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
hlídá jen název a kód.

| Pravidlo | Kód chyby |
|---|---|
| Název je povinný a jedinečný mezi nesmazanými kasami (U12) | `required`, `duplicate` |
| Kód je přirozený klíč kasy (`exchangeKey`, #224 U1): tvar `RecordCode`, nejvýš 40 znaků, jedinečný i proti koši; uložený kód nejde vymazat | `invalid_value`, `duplicate`, `required` |
| Pokladna je povinná, existuje a není v archivu ani v koši | `required`, `invalid`, `cash_desk_not_live` |
| Pokladna je v domácí měně — ceny položek jinou měnu nemají (U3) | `cash_desk_currency` |
| Aspoň jedna úhrada: hotově nebo kartou (U4) | `no_payment` |
| Šířka účtenky je z číselníku `economy.pos.receiptWidths` — 80 nebo 58 mm (U49) | `invalid` |
| Kartou jen s výchozím terminálem pokladny V pořádku, který má osobu pro saldokonto — hlídá se **až při přechodu do V pořádku** (U4) | `card_terminal_missing`, `card_terminal_partner` |

Kód kasy bez hodnoty složí při uložení `RegisterCodeGenerator` z názvu
(`Prodejna` → `prodejna`, obsazený → `prodejna-2`); **vyplněný kód se
nepřepisuje**, takže přejmenování kasy ho nemění. Kasám založeným před
zavedením kódu ho při `ds-upgrade` doplní `RegisterCodeProvisioner`
(`provisioners` modulu nad `RegisterCodeBackfill`) — druhý běh nic nemění.
Obsluha kasu dál rozlišuje názvem; kód slouží datovým sadám.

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

## Kasy v datové sadě (`Dataset\`)

Doplněk přidává do datové sady sekci **`posRegisters/`** (#224 U6–U9) —
bod rozšíření `datasetSections`, třída `Dataset\PosRegistersSection`.
Jádro sekci nezná: `dataset-seed` a `dataset-dump` ji berou z registru
sekcí modulů aktivních ve zdroji dat a sada si o doplněk říká polem
`addons` v manifestu (`docs/datasets.md`).

Hotová sada na vyzkoušení kasy je demo sada **`prodejna`**
(`demo/datasets/prodejna/`, #224): 40 položek, dvě pokladny a dvě kasy —
po nahrání jde hned prodávat a ke čtečce je připravená stránka
s čárovými kódy `demo/datasets/stories/prodejna/carove-kody.html`. Co
sada nese a co má po nahrání sedět: `demo/datasets/README.md`.

Jeden soubor = jedna kasa i se skupinami a tlačítky, formát
`shpd.dataset.posRegister.v1` (schéma v `schemas/`, ručně psané `.jsonc`
a z něj generované `.json`; názvy polí drží `Dataset\RegisterEnvelope`):

```jsonc
{
  "format": "shpd.dataset.posRegister.v1",
  "register": {
    "code": "hlavni-kasa", "name": "Hlavní kasa", "cashDesk": "POK",
    "state": "confirmed", "payCash": true, "payCard": true
  },
  "groups": [
    { "name": "Nápoje", "buttons": [
      { "item": "KAVA", "color": "blue" },
      { "item": "CAJ", "label": "Čaj velký", "ask": "quantity" }
    ] }
  ]
}
```

- **Pokladna a položka kódem** (přirozený klíč tabulky), kasa svým kódem.
  Pořadí skupin a tlačítek je pořadí v souboru.
- **Stav** `draft` / `confirmed` / `archived`; V opravě se přenáší jako
  `confirmed`, kasa v koši vůbec. Chybějící pole kasy = výchozí hodnota
  sloupce, u tlačítka výchozí barva a dotaz.
- **Export** (`RegisterExporter`) píše kasu celou, tlačítko bez výchozích
  hodnot. Kasa bez kódu, kasa s pokladnou bez kódu a tlačítko s položkou
  bez kódu se nepřenášejí a export varuje.
- **Nahrání** (`RegisterSeeder`) jde cestou dokumentů: kasa v Konceptu →
  skupiny → tlačítka → cílový stav, **soubor v jedné transakci**
  (`NestedTransaction` + gateway bez vlastní transakce). Zámky se
  neobcházejí a kasa s kartou bez výchozího terminálu pokladny do
  V pořádku nejde — chyba souboru, nic nezůstane.
- Neznámá pokladna nebo položka je chyba souboru ještě před zápisem.
  **Kasa s kódem, který zdroj dat už má (i v koši), se přeskočí** — sada
  kasu nepřepisuje.
- **Neprodejná položka tlačítku nebrání** (U8): tlačítko vznikne a nahrání
  varuje důvodem z `ButtonAvailability`. Dokument tlačítka k tomu čte
  značku `ButtonDocument::DATASET_KEY` (`_dataset`) — přeskočí jen kontrolu
  prodejnosti a do databáze ji nepustí; formulář ji poslat nemůže.

Platební terminály a brány nese sekce `setup/` jádra (soubor
`payment_terminals.jsonc`, nahrává se až po osobách).

## Automatický průchod kasy (`Dataset\E2e\`)

Sekce `posRegisters` nabízí **průchod v prohlížeči** (#224 U18–U25,
`tasks/dataset-e2e-pos.md`): `PosRegistersSection` implementuje
i `DatasetWalkthrough`, takže `shpd-ds dataset-e2e demo/datasets/prodejna`
sadu nahraje, projde kasu v Chromiu a výsledek ověří na serveru.
Obecný kontrakt: `docs/test-corpus.md` § 19 → Průchod sekce modulu.

- **Scénář** `tests/e2e/pos-walkthrough.spec.mjs` (čisté funkce
  `tests/e2e/lib/pos.mjs`, testy `pos.test.mjs` v `npm run test:unit`):
  15 kroků `pos:<krok>` — `choose`, `tiles`, `prices`, `search`,
  `scanner`, `reload`, `cash`, `card`, `lost-response`, `cancel`, `today`,
  `stand`, `tablet`, `phone`, `numbers`. Názvy tlačítek a ceny čte ze
  sady; **částky, které má obrazovka a účtenka ukázat, jsou zapsané
  ručně** (jinak by scénář jen opakoval výpočet aplikace). Tisk zachytí
  přepsáním `window.print`, čtečku píše klávesnicí, ztracenou odpověď
  úhrady dělá zahozením jedné odpovědi `pay`. Obrazovku čte jen přes
  testidy (`docs/frontend.md` → Miniaplikace Kasa).
- **Co průchod udělal**, zapisuje do `walkthrough.json` jako `performed`:
  zaplacené prodeje (kasa, úhrada, částka, číslo a id prodejky, řádky)
  a počet zrušených — tvar čte `PerformedSales::fromArray()`, nečitelný
  je chyba ověření.
- **Ověření na serveru** `WalkthroughChecks::run()` nad snímkem
  `SalesSnapshotReader` (prodejky se zdrojem `pos`, jejich řádky, deník,
  prodeje kasy, kasy, terminály): šest kontrol — `pos.receipts` (právě
  prodejky scénáře; chybějící i navíc), `pos.content` (částka, úhrada,
  řádky), `pos.state` (V pořádku a zaúčtováno), `pos.journal` (deník
  má řádky, žádný chybový a je vyrovnaný), `pos.card` (úhrada kartou s osobou
  terminálu), `pos.sales` (dokončené prodeje s prodejkou, zrušené bez).
  Dvojí úhradu téhož prodeje tak pozná i tehdy, když obrazovka vypadá
  v pořádku.
- Průchod **vždy přeseedovává** — pouští se jen nad zdrojem dat k tomu
  určeným; testovací kolo má vlastní (`testovací kolo — prodejna`,
  `docs/test-corpus.md` § 21) a `shpd-server test-round --only datasets
  --dataset prodejna` pustí jen průchod kasy.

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
                       první uložení ho založí)                          úhrada → prodejka, prodej dokončený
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
  opuštěných prodejů po 7 dnech (U18), nebo úhrada: operace `pay` založí
  prodejku a prodej dokončí (stav `done`, níže „Úhrada“). Dokončený prodej
  už nejde uložit, zrušit ani uklidit.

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
| `pay` | POST | úhrada: prodejka V pořádku a dokončení prodeje v jedné transakci |
| `search` | GET | hledání položek: `q` = text, `exact=1` = přesná shoda EAN, kódu nebo SKU (čtečka) |
| `sales` | GET | dnešní dokončené prodeje kasy se stavem prodejky (`register`) |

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

## Úhrada (`Sale\SalePayment`)

Operace `pay` (`sale`, `register`, `revision`, `method` = `cash` | `card`,
`amount` = částka, kterou obsluha viděla) udělá z prodeje **prodejku
V pořádku** a prodej dokončí (`tasks/pos-payment.md`, #222 D7, U33–U38).

- **Prodejka vzniká výměnným formátem** — `Sale\SaleDocumentBuilder` složí
  pokyn `cashRegisterDocument` a uloží ho `DocumentApplier` (port
  `Sale\SaleDocuments`, skutečný `ApplierSaleDocuments`). Kasa říká pokladnu,
  úhradu, dnešní datum, režim DPH (plátce z ceny s DPH, neplátce bez DPH)
  a z řádků položku, text, množství a cenu; kód DPH, jednotku, pohyb, číslo
  z řady pokladny a autora (přihlášený uživatel) doplní doklad. Žádné
  skládání hlavičky a řádků mimo applier.
- **Původ prodejky je prodej:** `source.kind = "pos"`, `source.ref` = UUID
  prodeje (`docs.core.sourceKinds`). Idempotence pokynu je druhá pojistka
  proti dvojí prodejce.
- **Jedna transakce** (U33): zámek původu prodejky (drží se přes commit) →
  prodej znovu se zámkem řádku → prodejka → přesná shoda částky → dokončení
  prodeje. Cokoli z toho selže, vrátí se vše — i číslo z řady.
- **Výsledek je stav:** `paid` (i pro **už dokončený** prodej — s touž
  prodejkou, takže opakovaná úhrada po ztracené odpovědi nic nezaloží, U34),
  `conflict` (jiná revize, nebo server počítá jinou částku k úhradě, než
  obsluha viděla — U35; odpověď nese stav ze serveru), `missing`, `refused`
  (prodejku nejde vystavit; `details` s důvody u řádků prodeje `rows.<n>`,
  jinak `_form` — slovy dokladu, U38) a `busy` (tentýž prodej právě platí
  jiné volání). Chyba vstupu (kasa neprodává, cizí kasa, prázdný prodej
  `sale_empty`, úhrada, kterou kasa nepřijímá `method_unavailable`) je 422.
- **Nejdřív prodej, potom kasa** (U44, `tasks/pos-browser-receipt.md`):
  dokončený prodej uvedené kasy vrací `paid` dřív, než se ověří, jestli
  kasa smí prodávat — opakování po ztracené odpovědi dostane prodejku
  i u kasy, která je mezitím v archivu, v koši nebo není. Rozpracovaný
  prodej na takové kase zaplatit nejde a prodej jiné kasy je chyba vždy.
- **Částka prodejky = viděná částka na haléř.** Viděná částka jde do pokynu
  jako kontrolní součet (`totals.totalAmount`) a po uložení se porovná
  s hlavičkou přesně — kontrolní součet pokynu má toleranci haléře, úhrada
  žádnou.
- **Položka, která přišla o sazbu DPH, úhradu zastaví** (U37): řádek by se
  jinak tiše prodal se základní sazbou (`ButtonAvailability::vatReason()`).
  Archiv položky, konec platnosti ani změna ceny úhradě nebrání — řádek už
  v prodeji je.
- **Dokončený prodej** nese prodejku, způsob úhrady, zaplacenou částku a čas
  (`economy_pos_sales`); operace `open` ho vrací bez řádků s výsledkem
  (`sale.paid`), takže obnovená stránka ukáže výsledek, ne prázdný prodej.
  Přijatá hotovost se neukládá.
- **Evidence tržeb** se řídí dokladem: prodejka vzniká v transakci, tržba se
  jen zařadí a odešle ji fronta — úhrada na odeslání nečeká (D8).
- Úhrada potřebuje registr dokumentů, definice tabulek a dispečera událostí
  z `MiniAppContext`; bez nich končí výjimkou, ne prodejkou bez zaúčtování.

## Dnešní prodeje (`Sale\TodaySales`)

Operace `sales` vrací dokončené prodeje **jedné kasy** za dnešek zdroje dat
(U42), nejnovější první: `{date, sales: [{uuid, completedAt, docId,
docNumber, amount, method, receipt}], more}`.

- **Jeden dotaz** nad dokončenými prodeji (index `idx_register_done`) se
  stavem dokladu přes `LEFT JOIN`. Hranice dne `[dnes 00:00, zítra 00:00)`
  jdou parametrem z času kontextu — v SQL není funkce času.
- **Stav prodejky** `receipt` je odvozený ze stavu dokladu: `ok` (V pořádku),
  `cancelled` (Storno), `deleted` (koš), `edited` (Koncept, V opravě),
  `missing` (doklad už není — `docId` je pak `null`). Stornovaný a smazaný
  prodej v seznamu **zůstává**; částku drží prodej, ne doklad.
- Nejvýš 500 prodejů (`more` říká, že jich bylo víc). Součty dne tu nejsou —
  budou v uzávěrce.
- Dokončené prodeje se nemažou (U43): `pos-sales-prune` uklízí jen
  rozpracované.

## Prodejní obrazovka (frontend)

Komponenta miniaplikace `pos` — vstup `frontend/src/miniApps/pos/Pos.svelte`,
řádek registru `miniApps/index.js`. Texty jsou ve slovníku frontendu pod
klíči `posApp.*`; texty ze serveru (důvody, chyby) v katalogu doplňku.

**Logika obrazovky bez DOM** je ve frontendu v `frontend/src/miniApps/pos/`
(testy `frontend/tests/Unit/pos/`): `money.js` (částky v haléřích a množství
v tisícinách — místní celek je předběžný, platí server), `saleRows.js`
(slučování řádků, − / +, úprava), `saleSync.js` (stav prodeje, fronta
ukládání a převzetí stavu ze serveru), `payment.js` (úhrada — způsoby
a částky ze serveru, Přijato a Vrátit, co s odpovědí `pay` a opakování
po výpadku), `registerChoice.js` (pořadí výběru
kasy a paměť prohlížeče), `wedgeScanner.js` (čtečka v režimu klávesnice)
a `itemSearch.js` (co s načteným kódem, běh hledání se zdržením psaní
a zahozením staršího výsledku) a `afterPay.js` (cesta tisku účtenky, tisk
a zásuvka po zaplacení — jednou za prodej).
**Obrazovka** je `Pos.svelte` s dílčími komponentami tamtéž: výběr kasy
(`PosRegisterChoice`), dlaždice tlačítek po skupinách (`PosTiles`), řádky
prodeje s − / + (`PosRows`), celkem se Zrušit prodej a Zaplatit — u kasy
s tlačítky úhrady Hotově / Kartou — (`PosTotal`), obrazovka úhrady
(`PosPayment`), výsledek zaplaceného prodeje (`PosResult`), dotaz tlačítka
na množství nebo cenu (`PosAskDialog`) a úprava řádku (`PosRowDialog`).
**Po stisku Zaplaceno obrazovka neodejde, dokud neví, jak úhrada dopadla**:
při výpadku posílá totéž volání `pay` znovu, po chybě serveru se zeptá na
prodej přes `open` — podrobně `docs/frontend.md` → Miniaplikace Kasa.
**Tisk účtenky** má tři cesty a rozhoduje jen `afterPay.js`
`receiptPrintPath()` (U47): zařízení, které smí tisknout na účtenkovou
tiskárnu, tiskne **tiskovou úlohou** přes most nativní aplikace
(`submitPrintJob()`, tisk `docs.cashRegister.receiptPos`); obyčejný
prohlížeč **dialogem tisku** (`printReceiptInBrowser()` — struktura účtenky
ve vlastním dokumentu skrytého rámu, list v šířce `receipt_width` a výšce
obsahu, název dokumentu = číslo prodejky; `docs/frontend.md` → Účtenka
v prohlížeči); nativní aplikace bez účtenkové tiskárny netiskne a tlačítko
tisku nemá. U kasy s tiskem Vždy vyjde účtenka sama — v prohlížeči se sám
otevře dialog tisku (U48), jednou za prodej stejnou značkou jako tisková
úloha — jinak tlačítkem Vytisknout účtenku. Co prohlížeč vytiskl, kasa
neví: po zavření dialogu nic netvrdí a tlačítko zůstává (U50).
**Zásuvku** otevírá kasa s volbou Otevřít zásuvku při hotovosti po úhradě
hotově a jen tiskovou úlohou — z prohlížeče ji otevřít nejde a kasa to po
každém prodeji nehlásí (U51).
**Zobrazit účtenku** (`PosReceiptDialog`, U46) je ve výsledku úhrady
i v dnešních prodejích, i v prohlížeči: dialog načte účtenku prodejky jako
strukturu (`GET /_prints/docs.cashRegister.receiptPos/<id>?format=receipt`,
`docs/prints.md` § 13.9) a nakreslí ji sdílená
`components/receipt/ReceiptView.svelte` v šířce **Šířka účtenky** kasy
(`receipt_width`, 80 nebo 58 mm; v odpovědi `open` jako `receiptWidth`).
Je to tatáž účtenka jako na tiskárně — šablona je jedna. Účtenku má
prodejka V pořádku i stornovaná (`todaySales.js` `hasReceipt()`, U52);
prodejka v koši, v opravě a zmizelá ne. Šířka kasy tiskárnu v nativní
aplikaci neřídí, tu určuje profil tiskárny.
**Dnešní prodeje** (`PosTodaySales`) otevírá tlačítko v liště kasy: seznam
z operace `sales`, Zobrazit účtenku a Vytisknout účtenku u prodejky
V pořádku i stornované a Otevřít
v Shipardu — adresa záznamu hlavní aplikace
`/app/?viewer=docs.cashRegister.heads&record=<id>` v novém okně
(`docs/frontend.md` → Adresa záznamu). Množství a cena se zadávají sdílenou
číselnou klávesnicí `components/ui/NumberPad.svelte` (logika
`utils/numberPad.js`), hardwarová klávesnice funguje také. Rozložení řídí
změřená plocha (`screenLayout.js`): dva sloupce od šířky `48rem`, když je
plocha širší než vyšší, jinak řádky nahoře a tlačítka dole. Tlačítka
a prodej se obnovují při návratu do okna a jednou za 5 minut; rozepsané
řádky ani otevřený dialog obnova nepřepíše. Když obnova zjistí, že kasa
přestala prodávat, vrátí obrazovku na výběr kasy jen s prázdným prodejem
(`saleSync.js` `leavesRegister()`): řádky zůstávají a důvod řekne uložení,
výsledek zaplaceného prodeje zůstává, dokud obsluha nezačne nový (U44).
Barvy dlaždic jsou tokeny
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

- Účtenka v jiné šířce než 80 a 58 mm, s logem nebo vlastními texty,
  odeslání účtenky e-mailem, kód potvrzení evidence tržeb na účtence
  a zákaznický displej.
- Otevření zásuvky z prohlížeče a zpráva o tom, jak tisk přes dialog
  prohlížeče dopadl — prohlížeč ji stránce nedá.
- Účtenka v detailu prodejky hlavní aplikace: v prohlížeči tam zůstává
  A4 (U53).
- Vratka, storno z kasy a součty dne (uzávěrka) — prodejka se stornuje
  v Shipardu.
- Vynucení kasy zařízení na serveru — `deviceId` je nápověda (výše).
- Rozdělená úhrada, QR platba, propojení s platebním terminálem, slevy
  a zákazník na prodejce.
- Převod nastavení kasy ze starého Shipardu — kasa nemá původ záznamu.
- Datová sada nenese kasu zařízení ani rozpracované a dokončené prodeje;
  kasu, která ve zdroji dat už je, nepřepíše.

## Testy

- `tests/Unit/Module/Economy/Pos/` — modul a tabulky, dokumenty, zámky,
  prodejnost, viewer, formuláře, texty, akce převzetí, operace miniaplikace
  a úklid; `Sale/` — řádky prodeje, uložení a souběh, otevření kasy, zápis,
  hledání položek, částky k úhradě, pokyn prodejky, úhrada (`SalePaymentTest`
  — opakování, souběh, odmítnutí, selhání uprostřed) a dnešní prodeje; `Device/` — čtení kasy a pokladny zařízení, kontrola
  při uložení zařízení, záložka Kasa; `Dataset/` — export kas do sady
  a co nahrání rozhodne před zápisem; `Dataset/E2e/` — kontroly průchodu
  kasy nad snímkem, čtení `performed` a dotazy snímku.
- `tests/Integration/Pos/` — smazání skupiny s tlačítky, pořadí a přesun,
  zámek potvrzené kasy, převzetí tlačítek, prodej přes runner miniaplikací
  (`SalesTest`), úhrada se skutečným applierem a handlery dokladů
  (`PaymentTest` — vlastní pokladna s řadou, druhé spojení pro souběh,
  dnešní prodeje s hranicí dne, stornem a košem; test
  obsazeného zámku čeká 10 s), kasa na zařízení přes formulář zařízení a operaci
  `registers` (`DeviceRegisterTest`), kasy v datové sadě — nahrání, export
  a opakované nahrání (`DatasetRegistersTest`), kasa ze sady otevřená
  a zaplacená hotově i kartou (`PaymentTest`). Zapisují, proto jen nad zdrojem dat
  třídy `free` se zapnutým doplňkem; jinak se přeskočí.
- `frontend/tests/Unit/pos/` — čisté funkce obrazovky (částky, řádky,
  ukládání a souběh, úhrada a výpadek v každém jejím okamžiku, tisk
  a zásuvka jednou za prodej, výběr kasy,
  rozložení, čtečka v režimu klávesnice, hledání); `frontend/tests/Unit/numberPad.test.mjs` — číselná klávesnice;
  `frontend/tests/Unit/receiptRows.test.mjs` — řádky účtenky ze struktury nad společnými vzory;
  `frontend/tests/Unit/browserPrint.test.mjs` — list a běh tisku přes dialog prohlížeče.
