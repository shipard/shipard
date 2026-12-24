<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\PeriodicInvoicing\Rows;

use Shipard\Core\Document\AbstractParentStateLockProvider;

/**
 * Společný základ zámku řádků předpisu podle stavu rodiče
 * (`documentLockProviders` nad tabulkou řádků, #174 D31): řádek je
 * zamčený, když rodič — uložený i nově zadaný ve sloupci rodiče — je ve
 * stavu s `readOnly` ve své sadě stavů.
 *
 * Mechanismus je v jádře ({@see AbstractParentStateLockProvider} — kde se
 * vynucuje, co dělá bez konfigurace a co dodává potomek); předpisy k němu
 * přidávají jen popisek rodiče.
 */
abstract class AbstractPrescriptionRowLockProvider extends AbstractParentStateLockProvider
{
    /**
     * Popisek rodiče v titulku důvodu: číslo, bez něj (smazaný koncept
     * číslo nemá) název, jinak `#id`.
     *
     * @param array<string, mixed> $parent
     */
    protected function parentLabel(array $parent, int $id): string
    {
        $label = trim((string) ($parent['number'] ?? ''));
        if ($label === '') {
            $label = trim((string) ($parent['title'] ?? '')) ?: "#{$id}";
        }
        return $label;
    }
}
