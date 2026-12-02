# Task: Převod — závislé záznamy oblasti a fiskální roky z prvního roku (etapa 3b)

**Stav:** hotovo — 2026-12-02 (#185 D67, D72); ověřeno na dev serveru nad zdrojem převodu `54dw-o…` (`realCopy`) s privátním `connector-fiscal-months.md`: po obnově map byla zamčená oblast Fiskální roky „Zamčeno, cíl neodpovídá“, Převést vše doplnilo k rokům 2025 a 2026 po 14 měsících (1 + 12 + 1, celý rozsah roku, původ `import.oldShipard`), ostatní oblasti beze změny; odvozená rozhodnutí se u zamčené oblasti podle U5 nezměnila (rok 2027 by vyžadoval odemčení)

**Issue:** #185 (D44 obsahem, D67, D70, D72, upřesnění etapy 3)

**Cíl:** Fiskální roky, které převod zakládá, mají **měsíce ze zdroje**.
Rozhodnutí o rocích se **neschvaluje po položkách**, ale odvodí se
z prvního převáděného roku.

Obecný mechanismus pro to jsou **závislé záznamy oblasti**:

- plán je u oblasti deklaruje,
- konektor je dodá ke každé hodnotě,
- Převést je založí a srovná spolu s nadřazeným záznamem, podle původu.

Souběžný privátní task `shipard_old_import:tasks/connector-fiscal-months.md`
dodá měsíce starého Shipardu.

## Před implementací přečti

- issue #185: D67, D70, D72, komentáře k etapě 3 (rozdělení
  a upřesnění, oprava upřesnění 6, etapa 3a hotová) a komentář k 3b
- `tasks/import-areas.md`, `tasks/import-areas-locked-convert.md`
- `docs/import-converter.md` § 2 (konektor, `SourceValue`), § 4
  (převáděné období), § 6a (plán, oblasti, Převést), § 7 (úvodní
  nastavení)
- `docs/table-definitions.md` § Původ záznamu
- kód imports.core:
  - `Connector/` — `SourceValue`, `SourceFiscalYear`, `MapDefinitionRules`
  - `Areas/` — `ConversionPlan`, `ConversionPlanRules`, `PlanArea`,
    `AreaDiff`, `AreaDiffReader`, `AreaDiffGroup`, `AreaConverter`,
    `AreaState`
  - `Maps/` — `MapRefresher`, `MapStore`, `SourceSetup`, `EntryProposer`,
    `EntryDecisions`, `MapEntryDocument`
  - `Actions/` — akce položek a `SetupAction`
- `modules/economy/codebooks/tables/economy_codebooks_fiscal_months.jsonc`
  a `.md`, `FiscalMonthDocument.php`, `FiscalMonthLookup.php`
- testovací konektor `tests/Fixtures/modules/test/importConnector/`
  a fixtury `tests/Fixtures/raw/converter*.sql`

## Rozhodnutí k designu (potvrzená 2026-12-02, #185)

1. **Závislé záznamy obecně.**
   - Plán u oblasti uvede závislé tabulky.
   - Konektor dodá jejich řádky s vlastním klíčem ve zdroji.
   - Převést je založí a srovná s nadřazeným záznamem podle původu.
   - Plán převodu oblasti počítá i jejich rozdíly.
2. **Zmizelý závislý záznam se nemaže.** Je to nález; mazání
   neodkazovaných řádků přijde, až ho praxe bude potřebovat.
3. **Rozhodnutí fiskálních roků se odvodí z prvního převáděného roku.**
   - Od něj dál „založit“, dřívější „nepřevádět“, obojí schválené.
   - Položky jdou jen číst.
   - Změna prvního roku rozhodnutí přepočítá; jde jen u nezamčené
     oblasti.
4. **Neúplné závislé záznamy ve zdroji jsou pojistka.** Hodnotu nejde
   založit, plán převodu ukáže nález a oblast nejde zamknout.
5. **Měsíce starého Shipardu** dodá privátní task (přeložení typů,
   kalendářní rok a měsíc ze začátku, úplnost).

## Upřesnění pro implementaci

### U1 — Závislé tabulky v plánu

Oblast v `conversionPlan.jsonc` dostane volitelné `children`:

```jsonc
"children": [
    { "table": "economy_codebooks_fiscal_months", "foreignKey": "fiscal_year" }
]
```

`ConversionPlanRules` hlídá:

- tabulka existuje, má Document třídu a původ (`RecordLineage::has()`),
- `foreignKey` je sloupec s referencí na `table` oblasti,
- tabulka je v oblasti nejvýš jednou.

**Fiskální roky** dostanou měsíce jako závislou tabulku.

### U2 — Závislé záznamy od konektoru

**`SourceValue::$createChildren`** je typu
`array<string, list<array{key: string, values: array<string, mixed>}>>|null`:

- klíč pole = tabulka z `children` oblasti,
- `key` = klíč závislého řádku ve zdroji: nejvýš 60 znaků, v rámci
  tabulky jedinečný přes celou mapu (stane se z něj `source_ref`),
- `values` = sloupce bez `id`, bez `foreignKey` a bez sloupců původu.

Porušení kontraktu je `LogicException` v obnově map, stejně jako dnes
u neunikátního klíče hodnoty. Tabulka z `children`, kterou konektor
u hodnoty vynechá, znamená „žádné závislé záznamy“.

**`SourceValue::$createBlocked`** (`?string`) říká, proč hodnota nejde
založit, přestože by měla, například že měsíce ve zdroji jsou neúplné.
Je to text pro člověka; `createValues` je pak `null`.

**Uložení:** sloupce `create_children` (`json`) a `create_blocked`
(`varchar(200)`) v `imports_core_map_entries`. Obnova je plní stejně
jako `create_values`.

### U3 — Plán převodu se závislými záznamy

`AreaDiff` pro každý nadřazený záznam, který se zakládá, aktualizuje nebo
je beze změny, srovná jeho závislé řádky. Páruje je podle původu:
`source_kind` = `import.<druh zdroje>`, `source_ref` = klíč závislého
řádku.

| Skupina | Co do ní patří |
|---|---|
| závislé — založit | řádek ze zdroje, ke kterému v cíli není řádek s původem |
| závislé — aktualizovat | řádek s původem, který se liší ve sloupcích z `values` |
| závislé — chybí ve zdroji | řádek s původem pod tímto nadřazeným záznamem, který zdroj už nedodává (nález, D2) |
| blokováno | schválené „založit“ s `create_blocked` (nález s textem od konektoru) |

**Vyrovnaný plán** nesmí mít ani jednu z těchto skupin. Tím se oblast
s neúplnými měsíci nebo se zmizelým měsícem nedostane do `ready` ani do
`done`.

Měsíce v cíli, které **nemají původ** (třeba ručně doplněné), převod
ignoruje.

### U4 — Převést se závislými záznamy

`AreaConverter` v transakci oblasti:

1. založí nebo aktualizuje nadřazený záznam jako dnes,
2. pak jeho závislé řádky cestou Document třídy závislé tabulky
   (`foreignKey` = id nadřazeného záznamu, původ z U3):
   - nejdřív aktualizace, pak nové řádky,
   - pořadí od konektoru.

Chyba validace kteréhokoli řádku vrátí celou oblast, stejně jako dnes.

Zmizelé závislé řádky se nemažou (D2) a výsledek je ukáže jako nálezy.
Zámek měsíce (`locked`) převod nenastavuje ani nemění.

### U5 — Rozhodnutí odvozená z prvního roku

**Plán:** oblast dostane `"decisions": "firstYear"` (dnes jen fiskální
roky). `ConversionPlanRules` hlídá, že jde nejvýš o jednu oblast.

**Pravidlo** (`Maps\FirstYearDecisions`, čistá funkce nad položkami
a `fiscalYears()` konektoru):

| Položka | Rozhodnutí |
|---|---|
| rok, jehož `dateBegin` ≥ začátek prvního převáděného roku (`convert_from`) | schválené `create` |
| rok před ním | schválené `skip` |
| klíč, který `fiscalYears()` nezná | schválené `skip` |

- Navrhovatel je nový `EntryProposer::FirstYear` (`firstYear`, s textem
  v katalogu).
- Bez zvoleného prvního roku zůstanou položky nerozhodnuté a oblast je
  `toDecide`. Další krok radí Úvodní nastavení.

**Kdy se rozhodnutí počítá:**

- při každé obnově map (`MapRefresher`),
- při změně prvního roku (`SourceSetup`, ve stejné transakci).

U zamčené oblasti se rozhodnutí nemění. **Změnu prvního roku**
Úvodní nastavení u zamčené oblasti fiskálních roků **odmítne**
s radou oblast odemknout.

**Položky oblasti s `decisions` jdou jen číst:** akce položek se
nenabízejí a formulář změnu odmítne s textem „O převodu roků rozhoduje
první převáděný rok (Úvodní nastavení)“. Rozhodnutí, která tu dnes
udělal člověk, se při první obnově přepíšou.

### U6 — Testovací konektor

Testovací konektor `testSystem` dostane:

- mapu fiskálních roků s `children` měsíců,
- fixtury `converter*.sql` s tabulkami roků a měsíců: rok standardní
  (1 + 12 + 1), nestandardní (např. 18 běžných měsíců) a rok, který
  konektor označí `createBlocked`,
- `fiscalYears()` nad stejnými klíči.

### U7 — Zobrazení a dokumentace

- **Detail oblasti a tab Kroky:** počty závislých řádků po skupinách
  (např. „Měsíce: založit 28“) a nálezy.
- **Detail položky mapy:** počet závislých řádků po tabulkách a text
  `create_blocked`.
- **Dokumentace:**
  - `docs/import-converter.md`: § 2 `createChildren` a `createBlocked`,
    § 3 sloupce, § 6a závislé záznamy a `decisions: firstYear`,
    § 7 Úvodní nastavení a zamčená oblast,
  - `economy_codebooks_fiscal_months.md`: měsíce převedené ze zdroje
    s původem,
  - README doplňku.
- **Nápověda** `kroky-a-oblasti.md`: proč se roky neschvalují.

## Mimo rozsah

- mazání zmizelých závislých záznamů
- zámky měsíců ze zdroje (přijdou s historií dokladů)
- úvodní nastavení ze zdroje (3c), Naplnit automaticky a Reset oblasti
  (3d)

## Kroky (commit strategie)

1. `children` v plánu a pravidla (U1), kontrakt `SourceValue` a sloupce
   (U2) + testy.
2. Testovací konektor s roky a měsíci (U6).
3. `AreaDiff` a `AreaConverter` se závislými záznamy (U3, U4) + testy.
4. Rozhodnutí z prvního roku, jen ke čtení, odmítnutí změny roku u
   zamčené oblasti (U5) + testy.
5. Zobrazení, dokumentace a nápověda (U7),
   `python3 scripts/tasks-index.py`, stav tasku.

## Testy

**Unit:**

- pravidla `children` a `decisions` v plánu,
- kontrakt `createChildren` (cizí tabulka, `id` nebo `foreignKey`
  v hodnotách, duplicitní klíč, klíč delší než 60),
- `FirstYearDecisions` (hranice dne, neznámý klíč, bez prvního roku),
- skupiny `AreaDiff` pro závislé řádky a `create_blocked`.

**Integrační** (zdroj dat `free`, testovací konektor):

- **Založení:** úvodní nastavení s prvním rokem → rozhodnutí roků
  odvozená → Převést založí roky s měsíci a původem; nestandardní rok
  má 18 běžných měsíců.
- **Druhý snímek** se změněným a přidaným měsícem → Převést znovu upraví
  a přidá, id zůstanou. Odebraný měsíc zůstane jako nález a oblast není
  `ready`.
- **Blokovaný rok:** nález, oblast nejde zamknout.
- **Zamčené roky bez měsíců** (stav ze 3a) → `lockedToConvert` → Převést
  vše měsíce doplní a krok je `done`.
- **Změna prvního roku** u odemčené oblasti rozhodnutí přepočítá,
  u zamčené se odmítne. Formulář položky roků změnu odmítne.

## Ověření na dev serveru

Dělá člověk spolu s privátním taskem na zdroji `54dw-o…`:

1. `ds-upgrade` a Obnovit mapy. Rozhodnutí roků jsou odvozená a oblast
   Fiskální roky je „Zamčeno, cíl neodpovídá“, protože chybí měsíce.
2. Převést vše (nebo Začít znovu): roky mají měsíce a všechny kroky jsou
   `done`.

## Hotovo když

- [x] plán deklaruje závislé tabulky a konektor je dodává podle kontraktu
- [x] Převést a Převést znovu zakládají a srovnávají závislé záznamy
  podle původu; zmizelé a blokované jsou nálezy
- [x] rozhodnutí fiskálních roků se odvozují z prvního roku a jdou jen
  číst
- [x] testy prochází, dokumentace, nápověda a hlavička tasku aktualizované
- [x] ověření na dev serveru (člověk)

## Odchylky od zadání (implementace 2026-12-02)

- Závislé řádky se srovnávají i u **obnovovaného** nadřazeného záznamu —
  obnovený rok bez měsíců by jinak vyšel jako vyrovnaný.
- „Jen ke čtení“ u položek roků drží **zámek záznamu**
  (`MapEntryLockProvider`, druhý důvod zámku), ne validace dokumentu —
  stejný mechanismus a vzhled jako u Hotovo.
- Změnu prvního roku u zamčené oblasti odmítá i **formulář zdroje**
  (`SourceDocument`), nejen akce Úvodní nastavení.
- Blokovaný rok testovací fixtury je 2022 (chybí mu červen); testy
  s prvním rokem 2023 se ho nedotknou.
- `SchemaComparator` nově rozšiřuje sloupec `CHAR(N)` typu `enumString`
  — bez toho by se `proposed_by` (8 → 10 kvůli `firstYear`) na existujících
  zdrojích dat nerozšířil. Změna jádra, řádek v
  `docs/table-definitions.md`.
- Záložka Kroky má místo sloupce Konflikty sloupce **Nálezy** a **Závislé
  záznamy**; detail oblasti upozorní na nálezy, které Převést nevyřeší.
