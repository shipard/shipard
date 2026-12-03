<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Viewer\Detail;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Core\Viewer\Detail\DetailContent;
use Shipard\Core\Viewer\Detail\TreeContent;
use Shipard\Core\Viewer\TableViewer;

/**
 * Blok obsahu `tree` (#194 D6): řádky v pořadí průchodu do hloubky ve tvaru
 * stromu vieweru, stromový sloupec první, chybějící rodič = kořen a nad
 * stropem hláška místo stromu — strom se neořezává.
 */
class TreeContentTest extends TestCase
{
    private const COLUMNS = [
        ['id' => 'name', 'label' => 'Account', 'tree' => true],
        ['id' => 'kind', 'label' => 'Kind', 'width' => '8rem'],
    ];

    /** @return array<string, mixed> */
    private static function row(int $id, ?int $parent, string $code): array
    {
        return ['id' => $id, 'parent' => $parent, 'code' => $code];
    }

    /** @return array<string, mixed> */
    private static function cells(array $row): array
    {
        return ['name' => [['text' => $row['code']]], 'kind' => 'balance'];
    }

    private static function byCode(array $a, array $b): int
    {
        return strcmp($a['code'], $b['code']);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private static function block(array $rows, int $expandDepth = 1): array
    {
        return TreeContent::block($rows, 'parent', self::COLUMNS, self::cells(...), self::byCode(...), $expandDepth);
    }

    public function testTreeIsASharedContentType(): void
    {
        $this->assertContains(TreeContent::TYPE, DetailContent::TYPES);
        $this->assertContains(TreeContent::TYPE, DetailContent::SHARED_TYPES);
        $this->assertSame(TableViewer::TREE_MAX_NODES, TreeContent::MAX_ROWS);
    }

    public function testRowsComeInDepthFirstOrderWithDepthAndChildCount(): void
    {
        $block = self::block([
            self::row(4, 2, '311'),
            self::row(1, null, '6'),
            self::row(2, null, '3'),
            self::row(3, 2, '321'),
            self::row(5, 4, '311100'),
        ]);

        $this->assertSame('tree', $block['type']);
        $this->assertSame(1, $block['expandDepth']);
        $this->assertSame(
            [
                ['id' => 2, 'parent' => null, 'depth' => 0, 'childCount' => 2],
                ['id' => 4, 'parent' => 2, 'depth' => 1, 'childCount' => 1],
                ['id' => 5, 'parent' => 4, 'depth' => 2, 'childCount' => 0],
                ['id' => 3, 'parent' => 2, 'depth' => 1, 'childCount' => 0],
                ['id' => 1, 'parent' => null, 'depth' => 0, 'childCount' => 0],
            ],
            array_map(static fn (array $row): array => array_diff_key($row, ['cells' => true]), $block['rows']),
        );
        $this->assertSame(
            ['name' => [['text' => '3']], 'kind' => 'balance'],
            $block['rows'][0]['cells'],
        );
    }

    public function testRowsCarryOnlyTheViewerTreeShape(): void
    {
        $block = self::block([self::row(1, null, '6')]);

        $this->assertSame(['id', 'parent', 'depth', 'childCount', 'cells'], array_keys($block['rows'][0]));
    }

    public function testMissingParentMakesARoot(): void
    {
        $block = self::block([self::row(7, 99, '602'), self::row(8, 7, '602100')]);

        $this->assertSame([7, 8], array_column($block['rows'], 'id'));
        $this->assertNull($block['rows'][0]['parent']);
        $this->assertSame(0, $block['rows'][0]['depth']);
        $this->assertSame(7, $block['rows'][1]['parent']);
    }

    public function testSiblingsDefaultToIdOrder(): void
    {
        $block = TreeContent::block(
            [self::row(3, null, 'a'), self::row(1, null, 'c'), self::row(2, null, 'b')],
            'parent',
            self::COLUMNS,
            self::cells(...),
        );

        $this->assertSame([1, 2, 3], array_column($block['rows'], 'id'));
    }

    public function testTreeColumnComesFirst(): void
    {
        $block = TreeContent::block(
            [self::row(1, null, '6')],
            'parent',
            [
                ['id' => 'kind', 'label' => 'Kind', 'width' => 120, 'align' => 'right'],
                ['id' => 'name', 'label' => 'Account', 'tree' => true],
            ],
            self::cells(...),
        );

        $this->assertSame(
            [
                ['id' => 'name', 'label' => 'Account', 'tree' => true],
                ['id' => 'kind', 'label' => 'Kind', 'width' => 120, 'align' => 'right'],
            ],
            $block['columns'],
        );
    }

    public function testFirstColumnIsTheTreeColumnWithoutAFlag(): void
    {
        $block = TreeContent::block(
            [self::row(1, null, '6')],
            'parent',
            [['id' => 'name', 'label' => 'Account'], ['id' => 'kind', 'label' => 'Kind']],
            self::cells(...),
        );

        $this->assertSame(['id' => 'name', 'label' => 'Account', 'tree' => true], $block['columns'][0]);
        $this->assertArrayNotHasKey('tree', $block['columns'][1]);
    }

    public function testCellsKeepOnlyDeclaredColumnsAndNumbersBecomeText(): void
    {
        $block = TreeContent::block(
            [self::row(1, null, '6')],
            'parent',
            self::COLUMNS,
            static fn (array $row): array => ['name' => 42, 'kind' => null, 'extra' => 'dropped'],
        );

        $this->assertSame(['name' => '42'], $block['rows'][0]['cells']);
    }

    public function testCellOutsideTheSpanShapeIsRejected(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage("cell 'name' of row 1");

        TreeContent::block(
            [self::row(1, null, '6')],
            'parent',
            self::COLUMNS,
            static fn (array $row): array => ['name' => [['html' => '<b>6</b>']]],
        );
    }

    public function testExpandDepthIsPassedThrough(): void
    {
        $this->assertSame(0, self::block([self::row(1, null, '6')], 0)['expandDepth']);
        $this->assertSame(3, self::block([self::row(1, null, '6')], 3)['expandDepth']);
    }

    public function testNegativeExpandDepthIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::block([self::row(1, null, '6')], -1);
    }

    /** @return array<string, array{0: list<mixed>, 1: string}> */
    public static function invalidColumns(): array
    {
        return [
            'empty' => [[], 'non-empty list'],
            'no id' => [[['label' => 'A']], 'columns[0].id'],
            'no label' => [[['id' => 'a']], 'columns[0].label'],
            'duplicate id' => [[['id' => 'a', 'label' => 'A'], ['id' => 'a', 'label' => 'B']], "'a' is used twice"],
            'two tree columns' => [
                [['id' => 'a', 'label' => 'A', 'tree' => true], ['id' => 'b', 'label' => 'B', 'tree' => true]],
                'only one column',
            ],
            'width in px text' => [[['id' => 'a', 'label' => 'A', 'width' => '120px']], 'columns[0].width'],
            'zero width' => [[['id' => 'a', 'label' => 'A', 'width' => 0]], 'columns[0].width'],
            'align' => [[['id' => 'a', 'label' => 'A', 'align' => 'center']], 'columns[0].align'],
        ];
    }

    /**
     * @param list<mixed> $columns
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidColumns')]
    public function testInvalidColumnsAreRejected(array $columns, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        TreeContent::block([self::row(1, null, '6')], 'parent', $columns, self::cells(...));
    }

    public function testRowsAtTheLimitStillMakeATree(): void
    {
        $rows = [];
        for ($id = 1; $id <= TreeContent::MAX_ROWS; $id++) {
            $rows[] = ['id' => $id, 'parent' => null, 'code' => (string) $id];
        }

        $block = TreeContent::block($rows, 'parent', self::COLUMNS, self::cells(...));

        $this->assertSame('tree', $block['type']);
        $this->assertCount(TreeContent::MAX_ROWS, $block['rows']);
    }

    public function testRowsOverTheLimitGiveANoticeInsteadOfACutTree(): void
    {
        $rows = [];
        for ($id = 1; $id <= TreeContent::MAX_ROWS + 1; $id++) {
            $rows[] = ['id' => $id, 'parent' => null, 'code' => (string) $id];
        }
        $called = false;

        $block = TreeContent::block($rows, 'parent', self::COLUMNS, static function (array $row) use (&$called): array {
            $called = true;
            return [];
        });

        $this->assertSame(
            ['type' => 'notice', 'tone' => 'warning', 'text' => 'The tree has 5001 rows — too many to display.'],
            $block,
        );
        $this->assertFalse($called, 'nad stropem se buňky neskládají');
        $this->assertContains($block['type'], DetailContent::SHARED_TYPES);
    }

    public function testLimitNoticeUsesTheCatalogText(): void
    {
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnMap([
            [TreeContent::TEXTS_ITEM, ['texts' => ['treeTooMany' => ['name' => 'Strom má {count} řádků.']]]],
        ]);
        $rows = [];
        for ($id = 1; $id <= TreeContent::MAX_ROWS + 2; $id++) {
            $rows[] = ['id' => $id, 'parent' => null, 'code' => (string) $id];
        }

        $block = TreeContent::block($rows, 'parent', self::COLUMNS, self::cells(...), config: $config);

        $this->assertSame('Strom má 5002 řádků.', $block['text']);
    }

    /** Anglický fallback v PHP je znak po znaku holé `name` katalogu. */
    public function testFallbackMatchesTheCatalog(): void
    {
        $catalog = JsoncParser::parseFile(__DIR__ . '/../../../../../modules/core/system/config/viewerDetailLabels.jsonc');
        $rows = [];
        for ($id = 1; $id <= TreeContent::MAX_ROWS + 1; $id++) {
            $rows[] = ['id' => $id, 'parent' => null, 'code' => (string) $id];
        }

        $block = TreeContent::block($rows, 'parent', self::COLUMNS, self::cells(...));

        $this->assertSame(
            str_replace('{count}', '5001', $catalog['texts']['treeTooMany']['name']),
            $block['text'],
        );
    }
}
