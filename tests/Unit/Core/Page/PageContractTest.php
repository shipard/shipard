<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Page;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Page\PageCard;
use Shipard\Core\Page\PageCardBody;
use Shipard\Core\Page\PageContract;
use Shipard\Core\Page\PageItem;
use Shipard\Core\Page\PageResult;
use Shipard\Core\Status\StatusItemCollector;
use Shipard\Core\Viewer\Detail\DetailContent;

/**
 * Kontrakt stránky modulu (#194 D2, D4): tvar odpovědi, obsah jen ze
 * sdílených typů (i ve vnořeném `composite`), akce jen povolených druhů
 * s cílem svého druhu, štítky `{label, style}`, jedinečná id.
 */
final class PageContractTest extends TestCase
{
    private const RECORD_ACTION = [
        'id' => 'test.pages.convert', 'kind' => 'record_action', 'label' => 'Convert', 'variant' => 'primary',
        'confirm' => null, 'dialog' => null, 'target' => ['table' => 'test_table', 'recordId' => 3],
    ];
    private const OPEN_VIEWER = ['id' => 'openList', 'kind' => 'open_viewer', 'label' => 'Open list', 'target' => ['viewerId' => 'test.viewer']];
    private const OPEN_DETAIL = ['id' => 'openRecord', 'kind' => 'open_detail', 'label' => 'Open record', 'target' => ['viewerId' => 'test.viewer', 'recordId' => 3]];
    private const OPEN_PAGE = ['id' => 'openPage', 'kind' => 'open_page', 'label' => 'Open page', 'target' => ['pageId' => 'test.pages.other']];
    private const LINK = ['id' => 'link', 'kind' => 'open_viewer', 'target' => ['viewerId' => 'test.viewer']];
    private const BADGE = ['label' => 'Done', 'style' => 'success'];
    private const NOTICE = ['type' => 'notice', 'tone' => 'warning', 'text' => 'Mind the gap.'];

    public function testFullPageKeepsItsShape(): void
    {
        $page = PageContract::result(new PageResult(
            title: 'Data conversion',
            subtitle: 'Source: legacy',
            badges: [self::BADGE],
            actions: [self::RECORD_ACTION, self::OPEN_PAGE],
            notices: [self::NOTICE],
            cards: [
                new PageCard(
                    id: 'setup',
                    title: 'Setup',
                    subtitle: '2 areas',
                    badges: [self::BADGE],
                    tone: PageCard::TONE_SUCCESS,
                    open: true,
                    action: self::RECORD_ACTION,
                    actions: [self::OPEN_VIEWER],
                    body: new PageCardBody(
                        items: [new PageItem(
                            id: 'years',
                            title: 'Fiscal years',
                            link: self::LINK,
                            meta: '3 rows',
                            badges: [self::BADGE],
                            action: self::OPEN_DETAIL,
                            actions: [self::OPEN_PAGE],
                            content: ['type' => 'hint', 'text' => 'Derived from the first year.'],
                            secondary: self::OPEN_VIEWER,
                        )],
                        content: ['type' => 'composite', 'blocks' => [['type' => 'text', 'text' => 'Done.']]],
                    ),
                ),
                new PageCard(id: 'chart', title: 'Chart of accounts', muted: true, lazy: true),
                new PageCard(id: 'empty', title: 'Nothing yet'),
            ],
            refreshSeconds: 5,
        ));

        $this->assertSame(
            ['title', 'subtitle', 'badges', 'actions', 'notices', 'cards', 'refreshSeconds'],
            array_keys($page),
        );
        $this->assertSame('Data conversion', $page['title']);
        $this->assertSame(5, $page['refreshSeconds']);
        $this->assertSame([self::RECORD_ACTION, self::OPEN_PAGE], $page['actions']);

        $this->assertSame(
            [
                'id' => 'setup', 'title' => 'Setup', 'subtitle' => '2 areas', 'badges' => [self::BADGE],
                'tone' => 'success', 'muted' => false, 'open' => true,
                'action' => self::RECORD_ACTION, 'actions' => [self::OPEN_VIEWER], 'lazy' => false,
                'items' => [[
                    'id' => 'years', 'title' => 'Fiscal years', 'link' => self::LINK, 'meta' => '3 rows',
                    'badges' => [self::BADGE], 'action' => self::OPEN_DETAIL, 'secondary' => self::OPEN_VIEWER, 'actions' => [self::OPEN_PAGE],
                    'content' => ['type' => 'hint', 'text' => 'Derived from the first year.'],
                ]],
                'content' => ['type' => 'composite', 'blocks' => [['type' => 'text', 'text' => 'Done.']]],
            ],
            $page['cards'][0],
        );

        // Líná karta tělo nenese, karta bez těla ho má prázdné.
        $this->assertSame(
            [
                'id' => 'chart', 'title' => 'Chart of accounts', 'subtitle' => null, 'badges' => [],
                'tone' => 'neutral', 'muted' => true, 'open' => false, 'action' => null, 'actions' => [], 'lazy' => true,
            ],
            $page['cards'][1],
        );
        $this->assertSame([], $page['cards'][2]['items']);
        $this->assertNull($page['cards'][2]['content']);
        $this->assertFalse($page['cards'][2]['lazy']);
    }

    public function testMinimalPage(): void
    {
        $this->assertSame(
            [
                'title' => 'Empty', 'subtitle' => null, 'badges' => [], 'actions' => [],
                'notices' => [], 'cards' => [], 'refreshSeconds' => null,
            ],
            PageContract::result(new PageResult(title: 'Empty')),
        );
    }

    public function testCardBodyKeepsItsShape(): void
    {
        $body = PageContract::cardBody(new PageCardBody(
            items: [new PageItem(id: 'a', title: 'A')],
            content: ['type' => 'tree', 'columns' => [], 'rows' => [], 'expandDepth' => 1],
        ));

        $this->assertSame(
            [
                'items' => [[
                    'id' => 'a', 'title' => 'A', 'link' => null, 'meta' => null,
                    'badges' => [], 'action' => null, 'secondary' => null, 'actions' => [], 'content' => null,
                ]],
                'content' => ['type' => 'tree', 'columns' => [], 'rows' => [], 'expandDepth' => 1],
            ],
            $body,
        );
        $this->assertSame(['items' => [], 'content' => null], PageContract::cardBody(new PageCardBody()));
    }

    public function testSecondaryActionOfAnItemNeedsTheMainOne(): void
    {
        // Vedlejší tlačítko položky (#225 D11) je akce jako hlavní — a bez hlavní nedává smysl.
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('secondary needs the main action');
        PageContract::cardBody(new PageCardBody(items: [new PageItem(id: 'a', title: 'A', secondary: self::OPEN_VIEWER)]));
    }

    public function testEverySharedContentTypeIsAllowed(): void
    {
        foreach (DetailContent::SHARED_TYPES as $type) {
            $body = PageContract::cardBody(new PageCardBody(content: ['type' => $type]));
            $this->assertSame($type, $body['content']['type']);
        }
    }

    public function testActionKindsAreTheFourOfTheContract(): void
    {
        $this->assertSame(
            ['record_action', 'open_viewer', 'open_detail', 'open_page'],
            array_keys(PageContract::ACTION_KINDS),
        );
        $this->assertSame([], array_diff(PageContract::NAVIGATION_KINDS, array_keys(PageContract::ACTION_KINDS)));
        $this->assertNotContains('record_action', PageContract::NAVIGATION_KINDS);
        // Cíl `open_viewer` se jmenuje stejně jako u stavového řádku.
        $this->assertSame(StatusItemCollector::ACTION_KINDS['open_viewer'], array_key_first(PageContract::ACTION_KINDS['open_viewer']));
    }

    /** @return array<string, array{0: PageResult, 1: string}> */
    public static function brokenPages(): array
    {
        $card = static fn (mixed ...$args): PageResult => new PageResult(title: 'Page', cards: [new PageCard(...['id' => 'c', 'title' => 'Card', ...$args])]);
        $item = static fn (mixed ...$args): PageResult => $card(body: new PageCardBody(items: [new PageItem(...['id' => 'i', 'title' => 'Item', ...$args])]));
        $action = static fn (array $action): PageResult => new PageResult(title: 'Page', actions: [$action]);

        return [
            'empty title' => [new PageResult(title: ' '), 'title must be a non-empty string'],
            'badge without style' => [new PageResult(title: 'Page', badges: [['label' => 'Done']]), 'badges[0].style must be a non-empty string'],
            'badge not an array' => [new PageResult(title: 'Page', badges: ['Done']), 'badges[0] must be an array'],
            'badges not a list' => [new PageResult(title: 'Page', badges: ['a' => self::BADGE]), 'badges must be a list'],
            'notice of another type' => [new PageResult(title: 'Page', notices: [['type' => 'text', 'text' => 'x']]), 'notices[0] must be a notice block'],
            'notice without text' => [new PageResult(title: 'Page', notices: [['type' => 'notice', 'tone' => 'info']]), 'notices[0].text must be a non-empty string'],
            'notice tone' => [new PageResult(title: 'Page', notices: [['type' => 'notice', 'tone' => 'loud', 'text' => 'x']]), 'notices[0].tone is not a notice tone'],
            'zero refresh' => [new PageResult(title: 'Page', refreshSeconds: 0), 'refreshSeconds must be a positive number of seconds'],
            'card that is not a card' => [new PageResult(title: 'Page', cards: [['id' => 'c', 'title' => 'Card']]), 'cards[0] must be a PageCard'],

            'action kind open_form' => [$action(['id' => 'edit', 'kind' => 'open_form', 'label' => 'Edit', 'target' => ['table' => 't', 'recordId' => 1]]), "actions[0].kind 'open_form' is not allowed here"],
            'action kind open_panel' => [$action(['id' => 'p', 'kind' => 'open_panel', 'label' => 'Panel', 'target' => ['panelId' => 'x']]), "actions[0].kind 'open_panel' is not allowed here"],
            'action without kind' => [$action(['id' => 'x', 'label' => 'X', 'target' => []]), "actions[0].kind '' is not allowed here"],
            'action without id' => [$action(array_diff_key(self::OPEN_PAGE, ['id' => 1])), 'actions[0].id must be a non-empty string'],
            'action without label' => [$action(array_diff_key(self::OPEN_PAGE, ['label' => 1])), 'actions[0].label must be a non-empty string'],
            'action without target' => [$action(array_diff_key(self::OPEN_PAGE, ['target' => 1])), 'actions[0].target must be an object'],
            'open_page without pageId' => [$action(['target' => []] + self::OPEN_PAGE), 'actions[0].target.pageId must be a non-empty string'],
            'open_viewer without viewerId' => [$action(['target' => ['viewerId' => '']] + self::OPEN_VIEWER), 'actions[0].target.viewerId must be a non-empty string'],
            'open_detail without record' => [$action(['target' => ['viewerId' => 'test.viewer']] + self::OPEN_DETAIL), 'actions[0].target.recordId must be an integer'],
            'record_action with text id' => [$action(['target' => ['table' => 't', 'recordId' => '3']] + self::RECORD_ACTION), 'actions[0].target.recordId must be an integer'],
            'record_action without table' => [$action(['target' => ['recordId' => 3]] + self::RECORD_ACTION), 'actions[0].target.table must be a non-empty string'],
            'action not an array' => [new PageResult(title: 'Page', actions: ['open']), 'actions[0] must be an array'],
            'duplicate action id' => [new PageResult(title: 'Page', actions: [self::OPEN_PAGE, self::OPEN_PAGE]), "actions[1].id 'openPage' is used twice"],

            'card id with a slash' => [$card(id: 'a/b'), 'cards[0].id must match'],
            'empty card id' => [$card(id: ''), 'cards[0].id must match'],
            'card id too long' => [$card(id: str_repeat('a', 81)), 'cards[0].id must match'],
            'empty card title' => [$card(title: ''), 'cards[0].title must be a non-empty string'],
            'card tone' => [$card(tone: 'default'), "cards[0].tone 'default' is not a card tone"],
            'card badge' => [$card(badges: [['style' => 'info']]), 'cards[0].badges[0].label must be a non-empty string'],
            'card main action' => [$card(action: ['kind' => 'open_form'] + self::OPEN_PAGE), "cards[0].action.kind 'open_form' is not allowed here"],
            'card menu action' => [$card(actions: [self::OPEN_PAGE, ['id' => 'x']]), "cards[0].actions[1].kind '' is not allowed here"],
            'lazy card with a body' => [$card(lazy: true, body: new PageCardBody()), 'cards[0] is lazy and carries a body'],
            'duplicate card id' => [new PageResult(title: 'Page', cards: [new PageCard('c', 'One'), new PageCard('c', 'Two')]), "cards[1].id 'c' is used twice"],
            'card content of a viewer type' => [$card(body: new PageCardBody(content: ['type' => 'attachments'])), "cards[0].content uses type 'attachments'"],
            'card content without type' => [$card(body: new PageCardBody(content: ['text' => 'x'])), "cards[0].content uses type ''"],
            'nested composite content' => [
                $card(body: new PageCardBody(content: ['type' => 'composite', 'blocks' => [
                    ['type' => 'text', 'text' => 'ok'],
                    ['type' => 'composite', 'blocks' => [['type' => 'untrusted-html', 'html' => '<b>x</b>']]],
                ]])),
                "cards[0].content uses type 'untrusted-html'",
            ],
            'code block with a copy flag that is not a boolean' => [
                $card(body: new PageCardBody(content: ['type' => 'composite', 'blocks' => [['type' => 'code', 'text' => 'ls', 'copy' => 'yes']]])),
                'cards[0].content: code.copy must be a boolean',
            ],

            'item that is not an item' => [$card(body: new PageCardBody(items: [['id' => 'i', 'title' => 'Item']])), 'cards[0].items[0] must be a PageItem'],
            'empty item id' => [$item(id: ''), 'cards[0].items[0].id must be a non-empty string'],
            'empty item title' => [$item(title: ''), 'cards[0].items[0].title must be a non-empty string'],
            'duplicate item id' => [
                $card(body: new PageCardBody(items: [new PageItem('i', 'One'), new PageItem('i', 'Two')])),
                "cards[0].items[1].id 'i' is used twice",
            ],
            'item link that is a record action' => [$item(link: self::RECORD_ACTION), "cards[0].items[0].link.kind 'record_action' is not allowed here (allowed: open_viewer, open_detail, open_page)"],
            'item link without target' => [$item(link: ['id' => 'l', 'kind' => 'open_page']), 'cards[0].items[0].link.target must be an object'],
            'item action' => [$item(action: array_diff_key(self::OPEN_DETAIL, ['label' => 1])), 'cards[0].items[0].action.label must be a non-empty string'],
            'item menu' => [$item(actions: [['id' => 'x', 'kind' => 'select_row', 'label' => 'X', 'target' => []]]), "cards[0].items[0].actions[0].kind 'select_row' is not allowed here"],
            'item badge' => [$item(badges: [['label' => 'x', 'style' => '']]), 'cards[0].items[0].badges[0].style must be a non-empty string'],
            'item content of a viewer type' => [$item(content: ['type' => 'proposal']), "cards[0].items[0].content uses type 'proposal'"],
            'item content nested' => [
                $item(content: ['type' => 'composite', 'blocks' => [['type' => 'document']]]),
                "cards[0].items[0].content uses type 'document'",
            ],
        ];
    }

    #[DataProvider('brokenPages')]
    public function testBrokenPageIsRejected(PageResult $page, string $message): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage($message);

        PageContract::result($page);
    }

    public function testLinkNeedsNoLabel(): void
    {
        $page = PageContract::result(new PageResult(title: 'Page', cards: [new PageCard(
            id: 'c',
            title: 'Card',
            body: new PageCardBody(items: [new PageItem(id: 'i', title: 'Item', link: self::LINK)]),
        )]));

        $this->assertSame(self::LINK, $page['cards'][0]['items'][0]['link']);
    }

    public function testSameActionMayRepeatOnDifferentCards(): void
    {
        $page = PageContract::result(new PageResult(title: 'Page', cards: [
            new PageCard(id: 'a', title: 'A', action: self::RECORD_ACTION, actions: [self::OPEN_PAGE]),
            new PageCard(id: 'b', title: 'B', action: self::RECORD_ACTION, actions: [self::OPEN_PAGE]),
        ]));

        $this->assertCount(2, $page['cards']);
    }

    /** @return array<string, array{0: PageCardBody, 1: string}> */
    public static function brokenBodies(): array
    {
        return [
            'content of a viewer type' => [new PageCardBody(content: ['type' => 'failure']), "body.content uses type 'failure'"],
            'nested content' => [
                new PageCardBody(content: ['type' => 'composite', 'blocks' => [['type' => 'attachment-grid']]]),
                "body.content uses type 'attachment-grid'",
            ],
            'item action' => [
                new PageCardBody(items: [new PageItem('i', 'Item', action: ['id' => 'e', 'kind' => 'open_form', 'label' => 'Edit', 'target' => []])]),
                "body.items[0].action.kind 'open_form' is not allowed here",
            ],
            'items not a list' => [new PageCardBody(items: ['a' => new PageItem('i', 'Item')]), 'body.items must be a list'],
            'choice without an action' => [
                new PageCardBody(content: ['type' => 'table', 'columns' => [['id' => 'account', 'label' => 'Account']], 'rows' => [
                    ['account' => ['choice' => ['field' => 'account', 'lookup' => ['table' => 'test_targets']]]],
                ]]),
                'body.content: table rows[0].account: choice needs an action with an id',
            ],
        ];
    }

    public function testTableCellMayCarryAChoice(): void
    {
        $cell = \Shipard\Core\Viewer\ChoiceCell::cell('test.pages.choose', 'test_rows', 7, 'account', ['table' => 'test_targets']);
        $body = PageContract::cardBody(new PageCardBody(content: [
            'type' => 'table',
            'columns' => [['id' => 'account', 'label' => 'Account']],
            'rows' => [['account' => $cell]],
        ]));

        $this->assertSame($cell, $body['content']['rows'][0]['account']);
    }

    #[DataProvider('brokenBodies')]
    public function testBrokenCardBodyIsRejected(PageCardBody $body, string $message): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage($message);

        PageContract::cardBody($body);
    }

    public function testCardIdPatternFitsOneUrlSegment(): void
    {
        foreach (['setup', 'step.chart', 'area-fiscalYears', 'a_1', '7'] as $id) {
            $this->assertSame(1, preg_match(PageContract::CARD_ID_PATTERN, $id), $id);
        }
        foreach (['', '.hidden', 'a b', 'a/b', 'a?b', "a\n", 'č'] as $id) {
            $this->assertSame(0, preg_match(PageContract::CARD_ID_PATTERN, $id), $id);
        }
    }
}
