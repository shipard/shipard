# Task: Převod — krok Osoby (#185 D92–D94)

**Stav:** hotovo — 2026-12-03: původ jen při založení (D92), kolize klíčů mezi mapami (D93), párování přes položky mapy, původ u bankovních účtů osob, krok a oblast Osoby (D94); ověřeno na `54dw-o…` (Výsledek ověření). #185 D92–D94

**Issue:** #185 (D70, D71, D79, D92–D94; komentář „Krok Osoby — rozhodnutí D92–D94“)

**Cíl:** Převod dostane krok **Osoby** — partnery zdroje s adresami
a bankovními účty, týmž převodem osoby jako vlastní firma (D78). Předtím
tři přípravné věci, bez kterých by oblast osob nebyla spolehlivá:

- původ se zapisuje jen při založení záznamu (D92),
- stejný klíč ve dvou mapách nad jednou tabulkou je chyba obnovy (D93),
- párování cíle podle původu přes tabulku položek mapy (velké mapy).

Konektor starého Shipardu doplní souběžný privátní task
`shipard_old_import:tasks/connector-persons.md` (mapa osob, bankovní účty
v převodu osoby).

## Před implementací přečti

- issue #185: D70, D71, D78, D79, D86, D91–D94 a komentáře k etapě 3
- `docs/table-definitions.md` § 9 (původ záznamu)
- `docs/import-converter.md` § 2, § 5, § 6a (plán, oblasti, závislé
  záznamy, plán převodu oblasti, párování)
- `docs/exchange-format-persons.md` § 13 (Lineage)
- tabulky: `modules/base/persons/tables/base_persons_persons.md`,
  `base_persons_addresses.md`, `base_persons_bank_accounts.md`
- `tasks/import-own-person-vat.md` (vzor oblasti nad osobami a sloupců
  původu u adres)
- kód:
  - `modules/core/exchange/src/Person/PersonApplier.php` (`writeLineage()`)
    a ostatní zapisovatelé původu: `Document/DocumentApplier.php`,
    `Item/ItemApplier.php`, `modules/base/registry/src/RegistryApplier.php`,
    `modules/core/mail/src/Sent/SentMessageImportService.php`
  - imports.core `Maps/MapRefresher.php`, `Areas/AreaDiffReader.php`
    (`read()`, `lineageRows()`, `childRows()`), `config/conversionPlan.jsonc`
  - `modules/base/persons/src/PersonBankAccountDocument.php`
  - `tests/Unit/Core/Database/RecordLineageContractTest.php`

## Rozhodnutí k designu (potvrzená 2026-12-03, #185)

- **D92** — původ se zapisuje jen při založení záznamu; aktualizace ho
  nemění. Platí pro všechny zapisovatele původu.
- **D93** — stejný klíč ve dvou mapách nad jednou cílovou tabulkou je
  chyba obnovy map; obnova nic nezapíše.
- **D94** — krok Osoby po Účetním rozvrhu (souběžně s Číselníky); oblast
  osob s adresami a bankovními účty; mapa bez vlastní firmy a robotů;
  „založit“ pro osoby použité v převáděném období, ostatní „nepoužito“
  (co je použití, určuje konektor — u starého Shipardu osoba v hlavičce,
  na řádku nebo v účetním deníku hotového dokladu v období);
  neplatný kód osoby = blokovaná položka.

## Upřesnění pro implementaci

### U1 — Původ jen při založení (D92)

- **`PersonApplier`:** `writeLineage()` jen tehdy, když apply osobu
  **založilo** (rozhodnutí hlavičky „vytvořit“). Aktualizace existující
  osoby — `useExisting`, shoda podle identifikátoru — původ nemění, ani
  když payload nese `source.kind`.
- **Ostatní zapisovatelé** (`DocumentApplier`, `ItemApplier`,
  `RegistryApplier`, import Odeslané pošty): ověřit, že při aktualizaci
  existujícího záznamu `source_kind` / `source_ref` nepřepisují; kde ano,
  srovnat stejně. Tabulky s jiným významem `source_kind`
  (`RecordLineageContractTest::OTHER_MEANING`) se netýkají.
- **Kontrakt:** `docs/table-definitions.md` § 9 a
  `docs/exchange-format-persons.md` § 13 — „původ se zapisuje při založení
  a pak se nemění“; věta „manuální editace přes UI lineage nepřepisuje“
  se rozšíří na všechny cesty.

### U2 — Kolize klíčů mezi mapami (D93)

- **Celá obnova map** (`MapRefresher`): po načtení hodnot všech map
  konektoru a **před jakýmkoli zápisem** porovná klíče map se stejnou
  cílovou tabulkou. Společný klíč = `\LogicException` se jmény map
  a nejvýš pěti klíči — obnova nic nezapíše (jako porušená pravidla
  `SourceChildrenRules`).
- **Obnova jedné mapy** (`--map`): klíče nové obnovy proti uloženým
  položkám ostatních map se stejnou cílovou tabulkou (i položkám mimo
  snímek — mapa položky nemaže).
- Text chyby pro správce: „Konektor dodal hodnotu <klíč> do map A i B nad
  stejnou tabulkou — to je chyba konektoru.“

### U3 — Párování přes tabulku položek mapy

`AreaDiffReader::read()` a `lineageRows()` dnes posílají klíče všech
položek mapy do dotazu jako seznam (`IN (…)`). Nově poddotaz nad
`imports_core_map_entries` (`source_ref IN (SELECT source_key … WHERE
map = %i)`) — stejný výsledek, bez dlouhého seznamu. `lineageRows()`
počítá v SQL (`COUNT(*)`), ne v PHP. Pravidla D79 a D91 (jen řádky bez
schváleného „založit“) beze změny.

### U4 — Původ u bankovních účtů osob

`base_persons_bank_accounts` dostane dvojici původu podle kontraktu
(jako adresy v 3c-2): `source_kind` (`enumString(40)`, cfgItem
`core.system.sourceKinds`), `source_ref` (`varchar(60)`), obojí nullable,
`system`, skupina `lineage`, index `idx_source`; tabulka do `WITH_LINEAGE`;
`.md` tabulky.

### U5 — Krok a oblast Osoby (D94)

`config/conversionPlan.jsonc`:

- **Krok `persons`** — „Osoby“ / „Persons“, `order: 40`,
  `requires: ["chart"]`.
- **Oblast `persons`** — „Osoby“ / „Persons“, `table:
  base_persons_persons`, `children`: adresy (`base_persons_addresses`,
  `person`) a bankovní účty (`base_persons_bank_accounts`, `person`),
  `requiresModules: ["base.persons"]`. Není volitelná.
- **Oblast `ownPerson`** dostane bankovní účty jako druhou závislou
  tabulku — převod osoby je jeden a dodává obojí.

Převést nepotřebuje zvláštní kód (vzor vlastní firmy). Ověřit testem:

- partner s neplatným IČO / DIČ / PSČ se uloží s varováním dokumentu
  (`PersonValues` — chyba jen u vlastní firmy),
- bankovní účet vzniká cestou `PersonBankAccountDocument` s původem pod
  osobou V pořádku,
- osoba, jejíž kód drží vlastní firma nebo ručně založená osoba =
  konflikt `keyTaken`,
- mapa osob a mapa vlastní firmy nad toutéž tabulkou: každá oblast vidí
  jen své řádky (D79), společný klíč = chyba obnovy (D93).

### U6 — Zobrazení, dokumentace, nápověda

- Tab Kroky a detail oblasti beze změny (plán převodu ukazuje nejvýš
  20 položek na skupinu).
- `docs/import-converter.md`: plán (krok Osoby), D93 v § 5, párování přes
  tabulku položek v § 6a; README doplňku.
- **Nápověda** `help/import-dat/kroky-a-oblasti.md`: krok Osoby — co se
  převádí, návrh podle použití v období, hromadné schválení návrhů,
  blokovaný kód osoby. Pak `python3 scripts/help-index.py`.

## Mimo rozsah

- kontaktní osoby partnerů
- odkaz z jedné mapy do druhé (správce daně u registrace DPH, účet
  v účetnictví u bankovních účtů, osoby na dokladech) — příprava dokladů
- náhradní kód osoby (podle praxe)

## Kroky (commit strategie)

1. Původ jen při založení (U1) + testy appliérů.
2. Kolize klíčů mezi mapami (U2) a párování přes tabulku položek (U3)
   + testy.
3. Původ u bankovních účtů osob (U4) + test kontraktu.
4. Krok a oblast Osoby, bankovní účty u vlastní firmy, testovací konektor
   (U5) + integrační testy.
5. Dokumentace a nápověda (U6), `python3 scripts/tasks-index.py`, stav
   tasku.

## Testy

**Unit:**

- `PersonApplier`: aktualizace existující osoby s `source.kind` původ
  nemění, založení ho zapíše; totéž u ostatních appliérů, kde se kód mění,
- kolize klíčů: dvě mapy nad stejnou tabulkou se společným klíčem
  (celá obnova i `--map`), dvě mapy nad různými tabulkami se stejným
  klíčem jsou v pořádku,
- `RecordLineageContractTest` s bankovními účty osob.

**Integrační** (zdroj dat `free` v režimu převodu, testovací konektor
s mapou osob vedle mapy vlastní firmy):

- **Osoby:** Převést založí schválené osoby s adresami a bankovními účty
  a původem; druhý běh nic; změněný bankovní účet ve zdroji = aktualizace
  závislého řádku; zmizelý = nález `childGone`,
- **D79 + D93:** oblast osob nevidí vlastní firmu; konektor se společným
  klíčem v obou mapách = chyba obnovy, mapy beze změny,
- **D92 přes převod:** osoba převedená převodem a aktualizovaná výměnným
  formátem s jiným `source.kind` zůstane oblasti osob (plán bez změn),
- **párování přes tabulku položek:** stejný plán převodu jako dřív nad
  stávajícími testy oblastí,
- **Začít znovu:** osoby, adresy a bankovní účty se postaví znovu.

## Ověření na dev serveru

Dělá člověk se zdrojem `54dw-o…` (`realCopy`), po privátním tasku:

1. `ds-upgrade`, Obnovit mapy.
2. Krok Osoby se otevře (krok Účetní rozvrh je hotový); mapa osob bez
   vlastní firmy a robota, návrhy „založit“ u osob použitých od
   1. 1. 2025.
3. Hromadně schválit návrhy, Převést → osoby s adresami a bankovními účty,
   Hotovo.
4. Vlastní firma dostane při Převést znovu své bankovní účty.

## Hotovo když

- [x] původ se zapisuje jen při založení (všichni zapisovatelé, kontrakt)
- [x] kolize klíčů mezi mapami je chyba obnovy
- [x] párování přes tabulku položek mapy
- [x] bankovní účty osob nesou původ
- [x] krok Osoby s oblastí osob, adresami a bankovními účty; vlastní firma
  s bankovními účty
- [x] testy prochází, dokumentace, nápověda a hlavička tasku aktualizované
- [x] ověření na dev serveru (člověk)

## Upřesnění při implementaci

- **D92 — výjimka.** Původ přepisuje jen přegenerování konceptu
  (`applyOptions.replaceConcept`): doklad v místě nahrazuje ten, kdo ho
  vygeneroval, a `source_ref` bere z payloadu. Ostatní zapisovatelé
  (osoby, položky) původ při aktualizaci nechávají.
- **D93 — co se porovnává.** Celá obnova map porovnává hodnoty, které
  konektor právě dodal. Obnova jedné mapy (`--map`) porovnává její nové
  hodnoty s uloženými položkami ostatních map nad toutéž tabulkou — i s těmi,
  které ve zdroji už nejsou (`present = 0`), protože řádek cíle s jejich
  původem dál existuje.
- **U3 — poddotaz i u závislých záznamů.** Výběr nadřazených řádků pro
  závislé tabulky jde stejným poddotazem nad položkami mapy; klíče
  schválených „založit“ zůstávají seznamem (jsou z paměti, ne z tabulky).
- **Bankovní účet v kanonickém tvaru.** Konektor dodává číslo účtu a IBAN
  tak, jak je uloží adresář (IBAN v `iban`, tuzemské číslo v
  `account_number` — tvar dá `PersonValues::normalizeBankAccount()`). Hodnota, kterou uložení převede jinam, se při dalším
  Převést liší od zdroje a oblast se nevyrovná (`convert.unsettled`).
- **Kód osoby delší než 10 znaků** je `createBlocked` — sloupec kódu víc
  neunese a náhradní kód převod nevymýšlí.

## Výsledek ověření (2026-12-03)

Člověk na `54dw-o…` (obnova map, schválení návrhů, Převést), kontrola
čtením; agregovaně, bez názvů a osobních údajů.

- **Mapa osob:** 21 položek (bez vlastní firmy a robota) — 11 „založit“
  (návrh podle použití, schválené), 10 „nepoužito“, žádná blokovaná;
  vlastní firma v mapě osob není, kolize klíčů žádná.
- **Osoby:** 11 založených s původem (10 Firma, 1 Člověk) + vlastní firma.
  Adresy 13 (12 sídel, 1 provozovna) — přesně adresy převedených osob ve
  zdroji.
- **Bankovní účty:** 25 s původem `ba-<ndx>` — 24 u partnerů, 1 u vlastní
  firmy; nadřazená osoba vždy odpovídá zdroji. 17 tuzemských, 5 tuzemských
  IBAN s dopočteným číslem účtu, 3 zahraniční IBAN; měna prázdná.
- **Oblasti:** všech 10 zamčených, 9 převedených (střediska se
  nepřevádějí), bez nálezů. `import-convert --dry-run`: ve všech oblastech
  nic k zápisu — hodnoty jsou kanonické.
