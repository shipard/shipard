<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Exchange\Resolve;

use Dibi\Connection;
use Dibi\Row;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Core\Exchange\Resolve\KindResolver;
use Shipard\Module\Core\Exchange\Resolve\ResolveStatus;

class KindResolverTest extends TestCase
{
    // ── Strategy 1 — code, then system_code (#185 D108) ───────────────────

    /**
     * Druhy, které kód drží — odpověď jediného dotazu strategie 1.
     *
     * @param list<array{id: int, code: ?string, docState: int}> $holders
     */
    private function dbWithCodeHolders(string $expectedCode, array $holders): Connection&\PHPUnit\Framework\MockObject\MockObject
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('fetch');
        $db->method('fetchAll')->willReturnCallback(
            function (string $sql, mixed ...$params) use ($expectedCode, $holders): array {
                if (!str_contains($sql, '[code] = %s OR [system_code] = %s')) {
                    return []; // strategie 2 — název
                }
                $this->assertSame([$expectedCode, $expectedCode], $params);
                $this->assertStringNotContainsString('docState] IN', $sql, 'kód drží i druh v archivu a v koši');
                return array_map(static fn (array $row): Row => new Row($row), $holders);
            },
        );
        return $db;
    }

    public function testCodeOfASystemKindMatchesByCode(): void
    {
        $db = $this->dbWithCodeHolders('service', [['id' => 5, 'code' => 'service', 'docState' => 40]]);

        $r = (new KindResolver($db))->resolve([
            'code' => 'service',
            'name' => 'Should not matter, code wins',
            'itemType' => 1,
        ]);

        $this->assertSame(ResolveStatus::Matched, $r->status);
        $this->assertSame(5, $r->matchedId);
        $this->assertSame('code', $r->matchedBy);
    }

    public function testCodeOfACustomKindMatches(): void
    {
        // Vlastní druh nemá systémový kód — najde se podle přirozeného klíče.
        $db = $this->dbWithCodeHolders('konzultace-it', [['id' => 14, 'code' => 'Konzultace-IT', 'docState' => 10]]);

        $r = (new KindResolver($db))->resolve(['code' => 'konzultace-it']);

        $this->assertSame(ResolveStatus::Matched, $r->status);
        $this->assertSame(14, $r->matchedId);
        $this->assertSame('code', $r->matchedBy);
    }

    public function testSystemCodeStillMatchesAKindWithAnotherCode(): void
    {
        // Zpětná kompatibilita: systémový druh, který kód (ještě) nemá.
        $db = $this->dbWithCodeHolders('stock', [['id' => 6, 'code' => null, 'docState' => 40]]);

        $r = (new KindResolver($db))->resolve(['code' => 'stock']);

        $this->assertSame(6, $r->matchedId);
        $this->assertSame('system_code', $r->matchedBy);
    }

    public function testMatchInCodeWinsOverMatchInSystemCode(): void
    {
        $db = $this->dbWithCodeHolders('stock', [
            ['id' => 6, 'code' => null, 'docState' => 40],     // system_code = stock
            ['id' => 9, 'code' => 'stock', 'docState' => 40],  // code = stock
        ]);

        $r = (new KindResolver($db))->resolve(['code' => 'stock']);

        $this->assertSame(9, $r->matchedId);
        $this->assertSame('code', $r->matchedBy);
    }

    public function testDeletedOrArchivedKindIsNotMatchedByCode(): void
    {
        foreach ([90, 70] as $docState) {
            $db = $this->dbWithCodeHolders('service', [['id' => 5, 'code' => 'service', 'docState' => $docState]]);

            $this->assertSame(
                ResolveStatus::NotFound,
                (new KindResolver($db))->resolve(['code' => 'service'])->status,
                "docState {$docState}",
            );
        }
    }

    public function testCodeMissFallsThroughToName(): void
    {
        $db = $this->createMock(Connection::class);
        // Strategie 1 i 2 čtou přes fetchAll: kód nikdo nedrží, název sedí.
        $db->expects($this->exactly(2))
            ->method('fetchAll')
            ->willReturnOnConsecutiveCalls(
                [],
                [new Row(['id' => 7, 'name' => 'Konzultace', 'item_type' => 0, 'system_code' => null])],
            );

        $r = (new KindResolver($db))->resolve([
            'code' => 'nonexistent',
            'name' => 'Konzultace',
        ]);

        $this->assertSame(ResolveStatus::Matched, $r->status);
        $this->assertSame(7, $r->matchedId);
        $this->assertSame('name', $r->matchedBy);
    }

    // ── Strategy 3 — canCreate nese volný kód ─────────────────────────────

    public function testNewKindTakesTheFreeCodeOfThePayload(): void
    {
        $db = $this->dbWithCodeHolders('konzultace-it', []);

        $r = (new KindResolver($db))->resolve(['code' => 'konzultace-it', 'name' => 'Konzultace IT', 'itemType' => 0]);

        $this->assertSame(ResolveStatus::CanCreate, $r->status);
        $this->assertSame('konzultace-it', $r->createPayload['code']);
        $this->assertSame('Konzultace IT', $r->createPayload['name']);
    }

    public function testNewKindLeavesATakenOrMalformedCodeToTheGenerator(): void
    {
        // Kód drží druh v koši — unikátní index by druhý řádek nedovolil.
        $taken = $this->dbWithCodeHolders('sluzby', [['id' => 3, 'code' => 'sluzby', 'docState' => 90]]);
        $r = (new KindResolver($taken))->resolve(['code' => 'sluzby', 'name' => 'Služby']);
        $this->assertSame(ResolveStatus::CanCreate, $r->status);
        $this->assertArrayNotHasKey('code', $r->createPayload);

        foreach (['má mezeru', '@zavináč', str_repeat('x', 26)] as $code) {
            $r = (new KindResolver($this->dbWithCodeHolders($code, [])))->resolve(['code' => $code, 'name' => 'Služby']);
            $this->assertSame(ResolveStatus::CanCreate, $r->status);
            $this->assertArrayNotHasKey('code', $r->createPayload, $code);
        }

        // Bez kódu v payloadu se na držitele neptá a kód neposílá.
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())->method('fetchAll')->willReturn([]);
        $this->assertArrayNotHasKey('code', (new KindResolver($db))->resolve(['name' => 'Služby'])->createPayload);
    }

    // ── Strategy 2 — name ─────────────────────────────────────────────────

    public function testNameSingleMatch(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('fetchAll')
            ->with(
                $this->stringContains('[name] = %s'),
                'Konzultace IT',
                10, 40, 80,
                5,
            )
            ->willReturn([new Row(['id' => 8, 'name' => 'Konzultace IT', 'item_type' => 0, 'system_code' => null])]);

        $r = (new KindResolver($db))->resolve([
            'name' => 'Konzultace IT',
        ]);

        $this->assertSame(ResolveStatus::Matched, $r->status);
        $this->assertSame(8, $r->matchedId);
        $this->assertSame('name', $r->matchedBy);
    }

    public function testNameMultiMatchYieldsAmbiguous(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAll')->willReturn([
            new Row(['id' => 10, 'name' => 'Konzultace', 'item_type' => 0, 'system_code' => null]),
            new Row(['id' => 11, 'name' => 'Konzultace', 'item_type' => 1, 'system_code' => null]),
        ]);

        $r = (new KindResolver($db))->resolve([
            'name' => 'Konzultace',
        ]);

        $this->assertSame(ResolveStatus::Ambiguous, $r->status);
        $this->assertCount(2, $r->candidates);
        $this->assertSame(10, $r->candidates[0]['id']);
        $this->assertSame(11, $r->candidates[1]['id']);
    }

    public function testNameWhitespaceIsTrimmed(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('fetchAll')
            ->with(
                $this->stringContains('[name] = %s'),
                'Konzultace', // trimmed
                10, 40, 80,
                5,
            )
            ->willReturn([new Row(['id' => 12, 'name' => 'Konzultace', 'item_type' => 0, 'system_code' => null])]);

        $r = (new KindResolver($db))->resolve([
            'name' => '   Konzultace   ',
        ]);

        $this->assertSame(12, $r->matchedId);
    }

    // ── Strategy 3 — itemType fallback ────────────────────────────────────

    public function testItemTypeFallbackWhenOnlyItemTypeProvided(): void
    {
        // Výchozí druh typu položky (#185 D108) — jediný dotaz
        // `ItemKinds::defaultFor()`: systémový druh typu má přednost.
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('fetch');
        $db->expects($this->once())
            ->method('fetchSingle')
            ->with(
                $this->logicalAnd(
                    $this->stringContains('economy_items_kinds'),
                    $this->stringContains('item_type = %i'),
                ),
                1,
                [10, 40, 80],
                ['stock'], // itemType=1 → systémový kód ze seedu
            )
            ->willReturn(20);

        $r = (new KindResolver($db))->resolve([
            'itemType' => 1,
        ]);

        $this->assertSame(ResolveStatus::Matched, $r->status);
        $this->assertSame(20, $r->matchedId);
        $this->assertSame('itemTypeFallback', $r->matchedBy);
    }

    public function testItemTypeFallbackWithoutALiveKindOfTheTypeIsNotFound(): void
    {
        // Zdroj dat bez živého druhu typu: Dibi vrací false, nic se nehádá.
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())->method('fetchSingle')->willReturn(false);

        $r = (new KindResolver($db))->resolve(['itemType' => 2]);

        $this->assertSame(ResolveStatus::NotFound, $r->status);
    }

    public function testNameMissYieldsCanCreateBeforeItemTypeFallback(): void
    {
        $db = $this->createMock(Connection::class);
        // Strategie 1 (kód 'svc-typo') i 2 (název) minou. Na výchozí druh
        // typu se neptá — strategie 3 (canCreate z názvu) vyhrává, výslovný
        // název je silnější signál než itemType.
        $db->expects($this->never())->method('fetchSingle');
        $db->method('fetchAll')->willReturn([]);

        $r = (new KindResolver($db))->resolve([
            'code'     => 'svc-typo',
            'name'     => 'Konzultace',
            'itemType' => 0,
        ]);

        $this->assertSame(ResolveStatus::CanCreate, $r->status);
        $this->assertSame('Konzultace', $r->createPayload['name']);
        $this->assertSame(0, $r->createPayload['item_type']);
    }

    public function testItemTypeFallbackAsksForTheDefaultKindOfEachType(): void
    {
        $expected = [0 => 'service', 1 => 'stock', 2 => 'accounting', 3 => 'other'];
        foreach ($expected as $type => $systemCode) {
            $db = $this->createMock(Connection::class);
            $db->expects($this->once())
                ->method('fetchSingle')
                ->with($this->stringContains('system_code IN %in'), $type, [10, 40, 80], [$systemCode])
                ->willReturn(30 + $type);

            $r = (new KindResolver($db))->resolve(['itemType' => $type]);
            $this->assertSame(ResolveStatus::Matched, $r->status, "itemType={$type} should resolve");
            $this->assertSame('itemTypeFallback', $r->matchedBy);
            $this->assertSame(30 + $type, $r->matchedId);
        }
    }

    public function testItemTypeTheSeedDoesNotKnowHasNoDefaultKind(): void
    {
        $db = $this->createMock(Connection::class);
        // itemType=7 žádný druh nemá — jeden dotaz na výchozí druh, pak notFound.
        $db->expects($this->never())->method('fetch');
        $db->expects($this->never())->method('fetchAll');
        $db->expects($this->once())->method('fetchSingle')->with($this->anything(), 7, [10, 40, 80])->willReturn(false);

        $r = (new KindResolver($db))->resolve(['itemType' => 7]);

        $this->assertSame(ResolveStatus::NotFound, $r->status);
    }

    public function testNameMissWithItemTypeYieldsCanCreateCarryingItemType(): void
    {
        $db = $this->createMock(Connection::class);
        // No code → no fetch probe. name miss → strategy 3 canCreate
        // (fires before itemTypeFallback because name is the stronger
        // signal). No fallback probe needed.
        $db->expects($this->never())->method('fetch');
        $db->method('fetchAll')->willReturn([]);

        $r = (new KindResolver($db))->resolve([
            'name' => 'Účetní operace',
            'itemType' => 2,
        ]);

        $this->assertSame(ResolveStatus::CanCreate, $r->status);
        $this->assertSame('Účetní operace', $r->createPayload['name']);
        $this->assertSame(2, $r->createPayload['item_type']);
    }

    // ── Strategy 4 — canCreate ────────────────────────────────────────────

    public function testNameOnlyNoMatchYieldsCanCreateWithItemTypeOther(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAll')->willReturn([]);

        $r = (new KindResolver($db))->resolve([
            'name' => 'Nový druh',
        ]);

        $this->assertSame(ResolveStatus::CanCreate, $r->status);
        $this->assertSame('Nový druh', $r->createPayload['name']);
        $this->assertSame(3, $r->createPayload['item_type'], 'item_type defaults to 3 (Other) when not hinted');
        $this->assertSame(40, $r->createPayload['docState']);
        $this->assertSame(2, $r->createPayload['docStateMain']);
    }

    public function testCanCreatePayloadCarriesProvidedItemType(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetch')->willReturn(null);
        $db->method('fetchAll')->willReturn([]);

        $r = (new KindResolver($db))->resolve([
            'name' => 'Hardware notebooky',
            'itemType' => 1,
        ]);

        $this->assertSame(ResolveStatus::CanCreate, $r->status);
        $this->assertSame(1, $r->createPayload['item_type']);
    }

    // ── No hint at all ────────────────────────────────────────────────────

    public function testEmptyKindYieldsNotFound(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('fetch');
        $db->expects($this->never())->method('fetchAll');

        $r = (new KindResolver($db))->resolve([]);

        $this->assertSame(ResolveStatus::NotFound, $r->status);
    }

    public function testWhitespaceOnlyCodeAndNameAreIgnored(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('fetch');
        $db->expects($this->never())->method('fetchAll');

        $r = (new KindResolver($db))->resolve([
            'code' => '   ',
            'name' => '',
        ]);

        $this->assertSame(ResolveStatus::NotFound, $r->status);
    }

    // ── docState filter ──────────────────────────────────────────────────
}
