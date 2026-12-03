<?php

declare(strict_types=1);

namespace Shipard\Module\Test\Pages;

use Shipard\Core\Page\ContentPage;
use Shipard\Core\Page\PageCard;
use Shipard\Core\Page\PageCardBody;
use Shipard\Core\Page\PageContext;
use Shipard\Core\Page\PageItem;
use Shipard\Core\Page\PageResult;

/**
 * Fixture (#194 D2, D5): stránka mimo kontrakt — karta nese obsah typu
 * vázaného na viewer ve vnořeném `composite` a líné tělo akci, kterou
 * stránka nést nesmí.
 */
final class BadContentPage implements ContentPage
{
    public function build(PageContext $ctx): PageResult
    {
        return new PageResult(title: 'Bad content page', cards: [new PageCard(
            id: 'bad',
            title: 'Viewer content',
            body: new PageCardBody(content: ['type' => 'composite', 'blocks' => [
                ['type' => 'text', 'text' => 'fine'],
                ['type' => 'attachments', 'items' => []],
            ]]),
        )]);
    }

    public function cardBody(PageContext $ctx, string $cardId): ?PageCardBody
    {
        return new PageCardBody(items: [new PageItem(
            id: 'edit',
            title: 'Edit',
            action: ['id' => 'edit', 'kind' => 'open_form', 'label' => 'Edit', 'target' => ['table' => 'x', 'recordId' => 1]],
        )]);
    }
}
