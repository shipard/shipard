<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Module\Imports\Core\Maps\DecisionRefused;
use Shipard\Module\Imports\Core\Maps\InputsMissing;
use Shipard\Module\Imports\Core\Maps\SkippedInputs;

/**
 * Hromadné schválení položek map — společné jádro akcí po druzích návrhu
 * ({@see ApproveProposalsAction}) a akce Schválit návrhy
 * ({@see ApproveProposedAction}, #225 D11).
 *
 * Položky se schvalují jedna po druhé: chyba jedné ostatní nezastaví
 * a výsledek řekne počty a prvních pár důvodů.
 */
trait ApprovesEntries
{
    /** Kolik důvodů odmítnutí výsledek vypíše. */
    private const int ERRORS_SHOWN = 5;

    /**
     * @param list<array{map: array<string, mixed>, entries: list<array<string, mixed>>, prefix: string}> $groups
     *        položky po mapách; `prefix` jde před klíč položky v důvodu odmítnutí
     */
    protected function approveGroups(array $groups, RecordActionContext $context): RecordActionResult
    {
        $decisions = $this->decisions($context);
        $approved = 0;
        $errors = [];
        $skipped = new SkippedInputs();
        // Potřeba položek se přepočítá jednou za celé hromadné schválení (#225 D4).
        $decisions->deferNeed(function () use ($groups, $decisions, $context, $skipped, &$approved, &$errors): void {
            foreach ($groups as ['map' => $map, 'entries' => $entries, 'prefix' => $prefix]) {
                foreach ($entries as $entry) {
                    try {
                        $decisions->approve($entry, $map, $context->userId);
                        $approved++;
                    } catch (InputsMissing $e) {
                        // Položka bez povinného vstupu založení se přeskočí (D127).
                        $skipped->add($decisions, $map, $e);
                    } catch (DecisionRefused $e) {
                        $errors[] = $prefix . $entry['source_key'] . ': ' . $e->getMessage();
                    }
                }
            }
        });

        $skippedText = $skipped->sentence($context->config);
        if ($errors === []) {
            $done = self::text($context, 'bulk.done', 'Approved entries: {count}.', ['count' => $approved]);
            return $skippedText === '' ? RecordActionResult::success($done) : RecordActionResult::warning($done . ' ' . $skippedText);
        }
        $shown = array_slice($errors, 0, self::ERRORS_SHOWN);
        if (count($errors) > self::ERRORS_SHOWN) {
            $shown[] = '…';
        }
        return RecordActionResult::warning(rtrim(self::text(
            $context,
            'bulk.partial',
            'Approved entries: {count}, failed: {failed}. {errors}',
            ['count' => $approved, 'failed' => count($errors), 'errors' => implode(' | ', $shown)],
        ) . ' ' . $skippedText));
    }
}
