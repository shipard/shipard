<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\DsUsers;

use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Document\ValidationResult;

/**
 * Vazba uživatele portálu na zdroj dat (#44 D13). Vazby jsou odvozená data —
 * zrcadlí identity hostingu ve zdrojích dat a zapisuje je jen
 * {@see DsUserMirror} (mimo dokumentový lifecycle). Ruční vazba by ve zdroji
 * dat nic nezaložila: uživatel by viděl kartu na portálu a přihlásit se
 * nemohl.
 *
 * Generické CRUD zastaví `systemManaged` v definici tabulky; tady je pojistka
 * pro cestu formuláře a každého dalšího volajícího gateway — založení, změnu
 * i smazání.
 */
class DsUserLinkDocument extends Document
{
    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();
        $result->addError(
            ValidationError::FIELD_FORM,
            'Vazby na portálu plní agent hostingu podle účtů připojených ve zdrojích dat — ručně je měnit nelze',
            'system_managed',
        );

        return $result;
    }

    public function beforeDelete(array $data): void
    {
        throw new \LogicException('Portal links mirror data source identities — they are removed by the hosting agent only');
    }
}
