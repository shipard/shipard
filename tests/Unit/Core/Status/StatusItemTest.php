<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Status;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Status\StatusItem;

/** Položka stavového řádku (#128 D6): tvar pro klienta a validace v konstruktoru. */
final class StatusItemTest extends TestCase
{
    public function testToArrayCarriesTheWholeContract(): void
    {
        $item = new StatusItem(
            'imports.core.run',
            StatusItem::GROUP_JOBS,
            StatusItem::TONE_INFO,
            'clock',
            'Import',
            'Import is running.',
            50,
            [['id' => 'open', 'label' => 'Open', 'kind' => 'open_panel', 'target' => ['panelId' => 'imports']]],
            ['done' => 3, 'total' => 7, 'extra' => 'dropped'],
        );

        $this->assertSame([
            'id'       => 'imports.core.run',
            'group'    => 'jobs',
            'tone'     => 'info',
            'icon'     => 'clock',
            'label'    => 'Import',
            'text'     => 'Import is running.',
            'order'    => 50,
            'actions'  => [['id' => 'open', 'label' => 'Open', 'kind' => 'open_panel', 'target' => ['panelId' => 'imports']]],
            'progress' => ['done' => 3, 'total' => 7],
        ], $item->toArray());
    }

    public function testDefaults(): void
    {
        $row = (new StatusItem('core.readOnly', 'dataSource', 'warning', 'lock', 'Read-only', 'Text.'))->toArray();

        $this->assertSame(StatusItem::ORDER_DEFAULT, $row['order']);
        $this->assertSame([], $row['actions']);
        $this->assertNull($row['progress']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalid(): iterable
    {
        yield 'id bez prefixu modulu'   => [['id' => 'readOnly'], 'module prefix'];
        yield 'id s mezerou'            => [['id' => 'core.read only'], 'module prefix'];
        yield 'skupina device'          => [['group' => 'device'], 'device items come from the client'];
        yield 'neznámá skupina'         => [['group' => 'other'], "group 'other'"];
        yield 'neznámý tón'             => [['tone' => 'success'], "tone 'success'"];
        yield 'ikona není jméno'        => [['icon' => 'Lock Icon'], 'icon must be an icon name'];
        yield 'prázdný štítek'          => [['label' => ' '], 'label and text are required'];
        yield 'prázdný text'            => [['text' => ''], 'label and text are required'];
        yield 'akce nejsou seznam'      => [['actions' => ['a' => []]], 'actions must be a list'];
        yield 'průběh bez total'        => [['progress' => ['done' => 1]], 'progress must be'];
        yield 'průběh přes total'       => [['progress' => ['done' => 8, 'total' => 7]], 'progress must be'];
        yield 'průběh záporný'          => [['progress' => ['done' => -1, 'total' => 7]], 'progress must be'];
        yield 'průběh není celé číslo'  => [['progress' => ['done' => '1', 'total' => 7]], 'progress must be'];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('invalid')]
    public function testConstructorRejects(array $override, string $message): void
    {
        $args = $override + [
            'id' => 'core.readOnly', 'group' => 'dataSource', 'tone' => 'warning', 'icon' => 'lock',
            'label' => 'Read-only', 'text' => 'Text.',
        ];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new StatusItem(...$args);
    }
}
