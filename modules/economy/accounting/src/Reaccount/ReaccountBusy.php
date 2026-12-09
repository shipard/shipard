<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting\Reaccount;

/** Hromadné přeúčtování už běží — zámek zdroje dat drží jiný proces. */
final class ReaccountBusy extends \RuntimeException
{
}
