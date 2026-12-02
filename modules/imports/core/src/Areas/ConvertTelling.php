<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Imports\Core\Texts;

/**
 * Výsledek a plán akce Převést slovy (#185 task U5) — jedny texty pro akci
 * záznamu i příkaz `import-convert`. Texty jsou v katalogu
 * `imports.core.texts`.
 */
final class ConvertTelling
{
    /** Kolik nálezů se vypíše do zprávy akce; zbytek zastoupí výpustka. */
    public const FINDINGS_SHOWN = 5;

    /** Plán převodu: co se v cíli změní. */
    public static function plan(?ConfigRuntime $config, AreaDiff|AreaConvertResult $plan): string
    {
        return Texts::t($config, 'convert.plan', 'create {create}, update {update}, archive {archive}, restore {restore}', [
            'create' => $plan->count(AreaDiffGroup::Create),
            'update' => $plan->count(AreaDiffGroup::Update),
            'archive' => $plan->count(AreaDiffGroup::Archive),
            'restore' => $plan->count(AreaDiffGroup::Restore),
        ]);
    }

    /**
     * Výsledek jedné oblasti jednou větou — včetně odmítnutí a vrácení.
     *
     * @param bool $withFindings připojit první nálezy (akce záznamu); příkaz je vypisuje sám a všechny
     */
    public static function result(?ConfigRuntime $config, AreaConvertResult $result, bool $withFindings = true): string
    {
        return self::sentence($config, $result) . ($withFindings ? self::findings($config, $result) : '');
    }

    private static function sentence(?ConfigRuntime $config, AreaConvertResult $result): string
    {
        $area = $result->area->name;
        if ($result->refused !== null) {
            return AreaRuleTexts::of($config, $result->refused, $area);
        }
        if ($result->dryRun) {
            return Texts::t($config, 'convert.planOf', '{area}: {plan}.', ['area' => $area, 'plan' => self::plan($config, $result)]);
        }
        if (!$result->written) {
            return Texts::t($config, 'convert.rolledBack', '{area}: nothing was written, the conversion failed.', ['area' => $area]);
        }
        return $result->operations() === 0
            ? Texts::t($config, 'convert.nothing', '{area}: the data source already matches the decisions.', ['area' => $area])
            : Texts::t($config, 'convert.done', '{area}: created {create}, updated {update}, archived {archive}, restored {restore}, unchanged {unchanged}.', [
                'area' => $area,
                'create' => $result->count(AreaDiffGroup::Create),
                'update' => $result->count(AreaDiffGroup::Update),
                'archive' => $result->count(AreaDiffGroup::Archive),
                'restore' => $result->count(AreaDiffGroup::Restore),
                'unchanged' => $result->count(AreaDiffGroup::Unchanged),
            ]);
    }

    /** Nálezy výsledku za větou — prvních pár, zbytek výpustkou. */
    private static function findings(?ConfigRuntime $config, AreaConvertResult $result): string
    {
        if ($result->findings === []) {
            return '';
        }
        $shown = [];
        foreach (array_slice($result->findings, 0, self::FINDINGS_SHOWN) as $finding) {
            $shown[] = $finding->sourceKey . ': ' . $finding->message;
        }
        if (count($result->findings) > self::FINDINGS_SHOWN) {
            $shown[] = '…';
        }
        return ' ' . Texts::t($config, 'convert.findings', 'Problems: {count}. {problems}', [
            'count' => count($result->findings),
            'problems' => implode(' | ', $shown),
        ]);
    }
}
