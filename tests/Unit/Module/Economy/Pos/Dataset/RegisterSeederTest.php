<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Dataset;

use Dibi\Connection;
use Dibi\Row;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Core\Attachments\AttachmentService;
use Shipard\Module\Core\Exchange\Dataset\DatasetManifest;
use Shipard\Module\Core\Exchange\Dataset\DatasetReader;
use Shipard\Module\Core\Exchange\Dataset\DatasetWriter;
use Shipard\Module\Core\Exchange\Dataset\SeedContext;
use Shipard\Module\Core\Exchange\Dataset\SeedReport;
use Shipard\Module\Economy\Pos\Dataset\PosRegistersSection;
use Shipard\Module\Economy\Pos\Dataset\RegisterSeeder;

/**
 * Co seeder kas rozhodne **před zápisem** (#224 U7): kasa s kódem, který
 * zdroj dat už má, se přeskočí; neznámá pokladna, položka nebo stav je
 * chyba souboru a do databáze se nesáhne. Zápis přes dokumenty kryje
 * integrační `DatasetRegistersTest`.
 */
class RegisterSeederTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/shpd-pos-seeder-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        DatasetReader::removeTree($this->tmp);
    }

    /** @return array<string, TableDefinition> */
    private static function tables(): array
    {
        $tables = [];
        foreach ([
            'economy/pos/tables/economy_pos_registers.jsonc',
            'economy/pos/tables/economy_pos_groups.jsonc',
            'economy/pos/tables/economy_pos_buttons.jsonc',
            'economy/codebooks/tables/economy_codebooks_cash_desks.jsonc',
            'economy/items/tables/economy_items.jsonc',
        ] as $relPath) {
            $tables[basename($relPath, '.jsonc')] = TableDefinition::fromArray(
                JsoncParser::parseFile(dirname(__DIR__, 6) . '/modules/' . $relPath),
            );
        }
        return $tables;
    }

    /**
     * Zdroj dat s pokladnou `POK`, položkou `KAVA` a kasami daných kódů;
     * jakýkoli zápis test shodí.
     *
     * @param list<array<string, mixed>> $files
     * @param array<string, int> $registers kód kasy → stav
     */
    private function seed(array $files, array $registers = []): SeedReport
    {
        $writer = DatasetWriter::create($this->tmp);
        foreach ($files as $index => $file) {
            $writer->writeJsonc(sprintf('posRegisters/%04d-kasa.jsonc', $index + 1), $file);
        }
        $writer->writeManifest(new DatasetManifest(
            'demo', 'Demo', null, 'fixed', '2026-12-26T10:00:00Z', ['posRegisters' => count($files)], addons: ['economy.pos'],
        ));

        $db = $this->createMock(Connection::class);
        $db->method('fetch')->willReturnCallback(static function (string $sql, mixed ...$args) use ($registers): ?Row {
            $code = (string) ($args[1] ?? '');
            return isset($registers[$code]) ? new Row(['id' => 1, 'docState' => $registers[$code]]) : null;
        });
        $db->method('fetchAll')->willReturnCallback(static fn (string $sql, mixed ...$args): array => match (true) {
            str_contains($sql, '[economy_codebooks_cash_desks]') && in_array('POK', $args, true) => [new Row(['id' => 3])],
            str_contains($sql, '[economy_items]') && in_array('KAVA', $args, true) => [new Row(['id' => 7])],
            default => [],
        });
        foreach (['begin', 'insert', 'update', 'delete'] as $write) {
            $db->expects($this->never())->method($write);
        }

        $ctx = new SeedContext(
            reader: DatasetReader::open($this->tmp),
            db: $db,
            dsConnection: $this->createMock(DataSourceConnection::class),
            config: $this->createMock(ConfigRuntime::class),
            dsConfig: $this->createMock(DataSourceConfig::class),
            registry: new DocumentRegistry(),
            tables: self::tables(),
            dsDir: $this->tmp,
            attachments: $this->createMock(AttachmentService::class),
            dispatcher: null,
            merge: true,
        );
        $report = new SeedReport();
        (new RegisterSeeder('2026-12-26'))->seed($ctx, $report);
        return $report;
    }

    /** @param array<string, mixed> $register */
    private static function file(array $register = [], string $item = 'KAVA'): array
    {
        return [
            'format' => 'shpd.dataset.posRegister.v1',
            'register' => $register + ['code' => 'bar', 'name' => 'Bar', 'cashDesk' => 'POK'],
            'groups' => [['name' => 'Nápoje', 'buttons' => [['item' => $item], ['item' => 'KAVA']]]],
        ];
    }

    public function testSectionIsTheDeclaredOne(): void
    {
        $this->assertSame(PosRegistersSection::ID, (new RegisterSeeder())->section());
    }

    public function testRegisterWithAKnownCodeIsSkippedEvenInTheTrash(): void
    {
        $report = $this->seed(
            [self::file(), self::file(['code' => 'terasa'])],
            ['bar' => 40, 'terasa' => 90],
        );

        $this->assertSame([], $report->errors());
        $this->assertSame(2, $report->counts()['posRegisters']['skipped']);
        $warnings = implode("\n", $report->warnings());
        $this->assertStringContainsString("0001-kasa.jsonc: kasa s kódem 'bar' na tomto zdroji dat už je", $warnings);
        $this->assertStringContainsString("0002-kasa.jsonc: kasa s kódem 'terasa' na tomto zdroji dat už je (v koši)", $warnings);
    }

    public function testUnknownReferencesAndStateFailTheFileBeforeAnyWrite(): void
    {
        $report = $this->seed([
            self::file(['cashDesk' => 'NENI']),
            self::file(item: 'CAJ'),
            self::file(['state' => 'open']),
            self::file(['code' => ' ']),
            ['format' => 'shpd.dataset.posRegister.v1'],
        ]);

        $this->assertSame(
            [
                "posRegisters: posRegisters/0001-kasa.jsonc: pokladna 'NENI' na tomto zdroji dat není",
                "posRegisters: posRegisters/0002-kasa.jsonc: položka 'CAJ' na tomto zdroji dat není",
                "posRegisters: posRegisters/0003-kasa.jsonc: neznámý stav kasy 'open'",
                'posRegisters: posRegisters/0004-kasa.jsonc: kasa nemá kód',
                'posRegisters: posRegisters/0005-kasa.jsonc: chybí objekt register',
            ],
            $report->errors(),
        );
        $this->assertSame(5, $report->counts()['posRegisters']['failed']);
    }

    public function testSetWithoutRegistersTouchesNothing(): void
    {
        $report = $this->seed([]);

        $this->assertSame([], $report->errors());
        $this->assertSame(0, $report->processed('posRegisters'));
    }
}
