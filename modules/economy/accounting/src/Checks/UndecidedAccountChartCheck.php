<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting\Checks;

use Shipard\Core\Alerts\AlertCheck;
use Shipard\Core\Alerts\AlertFinding;
use Shipard\Core\Settings\AccountChartParameters;
use Shipard\Core\Settings\SettingsStore;

/**
 * Detekuje nerozhodnutou účtovou osnovu (ds-setup.md D2: absence klíče =
 * nerozhodnuto). Osnova jsou dva parametry (#185 D90) — druh
 * `economy.accountChart` a doplňování výchozí osnovy
 * `economy.accountChartSeed`; check hlásí, když chybí kterýkoli z nich.
 * Bez druhu nejde doklady zaúčtovat, bez rozhodnutého doplňování se
 * výchozí osnova nezakládá.
 *
 * Vlastní rozvrh (druh + doplňování Ne) je platné rozhodnutí — check mlčí.
 *
 * Bez akce — ovládání obou parametrů dodá panel Nastavení zdroje dat
 * (`SetupChecklist::PARAMETERS_BY_CHECK`).
 *
 * Spec: tasks/ds-setup-05-setup-checks.md, docs/ds-setup.md §5.3.
 */
final class UndecidedAccountChartCheck extends AlertCheck
{
    public function run(): array
    {
        $settings = new SettingsStore($this->db);
        $kindDecided = AccountChartParameters::kind($settings) !== null;
        if ($kindDecided && AccountChartParameters::seed($settings) !== null) {
            return [];
        }

        $isCs = $this->language === 'cs';

        if ($kindDecided) {
            return [
                new AlertFinding(
                    findingKey: '',     // singleton check — buď je problém, nebo není
                    title: $isCs
                        ? 'Není rozhodnuto doplňování výchozí osnovy'
                        : 'Seeding of the default account chart has not been decided yet',
                    message: $isCs
                        ? 'Rozhodni, zda se má doplňovat výchozí osnova zvoleného druhu,'
                        . ' nebo je rozvrh vlastní. Do rozhodnutí se výchozí osnova nezakládá.'
                        : 'Decide whether the default chart of the chosen kind should be'
                        . ' seeded, or the chart is your own. Until decided, the'
                        . ' default chart is not seeded.',
                    severity: 'warning',
                ),
            ];
        }

        return [
            new AlertFinding(
                findingKey: '',
                title: $isCs
                    ? 'Není zvolena účtová osnova'
                    : 'Account chart has not been chosen yet',
                message: $isCs
                    ? 'Vyber druh účtové osnovy (podnikatelé / neziskové organizace)'
                    . ' a rozhodni, zda se má doplňovat výchozí osnova. Do rozhodnutí'
                    . ' se osnova nezakládá a doklady nejde zaúčtovat.'
                    : 'Choose the account chart kind (business / non-profit) and decide'
                    . ' whether the default chart should be seeded. Until decided, the'
                    . ' chart is not seeded and documents cannot be posted.',
                severity: 'warning',
            ),
        ];
    }
}
