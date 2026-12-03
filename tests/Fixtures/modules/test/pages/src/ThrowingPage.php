<?php

declare(strict_types=1);

namespace Shipard\Module\Test\Pages;

use Shipard\Core\Page\ContentPage;
use Shipard\Core\Page\PageCardBody;
use Shipard\Core\Page\PageContext;
use Shipard\Core\Page\PageResult;

/** Fixture (#194 D5): stránka, jejíž sestavení i tělo karty končí výjimkou. */
final class ThrowingPage implements ContentPage
{
    public function build(PageContext $ctx): PageResult
    {
        throw new \RuntimeException('fixture page failure');
    }

    public function cardBody(PageContext $ctx, string $cardId): ?PageCardBody
    {
        throw new \LogicException('fixture card failure');
    }
}
