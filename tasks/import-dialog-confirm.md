# Task: Průvodce převodem — potvrzení okna a odkaz z náhledu (#225 D23, D24)

**Stav:** hotovo — 2026-12-30, všechny 4 kroky (U1 chyba zaškrtávátka v dialogu akce je vidět a dialog na ni odroluje, U2 změnu výběru, která něco zahodí, potvrzuje okno před odesláním, U3 z náhledu nálezů vede odkaz na Položky map, U4 dokumentace a nápověda); ověřeno testy nad testovacím konektorem a v prohlížeči nad podvrženým API, ruční průchod na zdroji dat `8sxn-s…` po `ds-upgrade` zbývá (odchylky v „Průběh a odchylky od zadání“)

**Issue:** #225 (D1, D19, D23, D24)

**Cíl:** Dvě místa z ručního průchodu, kde aplikace mlčí:

- Uložit výběr v průvodci **Co chci převést** řekne, že změna něco zahodí,
  a zeptá se. Dnes se tlačítko jen na chvíli vypne a nestane se nic.
- Z okna **Ukázat, co nejde převést** se dá dostat na položku, která převést
  nejde.

**Zjištěno** ručním průchodem na zdroji dat `8sxn-s…` 30. 12. 2026 po
`tasks/import-decisions-fixes.md`. Ostatní body průchodu sedí.

## Před implementací přečti

- `docs/modules.md` (Živý dialog), `docs/frontend.md` (Živý dialog akce,
  sdílený spouštěč akcí), `docs/rest-api.md` (popis dialogu akce)
- `frontend/src/components/viewer/RecordActionDialog.svelte`,
  `recordActionRequest.js`, `ViewerDetailModal.svelte`,
  `ViewerDetail.svelte`, `components/actions/ActionHost.svelte`,
  `components/ui/ConfirmDialog.svelte`, `Checkbox.svelte`
- `src/Core/RecordAction/`, `modules/imports/core/src/Actions/ScopeAction.php`,
  `RebuildAction.php`, `StartOverAction.php`, `Ui/AreasViewer.php`
  (`planContent()`, `entryLink()`)

## Rozhodnutí k designu (potvrzená 2026-12-30, #225)

- ✓ **D23** Změna výběru, která něco zahodí, se potvrzuje v okně po Uložit
  výběr. Zaškrtávátko „Rozumím, co změna zahodí“ z průvodce zmizí.
- ✓ **D24** Název položky v okně Ukázat, co nejde převést otevře položku
  v Položkách map, kde ji jde rozhodnout.

## Upřesnění pro implementaci

### U1 — Chyba u zaškrtávátka je vidět (jádro)

`RecordActionDialog` kreslí chybu u všech typů polí kromě `checkbox`. Server
vrátil 422 s textem k poli, dialog ho zahodil. Týká se i Přestavět
z rozhodnutí a Začít od začátku.

- Chyba pole `checkbox` se kreslí pod ním stejně jako u ostatních polí
  a je s ním svázaná pro čtečky.
- Po neúspěšném odeslání dialog **odroluje na první pole s chybou** a dá mu
  fokus. Chyba mimo pole odroluje na začátek. Platí pro chyby z klienta
  i ze serveru, v běžném i pevně vysokém dialogu.

### U2 — Potvrzení před odesláním (D23)

Zaškrtávátko je poslední pole rolovacího sloupce a objeví se až po změně,
takže ho člověk nevidí.

- Dialog akce dostane nepovinný popis potvrzení: text, popisek tlačítka
  a jméno hodnoty, kterou klient po potvrzení přidá do odeslání. Živý
  dialog ho s každým popisem dostane znovu.
- Když ho dialog má, tlačítko odeslání nejdřív otevře `ConfirmDialog` nad
  dialogem. Zrušit se vrací k rozepsanému výběru beze změny.
- **Pravidlo drží server**: `ScopeAction::execute()` dál chce potvrzení
  s otiskem změny. Bez něj vrátí chybu dialogu, ne chybu pole, které
  v dialogu není. Změnil-li se mezitím stav a otisk nesedí, dialog si řekne
  o nový popis a zeptá se znovu.
- Průvodce: pole `confirm_<otisk>` z polí zmizí. Text okna vyjmenuje, co se
  zahodí — totéž, co dnes říká sloupec Co se stane, jeden zdroj textu:
  rozhodnutí kterých oblastí, komu se sundá Hotovo, kde zůstanou převedené
  záznamy. Tlačítko „Uložit výběr“, titulek „Změna něco zahodí“.
- Změna, která nic nezahodí, se uloží bez okna jako dnes.
- Přestavět z rozhodnutí a Začít od začátku si zaškrtávátko nechávají: mažou
  data vždy a pole je v krátkém dialogu vidět.

### U3 — Odkaz z náhledu detailu (D24)

`AreasViewer::entryLink()` odkaz posílá, ale `ViewerDetailModal` nepředává
obsahu `onAction`, takže z něj zůstane prostý text. A kdyby fungoval,
`open_detail` by otevřel další čtecí náhled bez tlačítek.

- Odkaz nálezu je druhu `open_viewer` na Položky map: mapa oblasti ve filtru
  a otevřený záznam. Seznam se otevře na záložce, kde položka je.
- `ViewerDetailModal` umí nepovinně spustit **navigační** odkazy z obsahu
  (`open_viewer`, `open_page`, `open_panel`, `open_report`): zavře se a akci
  předá hostiteli. Akce záznamu a úpravy dál nenabízí, čtecí zůstává.
- Zapíná to `ActionHost`, ale ne když je náhled otevřený nad dialogem akce
  (`onPeek`) — odchod by zahodil rozepsané hodnoty. Ostatní hostitelé modalu
  se nemění.
- V detailu oblasti otevřeném v agendě Oblasti převodu vede tentýž odkaz na
  totéž místo.

### U4 — Dokumentace

`docs/modules.md`, `docs/frontend.md`, `docs/rest-api.md`,
`docs/alerts.md` a `docs/dashboard.md` (kontrakt `open_detail`),
`docs/import-converter.md` § 7; nápověda `kroky-a-oblasti.md` (změna výběru
po převodu, něco nejde převést). Řádek v `tasks/README.md`, hlavička
a odchylky zde.

## Testy

PHPUnit jen s úzkým `--filter`. Integrační testy jen na zdroji dat třídy
`free`.

- Frontend: chyba u `checkbox` je v DOM a dostane fokus; potvrzení se
  otevře, Zrušit nic neodešle, potvrzení pošle hodnotu; navigační odkaz
  v náhledu zavolá hostitele, nad dialogem akce zůstane textem.
- `ScopeSetupTest`, `ConversionPageTest`: ničivá změna bez potvrzení
  neprojde a řekne proč, s potvrzením projde, se starým otiskem ne; změna
  bez ztrát potvrzení nemá.
- `ItemsAreaTest`: odkaz nálezu míří na Položky map s mapou a záznamem.

## Kroky (commit strategie)

1. `fix(core): chyba zaškrtávátka v dialogu akce je vidět (#225 D23)` — U1.
2. `feat(imports): změnu výběru, která něco zahodí, potvrzuje okno (#225 D23)` — U2.
3. `fix(imports): z náhledu nálezů jde na položku mapy (#225 D24)` — U3.
4. `docs(imports): potvrzení výběru a odkaz z náhledu (#225)` — U4.

Commit a push dělá člověk.

## Hotovo když

- [ ] Změna Druhů položek na „Ze starého systému“ po schválení se zeptá, po
      potvrzení platí a po Zrušit zůstane výběr rozepsaný.
- [ ] Žádný dialog akce neodmítne odeslání bez viditelného důvodu.
- [ ] Z Ukázat, co nejde převést vede název na položku, kterou jde
      rozhodnout.
- [ ] Zdroje dat potřebují `ds-upgrade` — stojí to v odchylkách, pokud
      přibyly texty.

## Průběh a odchylky od zadání

**Zdroje dat potřebují `ds-upgrade`.** Přibyl text `scope.confirm.title`
(titulek okna „Změna něco zahodí“), text zaškrtávátka `scope.confirm`
zanikl. Bez `ds-upgrade` je titulek okna anglicky.

**U2 — potvrzení jde vedle hodnot, ne mezi nimi.** Zadání mluvilo
o hodnotě potvrzení v požadavku. Vstup akce ale neznámý klíč ve `values`
odmítá chybou 400 (`RECORD_ACTION_UNKNOWN_FIELD`) — potvrzení se starým
otiskem by tak skončilo jako chyba požadavku a dialog by nevěděl, že se
má zeptat znovu. Proto:

- Dialog nese `confirm` (`RecordActionConfirm`: jméno, titulek, text,
  řádky, popisek tlačítka); frontend po potvrzení posílá jméno jako
  `confirm` vedle `values` (u multipartu část `confirm`).
- Jádro jméno pustí do akce, jen když se shoduje s popisem složeným pro
  poslané hodnoty (`RecordActionInput::confirmed()`); jiné se nepočítá
  a chybou vstupu není. Pravidlo drží akce — `ScopeAction` bez platného
  potvrzení vrací chybu dialogu (`_form`), ne chybu pole.
- Starý otisk: živý dialog si po odmítnutí řekne o nový popis a nese-li
  jiné jméno potvrzení, otevře okno znovu s novým textem.
- Potvrzení je obecná vlastnost dialogu akce záznamu, ne průvodce —
  umí ho i dialog, který živý není.

**U1 a U2 — testy frontendu.** Frontend nemá testy nad DOM, jen čisté
funkce v Node. Rozhodování je proto v čistých funkcích s testy
(`errorTarget()`, `requestBody()` s potvrzením, `confirmOf()`,
`asksAgain()`, `contentActionAllowed()`, `isNavAction()`,
`detailNavigates()`); fokus, rolování, okno potvrzení a odkaz z náhledu
jsou ověřené v prohlížeči (Playwright) nad skutečným `ActionHost`
a podvrženým API — bez commitovaného scénáře. Co bylo ověřeno: chyba
u zaškrtávátka je v DOM, pole dostane fokus a je vidět i na konci
dlouhého dialogu; okno se otevře, Zrušit a Escape nic neodešlou ani
nepřepočítají, potvrzení pošle jméno vedle hodnot, starý otisk otevře
okno znovu; navigační odkaz náhled zavře a naviguje, nad dialogem akce
zůstává textem.

**U3 — záložka položky jedním dotazem.** Odkaz nálezu nese i záložku
Položek map. Neříká ji druhé pravidlo: `EntryTabs::tabSql()` je `CASE`
nad týmiž podmínkami jako seznam a `AreasViewer` jím přečte záložky všech
zobrazených nálezů najednou (konflikty klíče bere z téhož plánu převodu).
`ItemsAreaTest` ověřuje, že seznam položku na té záložce opravdu má.

- Náhled detailu akce hostiteli zužuje obsah sám (`ContentBlock` prop
  `accepts`) — z náhledu jdou jen navigační odkazy a tlačítka, akce
  záznamu ani další náhled se nekreslí.
- Mezi `open_detail` v obsahu dialogu akce (`side`) a tímto odkazem není
  rozpor: obsah akce smí dál nést jen `open_detail`.

**Ruční průchod zbývá.** Na dev serveru není volný zdroj dat s načteným
snímkem převodu; průchod průvodcem a oknem Ukázat, co nejde převést na
zdroji dat `8sxn-s…` (po `ds-upgrade`) dělá člověk — položky „Hotovo
když“ proto zůstávají neodškrtnuté.

## Mimo rozsah

- Převést znovu jen odemčené oblasti — #230.
