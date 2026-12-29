# Task: Převod — rozhodování se záložkami a srozumitelnější Převod dat (#225 D10, D11, D13, D16–D18)

**Stav:** hotovo — 2026-12-29, všech 8 kroků (U1 záložky vieweru nad seznamem s počty, U8 psaní do výběru v buňce, U2 položky map se záložkami, U3 Schválit návrhy, U4 upozornění na sloučené účty, U5 návrh druhu položky podle typu, U6 + U6a + U7 Převod dat říká, co se změní, U9 dokumentace a nápověda rozdělená na tři stránky); ověřeno testy nad testovacím konektorem a v prohlížeči nad podvrženými odpověďmi, ruční průchod modelovým převodem zatím neproběhl (odchylky od zadání v „Průběh a odchylky“); staví na `tasks/import-scope-fixes.md`

**Issue:** #225 (D10, D11, D13, D16–D18), #185 (D91, D97, D98), #153

**Cíl:** Kdo převádí poprvé, pozná na každé obrazovce, co má udělat a co
může nechat být. Po tomto tasku:

- položky map mají záložky podle stavu s počty;
- návrhy se schvalují jedním tlačítkem z Převodu dat i ze seznamu;
- sloučení víc starých účtů do jednoho je vidět předem;
- stránka říká, co se změní, a ne jen že se něco změní.

**Předpoklad:** hotový `tasks/import-scope-fixes.md`.

## Před implementací přečti

- issue #225 včetně mockupu (obrazovky 6–10 jsou schválené)
- `docs/frontend.md` (záložky vieweru, živý dialog, výběr v buňce),
  `docs/viewer-grid.md`, `docs/design-system.md` (záložky, dialogy)
- jádro: `src/Core/Viewer/TableViewer.php` (`getBottomTabs()`),
  `src/Api/Controller/ViewerController.php`,
  `frontend/src/components/viewer/Viewer.svelte`,
  `viewer/RecordActionDialog.svelte`, `ui/Modal.svelte`,
  `ui/contentModalSize.js`, `ui/ChoiceCell.svelte`
- `modules/imports/core/src/`: `Ui/MapEntriesViewer.php`, `Ui/AreaTelling.php`,
  `Ui/ConversionPage.php`, `Ui/Page/*`, `Actions/ApproveProposalsAction.php`,
  `Actions/ScopeAction.php`, `Areas/ConvertTelling.php`,
  `Maps/ProposalRules.php`, `config/conversionPlan.jsonc`

## Rozhodnutí k designu (potvrzená 2026-12-29, #225)

- ✓ **D10** Položky map se rozhodují v záložkách s počty.
- ✓ **D11** Jedno tlačítko Schválit návrhy; potvrzení řekne, co všechno se
  schválí. Hotovo je vedlejší, dokud je co schvalovat nebo vybírat.
- ✓ **D13** Na sloučení víc starých účtů do jednoho se jen upozorní,
  s nabídkou založit je zvlášť.
- ✓ **D16** „Parametry osnovy“ se jmenují „Druh osnovy“ a ukazují hodnotu.
- ✓ **D17** Před dalším Převést je vidět, co se změní.
- ✓ **D18** Druh položky se s výchozími druhy navrhne podle typu položky.

## Upřesnění pro implementaci

### U1 — Záložky nad seznamem s počty (jádro)

Záložky vieweru (`getBottomTabs()`) dostanou umístění `top` (nad seznamem,
pod lištou) a u záložky nepovinné `count`. Počty dává viewer jedním dotazem
pro aktuální filtry a hledání, vrací je `rows` první stránky, aby se po
rozhodnutí změnily bez nového načtení meta. Dosavadní viewery se nemění.
Na telefonu se záložky rolují do strany. Odkaz (`open_viewer`) smí záložku
určit.

### U2 — Položky map (D10)

Záložky v tomto pořadí, každá položka je právě v jedné:

| Záložka | Co v ní je |
|---|---|
| Konflikty | schválené „založit“ s konfliktem klíče; jen s jednou zvolenou mapou a jen když nějaké jsou |
| S návrhem | nabízené bez rozhodnutí s návrhem, i s návrhem „nepřevádět“ |
| K výběru | nabízené bez rozhodnutí a bez návrhu, a schválené „založit“, které neplatí |
| Vybrané | schválené „zmapovat“ a „založit“ |
| Nepřevádí se | schválené „nepřevádět“ |
| Ostatní | co převod nepotřebuje (`need = 0`) a co ve snímku není |

- Seznam se otevře na první neprázdné zleva. Bez vybraného rozsahu je
  „Ostatní“ jen to, co ve snímku není.
- Filtry Potřeba, Stav a K rozhodnutí zmizí, odkazy na ně přejdou na záložky.
- Pod záložkami jedna věta, co s nimi (texty z mockupu).
- Vybraný řádek zůstává na místě, změní se jen počty.
- Sloupce gridu: Starý údaj, Použito u, Cíl, Proč. S mapou zvolenou filtrem
  mají názvy podle ní („Starý účet“, „Účet v Shipardu“) z plánu. Bez zvolené
  mapy přibude Mapa. Klíč je součástí Starého údaje. Obrat, poslední použití
  a navrhovatel jsou v detailu.
- Slova: „Nezmapováno“ → „Bez rozhodnutí“, „převod na ni nečeká“ →
  „nemusíš rozhodovat“, „nepotřebná“ → „převod ji nepotřebuje“. Projdi
  všechny texty doplňku a nápovědu.

### U3 — Schválit návrhy (D11)

Akce `approveProposed` na oblasti, na mapě a na zdroji schválí **všechny
nabízené návrhy** bez ohledu na druh. Popisek „Schválit návrhy (2 991)“,
potvrzení rozepíše, co se stane:

> Založit: 730. Nepřevádět, protože se od roku 2026 nepoužily: 2 261.

U účtů: „Převést na účet se stejným číslem: 3. Na jediný účet pod stejnou
syntetikou: 49.“

- Jedno tlačítko pro založení i nepřevádění. Kdo chce schválit jen část,
  má v menu dosavadní akce podle druhu návrhu.
- Chyba jedné položky ostatní nezastaví, výsledek řekne počty a prvních
  pár důvodů.
- Akce na zdroji vynechá zamčené oblasti a nejdřív vyjmenuje mapy.
- Tlačítko je v řádku oblasti, v hlavičce stránky, když je na řadě, a nad
  seznamem v záložce S návrhem.

Hlavní tlačítko oblasti podle toho, co zbývá: Schválit návrhy → Rozhodnout
(K výběru) → Převést → Hotovo. Dokud zbývá něco nabízeného, na co převod
nečeká, je vedle i vedlejší „Hotovo i bez nich“. Oblast, jejíž výchozí data
ještě nejsou doplněná, má dál první Převést.

### U4 — Sloučené účty (D13)

Oblast v plánu smí mít `"warnMerge": true` (Účty). Míří-li na jeden cíl dvě
a víc nabízených nebo vybraných položek, ukáže se nad seznamem v S návrhem
a Vybrané upozornění: „14 účtů se sloučí do 602100 Tržby z prodeje služeb.
V účetnictví je pak nerozlišíš.“ Nejvýš tři největší skupiny, zbytek počtem.

- **Založit je zvlášť** dá položkám skupiny schválené „založit“ (#185 D91).
  Vynechá položku, jejíž číslo je cílem samým, a tu, kterou založit nejde;
  výsledek je vyjmenuje. Po ní chce oblast Převést.
- **Nechat sloučené** upozornění skupiny skryje pro všechny (`merge_ok`
  u mapy, seznam cílů). Přibude-li do skupiny položka, ukáže se znovu.
- Nic neblokuje a nic se nenavrhuje samo.

### U5 — Druhy položek (D18)

- Oblast `itemKinds` dostane v plánu `proposeByColumn: "item_type"`: ve
  způsobu „výchozí Shipardu“ a „ručně“ se nerozhodnuté položce navrhne
  jediný živý systémový druh stejného typu (`sameType`, „Druh téhož typu“).
  Pořadí: za stejným kódem.
- Druhy položek dostanou lookup a oblast `targetChoice`, takže jde vybírat
  v řádku.

### U6 — Převod dat (D16, D17)

- **Druh osnovy: pro podnikatele** — oblast `settings` s jedním parametrem
  ukáže hodnotu v názvu řádku. V průvodci je v souhrnu jako „Druh osnovy —
  zjistí se ze starého systému“.
- **Změny k převedení:** řádek oblasti, která už jednou převedená byla,
  řekne, co Převést změní: „U 11 osob se liší: Telefon.“, „Přibude 5,
  změní se 2.“ Tlačítko „Převést změny (11)“ a „Ukázat rozdíly“ do plánu
  převodu oblasti. Potvrzení říká totéž.
- **Konflikt:** štítek „Konflikt (1)“ a „Vyřešit konflikt (1)“.
- **Dorozhodnout:** hotová oblast s otevřenými potřebnými položkami má
  štítek „Potřebuje dorozhodnout“, u řádku „Bylo hotovo“ a akci „Odemknout
  a rozhodnout“ (odemčení s navazujícími, pak seznam). Oblast ze
  `scope_added` má štítek „Nové“.
- U Položek bez účtu, když se nepřevádějí Doklady: „Účetních položek bez
  účtu je 38, účet jim můžeš doplnit později.“

### U6a — Řešení konfliktu (obrazovka 9)

`ResolveConflictAction` z prvního tasku má volby jako přepínač a pole Nový
kód vidět vždy. Podle mockupu:

- Akce je **živý dialog**: Nový kód se ukáže jen s volbou „Převést pod jiným
  kódem“ a tlačítko říká, co se stane („Převést pod kódem 1310-2“,
  „Sloučit“, „Nepřevádět“).
- Volby jsou pod sebou, každá s jednou větou, co znamená. `select` dostane
  `display: "radio"` a volba nepovinný `description` (obecné, v jádru).
- Úvod řekne, kdo kód drží, s odkazem na ten záznam. Uživatel čte „kód“, ne
  „klíč“.
- V záložce Konflikty je akce přímo v řádku a důvod ve sloupci Proč. Je-li
  konflikt jediný, vede na něj tlačítko z Převodu dat rovnou.

### U7 — Průvodce

- Živý dialog velikosti `wide` má pevnou výšku jako formuláře
  (`contentModalSize`), šířka zůstává. Pole a souhrn rolují každý zvlášť,
  tlačítka jsou vždy vidět. Na telefonu beze změny.
- U Druhů položek krátká nápověda k volbě: výchozí = čtyři obecné druhy,
  ze starého = druhy, jak je firma vedla. Popis podkladu dává plán.

### U8 — Psaní do výběru v buňce (jádro)

Znak napsaný na buňce s fokusem otevře nabídku a stane se začátkem hledání.
Platí pro všechny výběry v buňce. Mezerník, Enter a šipka dolů otevírají
bez textu, zkratky s Ctrl, Alt a Cmd se neberou. Skládané znaky (háčky,
čárky) nesmí první písmeno ztratit ani zdvojit.

### U9 — Dokumentace a nápověda

`docs/frontend.md`, `docs/viewer-grid.md`, `docs/design-system.md` (záložky
nad seznamem, výška živého dialogu, psaní do buňky), `docs/import-converter.md`
§ 5 a § 7, README modulu, `help/import-dat/kroky-a-oblasti.md`. Nápověda má
přes tisíc řádků: rozděl ji na průchod převodem, rozhodování položek
a jednotlivé oblasti. Řádek v `tasks/README.md`, indexy.

## Testy

PHPUnit jen s úzkým `--filter`. Integrační testy jen na zdroji dat třídy
`free`.

- **`ImportUiTest`**, **`MapDecisionsTest`**: každá položka v právě jedné záložce,
  součet záložek = počet položek mapy, shoda počtu a řádků, výchozí záložka,
  odkazy ze stránky.
- **Akce Schválit návrhy** (nový test): rozpis podle druhu, oblast × mapa ×
  zdroj, zamčená oblast, chyba jedné položky, `need = 0` se neschválí.
- **Sloučené účty** (nový test): skupina, založit zvlášť, výjimky, skrytí
  a návrat po přibytí.
- **`ProposalRulesTest`**, **`MapRefreshTest`**: `sameType`, dva druhy téhož typu.
- **`ConversionPageTest`**, **`StepCardsTest`**: hlavní tlačítko v každém stavu,
  Druh osnovy s hodnotou, věta o změnách, Nové, Bylo hotovo.
- **`ItemsAreaTest`**, **`RecordActionFieldTest`**: živý dialog konfliktu, pole Nový kód jen
  u přejmenování, `radio` s popisem.
- **Frontend**: záložky nahoře s počty, psaní do buňky včetně skládaných
  znaků, stálá výška průvodce při změně obsahu.
- **Ručně v prohlížeči** na zdroji dat třídy `free`: celý modelový převod
  a přidání Dokladů, počítač i telefon, světlý i tmavý vzhled.

## Kroky (commit strategie)

1. `feat(core): záložky vieweru nad seznamem s počty (#225 D10)` — U1.
2. `feat(core): psaní rovnou do výběru v buňce (#225 D9)` — U8.
3. `feat(imports): položky map se záložkami (#225 D10)` — U2.
4. `feat(imports): schválit návrhy jedním tlačítkem (#225 D11)` — U3.
5. `feat(imports): upozornění na sloučené účty (#225 D13)` — U4.
6. `feat(imports): návrh druhu položky podle typu (#225 D18)` — U5.
7. `feat(imports): Převod dat říká, co se změní (#225 D12, D16, D17)` — U6, U6a, U7.
8. `docs(imports): rozhodování se záložkami, nápověda (#225)` — U9, hlavička
   tasku.

Commit a push dělá člověk.

## Hotovo když

- [ ] Modelový převod jde dokončit jen ze stránky Převod dat, bez sekce Mapy.
      *(neověřeno — čeká na ruční průchod nad skutečným zdrojem převodu)*
- [x] Na každé záložce je jasné, co s položkami, a počty sedí.
- [x] Návrhy účtů nejde přeskočit omylem, vědomě ano.
- [x] Průvodce při klikání nemění velikost.
- [x] Stránka před dalším Převést řekne, co se změní.
- [x] V jádru ani ve frontendu není nic, co by znalo import nebo účty.
- [x] Testy výše zelené, frontend sestavený, `tasks-index.py --check`,
      `help-index.py --check`, `check-sensitive.py` projdou.
- [x] Docs a nápověda odpovídají kódu, hlavička tasku aktualizovaná.

## Pasti

- **Záložka Konflikty čte plán převodu**, ne jen mapu. Počítej ho jen pro
  jednu zvolenou mapu a jednou na požadavek.
- **Jedno pravidlo pro záložku a počet.** Dvě kopie podmínky se rozejdou,
  jako se rozešlo tlačítko Rozhodnout účty.
- **„Schválit návrhy“ na zdroji zasáhne všechny mapy.** Potvrzení je musí
  vyjmenovat i s počty.
- **Hodnoty ve větě o změnách:** názvy sloupců ano, osobní údaje ne.
- **Psaní do buňky** nesmí chytat klávesy, když je otevřený dialog nebo
  jiné pole.

## Mimo rozsah

- Nabídnout založení tržbových účtů automaticky (D13 je jen upozornění).
- Hromadný výběr jednoho cíle pro víc řádků.
- Převést znovu jen odemčené oblasti — #230. Úvodní nastavení — #226.

## Průběh a odchylky od zadání

**Krok 1 (U1), 2026-12-29.** Kontrakt drží `Core\Viewer\ViewerTabs`. Nad
rámec U1 přibylo v jádru to, co záložky s počty potřebují v kroku 3:

- **Otevření na první neprázdné záložce vybírá server.** Viewer s
  `opensOnFirstNonEmptyTab()` dostane první dotaz na řádky bez
  `filter[bottomTab]`; controller podle počtů vybere záložku, řádky vybere
  z ní a v odpovědi ji řekne (`bottomTabs.active`). Meta filtry nezná,
  proto výchozí záložku určit nemůže.
- **Záložka s `hideEmpty`** se bez záznamů neukazuje (Konflikty). Aktivní
  zůstává vidět i prázdná.
- **Počty jdou i s řádkem načteným po výběru v buňce**
  (`GET …/rows/{id}?layout=grid` čte hledání a filtry seznamu) — řádek
  zůstává na místě a mění se jen počty.
- Počty jsou v odpovědi seznam `{id, count}`, ne mapa (id záložky je text
  i číslo). Odkaz určuje záložku klíčem `target.tab`.
- Dokumentace kontraktu (`docs/frontend.md` § Spodní lišta) jde podle
  zadání až s krokem 8; do té doby v ní stojí, že počty nejsou.

**Krok 2 (U8), 2026-12-29.** Pravidlo klávesy je čistá `cellKeyIntent()`
v `ui/choiceCell.js`.

- **Znak nezapisuje komponenta.** Buňka při stisku vykreslí nabídku
  synchronně a dá fokus do pole hledání; znak do něj vloží prohlížeč. Tím
  se nemůže zdvojit. Totéž platí pro mrtvou klávesu (háček, čárka): buňka
  reaguje už na ni, písmeno se složí v poli. Kde prohlížeč rozepsané
  skládání při přechodu fokusu zahodí, zůstane písmeno bez háčku — hledání
  diakritiku nerozlišuje, výsledky jsou stejné.
- **Buňka pod jinou vrstvou klávesy nebere** (dialog otevřený výsledkem
  akce nechává fokus na buňce pod sebou — `Modal` fokus nedrží).
- **Lomítko na buňce píše do buňky**, ne do hledání vieweru (#215 D215) —
  jako u pole formuláře.
- **Oprava mimo zadání:** Esc nabídku zavíral, ale fokus na buňku nevracel
  (pravidlo design systému říkalo opak) — po Esc nešlo pokračovat
  klávesnicí. Klik mimo fokus buňce dál nevrací.
- Dokumentace psaní do buňky (`docs/frontend.md`, `docs/design-system.md`
  §8) je už v tomto kroku, krok 8 ji nemění.
- Skutečnou mrtvou klávesu automat neumí stisknout — ověřeno jen
  simulací skládání v Chromiu. Zbývá ruční zkouška na české klávesnici
  (ň, ť, ď, ó) v Chromu a Firefoxu.

**Krok 3 (U2), 2026-12-29.** Pravidlo záložek je jen v `Maps\EntryTabs`
(predikát, podmínka dotazu a počty všech záložek jedním dotazem).

- **Nové mechanismy jádra** (viewer i frontend o importu nevědí):
  - **Obsah nad seznamem** — `TableViewer::getListHeader()` vrací jeden blok
    sdíleného obsahu; controller ho posílá s první stránkou řádků
    (`header`) a s řádkem načteným po výběru v buňce a hlídá, že nese jen
    sdílené typy. Frontend ho kreslí pod záložkami sdílenou `ContentBlock`
    a akce v něm provádí sdílený spouštěč akcí. V tomto kroku nese jen větu
    (`hint`); tlačítka a hlášky přidají kroky 4 a 5.
  - **Sloupce gridu podle filtrů** — `TableViewer::getGridColumnsFor()`;
    controller je pošle s první stránkou gridu (`columns`) a frontend je
    použije místo sloupců z meta.
  - **Akce záznamu jiné tabulky** — chráněná `TableViewer::recordActionsOf()`
    (pro tlačítka v obsahu nad seznamem; zatím bez volajícího).
- **Názvy sloupců z plánu**: nová vlastnost oblasti `entryColumns`
  `{source, target}` (`Areas\EntryColumns`), zatím jen Účty. Ostatní
  oblasti mají obecné „Starý údaj“ a „Cíl“.
- **Konflikty = konflikt klíče** (`keyTaken`). Ostatní důvody konfliktu
  plánu záložku nemají: chybějící vstup založení je „K výběru“, zbylé jsou
  vidět ve sloupci Proč u položky ve „Vybraných“. Plán mapy se pro záložku
  čte jen s jednou mapou zvolenou filtrem, jednou na odpověď, a jen když
  mapa má schválené „založit“ ve snímku.
- **Platné rozhodnutí je vidět jako rozhodnutí i s `need = 0`** (Vybrané,
  Nepřevádí se) — do „Ostatních“ jdou jen položky bez rozhodnutí, které
  převod nepotřebuje, a co ve snímku není.
- **Filtry Potřeba, Stav, K rozhodnutí a skrytý Konflikt zanikly.** Odkaz
  Rozhodnout položky už neukazuje přesně položky, na které převod čeká:
  otevře mapu na první neprázdné záložce (S návrhem, pak K výběru), kde
  jsou i nabízené položky s `need = 1`. Rozhodnout účty a Konflikty míří
  na záložku (`target.tab`), Položky bez cíle dál filtrem.
- **Sloupec Akce není** — co se s položkou stane, říká Cíl: popisek cíle,
  „… (založí se)“ nebo „Nepřevádí se“ (u výběru v buňce zástupným textem).
  Počet použití v období, obrat, poslední použití a kdo navrhl jsou jen
  v detailu.
- **Věty pod záložkami vznikly bez mockupu** — k přečtení při prokliku
  (`tab.*.hint` ve `viewerLabels.jsonc`).
- Znění: v češtině „Bez rozhodnutí“, „nemusíš rozhodovat“, „převod ji
  nepotřebuje“ — i v převodním můstku účtů. Anglické texty zůstaly.

**Krok 4 (U3), 2026-12-29.** Akce je `Actions\ApproveProposedAction`;
schvalovací smyčku sdílí s akcemi podle druhu návrhu (`ApprovesEntries`).

- **Tři id nad jednou třídou**: `approveProposed` (oblast),
  `approveMapProposed` (mapa), `approveAllProposed` (zdroj) — id akce
  záznamu musí být v modulu jedinečné.
- **Schvaluje přesně záložku „S návrhem“**: položky ve snímku s návrhem
  a `need > 0`. Počet tlačítka je počet záložky.
- **Potvrzení** jmenuje druhy obecně: „Převést na záznam se stejným kódem“,
  ne „na účet se stejným číslem“ — text o účtech má jen návrh podle
  syntetiky, který jinde než u účtů není. Rok ve větě o nepoužitých je rok,
  od kterého mapa měří použití (`period_from`); bez něj věta rok nemá.
  Na zdroji je každá mapa na svém řádku: „Střediska (4) — …“.
- **Rada pro oblast** má dva nové případy (`AreaAdvice::ApproveProposals`,
  `Choose`) a Další krok dva nové kroky (`NextStep::ApproveProposals`,
  `ChooseEntries`). Počty dává `AreaStatus::proposalsToApprove()`
  a `offeredToChoose()` — nulové u zamčené oblasti, u odvozených rozhodnutí
  a dokud výchozí data nejsou doplněná (tam je první Převést).
- **Vedlejší tlačítko je i Převést**, nejen „Hotovo i bez nich“: oblast
  k převedení, které zbývají jen položky, na které převod nečeká, má vedle
  Schválit návrhy / Rozhodnout obyčejné Převést. Jinak by Převést zůstalo
  jen v menu, dokud člověk nerozhodne i to, co rozhodovat nemusí.
- **Nový mechanismus jádra: vedlejší tlačítko položky stránky** —
  `PageItem::$secondary` (druhé viditelné tlačítko před hlavním; bez hlavní
  akce je porušení kontraktu), kreslí ho `PageItemRow.svelte`. Karta kroku
  a hlavička stránky vedlejší tlačítko nemají — je jen v řádku oblasti.
- **„Rozhodnout“ má každá oblast s mapou**, ne jen ta s `targetChoice`:
  odkaz na záložku K výběru s popiskem z plánu, jinak obecným.
- **Tlačítko nad seznamem** je akce záznamu mapy v bloku `actions` obsahu
  nad seznamem — jen se zvolenou mapou a jen pro toho, kdo akci smí.

**Krok 5 (U4), 2026-12-29.** Která položka patří do skupiny, říká jen
`Maps\MergedTargets`; čte ho upozornění i obě akce.

- **`warnMerge` nese i větu**: `true`, nebo `{notice}` s větou ve tvaru
  ICU (`{count}`, `{target}`). Věta „… účtů se sloučí do … V účetnictví je
  pak nerozlišíš.“ je tak v plánu u Účtů; doplněk má jen obecnou větu
  o položkách. Jinak by text o účtech byl v kódu doplňku.
- **Do skupiny patří** položka ve snímku zmapovaná na cíl: schválená, nebo
  navržená a nabízená (`need > 0`) — tedy přesně to, co je v záložkách
  S návrhem a Vybrané. Upozornění je v obou záložkách stejné a jen se
  zvolenou mapou; zamčená oblast ho nemá.
- **Akce jsou akce záznamu položky** (`splitMerged`, `keepMerged`) a platí
  pro celou její skupinu. Nad seznamem jsou to akce první položky skupiny;
  totéž nabízí detail kterékoli položky skupiny.
- **`merge_ok`** na mapě je `{cíl: [klíče položek]}`, ne jen seznam cílů:
  podle klíčů se pozná, že do skupiny přibyla položka. Sloupec je
  rozhodnutí — obnova map ho nemění, Začít od začátku ho smaže s mapou.
- **Založit je zvlášť** píše rozhodnutí novou cestou
  `EntryDecisions::create()` (schválené „založit“ od člověka, kontroly jako
  schválení návrhu). Nabízí se jen tam, kde se z mapy smí zakládat — ve
  způsobu „ručně“ zůstává jen Nechat sloučené.
- Cíl ve větě je „číslo název“ (`MergedTargets::targetTexts()`), ne
  popisek „číslo — název“ ze seznamu.

**Krok 6 (U5), 2026-12-29.** Kandidáty čte jedním dotazem na mapu
`Maps\ColumnProposals` (nad `TargetTables::columnCandidates()`); návrh
dává `ProposalRules` jako `sameType`.

- **`proposeByColumn` je `{column, filled}`**, zkráceně jen jméno sloupce.
  „Systémový druh“ říká plán sloupcem, který musí být vyplněný
  (`filled: ["system_code"]`) — doplněk o systémovém kódu druhů neví.
  Pravidla plánu hlídají, že oba sloupce tabulka má.
- **Pořadí návrhů**: nepoužito → stejný kód → doplněno u položek → téhož
  typu → předpona → založit. Pravidlo platí jen tam, kde se „založit“
  nenavrhuje (výchozí Shipardu, ručně); ve způsobu „ze zdroje“ zůstává
  návrh „založit“.
- **Kandidát** je živý záznam (ne archiv, ne koš) s vyplněnými sloupci
  `filled`; návrh vznikne jen při jediném kandidátu hodnoty. Řádek
  s původem téže položky se nepočítá. Zrušení rozhodnutí vrací návrh týmž
  pravidlem.
- **Lookup druhů položek** `ItemKindsLookup` je v `economy.items`; oblast
  má `targetChoice` s popiskem „Rozhodnout druhy položek“.
- Texty důvodu a potvrzení jsou obecné („Jediný výchozí záznam téhož
  typu“), název navrhovatele je „Druh téhož typu“ podle zadání.
- Testy pravidla jsou v `ItemsAreaTest` (ne v `MapRefreshTest`): potřebují
  typy položek zdroje. Sdílený zdroj dat má vlastní systémové druhy — test
  je po dobu běhu odloží do archivu a vrátí.

**Krok 7 (U6, U6a, U7), 2026-12-29.** Co Převést změní u oblasti, která už
převedená byla, říká jen `Ui\Page\AreaChanges` (věta, počet do tlačítka,
`applies()`): řádek stránky, popisek „Převést změny (N)“ i potvrzení akce
Převést čtou tutéž větu. Jmenují se sloupce (nejvýš čtyři, zbytek počtem),
nikdy hodnoty. Věta zastoupí v řádku počty „k zápisu“, když kromě zápisů
nic nezbývá. Texty řádku jsou v `AreaTelling::areaTitle()` (oblast
`settings` s jediným rozhodnutým parametrem — název oblasti v plánu zůstává
„Parametry osnovy“, parametr se jmenuje „Druh osnovy“ a hodnotu slovy dává
`parameterValue()`), štítky ve `StepCards` a tlačítka v `PageActions`
(`resolveConflicts()`, `showChanges()`, `reopen()`).

Nové mechanismy jádra:

- **`select` jako řádky voleb** — `RecordActionField::radio()`
  (`display: "radio"`) a nepovinný `description` volby; frontend je kreslí
  sdílenou `ui/OptionRow.svelte`.
- **Pevná výška širokého živého dialogu** — čistá `dialogSize()`
  v `viewer/liveDialog.js` bere výšku z `contentModalSize()`; pole a obsah
  vedle polí rolují každý zvlášť, na telefonu beze změny.
- **Náhled záznamu z obsahu dialogu** — řádek bloku `table` v obsahu akce
  smí nést `_action` druhu `open_detail`; jiný druh odmítne
  `RecordActionContent::assert()`. Dialog ho otevře jen ke čtení nad sebou
  (`RecordActionDialog` prop `onPeek`, zapojuje `ActionHost`), rozepsané
  hodnoty zůstávají. Zadání chtělo odkaz na držitele kódu v úvodu — úvod je
  prostý text, odkaz je proto v tabulce pod poli.
- **Akce řádku v gridu** — řádek gridu smí nést `rowAction` (dosud jen
  strom); tlačítko je na konci poslední buňky a provede ho sdílený spouštěč
  akcí. Akci záznamu s živým dialogem staví
  `TableViewer::rowRecordAction()` se zástupným popisem (`deferred`), takže
  seznam akci nepopisuje řádek po řádku a záložka Konflikty čte plán mapy
  dál jednou na požadavek.
- **`modeHint` oblasti plánu** — věta, co volba způsobu znamená; průvodce ji
  píše pod volbu podkladu (Druhy položek). `scope.description` zůstává jen
  volbám a doplňkům.

`ResolveConflictAction` je živý dialog: volby řádky s větou, Nový kód jen
u přejmenování, tlačítko „Převést pod kódem …“ / „Sloučit“ / „Nepřevádět“,
texty říkají „kód“. Odkaz na držitele je jen u oblasti, jejíž náhled v plánu
jmenuje viewer (`preview.viewer`). Jediný konflikt oblasti otevírá tlačítko
stránky rovnou jeho řešením (`ConversionPage::singleConflict()`), víc
konfliktů vede na záložku Konflikty.

Odchylky: **„Odemknout a rozhodnout“ po odemčení seznam neotevře** — jádro
neumí po akci záznamu navigovat; řádek se po odemčení načte znovu a hlavní
tlačítko pak vede na položky. Štítek „nové hodnoty: N“ u hotové oblasti
nahradil „Potřebuje dorozhodnout“. Tlačítko konfliktu má jednotné číslo
i pro víc konfliktů („Vyřešit konflikt (3)“) — test katalogů nedovolí text
ve větvi plurálu bez `#` na začátku. Text parametru `economy.accountChart`
je „Druh osnovy“ (dřív „Účtová osnova“).

**Krok 8 (U9), 2026-12-29.** Specifikace: `docs/frontend.md` (Záložky
vieweru, Obsah nad seznamem, sloupce gridu podle filtrů, akce z řádku
a náhled z dialogu ve sdíleném spouštěči, řádky voleb a výška živého
dialogu, vedlejší tlačítko položky stránky), `docs/viewer-grid.md` § 3.3
a § 3.5, `docs/design-system.md` §8, `docs/modules.md` kap. 5,
`docs/rest-api.md` (klíče první stránky `rows` a odpovědi jednoho řádku),
`docs/import-converter.md` § 3, § 5, § 6 (Schválit návrhy jedním tlačítkem,
Sloučené cíle, živý dialog konfliktu), § 6a (vlastnosti oblasti) a § 7
(Záložky položek map, Další krok, řádek oblasti, Co Převést změní,
průvodce), README modulu a `CLAUDE.md`.

Nápověda `help/import-dat/kroky-a-oblasti.md` (1 328 řádků) je rozdělená na
tři stránky: **Kroky a oblasti převodu** (průchod převodem — kroky, rozsah,
stránka Převod dat, postup, stavy, obecné potíže), nová **Rozhodování
položek map** (`rozhodovani-polozek.md` — záložky, Schválit návrhy, výběr
v řádku, sloučené účty, konflikt kódu, položky bez cíle) a nová **Jednotlivé
oblasti převodu** (`jednotlive-oblasti.md` — zvláštnosti kroků a jejich
nálezy). Odkazy z ostatních stránek, katalog `co-shipard-umi.md`
a `co-dnes-nejde.md` jsou přepsané; do „Co dnes nejde“ přibyly meze
(Nepřevádět jen z detailu, Schválit návrhy nad seznamem a záložka Konflikty
jen se zvolenou mapou, Odemknout a rozhodnout neotevře položky, upozornění
na sloučení jen u účtů, rozdíly jen názvy sloupců, náhled držitele kódu jen
u oblastí s odkazy v náhledu). Stránka oblastí má dál přes 900 řádků —
generátor rozcestníku na to jen upozorňuje; dělit ji po krocích je další
krok, ne součást tohoto tasku.

Odchylka: commit kroku 8 nese i **jednu opravu textu aplikace** — rada
Dalšího kroku u stavu Konflikt mluvila o tlačítku „Konflikty“, akci
„Vyřešit konflikt“ a „klíči“; od kroku 7 je to tlačítko „Vyřešit konflikt
(N)“, tlačítko „Vyřešit“ v řádku a „kód“ (`next.resolveConflicts.text`
v katalogu `pageTexts.jsonc` a anglický fallback v `NextStepNotice`). Na
zdroje dat se dostane s `ds-upgrade`.

**Po kroku 8, 2026-12-29.** Oblast Účty neměla v plánu `preview.viewer`,
takže okno konfliktu u účtů — nejčastějšího případu — odkaz na držitele
čísla nenabízelo. Plán ho teď jmenuje (`economy.accounting.accounts`);
strom účtů viewer nečte, takže se náhled oblasti nemění. Hlídá
`StandardModeTest`. Na zdroje dat s `ds-upgrade`.
