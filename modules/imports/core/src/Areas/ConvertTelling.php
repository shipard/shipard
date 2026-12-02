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

    /**
     * Plán převodu: co se v cíli změní.
     *
     * @param bool $settings plán oblasti `settings` — parametry místo záznamů
     *        (u výsledku převodu to říká jeho oblast)
     */
    public static function plan(?ConfigRuntime $config, AreaDiff|AreaConvertResult $plan, bool $settings = false): string
    {
        if ($settings || ($plan instanceof AreaConvertResult && $plan->area->isSettings())) {
            return Texts::t($config, 'convert.settingsPlan', 'parameters to set: {set}', ['set' => $plan->count(AreaDiffGroup::Create)]);
        }
        $text = Texts::t($config, 'convert.plan', 'create {create}, update {update}, archive {archive}, restore {restore}', [
            'create' => $plan->count(AreaDiffGroup::Create),
            'update' => $plan->count(AreaDiffGroup::Update),
            'archive' => $plan->count(AreaDiffGroup::Archive),
            'restore' => $plan->count(AreaDiffGroup::Restore),
        ]);
        $childCreate = $plan->count(AreaDiffGroup::ChildCreate);
        $childUpdate = $plan->count(AreaDiffGroup::ChildUpdate);
        return $childCreate + $childUpdate === 0
            ? $text
            : $text . '; ' . Texts::t($config, 'convert.planChildren', 'dependent records: create {create}, update {update}', [
                'create' => $childCreate,
                'update' => $childUpdate,
            ]);
    }

    /** Proč schválené „založit“ nejde provést — text konektoru. */
    public static function blocked(?ConfigRuntime $config, AreaDiffItem $item): string
    {
        return Texts::t($config, 'convert.blocked', 'The record cannot be created: {reason}', ['reason' => (string) $item->reason]);
    }

    /**
     * Závislý řádek, který zdroj už nedodává: převod ho nemaže a oblast
     * s ním není převedená.
     *
     * @param string $table název závislé tabulky pro člověka
     */
    public static function childGone(?ConfigRuntime $config, AreaDiffItem $item, string $table): string
    {
        return Texts::t(
            $config,
            'convert.childGone',
            'The dependent record {key} ({table}) is no longer in the source. The conversion does not delete it — delete it in the data source yourself.',
            ['key' => (string) $item->childKey, 'table' => $table],
        );
    }

    /**
     * Výsledek jedné oblasti jednou větou — včetně odmítnutí a vrácení.
     *
     * @param bool $withFindings připojit první nálezy (akce záznamu); příkaz je vypisuje sám a všechny
     */
    public static function result(?ConfigRuntime $config, AreaConvertResult $result, bool $withFindings = true): string
    {
        if (!$withFindings) {
            return self::sentence($config, $result);
        }
        $hint = self::lockedHint($config, $result);
        return self::sentence($config, $result) . self::findings($config, $result) . ($hint === null ? '' : ' ' . $hint);
    }

    /**
     * Rada ke konfliktu zamčené oblasti: Převést aplikuje jen zamrzlá
     * rozhodnutí, konflikt tedy vyřeší až odemčení a jiné rozhodnutí.
     */
    public static function lockedHint(?ConfigRuntime $config, AreaConvertResult $result): ?string
    {
        return $result->hasLockedConflict()
            ? Texts::t(
                $config,
                'convert.lockedConflict',
                'The area {area} is marked as done, so Convert cannot settle its conflicts — unlock the area and change the decisions.',
                ['area' => $result->area->name],
            )
            : null;
    }

    /**
     * Nález parametru oblasti `settings` slovy (převod i přehled oblasti);
     * `null` u parametru bez nálezu.
     */
    public static function setting(?ConfigRuntime $config, SettingsDiffRow $row): ?string
    {
        return match ($row->finding) {
            AreaDiffItem::REASON_SETTING_DIFFERS => Texts::t(
                $config,
                'convert.settingDiffers',
                'The parameter {key} is already decided in the data source ({current}), the source proposes {proposal}. The conversion never overwrites a decided parameter — change it in Settings, or fill the area manually.',
                ['key' => $row->key, 'current' => self::value($row->current), 'proposal' => self::value($row->value)],
            ),
            AreaDiffItem::REASON_SETTING_MISSING => Texts::t(
                $config,
                'convert.settingMissing',
                'The source proposes no value of the parameter {key} — decide it in Settings.',
                ['key' => $row->key],
            ),
            AreaDiffItem::REASON_SETTING_INVALID => Texts::t(
                $config,
                'convert.settingInvalid',
                'The value {proposal} the source proposes for the parameter {key} is not valid: {problem}',
                ['key' => $row->key, 'proposal' => self::value($row->proposal), 'problem' => (string) $row->note],
            ),
            default => null,
        };
    }

    /** Hodnota parametru pro člověka: ano / ne jako `true` / `false`, jinak jak je uložená. */
    public static function value(mixed $value): string
    {
        return match (true) {
            $value === null => '—',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE),
        };
    }

    /** Proč položka plánu převodu nejde zapsat — konflikt slovy (převod i přehled oblasti). */
    public static function conflict(?ConfigRuntime $config, AreaDiffItem $item): string
    {
        $key = (string) ($item->key ?? '');
        return match ($item->reason) {
            AreaDiffItem::REASON_KEY_CHANGED => Texts::t(
                $config,
                'convert.keyChanged',
                'The record created from this entry no longer has the key {key} — the key is never changed. Change it back in the data source, or map the entry to another record.',
                ['key' => $key],
            ),
            AreaDiffItem::REASON_NO_VALUES => Texts::t($config, 'create.noValues', 'The connector gave no values to create the record from.'),
            default => Texts::t(
                $config,
                'convert.keyTaken',
                'The key {key} is already taken by another record of the data source. Map the entry to that record, or delete the record.',
                ['key' => $key],
            ),
        };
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
        if ($result->area->isSettings()) {
            return Texts::t($config, 'convert.settingsDone', '{area}: set {set}, unchanged {unchanged}.', [
                'area' => $area,
                'set' => $result->count(AreaDiffGroup::Create),
                'unchanged' => $result->count(AreaDiffGroup::Unchanged),
            ]);
        }
        if ($result->operations() === 0) {
            return Texts::t($config, 'convert.nothing', '{area}: the data source already matches the decisions.', ['area' => $area]);
        }
        $text = Texts::t($config, 'convert.done', '{area}: created {create}, updated {update}, archived {archive}, restored {restore}, unchanged {unchanged}.', [
            'area' => $area,
            'create' => $result->count(AreaDiffGroup::Create),
            'update' => $result->count(AreaDiffGroup::Update),
            'archive' => $result->count(AreaDiffGroup::Archive),
            'restore' => $result->count(AreaDiffGroup::Restore),
            'unchanged' => $result->count(AreaDiffGroup::Unchanged),
        ]);
        $childCreate = $result->count(AreaDiffGroup::ChildCreate);
        $childUpdate = $result->count(AreaDiffGroup::ChildUpdate);
        return $childCreate + $childUpdate === 0
            ? $text
            : $text . ' ' . Texts::t($config, 'convert.doneChildren', 'Dependent records: created {create}, updated {update}.', [
                'create' => $childCreate,
                'update' => $childUpdate,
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
