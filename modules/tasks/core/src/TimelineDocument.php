<?php

declare(strict_types=1);

namespace Shipard\Module\Tasks\Core;

use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Document\ValidationResult;

/**
 * Časová osa úkolu se přes gateway nezapisuje — položky zakládá a mění jen
 * `Timeline\TimelineWriter` (#199 D13, D14). Dokument proto každé uložení
 * odmítne a smazání nedovolí; generické CRUD zastavuje `systemManaged`
 * a příznak `system` u všech sloupců tabulky.
 */
class TimelineDocument extends Document
{
    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();
        $result->addError(
            ValidationError::FIELD_FORM,
            'Časovou osu úkolu zapisuje jen aplikace — položku nelze založit ani změnit ručně',
            'system_managed',
        );
        return $result;
    }

    public function beforeDelete(array $data): void
    {
        throw new \LogicException('Task timeline items are never deleted');
    }
}
