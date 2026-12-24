# Daňová skupina a cena s DPH na položce — číselník, konfigurace, formulář (#223)

**Stav:** hotovo — implementováno 2026-12-24 (4 commity: základní skupiny v `world.vat`; číselník Daňové skupiny; daňová skupina a cena s DPH na položce; dokumentace a nápověda). Ověřeno testy a skutečnými controllery na dvou zdrojích dat třídy `free`; proklik v prohlížeči zbývá člověku. Doklady skupinu nepoužívají — druhý task

> Task pro Claude Code (4 commity). Design: issue #223 (D1–D12). První ze
> tří tasků: tady vzniká číselník a nová pole na položce, **doklady je
> zatím nepoužívají**. Druhý task je použití na dokladech (`DocRowDefaults`)
> a v periodické fakturaci, třetí výměnný formát a import. Tento a druhý
> task se nasazují spolu — skupina bez vlivu na doklad by uživatele mátla.

## Proč

Položka nese jen cenu bez DPH a řádek dokladu dostane vždy základní sazbu.
Sloupec se sazbou nestačí: přeřazení zboží pod jiný kód DPH nejde naplánovat
a kategorie sazby kód neurčuje jednoznačně (`cz-123` a `cz-124` mají obě
`exempt`, ale patří na jiný řádek přiznání). Položka proto dostane **daňovou
skupinu** — skupina určuje kód DPH podle země a data.

Potřebuje to maloobchodní kasa (#222 D13).

## Před implementací přečti

- `docs/vat-calculation.md` § 1.1, § 2, § 5.2; `modules/world/vat/README.md`
- `docs/table-definitions.md` § 9 (přirozený klíč, původ záznamu)
- `docs/edit-forms.md` — záložka `subtable`, blok `content`
- `modules/economy/items/README.md`, `tables/economy_items_kinds.md`

**Vzory v kódu**

- číselník se systémovými záznamy: `ItemKindDocument`, `ItemKindsForm`,
  `ItemKindsViewer`, `ItemKindCodeGenerator`, `ItemKindsProvisioner`
- záložka s podtabulkou: `RegistrationsForm` a `UnitDocument`
  (`economy.salesRegistration`)
- platnost v čase v konfiguraci země: `VatRateResolver::getReverseChargeSubjects*()`
- formulář s přepočtem: `ItemsForm::recalculate()`

## Rozhodnutí k designu (schválená, #223)

- ✓ **D1** — Skupina → řádky země, platnost od–do, kód DPH. Číselník
  s podtabulkou, ne sloupec se sazbou.
- ✓ **D2, D11** — Základní skupiny dodává Shipard; jejich přiřazení kódů je
  v konfiguraci země (`world.vat`), ne v databázi.
- ✓ **D3** — Vlastní skupiny s platností řádků; na položce platnost sazby není.
- ✓ **D4** — Skupina je na položce nepovinná.
- ✓ **D5** — Sloupec země vzniká hned, OSS je mimo rozsah.
- ✓ **D6** — Dvě ceny, stačí jedna; druhá se neukládá, formulář ji ukáže
  dopočtenou.
- ✓ **D10** — Jen prodej v tuzemsku.
- ✓ **D12** — Skupina bez kódu k datu nedosazuje základní sazbu.

## Upřesnění (schválená 2026-12-24)

- ✓ **U1 — Základní skupina je řádek číselníku se `system_code` a bez řádků
  přiřazení.** Položka tak odkazuje vždy na tutéž tabulku. Podtabulka se
  u ní nezobrazí a zápis řádku k ní dokument odmítne; formulář místo ní
  ukáže přiřazení z konfigurace jen ke čtení.
- ✓ **U2 — Základní skupiny a kódy:** `standard` Základní sazba (`cz-120`),
  `reduced` Snížená sazba (`cz-121`), `exemptWithCredit` Osvobozeno
  s nárokem na odpočet (`cz-124`), `exempt` Osvobozeno bez nároku (`cz-123`).
- ✓ **U3 — Snížená sazba má v letech 2015–2023 mezeru.** Tehdy platily dvě
  snížené (`cz-310`, `cz-311`) a skupina neví, která to byla. Podle D12
  zůstane kód nevyplněný; opravný doklad ho vezme z původního dokladu.
- ✓ **U4 — Základní skupiny zakládá `ds-upgrade` i pod `skipProvisioning`**
  (jsou to systémová data, ne migrovaná). V režimu převodu ne — tam je
  založí převod, řeší třetí task.
- ✓ **U5 — Nabídka kódů vlastní skupiny:** směr výstup, tuzemsko, ne skryté,
  ne tuzemské přenesení daňové povinnosti (závisí na odběrateli a vyžaduje
  předmět plnění). „Mimo DPH“ v nabídce je (kauce, vratný obal).
- ✓ **U6 — Neplátce** (`economy.vatAgenda === false`): daňová skupina a cena
  s DPH se ve formuláři položky nezobrazí, leda když už hodnotu mají.
  Viewer Daňové skupiny se skryje stejně jako agenda DPH.
- ✓ **U7 — Skupinu použitou na položce nejde smazat** (`in_use`). Archivovat
  jde: nově se nenabízí, položky ji drží dál. Základní skupinu nejde
  smazat ani přejmenovat jí kód.
- ✓ **U8 — Dopočet:** cena s DPH na 2 desetinná místa, cena bez DPH na 4
  (přesnost sloupce). Bez skupiny se počítá základní sazbou (D4), při
  chybějícím kódu k datu se nepočítá nic a formulář řekne proč.
- ✓ **U9 — Země a datum ve formuláři položky** = země zdroje dat
  (`DataSourceConfig::getCountry()`) a dnešek zdroje dat. Doklad použije
  zemi registrace DPH a datum sazby (druhý task).

## Upřesnění při implementaci (schválená 2026-12-24)

- ✓ **U10 — Provisioner je provisioner modulu** (`provisioners`
  v `module.jsonc`, #174 D28), ne volání v `DsUpgradeCommand`. Režim převodu
  si přečte z `ModuleProvisionContext::$dsConfig` a nezaloží nic (U4).
- ✓ **U11 — Interval bez začátku se ověřuje ke svému konci.** `cz-120` ani
  `cz-121` nemají sazbu před rokem 2010, takže „sazba na začátku intervalu“
  platí jen pro interval s `validFrom`; interval bez obou mezí hlídá jen
  pravidlo sazby bez konce.
- ✓ **U12 — Země bez konfigurace DPH není výjimka:** `getItemVatGroups()`
  vrací prázdné pole, `itemVatGroupCode()` `null`, `itemVatCodes()` nic.
- ✓ **U13 — Kód bez sazby k datu** (vlastní skupina, řádek s `cz-311` bez
  `valid_to`): resolver kód vrátí, formulář položky a viewer skupin to
  berou jako druhý důvod „nepočítá se“ vedle `noCode`. Řádek skupiny sazbu
  v intervalu nehlídá.
- ✓ **U14 — Číselník a pole na položce se skrývají různě:** číselník
  jako agenda DPH (`VatAgendaNavGate` — neplátce, který nikdy neměl
  registraci), pole podle U6 už při `economy.vatAgenda === false`.

Doplněno při commitu 2 (rozhodnutí implementace, předem neschválená):

- **U15 — Sloupec `vat_group` položky vzniká s číselníkem** (commit 2,
  ne 3): bez něj nejde hlídat koš použité skupiny (U7) ani počítat položky
  v detailu skupiny. Pole ve formuláři položky, validace a cena s DPH
  zůstávají v commitu 3.
- **U16 — Kód DPH skupiny se vypisuje se jménem** (`cz-311 · Druhá
  snížená`) v nabídce řádku, v sub-tabulce i v přehledu základní skupiny;
  sazbu k dnešku ukazuje jen viewer (řádek skupiny platí pro víc dat
  a sazba se v čase mění). Sazbu bez výjimky čte `VatRateResolver::vatPctAt()`.

Doplněno při commitu 3 (rozhodnutí implementace, předem neschválená):

- **U17 — Sazbu pro přepočet cen položky dává jedna služba `ItemVatRate`**
  (skupina → kód → sazba, bez skupiny základní sazba, důvody `noCode` /
  `noRate` / `unknownGroup`); čte ji formulář položky i „Kód DPH dnes“ ve
  vieweru skupin. Kód „Mimo DPH“ znamená sazbu 0 — cena s DPH se rovná ceně
  bez DPH.
- **U18 — Dvě zadané ceny si odpovídají, když sedí aspoň jedním směrem**
  (`ItemPrice::matches()`): z ceny bez DPH vyjde cena s DPH, nebo z ceny
  s DPH vyjde cena bez DPH po zaokrouhlení na haléře. Kdo drží 28,93
  a 35,00 při 21 %, upozornění nedostane.
- **U19 — Neplátce má v seznamu položek cenu bez označení.** Zadání chce
  označení vždy; neplátce ale druhou cenu nevidí (U6) a „bez DPH“ by u něj
  mátlo. Cena s DPH, pokud ji položka z dřívějška má, se označí i u něj.
- **U20 — Prázdná skupina a prázdná cena s DPH se ukládají jako `NULL`**
  (`ItemDocument::beforeSave()`), jen když klíč v datech je — chybějící
  klíč se nepřidává, import tak pole nemaže.

## Rozsah

**V rozsahu:** konfigurace základních skupin, dvě tabulky, číselník
v Nastavení, provisioner, služba pro určení kódu, dvě nová pole na položce,
formulář, seznam a detail položky, testy, dokumentace, nápověda.

**Mimo rozsah:** použití na dokladech a v periodické fakturaci (druhý task);
výměnný formát, datové sady, převod a import (třetí task); OSS a kódy
ostatních zemí; ceníky a plánované změny cen; hromadné zařazení položek.

## Datový model

`tableId` přes `shpd-server next-table-id`. Sloupce mimo výčet a indexy
podle `economy_items_kinds`.

**`economy_items_vat_groups`** — Daňové skupiny (`docStatesArchive`,
`exchangeKey: code`)

| Sloupec | Typ | Poznámka |
|---|---|---|
| `name` | varchar(100) | povinný |
| `code` | varchar(25), unikátní | přirozený klíč, generuje se z názvu |
| `system_code` | varchar(25), null, unikátní | vyplněný = základní skupina |
| `notice` | varchar(250), null | |
| `sort_order` | smallint | základní skupiny první |
| `source_kind`, `source_ref` | | původ záznamu |

**`economy_items_vat_group_rows`** — Přiřazení kódů (`hideFromNavigation`)

| Sloupec | Typ | Poznámka |
|---|---|---|
| `vat_group` | FK `economy_items_vat_groups` | |
| `country` | enumString(2), `world.base.countries` | výchozí země zdroje dat |
| `valid_from`, `valid_to` | date, null | prázdné = bez omezení, meze včetně |
| `vat_code` | varchar, délka a typ jako `docs_core_rows.vat_code` | |

**`economy_items`** — nové sloupce

| Sloupec | Typ | Poznámka |
|---|---|---|
| `vat_group` | int, null, FK `economy_items_vat_groups` | skupina `pricing` |
| `sales_price_with_vat` | numeric(15,4), null | skupina `pricing` |

## Co je potřeba udělat

### Commit 1 — základní skupiny v konfiguraci země

- `modules/world/vat/config/vat-cz.jsonc`: sekce `itemVatGroups`:

  ```jsonc
  "itemVatGroups": {
      "standard": {
          "name": "Standard rate", "name:cs": "Základní sazba", "name:en": "Standard rate",
          "codes": [ { "code": "cz-120" } ]
      },
      "reduced": {
          "name": "Reduced rate", "name:cs": "Snížená sazba", "name:en": "Reduced rate",
          "codes": [
              { "code": "cz-121", "validTo": "2014-12-31" },
              // 2015–2023 ZÁMĚRNĚ chybí: platily dvě snížené sazby (U3).
              { "code": "cz-121", "validFrom": "2024-01-01" }
          ]
      }
      // exemptWithCredit → cz-124, exempt → cz-123
  }
  ```

- `VatRateResolver`: `getItemVatGroups(country)` a
  `itemVatGroupCode(country, systemCode, date): ?string` (`null` = skupina
  k datu kód nemá).
- `VatRateResolver::itemVatCodes(country)` — nabídka U5 na jednom místě
  (čte ji i validace a řádek vlastní skupiny); `countries()` — země
  s konfigurací DPH.
- `validateCountryConfig()`: kód existuje, má směr výstup a místo
  tuzemsko, není skrytý ani přenesení daňové povinnosti; platnosti jedné
  skupiny se nepřekrývají; kód má sazbu na začátku intervalu (U11)
  a interval bez konce má i sazbu bez konce.
- Testy `VatRateResolverTest`: hranice platnosti (31. 12. 2014, 1. 1. 2015,
  31. 12. 2023, 1. 1. 2024), neznámá skupina, země bez konfigurace, každé
  pravidlo validace, `cz` projde.

### Commit 2 — číselník Daňové skupiny

- `economy.items`: závislosti `world.base` a `world.vat`, obě tabulky,
  registrace dokumentů, formulářů, vieweru a lookupu; položka v Nastavení →
  Položky za Druhy položek (skrytí podle U6 — vzor `VatAgendaNavGate`).
  Závislost na `economy.codebooks` nepřidávej, pokud by vznikl cyklus;
  bránu pak napiš v `economy.items` nad `SettingsStore`.
- `VatGroupDocument` — název, kód a jeho generátor podle
  `ItemKindDocument`; U7.
- `VatGroupRowDocument` — země, kód z nabídky U5 pro zvolenou zemi,
  `valid_from` ≤ `valid_to`, překryv s jiným řádkem téže skupiny a země
  (`overlap`), řádek základní skupiny (`system_group`).
- `VatGroupsForm` a `VatGroupRowsForm` — podtabulka u vlastní skupiny,
  přehled z konfigurace u základní (U1). Země je ve formuláři jen ke čtení,
  dokud má konfiguraci DPH jediná.
- `VatGroupsViewer` — název, kód, dnes platný kód DPH se sazbou, štítek
  Základní; v detailu přiřazení a počet položek.
- `VatGroupsProvisioner` jako provisioner modulu (U4, U10). Zakládá jen
  skupinu, jejíž `system_code` ani kód v tabulce není v žádném stavu;
  existující řádek nemění. Názvy bere z konfigurace země zdroje dat, země
  bez konfigurace DPH nezaloží nic.
- `VatGroupResolver` — **jediné místo**, které ze skupiny dělá kód:
  `resolve(int $vatGroupId, string $country, string $date)` → kód, nebo
  důvod `noCode` / `unknownGroup`. Základní skupina přes
  `VatRateResolver`, vlastní přes řádky. Platí i pro archivovanou skupinu.
  Výsledky v rámci instance drží v paměti (doklad se ptá po řádcích).

### Commit 3 — pole na položce

- Sloupce podle datového modelu; `ItemDocument`: skupina existuje a není
  smazaná, cena s DPH není záporná (stejná pravidla jako u ceny bez DPH).
- `ItemPrice` — čistý výpočet bez databáze: `withVat(noVat, pct)`,
  `noVat(withVat, pct)`, zaokrouhlení U8.
- `ItemsForm`, sekce Cena: daňová skupina (select, `reload`, popisek
  s dnešní sazbou), cena bez DPH, cena s DPH (`reload`). Je-li vyplněná
  jediná cena, nápověda u druhé ukáže dopočtenou hodnotu a sazbu; **do dat
  formuláře se nezapisuje**. Jsou-li obě a nesouhlasí, upozornění bez
  blokování.
- `ItemsViewer`: v seznamu cena s DPH, je-li vyplněná, jinak bez DPH —
  vždy s označením, o kterou jde; v detailu obě ceny a skupina. Dopočtená
  cena se v seznamu neukazuje.
- Texty z katalogu modulu (cs + en), nic natvrdo v PHP nad rámec anglické
  zálohy.

### Commit 4 — dokumentace a stav

- `modules/economy/items/README.md` (tabulky, kapitola Cena, daňová
  skupina), `tables/economy_items_vat_groups.md`,
  `tables/economy_items_vat_group_rows.md`, `tables/economy_items.md`,
  `modules/world/vat/README.md` (`itemVatGroups`).
- `docs/vat-calculation.md`: odkaz, kde vzniká kód DPH z položky, s poznámkou,
  že doklady ho použijí až ve druhém tasku.
- `help/polozky/zalozeni-polozky.md`: odstavce „Sazba DPH na položce není“
  a „Cena je jen jedna“ už neplatí. Popsat obě ceny, skupinu a plánovanou
  změnu (Knihy) a uvést, že na doklad se skupina zatím nepřenáší; tuhle
  větu odstraní druhý task. Pak `python3 scripts/help-index.py`.
- **Stav** tohoto tasku a `python3 scripts/tasks-index.py`.

## Testy

- `VatGroupDocumentTest` — kód z názvu, duplicita, pevný kód základní
  skupiny, smazání použité a základní, archivace použité.
- `VatGroupRowDocumentTest` — překryv (i s prázdnými mezemi), navazující
  intervaly projdou, jiná země se nepřekrývá, kód mimo nabídku, řádek
  základní skupiny.
- `VatGroupResolverTest` — vlastní i základní skupina, hranice platnosti,
  mezera → `noCode`, archivovaná, neexistující; opakovaný dotaz nejde do
  databáze.
- `VatGroupsProvisionerTest` — prázdná tabulka, opakovaný běh, skupina
  v koši se nezakládá znovu, obsazený kód, země bez konfigurace.
- `ItemPriceTest` — 21 % a 12 %, 0 %, tam a zpět (35,00 s DPH → bez DPH na
  4 místa → 35,00).
- `ItemDocumentTest`, `ItemsViewerTest` a nový `ItemsFormPriceTest` —
  dopočet v nápovědě, data beze změny, bez skupiny, mezera, neplátce.
- Kontraktní testy, kterých se nové tabulky dotknou (původ záznamu,
  schéma, pravidla modulů).

## Hotovo když

- [x] cílené PHPUnit (`--filter 'VatGroup|ItemPrice|ItemDocument|ItemsForm|ItemsViewer|VatRateResolver'`)
      a na konci celá sada
- [x] `ds-upgrade` na zdroji dat s třídou `free` založí čtyři základní
      skupiny, druhý běh nic nemění (`060z-b`, `8yft-3`)
- [x] vlastní skupina Knihy se dvěma řádky (`cz-311` do 31. 12. 2023,
      `cz-124` od 1. 1. 2024), překryv odmítnutý, základní skupina jen ke
      čtení — ověřeno controllery formuláře a vieweru v procesu, ne
      v prohlížeči
- [x] položka s cenou 35,00 s DPH a sníženou sazbou ukáže dopočtenou cenu
      bez DPH (31,25); po uložení je cena bez DPH v databázi prázdná —
      ověřeno stejně
- [x] zdroj dat neplátce nová pole ani číselník neukazuje (`060z-b`)
- [x] doklady se nezměnily — kód `docs.*` ani `DocRowDefaults` se
      nedotkl, řádek s položkou ve skupině dostane kód DPH jako dřív
- [x] dokumentace a nápověda aktualizované, **Stav** a index tasků
- [ ] ruční proklik v prohlížeči (člověk): formulář skupiny se
      sub-tabulkou, sekce Cena položky s nápovědami a upozorněním

## Známé omezení do třetího tasku

Výměnný formát položek nová pole nezná: vývoz datové sady je vynechá
a import položky je nenaplní. Existující hodnoty import nesmí smazat —
applier je v payloadu nemá, takže na ně nesahá; ověřit testem.
