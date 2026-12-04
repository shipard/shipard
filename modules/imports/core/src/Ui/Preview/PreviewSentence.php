<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Preview;

use Shipard\Core\Feed\FeedTexts;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\Records\RecordsRead;

/**
 * Úvodní věta náhledu oblasti (#185 D99): kolik řádků oblasti je v cíli
 * (z toho s původem převodu) a co udělá Převést podle plánu převodu
 * oblasti; u oblasti záznamů kolik záznamů Převést založí a kolik má nález
 * (D118). Čistá funkce nad stavem oblasti a počty, které náhled přečetl.
 */
final class PreviewSentence
{
    public static function of(AreaStatus $status, PreviewResult $result, FeedTexts $texts): string
    {
        return implode(' ', array_filter([
            self::rows($result, $texts),
            self::convert($status, $texts),
        ], static fn (?string $part): bool => $part !== null));
    }

    private static function rows(PreviewResult $result, FeedTexts $texts): ?string
    {
        if ($result->rows === null) {
            return null;
        }
        return $result->lineageRows === null
            ? $texts->t('preview.rows', 'Rows in the target: {rows, number}.', ['rows' => $result->rows])
            : $texts->t('preview.rowsLineage', 'Rows in the target: {rows, number}, from the source: {lineage, number}.', [
                'rows'    => $result->rows,
                'lineage' => $result->lineageRows,
            ]);
    }

    private static function convert(AreaStatus $status, FeedTexts $texts): string
    {
        if ($status->state === AreaState::Undecided) {
            return $texts->t('preview.undecided', 'The area has no mode yet.');
        }
        if ($status->state === AreaState::Mismatch) {
            return $texts->t('preview.mismatch', 'Convert is not available — the target holds data from another mode.');
        }
        if ($status->state === AreaState::Stale) {
            return $texts->t('preview.stale', 'What Convert does is not known yet.');
        }
        if ($status->mode === AreaMode::Skip) {
            return $texts->t('preview.skip', 'The area is not converted.');
        }
        if ($status->records !== null) {
            return self::records($status->records, $texts);
        }

        $operations = self::operations($status, $texts);
        return $operations === []
            ? $texts->t('preview.convertNothing', 'Convert writes nothing.')
            : $texts->t('preview.convert', 'Convert {operations}.', ['operations' => implode(', ', $operations)]);
    }

    /**
     * Věta oblasti záznamů (#185 D118): kolik záznamů Převést založí
     * a kolik jich má nález — z výsledků posledního běhu; bez výsledků
     * oblast ještě nikdo nezkontroloval.
     */
    private static function records(RecordsRead $records, FeedTexts $texts): string
    {
        if ($records->counts->total() === 0 && $records->convertible() > 0) {
            return $texts->t('preview.recordsUnchecked', 'Not checked yet.');
        }
        if ($records->toConvert() === 0 && $records->findings() === 0) {
            return $texts->t('preview.convertNothing', 'Convert writes nothing.');
        }
        return $texts->t(
            'preview.recordsConvert',
            'Convert creates {count, plural, one {# document} other {# documents}}; with a finding: {findings, number}.',
            ['count' => $records->toConvert(), 'findings' => $records->findings()],
        );
    }

    /**
     * Co Převést zapíše, po druzích zápisu v pořadí plánu převodu.
     *
     * @return list<string>
     */
    private static function operations(AreaStatus $status, FeedTexts $texts): array
    {
        $count = static fn (AreaDiffGroup $group): int => $status->diff?->count($group) ?? 0;
        $parameters = count($status->standard?->parametersToSet() ?? []);
        $out = [];
        if ($status->area->isSettings()) {
            // Plán oblasti `settings` je po parametrech: „založit“ = nastavit.
            $parameters += $count(AreaDiffGroup::Create);
        } else {
            if (($n = $count(AreaDiffGroup::Create)) > 0) {
                $out[] = $texts->t('preview.create', 'creates {count, number}', ['count' => $n]);
            }
            if (($n = $count(AreaDiffGroup::Update)) > 0) {
                $out[] = $texts->t('preview.update', 'updates {count, number}', ['count' => $n]);
            }
            if (($n = $count(AreaDiffGroup::Archive)) > 0) {
                $out[] = $texts->t('preview.archive', 'archives {count, number}', ['count' => $n]);
            }
            if (($n = $count(AreaDiffGroup::Restore)) > 0) {
                $out[] = $texts->t('preview.restore', 'restores {count, number}', ['count' => $n]);
            }
            $children = $count(AreaDiffGroup::ChildCreate) + $count(AreaDiffGroup::ChildUpdate);
            if ($children > 0) {
                $out[] = $texts->t('preview.children', 'writes {count, number} dependent rows', ['count' => $children]);
            }
        }
        if (($n = $status->standard?->missingRows() ?? 0) > 0) {
            $out[] = $texts->t('preview.standard', 'adds {count, number} missing default rows', ['count' => $n]);
        }
        if ($parameters > 0) {
            $out[] = $texts->t('preview.parameters', 'sets {count, number} parameters', ['count' => $parameters]);
        }
        return $out;
    }
}
