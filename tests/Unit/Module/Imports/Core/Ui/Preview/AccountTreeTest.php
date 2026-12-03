<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Ui\Preview;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Viewer\Detail\TreeContent;
use Shipard\Module\Imports\Core\Ui\Preview\AccountsPreview;
use Shipard\Module\Imports\Core\Ui\Preview\AccountTree;
use Shipard\Module\Imports\Core\Ui\Preview\TablePreview;

/**
 * Strom účtů z plochých řádků osnovy (#185 D101): rodič podle úrovně,
 * chybějící rodič je kořen, sourozenci podle čísla, staré účty zdroje.
 */
class AccountTreeTest extends TestCase
{
    /** Řádek osnovy se strukturou odvozenou z čísla jako v dokumentu účtu. */
    private static function account(int $id, string $number, array $extra = []): array
    {
        $len = strlen($number);
        return $extra + [
            'id'            => $id,
            'number'        => $number,
            'name'          => "Account {$number}",
            'account_level' => min($len, 4),
            'g1'            => substr($number, 0, 1),
            'g2'            => $len >= 2 ? substr($number, 0, 2) : null,
            'g3'            => $len >= 3 ? substr($number, 0, 3) : null,
            'source_kind'   => null,
            'source_ref'    => null,
        ];
    }

    /** @return array<string, ?string> číslo účtu → číslo rodiče */
    private static function parents(array $rows): array
    {
        $numbers = array_column($rows, 'number', 'id');
        $out = [];
        foreach (AccountTree::withParents($rows) as $row) {
            $out[(string) $row['number']] = $row[AccountTree::PARENT] === null ? null : $numbers[$row[AccountTree::PARENT]];
        }
        return $out;
    }

    public function testParentFollowsTheLevelOfTheAccount(): void
    {
        $this->assertSame(
            ['3' => null, '31' => '3', '311' => '31', '311000' => '311', '311100' => '311', '32' => '3'],
            self::parents([
                self::account(1, '3'),
                self::account(2, '31'),
                self::account(3, '311'),
                self::account(4, '311000'),
                self::account(5, '311100'),
                self::account(6, '32'),
            ]),
        );
    }

    public function testAccountWithoutItsParentIsARoot(): void
    {
        // Analytika bez syntetiky se nezavěšuje pod skupinu ani třídu.
        $this->assertSame(
            ['3' => null, '31' => '3', '321000' => null, '5' => null, '518' => null],
            self::parents([
                self::account(1, '3'),
                self::account(2, '31'),
                self::account(3, '321000'),
                self::account(4, '5'),
                self::account(5, '518'),
            ]),
        );
    }

    public function testLevelIsDerivedFromTheNumberWhenTheRowHasNone(): void
    {
        $this->assertSame('31', AccountTree::parentNumber(['number' => '311', 'account_level' => null, 'g1' => '3', 'g2' => '31', 'g3' => '311']));
        $this->assertNull(AccountTree::parentNumber(['number' => '3', 'account_level' => 1, 'g1' => '3']));
        // Účet se nikdy nezavěsí sám pod sebe.
        $this->assertNull(AccountTree::parentNumber(['number' => '311', 'account_level' => 4, 'g1' => '3', 'g2' => '31', 'g3' => '311']));
        $this->assertNull(AccountTree::parentNumber(['number' => '311000', 'account_level' => 4, 'g1' => null, 'g2' => null, 'g3' => null]));
    }

    public function testTreeGoesDepthFirstWithSiblingsByNumber(): void
    {
        $rows = AccountTree::withParents([
            self::account(10, '5'),
            self::account(11, '311200'),
            self::account(12, '311'),
            self::account(13, '3'),
            self::account(14, '31'),
            self::account(15, '311100'),
        ]);
        $block = TreeContent::block(
            $rows,
            AccountTree::PARENT,
            [['id' => 'account', 'label' => 'Account']],
            static fn (array $row): array => ['account' => (string) $row['number']],
            AccountTree::compare(...),
        );

        $this->assertSame(
            [['3', 0, 1], ['31', 1, 1], ['311', 2, 2], ['311100', 3, 0], ['311200', 3, 0], ['5', 0, 0]],
            array_map(static fn (array $row): array => [$row['cells']['account'], $row['depth'], $row['childCount']], $block['rows']),
        );
        $this->assertSame(1, $block['expandDepth']);
    }

    public function testOldAccountsAreTheMappedKeysAndTheKeyTheRowWasCreatedFrom(): void
    {
        $rows = [
            self::account(1, '311000', ['source_kind' => 'import.testSystem', 'source_ref' => '311']),
            self::account(2, '321000'),
            // Původ z jiného zdroje se mezi staré účty nepočítá.
            self::account(3, '343000', ['source_kind' => 'import.other', 'source_ref' => '343']),
            self::account(4, '518000'),
        ];
        $old = AccountTree::oldAccounts(
            $rows,
            ['311000' => ['311100', '311', '315'], '321000' => ['325', '321', '322', '324', '323']],
            'import.testSystem',
        );

        $this->assertSame([1 => ['311', '311100', '315'], 2 => ['321', '322', '323', '324', '325']], $old);
        $this->assertSame('311, 311100, 315', TablePreview::shortList($old[1], AccountsPreview::OLD_SHOWN));
        $this->assertSame('321, 322, 323 +2', TablePreview::shortList($old[2], AccountsPreview::OLD_SHOWN));
    }
}
