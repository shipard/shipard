<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Tasks\Core\Upgrade;

use Dibi\Connection;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Markdown\MarkdownProfile;
use Shipard\Core\Markdown\MarkdownRenderer;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Tasks\Core\Upgrade\TasksRebuildConversion;

/**
 * Převod úkolů z doby před přestavbou (#199 D11, D15, U12). „Tabulka“ je
 * pole řádků a zápisy jdou švem `$executor` — test tak ověřuje i to, že
 * druhý běh nad převedenými řádky nic nezmění.
 */
class TasksRebuildConversionTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];

    private int $writes = 0;

    private function conversion(): TasksRebuildConversion
    {
        $db = $this->createStub(Connection::class);
        $db->method('fetchAll')->willReturnCallback(function (string $sql, string $table): array {
            $this->assertSame('tasks_core_tasks', $table);
            $this->assertStringContainsString('[number] IS NULL', $sql);
            $found = [];
            foreach ($this->rows as $id => $row) {
                if ($row['number'] === null) {
                    $found[] = ['id' => $id] + $row;
                }
            }
            usort($found, static fn(array $a, array $b): int => [$a['created'], $a['id']] <=> [$b['created'], $b['id']]);
            return $found;
        });
        $db->method('fetchSingle')->willReturnCallback(
            fn(): int => max([0, ...array_map(static fn(array $row): int => (int) $row['number'], $this->rows)]),
        );

        return new TasksRebuildConversion($db, function (string $sql, mixed ...$args): int {
            $this->writes++;
            $this->assertStringContainsString('[number] IS NULL', $sql);
            [$table, $set, $id] = $args;
            $this->assertSame('tasks_core_tasks', $table);
            if (!isset($this->rows[$id]) || $this->rows[$id]['number'] !== null) {
                return 0;
            }
            $this->rows[$id] = $set + $this->rows[$id];
            return 1;
        });
    }

    private function row(int $state, string $created, ?string $description = null, ?string $modified = null): array
    {
        return [
            'number' => null, 'docState' => $state, 'docStateMain' => 1, 'description' => $description,
            'created' => $created, 'modified' => $modified, 'closed_at' => null,
        ];
    }

    public function testNumbersFollowTheOrderOfCreation(): void
    {
        $this->rows = [
            7 => $this->row(10, '2026-03-02 10:00:00'),
            3 => $this->row(10, '2026-03-05 10:00:00'),
            9 => $this->row(10, '2026-03-02 10:00:00'),
            5 => $this->row(10, '2026-01-01 08:00:00'),
        ];

        $this->assertSame(4, $this->conversion()->run());

        $this->assertSame([5 => 1, 7 => 2, 9 => 3, 3 => 4], [
            5 => $this->rows[5]['number'], 7 => $this->rows[7]['number'],
            9 => $this->rows[9]['number'], 3 => $this->rows[3]['number'],
        ]);
    }

    public function testNumbersContinueAfterTheHighestOne(): void
    {
        $this->rows = [
            1 => ['number' => 12] + $this->row(10, '2026-01-01 08:00:00'),
            2 => $this->row(10, '2026-02-01 08:00:00'),
        ];

        $this->assertSame(1, $this->conversion()->run());

        $this->assertSame(12, $this->rows[1]['number']);
        $this->assertSame(13, $this->rows[2]['number']);
    }

    public function testStatesAreMapped(): void
    {
        $this->rows = [
            1 => $this->row(10, '2026-01-01 08:00:00'),
            2 => $this->row(20, '2026-01-02 08:00:00'),
            3 => $this->row(30, '2026-01-03 08:00:00'),
            4 => $this->row(40, '2026-01-04 08:00:00', modified: '2026-02-10 09:30:00'),
            5 => $this->row(90, '2026-01-05 08:00:00'),
        ];

        $this->conversion()->run();

        $states = array_map(static fn(array $row): array => [$row['docState'], $row['docStateMain']], $this->rows);
        $this->assertSame([1 => [10, 1], 2 => [10, 1], 3 => [10, 1], 4 => [40, 4], 5 => [70, 5]], $states);

        // Uzavřené: čas poslední změny, jinak vzniku; otevřené nic.
        $this->assertSame('2026-02-10 09:30:00', $this->rows[4]['closed_at']);
        $this->assertSame('2026-01-05 08:00:00', $this->rows[5]['closed_at']);
        $this->assertNull($this->rows[1]['closed_at']);
        $this->assertNull($this->rows[3]['closed_at']);
    }

    public function testMainStatesMatchTheDocStatesConfig(): void
    {
        $this->rows = [
            1 => $this->row(10, '2026-01-01 08:00:00'),
            2 => $this->row(40, '2026-01-02 08:00:00'),
            3 => $this->row(90, '2026-01-03 08:00:00'),
        ];
        $this->conversion()->run();

        $file = dirname(__DIR__, 6) . '/modules/tasks/core/config/docStatesTasks.jsonc';
        $states = DocStateConfig::fromCfgItem(JsoncParser::parse((string) file_get_contents($file)));

        foreach ($this->rows as $row) {
            $this->assertNotNull($states->getState((int) $row['docState']));
            $this->assertSame($states->getMainState((int) $row['docState']), $row['docStateMain']);
        }
    }

    public function testDescriptionBecomesMarkdownThatLooksTheSame(): void
    {
        $plain = "Zavolat *účetní*:\n1. uzávěrka\n- přiznání\n\n# pozor";
        $this->rows = [
            1 => $this->row(10, '2026-01-01 08:00:00', $plain),
            2 => $this->row(10, '2026-01-02 08:00:00'),
        ];

        $this->conversion()->run();

        $this->assertNotSame($plain, $this->rows[1]['description']);
        $this->assertNull($this->rows[2]['description']);

        $html = (new MarkdownRenderer())->toHtml($this->rows[1]['description'], MarkdownProfile::Email);
        foreach (['<ol', '<ul', '<h1', '<h2', '<em>'] as $tag) {
            $this->assertStringNotContainsString($tag, $html);
        }
    }

    public function testSecondRunChangesNothing(): void
    {
        $this->rows = [
            1 => $this->row(20, '2026-01-01 08:00:00', 'Popis *s hvězdičkou*'),
            2 => $this->row(90, '2026-01-02 08:00:00'),
        ];

        $this->assertSame(2, $this->conversion()->run());
        $after = $this->rows;
        $writes = $this->writes;

        $this->assertSame(0, $this->conversion()->run());

        $this->assertSame($after, $this->rows);
        $this->assertSame($writes, $this->writes);
    }

    public function testNothingToConvert(): void
    {
        $this->assertSame(0, $this->conversion()->run());
        $this->assertSame(0, $this->writes);
    }
}
