<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Pravidla návrhů parametrů od konektoru (#185 D73, task U4) — čistá
 * funkce:
 *
 * - návrh je {@see SettingProposal},
 * - klíč je parametr některé oblasti `settings` plánu převodu,
 * - klíč je navržený nejvýš jednou,
 * - důvod není prázdný — člověk má vidět, odkud hodnota je.
 *
 * Platnost hodnoty sem nepatří: neplatný návrh je nález plánu převodu, ne
 * chyba konektoru. Porušení pravidel je chyba konektoru a čtení návrhů ji
 * hlásí jako `LogicException`.
 */
final class SettingsSourceRules
{
    /**
     * @param mixed $proposals výsledek `SettingsSource::settingProposals()`
     * @param list<string> $planKeys klíče oblastí `settings` plánu (`ConversionPlan::settingKeys()`)
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function violations(string $kind, mixed $proposals, array $planKeys): array
    {
        if (!is_array($proposals) || !array_is_list($proposals)) {
            return ["Import connector '{$kind}': settingProposals() must return a list"];
        }
        $violations = [];
        $seen = [];
        foreach ($proposals as $proposal) {
            if (!$proposal instanceof SettingProposal) {
                $violations[] = "Import connector '{$kind}': settingProposals() must return SettingProposal objects";
                continue;
            }
            if (!in_array($proposal->key, $planKeys, true)) {
                $violations[] = "Import connector '{$kind}': proposed setting '{$proposal->key}' is not a parameter of a settings area of the conversion plan";
            }
            if (isset($seen[$proposal->key])) {
                $violations[] = "Import connector '{$kind}': setting '{$proposal->key}' is proposed twice";
            }
            $seen[$proposal->key] = true;
            if (trim($proposal->reason) === '') {
                $violations[] = "Import connector '{$kind}': proposal of the setting '{$proposal->key}' has no reason";
            }
        }
        return $violations;
    }
}
