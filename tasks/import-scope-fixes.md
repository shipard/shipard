# Task: Převod — opravy po prokliku rozsahu (#225 D12, D14, D15)

**Stav:** hotovo — 2026-12-29 (#225 D12, D14, D15); ověřeno integračními testy nad testovacím konektorem, ruční průchod nad zdrojem převodu `8sxn-s…` zatím neproběhl (odchylky od zadání na konci); obrazovky navazují v `tasks/import-decisions-ui.md`

**Issue:** #225 (D4, D7, D9, D12, D14, D15), #185 (D91, D93, D127, D153)

**Cíl:** Modelový převod (Osoby a Položky, výchozí osnova, bez dokladů)
i pozdější přidání Dokladů projdou bez slepých míst. Po tomto tasku:

- výběr účtů funguje i tam, kde na něj převod nečeká;
- konflikt klíče má řešení a oblast s ním řekne, co s tím;
- po přidání Dokladů se rozhodují jen používané hodnoty a stránka řekne
  pravý důvod;
- účet doplněný ručně u položky se neztratí.

**Zjištěno** na zdroji dat `8sxn-s…`: `import-scope` a převod Osob a Položek
sedí, nálezy níže jsou z ručního průchodu 28. a 29. 12. 2026.

## Před implementací přečti

- issue #225 včetně rozhodnutí D10–D18 a mockupu (obrazovky 6–10)
- `tasks/import-scope-rules.md` a `import-scope-wizard.md` včetně odchylek
- `docs/import-converter.md` § 5, § 6a (Rozsah převodu, Plán převodu
  oblasti), § 7
- kód `modules/imports/core/src/`: `Maps/PendingEntries.php`,
  `NeededEntries.php`, `EntryDecisions.php`, `CreateInputs.php`,
  `MapRefresher.php`, `ProposalRules.php`, `Overview/MapCounts.php`,
  `AreaAdvice.php`, `Areas/AreaDiff.php`, `AreaDiffReader.php`,
  `AreaState.php`, `AreaStatus.php`, `Areas/Scope/ScopeSetup.php`,
  `Ui/AreaTelling.php`, `Ui/MapEntriesViewer.php`, `Ui/ConversionPage.php`

## Rozhodnutí k designu (potvrzená 2026-12-29, #225)

- ✓ **D12** Konflikt klíče má tři řešení: převést pod jiným kódem, sloučit
  s existujícím záznamem, nepřevádět.
- ✓ **D14** Po změně výběru se dorozhoduje jen to, co převod používá,
  a stránka řekne, proč se hotová oblast otevřela.
- ✓ **D15** Účet doplněný ručně u položky se bere jako návrh pro starý účet.

## Upřesnění pro implementaci

### U1 — Výběr i bez čekání (oprava D9)

`chooseTargetsAction()` bere počet z `pendingUnmapped` a filtr Potřeba
„K výběru“ / „S návrhem“ z podmínky, která platí jen pro `need = 2`. Bez
Dokladů mají účty `need = 1`, takže tlačítko zmizí a filtr nevrátí nic.

- Přidej podmínku **otevřené nabízené položky**: ve snímku, `need > 0`, bez
  platného rozhodnutí (`isOpen()` v SQL). `PendingEntries::condition()`
  zůstává pro „čeká na rozhodnutí“ (`need = 2`) beze změny.
- `MapCounts` dostane `offeredUnmapped` vedle `offeredProposed`.
- Tlačítko, filtry S návrhem a K výběru i počty berou novou podmínku.
  Filtr „Potřebné“ znamená `need > 0`.
- Totéž projdi u karty Doplnit účty položek (odkaz do mapy účtů).

### U2 — Používané, ne všechno (D14)

`NeededEntries` dává s převáděnou oblastí záznamů `need = 2` celé mapě
podkladu, tedy i hodnotám, které se v období nepoužily. Na testovacím
zdroji je tak k rozhodnutí 781 účtů místo 177.

- Mapa podkladu, na jehož oblast odkazuje převáděná oblast záznamů: `2`
  dostane položka s `used_in_period = 1`. Ostatní se řídí odkazy jako dnes,
  bez odkazu mají `0`.
- Platí jen pro mapu se statistikou použití (`proposeUnused`). Mapa bez ní
  zůstává celá `2`.
- Záznam, který na nepoužitou hodnotu přesto odkáže, zůstává nálezem
  oblasti záznamů — hodnotu jde v mapě rozhodnout kdykoli.

### U3 — Hotová oblast, která čeká znovu (D14)

Hláška `notice.newValues` tvrdí, že nové hodnoty přinesl snímek, i když je
způsobila změna výběru.

- `imports_core_sources` dostane systémový sloupec `scope_added` (JSON
  seznam oblastí, které přibyly poslední změnou rozsahu). Zapisuje ho
  `ScopeSetup::apply()` u zdroje, který už rozsah měl, `ConversionDiscard`
  ho maže. Oblast z něj vypadne, jakmile je hotová.
- Dokud seznam není prázdný, stránka má místo hlášek o nových hodnotách
  jednu hlášku tónu `info`: „Přibyly: Doklady. Převedené osoby a položky
  zůstávají. U hotových oblastí je potřeba dorozhodnout: Účty (177),
  Jednotky (1).“ V seznamu přibylých jmenuj jen volby a doplňky.
- Bez `scope_added` platí dosavadní text o snímku. Počty jsou po U2 bez
  nepoužitých.
- Stav a štítek takové oblasti řeší `import-decisions-ui.md`.

### U4 — Odemknout a rozhodnout (D14)

Odemknout Účty dnes jde až po odemčení všech oblastí, které na nich závisí.
Akce **Odemknout** nabídne odemčení **i s navazujícími**: potvrzení je
vyjmenuje a odemkne v jedné transakci od konce plánu. Bez navazujících
zůstává jako dnes. Rozhodnutí ani data nemění. Samostatné převedení jen
odemčených oblastí je #230.

### U5 — Konflikt klíče (D12)

Konflikt `keyTaken` (klíč drží jiný záznam) dostane u položky mapy akci
**Vyřešit konflikt** s dialogem:

| Volba | Co udělá |
|---|---|
| Převést pod jiným kódem | uloží nový klíč k položce, položka zůstane „založit“ |
| Sloučit s „…“ | rozhodnutí „zmapovat“ na záznam, který klíč drží |
| Nepřevádět | jako akce Nepřevádět |

- Nový klíč je rozhodnutí člověka: systémový sloupec `create_key` položky
  mapy. Obnova map ho nemění, Přestavět z rozhodnutí ho zachová, „Zrušit
  rozhodnutí“ a „Nepřevádět“ ho mažou.
- `AreaDiffReader` jím nahradí hodnotu sloupce přirozeného klíče **před**
  výpočtem plánu, jediné místo. Odkazy z jiných map vedou přes položku, ne
  přes klíč — pokryj testem (doklad i pravidlo na přejmenovanou položku).
- Předvyplněný návrh: původní klíč a `-2`, `-3`…, první volný v cíli
  i v mapě, zkrácený na délku sloupce. Server volný klíč ověří znovu.
- „Sloučit“ se nabízí, jen když záznam v cíli už je. Drží-li klíč jiná
  položka téhož běhu, řekni která.
- Konflikt `keyChanged` a záznam mimo převod akci nemají, zůstává text.
- Přejmenovat jde jen u map, jejichž klíč je textový kód. Oblast s vlastním
  tvarem klíče (účty, fiskální roky) to v plánu vypne (`"renameKey": false`).

### U6 — Stav konfliktu

Odemčená oblast, kde Převést nemá co dělat a zbývají jen konflikty, dostane
stav `conflict` („Konflikt“, tón `danger`) místo „K převedení“. Rada
`resolveConflicts` vede do Položek map na konflikty dané mapy. Zamčená
oblast zůstává `lockedToConvert` a rada řekne nejdřív odemknout. Pořadí
stavů: za `toDecide`, před `toConvert`. Ostatní nálezy (blokováno,
nevyřešený odkaz) se nemění.

### U7 — Ručně doplněný účet jako návrh (D15)

S Doklady v rozsahu přestávají platit prázdné odkazy, takže rozhodnutí
v mapě účtů účet položky přepíše i tam, kde ho člověk doplnil ručně.

- Obnova map u nerozhodnuté položky mapy oblasti, na kterou míří
  `emptyReferences`, zjistí hodnotu, kterou mají záznamy odkazujících
  oblastí v cíli. Mají-li ji všechny vyplněné stejnou, navrhne „zmapovat“ na
  ni s navrhovatelem `filledIn` („Doplněno u položek“).
- Pořadí: nepoužito → stejný kód → **doplněno** → předpona → založit.
  Různé hodnoty = bez návrhu, důvod řekne „U položek jsou různé účty“.
- `filledIn` je heuristika. Přepočítá se i po změně rozsahu, ne po každém
  výběru na kartě položek.
- Bez Dokladů se nic nemění: ruční hodnota zůstává.

### U8 — Dokumentace a nápověda

`docs/import-converter.md` (stavy, potřeba, návrhy, `create_key`),
README modulu, `help/import-dat/kroky-a-oblasti.md` (konflikt, přidání
Dokladů, odemčení s navazujícími). Řádek v `tasks/README.md`, indexy.

## Testy

PHPUnit jen s úzkým `--filter`. Integrační testy jen na zdroji dat třídy
`free`.

- **`MapCountsTest`** (nový), **`MapDecisionsTest`**, **`PageActionsTest`**: `need = 1`
  bez návrhu dá tlačítko, počet i řádky filtru; shoda počtu a dotazu pro
  `need` 0, 1, 2.
- **`NeededEntriesTest`**: s oblastí záznamů jen používané, mapa bez
  statistiky celá, nepoužitá s odkazem z převáděné položky.
- **`ScopeSetupTest`**, **`ConversionPageTest`**: přidání Dokladů — `scope_added`,
  hláška, počty; po dokončení oblastí hláška zmizí; nový snímek má dál svůj text.
- **`AreaLocksTest`**: odemčení s navazujícími, výčet, jedna transakce.
- **`AreaDiffTest`**, **`ItemsAreaTest`**, **`AreaStateTest`**, **`AreaAdviceTest`**:
  přejmenovaný klíč, druhá kolize, sloučení, stav `conflict` × `toConvert`
  × zamčená oblast; druhý Převést nic nemění; klíč přežije obnovu map
  a přestavbu.
- **`ProposalRulesTest`**, **`MapRefreshTest`**: `filledIn`, pořadí, různé hodnoty.

## Kroky (commit strategie)

1. `fix(imports): výběr účtů i bez převodu dokladů (#225 D9)` — U1.
2. `fix(imports): s doklady se rozhodují jen používané hodnoty (#225 D14)` — U2, U3.
3. `feat(imports): odemknout i s navazujícími oblastmi (#225 D14)` — U4.
4. `feat(imports): řešení konfliktu klíče (#225 D12)` — U5, U6.
5. `feat(imports): ručně doplněný účet jako návrh (#225 D15)` — U7.
6. `docs(imports): opravy po prokliku rozsahu (#225)` — U8, hlavička tasku.

Commit a push dělá člověk.

## Hotovo když

- [ ] Bez Dokladů je u Účtů „Rozhodnout účty“ a filtr K výběru ukáže tytéž položky.
- [ ] Dvě položky se stejným kódem jdou převést obě.
- [ ] Oblast stojící na konfliktu to říká a má tlačítko.
- [ ] Po přidání Dokladů nečekají na rozhodnutí nepoužívané hodnoty a stránka nemluví o snímku.
- [ ] Účty doplněné ručně u položek jsou po přidání Dokladů navržené v mapě.
- [ ] Testy výše zelené, `tasks-index.py --check`, `help-index.py --check`, `check-sensitive.py` projdou.
- [ ] Docs a nápověda odpovídají kódu, hlavička tasku aktualizovaná.

## Pasti

- **Dvě různé otázky:** „čeká na to převod?“ (`need = 2`) a „má se to
  nabídnout?“ (`need > 0`). Stav oblasti čte první, tlačítka a seznamy druhou.
- **`need` ani `scope_added` nemění rozhodnutí.**
- **Přejmenovaný klíč porovnávej i po převodu**, jinak další Převést ohlásí
  `keyChanged`.
- **Stav `conflict` nesmí skrýt práci:** má-li Převést co zapsat, je oblast
  dál „K převedení“.

## Mimo rozsah

- Záložky, tlačítka a texty stránky — `tasks/import-decisions-ui.md`.
- Telefony osob se zahraniční adresou — soukromý konektor.
- Převést znovu jen odemčené oblasti — #230.

## Odchylky od zadání

- **`scope_added` se slučuje**, nepřepisuje: druhá změna rozsahu nesmaže
  oblast, která z první ještě není hotová. Celý seznam nuluje Začít od
  začátku.
- **Mapa podkladu bez statistiky použití** (`proposeUnused: false`) a mapa,
  jejíž definici konektor nedává, zůstává s Doklady potřebná celá — bez
  statistiky není podle čeho „používané“ poznat.
- **Odemknout s navazujícími** je potvrzení akce s výčtem oblastí, ne
  zvláštní dialog; bez navazujících se akce nemění.
- **Řešení konfliktu** staví dialog ze sdílených polí akce záznamu
  (volba řešení, pole Nový kód, věta o tom, kdo klíč drží). Podobu
  záložky Konflikt řeší `tasks/import-decisions-ui.md`. „Sloučit“ se
  nabízí jen se záznamem, který v cíli už je — drží-li klíč jiná položka
  téhož běhu, nabídne se až po Převést.
- **Jiný klíč** zakazují Účty a Fiskální roky (`renameKey: false`); klíč
  musí být volný i mezi klíči ostatních položek map zdroje nad touž
  tabulkou.
- **Stav Konflikt** má jen oblast s mapou; konflikt parametru oblasti
  `settings` zůstává „K převedení“ (rozhoduje se v Nastavení). Zamčená
  oblast držená jen konflikty zůstává „Hotovo, k převedení“ s radou
  Odemknout.
- **Návrh „doplněno u položek“** čte jen sloupce hlavního řádku
  odkazujícího záznamu (účet položky). Pravidla účtování druhů položek
  jsou závislé řádky, které se bez Dokladů nezakládají — ručně přidané
  pravidlo nemá původ a spárovat ho nejde. Přibyla hromadná akce
  **Schválit návrhy „doplněno u položek“** podle vzoru ostatních
  navrhovatelů (jedno Schválit návrhy řeší `import-decisions-ui.md`).
- **Testy**: řešení konfliktu, stav Konflikt a návrh z ručně doplněného
  účtu jsou v `ItemsAreaTest` (má připravený převod Položek a fixtura má
  druhou položku se stejným kódem), ne v `AreaDiffTest` a `MapRefreshTest`;
  zvláštní varianta testovacího konektoru nebyla potřeba.

Neověřeno: průchod nad zdrojem převodu s reálnými daty (`8sxn-s…`) —
zdroj dat potřebuje `ds-upgrade` (sloupce `create_key` a `scope_added`,
nové stavy, texty a akce). Po něm body „Hotovo když“ ručně.

Známé meze: seznam Položky map čte plán převodu mapy pro každou stránku,
na které je schválené „založit“ (štítek Konflikt) — u map s tisíci
položek to stojí jedno čtení plánu na požadavek.
