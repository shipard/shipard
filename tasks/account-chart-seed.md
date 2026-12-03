# Task: Druh osnovy a doplňování výchozí osnovy jako dva parametry (#185 D90)

**Stav:** hotovo — 2026-12-03, #185 D90 (etapa 3d); ověřeno na dev serveru (`ds-upgrade` dvakrát, `dataset-seed` sady spolku)

**Issue:** #185 (D90; komentář „Etapa 3d — rozhodnutí D84–D90“), navazuje na ds-setup D2, D6 a #122

**Cíl:** Parametr `economy.accountChart` dnes nese dvě věci najednou:

- **druh osnovy** — `npo` zapíná přepisy účetních pravidel pro
  neziskovky (`AccountingRules`, #122) a nabídku účetních položek,
- **doplňování výchozí osnovy** — `none` znamená „vlastní osnova,
  neseedovat“.

Neziskovka s vlastním (třeba převedeným) rozvrhem proto nemá pravidla
NNO, nebo jí `ds-upgrade` doplní výchozí osnovu NNO. Task obě věci
oddělí:

- `economy.accountChart` = jen druh: `default` (podnikatelé) / `npo`,
- nový parametr `economy.accountChartSeed` = doplňovat výchozí osnovu
  ano / ne,
- hodnota `none` zanikne; stávající zdroje dat převede `ds-upgrade`.

Převod ze starého systému parametr nastaví podle způsobu oblasti Účty —
to je v `tasks/import-standard-mode.md`, ne tady.

## Před implementací přečti

- issue #185: D90 a komentář k 3d
- `docs/ds-setup.md` § 0 (D2, D6), § 2, § 3 (inventura), § 5.2
  (parametry vrstvy C a čtenáři), § 7
- `docs/accounting.md` — přepisy podle varianty osnovy (`chartOverrides`,
  #122)
- `docs/cli.md` § `ds-setting` (tabulka parametrů, příklady)
- kód:
  - `src/Core/Settings/LayerCParameters.php`, `SettingsStore`,
    `LayerCParameterWriter`, `SetupChecklist.php`
  - `src/Api/Controller/SetupController.php` (zápis parametrů, seed osnovy
    po uložení), `DsAboutController.php`
  - `src/Command/DataSource/DsUpgradeCommand.php`
    (`provisionAccountChart()`), `DsSettingCommand.php`
  - `modules/economy/accounting/src/AccountingRules.php`,
    `AccountChartProvisioner.php`, `Checks/UndecidedAccountChartCheck.php`
  - `modules/economy/items/src/AccountingItemsOffer.php`,
    `Dataset/AccountingItemsSeeder.php`, `ContentTagBackfill.php`
  - `modules/core/exchange/src/Export/SetupExporter.php`,
    `Command/BookingHistoryCommand.php`
  - frontend `components/settings/DsSetup.svelte`, `DsAbout.svelte`,
    `api/dsAbout.js`, `i18n/cs.js`, `i18n/en.js`
- datové sady a korpus: `tests/datasets/cz/*/setup/settings.jsonc`,
  `tests/corpus/cz/profiles/*/setup/settings.jsonc`

## Rozhodnutí k designu (potvrzené 2026-12-03, #185)

- **D90** — druh osnovy a doplňování výchozí osnovy jsou dva parametry
  vrstvy C. `none` zaniká, stávající zdroje dat převede `ds-upgrade`.
  Převod nastaví doplňování podle způsobu oblasti Účty.

## Upřesnění pro implementaci

### U1 — Parametry

| Klíč | Hodnoty | Modul | Význam |
|---|---|---|---|
| `economy.accountChart` | `default` / `npo` | `economy.accounting` | druh osnovy: pravidla (#122), nabídka účetních položek, která výchozí osnova se doplňuje |
| `economy.accountChartSeed` (nový) | `true` / `false` (JSON boolean jako `economy.vatAgenda`) | `economy.accounting` | doplňovat výchozí osnovu zvoleného druhu |

- Oba klíče jsou v `LayerCParameters::SPECS` a v `setupKeys()` —
  průvodce a `[TODO]` výpis `ds-upgrade` se ptají na oba.
- **Nerozhodnuto = neseedovat** (D2, D6): bez kteréhokoli z nich se
  výchozí osnova nezakládá.
- **Validace** v `LayerCParameters::validate()` — jediné místo, volá ho
  `ds-setting` i `LayerCParameterWriter` (Nastavení i převod): `none` je
  neplatná hodnota s hláškou „Vlastní osnova se nastavuje parametrem
  Doplňovat výchozí osnovu = Ne“; `economy.accountChartSeed` jako
  `economy.vatAgenda` (`true` / `false` / `1` / `0`).

### U2 — Kdy se výchozí osnova doplňuje

- `AccountChartProvisioner` běží (v `ds-upgrade` mimo režim převodu
  i po uložení parametrů v `SetupController`) **jen když je druh
  rozhodnutý a `economy.accountChartSeed` = `true`**. Seed soubor podle
  druhu (`default` / `npo`) beze změny.
- Přepnutí na `true` později doplní chybějící účty (provisioner je
  idempotentní); přepnutí na `false` nic nemaže.
- Cesta k seed souboru je dnes dvakrát (`DsUpgradeCommand`,
  `SetupController`) — sjednotit do jednoho místa (např. statická metoda
  provisioneru nebo malá továrna v `economy.accounting`), ať ji použije
  i převod (`tasks/import-standard-mode.md` U4).

### U3 — Převod hodnot v `ds-upgrade`

Krok **vždy** (i v režimu převodu a pod `skipProvisioning` — jsou to
nastavení, ne výchozí data), idempotentní, zápis přes `SettingsStore`
bez spouštění provisionerů:

| Dnes | Po převodu |
|---|---|
| `accountChart = none` | `accountChart = default`, `accountChartSeed = false` |
| `accountChart = default` / `npo`, `accountChartSeed` chybí | `accountChartSeed = true` |
| `accountChart` chybí | beze změny (nerozhodnuto) |
| `accountChartSeed` už existuje | beze změny |

Výpis jako ostatní jednorázové kroky (řádek jen tehdy, když se něco
změnilo).

### U4 — Nastavení zdroje dat a O zdroji dat

- **Průvodce** (`DsSetup.svelte`): Účtová osnova = výběr druhu
  (Podnikatelé / Neziskové organizace), pod ním **Doplňovat výchozí
  osnovu** (Ano / Ne) s nápovědou: „Ano = doplní výchozí účty zvoleného
  druhu a s novými verzemi Shipardu i nové. Ne = rozvrh vedete sami
  (např. převedený ze starého systému). Druh osnovy řídí účetní pravidla
  i tak.“ Volba „vlastní osnova“ zmizí.
- **Setup check** `economy.accounting.undecided_account_chart` hlásí
  nerozhodnutý kterýkoli z obou klíčů; `SetupChecklist` mapuje alert na
  oba.
- **O zdroji dat** (`DsAboutController`, `DsAbout.svelte`): druh osnovy
  a „Výchozí osnova: doplňuje se / nedoplňuje se“; konstanta variant bez
  `none`.
- Texty cs / en.

### U5 — Ostatní čtenáři a datové sady

- `AccountingItemsOffer`, `AccountingItemsSeeder`: větev `none` zanikne —
  nabídka účetních položek podle druhu, bez ohledu na doplňování
  (neziskovka s vlastním rozvrhem dostane nabídku NNO).
- `ContentTagBackfill`, `BookingHistoryCommand`, `SetupExporter`: ověřit,
  že čtou jen druh; export nastavení nese i nový klíč.
- Datové sady a korpus: `settings.jsonc` dostanou
  `economy.accountChartSeed: true`; sada s `none` (pokud nějaká je)
  dostane `default` + `false`.

### U6 — Dokumentace a nápověda

- `docs/ds-setup.md`: nové rozhodnutí v § 0 (odkaz na #185 D90), § 3
  inventura (dva řádky), § 5.2 tabulka parametrů a čtenářů.
- `docs/accounting.md`: druh osnovy řídí pravidla, doplňování je zvlášť.
- `docs/cli.md`: tabulka parametrů `ds-setting` a příklady bez `none`.
- Nápověda `help/prvni-nastaveni.md` a `help/o-zdroji-dat.md`; pak
  `python3 scripts/help-index.py`.

## Mimo rozsah

- nastavení parametru převodem (oblast Účty, `tasks/import-standard-mode.md`)
- obecné dorovnávání výchozích dat po skončení režimu převodu (směr
  v #185)

## Odchylky od zadání

- **U3, druhý řádek tabulky jen jednou na zdroj dat.** „Druh rozhodnutý,
  doplňování chybí → `true`“ nejde od nově nerozhodnutého doplňování
  odlišit, proto ho `ds-upgrade` dělá jen při prvním běhu a zapíše značku
  `core.upgrade.accountChartSeed`. Datová sada bez nového klíče se doplní
  týmž pravidlem při `dataset-seed` (`SetupSeeder::withAccountChartSeed()`).
- **Brána doplňování je už v kroku 1.** Jinak by zdroj dat s vlastní
  osnovou mezi kroky 1 a 2 dostal výchozí osnovu. Krok 2 jen sjednotil
  cestu k seed souboru (`AccountChartProvisioner::seedFile()` / `forKind()`).
- **Položka průvodce nese seznam `parameters`** (dřív jedno pole
  `parameter`), návrh hodnoty nese klíč (`suggestion.parameter`).
- **Runner importu 1:1 ve starém Shipardu** posílá `economy.accountChart =
  none` — po tomto tasku dostane 422. Oprava (druh `default` +
  `economy.accountChartSeed = false`) je samostatný úkol v repu starého
  Shipardu a nasazuje se po tomto tasku.
- Cestou opravena cesta generátoru sad k `periodTexts.jsonc` (po #175
  nešla sestavit demo sada) — samostatný commit.

## Kroky (commit strategie)

1. Parametry, validace a převod hodnot v `ds-upgrade` (U1, U3) + testy.
2. Doplňování osnovy podle obou parametrů, jedno místo cesty k seedu
   (U2) + testy.
3. Nastavení zdroje dat, O zdroji dat, setup check, čtenáři, datové sady
   (U4, U5) + testy.
4. Dokumentace a nápověda (U6), `python3 scripts/tasks-index.py`, stav
   tasku.

## Testy

**Unit:**

- validace: `none` odmítnuté s hláškou, `accountChartSeed` jen boolean,
- převod hodnot v `ds-upgrade`: všechny řádky tabulky U3 a druhý běh bez
  změny,
- `AccountingRules` pro `npo` beze změny.

**Integrační** (zdroj dat `free`):

- `ds-upgrade` s `default` + `true` doplní osnovu, s `npo` + `false`
  nezaloží nic a pravidla NNO platí,
- uložení parametrů v Nastavení: `true` osnovu doplní hned, `false` ne,
- setup check hlásí chybějící `accountChartSeed`,
- datová sada se nastavením projde (`dataset-seed`).

## Hotovo když

- [x] `economy.accountChart` má jen `default` / `npo`, `none` je odmítnuté
- [x] `economy.accountChartSeed` řídí doplňování výchozí osnovy
- [x] `ds-upgrade` převede stávající hodnoty, druhý běh nic nemění
- [x] Nastavení zdroje dat, O zdroji dat a setup check znají oba parametry
- [x] datové sady, dokumentace, nápověda a hlavička tasku aktualizované
