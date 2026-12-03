<?php

declare(strict_types=1);

namespace Shipard\Module\Test\Pages;

use Shipard\Core\Page\ContentPage;
use Shipard\Core\Page\PageCard;
use Shipard\Core\Page\PageCardBody;
use Shipard\Core\Page\PageContext;
use Shipard\Core\Page\PageItem;
use Shipard\Core\Page\PageResult;
use Shipard\Core\Viewer\Detail\TreeContent;

/**
 * Fixture (#194 U7): stránka se vším, co kontrakt umí — hlavička se
 * štítkem, hláška, akce záznamu z `test.uiExtensions` nad prvním záznamem
 * fixturní tabulky, karta s tělem (položka s odkazem, štítkem, akcí
 * a obsahem), líná karta se stromem, tlumená karta a líná karta, jejíž tělo
 * spadne. Bez záznamu v tabulce je stránka bez akcí záznamu.
 */
final class DemoPage implements ContentPage
{
    public const string TABLE = 'test_uihost_records';

    public const string CARD_BODY = 'withBody';
    public const string CARD_TREE = 'lazyTree';
    public const string CARD_MUTED = 'muted';
    public const string CARD_FAILING = 'failing';

    private const string PING = 'test.uiExtensions.ping';

    public function build(PageContext $ctx): PageResult
    {
        $actions = $this->recordActions($ctx);
        $ping = null;
        foreach ($actions as $action) {
            if ($action['id'] === self::PING) {
                $ping = $action;
            }
        }
        $self = ['id' => 'reload', 'kind' => 'open_page', 'label' => 'Open this page', 'target' => ['pageId' => $ctx->pageId]];

        return new PageResult(
            title: 'Demo page',
            subtitle: 'Fixture page of the test.pages module',
            badges: [['label' => 'Fixture', 'style' => 'info']],
            actions: [...$actions, $self],
            notices: [['type' => 'notice', 'tone' => 'info', 'text' => 'This page exists only for tests.']],
            cards: [
                new PageCard(
                    id: self::CARD_BODY,
                    title: 'Card with a body',
                    subtitle: 'One item and a table',
                    badges: [['label' => 'Done', 'style' => 'success']],
                    tone: PageCard::TONE_SUCCESS,
                    open: true,
                    action: $ping,
                    actions: [['id' => 'list', 'kind' => 'open_viewer', 'label' => 'Open the list', 'target' => ['viewerId' => 'test.uiHost.records']]],
                    body: new PageCardBody(
                        items: [
                            new PageItem(
                                id: 'first',
                                title: 'First item',
                                link: ['id' => 'open', 'kind' => 'open_page', 'target' => ['pageId' => $ctx->pageId]],
                                meta: '3 rows, 1 to decide',
                                badges: [['label' => 'To decide', 'style' => 'warning']],
                                action: $ping,
                                actions: [$self],
                                content: ['type' => 'hint', 'text' => 'Content under the item.'],
                            ),
                            new PageItem(id: 'second', title: 'Second item'),
                        ],
                        content: [
                            'type'    => 'table',
                            'columns' => [['id' => 'name', 'label' => 'Name'], ['id' => 'count', 'label' => 'Count', 'align' => 'right']],
                            'rows'    => [['name' => 'Alpha', 'count' => '1'], ['name' => 'Beta', 'count' => '2']],
                        ],
                    ),
                ),
                new PageCard(id: self::CARD_TREE, title: 'Lazy card with a tree', subtitle: 'Loaded when opened', lazy: true),
                new PageCard(id: self::CARD_MUTED, title: 'Muted card', subtitle: 'Not yet', muted: true),
                new PageCard(id: self::CARD_FAILING, title: 'Card that fails', tone: PageCard::TONE_WARNING, lazy: true),
            ],
        );
    }

    public function cardBody(PageContext $ctx, string $cardId): ?PageCardBody
    {
        return match ($cardId) {
            self::CARD_TREE    => new PageCardBody(content: $this->tree()),
            self::CARD_FAILING => throw new \RuntimeException('fixture card body failure'),
            default            => null,
        };
    }

    /** @return list<array<string, mixed>> */
    private function recordActions(PageContext $ctx): array
    {
        if (!$ctx->hasTable(self::TABLE)) {
            return [];
        }
        $record = $ctx->db->fetchRow('SELECT * FROM %n ORDER BY [id] LIMIT 1', self::TABLE);

        return $record === null ? [] : $ctx->recordActions(self::TABLE, $record, (int) $record['id']);
    }

    /** @return array<string, mixed> */
    private function tree(): array
    {
        return TreeContent::block(
            [
                ['id' => 1, 'parent' => null, 'code' => '3', 'name' => 'Settlement accounts'],
                ['id' => 2, 'parent' => 1, 'code' => '311', 'name' => 'Receivables'],
                ['id' => 3, 'parent' => 2, 'code' => '311100', 'name' => 'Domestic receivables'],
                ['id' => 4, 'parent' => 1, 'code' => '321', 'name' => 'Payables'],
                ['id' => 5, 'parent' => null, 'code' => '6', 'name' => 'Revenues'],
            ],
            'parent',
            [['id' => 'code', 'label' => 'Account', 'tree' => true], ['id' => 'name', 'label' => 'Name']],
            static fn (array $row): array => ['code' => $row['code'], 'name' => $row['name']],
            static fn (array $a, array $b): int => strcmp($a['code'], $b['code']),
        );
    }
}
