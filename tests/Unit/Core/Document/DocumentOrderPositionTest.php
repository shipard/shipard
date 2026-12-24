<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Document;

use Dibi\Connection;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Document\Document;

/**
 * Document::assignOrderPosition — pořadí nového řádku na konec rodiče,
 * explicitní pořadí zůstává, úprava a řádek bez rodiče pořadí nemění.
 */
class DocumentOrderPositionTest extends TestCase
{
    private function doc(mixed $max, bool $expectQuery = true): Document
    {
        $db = $this->createMock(Connection::class);
        if ($expectQuery) {
            $db->expects($this->once())->method('fetchSingle')->willReturnCallback(
                function (mixed ...$args) use ($max): mixed {
                    $this->assertSame('SELECT MAX([sort_pos]) FROM [fake_rows] WHERE [owner] = %i', $args[0]);
                    $this->assertSame(7, $args[1]);
                    return $max;
                },
            );
        } else {
            $db->expects($this->never())->method('fetchSingle');
        }
        $doc = new class extends Document {
            public function beforeSave(array &$data, ?array $originalData = null): void
            {
                $this->assignOrderPosition($data, $originalData, 'fake_rows', 'owner', 'sort_pos');
            }
        };
        $doc->setDb($db);
        return $doc;
    }

    public function testNewRowGoesToTheEndOfItsParent(): void
    {
        $data = ['owner' => 7];
        $this->doc(3)->beforeSave($data);
        $this->assertSame(4, $data['sort_pos']);

        $first = ['owner' => 7, 'sort_pos' => 0];
        $this->doc(null)->beforeSave($first);
        $this->assertSame(1, $first['sort_pos']);
    }

    public function testExplicitOrderUpdateAndMissingParentAreLeftAlone(): void
    {
        $explicit = ['owner' => 7, 'sort_pos' => 2];
        $this->doc(9, expectQuery: false)->beforeSave($explicit);
        $this->assertSame(2, $explicit['sort_pos']);

        $update = ['id' => 5, 'owner' => 7, 'sort_pos' => 0];
        $this->doc(9, expectQuery: false)->beforeSave($update, ['id' => 5, 'owner' => 7, 'sort_pos' => 0]);
        $this->assertSame(0, $update['sort_pos']);

        $orphan = ['owner' => null];
        $this->doc(9, expectQuery: false)->beforeSave($orphan);
        $this->assertArrayNotHasKey('sort_pos', $orphan);
    }

    public function testDocumentWithoutDatabaseAssignsNothing(): void
    {
        $doc = new class extends Document {
            public function beforeSave(array &$data, ?array $originalData = null): void
            {
                $this->assignOrderPosition($data, $originalData, 'fake_rows', 'owner');
            }
        };
        $data = ['owner' => 7];
        $doc->beforeSave($data);

        $this->assertArrayNotHasKey('order_pos', $data);
    }
}
