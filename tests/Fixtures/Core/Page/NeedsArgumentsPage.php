<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Core\Page;

use Shipard\Core\Page\ContentPage;
use Shipard\Core\Page\PageCardBody;
use Shipard\Core\Page\PageContext;
use Shipard\Core\Page\PageResult;

/** Stránka, kterou nejde vytvořit bez argumentů konstruktoru. */
final class NeedsArgumentsPage implements ContentPage
{
    public function __construct(private readonly string $title)
    {
    }

    public function build(PageContext $ctx): PageResult
    {
        return new PageResult(title: $this->title);
    }

    public function cardBody(PageContext $ctx, string $cardId): ?PageCardBody
    {
        return null;
    }
}
