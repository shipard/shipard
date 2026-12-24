<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Exchange\Resolve;

use Dibi\Connection;
use Dibi\Row;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Core\Exchange\Resolve\VatGroupCodeResolver;

/**
 * Kód daňové skupiny → id (#223 U29, U30). Pravidlo „kód, pak systémový
 * kód; koš ne, archiv ano“ je v jednom dotazu — test hlídá jeho tvar
 * a mezipaměť; nad skutečnou tabulkou ho ověřuje `ItemsApplyE2ETest`.
 */
class VatGroupCodeResolverTest extends TestCase
{
    public function testFoundGroupGivesItsIdAndIsCached(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('fetch')
            ->with(
                $this->callback(static fn(string $sql): bool => str_contains($sql, '[economy_items_vat_groups]')
                    && str_contains($sql, '[code] = %s OR [system_code] = %s')
                    && str_contains($sql, '[docState] <> %i')
                    && str_contains($sql, 'ORDER BY [code] = %s DESC')),
                'reduced',
                'reduced',
                90,
                'reduced',
            )
            ->willReturn(new Row(['id' => '2']));

        $resolver = new VatGroupCodeResolver($db);

        $this->assertSame(2, $resolver->resolve('reduced'));
        $this->assertSame(2, $resolver->resolve('reduced'), 'druhé hledání jde z mezipaměti');
    }

    public function testUnknownGroupIsNullAndTheMissIsCachedToo(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())->method('fetch')->willReturn(null);

        $resolver = new VatGroupCodeResolver($db);

        $this->assertNull($resolver->resolve('neznama'));
        $this->assertNull($resolver->resolve('neznama'));
    }

    public function testEmptyCodeIsNotLookedUp(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('fetch');

        $this->assertNull(new VatGroupCodeResolver($db)->resolve(''));
    }
}
