<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Viewer\Detail;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Viewer\Detail\ActionsContent;
use Shipard\Core\Viewer\Detail\DetailContent;

/**
 * Blok obsahu `actions` (#197 U21): řada tlačítek ve tvaru akce detailu,
 * neplatný tvar je výjimka jako u ostatních pomocníků obsahu.
 */
class ActionsContentTest extends TestCase
{
    private const ADD = [
        'id' => 'test.add',
        'label' => 'Add rule',
        'kind' => 'open_form',
        'variant' => 'primary',
        'icon' => 'add',
        'target' => ['table' => 'economy_accounting_rules', 'mode' => 'create', 'preset' => ['item_kind' => 5]],
    ];

    public function testBlockKeepsItemsAsGiven(): void
    {
        $open = ['id' => 'test.open', 'label' => 'Open', 'kind' => 'open_viewer', 'target' => ['viewerId' => 'x']];
        $block = ActionsContent::block([self::ADD, $open]);

        $this->assertSame(['type' => 'actions', 'items' => [self::ADD, $open]], $block);
        $this->assertSame([], DetailContent::unsharedTypes($block));
    }

    public function testConfirmAndIconMayBeNull(): void
    {
        $item = ['id' => 'a', 'label' => 'A', 'kind' => 'record_action', 'icon' => null, 'confirm' => null];
        $this->assertSame([$item], ActionsContent::block([$item])['items']);
    }

    /** @return iterable<string, array{0: list<mixed>, 1: string}> */
    public static function invalidItems(): iterable
    {
        yield 'empty list' => [[], 'items must be a non-empty list'];
        yield 'not a list' => [['a' => self::ADD], 'items must be a non-empty list'];
        yield 'not an object' => [['x'], 'items[0] must be an object'];
        yield 'missing id' => [[array_diff_key(self::ADD, ['id' => 0])], 'items[0].id'];
        yield 'blank label' => [[['label' => ' '] + self::ADD], 'items[0].label'];
        yield 'unknown kind' => [[['kind' => 'button'] + self::ADD], 'items[0].kind'];
        yield 'target not object' => [[['target' => 'x'] + self::ADD], 'items[0].target'];
        yield 'unknown variant' => [[['variant' => 'ghost'] + self::ADD], 'items[0].variant'];
        yield 'blank icon' => [[['icon' => ''] + self::ADD], 'items[0].icon'];
        yield 'blank confirm' => [[self::ADD, ['confirm' => ' '] + self::ADD], 'items[1].confirm'];
    }

    /** @param list<mixed> $items */
    #[DataProvider('invalidItems')]
    public function testInvalidShapeIsRejected(array $items, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        ActionsContent::block($items);
    }
}
