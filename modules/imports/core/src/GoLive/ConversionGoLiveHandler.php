<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\GoLive;

use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveFinding;
use Shipard\Core\DataSource\GoLiveHandler;
use Shipard\Core\I18n\CatalogText;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;

/**
 * Převod dat při přechodu do ostrého provozu (`goLiveHandlers`, #56 D13,
 * U12):
 *
 *  - **blok** — běží úloha převodu (načtení snímku, převod záznamů,
 *    přestavba). Úloha zapisuje do zdroje dat a přestavba ho resetuje;
 *    přechod počká, až doběhne. „Běží“ říká evidence úloh stejně jako
 *    stavový řádek — přerušená úloha neblokuje;
 *  - **varování** z režimu převodu — s režimem končí Přestavět z rozhodnutí
 *    a Začít od začátku (obě resetují zdroj dat, a to jde jen v převodu).
 *    Převést funguje dál.
 *
 * Starému režimu není co uzavírat — rozhodnutí, mapy i snímky zůstávají.
 */
class ConversionGoLiveHandler implements GoLiveHandler
{
    public const string TEXTS_CFG_ITEM = 'imports.core.texts';

    public function check(GoLiveContext $context): array
    {
        $findings = [];

        $running = count($this->runningJobs($context));
        if ($running > 0) {
            $findings[] = GoLiveFinding::block($this->text(
                $context,
                'goLive.jobRunning',
                'Conversion jobs running: {count}. Wait until they finish, then run the transition again.',
                ['count' => $running],
            ), $running);
        }

        if ($context->fromConversion()) {
            $findings[] = GoLiveFinding::warning($this->text(
                $context,
                'goLive.conversionEnds',
                'With the conversion mode ended, Rebuild from decisions and Start over are no longer available. Convert keeps working.',
            ));
        }

        return $findings;
    }

    public function finishPrevious(GoLiveContext $context): array
    {
        return [];
    }

    /**
     * Úlohy, které právě běží (šev pro testy). Zdroj dat bez tabulky evidence
     * žádnou úlohu mít nemůže.
     *
     * @return list<Job>
     */
    protected function runningJobs(GoLiveContext $context): array
    {
        $log = JobLog::forDataSource($context->db, $context->dsConfig);
        return $log->available() ? $log->runningAll() : [];
    }

    /** @param array<string, scalar> $params */
    private function text(GoLiveContext $context, string $key, string $fallback, array $params = []): string
    {
        return CatalogText::resolve($context->config?->cfgItem(self::TEXTS_CFG_ITEM), $key, $fallback, $params);
    }
}
