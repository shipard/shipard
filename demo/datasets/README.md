# Demo datové sady

Sady s „žitými“ daty pro ukázku aplikace (přehledy, saldokonto, výsledovka,
Dashboard) a pro screenshoty a videa webu (`shpd-web/docs/demo-scenare.md`).
Formát sady je týž jako u `dataset-dump` / `dataset-seed`
([`docs/datasets.md`](../../docs/datasets.md)); testovací sady z korpusu
dokladů (bez vazby na video) leží v [`tests/datasets/`](../../tests/datasets/).

Sada vzniká **generátorem z ručně psaného příběhu firmy** (#131 D3–D7):
příběh jsou pravidla, generátor je deterministicky rozvine na doklady,
zprávy a dokumenty. Výstupní složka sady se **needituje ručně** — změna
patří do příběhu a sada se přegeneruje. Vše je fiktivní od začátku: žádný
dump ani anonymizace ostrého zdroje dat, video i tento adresář jsou veřejné.

Příběh má **druh** (`kind` ve `story.jsonc`, #224 U10): `company`
(výchozí) je firma s obdobím a doklady, `register` je prodejna — jen
nastavení, položky a kasy, bez období a bez dokladů. Druhy se nemíchají;
každý má vlastní soubory příběhu (níže).

```
demo/datasets/
  build.py                 # vstupní bod generátoru
  templates/               # HTML šablony dokumentů spisovny (smlouva, pojistka, nájem)
  stories/<název>/         # příběh — ručně psané soubory (viz níže)
    build-state.json       # jen příběh firmy: hash HTML → PDF; generátor renderuje jen změněné
    carove-kody.html       # jen příběh prodejny: vygenerovaná stránka s čárovými kódy
  <název>/                 # vygenerovaná sada (manifest, setup/, persons/, items/, workOrders/, assets/, docs/, bank/, registry/, mail/;
                           # sada prodejny: manifest, setup/, persons/, items/, posRegisters/)
```

## Sady

| Sada | Příběh | Obsah |
|---|---|---|
| `it-servis/` | `stories/it-servis/` | Zelený Terminál s.r.o., malá IT firma, měsíční plátce DPH, leden–říjen 2026: 14 odběratelů (2 SK, 1 DE v EUR s přenesením daňové povinnosti), 136 vydaných faktur a zálohová faktura (4 koncepty v měsíci kotvy, 3 placené hotově; paušály, servisní práce každý měsíc, prodej hardware s maržou), 59 přijatých faktur od 8 dodavatelů jako zpracované zprávy s PDF (10 od nizozemského dodavatele cloudové zálohy v EUR se samovyměřením a anglickým PDF — #131 D28; jedna samostatná faktura velkoobchodu za server), 39 prodejek, 20 výdajových pokladních dokladů, 9 mzdových dokladů, 6 dokumentů spisovny (dvě smlouvy končí do 30 dnů), 3 otevřené návrhy faktur a e-mail s lhůtou pro kartu K vyřízení; **banka** (fáze 2a + D26): 20 výpisů dvou účtů (BU1 v CZK, BU2 v EUR pro slovenské a německého odběratele a úhrady dodavatele v EUR) s úhradami faktur podle chování odběratelů a dodavatelů (včas / pozdě / částečně s doplatkem / vůbec), 3 záměrně nespárovanými platbami (bez VS, překlep VS), výplatou mezd a odvody s vyrovnávacími interními doklady, poplatky, 6 převody z eurového účtu na korunový a otevíracím dokladem počátečního zůstatku 300 tis. — po seedu je většina pohledávek uzavřená, pár po splatnosti, saldokonto a přehled nespárovaných plateb mají co ukázat; **ekonomika** (D25): výnosy ≈ 2,09 mil., zisk ≈ 12 % výnosů, ve ztrátě jen červen (odměny) a srpen, zahraničí 17 % tržeb; **majetek** (fáze 2c, D41): karta serveru MA0001 pořízená fakturou velkoobchodu v únoru (150 000 Kč bez DPH, řádek pořízení s kartou), zařazená 14. 2. 2026, rovnoměrně v 1. odpisové skupině, účetně jako daňově po měsících — nic nezaúčtované, Odpisy za období nabídnou zaúčtování od února a hosting serveru je v Nákladech a výnosech karty |
| `prodejna/` | `stories/prodejna/` (druh `register`) | Svačinárna Žlutý Rohlík s.r.o., malý obchod s občerstvením, měsíční plátce DPH od 1. 1. 2026, doplněk **Maloobchodní kasa** (`economy.pos`): 40 položek s cenou s DPH (snížená i základní sazba, osvobozeno s nárokem, jedna cena jen bez DPH, zboží na váhu, dvě položky s dotazem na cenu, vratný obal jako účetní položka mimo DPH), z toho 24 s čárovým kódem EAN-13 z vnitřního rozsahu `20` a 16 bez tlačítka — jen hledání a čtečka; **vlastní daňová skupina**, která k 1. 1. 2027 mění kód ze snížené sazby na základní (varování #223 U37 na faktuře, na kase beze změny ceny); **dvě kasy** — Hlavní kasa (pokladna `POK`, hotově i kartou přes výchozí terminál, tisk vždy na 80 mm, hledání a změna ceny, zásuvka, pět skupin tlačítek ve všech osmi barvách) a Stánek (pokladna `STANEK`, jen hotově, tisk na požádání na 58 mm, dvě skupiny); odběratel pro vystavení faktury a provozovatel terminálu; bankovní účet; **žádné doklady** — prodejky vznikají až prodejem. Jedno tlačítko je záměrně neprodejné (položka bez ceny) a položka „Novinka“ nemá skupinu ani cenu |

## Generování

```bash
python3 demo/datasets/build.py                                   # stories/it-servis → it-servis/
python3 demo/datasets/build.py --anchor 2027-01-20 --out /tmp/it-servis-posun
python3 demo/datasets/build.py --verify-identities               # ARES / VIES (síť)
python3 demo/datasets/build.py --story prodejna                  # stories/prodejna → prodejna/ + carove-kody.html
python3 demo/datasets/build.py --story prodejna --verify-identities
```

Příběh prodejny (`register`) nemá PDF, stav sestavení ani souhrn
ekonomiky; `build.py` k němu navíc zapíše **stránku s čárovými kódy**
(`stories/<název>/carove-kody.html`, níže). `--anchor` u něj mění jen
`manifest.created`.

- Po sestavení `build.py` vypíše **souhrn ekonomiky příběhu** (#131 D25,
  `invoicegen/economy.py`): výnosy, náklady (mzdy, dodavatelé, pokladna,
  poplatky), výsledek a zisk v % výnosů, měsíce ve ztrátě, podíl zahraničních
  odběratelů, prodej a nákup zboží, počáteční / nejnižší / konečný zůstatek
  účtů, výnosy a náklady projektů a kartu majetku (vstupní cena, zařazení,
  plán účetních odpisů v okně a výsledek po jejich zaúčtování — fáze 2c)
  — ze stejných záznamů, ze kterých vznikají soubory. Cíle (zisk 8–15 %
  i po zaúčtování odpisů, ztrátové nejvýš 3 měsíce, zahraničí 10–20 %,
  zboží ≥ 1,15× nákup, BU1 začíná nejvýš na 300 tis. a nikdy pod nulou)
  hlídá `tools/invoice-generator/tests/test_economy.py` nad výchozí kotvou;
  změna částek v příběhu musí projít tímto testem.
- Druhý běh beze změny příběhu nic nezapíše (`git status` čistý): JSON se
  zapisuje jen při změně bajtů, PDF se renderuje přes Gotenberg
  (`GOTENBERG_URL`, `docs/render.md`) jen když se změní HTML nebo soubor
  chybí — hash drží `stories/<název>/build-state.json`. Chromium nedává
  bajtově stejné PDF, proto se PDF commitují a cache je součást repa.
- `--anchor` posune celou sadu v čase (D7): data příběhu jsou relativní
  ke kotvě (měsíc vůči měsíci kotvy, den v měsíci, splatnost ve dnech),
  `manifest.created` = kotva o půlnoci UTC, registrace DPH od prvního dne
  dat. Posunutá sada patří do dočasné složky (`--out`), do repa jen sada
  s výchozí kotvou. Posun o jiný počet měsíců než násobek tří mění počet
  čtvrtletních dokladů (čtvrtletí jsou kalendářní).
- `--verify-identities` ověří fiktivní identity: IČO v ARES neexistují,
  názvy mají 0 zásahů, DIČ ve VIES neplatná; při úspěchu zapíše
  `verifiedAt` do `partners.jsonc`. VIES pro CZ bývá přetížené
  (`MS_MAX_CONCURRENT_REQ`) — pak příkaz skončí kódem 2 a nic nezapíše.
  CZ DIČ s volným IČO platné být nemůže; rozhodující je ARES a VIES pro
  zahraniční DIČ.

Generátor žije v balíku `invoicegen` (`tools/invoice-generator/`,
`README.md` tamtéž): `story.py` (loader a validace), `expand.py`
(rozvinutí, model plateb, zakázky, majetek), `workorders.py` (porty `PeriodLabel`,
`DocTextTemplate` a `PeriodCalendar` periodické fakturace), `assets.py`
(port měsíčního plánu účetních odpisů nad rovnoměrnou metodou), `bank.py`
(výpisy, otevírací a vyrovnávací doklady), `doccalc.py` (výpočet jako
`DocDocument`), `dumpshape.py` (tvar dumpu), `demo.py` (sestavení);
příběh prodejny `registerstory.py` (loader a validace), `ean.py`
(kontrolní číslice) a `barcodepage.py` (stránka s čárovými kódy). Testy:
`cd tools/invoice-generator && python3 -m unittest`.

## Formát příběhu firmy (`stories/<název>/`, druh `company`)

Čísla jen celá nebo s desetinnou tečkou (loader je čte jako `Decimal`).
Data relativně: `month` = posun od měsíce kotvy (0 = měsíc kotvy,
záporné = minulost), `day` = den v měsíci (delší než měsíc se ořízne),
`dueDays`, `afterAnchorDays`, `daysBeforeAnchor`.

| Soubor | Obsah |
|---|---|
| `story.jsonc` | `name`, `title`, `description`, `anchor`, `monthsBefore`; `own` — identita vlastní firmy (kanonický tvar jako `tests/corpus/cz/identities.jsonc`) + `language`, `bankAccounts` (měna → kód účtu ze `setup/`, CZK povinná; faktura v EUR nese eurový účet a platby za ni chodí na něj — U1), `cashDeskCode`; `rates` — kurz cizí měny per měsíc (D13); `invoicing` — den vystavení, splatnost a `workOrders` (fáze 2b, D32–D34: `kind` a `series` paušálů ze `setup/`, `title` zakázky s `{customer}`, `docText` s `{období}` a `rowText` předpisu per jazyk odběratelů); `billing[]` — opakovaná fakturace per odběratel (`every` month / quarter / once, `item`, `price`, `qty`, `priceFrom`, `docType: proformaIssued`, `conceptInAnchorMonth`, `since` = měsíc zahájení zakázky — před oknem, nebo v okně jako zahájení i první fakturované období (fáze 2d, D44), `until` = měsíc ukončení v okně, poslední den měsíce, ukončení před kotvou = zakázka Ukončeno (D43); `month` a `quarter` jsou periodické zakázky, `once` zůstává mimo); `projects` (D36) — `kind`, `series` a `items[]` projektů (`key`, `customer`, `title`, `startDaysBefore`, `purchases` {supplier, month, rows [{item zboží, text, unitPrice, offerItem}]}); `assets` (fáze 2c, D41) — `typeGroup` a `type` ze `setup/` (typ dlouhodobý hmotný s úplnou účetní skupinou) a `items[]` karet (`key`, `number` = inventární číslo, `name`, `taxMethod: straight`, `taxRule` = odpisová skupina ze `world.assets`, `accMethod: as_tax`, `purchase` {supplier s pravidlem faktur, month mimo jeho měsíce, day, unitPrice, qty?, text?, rows[] běžného nákupu s `text`, `unitPrice`, `offerItem`?} = samostatná faktura s řádkem pořízení, `activation` {daysAfterDelivery} = zařazení ve výši základu řádku, `costs` {supplier} = faktury dodavatele od první po zařazení s kartou na řádcích); `adhoc[]` — jednorázové faktury (řádky s `qty` nebo `hours: [lo, hi]`, volitelný `text`, `project` = klíč projektu, `payment: cash`, `state: concept` jen v měsíci 0); `cashRegister` — dny prodejek, zboží, rozsah kusů; `cashExpenses[]` — výdajové pokladní doklady na položky z nabídky osnovy; `payroll` — den, částky (`figures`, přepisy per měsíc), kontační řádky (loader hlídá MD = D); `bank` (fáze 2a) — `accounts` per kód účtu (`openingBalance` — účet v cizí měně jen 0; `fee` {amount, text} = poplatek poslední den dokončeného měsíce), `openingAccount` (701) a `clearingAccount` (261300), `settlementText`, `payroll[]` = platby mezd a odvodů (`amount` = částka z `payroll.figures` s řádkem na straně D, `day` v měsíci následujícím po mzdách, `text`, `counterparty` {account, name} — protiúčet nesmí patřit nikomu v sadě, D22), `transfers[]` = převody mezi vlastními účty (D26: `from` účet v cizí měně, `to` účet v CZK, `day` v každém měsíci, převede se zůstatek nad `reserve` zaokrouhlený dolů na `step`, jen když dělá aspoň `minAmount`; `text` s `{period}`; CZK strana = částka × kurz měsíce, pohyby `transfer.out` / `transfer.in`). Cena položky z `items.jsonc` (CZK) se na faktuře v cizí měně přepočítá kurzem měsíce vystavení (D27); vlastní `price` v `billing[]` je cena v měně faktury |
| `partners.jsonc` | `verifiedAt`; `customers` (identita + `language`, `currency`, `vatTreatment` standard / reverseCharge, kontakt s `sendPurposes`, `payment` = chování plateb D8/D18: `onTime` 2 dny před splatností, `late` + `days`, `partial` + `pct` (+ `remainderDays` = doplatek, jinak nikdy), `never`; `unmatched[]` {month, reference missing / typo} = platba faktury toho měsíce bez VS nebo s překlepem — záměrně nespárovaná se známým protiúčtem); `suppliers` (identita + `template` a `accent` šablony `demo/invoices/templates/` (`en` = anglická šablona korpusu), `docNumber` vzor čísla dodavatele, `invoices` pravidlo faktur: `every` / `months`, `day`, `dueDays`, `anchorMonth` processed / open / skip, `period: previousMonth`, `rounding: czk`, řádky s kódem nabídky účetních položek; `payment` = jak platíme my: `onTime` den před splatností, `late` + `days`, bez pole včas; zahraniční dodavatel (D28): `language` en, `currency` EUR (kurz z `story.jsonc`, úhrada z eurového účtu kurzem faktury), `vatTreatment` reverseCharge — řádky se `supplyKind: services` a `vatPct` 21 = sazba samovyměření, doklad dostane kód cz-217 s párem cz-207, papír tiskne 0 % a klauzuli reverse charge; bez polí = česky, CZK, standard) |
| `items.jsonc` | vlastní prodejní položky: kód, název, druh (`service` / `stock`), jednotka (`core.units`), cena, sazba, výnosový účet. Účetní položky pro přijaté faktury přidá seed z nabídky osnovy (`provision.accountingItems: "all"`) |
| `registry.jsonc` | dokumenty spisovny: druh, šablona z `templates/`, šanon, partner, `refNumber`, `created` {month, day, time}, `validFrom`, `validTo` ({afterAnchorDays} / {years} / {month, day}), `summary`, `kindFields` podle druhu (promote klíče doplní generátor) |
| `mail.jsonc` | zprávy k řešení bez dokladu (`kind: other`) s pozorností (`attention`, `actionNote`, `dueInDays` od kotvy); návrhy faktur vznikají z `anchorMonth: open` u dodavatelů |
| `setup/*.jsonc` | číselníky ve tvaru dumpu (všechny sloupce vč. `null`): nastavení (`app.name` — název firmy v záhlaví aplikace — doplňuje generátor z `own.name` příběhu, v `settings.jsonc` příběhu se nepíše, #103 D135; vč. `economy.accounting.dimension.workOrder: yes` a `economy.accounting.dimension.asset: yes` — pole Zakázka a Majetek na dokladech, `economy.assets.accPeriodicity: month` — měsíční účetní odpisy, `economy.accountChartSeed: true` — výchozí osnova druhu se po seedu doplní (#185 D90); **bez** id řad dokladů `economy.assets.accountingSeries` / `economy.vat.filingAccountingSeries` — ta po resetu nastaví provisionery, D42), nesystémové účty osnovy (`accounts` — analytika 221200 pro eurový účet, výchozí osnova má jen 221100), bankovní účty (BU1 CZK, BU2 EUR, každý s `accounting_account` = analytika 221), pokladna, registrace DPH, šanony, střediska (prázdné), schránka, druhy a řady zakázek (`work_order_kinds` — periodický druh s řadou dokladů kódem (`"invno"`, #166 D17) a účtem kódem, druh projektů; `work_order_series` — řady `S` a `P` průběžné, druh názvem), číselníky majetku (`asset_accounting_groups` — všech sedm skupin provisioneru s účty číslem, `asset_type_groups`, `asset_types` — typ „Výpočetní technika“ se skupinou typů názvem a výchozí účetní skupinou `022` kódem). `@period.start` v datu = první den dat |

Pravidla, která loader vynucuje: kontrolní součty IČO / účtů / IBAN / DE
DIČ, domény jen `.example` (D15), telefony s nepřidělitelným předčíslím 000 za kódem země, žádný překryv s identitami dema
(`demo/invoices/suppliers.jsonc`) ani korpusu (`tests/corpus/cz/identities.jsonc`),
odkazy partner ↔ položka ↔ nabídka osnovy, měsíce v období, vyvážené
mzdy, účet per měnu odběratelů i dodavatelů, kurz pro každý měsíc u každé
cizí měny v příběhu, protiúčet mezd nikomu nepatřící, převody jen z účtu
v cizí měně na účet v CZK, samovyměření jen u zahraničního dodavatele
s DIČ (řádky se `supplyKind: services`, šablona v jazyce dodavatele),
a **jednoznačné české řazení jmen** — o pořadí souborů osob
(`ORDER BY full_name` v `utf8mb4_czech_ci`) nesmí rozhodovat jen diakritika,
velikost písmen ani interpunkce; takové jméno autor přejmenuje. Rozvinutí
(`expand`) navíc hlídá, že zůstatek žádného účtu neklesne pod nulu (jinak
řekne, o kolik zvýšit `openingBalance`), že každá platba mezd má
vyrovnávací doklad, že překlep VS nekoliduje s číslem dokladu, že kurz
nese jen transakce na účtu v cizí měně a že obě strany převodu jsou téhož
dne s CZK částkou přesně EUR × kurz (peníze na cestě nulové); doklad
v cizí měně bez kurzu je chyba, ne tichý kurz 1. Zakázky: druh a řada
paušálů i projektů jsou v `setup/` (řada průběžná), `since` leží před
oknem, texty pokrývají jazyky odběratelů, každý projekt má fakturu
s `project`, nakupované položky se na nich prodávají a nákup předchází
dodávce. Majetek: typ a skupina typů v `setup/`, výchozí účetní skupina
typu úplná (účet majetku, pořízení, oprávek, odpisů), nastavení měsíčních
odpisů a pole Majetek, inventární číslo jedinečné, jen rovnoměrná metoda
v odpisové skupině ze `world.assets` a účetně jako daňově, nákup od
tuzemského dodavatele v CZK v měsíci, kdy podle pravidla nefakturuje,
zařazení nejpozději v den kotvy; rozvinutí hlídá, že faktura s pořízením
je V pořádku a zařazení není před dodáním.

## Formát příběhu prodejny (druh `register`)

Příběh prodejny (#224 U10–U17, `tasks/demo-dataset-prodejna.md`) nemá
období, doklady, banku, spisovnu ani poštu — pole `monthsBefore`,
`billing`, `bank` a další z příběhu firmy jsou v něm chyba.

| Soubor | Obsah |
|---|---|
| `story.jsonc` | `kind: "register"`, `name`, `title`, `description`, `anchor` (jen `manifest.created`), `own` — identita vlastní firmy jako u příběhu firmy |
| `partners.jsonc` | `verifiedAt`; `customers` a `suppliers` (obojí nepovinné, aspoň jeden partner) — identita s `personId`, kontakt, u odběratele `sendPurposes`. Bez pravidel plateb a faktur: partneři tu jsou jen jako osoby (odběratel pro fakturu, provozovatel terminálu) |
| `items.jsonc` | kód → položka: `name`, `kind` (`service` / `stock` / `accounting` / `other`), `unit`, **jedna cena** — `priceWithVat`, nebo `price` (bez DPH), nebo žádná (zadává se na kase) —, `vatGroup` (základní skupina `standard` / `reduced` / `exemptWithCredit` / `exempt` / `outOfScope`, nebo vlastní ze `setup/vat_groups.jsonc`; smí chybět), `account` (účet z osnovy nebo ze `setup/accounts.jsonc`; účetní položka ho mít musí), `barcode` = **pořadové číslo** čárového kódu. Generátor z něj dělá EAN-13 z vnitřního rozsahu `20` (`2` + `0` + deset číslic pořadí + kontrolní číslice) — rozsah je vyhrazený pro vlastní použití prodejny, takže kód nepatří žádnému skutečnému zboží (U12) |
| `registers.jsonc` | pole kas: `code`, `name`, `notice`, `cashDesk` (kód pokladny ze `setup/`), `state` (`draft` / `confirmed` / `archived`, výchozí `confirmed`), `sortOrder`, `payCash`, `payCard`, `showPaymentButtons`, `allowItemSearch`, `allowPriceChange`, `receiptPrint` (`always` / `onRequest`), `receiptWidth` (80 / 58), `openDrawer` — co chybí, bere výchozí hodnotu z definice tabulky kas; `groups[]` s `name`, nepovinnou `color` (výchozí barva tlačítek skupiny) a `buttons[]` — kód položky, nebo `{item, label?, color?, ask?}` (`ask`: `none` / `quantity` / `price`) |
| `setup/*.jsonc` | číselníky ve tvaru dumpu jako u příběhu firmy. Povinné jsou `settings`, `cash_desks` a `vat_registrations`; ostatní se píší jen s obsahem a generátor chybějící tabulky doplní **prázdné**, aby sada nesla všech 17 souborů v pořadí exportu (U17). Navíc proti příběhu firmy: `vat_groups` + `vat_groups_rows` (vlastní daňové skupiny s kódy DPH podle období) a `payment_terminals` (pokladna kódem, provozovatel číslem osoby) |

Loader hlídá: identity jako u příběhu firmy (kontrolní součty, domény
`.example`, telefony, překryv s demem a korpusem), tlačítko jen s položkou
z `items.jsonc`, kasu jen s pokladnou ze `setup/`, **kartu jen na kase,
jejíž pokladna má výchozí terminál V pořádku s provozovatelem**, aspoň
jeden způsob úhrady, dva stejné čárové kódy, jednu cenu položky, známou
daňovou skupinu a kód DPH v řádcích vlastní skupiny, terminál se známou
pokladnou a osobou, barvu, dotaz, tisk a šířku z číselníků doplňku
a jednoznačné pořadí kódů položek v české kolaci (kód s „CH“ uprostřed
řady na C přejmenuj). Číselníky a výchozí hodnoty kas se čtou z definic
doplňku `economy.pos`, ne z kopie v generátoru.

**Doplněk v manifestu** příběh nepíše: generátor do `addons` zapíše
`economy.pos`, protože sada nese kasy — stejně jako export, který uvádí
jen doplňky, jejichž sekce má záznam.

### Stránka s čárovými kódy

`stories/<název>/carove-kody.html` vzniká spolu se sadou a zapisuje se jen
při změně. Je to jeden soubor bez vnějších závislostí (čáry jako SVG,
žádný skript), určený k **tisku na A4 ve skutečné velikosti**. Nese název,
cenu a kód každé položky s čárovým kódem ve dvou oddílech — položky
s tlačítkem na kase a položky bez tlačítka (ty najde jen čtečka nebo
hledání) — a jeden **neznámý kód**, na který má kasa odpovědět, že
položku nezná. Stránka do sady nepatří: sada má být shodná s exportem.
Modul čar má 0,4 mm (jmenovitý rozměr EAN-13 je 0,33 mm), aby kódy četla
i levná čtečka z papíru. Čtení skutečnou čtečkou ověřuje člověk.

## Jak sadu naseedovat a ověřit

Z vývojářského dashboardu: formulář **Nový zdroj dat** (pole **Data**,
skupina **Demo sady**) nebo akce **Nahrát datovou sadu** nad existujícím
volným zdrojem dat; sekce Testování demo sady nevypisuje. Z terminálu:

```bash
php bin/shpd-server ds-create --name "Demo IT servis" --language cs --country cz --no-cron
cd /opt/shipard/data-sources/<id>
php /cesta/k/repu/bin/shpd-ds dataset-seed /cesta/k/repu/demo/datasets/it-servis -y
php /cesta/k/repu/bin/shpd-ds dataset-dump /tmp/it-servis-dump --force --name it-servis \
    --title "Demo — IT servis" --description "<description z manifestu>"
diff -r /cesta/k/repu/demo/datasets/it-servis /tmp/it-servis-dump   # jen manifest.created
```

Sada je s dumpem naseedovaného zdroje dat **bajtově shodná** kromě
`manifest.created` (D10); každý další rozdíl je chyba generátoru, ne dumpu.
Očekávaná varování seedu: založení účetních položek z nabídky a chybějící
IČO německého odběratele. Dump varuje per EUR doklad, že kurz není
v lístcích — kurz nese doklad sám (D13), lístky sada nemá.

Co má po seedu sedět (fáze 2a + ekonomika D25–D28 + zakázky 2b + majetek
2c + stavy zakázek 2d, ověřeno 2026-10-21): deník 1 383 řádků, MD = D bez chybových řádků,
všech 240 transakcí zaúčtovaných bez chyby, partner dohledaný u každé platby faktury (SK / DE
odběratelé a NL dodavatel podle IBAN), bez partnera jen mzdy, odvody,
poplatky a převody mezi vlastními účty; 261100 Peníze na cestě po 6
převodech nulový (obrat MD = D), 261300 nulový, 343217 MD = 343207 D
(samovyměření 10 faktur dodavatele z EU, DPH na vstupu i výstupu v CZK
kurzem faktury); saldokonto Pohledávky 132 případů (117 uzavřených, 15
otevřených — 14 po splatnosti vč. 7 neuhrazených faktur ukončeného
odběratele za leden–červenec a částečně uhrazených, 1 před splatností),
Závazky 59 uzavřených (vč. 10 v EUR bez rezidua v CZK) a 1 se
splatností za kotvou, Nespárované platby jen 3 záměrné příjmy (případ mezd
s prázdným klíčem uzavřený), Přijaté zálohy 1 otevřená (záloha čeká na
vyúčtování), zůstatek 221100 = konečný zůstatek posledního výpisu BU1
a 221200 v EUR = konečný zůstatek BU2; Výsledovka „Od počátku roku“ =
souhrn generátoru (výnosy 6xx a náklady 5xx se liší jen o haléřová
zaokrouhlení prodejek na 548 / 648; pořízení serveru je na 042100, ne
v nákladech). Zakázky: 16 (13 periodických
V pořádku, 1 periodická Ukončeno s datem ukončení 31. 7. a evidencí
leden–červenec, 2 projekty Ukončeno; nová zakázka od května s evidencí
květen–říjen), 115 vystavených období s dokladem
a otiskem, 115 vydaných faktur se zdrojem *periodická fakturace* (113
V pořádku + 2 koncepty měsíce kotvy),
`periodic-invoicing-run --dry-run --date=<kotva>` nic nevystaví, deník
projektů nese výnosy i náklady, upozornění *Faktury z periodické
fakturace ke kontrole* ukazuje 2 koncepty měsíce kotvy. Majetek: karta
MA0001 V pořádku se zařazením 14. 2. 2026 (původ *Ručně*, nezaúčtované),
sekce Pořízení = faktura velkoobchodu 150 000 Kč na 042100, upozornění
majetku 0, report Kontrola evidence × deník za 2026 jen s varováním
o nezaúčtovaném zařazení (042100 evidence = deník), dialog Odpisy za
období v účetním okruhu nabídne únor (zařazení MD 022100 / D 042100)
a březen (3 000 Kč), tab Náklady a výnosy = 8 faktur hostingu 39 200 Kč.
Zdroj dat vzniklý před fází 2a potřebuje `ds-upgrade` (zrcadlové řádky
skupiny Nespárované platby, `docs/accbal.md` § 4.4) a `accbal-regenerate
--all`.

Výchozí schránka: `ds-upgrade` ji zakládá s adresou podle ID zdroje dat,
sada ji přepíše pevnou `demo-it-servis@shipard.email`, aby dump vyšel
stejně na každém zdroji dat. Demo zdroj dat nemá přijímat skutečnou poštu;
kdo to potřebuje, opraví adresu v Nastavení.

**Název firmy aplikace** (`app.name`, #103 D135): sada ho nese
v `setup/settings.jsonc`, aby záhlaví aplikace — i ve videích natočených
nad sadou — ukazovalo „Zelený Terminál s.r.o.“, ne název zdroje dat.
Hodnotu doplňuje generátor z `own.name` příběhu. Pozor při přeseedování
téhož zdroje dat jinou sadou: `core_system_settings` reset přežije
a `SetupSeeder` maže jen vyloučené klíče (id řad dokladů), takže sada
bez `app.name` nechá v záhlaví název firmy z předchozí sady — v Nastavení
→ Aplikace ho pak smaž ručně.

### Sada `prodejna`

```bash
php bin/shpd-server ds-create --name "Demo Prodejna" --language cs --country cz --no-cron
cd /opt/shipard/data-sources/<id>
php /cesta/k/repu/bin/shpd-ds dataset-seed /cesta/k/repu/demo/datasets/prodejna -y
php /cesta/k/repu/bin/shpd-ds user-create --login=prodavac --name="Prodavač" --admin --password-stdin
php /cesta/k/repu/bin/shpd-ds dataset-dump /tmp/prodejna-dump --force --name prodejna \
    --title "Demo — Prodejna" --description "<description z manifestu>"
diff -r /cesta/k/repu/demo/datasets/prodejna /tmp/prodejna-dump   # jen manifest.created
```

Doplněk **Maloobchodní kasa** zapne `dataset-seed` zdroji dat třídy
`free` sám (manifest ho jmenuje v `addons`); z dashboardu jde sada nahrát
stejně jako `it-servis` — formulář Nový zdroj dat i akce Nahrát datovou
sadu. Po nahrání jde hned prodávat na adrese `/<id>/app/pos/`, žádný
ruční krok není potřeba.

Očekávaná varování nahrání jsou **právě dvě**: založení účetních položek
z nabídky a `tlačítko položky SEZONA ve skupině „Různé“ dnes nejde prodat
— bez ceny` (záměr, U16 — kasa takové tlačítko neukáže). Export nevaruje.

Co má po nahrání sedět (ověřeno 2026-12-26 z konzole i z dashboardu): dvě
kasy V pořádku — Hlavní kasa nabízí 22 z 23 tlačítek a kartu, Stánek
8 tlačítek a jen hotovost; prodej **každé prodejné položky** (30 tlačítek
obou kas a 15 položek bez tlačítka přes čárový kód) skončí prodejkou
V pořádku se zaúčtováním bez chybového řádku a s vyrovnaným deníkem —
hotovost na účet pokladny kasy (211100 / 211200), karta na 311100, tržba
na 604100 s DPH podle skupiny, vratný obal mimo DPH na 379100, zaokrouhlení
hotovosti na 548100 / 648100. Položka „Novinka“ se na kase najde, ale
prodat nejde (bez daňové skupiny). Faktura s položkou „Sirup“ dostane
k DUZP v roce 2026 kód snížené sazby a v roce 2027 základní; řádek s kódem
druhého období nese varování o změně skupiny.

**Automatický průchod kasy** (#224 U18–U25): `shpd-ds dataset-e2e
/cesta/k/repu/demo/datasets/prodejna` z adresáře zdroje dat třídy `free`
sadu nahraje, projde prodej v prohlížeči (obě kasy, hotově i kartou,
čtečka, zrušení, tablet a telefon) a na serveru ověří vzniklé prodejky —
zhruba minuta. Průchod zdroj dat **přeseedovává**, proto ho pouštěj jen
nad zdrojem k tomu určeným; testovací kolo (`shpd-server test-round`) má
vlastní s účelem `testovací kolo — prodejna`. Scénář čte názvy tlačítek
a ceny ze sady, ale částky prodejů v něm jsou zapsané ručně — po změně
cen nebo tlačítek příběhu je potřeba upravit i
`tests/e2e/pos-walkthrough.spec.mjs`. Viz `docs/test-corpus.md` § 19.

**Po 1. 1. 2027** kasa prodává dál a ceny s DPH se nemění — položka
vlastní skupiny drží cenu s DPH, mění se jen kód a rozpad na základ a daň
(hlídá `tests/test_prodejna.py`). Fiskální rok 2027 zakládá `ds-upgrade`
(běžný rok i následující) a každý den úloha cronu `fiscal-years-ensure`.
Zdroj dat s vypnutými periodickými úlohami, který od nahrání v roce 2026
neviděl `ds-upgrade`, ho mít nemusí: prodejka pak vznikne V pořádku **bez
zaúčtování**, dokud rok nezaloží `shpd-ds fiscal-years-ensure`,
`ds-upgrade` nebo člověk v Nastavení.

**Meze sady:** nenese žádné prodejky ani jiné doklady (historii prodejů
kasa ukazuje až po vlastním prodeji) ani vratku obalu; schránka `demo-prodejna@shipard.email` je pevná ze stejného
důvodu jako u `it-servis`.

## Banka (fáze 2a, převody D26) a její meze

Výpisy (`bank/`) nesou jen to, co dodá banka (#131 D17): partnera dohledá
aplikace z protiúčtu, párování s fakturou mikroengine podle partnera a VS.
Platby mezd a odvodů jdou bez partnera a VS na clearing 261300; generátor
ke každé vyrobí vyrovnávací interní doklad (MD závazek / DAL 261300), který
případ s prázdným klíčem vynuluje (D22). Poslední výpis končí dnem kotvy,
poplatek za nedokončený měsíc ještě není. Eurový účet začíná na nule,
přijímá platby odběratelů v EUR a platí dodavatele v EUR; kurz platby =
kurz hrazené faktury, takže v CZK nevzniká reziduum (kurzové rozdíly
saldokonto nemá). Přebytek nad rezervou odchází **převodem na korunový
účet** (`transfer.out` na BU2 s kurzem měsíce, `transfer.in` na BU1 v CZK
= EUR × kurz téhož dne): obě strany jdou na 261100 Peníze na cestě, který
po zaúčtování vyjde nulový; protiúčet je náš druhý účet, partnera nemá
(vlastní firma v sadě bankovní spojení nenese).

- **Ekonomika příběhu je zisková** (#131 D25): zisk ≈ 13 % výnosů se
  mzdami beze změny, ztrátový jen červen s odměnami a srpen; počáteční
  zůstatek BU1 300 tis. Souhrn vypisuje `build.py`, cíle hlídá
  `tests/test_economy.py`. Jiná ekonomika = jiný příběh, ne jiný generátor.
- **Samovyměření jen u služeb z EU** (kód cz-217 s párem cz-207); zboží
  z EU (cz-215), snížená sazba ani zahraniční dodavatel bez DIČ v sadě
  nejsou. Faktura dodavatele v EUR vzniká z anglické šablony korpusu
  (`demo/invoices/templates/en.html`, hodnoty `invoicegen/corpusprint.py`).
- **Posun kotvy přes hranici fiskálního roku** (např. `--anchor 2027-01-20`):
  generátor projde, ale platby za faktury minulého roku zůstanou po seedu
  v Nespárovaných — dohledání předpisu běží v účetním období transakce
  (`docs/bank.md` § 6.1) a otevírací doklady saldokonta sada nemá. Sada
  v repu leží celá v jednom roce.
- Aritmetika dnů (splatnost + N dní) může při posunu kotvy přesunout
  platbu přes hranici měsíce; obsah za celé období je stejný.
- DPH se do výpisu nedává (D22, otevřený bod v #131), úhrady řádkem
  pokladního dokladu sada nemá (řádkový partner se do formátu nepřenáší,
  D21, `docs/datasets.md` § 4).

## Zakázky (fáze 2b, 2d) a cron po seedu

Paušály jsou **periodické zakázky** (#131 D19, D32–D34,
`tasks/demo-dataset-phase2b-work-orders.md`): 14 zakázek druhu
„Správa IT — paušál“ řady `S` (11 měsíčních, 3 čtvrtletní), zahájené
různě před oknem (`since`), „fakturovat od“ = první období v okně.
**Podle stavu** (fáze 2d, D43–D45,
`tasks/demo-dataset-phase2d-work-order-states.md`): 13 V pořádku
a 1 Ukončeno — knihkupectví, které nikdy neplatí, má smlouvu ukončenou
pro neplacení ke konci července (měsíc −3, `until`): zakázka Ukončeno
s datem ukončení 31. 7., evidence období leden–červenec, od srpna žádná
faktura, v agendě Zakázky v archivní skupině; neuhrazené faktury za
leden–červenec zůstávají v saldokontu jako dluh bývalého zákazníka.
Veterinární klinika je **nový odběratel od května** (měsíc −5, `since`
v okně): zahájení i „fakturovat od“ 1. 5., evidence květen–říjen, tab
Fakturace tak ukazuje zakázku, jejíž evidence začíná až uvnitř okna;
převzala druhý koncept v měsíci kotvy. Souhrn `build.py` vypisuje
periodické zakázky podle stavu a u obou zakázek první a poslední
vystavené období.
Faktury paušálů vypadají jako z periodické fakturace: vystavení = DUZP =
začátek období, splatnost 14 dní, `periodFrom` / `periodTo`, text dokladu
„Správa IT — paušál leden 2026“ (štítek období jako `PeriodLabel`
v jazyce odběratele — sk „január 2026“, de „Januar 2026“, čtvrtletí
„1. čtvrtletí 2026“), popis řádku z předpisu („Správa IT — měsíční
paušál“), zdroj *periodická fakturace* a dimenze zakázky na hlavičce.
Změna ceny hotelu = dva řádky předpisu s platností. Zahraniční zakázky
jsou v EUR s účtem BU2. Evidence období (`workOrders/*.jsonc` `periods[]`)
je úplná: každé období od „fakturovat od“ do kotvy má doklad, koncepty
v měsíci kotvy jsou vystavená období s dokladem v Konceptu, takže
`shpd-ds periodic-invoicing-run --dry-run --date=<kotva>` nic nevystaví.
Zálohová faktura (`once`) a jednorázové faktury zakázku nemají.

**Projekty** (D36): dvě zakázky Ukončeno druhu „Projekty“ řady `P` —
„Výměna sítě“ (galvanovna, faktury v březnu a dubnu, nákup routeru a switchů
u velkoobchodu v dubnu) a „Wi-Fi síť hotelu“ (jelen, faktury v květnu a
červnu, nákup přístupových bodů v červnu, dodávka až po nákupu). Faktury
projektu nesou dimenzi zakázky na hlavičce, nákupní řádky na faktuře
velkoobchodu na řádku; množství nákupu = prodané kusy. Deník zakázky tak
ukazuje výnosy i náklady, souhrn `build.py` vypisuje marži projektů (obě
kladné).

**Cron po seedu (D35).** Periodické zakázky jsou V pořádku (ukončená
nefakturuje), takže zdroj dat se zapnutým
cronem (`shpd-ds ds-state cron --on`) vystavuje po kotvě další období jako
koncepty (denní běh periodické fakturace) a po třech zmeškaných obdobích
zastaví pojistka dohánění s upozorněním *Dohánění zastaveno*. Pro web proto
platí: čerstvý build s posunutou kotvou (`build.py --anchor <datum>`),
ne sada s kotvou v minulosti.

## Majetek (fáze 2c)

Jedna karta dlouhodobého hmotného majetku (#131 D20, D38–D42,
`tasks/demo-dataset-phase2c-assets.md`): **server** koupený samostatnou
fakturou velkoobchodu 10. 2. 2026 (150 000 Kč bez DPH, řádek s pohybem
*Pořízení majetku* a kartou na řádku, k tomu montážní sada jako běžný
nákup; faktura je zpracovaná zpráva s PDF jako ostatní, uhrazená podle
chování dodavatele), **zařazený** 14. 2. 2026 ve výši základu řádku
pořízení — karta V pořádku, 1. odpisová skupina rovnoměrně, účetně jako
daňově, měsíční účetní odpisy (nastavení). Hosting serveru nese od první
faktury po zařazení (březen) kartu na řádcích, takže tab Náklady a výnosy
na kartě ukazuje 8 faktur.

Sada nese **evidenci, ne zaúčtování** (D38): kartu a potvrzené zařazení
s původem *Ručně* (seed jde přes dokumenty bez importního módu, původ
*Import* by kontrola evidence × deník brala jako zaúčtované ve starém
systému), žádné odpisy ani účetní doklady majetku. Po seedu tak svítí
štítek *Nezaúčtováno*, kontrola evidence × deník za 2026 hlásí jen
nezaúčtované zařazení a dialog **Odpisy za období** v účetním okruhu
nabídne únor (zaúčtování zařazení MD 022100 / D 042100) a dál měsíční
odpisy 3 000 Kč (150 000 × 20 % / 10 měsíců březen–prosinec, od roku 2027
5 000 Kč); daňový odpis 2026 = 30 000 Kč. Souhrn `build.py` vypisuje
plán v okně (8 × 3 000 = 24 000 Kč) a výsledek po zaúčtování (≈ 11 %
výnosů). Dump zaúčtovaného zdroje doklady s řádky `asset.*` vynechá
s varováním — po seedu je zakládají Odpisy za období znovu.

**Id řad dokladů v nastavení (D42).** `economy.assets.accountingSeries`
a `economy.vat.filingAccountingSeries` sada nenese: hodnota z provozu
před resetem přežije reset (`core_system_settings` je `keepOnReset`),
`ds-upgrade` pak řadu „Majetek“ nezaloží a nastavení ukáže na pokladní
řadu vzniklou při seedu — zaúčtování majetku skončí *series_missing*.
`dataset-seed` obě nastavení před resetem smaže, provisionery je po
resetu nastaví znovu. Zdroj dat naseedovaný před touto opravou (sady
fáze 2a / 2b) to má rozbité: v Nastavení → Majetek → Odpisy chybí řada
„Majetek“ — buď `dataset-seed` znovu, nebo řadu `cmnbkp` s kódem `MA`
založit ručně a vybrat ji.
