<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas\Records;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Core\Exchange\Records\RecordFormat;
use Shipard\Module\Core\Exchange\Records\RecordOutcome;
use Shipard\Module\Imports\Core\Areas\Records\RecordReferences;
use Shipard\Module\Imports\Core\Areas\Records\RecordResolver;
use Shipard\Module\Imports\Core\Areas\UnresolvedReference;

/**
 * Odkazy v pokynu záznamu a vyhodnocený pokyn (#185 D114, D115, task
 * import-records U3): uzel `{map, key}` kdekoli ve stromu → id, `null`,
 * „záznam se nepřevádí“, nebo nevyřešený odkaz.
 */
class RecordReferencesTest extends TestCase
{
    /** Stav položek map: id | [důvod, cíl]. */
    private const MAPS = [
        'persons' => ['table' => 'base_persons_persons', 'area' => 'persons', 'keys' => [
            'A' => 11,
            'U' => [UnresolvedReference::UNDECIDED, null],
            'S' => [UnresolvedReference::NOT_CONVERTED, null],
            'T' => [UnresolvedReference::TARGET_MISSING, '@gone'],
        ], 'labels' => ['A' => 'A — Odběratel']],
        'costCenters' => ['table' => 'economy_codebooks_cost_centers', 'area' => 'costCenters', 'keys' => [
            'B' => 22,
            'S' => [UnresolvedReference::NOT_CONVERTED, null],
            'U' => [UnresolvedReference::UNDECIDED, null],
        ], 'labels' => []],
        'numberSeries' => ['table' => 'docs_core_number_series', 'area' => 'numberSeries', 'keys' => [
            'N1' => 33,
            'N4' => [UnresolvedReference::NOT_CONVERTED, null],
        ], 'labels' => ['N4' => 'old — Zrušená řada']],
        'items' => ['table' => 'economy_items', 'area' => 'items', 'keys' => ['I1' => 44, 'I2' => 45], 'labels' => []],
        'cashDesks' => ['table' => 'economy_codebooks_cash_desks', 'area' => 'cashDesks', 'keys' => [
            'K1' => 55,
            'S' => [UnresolvedReference::NOT_CONVERTED, null],
        ], 'labels' => []],
    ];

    /** @var list<string> mapy, které se četly */
    private array $read = [];

    private function references(): RecordReferences
    {
        $plan = ConversionPlan::fromConfig(null);
        $area = $plan->area('documents');
        $this->assertNotNull($area);
        return new RecordReferences(function (string $mapId): array {
            $this->read[] = $mapId;
            return self::MAPS[$mapId] ?? ['table' => '', 'area' => null, 'keys' => [], 'labels' => []];
        }, $plan, $area);
    }

    private static function ref(string $map, string $key): array
    {
        return ['map' => $map, 'key' => $key];
    }

    public function testReferencesAreResolvedAnywhereInTheInstruction(): void
    {
        $resolved = $this->references()->resolve([
            'docType' => 'invoiceIssued',
            'numberSeries' => self::ref('numberSeries', 'N1'),
            'customer' => ['ref' => self::ref('persons', 'A'), 'name' => 'Odběratel'],
            'dimensions' => ['costCenter' => self::ref('costCenters', 'B')],
            'rows' => [
                ['item' => self::ref('items', 'I1'), 'quantity' => 2],
                ['item' => ['ref' => self::ref('items', 'I2')], 'partner' => self::ref('persons', 'A')],
            ],
            // Nativní reference formátu a objekt se stejnými klíči navíc se nechávají být.
            'supplier' => ['ref' => '@own'],
            'payment' => ['ownBankAccount' => '@acc', 'note' => ['map' => 'persons', 'key' => 'A', 'extra' => 1]],
        ]);

        $this->assertSame([], $resolved->unresolved);
        $this->assertNull($resolved->skipped);
        $this->assertSame(
            [
                'docType' => 'invoiceIssued',
                'numberSeries' => 33,
                'customer' => ['ref' => 11, 'name' => 'Odběratel'],
                'dimensions' => ['costCenter' => 22],
                'rows' => [
                    ['item' => 44, 'quantity' => 2],
                    ['item' => ['ref' => 45], 'partner' => 11],
                ],
                'supplier' => ['ref' => '@own'],
                'payment' => ['ownBankAccount' => '@acc', 'note' => ['map' => 'persons', 'key' => 'A', 'extra' => 1]],
            ],
            $resolved->payload,
        );
    }

    public function testNotConvertedEntryOfAnOptionalAreaIsAnEmptyValue(): void
    {
        // D115: Střediska jsou volitelná — „nepřevádět“ dá prázdnou hodnotu, ne nález.
        $resolved = $this->references()->resolve(['dimensions' => ['costCenter' => self::ref('costCenters', 'S')], 'rows' => []]);
        $this->assertSame([[], null], [$resolved->unresolved, $resolved->skipped]);
        $this->assertSame(['dimensions' => ['costCenter' => null], 'rows' => []], $resolved->payload);

        // Nerozhodnutá položka volitelné oblasti nálezem zůstává.
        $resolved = $this->references()->resolve(['dimensions' => ['costCenter' => self::ref('costCenters', 'U')]]);
        $this->assertSame([UnresolvedReference::UNDECIDED], array_column($resolved->unresolved, 'reason'));
    }

    public function testNotConvertedEntryOfARequiredOptionalAreaIsUnresolved(): void
    {
        // D144: Pokladny jsou volitelná oblast, faktura hotově ale pokladnu potřebuje
        // (`requiredReferences` oblasti Doklady) — „nepřevádět“ je nález, ne prázdná hodnota.
        $resolved = $this->references()->resolve(['payment' => ['method' => 'cash'], 'cashDesk' => self::ref('cashDesks', 'S')]);
        $this->assertNull($resolved->skipped);
        $this->assertSame(
            [['cashDesk', UnresolvedReference::NOT_CONVERTED, 'cashDesks']],
            array_map(static fn (UnresolvedReference $u): array => [$u->column, $u->reason, $u->area], $resolved->unresolved),
        );

        $resolved = $this->references()->resolve(['cashDesk' => self::ref('cashDesks', 'K1')]);
        $this->assertSame([[], ['cashDesk' => 55]], [$resolved->unresolved, $resolved->payload]);
    }

    public function testNotConvertedEntryOfASkipAreaSkipsTheRecord(): void
    {
        // Řada se nepřevádí → záznam také ne; ostatní nevyřešené odkazy se už nehlásí.
        $resolved = $this->references()->resolve([
            'numberSeries' => self::ref('numberSeries', 'N4'),
            'customer' => ['ref' => self::ref('persons', 'U')],
        ]);
        $this->assertSame(['area' => 'numberSeries', 'key' => 'N4', 'label' => 'old — Zrušená řada'], $resolved->skipped);
        $this->assertSame([], $resolved->unresolved);
    }

    public function testEverythingElseIsAnUnresolvedReferenceWithItsPath(): void
    {
        $resolved = $this->references()->resolve([
            'customer' => ['ref' => self::ref('persons', 'U')],
            'rows' => [
                ['partner' => self::ref('persons', 'S')],
                ['partner' => self::ref('persons', 'T'), 'item' => self::ref('items', 'I9')],
                ['account' => self::ref('accounts', '501')],
            ],
        ]);
        $this->assertNull($resolved->skipped);
        $this->assertSame(
            [
                // Osoby povinná oblast jsou: „nepřevádět“ je nález, ne prázdná hodnota.
                ['customer.ref', UnresolvedReference::UNDECIDED, 'persons', null],
                ['rows.0.partner', UnresolvedReference::NOT_CONVERTED, 'persons', null],
                ['rows.1.partner', UnresolvedReference::TARGET_MISSING, 'persons', '@gone'],
                ['rows.1.item', UnresolvedReference::MISSING, 'items', null],
                // Mapa, kterou zdroj nemá.
                ['rows.2.account', UnresolvedReference::MISSING, null, null],
            ],
            array_map(
                static fn (UnresolvedReference $reference): array => [$reference->column, $reference->reason, $reference->area, $reference->target],
                $resolved->unresolved,
            ),
        );
        // Nevyřešený uzel zůstává v pokynu, jak ho konektor poslal.
        $this->assertSame(self::ref('persons', 'U'), $resolved->payload['customer']['ref']);
        $this->assertSame('persons', $resolved->unresolved[0]->reference->map);
    }

    public function testResolverAddsTheLineageAndAFingerprintOfTheResolvedInstruction(): void
    {
        $format = new class implements RecordFormat {
            public function existing(string $lineageKind): array
            {
                return [];
            }

            public function finish(array $payload): array
            {
                return [$payload + ['finished' => true], [['code' => 'note', 'path' => '', 'message' => 'm']]];
            }

            public function apply(array $payload): RecordOutcome
            {
                return new RecordOutcome(null);
            }

            public function check(array $payload): RecordOutcome
            {
                return new RecordOutcome(null);
            }

            public function release(): void
            {
            }
        };
        $resolver = new RecordResolver($this->references(), $format, 'import.testSystem');

        $record = $resolver->resolve('R1', ['docType' => 'invoiceIssued', 'customer' => ['ref' => self::ref('persons', 'A')], 'rows' => [['item' => self::ref('items', 'I1')]]]);
        $this->assertSame(['kind' => 'import.testSystem', 'ref' => 'R1'], $record->payload['source']);
        $this->assertSame([11, 44, true], [$record->payload['customer']['ref'], $record->payload['rows'][0]['item'], $record->payload['finished']]);
        $this->assertSame(['note'], array_column($record->notes, 'code'));
        $this->assertSame(64, strlen($record->fingerprint));

        // Otisk nezávisí na pořadí klíčů, na hodnotě ano.
        $same = $resolver->resolve('R1', ['rows' => [['item' => self::ref('items', 'I1')]], 'customer' => ['ref' => self::ref('persons', 'A')], 'docType' => 'invoiceIssued']);
        $other = $resolver->resolve('R1', ['docType' => 'invoiceIssued', 'customer' => ['ref' => self::ref('persons', 'A')], 'rows' => [['item' => self::ref('items', 'I2')]]]);
        $otherKey = $resolver->resolve('R2', ['docType' => 'invoiceIssued', 'customer' => ['ref' => self::ref('persons', 'A')], 'rows' => [['item' => self::ref('items', 'I1')]]]);
        $this->assertSame($record->fingerprint, $same->fingerprint);
        $this->assertNotSame($record->fingerprint, $other->fingerprint);
        $this->assertNotSame($record->fingerprint, $otherKey->fingerprint);

        // Nevyřešený a přeskočený pokyn se nedokončuje.
        $unresolved = $resolver->resolve('R3', ['customer' => ['ref' => self::ref('persons', 'U')]]);
        $this->assertSame(['customer.ref'], array_column($unresolved->unresolved, 'column'));
        $skipped = $resolver->resolve('R4', ['numberSeries' => self::ref('numberSeries', 'N4')]);
        $this->assertSame('numberSeries', $skipped->skipped['area'] ?? null);

        // Každá mapa se za běh čte jednou.
        $references = $this->references();
        $this->read = [];
        $references->resolve(['a' => self::ref('persons', 'A'), 'b' => self::ref('persons', 'U'), 'c' => self::ref('items', 'I1')]);
        $references->resolve(['a' => self::ref('persons', 'A')]);
        $this->assertSame(['persons', 'persons', 'items', 'persons'], $this->read);
    }
}
