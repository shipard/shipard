<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas\Standard;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Areas\Standard\PlaceKindsFill;
use Shipard\Module\Imports\Core\Areas\Standard\StandardContext;
use Shipard\Module\Imports\Core\Areas\Standard\StandardKeys;
use Shipard\Module\Imports\Core\Areas\Standard\StandardMissing;

/**
 * Plnič `placeKinds` (#185 D121) nad `PlaceKindsProvisioner`: `missing()`
 * jen čte a hlásí totéž, co `fill()` doplní. Typy míst čte ze zkompilované
 * konfigurace zdroje dat v jazyce zdroje dat — v něm druhy zakládá
 * i `ds-upgrade`.
 */
final class PlaceKindsFillTest extends TestCase
{
    private string $dsDir;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shpd_test_' . uniqid();
        mkdir($this->dsDir . '/config/configuration', 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (['cs', 'en'] as $language) {
            @unlink($this->compiledFile($language));
        }
        @rmdir($this->dsDir . '/config/configuration');
        @rmdir($this->dsDir . '/config');
        @rmdir($this->dsDir);
    }

    private function compiledFile(string $language): string
    {
        return $this->dsDir . '/config/configuration/compiled.' . $language . '.json';
    }

    /** @param array<string, array<string, mixed>> $types */
    private function compile(string $language, array $types): void
    {
        file_put_contents(
            $this->compiledFile($language),
            json_encode(['_meta' => ['language' => $language], 'items' => ['base.places.types' => $types]]),
        );
    }

    /**
     * Spojení nad druhy v `$store`: provisioner hledá řádek podle
     * systémového kódu a vkládá chybějící.
     *
     * @param \ArrayObject<string, mixed> $store
     * @param list<array<string, mixed>> $existing
     */
    private function db(\ArrayObject $store, array $existing = []): DataSourceConnection
    {
        $store['rows'] = $existing;
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturnCallback(static function (string $sql, mixed ...$params) use ($store): ?array {
            foreach ($store['rows'] as $row) {
                if (($row['system_code'] ?? null) === $params[0]) {
                    return ['id' => $row['id']];
                }
            }
            return null;
        });
        $db->method('insertRow')->willReturnCallback(static function (string $table, array $data) use ($store): int {
            $id = count($store['rows']) + 1;
            $store['rows'] = [...$store['rows'], ['id' => $id] + $data];
            return $id;
        });
        return $db;
    }

    public function testFillAddsTheKindsOfTypesWithoutASeedKind(): void
    {
        $this->compile('cs', [
            'building' => ['name' => 'Budova', 'level' => 20, 'order' => 20],
            'site'     => ['name' => 'Areál', 'level' => 10, 'order' => 10],
            'room'     => ['name' => 'Místnost', 'level' => 40, 'order' => 40],
        ]);
        $store = new \ArrayObject();
        $context = new StandardContext(
            $this->db($store, [
                // Archivovaný seedový druh nechybí; uživatelský druh téhož typu seed nenahrazuje.
                ['id' => 1, 'name' => 'Budova', 'type' => 'building', 'system_code' => 'building', 'docState' => 70],
                ['id' => 2, 'name' => 'Kancelář', 'type' => 'room', 'system_code' => null, 'docState' => 40],
            ]),
            null,
            $this->dsDir,
        );
        $fill = new PlaceKindsFill();

        $missing = $fill->missing($context);
        $this->assertSame([null, 2, ['site', 'room']], [$missing->blocked, $missing->count, $missing->keys]);
        $this->assertCount(2, $store['rows'], 'missing() jen čte');

        $this->assertSame(2, $fill->fill($context));
        $this->assertTrue($fill->missing($context)->isSettled());
        $this->assertSame(0, $fill->fill($context), 'druhý běh nic');

        $created = array_slice($store['rows'], 2);
        $this->assertSame(['site', 'room'], array_column($created, 'system_code'));
        $this->assertSame(['Areál', 'Místnost'], array_column($created, 'name'));
        $this->assertSame([40, 40], array_column($created, 'docState'));
        $this->assertArrayNotHasKey('source_kind', $created[0], 'řádky plniče nemají původ');
        $this->assertSame(70, $store['rows'][0]['docState'], 'existující druh plnič nemění');
    }

    public function testKindsAreNamedInTheLanguageOfTheDataSource(): void
    {
        $this->compile('cs', ['site' => ['name' => 'Areál', 'level' => 10]]);
        $this->compile('en', ['site' => ['name' => 'Site', 'level' => 10]]);
        $store = new \ArrayObject();
        $context = new StandardContext($this->db($store), null, $this->dsDir, 'en');

        $this->assertSame(1, new PlaceKindsFill()->fill($context));
        $this->assertSame('Site', $store['rows'][0]['name'], 'jako `ds-upgrade` — název typu v jazyce zdroje dat');
    }

    public function testWithoutTheConfigurationTheFillIsBlocked(): void
    {
        $store = new \ArrayObject();
        $fill = new PlaceKindsFill();

        foreach ([
            'kontext bez adresáře' => new StandardContext($this->db($store)),
            'konfigurace není zkompilovaná' => new StandardContext($this->db($store), null, $this->dsDir),
        ] as $case => $context) {
            $this->assertSame(StandardMissing::BLOCKED_NO_SEED, $fill->missing($context)->blocked, $case);
            $this->assertSame(0, $fill->fill($context), $case);
        }

        // Konfigurace jen v jiném jazyce, než je jazyk zdroje dat, nestačí.
        $this->compile('cs', ['site' => ['name' => 'Areál', 'level' => 10]]);
        $english = new StandardContext($this->db($store), null, $this->dsDir, 'en');
        $this->assertSame(StandardMissing::BLOCKED_NO_SEED, $fill->missing($english)->blocked);
        $this->assertSame([], $store['rows']);
    }

    public function testOwnConfigurationReplacesTheOneOfTheDataSource(): void
    {
        $this->compile('cs', ['site' => ['name' => 'Areál', 'level' => 10]]);
        $this->compile('en', ['annex' => ['name' => 'Annex', 'level' => 20]]);
        $store = new \ArrayObject();
        $fill = new PlaceKindsFill(ConfigRuntime::load($this->dsDir, 'en'));

        $this->assertSame(['annex'], $fill->missing(new StandardContext($this->db($store)))->keys);
    }

    public function testFillGivesNoKeysOfDefaultData(): void
    {
        // Oblast Druhy míst mapu nemá — klíče výchozích dat nikdo nečte.
        $this->assertNotInstanceOf(StandardKeys::class, new PlaceKindsFill());
    }
}
