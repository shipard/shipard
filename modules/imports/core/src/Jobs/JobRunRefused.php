<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Jobs;

/**
 * Běh úlohy nezačal (#185 task U3): řádek evidence nejde převzít nebo
 * založit, nebo zdroj právě dělá jiný proces. Nic se nestahovalo.
 */
final class JobRunRefused extends \RuntimeException
{
}
