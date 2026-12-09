# Task: Výchozí číselné řady jdou uložit (kolize čísel místo „%C vyžaduje kód“) a použitý druh dokladu nejde do koše (#197 U7, U8)

**Stav:** hotovo — 2026-12-08; ověřeno (kap. Výsledek ověření)

**Issue:** #197 (D7, U1–U8; komentář s výsledkem ověření etapy 1)

**Cíl:** Dvě drobnosti z ověření druhu dokladu:

1. **Výchozí číselné řady nejdou uložit.** Provisioner zakládá výchozí řady
   (`invno`, `invni`, `invpo`, `invpi`, `cmnbkp`) se vzorcem `%D%y%C%4`
   a prázdným kódem v čísle dokladu (`docTypes[].doc_number_pattern_default`,
   `NumberSeriesProvisioner`). Každé uložení takové řady formulářem skončí
   chybou `required_for_pattern` („Vzorec obsahuje %C — kód řady je
   povinný“) — týká se každého nově založeného zdroje dat a právě na
   výchozích řadách se nastavuje výchozí druh dokladu (D7). Pravidlo přitom
   kolizím čísel nebrání: druhá řada téhož typu se vzorcem `%D%y%4` dává
   stejná čísla jako výchozí řada s prázdným `%C`.
2. **Použitý druh dokladu jde přesunout do koše.** Pak nejde uložit doklad
   ani řada, která ho nese (`DocDocument::validateDocKind()` — `invalid_state`),
   dokud se jim druh nezmění.

**Předpoklad:** `tasks/doc-kinds.md` (hotovo).

## Před implementací přečti

- issue #197 — D7, U1–U8
- `docs/docs-mvp.md` § 5 (Číselné řady — 5.4 Vzorec a placeholders,
  5.6 Provisioner, 5.7 Řady vázané na entitu, 5.8 Kód řady) a nová § 5.9
  (Druh dokladu)
- kód: `src/Core/Numbering/NumberPattern.php` (`validate()`),
  `modules/docs/core/src/NumberSeriesDocument.php` (`validate()`),
  `NumberSeriesForm.php`, `NumberSeriesProvisioner.php`,
  `BoundNumberSeriesProvisioner.php`; `DocKindDocument.php`, `DocKinds.php`,
  `tables/docs_core_kinds.jsonc`
- vzor pro koš: `modules/base/places/tables/base_places_kinds.jsonc`
  (`stateTransitionsRunDocumentHooks`) a `src/PlaceKindDocument.php`
  (`in_use` při přechodu do 90), `src/Api/Controller/FormController.php`
  (`applyStateTransitionViaDocument()`)
- nápověda `help/uctarna/kod-rady-a-registrace.md`,
  `help/uctarna/druhy-dokladu.md`

## Rozhodnutí k designu (potvrzená 2026-12-08, #197)

- **U7 — Čísla řady se nesmí krýt s jinou živou řadou téhož typu.**
  U číselných řad dokladů nahrazuje pravidlo „`%C` vyžaduje kód“: `%C`
  s prázdným kódem je platné (číslo ho vynechá, jak s ním počítá
  číslování). Řada je v kolizi, když se její vzorec po dosazení kódu za
  `%C` (prázdný kód = prázdný řetězec) přesně shoduje se vzorcem jiné
  živé řady (Koncept, V pořádku, V opravě) téhož typu dokladu po stejném
  dosazení. Řady zakázek a druhy smluv Budov pravidlo `%C` beze změny
  drží — jejich provisioning `%C` bez kódu nezakládá.
- **U8 — Použitý druh dokladu nejde do koše.** Přechod do stavu Smazáno
  odmítne `DocKindDocument`, když druh nese hlavička dokladu nebo číselná
  řada (mimo smazané); hláška radí druh jen archivovat. Kontrola
  `invalid_state` u dokladu a řady se smazaným druhem zůstává (import,
  stará data).

## Co je potřeba udělat

### 1. Kolize čísel číselných řad (U7)

- `NumberPattern::validate()` dostane přepínač, zda `%C` vyžaduje kód
  (výchozí ano — řady zakázek a druhy smluv beze změny); `NumberSeriesDocument`
  ho volá bez požadavku na kód.
- `NumberSeriesDocument`: kontrola kolize — jen když ukládaná řada skončí
  v živém stavu; porovnává s ostatními živými řadami téhož `doc_type`
  (bez sebe sama) vzorec po dosazení `doc_number_code` za `%C`. Kolize =
  chyba `number_collision` u pole `doc_number_code` s názvem kolidující
  řady („Čísla dokladů by se kryla s řadou „…“ — doplň nebo změň kód
  v čísle dokladu, nebo vzorec“). Kód chyby `required_for_pattern` se
  u řad dokladů už nehlásí.
- Řady vázané na pokladnu (`%D%C%y%5`, kód = kód pokladny) se kontrolují
  stejně — různé pokladny mají různé kódy, kolize vznikne jen při shodě.
- Provisioner ani vzorce existujících řad se nemění.
- Testy (`NumberSeriesDocument`): výchozí řada s `%C` a prázdným kódem jde
  uložit (i jen změna druhu, názvu, odesílatele); druhá řada téhož typu se
  stejným vzorcem a prázdným kódem = kolize; druhá řada s kódem projde;
  `%D%y%4` proti `%D%y%C%4` s prázdným kódem = kolize; jiný typ dokladu,
  archivovaná a smazaná řada kolizi nedělají; řada ukládaná do archivu se
  nekontroluje; dvě řady pokladen s různými kódy projdou.
  `WorkOrderSeriesDocument` a `ContractKindDocument` dál hlásí
  `required_for_pattern` (stávající testy).

Commit: `fix(docs): číselná řada s prázdným %C jde uložit, hlídá se kolize čísel (#197 U7)`

### 2. Použitý druh dokladu nejde do koše (U8)

- `docs_core_kinds.jsonc`: `"stateTransitionsRunDocumentHooks": true`
  s komentářem (jinak tlačítko Smazat mine kontrolu — vzor druhů míst).
- `DocKindDocument::validate()`: přechod do 90 z jiného stavu u druhu,
  který nese hlavička dokladu nebo číselná řada (obojí mimo smazané) =
  chyba formuláře `in_use` s počty („Druh používají doklady (N)
  a číselné řady (M) — druh jen archivuj.“). Nepoužitý druh do koše jde.
- Testy: unit `DocKindDocument` (použitý dokladem, použitý řadou,
  nepoužitý, už smazaný); přechod přes `FormController` s příznakem
  tabulky — vzor testu druhů míst, pokud existuje.

Commit: `fix(docs): použitý druh dokladu nejde do koše (#197 U8)`

### 3. Dokumentace a nápověda

- `docs/docs-mvp.md` § 5.4 (`%C` s prázdným kódem, kolize čísel), § 5.9
  (koš druhu), tabulkové `.md` řad a druhů
- `help/uctarna/kod-rady-a-registrace.md` — prázdný kód v čísle dokladu
  je v pořádku, hláška o kolizi a co s ní; `help/uctarna/druhy-dokladu.md`
  — použitý druh do koše nejde, archivuj ho (nahradit odstavec o dokladu
  se smazaným druhem)
- `**Stav:**` tohoto tasku a `python3 scripts/tasks-index.py`

Commit: `docs(docs): kolize čísel řad a koš druhu dokladu (#197 U7, U8)`

## Hotovo když

- [x] výchozí řada `invno` zdroje dat s provisioningem jde ve formuláři
      uložit se změnou režimu a výchozího druhu (bez kódu v čísle dokladu)
- [x] druhá řada téhož typu, která by dávala stejná čísla, je odmítnutá
      chybou `number_collision` u Kódu v čísle dokladu
- [x] řady zakázek a druhy smluv `%C` bez kódu dál odmítají
- [x] použitý druh dokladu nejde do koše (tlačítko Smazat i uložení
      formuláře), nepoužitý jde
- [x] testy podle kroků 1 a 2, úzké filtry, celá sada na konci
- [x] dokumentace a nápověda podle kroku 3, `Stav:` a index

## Ověření (zdroj dat `free`)

1. Výchozí řada Faktura vydaná: režim Pevný druh s výchozím druhem →
   uložení projde, nová faktura má druh jen ke čtení.
2. Nová řada Faktura vydaná se vzorcem `%D%y%4` bez kódu → chyba kolize;
   s kódem v čísle dokladu a vzorcem s `%C` projde.
3. Druh použitý na řadě nebo dokladu → Smazat odmítne; nepoužitý druh
   smazat jde.

## Výsledek ověření (2026-12-08, Claude v chatu)

- **Testy:** unit 150 (číslování, řady dokladů, druhy dokladů, řady
  zakázek, druhy smluv, řady pokladen) a integrační test koše druhu —
  prošly.
- **Formuláře přes API** (`/_ui/form`, zdroj dat `free`, krátkodobý klíč
  systémového uživatele, po ověření zrušený):
  1. výchozí řada Faktura vydaná (`%D%y%C%4`, prázdný kód) se uloží
     s režimem Pevný druh a výchozím druhem; nová faktura v ní má druh
     řady jen ke čtení s nápovědou,
  2. nová řada téhož typu se vzorcem `%D%y%4` bez kódu i řada s kódem,
     který už má jiná řada, jsou odmítnuté `number_collision` s názvem
     kolidující řady,
  3. Smazat u druhu použitého dokladem a řadou odmítne `in_use`
     („Druh používají doklady (1) a číselné řady (1) — druh jen
     archivuj.“), nepoužitý druh smazat jde.
- Pozn. k API: uložení celého formuláře stav řady nemění — ze stavu
  V opravě ji vrací až samostatný přechod stavu (jak to dělá tlačítko
  ve formuláři).

