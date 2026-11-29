<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Fiskální rok ve zdroji (#185 task U2): klíč, pod kterým ho zdroj zná,
 * název, hranice a počet dokladů — podle něj člověk volí první převáděný rok.
 */
final readonly class SourceFiscalYear
{
    public const KEY_MAX_LENGTH = 40;

    public function __construct(
        public string $key,
        public string $name,
        public string $dateBegin,
        public string $dateEnd,
        public int $docsCount = 0,
    ) {
        if ($key === '' || strlen($key) > self::KEY_MAX_LENGTH) {
            throw new \InvalidArgumentException('Fiscal year key must have 1–' . self::KEY_MAX_LENGTH . ' characters');
        }
        foreach (['dateBegin' => $dateBegin, 'dateEnd' => $dateEnd] as $field => $date) {
            if (!ImportPeriod::isDate($date)) {
                throw new \InvalidArgumentException("Fiscal year '{$key}': {$field} must be a date YYYY-MM-DD");
            }
        }
        if ($dateBegin > $dateEnd) {
            throw new \InvalidArgumentException("Fiscal year '{$key}': dateBegin is after dateEnd");
        }
        if ($docsCount < 0) {
            throw new \InvalidArgumentException("Fiscal year '{$key}': docsCount must not be negative");
        }
    }
}
