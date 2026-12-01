<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Jobs;

/**
 * Pro zdroj převodu už úloha běží — novou založit nejde (#185 D59: na
 * jeden zdroj nejvýš jedna běžící úloha).
 */
final class JobConflict extends \RuntimeException
{
    public function __construct(public readonly Job $running)
    {
        parent::__construct("Job {$running->id} is already running for this import source.");
    }
}
