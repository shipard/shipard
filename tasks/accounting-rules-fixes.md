# Task: Pravidla účtování — změna stavu pravidla s neplatným cílem (#197 U19)

**Stav:** hotovo — #197 U19 (2026-12-09): `AccountingRuleDocument::validate()` validuje jen změnu dat a obnovu z archivu nebo koše, testy, dokumentace a nápověda; ruční ověření nad zdrojem `free` (§ Ověření) zbývá

**Issue:** #197 (U9, U14, U19); nález N1 v `tasks/accounting-rules-core.md`
§ Výsledek ověření

**Cíl:** Pravidlo účtování, jehož cílový účet se archivoval (nebo jehož
hodnota podmínky se vyřadila), půjde otevřít k opravě, archivovat a dát do
koše. Dnes to nejde: tabulka má `stateTransitionsRunDocumentHooks`, přechod
stavu tedy předá dokumentu celý uložený záznam s novým stavem
(`FormController::applyStateTransitionViaDocument()`) a
`AccountingRuleDocument::validate()` ho odmítne celou validací —
`account_invalid`, `condition_value_invalid`. Pravidlo přitom dál platí
a engine účtuje na archivní účet; obejít to jde jen dočasnou obnovou účtu.

**Předpoklad:** `tasks/accounting-rules-core.md` (hotovo).

## Před implementací přečti

- #197 — U9, U14, U19
- `tasks/accounting-rules-core.md` — § Výsledek ověření, nález N1
- `modules/economy/accounting/src/AccountingRuleDocument.php` (`validate()`,
  `normalizeEmpty()`, `findDuplicate()`),
  `modules/economy/accounting/tables/economy_accounting_rules.jsonc`
  (komentář u `stateTransitionsRunDocumentHooks`)
- `src/Api/Controller/FormController.php` — `applyStateTransitionViaDocument()`
- `core.system.docStatesArchive` — povolené přechody (z archivu a koše jen
  do V opravě)
- `tests/Unit/Module/Economy/Accounting/AccountingRuleDocumentTest.php`
- `docs/accounting.md` § 5a, `help/uctarna/pravidla-uctovani.md`

## Rozhodnutí (U19, potvrzeno 2026-12-09)

- **Změna dat** (nové pravidlo, uložení formuláře) — celá validace jako
  dosud (U14).
- **Návrat do živého stavu (10, 40, 80) z archivu nebo koše (70, 90)** —
  celá validace jako u nového pravidla (odkazy i duplicita D4).
- **Ostatní přechody** (mezi živými stavy, do archivu, do koše) — bez
  validace.
- Upozornění na živé pravidlo s neaktivním cílem nebo vyřazenou hodnotou
  podmínky je task 2b (doplnění U18).

## Co je potřeba udělat

1. `AccountingRuleDocument::validate()`:
   - **přechod stavu** = existující pravidlo, `docState` se mění a hodnoty
     pravidla (syntetika, účet, sloupce podmínek z cfgItemu
     `economy.accounting.ruleConditions`, platnost od–do) se shodují
     s uloženými — porovnat po `normalizeEmpty()` (prázdné = NULL), datumy
     jako `Y-m-d`. Nespoléhat na tvar payloadu: přechod přes dokument
     předá celý uložený záznam, volání z kódu může změnit stav i data,
   - přechod z 70 / 90 do živého stavu → celá validace; jiný přechod →
     prázdný výsledek; změna dat (i spolu se změnou stavu) → celá validace,
   - docblock třídy a komentář u `stateTransitionsRunDocumentHooks`
     v `economy_accounting_rules.jsonc` podle U19.
2. Testy v `AccountingRuleDocumentTest`:
   - pravidlo s archivním cílem: 40 → 80, 80 → 40, 40 → 70, 40 → 90 projdou,
   - pravidlo s hodnotou podmínky v koši: 40 → 80, 40 → 70 projdou,
   - uložení dat v 80 s archivním cílem (např. změna poznámky) →
     `account_invalid`; změna cíle na živý účet projde,
   - obnova 70 → 80 a 90 → 80 s archivním cílem → `account_invalid`;
     obnova s duplicitou → `duplicate_rule` (stávající
     `testRestoreFromArchiveChecksDuplicateAgainstStoredValues` zůstane),
   - změna stavu spolu se změnou dat → celá validace.
3. Dokumentace a nápověda:
   - `docs/accounting.md` § 5a, odstavec Validace — kdy validace běží (U19),
   - `help/uctarna/pravidla-uctovani.md`, „Na co narazíš“ — účet pravidla
     se archivoval: zápisy jdou dál na archivní účet; pravidlo **Oprav**,
     vyber nový účet, **V pořádku** a dotčené doklady **Přeúčtovat**,
   - `**Stav:**`, `python3 scripts/tasks-index.py`.

Commit: `fix(accounting): změna stavu pravidla účtování s neplatným cílem (#197 U19)`

## Mimo rozsah

- upozornění na pravidla s neaktivním cílem (2b, U18)
- kontrola při archivaci účtu nebo vyřazení hodnoty podmínky, že je
  používá živé pravidlo
- validace přechodů stavu u jiných tabulek

## Hotovo když

- [x] pravidlo s archivním cílem nebo vyřazenou hodnotou podmínky jde
      otevřít k opravě, vrátit do V pořádku, archivovat a dát do koše
- [x] uložení dat a obnova z archivu nebo koše validují celé pravidlo
- [x] testy podle kroku 2, `--filter 'AccountingRuleDocument'`, pak celá sada
- [x] dokumentace a nápověda podle kroku 3, `Stav:` a index

## Ověření (zdroj dat `free`)

1. Archivuj cílový účet živého pravidla → pravidlo jde otevřít k opravě,
   uložit s novým účtem a vrátit do V pořádku; přeúčtovaný doklad jde na
   nový účet.
2. Pravidlo s archivním cílem jde archivovat i dát do koše; obnova
   z archivu nebo z koše ho s archivním cílem odmítne.

## Výsledek ověření (2026-12-09)

**Testy:** `--filter 'AccountingRuleDocument'` (19), `tests/Unit/Module/Economy/Accounting`
(220) a integrační testy pravidel z `AccountingRulesEngineTest` (3) prošly.

**Funkčně** přes API formulářů na zdroji `8yft` (`free`):

1. Cílový účet živého pravidla archivovaný → pravidlo jde otevřít
   k opravě (40 → 80); uložení s archivním cílem odmítne `account_invalid`,
   s živou analytikou projde; zpět do V pořádku, přeúčtovaný doklad jde na
   nový účet. ✅
2. Pravidla s archivním cílem jdou do koše (40 → 90) i do archivu
   (40 → 70); obnova z koše i z archivu (→ 80) je odmítnutá
   `account_invalid`. ✅
