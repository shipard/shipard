<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Pos\GroupDocument;

/**
 * Skupina tlačítek (#222 D3): patří jedné kase, nejde přesunout a nová se
 * řadí na konec skupin své kasy.
 */
class GroupDocumentTest extends TestCase
{
    /** @param array<string, mixed>|null $stored */
    private function doc(?array $stored = null, bool $registerExists = true, ?int $maxOrder = 2): GroupDocument
    {
        $doc = new class extends GroupDocument {
            public ?array $stored = null;
            public bool $registerExists = true;
            public ?int $next = null;
            /** @var list<array{string, string, int, string}> */
            public array $orderQueries = [];

            protected function loadGroupRow(int $id): ?array
            {
                return $this->stored;
            }

            protected function registerExists(int $registerId): bool
            {
                return $this->registerExists;
            }

            protected function nextOrderPosition(string $table, string $parentColumn, int $parentId, string $orderColumn): ?int
            {
                $this->orderQueries[] = [$table, $parentColumn, $parentId, $orderColumn];
                return $this->next;
            }

            public function saved(array $data, ?array $original = null): array
            {
                $this->beforeSave($data, $original);
                return $data;
            }
        };
        $doc->stored = $stored;
        $doc->registerExists = $registerExists;
        $doc->next = $maxOrder !== null ? $maxOrder + 1 : null;
        return $doc;
    }

    /** @return list<string> */
    private function codes(GroupDocument $doc, array $data): array
    {
        return array_map(static fn(array $e): string => $e['column'] . ':' . $e['code'], $doc->validate($data)->toArray());
    }

    public function testGroupBelongsToAnExistingRegisterAndHasAName(): void
    {
        $this->assertSame([], $this->codes($this->doc(), ['register' => 4, 'name' => 'Nápoje']));
        $this->assertSame(['register:required'], $this->codes($this->doc(), ['name' => 'Nápoje']));
        $this->assertSame(['register:invalid'], $this->codes($this->doc(registerExists: false), ['register' => 4, 'name' => 'Nápoje']));
        $this->assertSame(['name:required'], $this->codes($this->doc(), ['register' => 4, 'name' => ' ']));
    }

    public function testGroupCannotMoveToAnotherRegister(): void
    {
        $stored = ['id' => 9, 'register' => 4, 'name' => 'Nápoje', 'order_pos' => 1];

        $this->assertSame(['register:invalid'], $this->codes($this->doc($stored), ['id' => 9, 'register' => 5]));
        $this->assertSame([], $this->codes($this->doc($stored), ['id' => 9, 'name' => 'Pití']), 'částečná data: kasa z uloženého řádku');
    }

    public function testNewGroupGoesToTheEndOfItsRegister(): void
    {
        $doc = $this->doc();

        $saved = $doc->saved(['register' => 4, 'name' => ' Nápoje ']);
        $this->assertSame('Nápoje', $saved['name']);
        $this->assertSame(3, $saved['order_pos']);
        $this->assertSame([['economy_pos_groups', 'register', 4, 'order_pos']], $doc->orderQueries);

        // Existující skupina pořadí nemění.
        $kept = $doc->saved(['id' => 9, 'name' => 'Pití'], ['id' => 9, 'register' => 4, 'order_pos' => 1]);
        $this->assertArrayNotHasKey('order_pos', $kept);
        $this->assertCount(1, $doc->orderQueries);
    }
}
