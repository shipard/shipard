<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Core\Page;

use Shipard\Core\Page\ContentPage;
use Shipard\Core\Page\PageCardBody;
use Shipard\Core\Page\PageContext;
use Shipard\Core\Page\PageResult;

/** Stránka s pevným obsahem pro testy registru. */
final class StaticPage implements ContentPage
{
    public function build(PageContext $ctx): PageResult
    {
        return new PageResult(title: 'Static page');
    }

    public function cardBody(PageContext $ctx, string $cardId): ?PageCardBody
    {
        return $cardId === 'known' ? new PageCardBody() : null;
    }
}
