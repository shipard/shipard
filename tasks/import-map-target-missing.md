# Task: Převod — schválené „zmapovat“ na cíl, který v datech není (#195 D151–D155)

**Stav:** hotovo — implementace 2026-12-08 (rozhodnutí D151–D155 potvrzená 2026-12-08, #195); ověřeno na dev serveru 2026-12-09 (kap. Výsledek ověření)

**Issue:** #195 (D151–D155), #185 (D34, D67, D68, D72, D84, D86, D91, D102, D103), #196 (předpoklad — hotovo)

**Cíl:** Schválená položka mapy s akcí „zmapovat“ (`map`, `target_ref =
@klíč`), jejíž cíl mezitím z dat zmizel, dnes projde obnovou map, plánem
převodu oblasti i zámkem Hotovo. Chyba se ukáže až v navazující oblasti
jako nevyřešený odkaz (`unresolved.targetMissing`). Po tomto tasku:

- plán převodu oblasti hlásí takovou položku jako **nález** — oblast není
  vyrovnaná a nejde zamknout;
- odemčená oblast s ním je **K rozhodnutí** a rada vede na položky, jejichž
  cíl neexistuje; zamčená oblast radí odemknout;
- obnova map vrátí schválený návrh **„stejný kód“**, jehož cíl zmizel,
  mezi nerozhodnuté a návrh přepočítá;
- viewer položek mapy takové položky označí a umí je vyfiltrovat.

**Předpoklad:** #196 (Přestavět z rozhodnutí / Začít od začátku) je hotové.

**Původ:** na zdroji dat v režimu převodu se po přestavbě ztratila výchozí
osnova, na kterou mířilo 112 hromadně schválených „stejný kód“ v mapě
Účty; oblast Účty prošla zámkem bez nálezu, chyba se ukázala až
u Položek (rozbor v #195).

## Před implementací přečti

- issue #195 (rozbor a komentář „Rozhodnutí D151–D155“), #185: D34, D67,
  D68, D72, D84, D86, D91, D102, D103
- `docs/import-converter.md` § 5 (Obnova map, Návrhy, Rozhodnutí), § 6a
  (Plán převodu oblasti, Stav oblasti a kroku, Hotovo a Odemknout,
  Převést, Výchozí data Shipardu), § 7 (Další krok)
- kód (`modules/imports/core/src/`):
  - `Areas/AreaDiff.php`, `AreaDiffGroup.php`, `AreaDiffItem.php`,
    `AreaDiffReader.php` (dotaz na položky mapy), `AreaState.php`,
    `AreaStatus.php`, `AreaLockRules.php`, `AreaConverter.php`
    (`planFindings()`), `AreaConvertFinding.php`, `ConvertTelling.php`,
    `ValueReferences.php` (`mapped()` — totéž pravidlo pro navazující
    oblasti)
  - `Maps/TargetTables.php` (`exists()`, `refProblem()`, `labels()`),
    `Maps/MapRefresher.php` (`refreshMap()`, `proposal()`),
    `Maps/ProposalRules.php`, `Maps/EntryProposer.php`,
    `Maps/MapStore.php`, `Maps/MapRefreshResult.php`, `RefreshResult.php`
  - `Overview/AreaAdvice.php`, `NextStep.php`, `ConversionState.php`,
    `Ui/AreasViewer.php` (popisky skupin plánu `plan.*`),
    `Ui/MapEntriesViewer.php` (filtry, `targetSpans()`, `detailBadges()`),
    `Ui/Page/StepCards.php`, `Ui/Page/NextStepNotice.php`
  - `Command/ImportRebuildCommand.php` (fáze `maps` a `convert`)
  - jádro: `modules/core/exchange/src/Resolve/ReferenceResolver.php`
    (`findByColumn()` — co je „nalezený“ záznam)
- testy: `tests/Unit/Module/Imports/Core/Areas/AreaDiffTest.php`,
  `AreaStateTest.php`, `AreaLockRulesTest.php`,
  `ConvertTellingFindingsTest.php`, `Maps/ProposalRulesTest.php`,
  `Overview/AreaAdviceTest.php`, `NextStepTest.php`;
  `tests/Integration/Imports/MapRefreshTest.php`, `AreaConverterTest.php`,
  `AreaLocksTest.php`, `ImportUiTest.php`, `RebuildJobTest.php`,
  `StandardModeTest.php`

## Rozhodnutí k designu (potvrzená 2026-12-08, #195)

- ✓ **D151 Nový nález plánu „cíl neexistuje“.** Schválená položka
  s akcí „zmapovat“, jejíž cíl nejde najít (záznam není, nebo není
  jednoznačný), je v `AreaDiff` nová skupina `TargetMissing` mezi nálezy.
  Oblast pak není vyrovnaná a nejde zamknout. Platí ve způsobech „ze
  zdroje“, „ručně“ i „výchozí Shipardu“. Převést, Převést vše
  i přestavba ho uvedou v souhrnu nálezů. Existence cílů se ověří jedním
  dotazem na mapu, ne po položkách.
- ✓ **D152 Stav oblasti a rada.** Odemčená oblast s tímto nálezem je
  **K rozhodnutí** (náprava je změna rozhodnutí, ne Převést) — i v ručním
  způsobu. Zamčená oblast je jako dnes při konfliktu **Zamčeno —
  k převedení** a rada říká „N položek míří na cíl, který neexistuje —
  odemkni oblast a rozhodni je znovu“.
- ✓ **D153 Obnova map vrací schválené „stejný kód“, jehož cíl zmizel.**
  U schválené položky s návrhem `sameCode` obnova zruší schválení
  a návrh přepočítá (typicky na „založit“). Jen u **odemčené** oblasti —
  Hotovo zamyká rozhodnutí. Ruční cíl člověka (`user`) ani schválený
  návrh AI (`ai`) se nemění, zůstanou jako nález.
- ✓ **D154 Viewer položek mapy** ukáže u položky stav „Cíl neexistuje“
  a umí podle něj filtrovat.
- ✓ **D155 Nedělá se** hromadné „Zrušit rozhodnutí“ ani varování
  v dialogu přestavby předem — častý případ řeší D153, po přestavbě to
  oblast ukáže sama (D151).

## Upřesnění pro implementaci

### U1 — Jediné pravidlo „cíl neexistuje“ (D151, D154)

Cíl `@klíč` **existuje**, když v cílové tabulce mapy je **právě jeden**
řádek s tímto přirozeným klíčem mimo koš — přesně pravidlo
`ReferenceResolver::findByColumn()` (archivovaný řádek se počítá jako
nalezený, koš ne; dva řádky = nejednoznačný = neexistuje; porovnání
v collation sloupce klíče). Stejně rozhoduje dnes `TargetTables::refProblem()`
při schválení a `ValueReferences::mapped()` v navazujících oblastech.

Pravidlo napiš **jednou** v `TargetTables`, jako SQL fragment nad tabulkou
položek mapy, aby šlo použít v jednom dotazu na celou mapu:

```php
/**
 * Podmínka „schválené zmapovat, jehož cíl neexistuje“ nad aliasem tabulky
 * položek mapy — poddotaz do cílové tabulky, pravidlo ReferenceResolver.
 * @return array{0: string, 1: list<mixed>} SQL a parametry
 */
public function targetMissingCondition(string $table, string $entryAlias): array;
```

Fragment: `e.state = 'approved' AND e.action = 'map' AND (SELECT COUNT(*)
FROM <cíl> t WHERE t.<klíč> = SUBSTRING(e.target_ref, 2) [AND t.<stav>
<> koš]) <> 1`. Prázdný nebo neplatný `target_ref` (ne `@…`) je také
„neexistuje“. Tabulka bez `exchangeKey` → položky nemá smysl hodnotit
(mapa by neprošla `MapDefinitionRules`) — vrať podmínku „nic“.

Čtou ho: `AreaDiffReader` (U2), `MapRefresher` (U4) a filtr vieweru
(U5). Testem ověř, že fragment a `refProblem()` dávají na týchž datech
stejný výsledek (nalezeno, chybí, koš, archiv, dva řádky).

### U2 — Skupina plánu `TargetMissing` (D151)

- `AreaDiffGroup::TargetMissing = 'targetMissing'` — docblock „Schválené
  „zmapovat“, jehož cíl v cílové tabulce není (nebo není jednoznačný) —
  nález, Převést ho nevyřeší“; patří do `findings()`.
- `AreaDiffReader::read()` přidá do dotazu na položky mapy sloupce
  `target_ref` a příznak `target_missing` z `targetMissingCondition()`
  (pořád **jeden dotaz na položky mapy**).
- `AreaDiff::compute()`: přítomná (`present = 1`) schválená „zmapovat“
  s `target_missing = 1` → položka skupiny `TargetMissing` (klíč, popisek,
  id položky, cíl v textu). Položka mimo snímek nález nedává (nepřevádí
  se). Ostatní logika páruje jen „založit“ — beze změny.
- `AreaConverter::planFindings()` → `AreaConvertFinding::TARGET_MISSING`
  s textem `ConvertTelling::targetMissing()`: „Položka {key} míří na
  {target}, který v cílové tabulce není — rozhodni ji znovu.“
- `AreasViewer`: popisek skupiny `plan.targetMissing` „Cíl neexistuje“
  a text položky (tentýž `ConvertTelling`).

### U3 — Stav oblasti a rada (D152)

`AreaState::of()` dostane počet nálezů `TargetMissing` z `$diff`
(`$diff->count(AreaDiffGroup::TargetMissing)`) a pravidlo **„nejdřív
Převést, pak rozhodovat“** (vzor způsobu výchozí Shipardu):

| Způsob | Odemčená, nález > 0 | Zamčená, nález > 0 |
|---|---|---|
| ze zdroje | `ToDecide`, ale až když oblast nemá operace a výchozí data / `ensure` jsou doplněné (`!$filled` nebo operace → `ToConvert`) | `LockedToConvert` (beze změny — není vyrovnaná) |
| výchozí Shipardu | `ToDecide` až po doplnění výchozích dat (`!$filled → ToConvert` zůstává první) | `LockedToConvert` (beze změny) |
| ručně | `ToDecide` | **`LockedToConvert`** (dnes vždy `Done` — nově jen bez nálezu) |

Důvod pořadí: cíl, který založí Převést (systémové účty přes `ensure`,
výchozí data plničem), nesmí před Převést vypadat jako chybějící
rozhodnutí.

`AreaLockRules` se nemění — oblast mimo `Ready` zamknout nejde.

**Rada (`AreaAdvice`):** nový případ `TargetMissing` (a `NextStep::TargetMissing`)
má přednost před `Decide` / `Convert`, když `TargetMissing > 0`
a oblast je `ToDecide` nebo `LockedToConvert`:

- odemčená: „{area}: {count} položek míří na cíl, který neexistuje —
  rozhodni je znovu“, akce otevře položky mapy s filtrem `targetMissing`
  (U5);
- zamčená: „{area}: {count} položek míří na cíl, který neexistuje —
  odemkni oblast a rozhodni je znovu“, akce Odemknout (když odemknout
  jde, jinak bez akce s vysvětlením jako dnes u Odemknout).

`AreaAdvice::of()` k tomu potřebuje počet z `AreaStatus` — přidej
parametr (`int $targetMissing = 0`), volající (`StepCards`, `AreaFocus`,
`ConversionState`) ho předají. Texty `advice.targetMissing*`,
`next.targetMissing*` v `pageTexts.jsonc`.

Filtr „K rozhodnutí“ (`PendingEntries`) se **nemění** — schválená
položka s chybějícím cílem není nerozhodnutá; vede k ní filtr z U5.

### U4 — Obnova map vrací schválené „stejný kód“ (D153)

V `MapRefresher::refreshMap()`:

1. Před smyčkou přes hodnoty zjisti **jedním dotazem** id položek mapy,
   které jsou schválené `map` s `proposed_by = 'sameCode'` a splňují
   `targetMissingCondition()` (nová čtecí metoda `MapStore`, podmínku
   dává `TargetTables`).
2. Položka z této sady se bere jako **nerozhodnutá**: dostane nový návrh
   `proposal()` (sloupce `Proposal::columns()` vynulují `approved_by`
   a `approved_at`). Čisté pravidlo patří do `ProposalRules`, např.
   `isStaleSameCode(array $entry, bool $targetMissing): bool`, a
   `isDecided()` ho respektuje přes volajícího — `ProposalRules` zůstává
   jediné místo, které říká, co je rozhodnutí člověka.
3. **Kdy obnova nevrací nic** (sada je prázdná):
   - oblast mapy je **zamčená** (D153);
   - oblast je ve způsobu **výchozí Shipardu** — „stejný kód“ tam míří
     na výchozí data, která Převést doplní znovu; chybějící cíl ukáže
     nález D151;
   - mapa oblasti s `decisions: firstYear` (rozhodnutí odvozená, „stejný
     kód“ tam nevzniká);
   - **fáze `maps` přestavby** (`ImportRebuildCommand`): po resetu ještě
     nejsou výchozí data ani systémové účty, které založí až fáze
     `convert`. Obnova dostane volbu (např. `revertStaleSameCode: false`);
     výchozí je `true` pro obnovu z aplikace, Úvodní nastavení
     a `import-maps-refresh`.
4. Počet vrácených položek nese `MapRefreshResult` / `RefreshResult`
   (`revertedSameCode`) a souhrn obnovy ho řekne: „{count} schválených
   „stejný kód“ se vrátilo k rozhodnutí — cíl v datech není.“

Ruční cíl (`user`), návrh AI (`ai`) a `firstYear` se nikdy nevracejí.

### U5 — Viewer položek mapy (D154)

- Filtr `targetMissing` „Cíl neexistuje“ (ano / ne) v `getFilters()`;
  `selectRows()` ho poskládá z `targetMissingCondition()` pro **každou
  cílovou tabulku** map ve výběru (OR přes `m.target_table`). Seznam
  cílových tabulek jedním dotazem na mapy.
- Řádek seznamu: cíl už dnes červeně, když ho `labels()` nenajde
  (`targetSpans()`) — beze změny; doplň stav „Cíl neexistuje“ do sloupce
  stavu u schválené „zmapovat“ bez popisku cíle (bez dalšího dotazu —
  informace z `withTargetLabels()`). Nejednoznačný cíl `labels()` najde,
  ale pravidlo U1 ho hlásí — pro řádek stačí popisek; filtr a detail
  jdou podle U1.
- Detail položky: odznak „Cíl neexistuje“ (`detailBadges()`, styl
  `danger`) podle U1.
- Texty `filter.targetMissing`, `badge.targetMissing`,
  `state.targetMissing` v `viewerLabels.jsonc`.

### U6 — Dokumentace a nápověda

- `docs/import-converter.md`: § 5 (obnova vrací „stejný kód“ s chybějícím
  cílem — kdy ano, kdy ne, D153), § 6a (skupina `TargetMissing` v plánu
  oblasti, tabulka stavů z U3, rada, Hotovo), § 7 (Další krok
  `TargetMissing`); odkaz na #195 v úvodu.
- `modules/imports/core/README.md` (nové metody, skupina, testy).
- Nápověda `help/import-dat/kroky-a-oblasti.md` (stav K rozhodnutí kvůli
  cíli, který neexistuje; filtr ve viewer položek) a
  `help/import-dat/prestavet-z-rozhodnuti.md` (po přestavbě může oblast
  hlásit cíle, které neexistují — co s tím); `scripts/help-index.py`.
- Řádek tasku v `tasks/README.md` (sekce Import z jiných systémů).

## Testy

PHPUnit jen s úzkým `--filter`. Integrační testy jen na zdroji dat
`free` (`SHIPARD_INTEGRATION_DS_PATH`).

- **`AreaDiffTest`**: schválené „zmapovat“ s `target_missing` →
  `TargetMissing`, `isSettled()` false, `findings()` ho počítá; položka
  mimo snímek ne; „založit“ beze změny.
- **`AreaStateTest`**: tabulka U3 — všechny tři způsoby, odemčená
  i zamčená; „nejdřív Převést“ (operace nebo nedoplněná výchozí data →
  `ToConvert`); ruční zamčená bez nálezu dál `Done`.
- **`AreaAdviceTest`** / **`NextStepTest`**: rada `TargetMissing` má
  přednost, odemčená × zamčená.
- **`ProposalRulesTest`**: `isStaleSameCode()` — jen schválené `map`
  od `sameCode` s chybějícím cílem; `user`, `ai`, `firstYear`, „založit“,
  návrh ne.
- **`ConvertTellingFindingsTest`**: text nálezu.
- **Integrační `TargetTables`** (nový test nebo v `MapDecisionsTest`):
  `targetMissingCondition()` = `refProblem()` na týchž datech (nalezeno,
  chybí, koš, archiv, dva řádky, prázdný / neplatný `target_ref`).
- **Integrační `MapRefreshTest`**: smazaný cíl schváleného „stejný kód“
  → obnova vrátí položku na návrh („založit“, když konektor dá hodnoty),
  `revertedSameCode = 1`; zamčená oblast, způsob výchozí Shipardu, ruční
  cíl a volba `revertStaleSameCode: false` nic nevracejí; druhá obnova
  nic nezapíše.
- **Integrační `AreaLocksTest`** / **`AreaConverterTest`**: oblast
  s nálezem nejde zamknout; Převést ho uvede v souhrnu a oblast nevrací.
- **Integrační `RebuildJobTest`**: scénář #195 — schválené „stejný kód“
  na řádek, který po resetu nevznikne; po přestavbě má oblast nález
  `TargetMissing`, stav `LockedToConvert`, schválení zůstalo (fáze `maps`
  nevracela); po Odemknout a obnově map je položka vrácená na návrh.
- **`StandardModeTest`**: přestavba ve způsobu výchozí Shipardu
  se schváleným „stejný kód“ na výchozí data — po doběhnutí bez nálezu
  a se schválením (výchozí data plnič založil znovu).
- **`ImportUiTest`**: filtr `targetMissing` ve vieweru položek (dvě
  mapy s různými cílovými tabulkami), odznak v detailu.

## Kroky (commit strategie)

1. `feat(imports): nález plánu „cíl neexistuje“ (#195 D151, D152)` —
   U1, U2, U3, testy.
2. `feat(imports): obnova map vrací „stejný kód“ bez cíle (#195 D153)` —
   U4, testy.
3. `feat(imports): filtr a odznak „Cíl neexistuje“ v položkách map (#195
   D154)` — U5, testy.
4. `docs(imports): cíl neexistuje v převodu, nápověda (#195)` — U6,
   hlavička tasku, `tasks-index.py --check`, `help-index.py --check`,
   `check-sensitive.py`.

Commit a push dělá člověk.

## Hotovo když

- [x] Schválené „zmapovat“ na cíl, který není, je nález plánu oblasti
      ve všech třech způsobech s mapou; oblast s ním nejde zamknout
      a Převést ho uvede v souhrnu.
- [x] Stavy podle tabulky U3, rada a Další krok `TargetMissing` vedou
      na filtr položek, resp. na Odemknout.
- [x] Obnova map vrací schválené „stejný kód“ s chybějícím cílem jen
      v odemčené oblasti mimo výchozí Shipardu a mimo fázi `maps`
      přestavby; počet je v souhrnu obnovy.
- [x] Viewer položek mapy filtruje „Cíl neexistuje“, detail má odznak.
- [x] Pravidlo existence cíle je v kódu jednou (`TargetTables`)
      a shoduje se s `refProblem()`.
- [x] Testy výše zelené (úzké filtry), `tasks-index.py --check`,
      `help-index.py --check`, `check-sensitive.py` projdou.
- [x] Docs a nápověda odpovídají kódu; hlavička tasku aktualizovaná.

## Pasti

- **Výchozí data a systémové účty vznikají až Převést.** Bez pravidla
  „nejdřív Převést, pak rozhodovat“ (U3) a bez výjimek U4 by přestavba
  ve fázi `maps` zahodila schválení, která fáze `convert` vzápětí zase
  potřebuje, a oblast by po resetu chybně hlásila K rozhodnutí.
- **Jedno pravidlo existence.** Nezaváděj druhé hledání vedle
  `ReferenceResolver` — koš ne, archiv ano, dva řádky = nejednoznačné.
  Po změně musí položka, kterou schválení odmítlo (`approve.targetMissing`),
  dávat tentýž výsledek i v plánu.
- **Výkon:** mapa osob má tisíce položek — poddotaz v jednom dotazu na
  mapu (`AreaDiffReader`, `MapRefresher`, filtr vieweru), nikdy
  `refProblem()` po položkách.
- **`present = 0`** — položka mimo snímek se nepřevádí, nález nedává
  a obnova ji nevrací (obnova položky mimo snímek nepřepočítává).
- **Navazující oblasti** dál hlásí `unresolved.targetMissing` přes
  `ValueReferences` — to je správně (odkaz opravdu nejde vyřešit),
  neodstraňuj ho; nově to první ukáže oblast mapy sama.
- **Zamčená oblast se nemění** — ani obnovou (D153), ani jinak; mění se
  jen její stav a rada.
- **Ruční způsob:** dnes je zamčená ruční oblast vždy `Done` — nově
  `LockedToConvert` jen s nálezem. Zkontroluj karty kroků a „Další krok“,
  ať pro ni nenabízejí Převést (rada `TargetMissing` má přednost).
- Testy nikdy nad sdíleným zdrojem dat s reálnými daty.

## Výsledek ověření (2026-12-09)

Ověřeno na dev serveru na zdroji dat v režimu převodu (reálná kopie,
převod ze starého Shipardu — tentýž zdroj, na kterém vznikl #195):
ruční proklikání správcem a kontrola dat čtením. Cíle „stejného kódu“
vznikly ručně založenými účty v rozvrhu (po Začít od začátku byl cíl
prázdný).

- **Příprava:** dva ručně založené účty → Obnovit mapy dala oběma
  položkám mapy Účty návrh „stejný kód“; po schválení a Převést byla
  oblast Připraveno.
- **Odemčená oblast (D151–D154):** po přečíslování jednoho ručního účtu
  je oblast K rozhodnutí, rada i Další krok říkají „1 položka míří na
  cíl, který neexistuje“, Hotovo se nenabízí, náhled oblasti má skupinu
  Cíl neexistuje; akce rady otevře položky s filtrem Cíl neexistuje
  (jen ta položka, cíl červeně, stav i odznak v detailu). Obnovit mapy
  ji vrátila na návrh „založit“ (souhrn obnovy to řekl), druhá schválená
  položka s existujícím cílem zůstala schválená; po schválení a Převést
  zase Připraveno.
- **Scénář #195 přes přestavbu (zamčená oblast):** oblast Hotovo →
  Přestavět z rozhodnutí smazala druhý ruční účet. Výsledek úlohy hlásí
  u oblasti Účty 1 nález (varování „the conversion has findings“),
  oblast je Zamčeno — k převedení s radou odemknout, položka zůstala
  schválená (fáze `maps` přestavby nic nevracela). Po Odemknout
  a Obnovit mapy se vrátila na „založit“; Převést a Hotovo prošly.
- **Data po ověření:** obě položky schválené „založit“, jejich účty
  s původem z převodu, žádné schválené „zmapovat“ na chybějící cíl,
  oblast Účty převedená a zamčená bez nálezů.

Nález z ověření mimo rozsah tasku: Obnovit mapy běží synchronně bez
viditelného průběhu a souhrn po zmizení toastu nikde nezůstane → #198.
