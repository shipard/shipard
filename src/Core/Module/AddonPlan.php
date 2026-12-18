<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

/**
 * Výsledek pravidel pro zapnutí, vypnutí nebo dokončení změny modulu ({@see DataSourceAddons}):
 * změna projít smí a takhle bude vypadat. Samotný zápis `config/main.json`
 * a `ds-upgrade` dělá `shpd-ds ds-module`.
 */
final readonly class AddonPlan
{
    public const string ENABLE = 'enable';
    public const string DISABLE = 'disable';
    /** Dokončení nedokončené změny — seznam modulů se nemění. */
    public const string FINISH = 'finish';

    /**
     * @param list<string> $modules              přímé moduly po změně
     * @param list<string> $warnings             hlášky resolveru už nad současným seznamem
     *                                           (zapnutí nebrání, vypisují se jako varování)
     * @param list<ModuleDefinition> $deactivated moduly, které vypnutím přestanou být aktivní,
     *                                           v pořadí resolveru (závislost před závislým)
     */
    public function __construct(
        public string $action,
        public string $moduleId,
        public array $modules,
        public array $warnings = [],
        public array $deactivated = [],
    ) {
    }
}
