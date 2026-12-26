# Korpus testovacích dokladů s očekávaným výsledkem

Generovaný korpus fiktivních přijatých dokladů v `tests/corpus/`: pro
každý doklad a každý profil vlastní firmy PDF a očekávaný výsledek
v kanonickém formátu `shpd.docs.document.v1`. Zadání a rozhodnutí:
`tasks/testing-phase1.md`, issue #103 (D1–D18).

## 1. Účel a vazby

Issue #103 dělí testování na dvě nezávislé poloviny spojené jedním
formátem: **AI polovina** porovnává výstup analýzy dokladu s očekávaným
výsledkem, **účetní polovina** bere očekávaný výsledek jako „ideální
analýzu“ a ověřuje zaúčtování, přiznání DPH a kontrolní hlášení. Obě
potřebují korpus dokladů, u kterých přesně víme, co je na papíře.

Zdrojem pravdy je ručně psaný **datový soubor dokladu**; PDF i očekávaný
výsledek z něj vyrobí generátor (D13). Částky počítá generátor sám,
v `Decimal`, nezávisle na výpočtu Shipardu (D5) — chyba výpočtu
v Shipardu tak nemůže souhlasit sama se sebou.

Fáze F1 je obsah korpusu. F2 (§ 16, `tasks/testing-phase2.md`) z něj
sestavuje datové sady `tests/datasets/cz/<profil>/` — zdroj dat se
seedne s každým dokladem jako došlou zprávou s PDF a ideální analýzou.
Ověření zaúčtování je F3, porovnávač a evaluace AI F4 — obě čtou
`expected/` a `projection.jsonc`. Soubory ISDOC u podoby `pdfIsdoc` vyrábí
build generátorem ISDOC (#119 fáze 1, `docs/einvoice.md`; § 12); normalizaci
hodnot v produkční cestě převezme #118.

## 2. Struktura

```
tools/invoice-generator/            # sdílený generátor (balík invoicegen, jen stdlib)
  invoicegen/{jsonc,checks,compute,render,expected,corpus,dataset,reporting,registries,rates}.py
                                    # compute dává i DPH per řádek (rows[].computed pro ISDOC);
                                    # rates = lístky ČNB, pravidlo platnosti, přepočet do Kč (§ 7)
  tests/                            # python3 -m unittest
demo/invoices/                      # demo kolekce — jen importuje generátor, výstup beze změny
tests/corpus/
  projection.jsonc                  # papírová projekce (sdílí generátor, PHPUnit strážce, F4)
  cz/                               # země vlastní firmy
    build.py                        # vstupní bod
    identities.jsonc                # profily + dodavatelé, datum ověření
    templates/*.html                # šablony korpusu (vlastní kopie, demo se nemění)
    data/NNNN-<slug>.jsonc          # zdroj dokladu — píše se ručně
    profiles/<profil>/              # základ datové sady profilu — píše se ručně (§ 16)
    exchange-rates/<validFrom>-cz.cnb.daily.json  # skutečné lístky ČNB pro účetní data dokladů
                                    # v cizí měně + rezerva (build.py --fetch-rates, § 12), commitované
    out/<profil>/NNNN-<slug>.pdf    # generované, commitované
    out/<profil>/NNNN-<slug>.isdoc  # jen podoba pdfIsdoc — generované (shpd-server einvoice-render), commitované
    expected/<profil>/NNNN-<slug>.json  # generované, commitované, ručně se NEEDITUJÍ
    build-state.json                # sha256 renderu per výstup
tests/datasets/cz/<profil>/         # datové sady z korpusu — generované, commitované (§ 16)
```

Moduly generátoru: `tools/invoice-generator/README.md`. Vstupní body si
přidávají `tools/invoice-generator` na `sys.path`, nic se neinstaluje.

**Profily** vlastní firmy (klíč = název adresáře v `out/` a `expected/`):

| Klíč | Vlastní firma | Na dokladech jako odběratel |
|------|---------------|-----------------------------|
| `vat-payer` | s.r.o., plátce DPH | název, adresa, IČO, DIČ |
| `non-payer` | s.r.o., neplátce DPH | název, adresa, IČO |
| `association` | spolek (z. s.), neplátce DPH | název, adresa, IČO |

## 3. Identity (`identities.jsonc`)

Všechny subjekty jsou fiktivní a odlišné od demo identit
(`demo/invoices/suppliers.jsonc` — build disjunkci kontroluje):

- CZ IČO s validním kontrolním součtem, v ARES neexistující, názvy s nulou
  zásahů;
- DIČ zemí EU s platným kontrolním číslem (DE: ISO 7064 MOD 11,10)
  a ve VIES neplatné;
- domény jen v TLD `.example` (RFC 2606);
- česká čísla účtů s mod 11, IBAN odpovídá účtu, reálné kódy bank bez
  názvů bank; zahraniční IBAN s platnými kontrolními číslicemi.
- spisové značky (CZ) a čísla HRB (DE) s číslem 99xxxx — daleko nad
  rozsahem, který rejstříkové soudy dnes přidělují, takže nepatří žádné
  skutečné firmě; podle spisové značky ARES vyhledávat neumí, ověřit je
  nejde;
- `courtRegistration` je **jen značka a soud** („C 990321 vedená
  u Krajského soudu v Ostravě“) bez popisku — popisek „Spisová značka:“
  přidává tisk podle jazyka šablony (`corpusprint.template_values`;
  anglická šablona nechává německý zápis „Amtsgericht …, HRB …“ beze
  změny). Hodnotu s popiskem build odmítne (`validate_identities`, #103
  D103): model vrací značku bez popisku, popisek v očekávání byl chyba
  sady (E2 z evaluací 23. 10. 2026);
- telefony s národním číslem (za kódem země) začínajícím `000` — rozsah,
  který se nepřiděluje, stejné pravidlo jako demo sada „IT servis“
  (`demo/datasets/README.md`); jediná výjimka je americký vyhrazený rozsah
  555-01xx (`+1 NXX 555 01XX`). Hlídá to `checks.validate_identities` při
  každém buildu (#132); délku kódu země určuje `checks.phone_parts`, kterou
  používá i tisk (`render.fmt_phone`) — tabulka kódů je jen jedna.

Hodnoty jsou v **kanonickém tvaru** (§ 11); šablony je na PDF tisknou jako
skutečné doklady (PSČ s mezerou, IBAN po čtveřicích, telefon s mezerami).
Záznam dodavatele obsahuje přesně to, co dodavatel tiskne (`null` =
netiskne; účtenka tak nemá bankovní účet, americký dodavatel placený
kartou žádné DIČ ani banku) — a naopak každá ne-`null` hodnota musí být
v textu PDF, což hlídá kontrola věrnosti tisku při každém buildu (§ 12,
#103 D105). Profil je vlastní firma jako odběratel —
kontakt a banku nenese. `vatPayer: false` = na dokladu „Nejsem plátce
DPH“, bez DIČ. Klíče jen pro generátor (`accent` šablony, `print.state`
pro tisk americké adresy) do očekávání nejdou.

Kontrolní součty ověřuje každý build (`checks.validate_identities`);
ARES a VIES jen `build.py --verify-identities` (síť, § 12) — datum
posledního ověření nese `verifiedAt`. Při kolizi (IČO přiděleno, DIČ
platné) identitu vyměnit a korpus přegenerovat.

## 4. Datový soubor dokladu (`data/NNNN-<slug>.jsonc`)

Píše se ručně, stručně; všechno odvoditelné dopočítá generátor. Název:
`NNNN` = dvojčíslí varianty + pořadí dokladu ve variantě (`01` = první,
`02` = druhý), slug = varianta (`0502-eu-services`). Podobu (`pdf` /
`pdfIsdoc`) určuje **jen pole `form`** — z názvu se nepozná (#119 krok 1).

```jsonc
{
	"variant": "eu-services",
	"form": "pdf",                       // "pdf" | "pdfIsdoc" (pdfIsdoc jen podle D10, viz níže)
	"supplier": "<klíč dodavatele>",
	"docNumber": "INV-2026-0388",
	"paymentReference": null,            // VS (jen číslice, max 10); null = na dokladu není
	"dates": { "issue": "…", "tax": "…", "due": "…", "periodFrom": "…", "periodTo": "…" },
	"currency": "EUR",
	"vatTreatment": "reverseCharge",     // § 5
	"payment": { "method": "bankTransfer", "specificSymbol": null, "constantSymbol": null },
	"contentTag": "it.hosting",
	"rows": [ … ],
	"rounding": "none",                  // "none" | "czk" (jen CZK)
	"template": "en",
	"notes": { "onDocument": "…" },      // volná poznámka; null = bez poznámky
	"unprinted": { "paymentReference": "docNumber", "period": "rows" },  // hodnoty netištěné samostatně (níže)
	"skipProfiles": { "non-payer": "identifikovaná osoba — druhá vlna" },
	"overrides": { "non-payer": { … }, "association": "non-payer" },
}
```

Pole řádku: `text`, `description` (volitelné), `supplierCode`, `ean`
(volitelné, 8 nebo 13 číslic) — kód se tiskne ve sloupci Kód / Code, popis
a EAN drobně pod názvem položky (D102); účtenka kódy mít nesmí (netiskne
je, validace dat je odmítne) —, `qty` (nejvýš 3 desetinná místa), `unit`
(tiskne se doslova), `unitPrice` (nejvýš 2 desetinná místa), `vatPct`
(`null` u `noVat`), `discountPct` (volitelné, sleva v %), `supplyKind`
(`goods` | `services`, u dodavatele mimo ČR povinné, u tuzemského
zakázané), `reverseChargeCode` (jen tuzemské přenesení, pak povinné —
kód předmětu plnění jako řetězec, i s písmenem: `"4"`, `"4a"`, `"14"`),
`tag` (výjimka štítku řádku, musí se lišit od štítku dokladu),
`priceCalcMode: "fromTotal"` + `totalPrice` (autoritativní cena řádku,
od `qty × unitPrice` se smí lišit o méně než 1,00; bez slevy).

Pravidla hlavičky: `dates.tax` povinné mimo `noVat`; `dates.due` povinné
mimo účtenku, účtenka ho nemá; `periodFrom` a `periodTo` jen spolu;
účtenka bez variabilního symbolu, platba `card` nebo `cash`; `payment.method`
bez uvedení = `bankTransfer`. Účtenka = `template: "receipt"`.

**`unprinted`** = hodnoty očekávání, které šablona netiskne jako samostatný
údaj (#103 D110, D112); volitelné, povolené jen tyto klíče a hodnoty:

- `"paymentReference": "docNumber"` — doklad výslovně žádá uvést číslo
  faktury s platbou (věta v poznámce), referencí je tedy číslo dokladu:
  očekávání má `payment.paymentReference` = `docNumber`, řádek VS se
  netiskne (`paymentReference` v datech musí být `null`; účtenka to mít
  nesmí). Na PDF je hodnota jako číslo dokladu — hlídá kontrola věrnosti
  tisku (§ 12).
- `"period": "rows"` — doklad nemá období v hlavičce, nese ho text řádku
  („12 seats, 09/01/2026 – 09/30/2026“): `dates.periodFrom` / `periodTo`
  jsou v datech i očekávání jako obvykle, šablona řádek „Období plnění“
  vynechá. Validace žádá, aby aspoň jeden řádek nesl **obě** data
  v tištěném tvaru (`text` + `description`, bez bílých znaků; tvary ISO,
  `1. 9. 2026`, `01.09.2026`, `09/01/2026`, `01/09/2026`) — proti textu
  PDF by kontrola byla prázdná, datum vystavení se s počátkem období kryje.

**`overrides`** = částečný datový soubor per profil: objekty se slučují do
hloubky, pole a skaláry nahrazují, `null` nastavuje `null` (řádky se tedy
v přepisu uvádějí celé). Hodnota smí být i jméno jiného profilu — alias
přebírá jeho přepis (`"association": "non-payer"`). **`skipProfiles`** =
vynechaná buňka matice, hodnota je důvod (vypisuje ho build). Profil nesmí
být v obou.

Sloučený doklad každého profilu se validuje zvlášť: šablona, dodavatel,
`vatTreatment` × dodavatel (`noVat` jen bez DIČ, `standard` /
`pricesWithVat` / `reverseCharge` jen s DIČ, `exemptIntraCommunity` jen
z jiného státu EU), sazby podle země dodavatele (`cz`: 21, 12, 0; `de`:
19, 7, 0), štítky z taxonomie `modules/core/exchange/config/contentTags.jsonc`.
Oba doklady varianty jsou téhož dodavatele a každé pořadí (`01`, `02`) je
ve variantě jednou. **Podoba `pdfIsdoc` jen podle D10 (#119):** dodavatel
z ČR s IČO a doklad s odběratelem (ne účtenka) — ISDOC je výměna mezi
dvěma českými subjekty, jinam nepatří. Porušení = chyba buildu i PHP
strážce.

## 5. `vatTreatment`

Jak dokument pojednává DPH; odvodí se z něj `vat.mode`, `vat.reverseCharge`,
rekapitulace a text na dokladu:

| Hodnota | Na dokladu | `vat.mode` | `reverseCharge` | Rekapitulace |
|---------|-----------|-----------|-----------------|--------------|
| `standard` | sazby, ceny bez DPH | `fromBase` | `false` | ano |
| `pricesWithVat` | sazby, ceny s DPH (účtenka) | `fromTotal` | `false` | ano |
| `reverseCharge` | 0 % + „daň odvede zákazník“ / čl. 196 | `fromBase` | `true` | ano (0 %) |
| `exemptIntraCommunity` | 0 % + osvobozené dodání do EU (čl. 138) | `fromBase` | `false` | ano (0 %) |
| `noVat` | DPH vůbec (neplátce, třetí země) | `none` | `false` | ne (`vatRecap: []`) |

Tuzemský neplátce má na dokladu „Nejsem plátce DPH.“; dodavatel ze třetí
země o DPH nemluví vůbec.

## 6. Varianty a matice

Deset variant první vlny (D16), varianta 11 (#89 — zahraniční DPH)
a varianta 12 (#89 D16 — přenesení s předmětem plnění mimo 4 a 5), každá
se dvěma doklady (`01`, `02`). Podobu `pdfIsdoc` má podle D10 (#119) jen
druhý doklad variant 1–4, 7, 10 a 12; druhé doklady variant 5, 6, 8, 11
(zahraniční dodavatel) a 9 (účtenka) zůstávají `pdf`:

| V | Slug | Dodavatel | Měna | Šablona | `vatTreatment` | Podoba `02` | Štítek | Prověří |
|---|------|-----------|------|---------|----------------|-------------|--------|---------|
| 1 | `domestic-goods` | CZ | CZK | `cs-a` | `standard` 21 % | `pdfIsdoc` | `goods.stock` | řádky, jednotky m2 / ks / bm, sleva na řádku |
| 2 | `domestic-two-rates` | CZ | CZK | `cs-b` | `standard` 21 % + 12 % | `pdfIsdoc` | `office.supplies`, řádky 12 % `admin.memberships` | rekapitulace po sazbách, `rowExceptions` |
| 3 | `domestic-rounding` | CZ | CZK | `cs-c` | `standard`, zaokrouhlení na Kč | `pdfIsdoc` | `premises.electricity` | `totalRounding` (dolů i nahoru), období plnění |
| 4 | `domestic-reverse-charge` | CZ | CZK | `cs-a` | `reverseCharge` | `pdfIsdoc` | `premises.maintenance` | `reverseCharge`, `reverseChargeCode: "4"` |
| 5 | `eu-services` | DE | EUR | `en` | `reverseCharge` (čl. 196) | `pdf` | `it.hosting` | `intracom`, `supplyKind: services`, platební reference = číslo dokladu (D110, `unprinted`) |
| 6 | `eu-goods` | DE | EUR | `en` | `exemptIntraCommunity` (čl. 138) | `pdf` | `it.hardware` | `intracom`, `supplyKind: goods`, `reverseCharge: false`, EAN |
| 7 | `domestic-non-payer-supplier` | CZ neplátce | CZK | `cs-b` | `noVat` | `pdfIsdoc` | `services.training` | `vat.mode: none`, bez rekapitulace |
| 8 | `third-country-services` | US | USD | `en` | `noVat` | `pdf` | `it.software` | `thirdCountry`, `supplyKind` bez zmínky o DPH, úhrada kartou, období jen v textu řádku (D112, `unprinted`) |
| 9 | `receipt` | CZ | CZK | `receipt` | `pricesWithVat` 21 % (+ 12 %) | `pdf` | `vehicle.fuel` | účtenka bez odběratele a splatnosti, `fromTotal` u PHM |
| 10 | `long-document` | CZ | CZK | `cs-c` | `standard` 21 % + 12 % | `pdfIsdoc` | `office.cleaning`, potraviny a potřeby ke kávě `people.catering` | 44–48 řádků přes dvě strany, úplnost řádků; žádná nejednoznačná položka (D104) |
| 12 | `domestic-reverse-charge-phones` | CZ | CZK | `cs-b` | `reverseCharge` | `pdfIsdoc` | `it.hardware` | tuzemské přenesení s předmětem plnění mimo 4 a 5: mobilní telefony, `reverseChargeCode: "14"` (§ 92f), základ nad 100 000 Kč; kód doklad netiskne — plyne z toho, co se dodává (ISDOC ho nese); KH B.1 s kódem 14 (#89 D16) |
| 11 | `eu-foreign-vat` | DE | EUR | `en` | `standard` 7 % + 19 % (daň dodavatele) | `pdf` | `travel.accommodation` | hotel v EU s vlastní DPH: doklad **mimo české DPH** — Bez DPH, řádky v cenách s daní, součet = částka k úhradě (#89 D2); u `02` haléřové dorovnání řádků na rekapitulaci dodavatele (#97 D5) |

První doklad (`01`) každé varianty je `pdf`.

Matice variant × profil (D17). Identifikovaná osoba se v první vlně neřeší:

| V | `vat-payer` | `non-payer` | `association` |
|---|-------------|-------------|---------------|
| 1–3, 7, 9, 10, 11 | ✓ | ✓ | ✓ |
| 4, 12 | ✓ | přepis: běžná faktura 21 %, bez přenesení | přepis jako `non-payer` |
| 5 | ✓ | vynecháno: identifikovaná osoba — druhá vlna | vynecháno: identifikovaná osoba — druhá vlna |
| 6 | ✓ | přepis: DPH dodavatele 19 %, bez DIČ odběratele, bez textu čl. 138 | přepis jako `non-payer` |
| 8 | ✓ | vynecháno: identifikovaná osoba — druhá vlna | vynecháno: identifikovaná osoba — druhá vlna |

Celkem 24 + 20 + 20 = **64 buněk** (PDF + očekávaný výsledek), 8 vynechaných.

Varianta 11 je u všech profilů tentýž doklad a končí stejně — Bez DPH
s daní dodavatele v cenách řádků: u plátce cestou dokladu mimo české DPH
(#89, `docs/document-interpretation.md` § 6.3), u neplátce a spolku cestou #97.
V přiznání DPH ani v kontrolním hlášení není (`vat-reporting.jsonc`:
režim `none`), náklad je Σ řádků s daní (`reporting.out_of_czech_vat`).

## 7. Výpočet (D5)

`invoicegen/compute.py`, jen `Decimal`, `ROUND_HALF_UP` na setiny, žádný
`float` (vstup s `float` je chyba):

- řádek: `qty × unitPrice × (1 − discountPct/100)`, jedno zaokrouhlení;
  s `priceCalcMode: "fromTotal"` je `totalPrice` autoritou (build ověří
  rozdíl < 1,00);
- rekapitulace po sazbách z hlavičky: ceny bez DPH — základ = Σ řádků
  sazby, daň = základ × sazba; ceny s DPH — celkem = Σ řádků sazby, daň =
  celkem × sazba / (100 + sazba), základ = celkem − daň;
- `noVat`: bez rekapitulace, částka = Σ řádků, `totalBase` a `totalVat`
  nejsou;
- `rounding: "czk"`: částka k úhradě na celé Kč, `totalRounding` se
  znaménkem, build assertuje pásmo 0,01–1,00 (jinak derivace režimu
  zaokrouhlení v Shipardu nezabere);
- integritní asserty: Σ řádků = Σ rekapitulace = součty;
- cizí měna: na papíře i v očekávaném výsledku vše v měně dokladu, kurz
  na dokladech korpusu není (`exchangeRate` null).

**Kurz a přepočet do Kč** (#103 D72, D73; `tasks/testing-rates-isdoc.md`):
očekávání DPH a nákladů pro `dataset-verify` (§ 17) jsou v domácí měně.
Kurz dává `invoicegen/rates.py` nezávisle na Shipardu: datum kurzu
= **účetní datum** dokladu (DUZP, bez něj datum vystavení — zrcadlí
výjimku věrnosti pro doklad bez DPH), lístek podle pravidla resolveru
(`docs/exchange-rates.md` § 4: v typu `cz.cnb.daily` poslední lístek
s `validFrom` ≤ datum, nejvýš 7 dní starý, měna v něm — starší lístek se
nezkouší), kurz za jednotku = `rate / amount` na 6 míst `ROUND_HALF_UP`.
Lístky jsou skutečné denní lístky ČNB v `tests/corpus/cz/exchange-rates/
<validFrom>-cz.cnb.daily.json`: pro každé účetní datum dokladu v cizí
měně lístek, který se použije, a lístek z předchozího pracovního dne jako
rezerva (D81) — stažené jednou (`build.py --fetch-rates`, § 12) a
commitované. Přepočet (`reporting.py`, `Decimal` na haléře): základ v Kč
= základ v měně × kurz per sazba; daň samovyměření = základ v Kč × sazba
(ne daň v měně × kurz); daň dodavatele = daň v měně × kurz; náklad
= částka v měně × kurz. Samovyměření bez rekapitulace (varianta 8, bez
DPH) bere základ z celkové částky. Pokud Shipard zařadí doklad do jiného
účetního data nebo vezme jiný lístek, je to nález — **očekávání se podle
Shipardu neupravuje.**

Demo kolekce je referenční výpočet — `tools/invoice-generator/tests/`
hlídá její součty i bajtově shodné HTML.

## 8. Očekávaný výsledek — papírová projekce (D14)

`expected/<profil>/NNNN-<slug>.json` je **úplná papírová projekce**
canonicalu:

- platný `shpd.docs.document.v1` (projde `SchemaValidator`);
- obsahuje **vždy všechna pole projekce**; `null` = na dokladu není;
  pole mimo projekci chybí (chybějící klíč = neporovnávat, u generovaného
  korpusu vždy chyba — hlídá PHPUnit);
- platí to i obráceně: ne-`null` identifikátor (číslo dokladu, IČO, DIČ,
  účet, IBAN, BIC, symboly, kontakty, spisová značka, kódy, EAN a popisy
  řádků) **musí být v textu PDF** — jinak by model byl trestán za to, co
  na dokladu nevidí. Hlídá kontrola věrnosti tisku v buildu (§ 12, #103
  D105); její první běh 23. 10. 2026 našel 342 hodnot (kódy položek, EAN
  a popisy řádků, které šablony netiskly — E1 z evaluací);
- klíče v pořadí projekce, JSON s odsazením 2 mezery, UTF-8 bez
  escapování, `\n` na konci; čísla jako JSON number (částky na setiny,
  množství bez koncových nul), zapisovač nikdy nejde přes `float`;
- liší se od konvence datových sad (`docs/datasets.md` — tam se `null`
  vynechává): očekávání **není** soubor sady.

### Význam sporných polí (#103 D109–D112, D115)

Jediné znění významu polí, u kterých se model a očekávání rozcházely
(evaluace 2026-10-25). Prompt analýzy pošty (`tasks/prompt-field-rules.md`,
`tasks/eval-final-definitions.md`) na něj odkazuje, korpus ho kóduje
v datech (`unprinted`, § 4), identitách (§ 3) a generátoru:

| Pole | Význam |
|------|--------|
| `notes.onDocument` | Volný text poznámky z dokladu — dodací podmínky, poděkování, pokyn k platbě. Zákonné doložky k DPH (osvobozené dodání, přenesení daňové povinnosti, „Nejsem plátce DPH“) sem nepatří ani samostatně, ani připojené k poznámce — plynou z polí `vat`. Doklad bez jiné poznámky má `null` (D109). V evaluaci AI je uzel **informativní** (D114, § 18): porovnává se a vykazuje zvlášť, do shody polí ani čistých dokladů nejde. |
| `supplier.taxId` / `customer.taxId` | Národní daňové číslo. U českého subjektu je DIČ totéž co VAT ID — `taxId` = `vatId`, i když doklad tiskne jen „VAT ID: CZ…“. U zahraničního subjektu jen tehdy, když doklad národní daňové číslo uvádí (Steuernummer apod.); jinak `null`, `vatId` zůstává (D115). Hlídá kontrola identit v buildu (`checks.py`: cz `taxId` = `vatId`, jinde `null` nebo různé od `vatId`) a čtečka ISDOC to mapuje stejně (`docs/einvoice.md` § 8). |

| `payment.paymentReference` | Platební reference, kterou doklad uvádí: variabilní symbol, nebo pole „Reference“ / „Payment reference“ / „Verwendungszweck“. Když doklad výslovně žádá uvést číslo faktury s platbou, je referencí číslo dokladu. Jinak `null` — číslo faktury se samo od sebe nedoplňuje (D110; v datech `unprinted.paymentReference`). |
| `dates.taxPointDate` | Jen datum uskutečnění zdanitelného plnění uvedené na dokladu („DUZP“, „Datum zdan. plnění“, „Date of supply“, „Tax point“, „Leistungsdatum“). Neodvozuje se z data vystavení, platby ani z textu; doklad od neplátce DPH DUZP nemá. Účtenka: DUZP = datum prodeje (D111). |
| `dates.periodFrom` / `periodTo` | Období plnění z hlavičky dokladu. Nemá-li ho hlavička a všechny řádky nesou totéž období (v textu nebo popisu řádku), je to období dokladu. Řádky s různými obdobími nebo bez období → `null` (D112; v datech `unprinted.period`). |

### Projekce (`tests/corpus/projection.jsonc`)

Jediný zdroj pravdy pro generátor (`invoicegen/expected.py`), PHPUnit
strážce, porovnávač F4 i strážce ukázky promptu
(`tests/Unit/Module/Core/Mail/PromptProjectionCoverageTest` — každá cesta
projekce z `Projection::nodePaths()` musí být v ukázce dokladu profilu
`czech_general`, #103 D107). Čtení je v PHP i Pythonu stejné, dispatch jen
podle typu JSON, pořadí klíčů je významné:

| Uzel | Význam |
|------|--------|
| objekt bez `$ref` | strom klíčů — očekávání má přesně tyto klíče, v tomto pořadí |
| `{ "$ref": "Party" }` | odkaz do `$defs` (jediný klíč objektu) |
| `[ uzel ]` | pole; každý prvek proti uzlu |
| `"jméno"` | list; tvar hodnoty ze `shapes`; `null` = na dokladu není (tvar se nekontroluje, výjimka `const`) |
| `null` | list bez tvaru (platí jen JSON schéma formátu) |

Tvar = objekt s právě jedním klíčem: `regex` (společná podmnožina PCRE
a Python `re`: `^…$`, třídy znaků, `(?:…)`, `{m,n}`, `|`, `\s`, `\S`,
`[0-9]`; ne `\d`, `\p{…}`, `(?>…)`, `++`; bez `~`), `const` (přesná
hodnota, platí i pro `null`), `check` (`number` | `amount` — nejvýš dvě
desetinná místa | `index` — celé číslo ≥ 0 | `tag` — klíč v taxonomii),
`byCountry` (tvar podle klíče `country` v témž objektu, `"*"` povinné —
PSČ cz / sk pět číslic, IČO cz / sk osm číslic, `houseNumber` u `us`
`null`).

Top-level `nullableNodes` = jediné uzly, které smí být `null` jako celek
(`customer` u účtenky). Ostatní objekty projekce jsou vždy přítomné
s `null` v listech; pole bez prvků (`vatRecap` u dokladu bez DPH,
`rowExceptions`) je prázdné pole — schéma formátu `null` u polí nedovolí.

Top-level `informativeNodes` (#103 D114) = uzly (i s potomky), které
evaluace AI porovnává a vykazuje zvlášť (`fields.informative.*`, § 18),
ale nezapočítává do shody polí (`fields.all.*`) ani do dokladů bez
odchylky — volný text bez účetního dopadu; dnes jen `notes.onDocument`.
Očekávání i strážce je kontrolují jako každý jiný uzel, značka platí jen
pro metriky evaluace (`metricsVersion` 2). `Projection::fromArray()`
odmítne cestu, která není uzlem projekce; generátor značku nečte.


Pole projekce: top-level `format`, `formatVersion`, `docType`, `docNumber`,
`selfParty`, `supplier`, `customer`, `dates` {`issueDate`, `dueDate`,
`taxPointDate`, `periodFrom`, `periodTo`}, `currency`, `exchangeRate`,
`vat` {`mode`, `place`, `reverseCharge`}, `payment` {`method`,
`paymentReference`, `specificSymbol`, `constantSymbol`}, `notes`
{`onDocument`}, `rows[]`, `vatRecap[]`, `totals` {`totalBase`,
`totalVat`, `totalAmount`, `totalRounding`}, `_resolve` {`contentTag`
{`tag`, `rowExceptions[]` {`rowIndex`, `tag`}}}; Party `name`, `country`,
`companyId`, `taxId`, `vatId`, `courtRegistration`, `address` {`street`,
`houseNumber`, `city`, `zip`, `country`}, `contact` {`name`, `email`,
`phone`, `web`}, `bankAccount` {`accountNumber`, `iban`, `bic`}; Row
`rowKind`, `item` {`supplierCode`, `ean`, `name`, `description`}, `unit`,
`quantity`, `unitPrice`, `totalPrice`, `priceCalcMode`, `discountPct`,
`discountAmount`, `vat` {`pct`, `supplyKind`, `reverseChargeCode`};
VatRecapEntry `vatPct`, `base`, `tax`, `total`. Pořadí odpovídá schématu
(strážce to ověřuje). Systémová pole a metadata AI (`source`, `docText`,
`accountingDate`, `vatObligationDate`, `registrationCountry`,
`recapSource`, `calcSource`, `rows[].vat.code`, `vatRecap[].vatCode`,
`orderPos`, `computed`, `ourCode`, `paymentTermDays`, `cityPart`,
`displayLine`, `balanceParty`, `dimensions`, `attachments`,
`notes.internal`, z `_resolve` vše kromě štítku a výjimek) mimo projekci.

## 9. Odvozená pole

Pravidla kóduje `invoicegen/expected.py` a sledují prompt analýzy pošty
`modules/core/mail/profiles/czech_general.jsonc` (konstanta
`PROMPT_VERSION`, dnes v4.10.0). Když se prompt změní, změní se modul
a korpus se přegeneruje — jinak evaluace měří proti zastaralé pravdě.

- `docType`: `invoiceReceived` (i účtenka); `selfParty`: `customer`.
- `supplier`: záznam dodavatele bez klíčů generátoru; `customer`: identita
  profilu (kontakt, banka a rejstřík `null`); u účtenky `customer: null`.
- `vat.mode` a `vat.reverseCharge` podle `vatTreatment` (§ 5). Text čl. 138
  (osvobozené dodání) `reverseCharge` nezapíná.
- `vat.place`: podle DIČ dodavatele (prefix `CZ` → `domestic`, prefix státu
  EU vč. `EL` → `intracom`); bez DIČ podle sídla (`cz` → `domestic`, EU →
  `intracom`, jinak `thirdCountry`).
- `dates`: `issueDate`, `dueDate` (účtenka `null`), `taxPointDate`
  (`dates.tax`, u `noVat` `null`), `periodFrom` / `periodTo` — i když je
  období jen v textu řádků a hlavička ho netiskne (`unprinted.period`, D112).
- `payment.method` z dat (účtenka `card` / `cash`), `paymentReference` = VS,
  nebo číslo dokladu, když doklad žádá uvést ho s platbou
  (`unprinted.paymentReference`, D110).
- `notes.onDocument` = jen volná poznámka z dat; zákonná věta k DPH
  (přenesení, čl. 196 / 138, „Nejsem plátce DPH“) je samostatný blok
  šablony a do očekávání nejde — AI ji nejspíš do poznámky opíše,
  porovnávač F4 proto musí text poznámky brát volně.
- `rows[]`: `rowKind: item`, `item.name` = text řádku, `unit` doslova,
  `quantity` bez koncových nul, `unitPrice` a `totalPrice` na setiny,
  `priceCalcMode` (`fromUnitPrice`, u PHM `fromTotal`), `discountPct` z dat,
  `discountAmount` vždy `null` (šablony tisknou slevu v procentech;
  canonical je „pct nebo amount“), `vat.pct` sazba z dokladu (i 0; u `noVat`
  `null`), `vat.supplyKind` u dodavatele mimo ČR na každém řádku, jinak
  `null`, `vat.reverseChargeCode` jen u tuzemského přenesení.
- `vatRecap[]` po sazbách sestupně; u `noVat` `[]`, `totals.totalBase`
  a `totalVat` `null`, `totalAmount` = částka k úhradě, `totalRounding` `0`.
- `_resolve.contentTag.rowExceptions`: `[{rowIndex (od 0), tag}]` z `tag`
  řádků, `[]` bez výjimek; štítky v taxonomii.
- `exchangeRate`: `null` (kurz na dokladech korpusu není).

## 10. Rovnocenné tvary

Implementuje porovnávač F4, na obě strany:

1. na straně výstupu `null` ≡ chybějící klíč;
2. `totalRounding` `0` ≡ `null`;
3. prázdné pole (`rowExceptions`, `vatRecap`) ≡ `null`;
4. objekt se všemi listy `null` (`contact`, `bankAccount`, `address`,
   `customer`) ≡ `null` — korpus píše u přítomné strany vždy objekt,
   u účtenky `customer: null`.

## 11. Tvary hodnot (D15)

Kanonický tvar hodnot v očekávaném výsledku. Vychází z toho, co už dělá
produkce (země malými v `IsdocReader`, `CanonicalParty` a promptu; ulice
a číslo zvlášť). Tvary implementuje produkční knihovna
`world.validations` (#118): normalizátor canonicalu běží na vstupu AI
i ISDOC a v applieru a porovnávač (`ValueShapes`) na tutéž knihovnu
deleguje, takže `matchNormalized` u sdílených tvarů hlídá regresi
(§ 18). Sloupec *Tvar v projekci* je jméno ze `shapes`.

| Hodnota | Tvar | Příklad | Tvar v projekci |
|---------|------|---------|-----------------|
| země (strana i adresa) | ISO 3166-1 alpha-2 malými | `cz`, `de`, `us` | `country` |
| měna | ISO 4217 velkými | `CZK`, `EUR` | `currency` |
| PSČ | `cz`, `sk`: 5 číslic bez mezery; jinde jak na dokladu, bez okrajových mezer | `76001`, `10115`, `94105` | `zip` (byCountry) |
| ulice a číslo | kde číslo následuje ulici (`cz`, `de`): `street` bez čísla, `houseNumber` jak na dokladu včetně lomítka; kde číslo ulici předchází (`us`): celý řádek v `street`, `houseNumber` `null` | `Pilařská` + `1204/7`; `500 Market Street, Suite 200` + `null` | `text`, `houseNumber` (byCountry) |
| obec | bez PSČ a bez zkratky státu (`us`) | `Zlín`, `San Francisco` | `text` |
| IČO | `cz`, `sk`: 8 číslic včetně vedoucích nul; jinde jak na dokladu | `05123456` | `companyId` (byCountry) |
| DIČ / VAT ID | velkými, s prefixem země, bez mezer; `taxId` = národní daňové číslo — cz `taxId` = `vatId`, zahraniční jen z dokladu, jinak `null` (D115, § 8) | `CZ52654150`, `DE123456789` | `vatId` |

| číslo účtu (`cz`) | `[předčíslí-]číslo/kód banky`, bez vedoucích nul, bez mezer | `19-2000145399/0800` | `accountNumber` |
| IBAN | velkými, bez mezer | `CZ6508000000192000145399` | `iban` |
| BIC | velkými | `GIBACZPX` | `bic` |
| e-mail | malými | `fakturace@dodavatel.example` | `email` |
| telefon | `+` a číslice, bez mezer | `+420577123456` | `phone` |
| web | malými, bez schématu a koncového lomítka | `www.dodavatel.example` | `web` |
| datum | ISO 8601 | `2026-08-25` | `date` |
| částka | číslo zaokrouhlené na setiny | `10330.58` | `amount` |
| množství, procenta | číslo bez koncových nul | `0.643`, `12.5`, `5` | `number` |
| EAN | 8 nebo 13 číslic | `4260999100013` | `ean` |
| platební reference (VS) | číslice, velká písmena, pomlčka, lomítko; bez mezer, nejvýš 35 — VS, nebo číslo dokladu, když o něj doklad žádá (D110) | `20261180`, `INV-2026-0388` | `reference` |
| symboly (KS, SS) | jen číslice, nejvýš 10 | `0308` | `symbol` |
| jednotka, názvy, texty | jak na dokladu, bez okrajových mezer | `m2`, `ks` | `text` |

Na PDF se hodnoty tisknou tak, jak je tisknou skutečné doklady (PSČ
s mezerou, IBAN po čtveřicích, telefon s mezerami, americká adresa se
zkratkou státu) — rozdíl mezi tiskem a kanonickým tvarem je přesně to,
co zachycuje normalizace (#118); strážce `CorpusValueRulesTest` hlídá, že
každé očekávání je už v kanonickém tvaru a bez nálezu validátoru.

## 12. Build

```bash
python3 tests/corpus/cz/build.py [--only NNNN]... [--force] [--verify-identities] [--fetch-rates] [--no-datasets] [--fidelity=warn|error] [--refresh-approved]
```


1. Validace identit (součty, disjunkce s demem), datových souborů
   (§ 4 — vč. bloku `unprinted`: období „jen v řádcích“ musí nést text
   některého řádku v tištěném tvaru) a párů podob.
2. Kurzovní lístky (§ 7): z buněk matice se odvodí účetní data dokladů
   v cizí měně; s `--fetch-rates` se ze služby kurzů stáhnou chybějící
   lístky (síť), jinak build lístky jen čte z `exchange-rates/` —
   chybějící lístek k účetnímu datu je chyba s radou spustit
   `--fetch-rates`. Výpis per měna a datum: použitý lístek a kurz. Plný
   běh (bez `--only`) smaže lístky, které žádný doklad nepotřebuje
   (použité a jejich rezervy zůstávají).
3. Pro každou buňku matice: výpočet, očekávaný výsledek (zapisuje se vždy —
   je deterministický), HTML a jeho hash (sha256 HTML + voleb papíru).
4. PDF se renderuje jen tehdy, když chybí, hash se liší od
   `build-state.json`, nebo s `--force` — PDF z Chromia není bajtově
   deterministické a přegenerování všeho by dělalo šum v diffech. Klíč
   stavu je `<profil>/NNNN-<slug>`; plný běh zastaralé klíče prořeže.
5. U podoby `pdfIsdoc` soubor `out/<profil>/NNNN-<slug>.isdoc` přes
   `php bin/shpd-server einvoice-render` (#119, `docs/einvoice.md` § 8):
   vstup = očekávaný výsledek + `rows[].computed` (DPH per řádek
   z `compute.py`), UUID z cesty buňky `corpus/cz/<profil>/NNNN-<slug>` —
   výstup je deterministický, generuje se **vždy** a výpis říká „ISDOC
   zapsán / beze změny" podle obsahu; `build-state.json` se ho netýká.
   Buňce podoby `pdf` se `.isdoc` smaže, plný běh maže i sirotky. Selhání
   příkazu = build končí chybou s jeho výstupem; bez `vendor/` poradí
   `composer install`.
6. Výpis per buňka: součty, „PDF beze změny / přegenerováno“, stav ISDOC,
   vynechané buňky s důvodem.
7. **Věrnost tisku** (#103 D105, `invoicegen/fidelity.py`): text PDF
   každé buňky (`pdftotext` bez `-layout`, poppler-utils; i u PDF beze
   změny — čte se z disku) musí obsahovat každou ne-`null` hodnotu
   identifikátorů očekávání (`IDENTIFIER_PATHS`: číslo dokladu, IČO, DIČ,
   účet, IBAN, BIC, VS / KS / SS, e-mail, telefon, web, spisová značka,
   `rows[].item.supplierCode` / `ean` / `description`), porovnání bez
   bílých znaků (IBAN po čtveřicích, telefon s mezerami, zalomení přes
   řádek); platební reference rovná číslu dokladu (`unprinted`, D110) se
   tak najde jako číslo dokladu. Nález = řádek `chybí na PDF: <cesta> = <hodnota>` pod buňkou
   a souhrn po poli; `--fidelity=error` (výchozí) končí 1 před sestavením
   sad, `--fidelity=warn` jen vypíše (diagnostika při úpravě šablon).
8. Sestavení datových sad `tests/datasets/cz/<profil>/` (§ 16; vždy ze
   všech datových souborů, i s `--only`; `--no-datasets` přeskočí) a řádek
   per sada s počtem zpráv, kurzovních lístků a vynechaných buněk. Před
   smazáním `expected/` build porovná existující kopii snímku hlavní
   knihy s `profiles/<profil>/approved/general-ledger.json` — rozdíl je
   chyba s oběma cestami (schválený snímek se změnil bez přestavění sady,
   #103 D116); nový schválený snímek převezme jen `--refresh-approved`,
   chybějící kopie se vytvoří bez chyby. Zpráva

   buňky podoby `pdfIsdoc` dostane `.isdoc` z `out/<profil>/` jako druhou
   přílohu (#103 D75; řeší O1 #119) — build kontroluje, že `.isdoc`
   existuje právě u podoby `pdfIsdoc`.

`--fetch-rates` (síť, jednorázově po přidání dokladu v cizí měně nebo
změně jeho data): pro každé účetní datum D dotaz na službu kurzů
(`docs/exchange-rates.md` § 9, `listType` 1, okno D − 7 … D) a uložení
posledních **dvou** lístků s `validFrom` ≤ D — použitého a předchozího
pracovního dne — jako `exchange-rates/<validFrom>-cz.cnb.daily.json`
(lístek služby doslova, 2 mezery, `\n` na konci; existující soubor se
nepřepisuje). Bez lístku pro D končí chybou (exit 2 = síť nebo služba).
Bez přepínače build na síť nesahá.

Gotenberg jako demo (`GOTENBERG_URL`, `docs/render.md`); volby papíru per
šablona v hlavičce `<!-- pdf: paperWidth=80mm … -->` (účtenka). Šablona
`cs-c` je vícestránková: okraje přes `@page`, opakovaná hlavička tabulky,
číslo strany v okrajovém boxu `@bottom-right` (Chromium ≥ 131).

`--verify-identities` (síť, po změně identit): ARES — IČO neexistuje
(404) a název má nula zásahů; VIES — každé DIČ (i CZ) neplatné. Vše OK →
přepíše řádek `verifiedAt` dnešním datem a pokračuje buildem; selhání →
exit 1 a identity vyměnit; nedostupný registr (429, 5xx, síť) → exit 2,
identity se neoznačí jako ověřené. Bez přepínače build na síť nesahá.

Šablony korpusu v `templates/` skládá `invoicegen/corpusprint.py`
(`template_values`; `build.py` jen předává buňku): odběratel bez DIČ
u neplátce, sloupec slevy jen když ji některý řádek má, **sloupec Kód /
Code jen když kód má některý řádek, EAN a popis řádku drobně pod názvem
položky** (`render_rows`, #103 D102 — účtenka kódy netiskne, proto je
validace dat na účtence odmítne), spisová značka s popiskem podle jazyka
(D103), měna podle dokladu, texty k DPH podle `vatTreatment`, období
plnění, tiskový tvar hodnot. Demo šablony a data se nemění.

## 13. Strážce korpusu (PHPUnit)

`tests/Unit/Corpus/CorpusExpectedTest.php`, bez sítě a bez Gotenbergu:

- projekce je dobře utvořená (tvary, `$ref`, `byCountry`) a je podmnožinou
  schématu formátu ve stejném pořadí;
- matice `data/*.jsonc` × profily bez `skipProfiles` je úplná: ke každé
  buňce existuje očekávání i PDF, buňka podoby `pdfIsdoc` má `.isdoc`
  a buňka `pdf` nemá, žádné sirotky v `expected/` a `out/` (ani `.isdoc`),
  profily v `identities.jsonc` odpovídají;
- každý `out/**/*.isdoc` projde XSD 6.0.1 i 6.0.2; round-trip čtečkou
  proti očekávání hlídá `IsdocCorpusRoundTripTest` (`docs/einvoice.md` § 8);
- každý `expected/**/*.json` (data provider per soubor): projde
  `SchemaValidator` proti `shpd.docs.document.v1`; má přesně klíče
  projekce v jejím pořadí a tvary hodnot (regexy, `byCountry`, štítky
  z taxonomie); formát souboru (2 mezery, bez escapování, `\n`);
  aritmetika — řádek `qty × unitPrice × sleva` (±0,01; `fromTotal` < 1,00),
  `base + tax = total`, `tax = base × pct` (±0,01), Σ řádků proti
  rekapitulaci podle `vat.mode`, Σ rekapitulace = součty, `totalBase +
  totalVat + totalRounding = totalAmount`, `rowExceptions` v rozsahu
  a bez duplicit; shoda s datovým souborem po sloučení přepisu profilu
  (číslo, měna, počet řádků, štítek, účtenka, varianta z názvu, podoba z datového souboru a pravidlo D10 pro `pdfIsdoc`).

- datové sady odpovídají korpusu (`testDatasetsMatchCorpus`, § 16): ke
  každé buňce zpráva v `tests/datasets/cz/<profil>/mail/`, žádná navíc,
  `canonicalJson` po odebrání doplněných polí shodný s očekáváním, PDF
  v sidecaru = PDF korpusu, zpráva K řešení s otevřeným návrhem.

Jeden doklad: `vendor/bin/phpunit --filter 'CorpusExpectedTest.*0101-domestic-goods'`.
Problémy se sbírají do jednoho assertu s tečkovanými cestami
(`rows[3].vat.pct`).

## 14. Jak přidat doklad

1. Zvol variantu a podobu → `NNNN-<slug>`; nová varianta = záznam
   v `invoicegen/corpus.py` (`VARIANTS`) a řádek v tabulce § 6.
2. Nový dodavatel → záznam v `identities.jsonc` (kanonický tvar, `.example`),
   kandidáty IČO / IBAN / DIČ vyrob pomocníky z `invoicegen/checks.py`,
   pak `build.py --verify-identities`.
3. Napiš `data/NNNN-<slug>.jsonc` (§ 4); vynechané profily do
   `skipProfiles` s důvodem, přepisy do `overrides`.
4. `python3 tests/corpus/cz/build.py --only NNNN`, prohlédni PDF.
5. `vendor/bin/phpunit --filter CorpusExpectedTest`,
   `cd tools/invoice-generator && python3 -m unittest`.
6. Doplň matici v § 6 a commitni `data/`, `out/`, `expected/`,
   `build-state.json` (a identity) spolu s přegenerovanými
   `tests/datasets/` v jednom commitu.

Nová šablona = soubor v `templates/` + jazyk v `TEMPLATE_LOCALE`
(`build.py`); účtenkové šablony v `RECEIPT_TEMPLATES` (`corpus.py`).

## 15. Pasti a mimo rozsah

- **Očekávaný výsledek se nikdy needituje ručně.** Změna = úprava
  datového souboru nebo generátoru a nový build.
- **Demo se nemění.** Šablony a data dema jsou vázané na video; korpus má
  vlastní kopie šablon. Identity se nesmí překrývat (build kontroluje).
- **Telefon mimo pravidlo `000` build odmítne** (`validate_identities`,
  § 3): nový dodavatel dostane číslo rovnou s `000` za kódem země (americký
  jen z rozsahu 555-01xx). Číslo, které vypadá skutečně, může patřit někomu
  živému a tiskne se do veřejného PDF; model může `000` v analýze
  „opravovat“ — to je nález evaluace, ne důvod pravidlo obejít.
- **Řádek se štítkem `it.hardware` / `office.equipment` nad 80 000 Kč**
  návrh účtu nedostane (`amountGuard` „možný dlouhodobý majetek“,
  `economy.items.contentTagDefaults`) — Použít pak založí položku z řádku
  a kontrola 2 (§ 17) hlásí rozdíl. Hranice se počítá z ceny řádku, jak
  ji doklad uloží: u neplátce a spolku **včetně DPH**. Varianta 12 má
  proto základ dokladu nad 100 000 Kč, ale každý řádek pod 80 000 Kč
  i s daní.
- **Pole projekce nechybí** — chybějící klíč by znamenal „neporovnávat“.
- **Pravidla odvozených polí sledují prompt** (§ 9).
- **`exemptIntraCommunity` ≠ `reverseCharge`**: čl. 138 `reverseCharge`
  nezapíná; samovyměření u zboží z EU zapne místo plnění
  (`docs/document-interpretation.md` § 6.5).
- **Účtenka v podobě `pdfIsdoc` neprojde** (D10 #119): ISDOC je výměna
  mezi dvěma českými subjekty s IČO, účtenka nemá odběratele. Totéž platí
  pro zahraničního dodavatele.
- **Žádný `float` ve výpočtu ani v zápisu JSON.**
- **DS ID** (`xxxx-xxxx-xxxx-xxxx`) nesmí v datech vzniknout —
  `scripts/check-sensitive.py`.
- **Změna podoby mění hash datové sady** (`expected/messages.json` nese
  `form`): běhy evaluací před 20. 10. 2026 (#119 krok 1) nejsou „nad
  aktuální sadou" a jejich `byForm` nejde 1:1 srovnat s novými.
- **Build volá PHP** (`bin/shpd-server einvoice-render`) — potřebuje
  `composer install`.
- **Build volá `pdftotext`** (poppler-utils) kvůli věrnosti tisku (§ 12,
  D105) — bez něj končí chybou, nic se nepřeskakuje. Nesedí-li hodnota
  kvůli tisku (dělení slov, ligatura), řeší se šablona, ne výjimka
  v kontrole.
- **Kontrola věrnosti tisku nenajde popisek v hodnotě** (E2 z 23. 10.
  2026): „Spisová značka C …“ v identitách byla na PDF doslova, substring
  seděl. Hodnotu s popiskem hlídá `validate_identities` (§ 3); nové pole
  tvaru „popisek + hodnota“ potřebuje vlastní pravidlo, ne D105.
- **Období „jen v řádcích“ se nehlídá proti textu PDF** (`unprinted.period`,
  D112): počátek období se často kryje s datem vystavení (0801: 1. 9.),
  kontrola by našla datum hlavičky, ne období. Validace dat proto žádá obě
  data v textu některého řádku; že je text řádku na PDF, hlídá D105 u popisu
  a tisk názvu položky u textu.
- **Změna štítků řádků mění obraty po účtech**: schválený snímek hlavní
  knihy (`profiles/<profil>/approved/general-ledger.json`, § 17) je pak
  třeba přepsat (`dataset-verify --write-ledger-snapshot`) a rozdíl
  zkontrolovat, jinak kontrola 6 selže.

Mimo rozsah F1 a F2: ISDOC v datových sadách (O1 #119), ISDOC vložený do PDF
(#119 fáze 2), evaluace AI (F4; porovnávač vznikl ve F3, § 17), normalizace v produkci
(#118), kurzy (#121), druhá vlna variant (dobropis, zálohová faktura
s odpočtem zálohy, slovenské profily, identifikovaná osoba), soukromé
sady s reálnými doklady. Apply návrhů a porovnání s očekáváním je F3
(§ 17).

## 16. Datové sady z korpusu (F2)

Zadání a rozhodnutí D19–D25: `tasks/testing-phase2.md`; formát sad, seed
a manifest: `docs/datasets.md`. Pro každý profil jedna sada
`tests/datasets/cz/<profil>/` (`shpd.dataset.v1`), kterou `dataset-seed`
naplní do čistého zdroje dat. Každá buňka matice je v sadě **došlá
zpráva s PDF a ideální analýzou**: očekávaný výsledek vložený jako
snapshot analýzy (*snapshot mode*), zpráva **K řešení** / **Analyzováno**
s otevřeným návrhem — bez volání AI. Slouží F3 (apply všech návrhů),
testerovi (ruční proklik na realistických datech) a F4 (zprávy pro
evaluaci).

### Základ profilu (`profiles/<profil>/`, ručně)

Všechny tři profily mají `economy.accountChartSeed: true` — výchozí osnova
druhu se po seedu doplní (#185 D90).

| Profil | Sada | `economy.accountChart` | `economy.vatAgenda` | Registrace DPH | Vlastní účet |
|--------|------|------------------------|---------------------|----------------|--------------|
| `vat-payer` | `cz-vat-payer` | `default` | `true` | CZ, měsíční, od 1. 1. 2026, DIČ z identity | ano |
| `non-payer` | `cz-non-payer` | `default` | `false` | — | ano |
| `association` | `cz-association` | `npo` | `false` | — | ano |

Všechny profily nesou i výchozí pokladnu `POK` (`setup/cash_desks.jsonc`, účet
211100, `is_default`): účtenku hrazenou hotově bez `cashDesk` dostane při
apply výchozí pokladna a účtuje se na 211 místo chybové masky `211???`
(F3 nález E, `docs/exchange-format.md` → `cash_desk_defaulted`).

`profile.jsonc` nese název, titulek, popis, **pevné** `created` (sada je
deterministická) a `provision` (`{ "accountingItems": "all" }` — seed
založí všechny položky nabídky podle osnovy; dřívější `serverAi` zaniklo,
#126 D9 — serverové AI připojení plyne z třídy dat `free`, kterou seed
nastaví po resetu). `setup/*.jsonc` jsou soubory
sekce `setup/` sady (`shpd.dataset.setup.v1`): `settings` (čtyři parametry
vrstvy C, `economy.homeCurrency czk`, `economy.fiscalYearStartMonth 1`),
`vat_registrations` jen u plátce, `bank_accounts` (fiktivní účet s mod 11
a odpovídajícím IBAN — build to kontroluje). Hodnoty sloupců se ověřují
proti `dataset-dump` ručně nastaveného zdroje dat; základ nese jen to,
co se liší od čerstvého DS (`mailboxes.jsonc` proto chybí — `default`
stačí).

### Sestavení (`invoicegen/dataset.py`)

Spouští ho build korpusu po očekáváních a PDF; výsledek je deterministický
(stejný korpus = bajtově stejné soubory). Sada obsahuje:

- `manifest.jsonc` — `country: cz`, `profile`, `provision`, `counts`
  jen pro `setup` / `exchangeRates` (jen když sekce je) / `persons` / `mail`;
- `setup/` — kopie základu profilu v konvenci sad;
- `exchangeRates/NNNN-<slug(listType-validFrom)>.jsonc` — kurzovní lístky
  (#103 D72, `docs/exchange-rates.md` § 7) jen u sady s dokladem v cizí
  měně (plátce 6 dokladů, neplátce a spolek jen varianta 6): pro každý
  takový doklad lístek, který resolver použije k účetnímu datu, a rezerva
  z předchozího pracovního dne (§ 7); pořadí (`listType`, `validFrom`),
  obsah ve tvaru `ExchangeRatesExporteru` (`format, listType, homeCurrency,
  validFrom, [validTo], [listNumber], rates` podle měny, kurz jako float
  po PHP — `24.0`) a bez měn mimo `world.base.currencies` (ČNB vyhlašuje
  i XDR, seed by ho vyřadil s varováním);
- `persons/0001-<slug>.jsonc` — vlastní firma (`isOwn`, V pořádku,
  sídlo z identity; banku nese číselník); dodavatelé v sadě **nejsou**
  (D21), založí je Použít návrhu — `0V01` dodavatele založí, `0V02` ho najde;
- `mail/NNNN-<slug(messageId)>.jsonc` + `.files/<doklad>.pdf` — zpráva
  per buňka, `messageId` `MSG-CORPUS-<VP|NP|AS>-<NNNN>`, pořadí a názvy
  souborů jako z `dataset-dump` (podle `receivedAt`, `messageId`); zpráva
  buňky podoby `pdfIsdoc` má v sidecaru i `<doklad>.isdoc` z `out/<profil>/`
  jako **druhou přílohu** (`order` 2, MIME `text/xml` — tak ho po seedu
  určí `finfo` a dump zapíše; `IsdocImportService` bere příponu i tento
  MIME; #103 D75). Ideální analýza zůstává beze změny: `canonicalJson.
  attachments` nese jen PDF (`att:1`);
- `expected/` — očekávání pro `dataset-verify` (F3, § 17): kopie
  `projection.jsonc`, `vat.json` a `costs.json` z generátoru (částky
  v domácí měně — doklad v cizí měně přepočtený kurzem k účetnímu datu,
  § 7; `currency` záznamu je měna dokladu) a `exchange-rates.json`
  (`{messageId, currency, rateDate, listType, validFrom, rate}` jen pro
  doklady v cizí měně v pořadí zpráv, `[]` bez nich — `rateDate` = účetní
  datum, `rate` za jednotku na 6 míst), schválený snímek deníku
  `general-ledger.json` z `profiles/<profil>/approved/`; pro evaluaci AI
  (F4, § 18) `messages.json` = zpráva → buňka korpusu (`{messageId, stem,
  variant, form}` v pořadí zpráv). Není to sekce sady — seed ji ignoruje,
  do `counts` nejde.

Zpráva: předmět podle jazyka šablony („Faktura <číslo>“ / „Invoice
<číslo>“ / „Účtenka <datum>“), odesílatel = dodavatel; doklad bez e-mailu
(účtenka) přijde jako sken poslaný sám sobě (`doklady@<profil>.example`,
jméno vlastní firmy); `receivedAt` = den vystavení + 1 v 08:00;
`sourceType` e-mail; `docState` 20, `analysisState` 30; `aiTitle` ve
tvaru promptu („Faktura 2026/0882 — Dodavatel s.r.o., 5 798,14 Kč“).
`analyses[0]`: `status` 2, `resolution` null, model `corpus-ideal`,
`promptVersion corpus`, profil `czech_general` (profil analýzy čerstvého
DS — neznámý kód by seed tiše zahodil), `confidence 1.0`, tokeny, čas
i cena 0, `analyzedAt` = `receivedAt` + 1 min. `canonicalJson` =
očekávání + pole, která nese skutečná analýza a projekce je nemá:
`source` (`aiExtraction`, `extractedAt`, `confidence 1.0`,
`promptVersion corpus`), `attachments` (`[{filename, mimeType, kind
original, ref att:1}]`), `_resolve.contentTag.tagSource llm`
a `tagConfidence 1.0`; nic jiného se nemění, `null` zůstává. `analysisJson`
= syntetický výstup promptu (`overall_confidence`,
`message_classification`, `document.extracted_json` = canonical bez
`_resolve`).

**Byte-shoda s dumpem.** `dataset-dump` naseedovaného DS dává v sekci
`mail/` bajtově stejné soubory jako sada. Proto sada nese i pole, která
by jinak doplnil seed nebo dump (`created` zprávy = `receivedAt`,
`sourceType`, `size` a `sha256` přílohy, `created` analýzy, nulové tokeny
a cena), a čísla zapisuje tak, jak projdou PHP: hodnoty sloupců jako
`DatasetWriter` (`1.0` zůstává `1.0`), bloby `analysisJson`
a `canonicalJson` jako `json_decode` → `json_encode` v seedu (celé
hodnoty int: `2340.00` → `2340`, `1.0` → `1`; ostatní nejkratší float:
`486.50` → `486.5`). „Doslova“ u canonicalu tedy znamená stejné klíče,
pořadí, `null` a hodnoty — ne stejné bajty jako `expected/` (ty mají
2 mezery a `486.50`). `att:1` v `analysisJson` seed nepřemapovává (jen
v `canonicalJson`), dump ho také nemění.

### Jak sadu naseedovat

```bash
php bin/shpd-server ds-create --name "Korpus plátce" --language cs --country cz --no-cron
cd /opt/shipard/data-sources/<id>
shpd-ds dataset-seed /cesta/k/repu/tests/datasets/cz/vat-payer -y
```

Z vývojářského dashboardu totéž bez terminálu: pole **Data** ve formuláři
Nový zdroj dat (sada se nahraje hned po založení), nebo **Nahrát datovou
sadu** u volného zdroje dat v seznamu (§ 18, F6c).

`dataset-seed` si na čerstvém DS doplní schéma (`ds-upgrade`), zapíše
nastavení, resetuje DS, založí fiskální rok 2026 a účetní položky
z nabídky (57 / 57 / 31) a naseeduje vlastní firmu a zprávy
(22 / 18 / 18); před zprávami nahraje kurzovní lístky sekce
`exchangeRates/`, takže návrh v cizí měně dostane při Použít kurz
z lístku sady (#121 D6). Zdroj dat jiné země odmítne v preflightu. Po
Použít tuzemského návrhu se naučí pravidlo IČO → štítek (`tagSource:
llm`), stejně jako po skutečné analýze. Seed nespouští předzpracování —
zpráva s ISDOC je už Analyzovaná, druhá příloha jen leží u zprávy (D75).

### Pasti

- **Sady se needitují ručně** — změna = základ profilu, korpus nebo
  generátor a nový build; strážce `CorpusExpectedTest::testDatasetsMatchCorpus`
  hlídá soulad s korpusem (vč. ISDOC jako druhé přílohy právě u podoby
  `pdfIsdoc`), `DatasetExpectationsTest` přepočítává `vat.json`
  a `costs.json` do Kč vlastním resolverem nad lístky korpusu, hlídá
  `exchange-rates.json` a bajtovou shodu kopií schválených souborů
  (`expected/general-ledger.json` = `profiles/<profil>/approved/`, D116).

- **Lístky se needitují ručně** — `exchange-rates/` plní jen `--fetch-rates`
  (skutečné lístky ČNB); změna účetního data dokladu v cizí měně = nový
  `--fetch-rates`, plný build staré lístky uklidí.
- **`created` v manifestu je pevné** — razítko buildu by měnilo sadu při
  každém běhu.
- **Účetní položky nejsou provisioner.** Seed je vytvoří, protože o to
  sada požádala; `ds-upgrade` je nevrací ani nedoplňuje.
- Sekce `fiscalYears` a `accountingItems` v souhrnu seedu nemají soubory
  ani `counts` — build je do manifestu nepíše.

## 17. Ověření zaúčtování (F3)

Zadání a rozhodnutí D26–D30: `tasks/testing-phase3.md`, issue #103.
Účetní polovina testování: nad zdrojem dat naseedovaným sadou (§ 16)
příkaz `shpd-ds dataset-verify <sada>` (`docs/cli.md`) použije všechny
otevřené návrhy jako doklady **V pořádku** a ověří, že hotový doklad
odpovídá návrhu, Použít nezaložilo položku, přiznání DPH a kontrolní
hlášení i náklady odpovídají očekávání spočtenému nezávisle na Shipardu
a deník odpovídá schválenému snímku. Kontroly jedou nad všemi doklady
sady, i z dřívějšího běhu — druhý běh (i `--no-apply`) dá totéž.
Doklady v cizí měně (8 u plátce, 4 u neplátce i spolku) dostanou při
apply kurz z lístků sady (`exchangeRates/`, #121 D6) a jejich očekávání
DPH i nákladů jsou v domácí měně (§ 16, #103 D73); přeskakování D30
skončilo 2026-10-20 (D74).

### Očekávání v sadě (`expected/`)

Staví je build korpusu (`invoicegen/reporting.py`, `dataset.py`), ze
stejných hodnot jako očekávaný canonical (D5), v `Decimal`:

- `projection.jsonc` — bajtová kopie papírové projekce; sada je soběstačná;
- `vat.json` — jen u profilu s agendou DPH (`economy.vatAgenda` v základu
  profilu), jinak `[]`. Záznam per zpráva: `messageId`, `variant`,
  `currency`, `period` (`YYYY-MM` podle DUZP; `null` u dokladu bez DPH),
  `return` `{řádek: {base, tax}}` a `controlStatement` `{section, supplierVatId,
  documentNumber, taxPointDate, rates {sazba: {base, tax}}, reverseChargeCode}`
  (`null` bez oddílu). Částky jsou v **domácí měně**: doklad v cizí měně
  přepočítá generátor kurzem k účetnímu datu (D73, D78 — § 7), `currency`
  zůstává měna dokladu.
- `costs.json` — `{messageId, currency, cost}`: náklad = Σ MD třídy 5 bez
  zaokrouhlení; plátce základ (doklad bez DPH celková částka), neplátce
  a spolek základ + DPH (#97); v domácí měně, každá účtovaná částka
  přepočtená zvlášť — plátce položky rekapitulace (samovyměření po
  druzích plnění), neplátce řádky s DPH dodavatele dorovnané na
  rekapitulaci papíru; haléřový zbytek proti celkem × kurz jde na účet
  zaokrouhlení (nález H); `currency` = měna dokladu.
- `exchange-rates.json` — jen doklady v cizí měně (D79): `{messageId,
  currency, rateDate, listType, validFrom, rate}` — datum kurzu (DUZP, bez
  něj datum vystavení), lístek podle pravidla platnosti a kurz za jednotku
  z lístků korpusu; `[]` bez cizí měny. Čte kontrola 5; sada bez souboru
  ji přeskočí.
- `general-ledger.json` — schválený snímek hlavní knihy, kopie
  `profiles/<profil>/approved/general-ledger.json` (jen když existuje).

**Mapování DPH** (`tests/corpus/cz/vat-reporting.jsonc`, D28, schválené
2026-10-14): varianta → režim a oddíl KH; řádky přiznání určuje sazba
(`regimes`: tuzemský odpočet 21 % → 40, 12 % → 41; samovyměření má řádek
daně na výstupu i odpočtu, snížená sazba na sudých řádcích 4, 6, 11, 13,
44 — v první vlně se nevyskytuje). Doklad se samovyměřením tiskne 0 %,
českou sazbu dává `czRate` a daň = základ × sazba. `B2orB3` = B.2 nad
práh `controlStatementThreshold` (celková částka vč. DPH), jinak B.3;
účtenka vždy B.3; `none` = bez řádků i oddílu (dodavatel neplátce).
U plnění z EU platí režim **per řádek** podle druhu plnění (`supplyKind`:
zboží → ř. 3, služba → ř. 5 — dopravné na faktuře za zboží je služba,
jak ho vede Shipard; nález G 2026-10-20); každá skupina se přepočítá
a zdaní zvlášť, jako položka rekapitulace per kód.

Strážce `tests/Unit/Corpus/DatasetExpectationsTest.php`: projekce v sadě
= korpus, kopie schválených souborů = `profiles/<profil>/approved/*`
bajtově (a žádná kopie snímku bez schváleného zdroje; #103 D116 — po
1489cc35 zůstaly kopie dva dny zastaralé a build je tiše srovnal), právě
jeden záznam per zpráva, mapování pokrývá všechny varianty a jen řádky
formuláře DP3, částky záznamů přepočítané z `expected/<profil>/`
nezávisle na generátoru.


### Preflight a apply

Preflight nic nemění a při nálezu končí exit 2: server mimo `production`,
země sady = země zdroje dat a schémata (`DatasetPreflight`), každá zpráva
ve zdroji dat je ze sady a každý doklad (i v Koši) vznikl ze zprávy sady.
Je to pojistka proti ostrým datům — žádný `--force`.

Apply: zprávy v pořadí přijetí (`0V01` založí dodavatele, `0V02` ho
najde), `MessageProposalApplier::apply()` s `targetDocState` 40
a `autoCreateMode` liberal. Volby `createMissingEntities`
a `rejectOnIssues`, které zadání jmenuje, schéma dokladu nenese (#166
D56) — chyba blokuje vždy, varování nikdy. Selhání apply jedné zprávy je výsledek
(exit 1), ne pád.

### Kontroly

1. **Věrnost apply** (D27, `ApplyFidelityCheck`): export potvrzeného
   dokladu (`DocumentExporter`) přes adaptér `SavedDocumentProjection`
   ≟ `canonicalJson` použitého návrhu porovnávačem
   `modules/core/exchange/src/Compare/` nad projekcí sady (ořez na klíče
   projekce, tvary hodnot § 11, rovnocenné tvary § 10, tolerance 0,005,
   řádky po pozicích, výjimky štítků řádků podle `rowIndex`). Porovnávač
   sdílí F4.
2. **Položky a účty** (`ItemsAndAccountsCheck`, economy.items): žádná
   položka mimo nabídku osnovy a mimo sekci `items/` sady (formulace
   nezávislá na běhu), při apply počet položek před = po; každý řádek má
   položku s účtem a se štítkem řádku z návrhu; deník dokladu bez
   chybných řádků.
3. **DPH** (`VatReportingCheck`, economy.vat): záznamy použitých dokladů
   sečtené po obdobích ≟ `economy.vat.returnLive` a
   `controlStatementLive` nad instancemi období, do kterých data spadají
   (instance najde kontrola sama, i ty, kam Shipard zařadil doklad bez
   očekávání); KH B.1 / B.2 / A.2 po dokladech (DIČ + evidenční číslo,
   datum, pásma základ / daň, kód plnění), B.3 součty. Prázdné `vat.json`:
   žádný doklad v období DPH a žádný pohyb na 343.
4. **Náklady** (`CostsCheck`, economy.accounting): Σ MD účtů `5%` per
   doklad bez řádků zaokrouhlení ≟ `costs.json`. Zaokrouhlení se vyřazuje
   **podle původu řádku**, ne podle účtu (#122 D5): hlavičkový krok
   předpisu `rounding.*` dává řádek bez operace s textem „Zaokrouhlení
   dokladu“ (`CostsCheck::ROUNDING_TEXT`, strážce `CostsCheckTest`) — na
   548 / 549 jsou i pojištění a bankovní poplatky, které do nákladu patří.
   Doklad v cizí měně: náklad v domácí měně kurzem generátoru (`currency`
   záznamu je měna dokladu, jen informativní).
5. **Kurzy** (D79, `ExchangeRateCheck`, economy.exchangeRates): per
   použitý doklad v cizí měně uložené účetní datum a kurz ≟
   `expected/exchange-rates.json` (DUZP, bez něj datum vystavení — D78;
   lístek podle pravidla platnosti, spočteno generátorem) a kurz, který
   k témuž datu dohledá `ExchangeRateResolver` nad lístky zdroje dat,
   ≟ totéž včetně lístku (`listType`, `validFrom`). Sada bez souboru
   = přeskočeno.
6. **Deník** (D29, `LedgerSnapshotCheck`): `economy.accounting.generalLedger`
   analyticky za nejmenší povolenou granularitu pokrývající měsíce
   použitých dokladů (měsíc → čtvrtletí → pololetí → rok) ≟ snímek přes
   `ReportDiff`; chybějící snímek = přeskočeno.

### Výjimky věrnosti (schválené 2026-10-14)

Pole, která apply mění záměrně — `ApplyFidelityCheck::EXCEPTIONS*`, každé
s důvodem a odkazem na kód. **Další se nepřidává bez schválení**: kandidáti
z běhu se sepíší a člověk rozhodne.

| Cesta | Kdy | Proč |
|-------|-----|------|
| `rows[].item.supplierCode` | vždy | kód dodavatele se učí per položka a dodavatel, účetní položka sdílená více řádky nese jen první; export ho nenese |
| `rows[].item.ean` | vždy (schváleno 2026-10-20, nález D) | applier EAN neukládá (`economy_items` sloupec má, učení per položka chybí); export ho nenese |
| `dates.taxPointDate` | doklad bez DPH (`vat.mode` none) | `DocDocument::applyDateDefaults` doplní datum vystavení |
| `dates.dueDate` | návrh bez splatnosti (účtenka) | tatáž metoda doplní vystavení + lhůtu |
| `payment.paymentReference` | návrh bez VS (účtenka) | `applyPaymentReferenceDefault` doplní pořadové číslo řady |
| `exchangeRate` | doklad v cizí měně (schváleno 2026-10-20, D79) | papír kurz nenese, applier ho doplní z lístku k účetnímu datu (#121 D6); hodnotu i datum hlídá kontrola 5 |
| `vat.mode` | doklad bez DPH ze třetí země (`vat.mode` none + `vat.place` thirdCountry; schváleno 2026-10-20, nález F) | applier službu ze třetí země samovyměří (F3 nález B) a „Bez DPH“ se samovyměřením přepne na fromBase; řádky a rekapitulaci srovná adaptér |
| `rows[].unitPrice`, `rows[].totalPrice`, `rows[].priceCalcMode`, `rows[].discountPct`, `rows[].vat`, `vat.mode`, `vatRecap`, `totals.totalBase`, `totals.totalVat` | zdroj dat bez agendy DPH | neplátce ukládá ceny s DPH, bez kódů a rekapitulace (#97); celková částka, data, strany a texty se porovnávají dál |
| tytéž uzly (`EXCEPTIONS_OUT_OF_SCOPE`) | plátce, návrh mimo české DPH: `vat.place` mimo tuzemsko, `vat.reverseCharge` není `true`, doklad nese daň dodavatele (schváleno 2026-11-11, #89 D2) | doklad vznikne Bez DPH s daní dodavatele v cenách řádků; podmínka se čte z **návrhu**, ne z dokladu — doklad, který Bez DPH vzniknout neměl, výjimku nedostane |

Podstrom `_resolve` export nenese — štítky řádků hlídá kontrola 2.
**Pravidla adaptéru** (rovnocenné tvary doplněné ze zdroje dat, ne
výjimky; `SavedDocumentProjection`): vlastní strana (`customer`) z vlastní
firmy, text řádku místo názvu účetní položky — a když je text složený
z názvu a popisu návrhu (`CanonicalRowText::compose`, pomlčka), obojí
z návrhu (nález C), jednotka přes `UnitResolver` (a jednotka mimo
číselník, kterou řádek nenese — `bal`, `krt`, `role`), papírová podoba
samovyměření (0 %, bez oddaňovacího páru; položky se stejnou sazbou
sloučené do jedné — Shipard vede zboží a službu z EU per kód, nález G)
a dokladu bez DPH (bez nulové rekapitulace, jen při nulové dani),
kurz 1 u dokladu v domácí měně ≡ papír bez kurzu (#121 U4, nález A),
`rows[].vat.supplyKind` z definice kódu DPH (nález B), `vat.reverseCharge`
z kódů — true jen u tuzemského přenesení a u dokladu jen se službami z EU
(čl. 196); pořízení zboží z EU (čl. 138, i s dopravným) ani plnění ze
třetí země papírové přenesení nemají (nález E). Nálezy A–H z ověření
2026-10-20: `tasks/testing-rates-isdoc.md`.

### Schvalování snímku deníku

Účty určuje nastavení Shipardu, ne zákon — proto snímek místo výpočtu.
Postup: `dataset-verify … --no-apply --write-ledger-snapshot=<soubor>`
vypíše obraty po účtech a skončí přeskočením; člověk je odsouhlasí,
soubor commitne do `tests/corpus/cz/profiles/<profil>/approved/general-ledger.json`,
přestaví sady (`build.py --refresh-approved` — bez přepínače build
rozdíl kopie v sadě proti `approved/` odmítne, D116) a další běh dá
kontrolu 6 `ok`. Změna účtování = nový snímek se schválením, nikdy
úprava snímku podle Shipardu.


**Stav schválení (2026-10-20):** snímky všech tří profilů (`vat-payer`,
`non-payer`, `association`) jsou schválené **s výhradou účetní revize**
(#123) — do ní hlídají regrese, ne věcnou správnost. Snímek spolku vznikl
po opravě předpisů pro osnovu NNO (#122): zaokrouhlení jde na 549100 /
649100, deník bez 548 / 648. Od 2026-10-20 nesou i doklady v cizí měně
(#103 D74): plátce pololetí 7–12 (0502 a 0802 vystavené 1. 10.), účty
343205 / 343207 / 343215 / 343217 (EU zboží a služby), 343407 / 343417
(třetí země), 501201, 518206, haléřový zbytek přepočtu po řádcích na
648100 (plátce) a 548100 / 549100 (neplátce / spolek); první schválení
2026-10-15 bez cizí měny. Od 2026-11-11 nesou i dva doklady varianty 11
(#89): u všech tří profilů 17 387,32 Kč na 512100 proti 321100 —
8 389,98 + 8 997,34, celá částka včetně daně dodavatele, žádný účet 343.
Od 2026-11-12 nesou i dva doklady varianty 12 (#89 D16, mobilní telefony
s přenesením daňové povinnosti): plátce 229 180,00 Kč na 501201 proti
321100 a samovyměření 48 127,80 Kč na 343115 (odpočet) a 343203
(oddanění); neplátce a spolek 277 307,80 Kč na 501201 proti 321100
(běžná faktura 21 %, daň v ceně), jejich snímek je tím nově za měsíce
7–12 (druhý doklad je z října).

### Pasti

- **Očekávání se neupravuje podle Shipardu.** Rozdíl je nález — chyba
  Shipardu (issue), nebo chyba očekávání (oprava generátoru se schválením).
  První běh F3 našel čtyři chyby applieru (účtenka bez bankovního spojení,
  faktura od neplátce u plátce, dodavatel bez adresy, pravidlo přebíjející
  výjimky řádků) — všechny opravené, žádná neskončila ve výjimce.
- **Výstup nikdy přes `| head`** — SIGPIPE utne report, kontroly 2–5 chybí;
  použij `--json > soubor`.
- **Reseed** po změně korpusu nebo applieru: `dataset-seed … -y` na
  ověřovací zdroj dat (reset), jinak kontroly běží nad starými doklady.

## 18. Evaluace AI analýzy (F4)

Zadání a rozhodnutí D34–D41: `tasks/testing-phase4.md`, issue #103. AI
polovina testování (D3): zprávy sady (§ 16) projdou skutečnou AI analýzou
**nanečisto** a výstup se porovná po polích s `canonicalJson` ideální
analýzy ze souborů sady (ne ze zdroje dat). Výsledky běhů se ukládají do
repa (`tests/eval/<název sady>/`), aby šly dlouhodobě porovnávat napříč
modely, laděním a verzemi promptu (D8) — podklad pro přechod výchozího
modelu na řadu 5 (`docs/roadmap.md` M4).

### Předpoklady

- **Vývojový server se serverovým AI klíčem** (D40, `docs/ai.md` § 5.1):
  `sudo shpd-server dev-ai-key --set-key`; `dataset-seed` po resetu nastaví
  zdroji dat třídu `free` (#126 D9), takže zdroj bez vlastního připojení
  jde přes serverový klíč (`ai-test --function mail.extraction` ukáže
  připojení `server`; `shpd-server ds-list` sloupec *Server AI* `on`).
- **Čerstvě naseedovaný zdroj dat** (D39): `ai-eval` odmítne zdroj dat
  s cizí zprávou, s jakýmkoli dokladem (i v Koši) nebo s pravidlem
  IČO → štítek — historie řádků a pravidla by pokryly štítky dřív než AI
  a běh by měřil něco jiného. Po `dataset-verify` se proto sada přeseeduje
  (`dataset-seed … -y`).

### Varianty (`tests/eval/variants/<název>.jsonc`, D35)

Formát `shpd.eval.variant.v1` (`EvalVariant`): `name`, `description`,
`profile` (kód profilu pošty, `czech_general`), `promptTemplateFile`
(šablona promptu ze souboru, relativně k variantě — nahrazuje
`prompt_template` profilu jen v paměti běhu; do výsledku jde její hash),
`call` (`connection` = kód připojení zdroje dat nebo `server`, `model`,
`thinking`, `effort`, `maxTokens`) a `contentTags` (`model`, `thinking`,
`effort` funkce `exchange.contentTags`). `null` = jak je nastaveno ve
zdroji dat; přepsání varianty se skládá nad přepsání z profilu
(`AiCallOverride::merge()`), id připojení z profilu nahrazuje kód
varianty jako celek. Výchozí varianta `baseline` je v repu.

### Běh (`shpd-ds ai-eval`, D34)

`docs/cli.md` § `ai-eval`. Preflight → odhad ceny (z posledního běhu téže
varianty nad touž sadou — od D76 z jeho kyblíku `byPath.ai`, má-li ho;
jinak z tokenů na doklad posledního běhu nad sadou
s modelem **téže řady** — první číslo v ID katalogu, tokenizace je per
generace — × ceník plánovaného modelu; jinak z ceníku a typické velikosti
dokladu, D44; zprávy podoby PDF + ISDOC — `form` `pdfIsdoc`
v `expected/messages.json` — se počítají jen za štítky, `isdocCalls` ×
`isdocPerCall`) a potvrzení (bez `--yes` jen na terminálu, neinteraktivně
exit 2) → zprávy postupně, každá
`--repeat`krát: `EvalRunner` nad `EvalComputationRouter` (D76, D82 —
tasks/testing-rates-isdoc.md § 5): zpráva, kterou by produkční
předzpracování rozpoznalo jako ISDOC (`IsdocDocumentCollector::collect()`,
totéž co `IsdocImportService::detect()`), jde cestou **`isdoc`** —
deterministický import ISDOC → canonical a obohacení touž
`RowEnrichmentPipeline` jako u AI (Vrstva 0, pravidlo IČO → štítek, jinak
LLM klasifikace štítků), **bez AI extrakce** (0 tokenů, 0 USD, model
`isdoc`, cena jen štítky); ostatní zprávy jdou cestou **`ai`** přes
`AnalysisComputation` (`modules/core/mail/docs/ai-analysis.md` → Analýza
nanečisto; přílohy, prompt, model, parser, validace canonicalu včetně LLM
klasifikace štítků — bez claimu, zápisu a změny stavu zprávy; ISDOC se
modelu jako text nikdy neposílá — `AttachmentPreparer` ho přeskočí).
Výjimka sběru ISDOC (I/O, nástroj) = jako v produkci cesta `ai`.
Porovnání `CanonicalComparator::evaluate()` nad projekcí sady, k tomu
virtuální list `message_classification.primary_type` proti `primaryType`
zprávy. Selhání volání (síť, parser, nevalidní canonical) je výsledek
zprávy. `--only`
(čísla buněk, stemy, varianty korpusu, messageId) a `--limit` na ladění;
celá sada s `--repeat` jen vědomě. Syrové výstupy modelu jen lokálně
(`--save-raw`), do repa nejdou.

### Porovnávač v režimu evaluace (D37)

`CanonicalComparator::evaluate()` (`modules/core/exchange/src/Compare/`)
dává stav **každého listu** projekce (`FieldOutcome`, `FieldState`):

| Stav | Význam |
|------|--------|
| `match` | shoda syrových hodnot po projekci |
| `matchNormalized` | shoda až po tvarech hodnot (§ 11, D15 — od #118 tatáž knihovna `world.validations` jako produkce, u sdílených tvarů tedy hlídač regrese: produkce tvar sjednotí dřív, než se porovnává), rovnocenných tvarech (§ 10), toleranci čísel 0,005, sjednocení mezer, nebo podobnosti volného textu ≥ 0,9 |
| `missing` | očekávaná hodnota, výstup `null` / chybí („model nenašel“) |
| `extra` | očekáván `null` („na dokladu není“), výstup má hodnotu |
| `wrong` | obě strany mají hodnotu, liší se |
| `notCarried` | jen cesta `isdoc` (D76): pole, které ISDOC z principu nenese (`IsdocFieldCoverage::NOT_CARRIED` — jediný zdroj sdílený s round-trip testem čtečky, `docs/einvoice.md` § 8), s důvodem; `EvalRunner` ho přemapuje po porovnání podle uzlu (`CanonicalComparator::isIgnored()` — i potomci uzlu). Ani shoda, ani odchylka: mimo `n`, stabilitu i `deviationsByField` |

Podobnost (Levenshtein nad znaky, `TextSimilarity`) se měří jen u uzlů
volného textu (`CanonicalComparator::FREE_TEXT_NODES`: názvy stran
a položek, popisy řádků, poznámka na dokladu, jména kontaktů, spisová
značka) — číslo dokladu, adresa nebo jednotka s překlepem jsou chyba.
Pole po pozicích; rozdíl délky je jeden výsledek na cestě pole s počty
prvků (známé omezení: vynechaný řádek posune zbytek — metrika „počet
řádků sedí“ to odliší). Výjimka: `_resolve.contentTag.rowExceptions` se
páruje podle `rowIndex` (`CanonicalComparator::KEYED_LISTS`) — výjimka
identifikuje řádek, ne pozici v poli; výjimka jen na jedné straně je
jeden `missing` / `extra` na cestě `rowExceptions[<rowIndex>]`, ostatní
se neposouvají a pořadí nehraje roli (baseline 2026-10-15: tři výjimky
navíc po pozicích vypadaly jako 16× špatný `rowIndex`,
`tasks/testing-phase4.md` § 8). V cestě výsledku je u tohoto pole
v hranaté závorce `rowIndex`. Nullable uzel `customer` prázdný na obou
stranách je jeden `match`.

### Metriky (`EvalMetrics`, D37, D41)

Skupiny polí (`EvalFieldGroups`): hlavička, dodavatel, odběratel, DPH
(`vat.*`, `rows[].vat.*`), řádky, rekapitulace, součty, štítek dokladu,
výjimky štítků řádků, klasifikace zprávy. Per skupina podíl
`match + matchNormalized` (`fields.<skupina>.hit`), zvlášť podíl shody až
po normalizaci (`.normalized`), počty `missing` / `extra` / `wrong`; per
doklad podíl bez jediné odchylky (`documents.clean`), správné částky
(`rows[].totalPrice`, rekapitulace, součty), počet řádků sedí,
klasifikace, štítek; selhání po typech; cena, tokeny, čas (součet
a průměr na doklad); totéž po variantách a podobách korpusu
(`expected/messages.json`) a **po cestách výpočtu** (`byPath`: `ai` /
`isdoc`, D76 — buňka `isdoc` má `cost.usd` 0 a nese jen `tags.usd`;
kyblíky nesou i `tags.usd`); listy `notCarried` jen jako počet
`fields.<skupina>.notCarried` / `fields.all.notCarried` (součet přes
opakování jako `missing` / `extra` / `wrong`, v porovnání běhů bez směru
lepší / horší); cena a tokeny jsou **jen extrakce** —
LLM klasifikace štítků má vlastní `tags.calls` / `tags.usd` /
`tags.tokens.input` / `tags.tokens.output` (#103 F6b D56) a celek dává
`cost.totalUsd` / `cost.totalPerDocument` = extrakce + štítky (starší
běhy tyhle klíče nemají, porovnání je ukáže jako `—`). Opakování: podíly jako průměr přes opakování
s rozpětím min–max (`range`), stabilita per pole = podíl zpráv se stejnou
**třídou** stavu ve všech opakováních (`fieldStability`; shoda = `match`
i `matchNormalized` — mezery v IBAN nebo telefonu nejsou věcná
nestabilita, D44), zvlášť formátová stabilita (`formatStability` = podíl
zpráv se shodou ve všech opakováních, která je i stejného tvaru; jen uzly
s takovou zprávou). `deviationsByField` = počet úspěšných volání
s odchylkou per uzel (nejčastější odchylky).

**Selhané volání** (`schema_error`, síť, nevalidní canonical) se do
`fields.*` počítá jako `missing` všech neprázdných polí očekávání
(`CanonicalComparator::evaluateAgainstNothing()`: listy očekávání proti
prázdnému výstupu, `0` ≡ null se nepočítá) plus klasifikace zprávy —
běh se selháním u nejhoršího dokladu tak nevychází lichotivěji (D44).
`documents.*` a `calls.*` beze změny; stabilita a `deviationsByField`
jen z úspěšných volání (selhání by zhoršilo každý uzel o 1 / opakování
a je vidět v `calls.failed`).

**Informativní listy** (#103 D114, `informativeNodes` projekce — § 8,
dnes `notes.onDocument`): `EvalRunner` je po porovnání označí
(`FieldOutcome::$informative`, `notCarried` se neznačí) a `EvalMetrics`
je vede mimo skupiny, `fields.all.*` i `documents.clean` ve vlastním
kyblíku `fields.informative.{n,hit,normalized,missing,extra,wrong}`
(bez `notCarried`) a v `informativeByField` (obdoba `deviationsByField`);
`EvalCallResult::isClean()` je nevidí, stabilita se měří dál. Verze
metrik `EvalMetrics::VERSION` jde do souboru jako `metricsVersion: 2`;
běhy bez klíče (před 2026-10-26) jsou verze 1 — poznámku započítávaly
a nepřepočítávají se.


### Soubor výsledků (`tests/eval/<název sady>/<YYYY-MM-DD>-<varianta>[-<n>].json`, D36)

`shpd.eval.run.v1` (`EvalRun`, `EvalRunStore`): `set` (název, země,
profil, cesta, **hash obsahu** `mail/` včetně příloh, `expected/`
a `exchangeRates/` (#103 D81), počet
zpráv a výběr), `git` (commit, neuložené změny), `variant` (deklarace
a `effective`: profil, verze a hash promptu, **otisk výstupního schématu
profilu** `schemaHash` (#166 D66 — proti kterému schématu se výstup modelu
validoval; `SchemaFingerprint`, tentýž otisk má u verze promptu zapsaný
`ProfileSchemaDriftTest`; starší běhy klíč nemají), platforma,
připojení s původem,
model, thinking, effort, strop, ladění štítků), `startedAt` / `finishedAt`,
`repeat`, `plannedCalls` a `stoppedBy` (`maxCost` / `cancelled` / null,
F6b D61), `metrics`, `range`, `fieldStability`, `formatStability`,
`byVariant`, `byForm`, `byPath` (od 20. 10. 2026, D76; starší běhy ho
nemají) a `calls` — per zpráva a opakování stav, **cesta výpočtu**
`path` (`ai` / `isdoc`; běhy před D76 klíč nemají a čtou se jako `ai`,
`EvalCallResult::pathOf()`), cena, tokeny, čas, klasifikace, štítek, `tags`
(spotřeba LLM klasifikace štítků `{tokensIn, tokensOut, costUsd, model}`,
`null` = LLM se nevolalo: pravidlo IČO, persistnutý štítek, bez nepokrytých
řádků; F6b D56), počty stavů polí `counts` (`match`, `matchNormalized`,
`missing`, `extra`, `wrong`, od D76 i `notCarried` — chybí = 0;
u selhaného volání jen počet chybějících), shody po normalizaci
`normalized` jako `{path, actual, similarity?}` — od 16. 10. 2026 (D53)
i s tvarem výstupu, aby prohlížeč výsledků ukázal IBAN s mezerami nebo
PSČ s mezerou; běhy před tím mají jen cestu a čtení
(`EvalCallResult::normalizedEntries()`) přijímá oba tvary — a **jen
odchylky** `{path, state, expected, actual, similarity}`. Informativní
listy (D114, od `metricsVersion` 2 hned za `format`): per volání
`informativeCounts` `{match, matchNormalized, missing, extra, wrong}`
a `informativeDeviations` ve stejném tvaru jako `deviations`, položky
`normalized` informativních listů nesou `informative: true`; `counts`
a `deviations` je neobsahují, `deviationCount()` ze souboru proto čte
v1 i v2 správně; top-level `informativeByField`. **Nálezy hodnot**
(#118 D17, od 26. 10. 2026): úspěšné volání nese `valueFindings`
`[{path, code}]` z `CanonicalValueValidator` nad validovaným canonicalem
včetně oprav IBAN ↔ číslo účtu (`bank_account_repaired`) — poslední
klíč záznamu; starší běhy ho nemají (`EvalCallResult::valueFindingsOf()`
→ prázdné), metriky je neznají, report je vypíše v průběhu u dokladu
i v souhrnu. `format` zůstává `shpd.eval.run.v1`. Data korpusu jsou fiktivní, výsledky nad

veřejnými sadami patří do veřejného repa; nad reálnými doklady jen do
soukromého (D8).

### Porovnání běhů (`shpd-ds ai-eval-compare`, D38)

`EvalRunComparison`: dva soubory výsledků nad touž sadou (hash obsahu;
jiná sada = odmítnuto) — metriky vedle sebe s rozdílem B − A a směrem
(u ceny, času a selhání je lepší nižší hodnota), rozdíl menší nebo rovný
největšímu rozpětí opakování některého z běhů jako **v rámci šumu** (D41;
bez opakování se šum neurčí a každý rozdíl se bere doslova), pole
zlepšená / zhoršená podle počtu volání s odchylkou per uzel, upozornění
na jiný výběr zpráv a na různou verzi metrik (`metricsVersions`,
`sameMetricsVersion`, D114 — od v2 jsou informativní listy mimo shodu
polí a čisté doklady; `fields.informative.hit` je v přehledu). **Vše na
jedno opakování:** součty přes volání

(volání, tokeny, cena, čas, počty polí) i počty odchylek per uzel se dělí
`repeat`, takže běh × 1 a běh × 3 jsou souměřitelné a součty sedí
k rozpětí; podíly a hodnoty na doklad jsou průměrem už v souboru. Změna
pole platí od **0,5 volání na opakování** (při × 1 každý rozdíl, při × 3
aspoň dvě volání ze tří) — uzel s 16 odchylkami při × 1 a 48 při × 3 je
beze změny, jediné odlišné volání z opakovaného běhu také.

### Prohlížeč výsledků (vývojářský dashboard, F6a — D53)

Sekce **Testování** vývojářského dashboardu (`/_dev/testing/`,
`docs/dev/dev-daily.md` § 1) čte tytéž soubory: běhy sady se souhrnem
(model extrakce a štítků, rozpětí opakování), detail běhu (metriky po
skupinách, karta **Informativní pole** z `fields.informative.*`
a `informativeByField` — u běhu v1 jen poznámka, že poznámku počítal do
shody; varianty a podoby, nejčastější odchylky, stabilita, doklady),

detail dokladu s PDF vedle očekávání a výstupu modelu, porovnání dvou
běhů toutéž logikou jako `ai-eval-compare` (navíc doklady vedle sebe)
a doklad napříč běhy. **Výstup modelu se skládá** z očekávání sady
a odchylek volání (`EvalOutputReconstruction`): list bez záznamu je shoda
s hodnotou očekávání, `normalized` dává shodu po normalizaci (u starších
běhů bez výstupní hodnoty), odchylky stav a obě strany; pole po pozicích
(jiný počet prvků = jedna odchylka na uzlu, prvky výstupu navíc v souboru
nejsou), výjimky štítků podle `rowIndex`, odchylka na uzlu objektu
nahrazuje listy pod ním, selhané volání podle D44; u volání cesty
`isdoc` jsou listy, které ISDOC nenese, `notCarried` s důvodem a bez
výstupu — soubor je nenese, odvodí se z téhož `IsdocFieldCoverage` jako
v běhu (D76); u běhu s `metricsVersion` ≥ 2 jsou listy informativních
uzlů (D114) z `informativeDeviations`, značených `normalized` a projekce
ve vlastní 11. skupině `informative` se štítkem a vlastními
`informativeCounts` (běh v1 je má jako obyčejné listy hlavičky). Počty
stavů z rekonstrukce sedí s `counts` i `informativeCounts` volání (test
přes celý běh). Starší běhy nesou v seznamu i souhrnu štítek
„metriky v1“.
 Detail běhu má vedle variant a podob kartu **Cesty
výpočtu** (`byPath`; starší běh bez něj = poznámka, všechna volání AI)
a u dokladu štítek cesty; detail dokladu ukazuje cestu, počet polí
„nenese“ a filtr *jen odchylky* je skrývá. Běh nad jinou
verzí sady (jiný hash) je označený — očekávání v detailu jsou z aktuální
sady. API `/_dev/api/testing/…` (`DevTestingController`) vybírá sadu, běh
i zprávu jen z výpisu souborů, nikdy neskládá cestu z URL. Testy katalogu
a tohoto API (`EvalCatalogTest`, `DevTestingControllerTest`) tvrdí počty
a pořadí běhů nad vlastním dočasným kořenem (`EvalFixtureRoot`, D106);
ze skutečného `tests/eval/` čtou testy jen pojmenované běhy, takže commit
nového běhu žádný test nerozbije. Rekonstrukce výstupu
(`EvalOutputReconstructionTest`) čte pojmenovaný běh 2026-10-16 proti
očekávání **zmrazenému** ve fixtuře `tests/Fixtures/Eval/cz-vat-payer-2026-10-16/`
(štíhlé zprávy sady bez `analysisJson`, projekce, seznam zpráv) — živá sada
se s korpusem mění (D102–D105) a invariant D53 platí jen pro běh
a očekávání z téže doby. Spouštění evaluací z dashboardu je F6b
(D54–D56).

### Spouštění z dashboardu (F6b — D54–D56, D58–D63; F6c — D64–D67)

Sekce Testování od F6b evaluace i **spouští** (`docs/dev/dev-daily.md` § 1,
tasks/testing-phase6b.md); F6c (tasks/testing-phase6c.md) přidala sadu do
formuláře Nový zdroj dat a do seznamu zdrojů dat. Server (`DevEvalController`,
`/_dev/api/testing/eval/…`) drží pojistku D60: akce reseed / verify /
estimate / run projdou jen v režimu `development`, na zdroji dat s třídou
**`free`** a pro sadu ze seznamu (`DevActionGuard`; 403 `DS_NOT_FREE` /
`FORBIDDEN`, 400 `UNKNOWN_DATASET`); argv kroků se skládá z hodnot z výpisů
(sada z katalogu, varianta z `variants/`, zdroj dat podle ID), `--only` jen
tokeny `[A-Za-z0-9._-]`.

- **Zdroje dat sady** (`GET data-sources?dataset=`): zdroje dat s polem
  `dataset` v `main.json` téhož názvu, nebo s původem `dataset-seed <sada>`
  (seedované před F6b, bez pole — „přeseedovat“). U každého třída, serverové
  AI, `dataset.current` (hash = hash sady v pracovním stromu), `usage`
  z databáze (`EvalDataSourceStatus` — totéž, co hlídá preflight `ai-eval`:
  doklady, pravidla IČO → štítek, chybějící zprávy, cizí data), běžící
  úloha, `blockers[]` a `canEval` / `canReseed` / `canVerify`. K tomu
  `reseedCandidates`: volné zdroje dat bez pole `dataset` a bez původu
  z jiné sady (nabídka „Přeseedovat jiný volný zdroj dat“).
- **Odhad** (`POST estimate`): synchronně `ai-eval … --estimate --json`
  (`CapturedProcess`, limit 60 s) → objekt odhadu; preflight odmítnutí
  → 422 `EVAL_PREFLIGHT` s `problems`.
- **Evaluace** (`POST run`): `maxCostUsd` povinný; úloha `eval` = `ai-eval …
  --yes --json --max-cost <USD> --progress-file <úloha>/progress.jsonl`,
  stdout → `result.json` (odkaz na soubor běhu), grace zrušení 900 s.
- **Ověření** (`POST verify`): úloha `verify` = `dataset-verify <sada> --json
  [--no-apply]`, stdout → `result.json`, v detailu úlohy tabulka kontrol.
  Snímky hlavní knihy (`--write-ledger-snapshot`) zůstávají v CLI (D29).
- **Přeseedování** (`POST reseed`): `dataset-seed <sada> --yes`.
  **Založení** (`POST create`): `ds-create --name "Evaluace — <titulek>"
  --language cs --country <země sady> --module install.base --no-cron --ds-id
  <nové> --purpose "evaluace AI — <sada>"` a pak `dataset-seed`; bez
  uživatele (do aplikace `shpd-ds auth-emergency-login`).
- **Výměna sady** (F6c D66): `reseed` na zdroji dat, který drží jinou sadu
  (pole `dataset`, nebo původ `dataset-seed <sada>` před F6b —
  `DataSourceInfo::heldDataset()`), skončí 409 `DATASET_MISMATCH`
  s `details.current` / `requested`; projde jen s `replaceDataset: true`
  a úloha pak nese `params.previousDataset`. Pojistka třídy dat má přednost
  (403). V UI je to akce **Nahrát datovou sadu** v seznamu zdrojů dat
  (`DataSourcesPage` + `LoadDatasetDialog`, jen u `free` a jen s checkoutem
  sad; od #131 jde přes vlastní `POST /_dev/api/data-sources/{id}/reseed`
  v `DevDashboardController` nad `DatasetCatalog` — testovací i demo sady
  z `demo/datasets`, táž pojistka, táž výměna sady s 409 — a na sekci
  Testování nezávisí): sady ve skupinách Testovací / Demo se zemí zdroje
  dat, dnešní sada, varování o resetu,
  druhé potvrzení „Nahradit sadu X sadou Y“. `GET /_dev/api/data-sources`
  k tomu nese `country`, `dataset`, `legacyDataset` a `job` (běžící
  úloha). Panel sady se nemění.
- **Sada při zakládání** (F6c D64, D65): formulář Nový zdroj dat posílá
  `POST /_dev/api/ds-create` s `dataset` (název z katalogu `DatasetCatalog`
  — testovací i demo sada, #131; země formuláře
  musí sedět se zemí sady, jinak 400) a průběh je `ds-create` →
  `ds-upgrade` → `user-create --password-stdin` (heslo admina jde na stdin
  podprocesu, ne do argv) → `dataset-seed <sada> --yes`. Selhání seedu je
  chyba kroku; zdroj dat i admin zůstávají použitelné (`ds-reset` uvnitř
  seedu uživatele zachová). Staré náhodné seedy `seed-persons` /
  `seed-mail` zanikly (D67) — testovací data pro vývoj jsou datové sady.
- **Editor variant** (`GET/PUT variants/{název}`, `GET variants/options?dataSource=`):
  `EvalVariantStore` nad `tests/eval/variants/` — identita varianty je název
  souboru bez `.jsonc`, nová varianta `[a-z0-9][a-z0-9-]{0,63}`, validace
  `EvalVariant::fromArray()`, přepsání jen s `overwrite` (jinak 409
  `VARIANT_EXISTS`); nabídky (připojení, modely katalogu dostupné na
  platformě serverového připojení, profily pošty) z konfigurace a databáze
  zvoleného volného zdroje dat.

### Úlohy na pozadí (F6b — D58)

`src/Core/DevJobs/`: `JobLauncher` zapíše `job.json` (`JobRecord`: typ,
zdroj dat, sada, varianta, parametry, kroky argv, čas, IP klienta, grace
zrušení) do `/opt/shipard/run/dev-jobs/<id>/` a přes `setsid -f` spustí
skrytý obal `shpd-server dev-job-run <adresář>`. Obal drží `flock` na
`wrapper.lock` (živost — PID se nehádá), píše `state.json` (`JobState`:
PID, stav, výsledky kroků), kroky pouští `proc_open` s argv
(`JobStepRunner`; stdout kroku s `captureStdout` do `result.json`, jinak
s stderr do `output.log`), první selhání zastaví zbytek (`skipped`).
`JobStore::status()` stav odvozuje při čtení: bez `state.json` do 60 s
`starting`, pak `failed` (`wrapper_not_started`); `running` s volným
zámkem `failed` (`wrapper_died`); `running` se značkou `cancel.json`
`cancelling`. Jedna aktivní úloha na zdroj dat (kritická sekce pod
`dev-jobs/.lock`, jinak 409 `JOB_RUNNING` s `jobId`). Zrušení =
`posix_kill(-pid, 15)` celé skupině (obal je session leader): `ai-eval`
nezačne další volání ani opakování po přechodné chybě (`beforeAttempt`
→ `EvalCancelledException`), uloží běh se `stoppedBy: cancelled`, exit
130; obal po `cancelGraceSeconds` (evaluace 900 s — dobíhající volání
modelu má limit 840 s) pošle SIGKILL; `force=1` z API = SIGKILL hned
a `state.json` dopíše API (jediný případ vedle selhaného spawnu).
API `DevJobsController` (`/_dev/api/testing/jobs`, `jobs/{id}?offset=`
s událostmi průběhu od bajtového offsetu — jen celé řádky — a koncem
`output.log`, `jobs/{id}/cancel[?force=1]`); úlohy starší 14 dní se při
výpisu mažou. Pod php-fpm není `pcntl`, proto čísla signálů místo
konstant `SIGTERM`.

Od F8a (§ 21) je typ `round` druhá úloha celého serveru: **nevylučuje**
ostatní úlohy (jen druhé kolo; `update` dál vylučuje vše —
`JobRecord::EXCLUSIVE_TYPES`), dílčí úlohy kola nesou `parent` (id kola;
`JobStore::activeChildren`, filtr `jobs?parent=`) a `JobLauncher::cancel`
**kaskáduje** na aktivní děti — mají vlastní session, signál skupině obalu
je nezasáhne. Oba zámky (`wrapper.lock`, `dev-jobs/.lock`) se otevírají
close-on-exec (`fopen` mód `ce`): jinak by je zdědil každý krok a obal
dílčí úlohy a držel i po smrti držitele. `result.json` si krok může psát
sám (`JobStore::writeResult`, atomicky) — kolo tak dává živý souhrn, který
přežije i SIGKILL obalu.

### Pasti

- **Útrata.** Každé volání stojí peníze; odhad a `--yes` nejsou formalita.
- **Reálná data.** Serverové připojení dostane jen zdroj s třídou dat
  `free` právě proto, aby obnovená reálná kopie nezačala analyzovat poštu;
  kopie reálných dat (`realCopy`, i zdroj bez třídy) se na `free` nepřepíná
  (`shpd-ds ds-class set free` je jen pro vlastníka v terminálu).
- **Očekávání se neupravuje podle modelu.** Rozdíl je výsledek měření;
  chyba očekávání se opravuje v generátoru se schválením.
- **Nedeterminismus.** Jeden běh nestačí na závěr „lepší / horší“ u malých
  rozdílů — proto `--repeat` a rozpětí.

## 19. Proklikání datových sad (F7a)

F3 (§ 17) používá návrhy sady přímo přes `MessageProposalApplier`
s `autoCreateMode` liberal. Cestu účetní — karta na dashboardu →
Zkontrolovat → rozhodnutí referencí → Vystavit a uzavřít — tak nepokrývá:
frontend, `POST /_mail/messages/{ndx}/apply` ani strict mód s `_resolve`
od klienta. Proklikání (tasks/testing-phase7a.md, #103 D86–D96) ji projde
v prohlížeči nad čerstvě naseedovaným zdrojem dat sady a výsledek ověří
týmiž kontrolami jako F3 (`dataset-verify --no-apply`). **Rozdíl proti F3
je nález** v Shipardu nebo v sadě (D85) — zapisuje se do oddílu Nálezy
tasku a opravuje jen se schválením (D-číslo v #103), ne v rámci
proklikání.

### Jeden příkaz, úloha dashboardu je jeho obal (D91)

```bash
cd /opt/shipard/data-sources/<ds-id>
shpd-ds dataset-e2e /cesta/k/repu/tests/datasets/cz/non-payer --json
```

Kroky: **preflight** (exit 2) → **přeseedování** (`dataset-seed --yes`
ve stejném procesu; `--no-reseed` jen pro ladění a jen když zdroj dat
tutéž sadu už drží) → **uživatel a session** (D92) → **Playwright Test**
(`tests/e2e/`, podproces) → úklid session → **`dataset-verify --no-apply`**
(ve stejném procesu) → **report**. Z vývojářského dashboardu je to akce
**Proklikat** v panelu sady (Testování → sada → Zdroje dat se sadou),
úloha typu `e2e` se stejným příkazem (`--json --progress-file
<úloha>/progress.jsonl --output-dir <úloha>/e2e --base-url <origin
požadavku>`), `docs/dev/dev-daily.md` § 1. Origin musí být tento server
(D97, lokální adresa níže) — s cizím hostem akce vrátí 400 `VALIDATION`
a úlohu nezaloží.

- **Preflight** (`E2ePreflight`): režim serveru přesně `development`
  (fail-closed — chybějící `server.json` = odmítnutí), třída zdroje dat
  `free`, sada ze seznamu sad v checkoutu (`DevActionGuard` jako u úloh
  dashboardu), `node` v pevném `PATH` (`UpdateEnvironment::DEFAULT_PATH`
  — Node z nvm neinteraktivní shell ani php-fpm nevidí),
  `tests/e2e/node_modules/@playwright/test/cli.js`, Chromium Playwrightu
  (revize z `playwright-core/browsers.json` →
  `<home>/.cache/ms-playwright/chromium-<rev>/INSTALLATION_COMPLETE`,
  domovský adresář **uživatele, pod kterým příkaz běží** — z dashboardu
  je to uživatel php-fpm) a dosažitelnost **API** zdroje dat
  `<base-url>/<ds-id>/api/v1/_app/info` (bez přihlášení; statickou stránku
  `/app/` dá nginx i pro host, který aplikace nezná). Chybějící Node,
  závislosti nebo prohlížeč odmítne s přesnou větou, co doinstalovat;
  postup je v `docs/dev/dev-daily.md` § 5 (*Nástroje pro proklikání, videa
  a testovací kolo*), jedním příkazem `dev-bootstrap.sh --with-testing`.
- **Lokální adresa běhu (D97, `LocalBaseUrl`).** Host z `--base-url`
  (z CLI i z dashboardu) musí být IP literál, nebo jméno, jehož **všechny**
  adresy (A i AAAA, systémový resolver vč. `/etc/hosts` —
  `socket_addrinfo_lookup`) jsou loopback (`127.0.0.0/8`, `::1`) nebo
  adresa vlastního rozhraní (`net_get_interfaces()`, IPv6 bez `%scope`);
  jinak odmítnutí (exit 2) **před** založením session — token by jinak
  odešel na cizí host. Ověřená adresa se **připíchne**: kontrola
  dosažitelnosti jde přes curl `CURLOPT_RESOLVE` a Chromium dostane
  `--host-resolver-rules=MAP <host> <ip>` (`SHPD_E2E_HOST_RESOLVER_RULES`,
  jen u jména — literál není co mapovat), takže jméno mezi ověřením
  a během nejde přesměrovat. Jedno pravidlo pro příkaz i akci dashboardu
  (`DevEvalController::e2e` s cizím originem → 400). **Jméno serveru:**
  na vývojovém serveru bere `DataSourceResolver` cestu `/<ds-id>/` pro
  jakýkoli host (#183 D1), takže proklikání jde přes IP, `localhost`
  i jméno bez záznamu v `/etc/shipard/domains.json`; `404 UNKNOWN_HOST`
  od API znamená server mimo režim `development` a preflight to ohlásí
  větou „Aplikace host '…' nezná“. **https** (#183 U13, U17): vývojový
  https vstup na IP má self-signed certifikát, proto u `https` adresy
  dostane Playwright `ignoreHTTPSErrors` (`SHPD_E2E_IGNORE_HTTPS_ERRORS=1`)
  a kontrola dosažitelnosti přes curl certifikát neověřuje — jen proto, že
  cíl je ověřený a připíchnutý na tento server; bez ověřené adresy se
  certifikát ověřuje vždy.
- **Přihlášení bez hesla (D92).** Vyhrazený uživatel `e2e` (administrátor,
  `is_system = 1` — neukazuje se v „Vystavil“, nejde mu resetovat heslo,
  `password_hash` NULL; `keepOnReset` ho přes přeseedování zachová).
  Příkaz mu před během založí session s krátkou platností
  (`SessionService::createSession(…, ttlSeconds)`), token zapíše **jen**
  do souboru Playwright `storageState` (0600 v adresáři běhu —
  `origins[].localStorage` `shpd_token` + `shpd_user`, žádné cookies) a po
  běhu — i při výjimce a SIGTERM — zneplatní všechny sessions uživatele
  `e2e` (`invalidateAllForUser`: klient na 401 token rotuje) a soubor
  smaže. Token není na stdout, v argumentech, v logu ani v reportu.
  **Trace selhané karty ale hlavičky požadavků nese** (`Authorization:
  Bearer …`) — přijatelné jen proto, že session je v tu chvíli mrtvá.
- **Playwright jako podproces**: `node <repo>/tests/e2e/node_modules/@playwright/test/cli.js
  test --config <repo>/tests/e2e/playwright.config.mjs` s cwd
  `tests/e2e` (ne `npx` — chce zapisovatelný HOME, sahá na síť
  a nespolehlivě předává signály). Prostředí = `UpdateEnvironment::env()`
  + `HOME` (php-fpm ho nepředává) + `SHPD_E2E_*` + `CI=1`. Oba výstupy
  podprocesu jdou na stderr příkazu (rourami, ne zděděnými deskriptory —
  stdout příkazu s `--json` je **jeden** JSON dokument, který úloha
  dashboardu ukládá jako `result.json`).
- **Zrušení**: SIGTERM příkazu → Playwright dostane **SIGINT** (zavře
  prohlížeč, dopíše reportéry, exit 130), po grace SIGKILL; session se
  uklidí, exit 130. Z dashboardu jde SIGTERM celé skupině procesů — node
  padne hned, příkaz uvidí konec potomka a uklidí stejně.

### Co spec dělá (D87, D93–D95)

`tests/e2e/dataset-walkthrough.spec.mjs` (Playwright Test 1.62, stejná
verze jako `playwright` ve video-runneru; jeden projekt, Chromium kanál
`chromium`, locale `cs-CZ`, jeden worker, `retries: 0`) dostává vstupy
**jen z prostředí**: `SHPD_E2E_APP_URL` (`<base-url>/<ds-id>/app/`),
`SHPD_E2E_STORAGE_STATE`, `SHPD_E2E_OUTPUT_DIR`, `SHPD_E2E_EXPECTED_CARDS`
(počet zpráv sady s otevřeným návrhem — příkaz ho po přeseedování spočítá
týmž predikátem, kterým feed vybírá karty návrhů,
`MailSuggestionsSource::openProposalWhere()`) a volitelně
`SHPD_E2E_PROGRESS_FILE`, `SHPD_E2E_HOST_RESOLVER_RULES` (připíchnutá
adresa hostu `MAP <host> <ip>` → `launchOptions.args` Chromia, D97)
a `SHPD_E2E_IGNORE_HTTPS_ERRORS` (`1` u https adresy → `use.ignoreHTTPSErrors`,
#183 U13).
Chybějící povinná proměnná shodí už sběr testů s jejím jménem. Texty UI se nepoužívají, jen testidy (`docs/frontend.md` § 9).

Průchod: dashboard → dokud je ve feedu karta `mail_suggestion:*`
(v pořadí serveru, D94 — nejnovější první, F3 jde `received_at`
vzestupně): **Zkontrolovat** (`card-action-review`) → náhled načtený
(`review-state[data-loaded]`) → dokud je Vystavit a uzavřít neaktivní:
odznak čekající reference (`review-ref:{path}` se stavem `canCreate` /
`ambiguous` / `notFound`, jen cesty z `data-pending-paths`) → popover →
**Vytvořit** (`review-ref-create:{path}` → vnořený formulář → Uložit →
rozhodnutí `useExisting:<id>` → uložené `POST …/decisions`); když
Vytvořit není (kód DPH bez nabídky, cesta bez ovládání — pravidlo D98
ji má vyloučit), karta selže s cestou (D93) →
**Vystavit a uzavřít** (`review-apply-final`; Spisovna
`review-apply-registry`) → odpověď apply → znovu načtený feed → toast →
karta zmizela. Každá karta je `test.step` s id karty; selhání se sbírá
a test pokračuje další kartou, vyhodnocení je na konci (použité =
očekávané, žádná neprošlá karta, žádné selhání, chyby prohlížeče ani
5xx). Jiné hodnoty návrhu spec nemění.

- **Selhání (D95)**: selhaná karta (`open_review/…`, `preview/load_error
  | ai_failed`, `decide/no_create_offered | create_failed |
  decision_timeout`, `apply/disabled | rejected:<kód>`,
  `after_apply/modal_open | feed_reload_timeout | toast_timeout |
  card_not_removed`), `pageerror`, `console.error` (kromě ozvěn
  „Failed to load resource“ — tu odpověď už eviduje posluchač odpovědí),
  odpověď API 5xx, a jakákoli kontrola `dataset-verify`, která není `ok`
  (i `skipped` — věrnost apply a kurzy přeskakují jen bez použitého
  dokladu, tedy když selhaly karty; všechny tři sady doklad v cizí měně
  mají). 4xx se jen zapisují. Chyba apply z modalu je nativní `alert()` — spec ho
  zavře a text přidá k důvodu.
- **Trace jen selhaných karet**: config má `trace: 'off'`, spec volá
  `tracing.start()` jednou a `startChunk` / `stopChunk` per karta;
  `stopChunk({path})` jen při selhání (`<out>/traces/trace-<id karty>.zip`).
  `retain-on-failure` by dal jeden trace na celý test. Trace **není**
  příloha testu (`testInfo.attach`): Playwright by ho zkopíroval ještě do
  `test-results/…/attachments/` a HTML reportér do `playwright-report/data/`
  — třikrát ≈ 77 MB za každou selhanou kartu (#146 N10). Jediná kopie je
  ta, kterou nabízí detail úlohy ke stažení.
- **Výstupy v adresáři běhu**: `walkthrough.json` (po každé kartě —
  při pádu testu zůstane `complete: false` a `current` s rozpracovanou
  kartou), `report.json` (JSON reportér Playwrightu), `playwright-report/`
  (HTML, jen na serveru), `traces/`, `test-results/`. `card` události
  průběhu píše spec sám (`{event: card, cardId, status, step?, reason?,
  path?, done, total}`), `started` / `step` / `finished` / `error` příkaz
  (tvar jako `ai-eval`, § 18).

### Průchod sekce modulu (#224 U18–U24)

Sada bez zpráv pošty nemá karty ani `expected/` — průchod karet nad ní
nemá co dělat. Když ale nese soubory sekce modulu, jejíž třída vedle
`DatasetSection` implementuje i `E2e\DatasetWalkthrough`, projde ji
`dataset-e2e` **průchodem té sekce**. Který průchod sada dostane, říká
jen `E2e\WalkthroughSelector`: sada se zprávami v `mail/` jde vždy
průchodem karet; sada bez zpráv průchodem první sekce modulu, která
průchod má a v sadě má soubory; jinak příkaz sadu odmítne v preflightu.

Kontrakt sekce (`tasks/dataset-e2e-pos.md`, `docs/modules.md` kap. 5 →
Pole `datasetSections`):

- `specFile()` — soubor specu v `tests/e2e/` (jen jméno
  `*.spec.mjs` bez cesty; tvar a existenci hlídá `DatasetSectionRules`
  nad stromem). Příkaz ho předá v `SHPD_E2E_SPEC` a config Playwrightu
  podle něj vybere test (bez proměnné průchod karet). Spec dostává tytéž
  proměnné `SHPD_E2E_*` a `SHPD_E2E_DATASET_DIR` (adresář sady — čte si
  z ní, co má na obrazovce být); `SHPD_E2E_EXPECTED_CARDS` se u průchodu
  sekce neposílá.
- Kroky místo karet: spec píše do `walkthrough.json` kroky s id
  `<prefix>:<krok>` (stejný tvar jako karty — `applied` / `failed`
  s krokem, důvodem a trace), události průběhu `card` a volně tvarovaný
  objekt `performed` = co v prohlížeči skutečně udělal.
- `verify(WalkthroughVerifyContext, performed)` — ověření **na serveru**
  ve stejném procesu místo `dataset-verify`: vrací kontroly `CheckResult`
  (`ok` / `diff` / `skipped`), report je nese v `verify` jako `{section,
  checks, summary, exitCode}`. Kontrola jiná než `ok` je nález; výjimka
  z ověření = „ověření sekce … selhalo“ (také nález). Sekce porovnává
  databázi s tím, co spec **udělal**, ne s uloženým očekáváním.

**Průchod kasy** (sekce `posRegisters` doplňku `economy.pos`, sada
`demo/datasets/prodejna`, spec `tests/e2e/pos-walkthrough.spec.mjs`
+ čisté funkce `tests/e2e/lib/pos.mjs`): 15 kroků `pos:<krok>` nad
miniaplikací `/app/pos/` — výběr kasy, dlaždice a ceny proti sadě,
hledání, čtečka v režimu klávesnice, obnovení rozpracovaného prodeje po
načtení stránky, úhrada hotově s účtenkou (dialog tisku zachycený
přepsáním `window.print`), úhrada kartou, **ztracená odpověď úhrady**
(odpověď serveru se jednou zahodí — obrazovka musí poslat totéž volání
a vzniknout smí jedna prodejka), zrušení prodeje, dnešní prodeje, druhá
kasa (58 mm, tisk na vyžádání), tablet, telefon a návaznost čísel
prodejek. Částky, které má obrazovka ukázat, jsou ve specu **zapsané
ručně**, ne dopočtené kódem aplikace; názvy tlačítek a ceny čte ze sady.
Krok, který stojí na selhaném kroku, končí `skipped/after_failed:<id>`.
Ověření na serveru (`modules/economy/pos/src/Dataset/E2e/`,
`WalkthroughChecks`) má šest kontrol: prodejky scénáře (právě ty, které
spec zaplatil — chybějící i **prodejka navíc** je rozdíl), částka, úhrada
a řádky, stav a zaúčtování, deník, úhrada kartou s osobou terminálu
a prodeje kasy (dokončené s prodejkou, zrušený bez ní).

Průchod sekce **vždy přeseedovává**: `--no-reseed` po předchozím běhu
nechá v databázi jeho prodejky a kontrola Prodejky scénáře je ohlásí jako
prodejky navíc.

### Report (D96)

`--json` = jeden objekt na stdout (lidské řádky na stderr), bez něj
čitelný výpis. Obsah: `status` (`ok` / `failed` / `cancelled`), `exitCode`,
`problems[]` (věty nálezů, tytéž jako v lidském výpisu), sada
a zdroj dat, `appUrl`, `outputDir`, kroky s exit kódy a časy
(`steps.reseed` / `walkthrough` / `verify`), `cards` (`expected`,
`applied[]` s id dokladu, `failed[]` s krokem, důvodem, cestou, textem
a názvem trace), `browserErrors[]`, `apiResponses[]` (≥ 400), `verify`
(celý JSON `dataset-verify`, u průchodu sekce kontroly sekce, nebo důvod
odmítnutí), `walkthrough` (`cards`, nebo id sekce) a `artifacts`
(`traces[] {cardId, file}`, HTML report, `walkthrough.json`). Exit `0`
jen při `ok`, `1` nálezy, `2` preflight, `130` zrušeno. Výsledky zůstávají
v adresáři běhu (výchozí nový adresář v systémovém temp, úloha dashboardu
dává `<úloha>/e2e`) — do repozitáře se nic nezapisuje: proklikání je
deterministické, není co porovnávat v čase. Detail úlohy ukáže souhrn,
selhané karty s **trace ke stažení** (`GET /_dev/api/testing/jobs/{id}/files/{soubor}`
vydá jen soubory, které report jmenuje v `artifacts.traces`, jen
z `<úloha>/e2e/traces/`) a tabulku kontrol `dataset-verify`.

Jak číst trace: `npx playwright show-trace <soubor.zip>` (v `tests/e2e/`),
krok karty je pojmenovaný id karty, síť ukazuje `POST …/apply` s tělem
`_resolve` a odpovědí; `walkthrough.json` u selhané karty nese
`pendingPaths` (co ještě čekalo na rozhodnutí) a `alert`.

### Odchylky od zadání

- Akce karty je `review_message` / `card-action-review` („Zkontrolovat“);
  všechny karty sad jsou v pásmu *review* (řádky bez `item.ourCode`),
  pásmo *ready* má testidy jen pro úplnost.
- Stav kontroly: `disabled` tlačítek Použít je přesně `!canApply`; marker
  `review-state` nese navíc `data-pending-paths` (původně kvůli účtu
  strany bez odznaku, N1; od D98 má odznak každá blokující cesta —
  `reviewGate.js` `reviewReferences` × `hasControl`, `docs/frontend.md`
  § 9 — a marker je pojistka pravidla: cesta bez odznaku = selhání
  `apply/disabled` „cesta bez ovládání“).
- Playwright přes `node …/cli.js`, ne `npx`; `trace: 'off'` + chunky per
  karta; zrušení = SIGINT Playwrightu.
- „Vytvořit“ v kontrole založí záznam hned (formulář → `useExisting`),
  F3 liberal až při apply — proto se liší i to, co obě cesty založí.
- `skipped` kontrola = selhání (D95 doslova).

### Pasti

- **Proklikání zprávy spotřebuje** — bez přeseedování je druhý běh
  s 0 kartami nesoulad počtu (`--no-reseed` jen pro ladění).
- **Prohlížeč patří uživateli** (`~/.cache/ms-playwright`): instalovat pod
  tím, pod kým běží php-fpm, jinak z terminálu projde a z dashboardu ne —
  preflight to pozná a řekne (postup `docs/dev/dev-daily.md` § 5).
- **`http://127.0.0.1` musí mířit na Shipard** (výchozí `server_name`
  nginx); jinak `--base-url`. Úloha dashboardu bere origin požadavku.
  Obojí smí být jen IP nebo jméno **tohoto** serveru (všechny adresy
  loopback nebo vlastní rozhraní, D97) — cizí host odmítne preflight
  (exit 2) i akce dashboardu (400). Dashboard otevřený přes tunel nebo
  proxy na jiném stroji proklikání nespustí; otevři ho adresou serveru.
- **Předkontrola registru** (`GET /persons/registry?q=<IČO>`) běží při
  otevření kontroly automaticky a jde na skutečný registr
  (`data.shipard.org`) — proklikání tedy potřebuje síť k němu. Neznámé IČO
  je prázdný výsledek (D100; dřív 502, nález N3), nedostupný registr dá
  503 a karta selže na 5xx (D95).
- **strict × liberal** (D93): rozdíl v tom, co jde založit, je smysl
  proklikání, ne důvod přepnout UI na liberal.


## 20. Videa nad demo sadou (F7b)

Video-runner (`tools/video-runner/`, #48) natáčí video ze scénáře
v `demo/scenarios/`; do F7b běžel nad tím, co na instanci zrovna bylo,
„dnes“ bylo skutečné dnes a `check` zprávu spotřeboval. Od F7b
(`tasks/testing-phase7b.md`, #103 D119–D129) nese scénář pole `dataset`
a jeden příkaz sestaví demo sadu s **kotvou = dnešek**, naseeduje ji do
vyhrazeného volného zdroje dat, otevře session bez hesla a scénář ověří
nebo natočí. Videa se prohlížejí a stahují v oddílu **Videa**
vývojářského dashboardu; galerie přes nginx (`tasks/video-publish.md`)
zanikla (D122, D129).

### Jeden příkaz, úloha dashboardu je jeho obal (D125)

```bash
cd /opt/shipard/data-sources/<ds-id videí>
shpd-ds video-run s1-prijata-faktura                 # ověření (check)
shpd-ds video-run s1-prijata-faktura --verb build    # natočení a složení
```

Kroky: **preflight** (exit 2) → **sestavení sady s kotvou** (`build.py
--story <sada> --anchor <dnešek>`, mezipaměť D128) → **přeseedování**
(`dataset-seed --yes` ve stejném procesu) → **uživatel a session**
(D92, uživatel `video`) → **video-runner** (`check`, nebo `record` +
`compose` jako dva podprocesy — kroky průběhu natáčení a skládání) →
úklid session → `meta.json` / `check.json` → **report**. Z dashboardu
je to oddíl **Videa**, akce **Ověřit** / **Natočit**, úloha typu `video`
se stejným příkazem (`--json --progress-file <úloha>/progress.jsonl
--base-url <origin požadavku>`), `docs/dev/dev-daily.md` § 1.

- **Preflight** (`VideoPreflight`, dědí sondy z `E2ePreflight`): režim
  serveru `development` (fail-closed), zdroj dat třídy `free`, sada
  scénáře v katalogu (`DevActionGuard`) a druhu **demo** s příběhem
  v `demo/datasets/stories/<sada>/story.jsonc`, Gotenberg v `server.json`
  (`render.url`; bez něj by `build.py` tiše použil svou zapsanou adresu —
  a před stavbou sady i `GET /health`), `node`, `ffmpeg` a `python3`
  v pevném `PATH`, `tools/video-runner/node_modules/playwright` a
  Chromium Playwrightu **runneru** (`PlaywrightInstall` nad jeho
  `playwright-core/browsers.json` — `tests/e2e` má vlastní, dnes stejnou
  revizi), lokální host `--base-url` (D97, `LocalBaseUrl`, připíchnutí
  curl i Chromiu `VIDEO_HOST_RESOLVER_RULES`) a dosažitelnost API
  zdroje dat. Čerstvý zdroj dat z `ds-create` nemá tabulky a API vrací
  500 — nejdřív `ds-upgrade` (úloha dashboardu Založit zdroj dat ho
  dělá sama).
- **Sada s kotvou a mezipaměť (D120, D128, `DatasetBuildCache`).**
  Výstup `build.py --out` leží v `/opt/shipard/run/video-datasets/<sada>/<kotva>/`
  s cache PDF (`.build-state.json`) a značkou `build.json` `{dataset,
  anchor, sourceHash, builtAt, commit}` zapsanou až po úspěšném buildu;
  adresář bez značky se příště přestaví. `sourceHash` je sha256 nad
  příběhem (`stories/<sada>/**` bez `build-state.json`), `build.py`,
  šablonami a generátorem (`invoicegen/**/*.py` bez testů) — změna
  příběhu týž den sadu přestaví. Starší kotvy sady se po úspěchu mažou.
  Zámek `<sada>/.lock` (`flock`) drží běh přes build **i seed**, aby
  úklid jednoho běhu nesmazal sadu, kterou druhý seeduje. Kotva je
  **dnešek podle PHP** (server má UTC — tak počítá i splatnosti;
  mezi 22:00 a 24:00 UTC je datum v Praze o den dál, ale shodné
  s tím, co server počítá); `--anchor` jiný den jen pro ladění (kotva
  v jiném fiskálním roce: `FiscalYearsSeeder` roky založí, platby za
  minulý rok zůstanou nespárované — `demo/datasets/README.md`).
- **Pevný čas v prohlížeči (D120).** `VIDEO_FIXED_TIME` = kotva +
  `clockTime` scénáře (výchozí 09:30) v jeho časové zóně, ISO s posunem;
  runner volá `context.clock.setFixedTime` hned po vzniku kontextu
  (před ověřením session). Zmrazený je jen `Date` v prohlížeči — proto
  kotva = skutečný dnešek. Jazyk a zóna z `locale` / `timezone` scénáře
  (D121): `shpd_language = auto` ve `storageState`, aplikace si jazyk
  bere z `navigator.language`; nativní datumová a číselná pole formátuje
  Chromium podle locale **svého procesu** — runner mu dává `LANG` /
  `LC_ALL` z `locale` scénáře (`cs_CZ.UTF-8`), `--lang` ani `locale`
  kontextu na ně nemají vliv.
- **Přihlášení bez hesla (D92).** Jako u proklikání, ale vyhrazený
  uživatel `video` (jméno **Jana Zelená** — je vidět v menu uživatele
  na videu; existujícího uživatele příkaz nemění, jen varuje), TTL
  3600 s, `storageState` v soukromém dočasném adresáři 0700 jen po dobu
  běhu (runner ho při zavření přepíše obnoveným tokenem — maže se až po
  skončení podprocesu), zneplatnění všech sessions před během i po něm.
  Token není na stdout, v argumentech, v logu, v průběhu ani v reportu.
- **Runner jako podproces** (`VideoRunnerProcess`, společná smyčka
  `CancellableProcess` s `PlaywrightRunner`): `node
  tools/video-runner/bin/video-runner.mjs <verb> <absolutní cesta
  scénáře>` s cwd v adresáři runneru. Prostředí skládá příkaz celé —
  PHP-FPM běží s `clear_env`, úloha dashboardu startuje s prázdným
  prostředím: pevný `PATH`, `HOME` (cache prohlížeče), `SHPD_BASE_URL =
  <origin>/<ds-id>`, `SHPD_STORAGE_STATE`, `VIDEO_WORK_DIR` /
  `VIDEO_OUT_DIR` (pod úložištěm videa), `VIDEO_FIXED_TIME`,
  `VIDEO_HOST_RESOLVER_RULES` (jen u jména hostu), `VIDEO_IGNORE_HTTPS_ERRORS=1`
  (jen u https adresy — self-signed certifikát vývojového vstupu, #183 U13)
  a `VIDEO_HEADFUL=0`
  (vývojářův `tools/video-runner/.env` má nižší prioritu, ale `1` by
  prosáklo). Generátor sady (`DatasetBuildProcess`) dostává
  `GOTENBERG_URL` ze `server.json` a `PYTHONUTF8=1` (pevné prostředí
  nese `LC_ALL=C`). Výsledek čte příkaz z `result.json` runneru
  (`<VIDEO_WORK_DIR>/<id>/result.json`: stav, doba, `error.step {index,
  verb, value}`, `video.path`).
- **Zrušení**: SIGTERM příkazu → během stavby sady dostane python
  SIGTERM (bez značky, příště se přestaví), přeseedování se přerušit
  nedá (doběhne, pak 130), runner dostane SIGINT (zavře Chromium, bez
  `result.json` — zrušení má přednost před „chybí výsledek“), nic
  rozepsaného se nepovýší; session se uklidí vždy. Exit 130. Z dashboardu
  jde SIGTERM celé skupině procesů (grace 180 s kvůli seedu).

### Úložiště videí a dashboard (D122, D126, D127)

`/opt/shipard/run/videos/<id scénáře>/` (`VideoStore`): hotové
`<id>.mp4`, `meta.json` `{scenario, file, dataset, anchor, fixedTime,
recordedAt, commit, durationMs, bytes}`, `check.json` (poslední
ověření: čas, verb, kotva, stav, krok selhání) a pracovní `work/`
(runner v něm dělá `<id>/raw.mp4`, `timeline.json`, `result.json`;
složené video jde do `work/out/<id>.mp4`). Nové natočení se **povýší**
`rename` a `meta.json` se zapíše až poté — přehrávač nikdy nevidí
rozepsaný soubor, při selhání zůstává předchozí video. Jedna verze na
scénář. Obě úložiště (videa i mezipaměť sad) jsou pod `/opt/shipard/run`,
ne v `/tmp`: příkaz z terminálu a úloha dashboardu musí vidět totéž.

Zdroj dat pro videa (D126, `VideoDataSources`): per sada, volný,
aktivní, účel přesně `videa — <sada>` (`dataset-seed` existující účel
nemění, takže přežije přeseedování). Dashboard ho najde, nebo založí
úlohou `create` (`ds-create --purpose "videa — <sada>"` **s cronem** —
`--no-cron` by na každém videu nechal ve stavovém řádku štítek „Cron vypnutý“;
sada se stejně před během přeseeduje — a `ds-upgrade`, bez seedu).
Evaluační zdroje dat ani zdroje „korpus“ se pro videa nikdy nepoužijí.

`DevVideosController` (`/_dev/api/videos`): `GET` seznam (scénáře
z `VideoScenarioCatalog` i s neplatnými — nesou větu problému —, stav
z `meta.json` / `check.json`, zdroj dat sady, běžící úloha, nástroje),
`POST {id}/run {verb}` (jen scénář z výpisu; 409 `VIDEO_DS_MISSING`,
422 `VIDEO_UNAVAILABLE` s větami, 400 cizí origin, 409 `JOB_RUNNING`),
`POST data-source {dataset}` (409 `VIDEO_DS_EXISTS`), `GET {id}/file`
(`Response::file` po blocích, HTTP `Range` přes `ByteRange`: 206
s `Content-Range`, 416 mimo soubor, `Accept-Ranges: bytes`; jen soubor,
který `meta.json` jmenuje; `?download=1` = příloha). Vše jen
`development` (`DevActionGuard`).

### Report

`--json` = jeden objekt na stdout (lidské řádky na stderr): `ok`,
`status` (`ok` / `failed` / `cancelled`), `exitCode`, `problems[]`,
`verb`, `scenario` (id, titulek a popis z hlavičky komentářů, sada,
`locale`, `timezone`, `clockTime`), `anchor`, `fixedTime`, `dataset`
(název, adresář mezipaměti, `cached`, otisk), `dataSource`, `appUrl`,
`steps` (`build` s `cached`, `reseed`, `check` nebo `record` +
`compose`: `ran`, `exitCode`, `termSignal`, `durationMs`), `result`
(`result.json` runneru) a `video` (jen `build`: soubor, cesta, délka,
velikost, čas, commit). Nálezy: selhaná stavba sady, selhaný seed,
runner ukončený signálem nebo s neznámým kódem, chybějící `result.json`,
výsledek jiný než `ok` (věta s krokem a selektorem), `build` bez videa.
Exit `0` jen při `ok`, `1` nálezy, `2` preflight, `130` zrušeno.

### Odchylky od zadání

- `build` z `video-run` jsou **dva běhy runneru** (`record`, `compose`),
  aby průběh nesl krok natáčení i skládání a skládání běželo už bez
  session; verb `build` runneru zůstává pro ruční použití.
- Mezipaměť sady je per sada a kotva **a otisk zdrojů** (zpřísnění
  D128): změněný příběh nebo generátor sadu přestaví i týž den.
- Zdroj dat pro videa se zakládá **s cronem** (evaluační bez) — kvůli
  štítku ve stavovém řádku na videu; a se dvěma kroky (`ds-create` +
  `ds-upgrade`).
- Runner validuje `dataset` jen tvarem a `clockTime` jen formátem;
  existenci sady ověřuje `video-run` (runner o Shipardu neví nic).
- Proces Chromia dostává `LANG` / `LC_ALL` z `locale` scénáře — nativní
  datumová a číselná pole se jinak formátovala americky i v české
  aplikaci (`--lang` Chromia to neřeší).

### Pasti

- **První běh dne staví sadu** (generátor + PDF přes Gotenberg): na dev
  stroji desítky sekund až minuty; průběh to ukazuje jako krok
  „sestavení sady“. Druhý běh téhož dne jde z mezipaměti.
- **Prostředí úlohy je prázdné** (`clear_env` PHP-FPM) — co podproces
  potřebuje, musí dostat od příkazu; nic nedědit z vývojářova shellu
  ani z `.env` runneru.
- **Prohlížeč, ffmpeg a python patří uživateli** PHP-FPM (jako u
  proklikání); preflight to pozná a řekne, co spustit — postup instalace
  `docs/dev/dev-daily.md` § 5 (*Nástroje pro proklikání, videa a testovací
  kolo*), jedním příkazem `dev-bootstrap.sh --with-testing`.
- **Název firmy v záhlaví** dává od F8a `app.name` v sadě (#103 D135):
  generátor ho doplňuje z `own.name` příběhu, takže video ukazuje „Zelený
  Terminál s.r.o.“, ne název zdroje dat. Zdroj dat seedovaný dřív ho má
  až po dalším přeseedování.
- **Kotva přes hranici fiskálního roku** (`--anchor 2027-01-20`): seed
  roky založí, ale platby minulého roku zůstanou nespárované
  (`demo/datasets/README.md`) — video pak ukazuje jinou situaci než
  s kotvou v roce sady.


## 21. Testovací kolo (F8a)

Zadání a rozhodnutí D130–D135: `tasks/testing-phase8a.md`, issue #103.
Po F1–F7 se testování pouštělo po kouskách (v repu není CI); kolo je
jediné místo, kde se spustí všechno najednou: **kód** (celý PHPUnit, testy
generátoru korpusu, frontend — `npm test`, `check:i18n`, kontroly CSS —,
video-runner, unit testy specu proklikání), **sady** (pro každou veřejnou
sadu z `tests/datasets` `dataset-verify` na čerstvém seedu a `dataset-e2e`,
za nimi `dataset-e2e` demo sad s vlastním průchodem sekce modulu — dnes
Prodejna, #224 U25) a **videa** (`video-run --verb check` všech scénářů), volitelně
**evaluace** (jen výslovně, se stropem útraty — D131). Výchozí kolo nic
neutrácí.

### Jeden příkaz, kolo je úloha dashboardu (D130, D134)

```bash
shpd-server test-round                                   # celé kolo, sleduje ho v terminálu
shpd-server test-round --only code                       # jen vrstva kódu
shpd-server test-round --only datasets --dataset cz-non-payer --json
shpd-server test-round --only datasets --dataset prodejna  # jen průchod kasy
shpd-server test-round --detach                          # jen id úlohy; --follow <id> připojí znovu
shpd-server test-round --only datasets --dataset cz-non-payer --eval baseline --repeat 1 --max-cost 1
```

Kolo **vždy běží jako úloha dashboardu** typu `round` (`RoundJobFactory`
— týž záznam z CLI i z dashboardu): jeden krok `shpd-server test-round-run
<adresář úlohy>` (skrytý orchestrátor) s cwd v kořeni repa, výběr
v `job.json` → `params` (`layers`, `datasets`, `scenarios`, `eval`,
`baseUrl`, `origin`), grace zrušení 960 s. Příkaz `test-round` udělá
preflight (režim `development` fail-closed; adresář úloh zapisovatelný
a **vlastněný uživatelem příkazu** — pool php-fpm běží pod vývojářem,
kolo pod `sudo` by dashboard neviděl ani nezrušil; `--base-url` lokální
přes `LocalBaseUrl`, D97; známé sady a scénáře; odhad ceny evaluací),
založí úlohu přes `JobLauncher` a bez `--detach` ji **sleduje**: každou
sekundu čte `result.json` kola, vypisuje přechody kroků, na konci tabulku
(`--json` celý souhrn) a vrátí exit kola. První Ctrl+C kolo zruší
a sleduje dál, druhé odpojí terminál (kolo běží dál). `-v` streamuje
i `output.log`. Exit `0` jen při samých `ok`, `1` cokoli selhalo nebo se
přeskočilo, `2` kolo nezačalo, `130` zrušeno.

Proč jeden krok a vlastní orchestrace: obal `dev-job-run` po prvním
selhání zbytek kroků přeskočí, kolo má pokračovat (D133). Proč úloha
i z terminálu: jedna cesta provedení, obal drží `state.json` a živost,
dashboard kolo vidí.

### Co kolo dělá (`RoundRunner`)

Pořadí: **kód** → pro každou sadu `create` nebo `reseed` → `verify` →
`e2e` → [`reseed` → `eval`] → pro každou sadu s vlastním průchodem
[`create`] → `e2e` → pro každou demo sadu scénářů `create` zdroje videí →
`video-run --verb check` per scénář.

- **Sady vrstvy sad** (`RoundPlanner`): bez filtru veřejné testovací sady
  (`tests/datasets`, mají `expected/`) a **za nimi demo sady, které
  `dataset-e2e` projde průchodem sekce modulu** (§ 19; `RoundWalkthroughs`
  se ptá týmž `WalkthroughSelector` jako příkaz — dnes jen `prodejna`).
  Ostatní demo sady do vrstvy nepatří (nález 4 níže). `--dataset` bere
  název testovací sady, název demo sady s vlastním průchodem, nebo adresář
  s `manifest.jsonc`. Sada s vlastním průchodem
  (`RoundDatasetPlan::$walkthrough` = id sekce) má jen `e2e` — nahraje
  a ověří si ji `dataset-e2e` sám; `reseed`, `dataset-verify` ani evaluace
  nad ní nejsou a odhad ceny ji vynechá (`RoundPlan::evalDatasets()`).

- **Vrstva kódu** (`CodeSteps`, `CodeStepProcess`): podprocesy v pevném
  pořadí — `php -d memory_limit=1G vendor/bin/phpunit --colors=never`
  (bez capu by nekonečná rekurze sežrala RAM stroje), `python3 -m unittest
  discover -s tests` v `tools/invoice-generator`, `npm test` a `npm run
  check:i18n` ve `frontend`, `scripts/check-css-tokens.py`,
  `scripts/check-css-units.py`, `npm test` v `tools/video-runner`, `npm run
  test:unit` v `tests/e2e`. Nástroje z pevného `PATH`
  (`UpdateEnvironment::findTool`); prostředí = pevný `PATH`, `HOME`,
  `LC_ALL` / `LANG` `C.UTF-8`, `PYTHONUTF8` — nic víc (`CI=1` by zdědil
  celý PHPUnit a testy skládání prostředí padaly jen pod kolem, nález 1).
  Chybějící nástroj, `vendor/` nebo `node_modules` = krok `failed` s větou,
  co doinstalovat. Výstup kroku jde do `output.log` a ohraničeně do paměti
  (`TeeOutput`: začátek + konec) pro parser (`CodeStepParser`): PHPUnit
  `OK (N tests…)` / `Tests: N, …, Failures: F, Errors: E` + první `1) …`,
  `node --test` TAP `# tests / # pass / # fail` + první `not ok`, python
  `Ran N tests` / `FAILED (…)` + první `FAIL:` / `ERROR:`, skripty jen exit
  kód. Do souhrnu jen počty a první selhání.
- **Zdroje dat kola** (D132, rozhodnutí O1): kolo pracuje jen s vlastními
  zdroji dat — pro sadu zdroj s účelem přesně `testovací kolo — <sada>`
  (`RoundDataSources`, kritéria `PurposeDataSources`: volný, aktivní,
  čitelný; stejně jako `videa — <sada>` pro videa, D126). Chybí-li, kolo
  ho založí dílčí úlohou `create` (`ds-create --no-cron` + `dataset-seed`;
  pro videa `ds-create` s cronem + `ds-upgrade`) a `create` nahradí první
  `reseed`. Ostatní zdroje dat sady (pokus, korpus, evaluace) kolo nikdy
  nepřeseeduje; reálnou kopii nevybere.
- **Dílčí úlohy** (`ChildJobGateway`, recepty `DatasetJobRecipes` —
  tytéž argv jako akce dashboardu, testy controllerů jsou strážcem):
  spuštěné přes `JobLauncher` s `parent` = id kola, kolo na ně čeká
  pollingem. Obsazený zdroj dat (`JobConflict`) = krok `skipped` s důvodem,
  nečeká se (D134). Závislosti: selhaný `reseed` → `verify` téže sady
  `skipped`; `e2e` seeduje sám; `eval` má vlastní `reseed`. Chybějící
  nástroje proklikání / videí (`E2ePreflight::toolProblems`,
  `VideoPreflight::toolProblems` + Gotenberg) = kroky `failed` rovnou, bez
  dílčích úloh. Neplatný scénář z katalogu = krok `failed` s jeho větou.
- **Zrušení**: SIGTERM orchestrátoru (obal po `cancel` z API / CLI) →
  běžící krok kódu SIGTERM, běžící dílčí úloha `cancel` (API kaskáduje
  i samo — volání je idempotentní) a čekání nejvýš její grace + 30 s,
  zbytek `skipped` „kolo zrušeno“, stav `cancelled`, exit 130.
- **Souhrn** (D133, `RoundResult`, `result.json`
  `shpd.testRound.result.v1`): `status`, `exitCode`, `git` (commit, větev,
  necommitnuté změny), `selection`, `dataSources[]` (role, sada, id,
  název, `created`, id úlohy `create`), `steps[]` (vrstva, sada, scénář,
  krok, stav `ok` / `failed` / `skipped` / `cancelled`, doba, id dílčí
  úlohy, exit, důvod, počty testů, první selhání, u evaluace soubor běhu,
  shoda polí `fields.all.hit` a cena `cost.totalUsd`), `summary`. Píše se
  **průběžně** po každé změně (`JobStore::writeResult`, atomicky) —
  dashboard z něj kreslí živou tabulku, poslední snímek přežije i SIGKILL.

### Evaluace v kole (D131)

`--eval <varianta>` (z `tests/eval/variants/`), `--repeat N`, `--max-cost
<USD>` povinný. Před startem odhad per sada (`RoundEstimate` →
`EvalEstimateRunner` = `ai-eval … --estimate --json` podprocesem — tentýž
kód jako odhad v dashboardu); součet nad stropem = kolo nezačne (exit 2,
výpis po sadách). Odhad potřebuje **existující** zdroj dat kola (profil
a AI připojení z jeho databáze) — bez něj kolo s `--eval` odmítne; založí
ho kolo bez `--eval` nebo dashboard. `ai-eval --estimate` od F8a kontroluje
jen **prostředí** (`EvalPreflight::environmentProblems`), ne čistotu
zdroje dat — zdroj po `verify` má doklady a odhad na nich nezávisí; ostrý
běh dál vyžaduje obojí (kolo před evaluací přeseeduje). Dílčí `eval`
dostane `--max-cost` = strop − dosud utraceno (`cost.totalUsd`
předchozích evaluací kola); vyčerpaný strop = `skipped`. Výsledky jdou
jako dnes do `tests/eval/<sada>/` (commit dělá člověk). Evaluace
zastavená stropem (`stoppedBy`) je krok `failed`.

### Dashboard

Stránka Testování: karta **Testovací kolo** — poslední kolo (stav,
součty, commit, výběr, odkaz) nebo běžící kolo, tlačítko **Spustit
testovací kolo** → dialog (vrstvy, filtr sad a scénářů s tím, který zdroj
dat kolo použije nebo založí, chybějící nástroje, evaluace: varianta,
opakování, **Odhadnout cenu** → strop předvyplněný 1,5× odhad; sada
s vlastním průchodem je v seznamu s poznámkou „jen průchod v prohlížeči,
bez evaluace“ — `options.datasets[].walkthrough`). Detail
úlohy `round`: živá tabulka kroků po vrstvách s odkazy na dílčí úlohy
(stávající `VerifyResult`, `E2eResult`, výsledek videa, evaluace), po
skončení táž tabulka jako výsledek; zrušení přes stávající tlačítko
(kaskáda). Dílčí úloha ukazuje „Součást kola“, seznam úloh filtr
`?parent=<id kola>`. API `DevRoundController` (`/_dev/api/testing/round`:
`GET` poslední kolo + nabídky, `POST estimate`, `POST run` — origin
požadavku jako `baseUrl`, 409 při běžícím kole / `update`, 422
`EVAL_PREFLIGHT` / `EVAL_OVER_CAP`).

### Nálezy při zavedení (2026-10-27)

1. **`CI=1` v prostředí kroků kódu** shodilo dva testy
   (`CancellableProcessTest`, `VideoRunCommandTest`), které hlídají, že
   skládání prostředí podprocesů žádné `CI` nepřidá — PHPUnit ho zdědil
   z kola. Kolo proto přidává jen locale a `PYTHONUTF8`; TAP `node
   --test` mimo TTY dává i bez `CI`. Testy jsou citlivé na `CI` v prostředí
   stroje — na skutečném CI by padaly také.
2. **Zámky úloh dědili potomci** (`fopen` mód `c` bez close-on-exec):
   obal dílčí úlohy spuštěný z kola by držel `wrapper.lock` kola i po jeho
   smrti a kolo by vypadalo živé. Od F8a mód `ce`.
3. **Odhad `ai-eval --estimate` odmítal použitý zdroj dat** — po `verify`
   má doklady; kolo odhad potřebuje před přeseedováním. Preflight rozdělen
   na prostředí a čistotu.
4. **Demo sada není ve vrstvě sad**: nemá `expected/`, `dataset-verify`
   ani `dataset-e2e` nad ní nejdou — patří jen do vrstvy videí. Od #224
   výjimka: demo sada s vlastním průchodem sekce modulu (Prodejna), nad
   kterou `dataset-e2e` jde.

### Pasti

- **Celý PHPUnit běží desítky sekund až minuty** (11 tisíc testů ~ 1,5
  min na dev stroji); při ladění kola `--only datasets` nebo `--only
  videos`.
- **Kolo pod jiným uživatelem než pool php-fpm** příkaz odmítne (vlastník
  adresáře úloh) — jinak by dashboard kolo nemohl zrušit.
- **Jedno kolo naráz**; `update` kolo blokuje a naopak. Cizí úloha na
  zdroji dat kola = krok `skipped` (nečeká se) — kolo pak končí exit 1.
- **Evaluace stojí peníze** — jen `--eval` se stropem; bez zdroje dat kola
  odhad nejde, spusť nejdřív kolo bez `--eval`.
- **Prodejna jde jen na zdroj dat kola** (`testovací kolo — prodejna`,
  kolo ho založí). Zdroj dat s Prodejnou založený ručně kolo nevybere
  a nepřeseeduje — průchod kasy v něm přitom všechny prodejky smaže
  přeseedováním, proto ho ručně pouštěj jen nad zdrojem k tomu určeným.
- **Kolo nepřepíná větev ani nedělá `git pull`** — testuje checkout, jak
  je; necommitnuté změny jen zapíše do souhrnu (`git.dirty`).
- **Totéž kolo na čistém serveru** — Multipass VM z hostitele jedním
  příkazem, včetně instalace cestou nováčka: § 22.


## 22. Testovací kolo na čistém serveru (F8b)

Zadání a rozhodnutí D1–D9, U1–U5: `tasks/testing-clean-server.md`, issue
#146. Kolo z § 21 běží na dlouho žijícím vývojářském serveru
s nahromaděným stavem — že instalace cestou nováčka (`docs/dev/local-dev.md`:
`scripts/multipass/shipard-dev.yaml` → cloud-init → `dev-bootstrap.sh`)
a provisioning fungují i na čistém stroji, ověří jen čistý stroj. Řídicí
skript `scripts/multipass/test-round.sh` to dělá jedním příkazem na
hostiteli s Multipassem (macOS, Linux; Windows ne — D1): založí VM, nechá
proběhnout bootstrap přesně podle návodu, podruhé ho spustí
s `--with-testing` (D2, D3 — ověří i idempotenci a doplnění nástrojů
z `docs/dev/dev-daily.md` § 5), pustí kolo, volitelně evaluaci, výsledky
odnese na hostitele a VM po úspěchu smaže. Testuje se **pushnutý kód
z GitHubu** (D4), ne lokální změny. Incus (vyhrazený server, plánování)
je další fáze #146.

### Spuštění (D9 — ručně z terminálu hostitele)

Checkout na hostiteli není potřeba, stačí skript (U1):

```bash
curl -fsSLO https://raw.githubusercontent.com/shipard/shipard/stable/scripts/multipass/test-round.sh
bash test-round.sh                                   # stable, Ubuntu 26.04, celé kolo (kód, sady, videa)
bash test-round.sh --branch moje-vetev               # jiná větev: yaml i bootstrap z ní
bash test-round.sh -- --only datasets --dataset cz-non-payer
bash test-round.sh --eval baseline --repeat 1 --max-cost 1 --eval-dataset cz-non-payer --ai-key-file ~/.secrets/anthropic.key
bash test-round.sh --image 24.04 --keep
```

| Volba | Význam |
|-------|--------|
| `--branch <větev>` | větev na GitHubu (výchozí `stable`); neexistující = HTTP 404 a konec před `launch` |
| `--image 26.04 \| 24.04` | obraz Ubuntu (výchozí 26.04); architektura podle hostitele |
| `--cpus <n>`, `--memory <x>`, `--disk <x>` | velikost VM, výchozí 4 / 8G / 30G (D7) |
| `--out <adresář>` | kořen výsledků (výchozí `~/shipard-rounds`) |
| `--keep` | VM nechat i po úspěchu |
| `--eval <varianta> --repeat <n> --max-cost <USD> --ai-key-file <soubor>` | evaluace po kole, všechny čtyři spolu (D5); klíč jen ze souboru |
| `--eval-dataset <sada>` | sada pro evaluaci, opakovatelné; bez ní všechny |
| `-- …` | vše za `--` jde beze změny do prvního `shpd-server test-round` (`--only`, `--dataset`, `--scenario`) |

### Průběh

Fáze — každá s časem začátku, dobou a stavem v `environment.json`
a v souhrnu; nadpisy fází anglicky, hlášky česky jako v `dev-bootstrap.sh`:

1. **preflight** hostitele — `multipass` (verze do výsledků), `curl`,
   zapisovatelný `--out`, platné hodnoty voleb, s evaluací čitelný
   neprázdný soubor s klíčem a úplná čtveřice voleb. Selhání = exit 2,
   žádná VM.
2. **yaml** (U2) — `shipard-dev.yaml` z testované větve přes HTTPS
   (`raw.githubusercontent.com`). Pro `stable` beze změny; pro jinou
   větev náhrada `…/stable/scripts/dev-bootstrap.sh` → `…/<větev>/…`
   a `| bash >` → `| bash -s -- --branch <větev> >` — každá musí trefit
   právě jedno místo, jinak konec s větou „shipard-dev.yaml se změnil —
   uprav scripts/multipass/test-round.sh“. Zástupný řádek SSH klíče
   zůstává (do VM se chodí jen přes `multipass exec`). Použitý yaml je
   ve výsledcích.
3. **launch** — `multipass launch <image> --name shipard-round-<čas>
   --cpus … --memory … --disk … --timeout 3600 --cloud-init <yaml>`;
   nenulový exit s existující VM je timeout, pokračuje se.
4. **cloud-init** — každých 10 s krátký dotaz `cloud-init status`, každý
   pod hlídačem 30 s (na Apple Virtualization Framework klient `multipass
   exec` zahájený během startu VM nevrátí, i když příkaz uvnitř doběhl —
   N5; `timeout` na macOS není, hlídač je `exec` na pozadí + `kill`),
   celkem nejvýš 3600 s; po skončení `status --long` do `cloud-init.txt`
   a `~/shipard-bootstrap.log` jako `bootstrap-1.log`; `error`
   nebo vypršení limitu = exit 2 (VM zůstane, konec logu v terminálu),
   `degraded` (exit 2 dotazu nebo `extended_status: degraded done`)
   = varování v souhrnu, dotazy bez odpovědi = poznámka v souhrnu.
5. **bootstrap-2** (D2) — `bash ~/sw/shpd/scripts/dev-bootstrap.sh
   --with-testing` přes `multipass exec`, výstup do terminálu
   a `bootstrap-2.log`; selhání = exit 2.
6. **ai-key** (jen s `--eval`, D5) — `sudo shpd-server dev-ai-key
   --set-key` se souborem na STDIN; klíč není v argv, v proměnné ani ve
   výsledcích; `--status` (existence a práva) do `ai-key.log`.
7. **round** (U4) — adresa dashboardu VM do terminálu (`http://<IPv4>/_dev/`,
   kolo jde sledovat živě), `shpd-server test-round <volby za -->` pod
   uživatelem `ubuntu` (vlastník adresáře úloh — nikdy `sudo`), výstup do
   terminálu a `round.log`, exit kola přes `PIPESTATUS`.
8. **eval** (jen s `--eval`) — po kole, pokud začalo (exit ≠ 2): `test-round
   --only datasets [--dataset <sada>]… --eval <varianta> --repeat <n>
   --max-cost <USD>` → `round-eval.log`.
9. **collect** (D6) — `doctor.txt`, `jobs.tgz` (`tar -czf -` nad
   `/opt/shipard/run/dev-jobs` přes `multipass exec`, přenos ověří `tar
   -tzf`), s evaluací `eval.tgz` (nové a změněné soubory `tests/eval/` —
   ve VM zůstanou necommitnuté a s ní zaniknou), verze ve VM
   (`/etc/os-release`, PHP, MariaDB, Node, npm, commit a větev checkoutu).
   Běží i po selhání, pokud VM existuje; co nejde sebrat, je poznámka
   v souhrnu, sběr kvůli tomu nekončí.
10. **souhrn** do terminálu a `summary.txt`; **úklid** (D7): vše prošlo
    a bez `--keep` → `multipass delete --purge`; jinak VM zůstane
    a souhrn vypíše `multipass shell <vm>` a `multipass delete --purge <vm>`.

### Výsledky (`~/shipard-rounds/<vm>/`)

```
summary.txt          souhrn z terminálu
environment.json     hostitel, VM, verze ve VM, commit, časy a exit kódy fází
                     (shpd.testRound.cleanServer.v1)
shipard-dev.yaml     použitý cloud-init
cloud-init.txt       cloud-init status --long
bootstrap-1.log      ~/shipard-bootstrap.log (cloud-init, cesta nováčka)
bootstrap-2.log      druhý běh s --with-testing
ai-key.log           dev-ai-key: existence a práva klíče (jen s --eval)
round.log            průběh kola
round-eval.log       průběh kola s evaluací (jen s --eval)
doctor.txt           shpd-server doctor po kole
jobs.tgz             /opt/shipard/run/dev-jobs — kolo a dílčí úlohy;
                     result.json kola je strojový souhrn
eval.tgz             nové soubory tests/eval/ (jen s --eval)
```

Výsledek do #146 se zapisuje ručně (D6). O commitu výsledků evaluace
z čistého serveru se tu nerozhoduje — `tests/eval/` z VM se do repa
nekopírují.

### Exit kódy a osud VM

| Exit | Kdy | VM |
|------|-----|----|
| `0` | kolo i případná evaluace skončily 0 | smazána (bez `--keep`) |
| `1` | kolo nebo evaluace skončily 1 (selhání, přeskočený krok, strop útraty) | zůstává |
| `2` | preflight, yaml, launch, cloud-init nebo druhý bootstrap selhaly; kolo nezačalo (exit 2) | zůstává (po preflightu a yaml nevznikla) |
| `130` | Ctrl+C (U5) | zůstává; kolo ve VM může běžet dál jako úloha dashboardu |

### Doba běhu

Doplnit po prvním ověření na Macu (fáze a časy v `environment.json`).
Bez mezipamětí (D8): čistý server stahuje vše — o klonu VM po bootstrapu
nebo snapshotech se rozhodne podle naměřených časů, a jen pro opakování
kola, ne pro test instalace.

### Pasti

- **`multipass launch` bez `--timeout`** hlásí chybu po 5 minutách,
  ačkoli instalace pokračuje — skript dává 3600 s a nenulový exit
  s živou VM bere jako timeout, ne jako konec.
- **`multipass exec` zahájený během startu VM nevrátí** (Apple
  Virtualization Framework, Multipass 1.17): příkaz ve VM doběhne, data
  klient převezme, ale neskončí — `cloud-init status --wait` tak visel půl
  hodiny (N5). Proto ve fázi cloud-init jen krátké dotazy s hlídačem;
  ruční `multipass exec … -- tail -f shipard-bootstrap.log` během startu
  má týž příznak (točící se lomítko), po startu příkazy fungují.
- **`multipass exec` nemá TTY** — `sudo` ve VM musí projít bez hesla
  (`ubuntu` na cloud image má NOPASSWD, bootstrap volá `sudo -n`);
  STDIN ale předává — proto jde klíč ze souboru.
- **Kolo nikdy pod `sudo`** — adresář úloh vlastní `ubuntu`; `test-round`
  jiného vlastníka odmítne (§ 21).
- **Exit přes `tee`** — v bash 3.2 `${PIPESTATUS[0]}` hned za rourou
  s dočasně vypnutým `set -e`; `pipefail` sám vrátí exit `tee`, když
  selže zápis.
- **bash 3.2 na macOS** — žádná asociativní pole, `mapfile`, `${x,,}`,
  `sed -i`, `date -d`, `readlink -f`, `grep -P`, `jq` ani `python`;
  prázdné pole pod `set -u` jen přes `${a[@]+"${a[@]}"}`.
- **Evaluace potřebuje zdroj dat kola** — založí ho první kolo (vrstva
  sad); `-- --only code` s `--eval` odmítne až `test-round` ve VM (odhad
  bez zdroje dat, § 21), skript to nehlídá.
- **Windows** — Multipass existuje, skript je bash; WSL se neautomatizuje
  (D1).
- **Hned po pushnutí může jet stará verze** — `raw.githubusercontent.com`
  drží soubory v mezipaměti až 5 minut, takže skript může stáhnout starý
  `shipard-dev.yaml` a cloud-init starý `dev-bootstrap.sh` (stejně tak
  `curl` samotného `test-round.sh`). Po pushnutí pár minut počkej. Druhý
  běh bootstrapu jede z čerstvého checkoutu, toho se to netýká; commit,
  který VM opravdu testovala, je v `environment.json` (`guest.commit`).
