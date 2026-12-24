<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Document;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\AbstractParentStateLockProvider;

/**
 * Zámek řádku podle stavu rodiče: stavy `readOnly` ze sady rodiče, uložený
 * i nově zadaný rodič, řádek ob jednu úroveň (`stateHolderIds()`), popisek
 * a degradace bez databáze, bez sady stavů a bez rodiče.
 */
class AbstractParentStateLockProviderTest extends TestCase
{
    private const STATES = [
        '10' => ['stateName' => 'Koncept', 'stateStyle' => 'concept'],
        '80' => ['stateName' => 'V opravě', 'stateStyle' => 'edit'],
        '40' => ['stateName' => 'V pořádku', 'stateStyle' => 'done', 'readOnly' => 1],
        '90' => ['stateName' => 'Smazáno', 'stateStyle' => 'delete', 'readOnly' => 1],
    ];

    private function provider(bool $withStates = true): FakeParentStateLockProvider
    {
        $provider = (new FakeParentStateLockProvider())->withDb();
        $provider->parents = [
            1 => ['name' => 'Koncept', 'docState' => 10],
            2 => ['name' => 'V opravě', 'docState' => 80],
            3 => ['name' => 'Bar', 'docState' => 40],
            4 => ['name' => '', 'docState' => 90],
        ];
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(
            static fn (string $id): mixed => $withStates && $id === 'fake.states' ? self::STATES : null,
        );
        $provider->setConfig($config);
        return $provider;
    }

    public function testRowIsLockedOnlyWhenTheParentStateIsReadOnly(): void
    {
        $provider = $this->provider();

        $this->assertSame([], $provider->lockReasons('fake_rows', ['parent' => 1], null));
        $this->assertSame([], $provider->lockReasons('fake_rows', ['parent' => 2], ['parent' => 2]));

        $reasons = $provider->lockReasons('fake_rows', ['parent' => 3], ['parent' => 3]);
        $this->assertCount(1, $reasons);
        $this->assertSame('fake_parent_state', $reasons[0]->source);
        $this->assertSame('Parent Bar is read-only.', $reasons[0]->title);
        $this->assertSame('State: V pořádku.', $reasons[0]->message);
        $this->assertSame(900, $reasons[0]->subjectTableId);
        $this->assertSame(3, $reasons[0]->subjectRowId);
        $this->assertSame(['label' => 'Bar', 'state' => 'V pořádku', 'docState' => 40], $reasons[0]->params);
    }

    public function testBothStoredAndNewParentAreChecked(): void
    {
        $provider = $this->provider();

        // Řádek přesouvaný z potvrzeného rodiče do konceptu i naopak.
        $this->assertCount(1, $provider->lockReasons('fake_rows', ['parent' => 1], ['parent' => 3]));
        $this->assertCount(1, $provider->lockReasons('fake_rows', ['parent' => 3], ['parent' => 1]));
        $this->assertSame([[1, 3], [3, 1]], $provider->queries);
    }

    public function testParentWithoutNameIsLabelledByItsId(): void
    {
        $reasons = $this->provider()->lockReasons('fake_rows', ['parent' => 4], null);

        $this->assertSame('Parent #4 is read-only.', $reasons[0]->title);
    }

    public function testRowOneLevelDeeperResolvesTheStateHolder(): void
    {
        $provider = $this->provider();
        // Sloupec řádku míří na mezilehlý záznam (skupina), stavy nese až jeho rodič.
        $provider->holders = [21 => 1, 22 => 3, 23 => 3];

        $this->assertSame([], $provider->lockReasons('fake_rows', ['parent' => 21], null));
        $reasons = $provider->lockReasons('fake_rows', ['parent' => 22], ['parent' => 23]);

        $this->assertCount(1, $reasons, 'dva mezilehlé záznamy téhož rodiče dají jeden důvod');
        $this->assertSame(3, $reasons[0]->subjectRowId);
        $this->assertSame([[1], [3]], $provider->queries);

        // Mezilehlý záznam, který neexistuje, nikam nevede — nezamyká.
        $this->assertSame([], $provider->lockReasons('fake_rows', ['parent' => 99], null));
    }

    public function testNothingIsLockedWithoutDatabaseStatesOrParent(): void
    {
        $this->assertSame([], $this->provider(withStates: false)->lockReasons('fake_rows', ['parent' => 3], null));

        $provider = $this->provider();
        $this->assertSame([], $provider->lockReasons('fake_rows', [], null));
        $this->assertSame([], $provider->lockReasons('fake_rows', ['parent' => 0], ['parent' => null]));
        $this->assertSame([], $provider->queries);

        $this->assertSame([], (new FakeParentStateLockProvider())->lockReasons('fake_rows', ['parent' => 3], null));
    }
}

final class FakeParentStateLockProvider extends AbstractParentStateLockProvider
{
    /** @var array<int, array<string, mixed>> */
    public array $parents = [];
    /** @var array<int, int>|null mezilehlý záznam → rodič se stavy; null = sloupec míří přímo na rodiče */
    public ?array $holders = null;
    /** @var list<list<int>> */
    public array $queries = [];

    public function withDb(): self
    {
        $this->db = (new \ReflectionClass(\Dibi\Connection::class))->newInstanceWithoutConstructor();
        return $this;
    }

    protected function parentTable(): string
    {
        return 'fake_parents';
    }

    protected function parentColumn(): string
    {
        return 'parent';
    }

    protected function docStatesCfgItem(): string
    {
        return 'fake.states';
    }

    protected function subjectTableId(): int
    {
        return 900;
    }

    protected function source(): string
    {
        return 'fake_parent_state';
    }

    protected function lockTitle(string $label): string
    {
        return "Parent {$label} is read-only.";
    }

    protected function lockMessage(string $stateName): string
    {
        return "State: {$stateName}.";
    }

    protected function stateHolderIds(array $ids): array
    {
        if ($this->holders === null) {
            return $ids;
        }
        return array_values(array_map(
            fn (int $id): int => $this->holders[$id] ?? 0,
            $ids,
        ));
    }

    protected function loadParents(array $ids): array
    {
        $this->queries[] = $ids;
        return array_intersect_key($this->parents, array_flip($ids));
    }
}
