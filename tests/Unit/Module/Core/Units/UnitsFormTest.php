<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Units;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Core\Units\UnitsForm;

/** Kód jednotky ve formuláři (#185 D138, U1): návrh nové jednotce, pevný u systémové. */
class UnitsFormTest extends TestCase
{
    use UnitDbTrait;

    /** @param list<array<string, mixed>> $units */
    private function form(array $units = []): UnitsForm
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('getDibiConnection')->willReturn($this->unitsDb($units));
        $form = new UnitsForm('core_units');
        $form->setDb($db);
        return $form;
    }

    /** @return array<string, mixed> prvek formuláře podle sloupce */
    private static function element(array $definition, string $column): array
    {
        $found = null;
        $walk = static function (array $node) use (&$walk, &$found, $column): void {
            if (($node['column'] ?? null) === $column) {
                $found ??= $node;
                return;
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($definition);
        self::assertNotNull($found, "formulář nemá prvek {$column}");
        return $found;
    }

    public function testNewUnitGetsTheCodeFromTheShortcut(): void
    {
        $form = $this->form([['id' => 1, 'name' => 'Běžný metr', 'shortcut' => 'bm', 'code' => 'bm', 'docState' => 40]]);

        $result = $form->recalculate('shortcut', ['name' => 'Běžný metr', 'shortcut' => 'bm', 'code' => '']);
        $this->assertSame('bm-2', $result->data['code']);

        $byName = $form->recalculate('name', ['name' => 'Paleta', 'shortcut' => '', 'code' => null]);
        $this->assertSame('paleta', $byName->data['code']);
    }

    public function testFilledCodeAndStoredUnitAreLeftAlone(): void
    {
        $form = $this->form();

        $filled = $form->recalculate('shortcut', ['name' => 'Paleta', 'shortcut' => 'pal', 'code' => 'moje']);
        $this->assertSame('moje', $filled->data['code']);

        $stored = $form->recalculate('shortcut', ['id' => 7, 'name' => 'Paleta', 'shortcut' => 'pal', 'code' => '']);
        $this->assertSame('', $stored->data['code'], 'existující jednotce kód doplní až dokument');

        $empty = $form->recalculate('shortcut', ['name' => '', 'shortcut' => '', 'code' => '']);
        $this->assertSame('', $empty->data['code'], 'bez zkratky a názvu není z čeho navrhnout');

        $other = $form->recalculate('quantity', ['name' => 'Paleta', 'shortcut' => 'pal', 'code' => '']);
        $this->assertSame('', $other->data['code']);
    }

    public function testCodeOfASystemUnitIsReadOnly(): void
    {
        $form = $this->form();

        $system = $form->buildFormDefinition(['id' => 1, 'name' => 'Kus', 'shortcut' => 'ks', 'code' => 'pcs', 'system_code' => 'pcs'], false)->toArray();
        $this->assertTrue((bool) (self::element($system, 'code')['read_only'] ?? false));

        $own = $form->buildFormDefinition(['id' => 2, 'name' => 'Paleta', 'shortcut' => 'pal', 'code' => 'pal'], false)->toArray();
        $this->assertFalse((bool) (self::element($own, 'code')['read_only'] ?? false));

        $new = $form->buildFormDefinition([], true)->toArray();
        $this->assertFalse((bool) (self::element($new, 'code')['read_only'] ?? false));
        $this->assertSame('reload', self::element($new, 'shortcut')['triggers'] ?? null);
    }
}
