# Task: Převod dat — opravy po prokliku rozhodování (#225 D19–D22)

**Stav:** hotovo — 2026-12-30, všech 5 kroků (U1 + U2 konflikt a nálezy oblasti mají vždy tlačítko a nový stav Nejde převést, U3 Schválit návrhy řekne o ztracených pravidlech účtování, U4 texty jmenují, co se rozhoduje, U5 Nepřevádět upozorní na použitou hodnotu, U6 dokumentace a nápověda); ověřeno testy nad testovacím konektorem, ruční průchod na zdroji dat `8sxn-s…` po `ds-upgrade` zbývá (odchylky a otevřený bod v „Průběh a odchylky od zadání“)

**Issue:** #225 (D11, D12, D16, D18, D19–D22), #185 (D91, D103)

**Cíl:** Na stránce Převod dat nikdy nezůstane rozpracovaná oblast bez
tlačítka. Po tomto tasku:

- konflikt kódu je na stránce vidět a jde vyřešit, i když má oblast ještě
  jiný nález;
- oblast, které zbývají jen nálezy, řekne, co nejde převést a proč, a vede
  na ně;
- Schválit návrhy předem řekne, že se ztratí pravidla účtování druhů;
- Nepřevádět předem řekne, že hodnotu něco používá;
- texty říkají účty, druhy a položky místo „položky mapy“.

**Zjištěno** ručním průchodem na zdroji dat `8sxn-s…` 30. 12. 2026. Vše
ostatní z `tasks/import-decisions-ui.md` sedí.

## Před implementací přečti

- `tasks/import-decisions-ui.md` včetně průběhu a odchylek
- `docs/import-converter.md` § 5, § 6, § 6a, § 7
- kód `modules/imports/core/src/`: `Areas/AreaState.php`, `AreaStatus.php`,
  `AreaDiff.php`, `AreaDiffGroup.php`, `ConvertTelling.php`,
  `AreaAdvice.php`, `NextStep.php`, `Ui/ConversionPage.php`,
  `Ui/Page/PageActions.php`, `StepCards.php`, `Ui/AreasViewer.php`
  (`planContent()`), `Ui/AreaTelling.php`, `Ui/MapEntriesViewer.php`,
  `Actions/ApproveProposedAction.php`, `ResolveConflictAction.php`

## Rozhodnutí k designu (potvrzená 2026-12-30, #225)

- ✓ **D19** Konflikt i ostatní nálezy oblasti ukazuje stránka Převod dat
  vždy a s tlačítkem; nejen když je konflikt jediným nálezem.
- ✓ **D20** Potvrzení Schválit návrhy řekne, kolik druhů přijde
  o pravidla účtování. Návrh sám (D18) zůstává.
- ✓ **D21** Texty podle mockupu tam, kde dnešní znění zní povinně nebo
  mluví o „mapě“ a „zmapování“ (U4).

- ✓ **D22** Nepřevádět u hodnoty, kterou převáděná data používají, se
  zeptá a řekne, kdo ji používá a co se s ním stane.

## Upřesnění pro implementaci

### U1 — Konflikt vedle jiného nálezu (D19)

`AreaStatus::conflictsToResolve()` a stav `conflict` platí jen při
`onlyConflicts()`. Průchod: jedna položka měla konflikt kódu, druhá odkaz
na jednotku, která se nepřevádí. Oblast proto zůstala `toConvert` bez
jediného zápisu. Rada byla Převést, ta ale bez zápisů dostupná není
(`ConvertAreaAction::available()`), a řádek neměl žádné tlačítko.

- Konflikty položek mapy se počítají bez ohledu na ostatní nálezy.
  Konflikt parametru oblasti `settings` se dál nepočítá.
- Převést nemá co zapsat → hlavní tlačítko **Vyřešit konflikt (N)**.
- Převést má co zapsat → hlavní zůstává Převést / Převést změny a konflikt
  je **vedlejší** tlačítko. Má přednost před Ukázat rozdíly; ty zůstanou
  v menu. Platí i před prvním Převést, kdy konflikt mají dvě položky
  téhož běhu.
- Štítek Konflikt (N) má oblast, které zbývají jen nálezy a aspoň jeden je
  konflikt. Je-li co zapsat, řekne konflikty věta v řádku.

### U2 — Oblast, které zbývají nálezy (D19)

Totéž platí pro `blocked`, `unresolved`, `childUnresolved` a `childGone`:
Převést je nevyřeší, a přesto je oblast „K převedení“.

- Odemčená oblast bez zápisů, bez konfliktu a s jiným nálezem má vlastní
  stav a radu (obdoba `conflict` / `ResolveConflicts`), štítek
  **Nejde převést (N)** a hlavní tlačítko **Ukázat, co nejde převést (N)**.
  Otevře plán převodu v detailu oblasti (`AreaTelling::PLAN_TAB`) jako
  Ukázat rozdíly.
- Zbývá-li konflikt i jiný nález, je hlavní Vyřešit konflikt a vedlejší
  Ukázat, co nejde převést.
- Řádek oblasti řekne důvod. Jeden nález: „1 položka nejde převést: {název}
  — {důvod}.“ Víc: „{N} položek nejde převést.“ Důvod dává
  `ConvertTelling`, žádná druhá sada textů. Osoby se nejmenují, u oblasti
  s osobními údaji jen počet a důvod.
- Důvod odkazu jmenuje **popisek** odkazované položky, ne klíč: „jednotka
  Stránka se nepřevádí“, ne „_2 se podle mapy … nepřevádí“. Bez popisku
  klíč.
- V plánu převodu vede řádek nálezu na položku mapy (`_action` druhu
  `open_detail`), kde jde vybrat jiný cíl nebo Nepřevádět. U odkazu na
  nepřevedenou hodnotu text řekne i druhou cestu: rozhodnout jinak
  odkazovanou hodnotu; je-li její oblast hotová, nejdřív ji odemknout.
- Hotová oblast s nálezem: hlavní tlačítko Odemknout, stejně jako u
  konfliktu.
- `childGone` není rozhodnutí člověka v mapě. Zjisti, jak se dnes řeší,
  a řekni to v textu nálezu. Když cesta k Hotovo nevede, zapiš to do
  odchylek a nech na rozhodnutí; pravidla zámku tady neměň.
- **Další krok** a karta kroku radí totéž co řádek (`NextStep`,
  `StepCards::adviceText()`). Text nesmí radit Převést, když není co zapsat.

**Pravidlo k otestování:** odemčená oblast otevřeného kroku, která není
hotová, má pro uživatele s právy vždy hlavní tlačítko. Výjimka je běžící
úloha. Test projde všechny stavy × nálezy × zápisy jako tabulku, ne jen
nalezený případ.

### U3 — Ztracená pravidla účtování (D20)

Ve způsobu „výchozí Shipardu“ se typy a dvojice typ × skupina navrhují na
obecné druhy (`sameType`, D18). Založený druh by nesl vlastní pravidla
účtování (`create_children`), zmapovaný je nemá. Na `8sxn-s…` jde o 14 z 19
použitých druhů a dnes to nikde nestojí.

- Potvrzení Schválit návrhy přidá za rozpis větu, kolik navržených
  „zmapovat“ má neprázdné `create_children`. Počítají se jen nabízené
  položky, které se právě schválí.
- Větu nese plán u oblasti (ICU s `{count}`, vzor `warnMerge`); doplněk
  o účtování neví. Oblast bez věty nic neříká. Dnes ji má jen `itemKinds`:

  > U {count} druhů se nepřevedou jejich pravidla účtování. Zachováš je
  > volbou Ze zdroje v Co chci převést.

  Název volby vezmi z katalogu, jak ho ukazuje průvodce.
- Stejně v akci nad oblastí, mapou i zdrojem.
- Ve způsobu „ze zdroje“ se věta neukáže, návrhy tam zakládají.

### U4 — Texty (D21)

Konkrétní znění je návrh pro češtinu, angličtina významem.

- **K výběru u Účtů:** „Vyber účet, nebo nech na později. Položky se
  převedou i bez něj a účet jim doplníš potom.“ Jen když na položky převod
  nečeká (všechny otevřené mají `need = 1`). S Doklady: „Vyber účet. Doklady
  na něj čekají.“ Větu nese plán oblasti, ostatní oblasti mají obecnou:
  „Shipard k nim návrh nemá. U každé vyber cíl, nebo zvol Nepřevádět.“;
  když převod nečeká, doplní „Nemusíš hned.“
- **Řešení konfliktu:**
  - pod jiným kódem — „Zůstanou oba záznamy. Kód {key} si nechá ten, který
    ho už má.“
  - sloučit — „Nový záznam nevznikne. Co na starý odkazovalo, povede na
    {record}.“
  - nepřevádět — „Záznam v Shipardu nebude.“
- **Další krok a rady** (`next.*`, `advice.*`): místo „položky mapy“
  a „položky bez návrhu“ jmenuj, co se rozhoduje — účty, druhy položek,
  položky, osoby. Jméno dá plán oblasti (tvary pro počet), bez něj obecné
  „hodnoty“. Projdi celou skupinu, ne jen dva texty.
- **Druh osnovy:** tabulka parametru před převodem ukazuje „default“.
  `settingsTable()` má brát `parameterValue()` ve sloupci návrhu i hodnoty.
  Řádek se jmenuje „Druh osnovy“ i před převodem; navrženou hodnotu má za
  dvojtečkou stejně jako rozhodnutou.

### U5 — Nepřevádět použitou hodnotu (D22)

Na `8sxn-s…` šla jednotka použitá u jedné položky a v dokladech označit
Nepřevádět bez upozornění. Položku pak nešlo založit a důvod se ukázal až
po Převést u jiné oblasti. Sloupec **Použito u** (`need_count`) navíc počítá
jen položky map: hodnota, kterou používají jen doklady, tam má 0.

- `SkipEntryAction` dostane potvrzení, když hodnotu používá aspoň jedna
  položka převáděných oblastí (`need_count`), nebo doklady v období
  (`stats`), pokud se oblast záznamů převádí. Jinak zůstává bez potvrzení.
- Text jmenuje hodnotu, počty a následek:

  > Hodnotu {název} používá {položek} položek a {použití}× je v dokladech.
  > Bez ní se nepřevedou. Opravdu nepřevádět?

  Nulová část se vynechá. Kde odkaz smí zůstat prázdný (`emptyReferences`),
  je následek „Převedou se bez ní.“ Co přesně `stats.count` počítá, ověř
  u konektorů a slovo podle toho uprav.
- Totéž řekne volba Nepřevádět v okně konfliktu, větou u volby.
- Návrhy „nepoužito“ a hromadné schválení se nemění.
- Sloupec Použito u neukáže 0 u hodnoty, kterou převáděné doklady používají;
  ukáže i použití v dokladech. Popisek a šířku sloupce uprav podle toho.

### U6 — Dokumentace

- `docs/import-converter.md` § 5–7 (stavy, rady, tlačítka řádku, plán
  oblasti), nápověda `kroky-a-oblasti.md` a `rozhodovani-polozek.md`
  (co dělat, když něco nejde převést), `co-dnes-nejde.md`.
- Háček nebo čárka jako první klávesa v buňce (ť, ď, ň) může zapsat písmeno
  bez znaménka — hledání diakritiku nerozlišuje, chování se nemění. Zmínka
  v `docs/frontend.md` stačí.
- Řádek tasku v `tasks/README.md`, hlavička a odchylky zde.

## Testy

PHPUnit jen s úzkým `--filter`. Integrační testy jen na zdroji dat třídy
`free`.

- **`AreaStateTest`**, **`AreaAdviceTest`**, **`PageActionsTest`**: tabulka
  z U2; konflikt sám, s jiným nálezem, se zápisem; hotová oblast.
- **`ConversionPageTest`**, **`ItemsAreaTest`**: scénář z průchodu — dvě
  položky se stejným kódem a třetí s jednotkou, která se nepřevádí.
  Schválit → Převést → Vyřešit konflikt → Převést změny → Ukázat, co nejde
  převést → Nepřevádět → Hotovo. V každém kroku je hlavní tlačítko.
- **`MapDecisionsTest`**: věta o pravidlech v potvrzení; oblast bez věty
  a způsob „ze zdroje“ beze změny.
- **`MapDecisionsTest`** (Nepřevádět): použitá u položky, jen v dokladech,
  s doklady mimo rozsah, nepoužitá, s prázdným odkazem.
- **`ConvertTelling`**, katalogy: popisek místo klíče, žádné chybějící texty.

Soukromý konektor má dva zastaralé testy (`ItemKindsMapRefreshTest`,
způsob „výchozí Shipardu“): čekají typ bez návrhu, D18 ho navrhuje. Opravují
se v jeho repozitáři zvlášť.

## Kroky (commit strategie)

1. `fix(imports): konflikt a nálezy oblasti mají vždy tlačítko (#225 D19)` — U1, U2.
2. `feat(imports): Schválit návrhy řekne o ztracených pravidlech účtování (#225 D20)` — U3.
3. `fix(imports): srozumitelnější texty rozhodování (#225 D21)` — U4.
4. `feat(imports): Nepřevádět upozorní na použitou hodnotu (#225 D22)` — U5.
5. `docs(imports): opravy po prokliku rozhodování (#225)` — U6, hlavička tasku.

Commit a push dělá člověk.

## Hotovo když

- [ ] Scénář z průchodu projde od Schválit návrhy po Hotovo jen ze stránky
      Převod dat a detailů, na které vede.
- [x] Žádná rozpracovaná oblast nezůstane bez hlavního tlačítka.
- [x] Řádek oblasti řekne, co nejde převést a proč.
- [x] Potvrzení návrhů druhů řekne počet ztracených pravidel.
- [x] Nepřevádět u použité hodnoty řekne, kdo ji používá a co se s ním stane.
- [x] Texty z U4 jsou v katalozích česky i anglicky.
- [x] Zdroje dat potřebují `ds-upgrade` — stojí to v odchylkách.

## Průběh a odchylky od zadání

**Zdroje dat potřebují `ds-upgrade`.** Přibyl stav oblasti a kroku
(`imports.core.areaStates`, `stepStates`), vlastnosti plánu převodu
a texty tří katalogů. Bez `ds-upgrade` stránka Převod dat píše nový stav
kódem a nové texty anglicky.

**Krok 1 (U1, U2).** Invariant je `toConvert` = Převést má co zapsat;
počty drží `AreaStatus` (`conflicts()`, `conflictsToResolve()`,
`stuckFindings()`, `findingsToShow()`), tabulku pravidla hlídá
`AreaButtonInvariantTest`.

- **Vyřešit konflikt počítá jen konflikt kódu** (`keyTaken`) — jediný,
  který akce umí. `keyChanged`, `noValues`, `inputMissing` a konflikty
  parametrů jdou do „Nejde převést“ (rozhodnuto před implementací).
- **Nový stav platí i pro oblast `settings` a způsob výchozí Shipardu.**
  Výchozí data, která plnič doplnit nemůže, mají před konfliktem
  přednost — oblast je „Nejde převést“ a konflikt je vedlejší tlačítko.
- **Důvod odkazu si nechal původní znění** — „{popisek} se podle mapy
  {oblast} nepřevádí“, jen s popiskem místo klíče; druhou cestu říká
  samostatná věta. Nové znění z plánu rozbíjelo nálezy dokladů, které
  větu skládají samy.
- **Věta řádku o tom, co nejde převést, je jen bez zápisů**; má-li
  Převést co zapsat, řádek mluví o změnách a o konfliktech. U oblasti
  s osobními údaji a u odkazu na položku takové oblasti říká jen počet.
- Popisek odkazované hodnoty je i v plánu převodu u odkazu na osobu
  (detail oblasti vidí jen správce); nálezy dokladů popisek nenesou.
- **`childGone` a koš** (doplněno po rozhodnutí, 2026-12-30). Text nálezu
  říká cestu (závislý řádek smazat ve zdroji dat ručně). Plán četl závislé
  řádky bez ohledu na stav, takže u tabulky s košem (pravidla účtování,
  adresy a účty osob) přesun do koše nález neodstranil a cesta k Hotovo
  z aplikace nevedla. Nově **závislý řádek v koši nález není**
  (`AreaDiff::compute()` → `childTrash`, koš tabulky dává
  `AreaDiffReader`); řádek v koši, který zdroj dodává, se páruje dál
  a nezakládá se znovu. Pravidla zámku se nemění.
- Dva testy soukromého konektoru (`ItemKindsMapRefreshTest`) byly
  zastaralé už před taskem — opravují se v jeho repozitáři.

**Krok 2 (U3).** Vlastnost oblasti `warnLostChildren` (Druhy položek).
Věta má proti zadání dva parametry navíc: `{mode}` a `{wizard}` — název
volby a průvodce se berou z katalogu, ne z textu plánu. Volba se proto
jmenuje **Ze starého systému**, jak ji ukazuje průvodce, ne „Ze zdroje“.

**Krok 3 (U4).** Vlastnosti oblasti `entryNoun` a `chooseHint`.

- `entryNoun` dostaly všechny oblasti s mapou, o kterých rozhoduje
  člověk, ne jen Účty, Druhy a Položky.
- **Texty o tom, co nejde převést, a o konfliktech jméno nenesou** —
  shoda slovesa s počtem („3 účty nejdou“ × „14 účtů nejde“) by chtěla
  druhý plurál; říkají „co nejde převést (N)“.
- Oblast `settings` s jedním parametrem se jmenuje po parametru i bez
  přečtených hodnot (jen jméno).
- Názvy tlačítek (Rozhodnout položky) se neměnily — zadání mluví
  o textech `next.*` a `advice.*`.

**Krok 4 (U5).** Pravidlo je `Maps\EntryUsage`.

- **Znění je bez skloňování** — katalog textů akcí neumí ICU: „Hodnotu
  {název} používají jiné převáděné záznamy (3) a doklady (120×). Bez ní
  se nepřevedou. Opravdu nepřevádět?“ Zadání chtělo „používá 3 položek
  a 120× je v dokladech“.
- „Převedou se bez ní“ se řídí **potřebou položky** (`need = 1`), kterou
  už `emptyReferences` započítává — vlastní čtení pravidla není.
- Použití v dokladech se počítá, jen když se převádí oblast záznamů,
  která na oblast odkazuje; konektor ho měří podle hodnoty po řádcích
  nebo dokladech, proto „N×“ bez jednotky.

**Krok 5 (U6).** Specifikace, nápověda (nový stav, Něco nejde převést,
Nepřevádět se ptá, pravidla účtování druhů) a zmínka o háčku a čárce
v `docs/frontend.md`.

**Neověřeno:** scénář z průchodu na skutečných datech. Testy ho stavějí
nad testovacím konektorem (konflikt kódu vedle nevyřešeného odkazu,
stránka i tlačítka); průchod na `8sxn-s…` udělá člověk po `ds-upgrade`.

## Mimo rozsah

- Velikost okna průvodce — pevná je schválně jen výška (D17).
- Převést znovu jen odemčené oblasti — #230.
