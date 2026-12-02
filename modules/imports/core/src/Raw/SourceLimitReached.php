<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

/**
 * Zdroj dat už má otevřený zdroj převodu (#185 D75): převod má jeden plán
 * kroků a jednu sadu rozhodnutí oblastí, takže otevřený zdroj převodu smí
 * být nejvýš jeden. Další zdroj jde založit, až se ten otevřený zamkne.
 */
final class SourceLimitReached extends \RuntimeException
{
    /**
     * @param string $openCode kód otevřeného zdroje převodu
     * @param string $refusedCode kód zdroje, který se nezaložil
     */
    public function __construct(public readonly string $openCode, public readonly string $refusedCode)
    {
        parent::__construct(
            "The data source already has an open import source {$openCode} — only one import source can be open at a time. "
            . "Lock it first (shpd-ds raw-lock {$openCode}), then register {$refusedCode}.",
        );
    }
}
