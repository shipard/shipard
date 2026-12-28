# Task: Převod — průvodce rozsahem a výběr účtu v řádku (#225 D1, D9)

**Stav:** hotovo — 2026-12-28 (#225 D1, D2, D8, D9); ověřeno integračními testy nad testovacím konektorem a ručně v prohlížeči na volném zdroji dat, nad zdrojem převodu s reálnými daty zatím neověřeno (odchylky od zadání na konci)

**Issue:** #225 (D1, D2, D8, D9), #185 (D38, D82, D95, D97, D98), #172 (D12–D14, D19), #194 (D1–D5)

**Cíl:** Uživatel vybere rozsah převodu v jednom dialogu, který hned ukazuje,
co se stane, a účty doplní výběrem přímo v řádku. Po tomto tasku:

- akce „Co chci převést“ nahradí dialog Úvodní nastavení (D1);
- stránka Převod dat řekne, co se převádí, a vynechané oblasti sbalí pod
  „Mimo rozsah“ (D2, D8);
- staré účty se rozhodují v seznamu otevřeném z kroku Účetní rozvrh (D9);
- poslední karta stránky je „Doplnit účty položek“, tentýž výběr mají
  Položky ve filtru „Účetní bez účtu“ (D9).

Kvůli tomu jádro dostane dvě obecné věci, které neznají převod: **živý dialog
akce** a **výběr v buňce**. Modul dál nemá vlastní komponentu ani endpoint.

**Předpoklad:** hotový `tasks/import-scope-rules.md` (`ScopeResolver`,
`ScopeSetup`, `need`, prázdné odkazy).

## Před implementací přečti

- issue #225 včetně mockupu
- `docs/frontend.md` (Akce záznamu z modulů, Sdílený spouštěč akcí, Stránka
  modulu), `docs/modules.md` (`recordActions`, `pages`), `docs/viewer-grid.md`
  § 3 a § 4, `docs/rest-api.md`, `docs/design-system.md` (dialogy, dotykové
  cíle), `docs/import-converter.md` § 7
- jádro: `src/Core/RecordAction/`, `src/Api/Controller/RecordActionController.php`,
  `LookupController.php`, `ViewerController.php`, `src/Core/Page/PageContract.php`,
  `src/Api/ReadOnlyPolicy.php`
- frontend: `viewer/RecordActionDialog.svelte`, `recordActionRequest.js`,
  `actions/ActionHost.svelte`, `ui/Modal.svelte` (`side`, `sideColumns`),
  `ui/SegmentedControl.svelte`, `ui/LookupInput.svelte`,
  `utils/lookupSearch.js`, `viewer/ViewerGrid.svelte`,
  `content/ContentBlock.svelte`
- `modules/imports/core/src/`: `Actions/SetupAction.php`,
  `Actions/ApproveEntryAction.php`, `Ui/ConversionPage.php`, `Ui/Page/*`,
  `Ui/MapEntriesViewer.php`, `Maps/EntryDecisions.php`, `Maps/SourceYears.php`,
  `Overview/NextStep.php`
- `modules/economy/items/src/ItemsViewer.php`, `ItemDocument.php`,
  `modules/economy/accounting/src/AccountsLookup.php`

## Rozhodnutí k designu (potvrzená 2026-12-28, #225)

- ✓ **D1** Průvodce „Co chci převést“: co převést, odkud vzít podklady,
  období; průběžně ukazuje, co se převede, co doplní Shipard a co se vynechá.
- ✓ **D8** Rozsah jde později změnit stejným dialogem.
- ✓ **D9** Staré účty se rozhodují z kroku Účetní rozvrh, doplnění účtů
  položek je poslední část stránky Převod dat, výběr je přímo v řádku.

## Upřesnění pro implementaci

### U1 — Živý dialog akce (jádro)

Akce může implementovat rozhraní `LiveRecordAction`:

```php
interface LiveRecordAction extends RecordAction
{
    /** Popis dialogu pro rozepsané hodnoty. Nic nezapisuje. */
    public function describeFor(string $table, array $record, array $values, RecordActionContext $context): RecordActionDescriptor;
}
```

Popis v detailu pak nese `dialog.live: true`. Při každé změně pole pošle
klient hodnoty na `POST /_ui/record-action/{table}/{id}/{akce}/describe`
a dostane nový `dialog`.

- Endpoint má stejné kontroly jako provedení (tabulka, `adminOnly`,
  záznam, `available()`), hodnoty jen přetypuje podle polí, povinnost
  nekontroluje. Akce bez rozhraní = 404. Neloguje hodnoty. V
  `ReadOnlyPolicy` zůstává zakázaný (výchozí 403).
- Odpovědi se číslují, platí jen poslední. Odeslat jde, až když poslední
  změna má odpověď. Při chybě zůstane poslední popis, dialog ji ukáže
  a odeslání je zablokované do dalšího pokusu.
- Fokus a rozepsaná hodnota přežijí překreslení (klíč pole = `id`).
- Při odeslání server složí popis znovu přes `describeFor()` s poslanými
  hodnotami a validuje proti němu. U zakázaného pole platí hodnota serveru,
  ne klienta.

Dialog a pole dostanou (platí i pro neživé dialogy):

| Kde | Klíč | Význam |
|---|---|---|
| dialog | `size: "wide"` | šířka 67,5rem se dvěma sloupci; pod 48rem pod sebou |
| dialog | `side` | bloky obsahu vpravo, jen `DetailContent::SHARED_TYPES` |
| pole | `group` | nadpis skupiny; pole téže skupiny jdou za sebou |
| pole | `disabled`, `value`, `disabledReason` | zakázané pole, hodnota od serveru a důvod pod ním |
| pole | `indent` | pole podřízené předchozímu |
| pole | `meta` | krátký text vpravo (počet) |
| `select` | `display: "segmented"` | volby jako `SegmentedControl` (nejvýš čtyři) |

Zakázané pole ukazuje hodnotu serveru, **vlastní volbu uživatele si dialog
pamatuje** a vrátí ji, až pole zase povolí: kdo měl Osoby vypnuté a zapne
a vypne Doklady, má Osoby zase vypnuté.

### U2 — Průvodce „Co chci převést“ (D1)

`Actions\ScopeAction` (id `scope`) na zdroji převodu nahradí `SetupAction`,
včetně míst, kde ji volá Další krok a karta Úvodní nastavení.

**1. Co převést** — zaškrtávací pole z oblastí plánu s `scope.choice`
v pořadí plánu, tedy i Smlouvy, když je modul má. Popis oblasti dává plán,
počet mapa. Doplňky (`extraOf`) jsou podřízené pod svou volbou a jsou vidět,
jen když je zapnutá. Volba `forced` je zapnutá a zakázaná s důvodem
„Potřebují to Doklady“.

**2. Odkud vzít podklady** — Účtový rozvrh, Druhy položek, Číselné řady,
každé jen když je v rozsahu: „Výchozí Shipardu“ / „Ze starého Shipardu“.

**3. Období** — „Doklady převést od roku“ jen s Doklady, „Osoby a položky
používané od roku“ s volbou „Všechny“, jen když je v rozsahu mapa se
statistikou. Rok používaných pozdější než rok dokladů server nenabídne.

**Vpravo „Co se stane“** — skupiny Převede se ze starého Shipardu, Doplní
Shipard, Vynechá se; u každé oblasti důvod z `ScopePlan`. Pod nimi hlášky:
bez Dokladů s Položkami „Účetní položky se převedou i bez účtu. Účty doplníš
potom ze seznamu.“; při změně rozsahu, co se podle `ScopeSetup::plan()`
zahodí nebo bude chtít Přestavět z rozhodnutí. Bez jediné volby odeslat
nejde.

Výchozí hodnoty:

- zdroj s rozsahem → uložený rozsah a skutečné způsoby;
- zdroj s `scope = NULL`, kde už je nějaký způsob rozhodnutý → volby podle
  oblastí, které nejsou `skip`, a dosavadní první rok pro obě období;
- jinak žádná volba, podklady „Výchozí Shipardu“ (Číselné řady „Ze starého“),
  oba roky poslední rok zdroje. Doplňky podle návrhu zdroje (#185 D82),
  je-li už znám; jinak zapnuté Střediska a Pokladny.

Počty jen z toho, co je spočítané (poslední obnova map), a jen pro rok, pro
který statistika platí. Jinak pole počet nemá. **Popis dialogu nikdy
neprochází surovou vrstvu**, jediné čtení ze zdroje jsou roky.

Odeslání volá `ScopeSetup::apply()`. Změna, která zahodí rozhodnutí nebo
převedená data, má v dialogu povinné zaškrtnutí s tím, co se stane.

### U3 — Stránka Převod dat (D2, D8)

- Podtitul: „Převádí se: Osoby, Položky“ a „Používané od roku 2026,
  s výchozím účtovým rozvrhem Shipardu“. Akce hlavičky „Změnit výběr“.
- Krok jen z oblastí mimo rozsah se nekreslí a pořadová čísla karet jdou bez
  mezer. V kartě kroku se neukazují ani jednotlivé vynechané oblasti.
- Poslední karta „Mimo rozsah“, sbalená a tlumená: věta se jmenným seznamem
  a akce „Přidat do převodu“ (tentýž průvodce).
- Další krok u zdroje bez rozsahu a bez roku: „Vyber, co chceš převést.“
- Po dokončení: „Převod je hotový.“, a když zbývají položky bez účtu,
  „Zbývá doplnit účet u {count} účetních položek. Můžeš to udělat kdykoli.“
- Seznam oblastí a jejich detail zůstávají úplné, vynechané v nich jsou.
- Zdroj s `scope = NULL` vypadá jako dnes, jen s akcí „Změnit výběr“.

### U4 — Výběr v buňce (jádro)

Buňka gridu i sloupec bloku `table` smí místo textu nést výběr:

```json
{
    "choice": {
        "action": { "id": "imports.core.chooseTarget", "target": { "table": "imports_core_map_entries", "recordId": 15 } },
        "field": "target",
        "lookup": { "table": "economy_accounting_accounts", "filter": { "account_level": 4 }, "prefer": { "number_prefix": "518" } },
        "value": null,
        "resolved": null,
        "placeholder": "Vyber účet"
    }
}
```

- Kreslí ji jedna komponenta `ui/ChoiceCell.svelte` nad `LookupInput`
  v obou místech. `prefer` = filtr pro prázdné hledání: po otevření jsou
  vidět jen účty pod 518, psaním se hledá v celém rozvrhu.
- Výběr zavolá **akci záznamu** s `{values: {[field]: id}}` — stejná práva,
  validace a log jako odjinud; žádné zapisování buněk mimo akce. Akce má
  pole nového typu `lookup` (`RecordActionField::lookup()`, jen celé kladné
  id), takže z detailu jde spustit i dialogem.
- Po úspěchu se **řádek na místě překreslí a zůstane**, i když už filtru
  neodpovídá, a fokus přejde na další nevyřízený výběr. Seznam se znovu
  načte až změnou filtru, hledání nebo obnovou.
- Řádek vrací `GET /_ui/viewer/{id}/rows/{recordId}?layout=grid`; viewer
  s výběrem implementuje `gridRecord(int $id): ?array`. U bloku `table`
  vrátí akce novou buňku v poli `choice` výsledku.
- Chyba 422 se ukáže u buňky a výběr se vrátí na původní hodnotu. Běžící
  buňka je zakázaná, ostatní ne.
- Klik do výběru neoznačí řádek a neotevře detail. Klávesnice: Tab mezi
  výběry, Enter otevře nabídku, Esc zavře. Popisek pro čtečky je název
  sloupce a řádku.
- `PageContract` a kontrola gridu odmítnou výběr bez akce, pole nebo
  lookupu. Ve zdroji dat jen ke čtení a bez práva na akci pošle server
  prostý text.

### U5 — Rozhodnutí účtů (D9)

Seznam Položky map (`MapEntriesViewer`), otevřený z kroku Účetní rozvrh
odkazem „Rozhodnout účty“ s filtry mapa a „K výběru“:

- Sloupec Cíl je výběr u mapy, jejíž oblast má v cílové tabulce lookup
  a jejíž položky jdou rozhodovat (oblast není zamčená, rozhodnutí nedává
  plán). `prefer` dává `proposeByPrefix` z plánu. Platí pro všechny takové
  mapy, ne jen pro účty.
- Akce `chooseTarget` (nová, tabulka `imports_core_map_entries`) převede id
  na `@klíč`, rovnou schválí „zmapovat“ přes `EntryDecisions` a přepočítá
  `need`.
- Filtr Potřeba: Potřebné / S návrhem / K výběru / Ostatní. Bez `scope`
  se nenabízí.
- Sloupec „Použito v“ — kolik položek převáděných oblastí na účet odkazuje.
  Počítá se při přepočtu `need` a ukládá vedle něj (`need_count`).
- Důvod u účtu bez návrhu: „Vyber z {count} účtů pod 518“.
- Akce Schválit na řádku s návrhem a „Schválit návrhy“ v detailu mapy
  zůstávají; odkaz zpět na Převod dat jde z hlavičky seznamu.

### U6 — Doplnit účty položek (D9)

**Karta** „Doplnit účty položek“ je poslední krok stránky před Mimo rozsah.
Ukáže se, když jsou Položky převedené a převádějí se bez Dokladů (U8
prvního tasku). Není to krok plánu: na dokončení převodu nemá vliv.

- Tělo: tabulka Kód, Název, Účet ve starém Shipardu, Účet (výběr), nejvýš
  50 řádků; pod ní „Zobrazit všechny v Položkách“. Seřazeno podle starého
  účtu, aby šly stejné případy za sebou.
- Text: „Doklad s takovou položkou se nezaúčtuje správně, dokud účet
  nedoplníš.“
- Bez zbývajících položek je hotová s textem „Všechny účetní položky mají
  účet.“
- V detailu karty počet pravidel účtování přeskočených kvůli chybějícímu
  účtu, s odkazem na Druhy položek.

**Položky** (`economy.items`): filtr „Účetní bez účtu“ (`account` =
`missing`, živé položky druhu Účetní s prázdným účtem), grid layout se
sloupci Kód, Název, Druh, Cena, Účet; výchozí zůstává seznam a odkaz z karty
otevírá grid. Účet je výběr jen u účetních položek ve stavu, kdy jde
záznam uložit. Akce `setAccount` patří modulu `economy.items` a ukládá přes
dokument položky (`ItemDocument` hlídá, že účet je aktivní analytický).

Sloupec se starým účtem je jen na kartě převodu — Položky o převodu nevědí.

### U7 — Dokumentace a nápověda

- `docs/modules.md` (`LiveRecordAction`, klíče dialogu, pole `lookup`,
  výběr v tabulce), `docs/frontend.md` (živý dialog, `ChoiceCell`),
  `docs/viewer-grid.md` (buňka `choice`, co z výhledu inline editace je
  hotové), `docs/rest-api.md` (dva endpointy), `docs/design-system.md`
  (široký dialog, výběr v řádku a dotyk).
- `docs/import-converter.md` § 7, `modules/imports/core/README.md`,
  `modules/economy/items/README.md`.
- `help/import-dat/`: jak vybrat, co převést, jak rozsah změnit, jak doplnit
  účty; nápověda Položek: filtr a doplnění účtu.
- Texty v katalozích česky a anglicky. Řádek v `tasks/README.md`,
  `scripts/tasks-index.py`, `scripts/help-index.py`.

## Testy

PHPUnit jen s úzkým `--filter`. Integrační testy jen na zdroji dat třídy
`free`.

- **`RecordActionControllerTest`**: `describe` živé × běžné akce (404),
  práva, nic nezapíše; odeslání s hodnotou zakázaného pole od klienta vezme
  hodnotu serveru; pole `lookup`.
- **`RecordActionFieldTest`**, **`RecordActionDescriptorTest`**: nové klíče, `side` mimo
  sdílené typy je výjimka, `segmented` nad čtyři volby je výjimka.
- **`ReadOnlyPolicyTest`**: `describe` zakázané, řádek gridu povolený.
- **Frontend** (`frontend/tests/Unit/`): pořadí odpovědí živého dialogu,
  návrat vlastní volby po povolení pole, tělo požadavku; stavy
  `ChoiceCell` (běží, chyba, návrat hodnoty), posun na další nevyřízený.
- **`ScopeActionTest`** (nový, integrační): pole a souhrn pro Osoby
  a Položky, Doklady (vynucené volby), Smlouvy s modulem Budovy i bez něj;
  výchozí hodnoty ve třech případech U2; popis nečte surovou vrstvu kromě
  roků; změna rozsahu s převedenými daty žádá potvrzení.
- **`ConversionPageTest`**: podtitul, číslování karet bez vynechaných kroků,
  Mimo rozsah, karta účtů ve stavech čeká / zbývá / hotovo, `scope = NULL`.
- **`MapDecisionsTest`**, **`ImportUiTest`**: `chooseTarget`, zamčená oblast
  výběr nenabídne, filtr Potřeba, „Použito v“.
- **`ItemsViewerTest`**: filtr, grid, výběr jen u účetních položek;
  `setAccount` odmítne syntetický a archivovaný účet.
- **Ručně v prohlížeči** na zdroji dat třídy `free`: průvodce na počítači
  a na telefonu, klávesnicí celý seznam účtů, světlý a tmavý režim.

## Kroky (commit strategie)

1. `feat(core): živý dialog akce záznamu (#225 D1)` — U1.
2. `feat(core): výběr v buňce gridu a tabulky (#225 D9)` — U4.
3. `feat(imports): průvodce Co chci převést (#225 D1, D8)` — U2.
4. `feat(imports): Převod dat podle rozsahu (#225 D2)` — U3.
5. `feat(imports): rozhodnutí účtů v řádku (#225 D9)` — U5.
6. `feat(items): účetní položky bez účtu (#225 D9)` — U6.
7. `docs: průvodce převodem a výběr v řádku, nápověda (#225)` — U7,
   hlavička tasku.

Commit a push dělá člověk.

## Hotovo když

- [x] Převod Osob a Položek na výchozí osnovu jde celý odklikat ze stránky
      Převod dat, bez příkazové řádky.
- [x] Průvodce při každé změně řekne, co se převede, doplní a vynechá,
      a potřebnou oblast nedovolí vypnout.
- [x] Účty jdou vybrat v řádku jen klávesnicí, řádek po výběru nezmizí.
- [x] Karta Doplnit účty položek a filtr v Položkách ukazují stejný počet.
- [x] V jádru ani ve frontendu není nic, co by znalo import nebo účty.
- [x] Zdroj rozpracovaný před změnou jde dokončit bez průvodce.
- [x] Testy výše zelené, frontend sestavený, `tasks-index.py --check`,
      `help-index.py --check`, `check-sensitive.py` projdou.
- [x] Docs a nápověda odpovídají kódu, hlavička tasku aktualizovaná.

## Pasti

- **Závislosti počítá jen server.** Žádná kopie pravidel plánu ve frontendu,
  ani „jen pro rychlejší odezvu“.
- **`describe()` běží při každém vykreslení detailu** a výjimka v něm akci
  tiše vynechá. Nic pomalého a žádná závislost na tom, že zdroj odpovídá.
- **Karta účtů a „hotovo“:** karta nesmí vrátit převod mezi nedokončené ani
  držet Ostrý provoz.
- **`target_ref` je klíč, ne id.** Lookup vrací id, uložit se musí
  `@klíč` (#185 D29), jinak rozhodnutí nepřežije přestavbu.
- **Účty doplněné na kartách nepřežijí Přestavět z rozhodnutí**, výběr
  v mapě účtů ano. Dokud oblast Účty není zamčená, karta na to upozorní
  a odkáže na Rozhodnout účty.
- **Nabídka výběru v gridu** se nesmí oříznout rolovací oblastí tabulky.

## Mimo rozsah

- Obecná editace buněk (text, čísla, víc sloupců), hromadný výběr pro víc
  řádků najednou.
- Účtování prodejních položek na jiné tržbové účty — otevřené v #225.
- Vlastní firma a bankovní účty z Nastavení — #226.

## Upřesnění při implementaci

Jádro:

- **Živý dialog:** `describeFor()` dostává rozepsané hodnoty jako skaláry
  podle id pole, nepřetypované. Navíc proti zadání klíče **`deferred`**
  (popis v detailu jen zástupný, skutečný si dialog vyžádá při otevření —
  průvodce tak při vykreslení stránky nečte surovou vrstvu)
  a **`submitDisabled`**. Dva sloupce širokého dialogu jsou v těle
  dialogu, ne ve sloupci `side` modalu.
- **Výběr v buňce:** `ChoiceCell` stojí nad `Popover` a sdíleným hledáním
  lookupu, ne nad `LookupInput` — jeho nabídku by rolovací oblast gridu
  ořízla. Úspěšný výběr je tichý. Výška prvku je z tokenu
  `--shpd-control-height-sm`.
- Cíl akce `open_viewer` smí nést `layout`; lišta vieweru provede
  navigační akci (`kind`) sdíleným spouštěčem akcí.

Průvodce a stránka:

- Texty říkají „ze starého systému“, ne „ze starého Shipardu“ — doplněk je
  obecný. Souhrn má čtvrtou skupinu „Vyřešíš v průběhu převodu“; podklad
  plněný ručně má třetí volbu Ručně; vynucená volba se uloží jako vybraná;
  potvrzení změny má v id otisk změny.
- Plán nese u `scope` navíc `description` a `preselected`.
- `SetupAction` a `Maps\SourceSetup` zanikly i s testy.
- Podtitul stránky je jeden řádek; akce Přidat do převodu je v těle karty
  Mimo rozsah (tlumená karta nemá tlačítko v hlavičce); oblast mimo rozsah
  přepnutá na jiný způsob zůstává ve svém kroku.

Rozhodnutí účtů (U5):

- Oblast s výběrem označuje plán (`targetChoice`) — viewer registr lookupů
  nezná; test nad stromem hlídá shodu s tabulkami, které lookup mají.
- Výběr mají i položky s návrhem a schválené „zmapovat“. Akce cíl
  neomezuje podmínkou lookupu. Filtr Potřeba je bez vybraného rozsahu
  skrytý, ne vynechaný. „Použito v“ je prázdné, kde se potřeba z odkazů
  nepočítá.

Účty položek (U6):

- Akci `setAccount` deklaruje `economy.accounting` nad tabulkou položek
  (sloupec účtu je jeho rozšíření) a není jen pro správce; pravidlo „bez
  účtu“ je třída `ItemsWithoutAccount` v `economy.items`.
- „Stav, kdy jde záznam uložit“ = Koncept, V pořádku, V opravě.
- Sloupec karty je „Účet ve starém systému“. Čekající karta má větu
  v těle; proč účet doplnit, říká podtitul. Nad 50 položek karta řekne,
  kolik jich ukazuje. Po výběru na kartě se počet „Zbývá“ srovná až při
  dalším načtení stránky.
- Stavy karty zbývá / hotovo testuje `ItemsAreaTest` (má připravený převod
  Položek), větu po dokončení `NextStepNoticeTest`; `ConversionPageTest`
  ověřuje umístění karty a čekající stav.

Ověřeno v prohlížeči na volném zdroji dat s testovacím konektorem: celý
převod Osob a Položek na výchozí osnovu odklikaný ze stránky Převod dat,
průvodce na počítači i telefonu, výběr účtu jen klávesnicí, světlý
i tmavý vzhled.

Neověřeno: průchod nad zdrojem převodu s reálnými daty a soukromým
konektorem — zdroje dat v režimu převodu potřebují `ds-upgrade` (sloupec
`need_count`, nové texty, plán a akce). Integrační test soukromého
konektoru, který volal zaniklou akci Úvodní nastavení, je potřeba přepsat
na průvodce.
