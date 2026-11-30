<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Core\Status;

use Shipard\Core\Status\StatusContext;
use Shipard\Core\Status\StatusItem;
use Shipard\Core\Status\StatusItemProvider;

/** Poskytovatel s jednou pevnou položkou — pro registr z configu a controller. */
final class StaticProvider implements StatusItemProvider
{
    public function collect(StatusContext $context): array
    {
        return [
            new StatusItem('fixture.static', StatusItem::GROUP_MODULE, StatusItem::TONE_INFO, 'info', 'Fixture', 'Fixture item.'),
        ];
    }
}
