# Task: Pravidla účtování — výchozí pravidlo a upozornění podle masek předpisu (#197 U25, U26)

**Stav:** hotovo — #197 U25, U26 (nález N2 z ověření etapy 2b)

**Issue:** #197 (D5, U12, U22, U25, U26); nález N2 v
`tasks/accounting-rules-surroundings.md` § Výsledek ověření

**Cíl:** Výchozí pravidlo (pravidlo bez podmínek) a upozornění Chybí výchozí
pravidlo se budou řídit maskou předpisu, ne celou syntetikou:

- výchozí pravidlo se uplatní jen tam, kde předpis vede na holou syntetiku
  a engine by jinak vybral první analytiku podle čísla (602, 311) — ne na
  delší masky a přesné účty (3149, 261100),
- upozornění hlásí jen takové syntetiky; přesný účet (261100) a analytiky,
  které předpis vybírá delší maskou (3149 → 314900), nehlásí.

Dnes upozornění na zdroji `8yft` hlásí 261, 314, 324, 518, 548, 648 a u 314
a 324 radí založit výchozí pravidlo, které by podle U12 převzalo i řádky
masky 3149 / 3249 (zálohy s DPH).

**Předpoklad:** `tasks/accounting-rules-surroundings.md` (hotovo).

## Před implementací přečti

- #197 — D2, D5, U12, U22, U25, U26
- `tasks/accounting-rules-surroundings.md` — § Výsledek ověření, nález N2
- `modules/economy/accounting/src/AccountingEngine.php`
  (`resolveCategoryAccount()`), `AccountingRuleSet.php`,
  `AccountingRuleMatcher.php` (`select()`, `matchKey()`),
  `AccountingRules.php` (`ruleSynthetics()`, nově `ruleMasks()`),
  `Checks/RulesDefaultMissingCheck.php`, `AccountMaskResolver.php`
- `config/accountingRules.cz.jsonc` — `accounts` (`costs`, `advances.*`,
  `cash.transit`, `rounding.*`) a `chartOverrides`
- testy: `AccountingRuleMatcherTest`, `AccountingEngineRulesTest`,
  `Checks/RulesDefaultMissingCheckTest`, `AccountingRulesTest`,
  integrační `AccountingRulesEngineTest`

## Rozhodnutí (U25, U26, potvrzeno 2026-12-09)

- **U26** — pravidlo bez podmínek se uplatní jen na řádek deníku, jehož
  **první maska řetězu** (tatáž, ze které U12 bere syntetiku) je přímo
  syntetika (tři znaky). U delší masky a přesného účtu se výchozí pravidlo
  přeskočí a účtuje se maskou; pravidla s podmínkami se uplatní dál podle
  U12 (i na 3149).
- **U25** — upozornění Chybí výchozí pravidlo hlásí syntetiku, když ji
  předpis v kroku, na který se pravidla uplatní (D2), používá jako holou
  masku a ta k dnešku najde **víc než jednu** aktivní analytiku — bez
  analytik, které pokrývá delší maska téže syntetiky z týchž kroků
  předpisu. Jeden nález na syntetiku; text jmenuje masku a účet, na který
  dnes vede. Delší masky a přesné účty se nehlásí (výchozí pravidlo na ně
  podle U26 nepůsobí).

## Co je potřeba udělat

1. **Engine a výběr pravidla (U26):**
   - `resolveCategoryAccount()` předá výběru, jestli je první maska řetězu
     holá syntetika (`strlen === 3`); matcher pak pravidlo bez vyplněných
     podmínek (prázdný seznam priorit) u jiné masky nevybere,
   - docblock enginu, matcheru a § 5a `docs/accounting.md` (výchozí
     pravidlo),
   - testy: výchozí pravidlo 602 platí pro masku 602; výchozí pravidlo 324
     nepůsobí na řádek masky `["3249", "324"]`, pravidlo 324 s podmínkou
     ano; přesný účet (261100) výchozí pravidlo nepřebije.
2. **Upozornění (U25):**
   - `AccountingRules` vrátí pro kroky z D2 všechny masky předpisu
     (i prvky řetězů) seskupené podle syntetiky, ne jen první masku,
   - `RulesDefaultMissingCheck`: syntetika jen s holou maskou; počet
     aktivních analytik masky (úroveň 4, živý stav, platnost k dnešku) bez
     těch, které začínají delší maskou téže syntetiky; nález při > 1 a bez
     výchozího pravidla; `currentAccount` z holé masky,
   - testy: 518 s víc analytikami hlásí; 314 s maskami `314` a `3149`
     a analytikami 314100, 314900 nehlásí; přesný účet 261100 nehlásí;
     výchozí pravidlo nález ruší.
3. **Dokumentace a nápověda:**
   - `docs/accounting.md` § 5a — výchozí pravidlo (U26), upozornění (U25),
   - `help/uctarna/pravidla-uctovani.md` — kde výchozí pravidlo platí
     (jen tam, kde by se jinak účtovalo na první analytiku; zálohy s DPH
     a pevné účty předpisu ne), text upozornění,
   - `**Stav:**`, `python3 scripts/tasks-index.py`.

Commit: `fix(accounting): výchozí pravidlo a upozornění podle masek předpisu (#197 U25, U26)`

## Mimo rozsah

- upozornění na delší masky, které najdou víc analytik (ve standardním
  předpisu nejsou)
- změna U12 pro pravidla s podmínkami

## Hotovo když

- [x] výchozí pravidlo nepůsobí na delší masky a přesné účty, pravidla
      s podmínkami ano
- [x] upozornění hlásí jen holé masky s víc analytikami podle U25
- [x] testy podle kroků 1–2, úzké filtry, celá sada na konci
- [x] dokumentace a nápověda podle kroku 3, `Stav:` a index

## Ověření (zdroj dat `free`)

1. `alerts-run --check=economy.accounting.rules_default_missing` na `8yft`
   hlásí 518, 548, 648; 261, 314 a 324 ne.
2. Výchozí pravidlo 324 a faktura vydaná s odpočtem zálohy s DPH →
   řádek masky 3249 zůstane na 324900; odpočet zálohy bez DPH (maska 324)
   jde na cíl výchozího pravidla.

## Výsledek ověření (2026-12-09, `8yft`)

1. `alerts-run` hlásí 518 (11 analytik), 548 (4) a 648 (3); nálezy 261,
   314 a 324 z dřívějšího běhu se vyřešily (314 a 324 mají mimo `3149…` /
   `3249…` jedinou analytiku, 261 vede jen na přesný účet 261100).
2. Integrační `AccountingRulesEngineTest::testDefaultRuleOnlyForBareSyntheticMask`:
   výchozí pravidlo 324 → odpočet zálohy s DPH zůstává na 324900 bez
   pravidla, odpočet bez DPH jde na cíl pravidla s `account_rule`. Bez
   opravy v enginu test padá (řádek 324900 chybí).

## Doplnění: analytiky účetních položek (2026-12-09)

Po ověření hlásilo upozornění na `8yft` 518, 548 a 648, ale všechny jejich
analytiky jsou účtem některé účetní položky a řádek s účetní položkou jde
krokem `accountSrc: item` přímo na účet položky — maskou 518 se tam
neúčtovalo nic, maskou 548 / 648 jen zaokrouhlení na účet položky
Zaokrouhlení. Upozornění proto nepočítá ani analytiky, které jsou účtem
živé účetní položky (rozhodnutí doplnit do #197 k U25). Průzkum všech
zdrojů dat na dev serveru: ukázkové sady bez nálezu, na kopiích zůstává
hlavně 602 (prodej služeb maskou do víc analytik) a jednotlivě 311, 518,
548, 648; zdroj bez účetních položek se nemění.

Holá maska, která je jen záložním prvkem řetězu (`324` v `["3249", "324"]`),
se za holou nepočítá — výchozí pravidlo na takový řádek podle U26
nepůsobí.

## Ověření v chatu (2026-12-09)

Testy (`AccountingRuleMatcher|AccountingEngineRules|RulesDefaultMissingCheck|AccountingRulesTest`,
`tests/Unit/Module/Economy/Accounting`, integrační `tests/Integration/Accounting`
na `blkm`, `testRuleAlertChecks` a `testDefaultRuleOnlyForBareSyntheticMask`
na `4l3j`) prošly; `alerts-run` na `8yft` bez nálezu. U26 v enginu
odpovídá rozhodnutí.

**Nález N3 — doplnění o účetní položky nesedí s výběrem masky.** Engine
dál bere první analytiku masky podle čísla, i když je účtem účetní položky;
upozornění ji ale do počtu nepočítá. Řádek se službou, která není účetní
položkou (pohyb nákup služeb), proto jde na 518100, i když upozornění mlčí:
když jsou všechny analytiky 518 na účetních položkách, i ve smíšeném
případě (518100 na účetní položce, 518999 bez ní → počet 1, engine přesto
účtuje na 518100).

**Rozhodnutí (2026-12-09, #197):** doplnění o účetní položky zůstává
(U25 — doplnění); N3 je otevřený problém se směrem řešení: upozornění
podle skutečného účtování — řádek deníku ponese, že účet vybrala maska
jako první analytiku z několika, a upozornění nahlásí syntetiku, jen když
se tak v otevřeném období opravdu účtovalo.
