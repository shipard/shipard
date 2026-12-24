<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Pos\ButtonLockProvider;
use Shipard\Module\Economy\Pos\GroupLockProvider;

/**
 * Zámky skupiny a tlačítka podle stavu kasy (#222 U8): změna jde jen
 * u kasy v Konceptu a V opravě; tlačítko vede ke kase přes skupinu.
 */
class LockProvidersTest extends TestCase
{
    use PosTestSupport;

    /** Kasy podle id: Koncept, V opravě, V pořádku, archiv, koš. */
    private const array REGISTERS = [
        1 => ['name' => 'Koncept', 'docState' => 10],
        2 => ['name' => 'Oprava', 'docState' => 80],
        3 => ['name' => 'Bar', 'docState' => 40],
        4 => ['name' => 'Stará', 'docState' => 70],
        5 => ['name' => 'Smazaná', 'docState' => 90],
    ];

    /** Skupina → kasa. */
    private const array GROUPS = [11 => 1, 12 => 2, 13 => 3, 14 => 4, 15 => 5];

    private function groupProvider(): GroupLockProvider
    {
        $provider = new class extends GroupLockProvider {
            protected function loadParents(array $ids): array
            {
                return array_intersect_key(LockProvidersTest::registers(), array_flip($ids));
            }
        };
        $provider->setDb((new \ReflectionClass(\Dibi\Connection::class))->newInstanceWithoutConstructor());
        $provider->setConfig($this->posConfig());
        return $provider;
    }

    private function buttonProvider(): ButtonLockProvider
    {
        $provider = new class extends ButtonLockProvider {
            protected function loadParents(array $ids): array
            {
                return array_intersect_key(LockProvidersTest::registers(), array_flip($ids));
            }

            protected function registersOfGroups(array $groupIds): array
            {
                return array_values(array_intersect_key(LockProvidersTest::groupRegisters(), array_flip($groupIds)));
            }
        };
        $provider->setDb((new \ReflectionClass(\Dibi\Connection::class))->newInstanceWithoutConstructor());
        $provider->setConfig($this->posConfig());
        return $provider;
    }

    /** @return array<int, array<string, mixed>> */
    public static function registers(): array
    {
        return self::REGISTERS;
    }

    /** @return array<int, int> */
    public static function groupRegisters(): array
    {
        return self::GROUPS;
    }

    public function testGroupFollowsTheStateOfItsRegister(): void
    {
        $provider = $this->groupProvider();

        $this->assertSame([], $provider->lockReasons('economy_pos_groups', ['register' => 1, 'name' => 'Nová'], null));
        $this->assertSame([], $provider->lockReasons('economy_pos_groups', ['register' => 2], ['register' => 2]));

        foreach ([3 => 'V pořádku', 4 => 'V archívu', 5 => 'Smazáno'] as $register => $stateName) {
            $reasons = $provider->lockReasons('economy_pos_groups', ['register' => $register], ['register' => $register]);
            $this->assertCount(1, $reasons, "kasa {$register}");
            $this->assertSame('pos_register_state', $reasons[0]->source);
            $this->assertSame(501, $reasons[0]->subjectTableId);
            $this->assertSame($register, $reasons[0]->subjectRowId);
            $this->assertStringContainsString($stateName, $reasons[0]->message);
        }
        $this->assertSame(
            'Kasa Bar je jen ke čtení — skupiny a tlačítka uprav přes V opravě.',
            $provider->lockReasons('economy_pos_groups', ['register' => 3], null)[0]->title,
        );
    }

    public function testButtonFollowsTheRegisterOfItsGroup(): void
    {
        $provider = $this->buttonProvider();

        $this->assertSame([], $provider->lockReasons('economy_pos_buttons', ['button_group' => 11, 'item' => 7], null));
        $this->assertSame([], $provider->lockReasons('economy_pos_buttons', ['button_group' => 12], ['button_group' => 12]));

        $reasons = $provider->lockReasons('economy_pos_buttons', ['button_group' => 13, 'item' => 7], null);
        $this->assertCount(1, $reasons, 'nové tlačítko do skupiny kasy V pořádku');
        $this->assertSame(3, $reasons[0]->subjectRowId);

        // Smazání a přesun: jen uložený řádek.
        $this->assertCount(1, $provider->lockReasons('economy_pos_buttons', ['button_group' => 14], ['button_group' => 14]));
        // Skupina, která neexistuje, nikam nevede.
        $this->assertSame([], $provider->lockReasons('economy_pos_buttons', ['button_group' => 99], null));
    }
}
