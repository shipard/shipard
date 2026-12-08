<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas\Standard;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Areas\Standard\NumberSeriesFill;
use Shipard\Module\Imports\Core\Areas\Standard\StandardContext;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\Standard\StandardKeys;
use Shipard\Module\Imports\Core\Areas\Standard\StandardMissing;
use Shipard\Tests\Unit\Module\Docs\Core\NumberSeriesDbTrait;

/**
 * Plnič `numberSeries` (#185 D110) nad `NumberSeriesProvisioner`:
 * `missing()` jen čte a hlásí totéž, co `fill()` doplní; klíče výchozích
 * dat jsou kódy výchozích řad nevázaných typů. Typy dokladů čte ze
 * zkompilované konfigurace zdroje dat přes kontext.
 */
final class NumberSeriesFillTest extends TestCase
{
    use NumberSeriesDbTrait;

    private const DOC_TYPES = [
        'invno'  => ['name' => 'Faktura vydaná', 'doc_number_pattern_default' => '%D%y%C%4'],
        'cashb'  => ['name' => 'Pokladní doklad', 'series_binding' => 'cash_desk', 'doc_number_pattern_default' => '%D%C%y%5'],
        'cmnbkp' => ['name' => 'Účetní doklad', 'doc_number_pattern_default' => '%D%y%C%4'],
    ];

    private string $dsDir;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shpd_test_' . uniqid();
        mkdir($this->dsDir . '/config/configuration', 0755, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->compiledFile());
        @rmdir($this->dsDir . '/config/configuration');
        @rmdir($this->dsDir . '/config');
        @rmdir($this->dsDir);
    }

    private function compiledFile(): string
    {
        return $this->dsDir . '/config/configuration/compiled.cs.json';
    }

    /** @param array<string, array<string, mixed>> $docTypes */
    private function compile(array $docTypes = self::DOC_TYPES): void
    {
        file_put_contents(
            $this->compiledFile(),
            json_encode(['_meta' => ['language' => 'cs'], 'items' => ['docs.core.docTypes' => $docTypes]]),
        );
    }

    /**
     * Spojení nad řadami v `$store`: provisioner se ptá na typy s řadou,
     * vkládá řádky a doplňuje jim kód.
     *
     * @param \ArrayObject<string, mixed> $store
     * @param list<array<string, mixed>> $existing
     */
    private function db(\ArrayObject $store, array $existing = []): DataSourceConnection
    {
        $dibi = $this->seriesDb($existing, [], $store);
        $store['writes'] = 0;
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(static function (string $sql, mixed ...$params) use ($store): array {
            $types = [];
            foreach ($store['rows'] as $row) {
                if ((int) $row['docState'] !== (int) $params[0]) {
                    $types[] = ['doc_type' => $row['doc_type']];
                }
            }
            return $types;
        });
        $db->method('insertRow')->willReturnCallback(static function (string $table, array $data) use ($store): int {
            $id = count($store['rows']) + 1;
            $store['rows'] = [...$store['rows'], ['id' => $id, 'code' => null] + $data];
            $store['writes']++;
            return $id;
        });
        $db->method('getDibiConnection')->willReturn($dibi);
        return $db;
    }

    public function testFillAddsTheDefaultSeriesOfUnboundTypesWithoutASeries(): void
    {
        $this->compile();
        $store = new \ArrayObject();
        $context = new StandardContext(
            $this->db($store, [['id' => 1, 'doc_type' => 'cmnbkp', 'code' => 'cmnbkp-5', 'doc_number_code' => '5', 'docState' => 40]]),
            null,
            $this->dsDir,
        );
        $fill = new NumberSeriesFill();

        $missing = $fill->missing($context);
        $this->assertSame([null, 1, ['invno']], [$missing->blocked, $missing->count, $missing->keys]);
        $this->assertSame(0, $store['writes'], 'missing() jen čte');

        $this->assertSame(1, $fill->fill($context));
        $this->assertTrue($fill->missing($context)->isSettled());
        $this->assertSame(0, $fill->fill($context), 'druhý běh nic');

        $created = $store['rows'][1];
        $this->assertSame(
            ['invno', 'invno', 'Faktura vydaná', '%D%y%C%4', 40],
            [$created['doc_type'], $created['code'], $created['name'], $created['doc_number_pattern'], $created['docState']],
        );
        $this->assertArrayNotHasKey('source_kind', $created, 'řádky plniče nemají původ');
        $this->assertSame('cmnbkp-5', $store['rows'][0]['code'], 'existující řadu plnič nemění');
    }

    public function testKeysAreTheCodesOfTheDefaultSeries(): void
    {
        $this->compile();
        $fill = new NumberSeriesFill();
        $this->assertInstanceOf(StandardKeys::class, $fill);

        // Klíče výchozích dat nezávisí na tom, co už v cíli je; vázaný typ klíč nemá.
        $empty = new StandardContext($this->db(new \ArrayObject()), null, $this->dsDir);
        $full = new StandardContext(
            $this->db(new \ArrayObject(), [['id' => 1, 'doc_type' => 'invno', 'code' => 'invno', 'docState' => 40]]),
            null,
            $this->dsDir,
        );
        $this->assertSame(['invno', 'cmnbkp'], $fill->keys($empty));
        $this->assertSame($fill->keys($empty), $fill->keys($full));
    }

    public function testWithoutTheConfigurationTheFillIsBlocked(): void
    {
        $store = new \ArrayObject();
        $db = $this->db($store);
        $fill = new NumberSeriesFill();

        // Kontext bez adresáře zdroje dat i zdroj dat bez zkompilované konfigurace.
        foreach ([new StandardContext($db), new StandardContext($db, null, $this->dsDir)] as $context) {
            $this->assertSame(StandardMissing::BLOCKED_NO_SEED, $fill->missing($context)->blocked);
            $this->assertSame(0, $fill->fill($context));
            $this->assertSame([], $fill->keys($context));
        }
        $this->assertSame(0, $store['writes']);
    }

    public function testConfigurationIsReadOncePerCompilation(): void
    {
        $this->compile();
        $context = new StandardContext($this->db(new \ArrayObject()), null, $this->dsDir);
        $first = $context->configuration();
        $this->assertInstanceOf(ConfigRuntime::class, $first);
        $this->assertSame($first, (new StandardContext($this->db(new \ArrayObject()), null, $this->dsDir))->configuration());

        // Nová kompilace (ds-upgrade uvnitř Přestavět z rozhodnutí) se přečte znovu.
        $this->compile(['invni' => ['name' => 'Faktura přijatá']]);
        touch($this->compiledFile(), time() + 5);
        $this->assertSame(['invni'], (new NumberSeriesFill())->keys($context));
    }

    public function testOwnConfigurationReplacesTheOneOfTheDataSource(): void
    {
        $this->compile(['invni' => ['name' => 'Faktura přijatá']]);
        $own = ConfigRuntime::load($this->dsDir, 'cs');
        $this->compile();

        $context = new StandardContext($this->db(new \ArrayObject()), null, $this->dsDir);
        $this->assertSame(['invni'], (new NumberSeriesFill($own))->keys($context));
    }

    public function testRegistryNamesTheFillWithItsModule(): void
    {
        $this->assertInstanceOf(NumberSeriesFill::class, StandardFills::default()->get(StandardFills::NUMBER_SERIES));
        $this->assertSame('docs.core', StandardFills::MODULES[StandardFills::NUMBER_SERIES]);
    }
}
