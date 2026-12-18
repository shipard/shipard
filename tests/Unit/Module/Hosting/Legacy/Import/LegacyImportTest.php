<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy\Import;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Document\ValidationResult;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyRegistry;
use Shipard\Module\Hosting\Legacy\Import\ImportFinding;
use Shipard\Module\Hosting\Legacy\Import\ImportItem;
use Shipard\Module\Hosting\Legacy\Import\ImportPlan;
use Shipard\Module\Hosting\Legacy\Import\LegacyImport;
use Shipard\Module\Hosting\Legacy\LegacySystems;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryLegacyDb;

/**
 * Import starých zdrojů dat (#191 D22, U5). Data jsou smyšlená.
 */
final class LegacyImportTest extends TestCase
{
    private InMemoryLegacyDb $db;

    protected function setUp(): void
    {
        $this->db = InMemoryLegacyDb::create();
        $this->db->addKey('reserved', 0, 'reserved', 'www');
        $this->db->addKey('dataSources', 6, 'dsId', 'aaaa-bbbb-cccc-dddd');
    }

    /** Řádek evidence i jeho klíče v registru (jako po afterPersist dokumentu). */
    private function row(array $row): int
    {
        $id = $this->db->addLegacy($row);
        $stored = $this->db->legacy[$id];
        if ((int) $stored['docState'] !== 90) {
            (new AddressKeyRegistry($this->db))->replace('legacyDataSources', $id, \Shipard\Module\Hosting\Legacy\LegacyKeys::keysOf($stored));
        }
        return $id;
    }

    private function import(bool $withSystems = true): LegacyImport
    {
        $systems = LegacySystems::of($withSystems ? ['oldShipard' => ['name' => 'Old', 'mail' => 'legacy']] : []);
        return LegacyImport::fromDb($this->db, $systems);
    }

    /** @param list<array<string, mixed>> $dataSources */
    private static function file(array $dataSources, array $top = []): array
    {
        return $top + [
            'format' => LegacyImport::FORMAT,
            'system' => 'oldShipard',
            'exportedAt' => '2026-12-12T20:00:00Z',
            'dataSources' => $dataSources,
        ];
    }

    /** @return array<string, mixed> */
    private static function item(array $override = []): array
    {
        return $override + [
            'sourceId' => '12345678901234',
            'name' => 'Example s.r.o.',
            'webId' => 'example',
            'aliases' => ['example-old'],
            'url' => 'https://example.shipard.app',
            'server' => 'srv3',
            'admin' => ['email' => 'admin@example.com', 'name' => 'Jana Example'],
        ];
    }

    /** @return list<string> "cesta:kód" */
    private static function codes(array $findings): array
    {
        return array_map(static fn (ImportFinding $f): string => $f->path . ':' . $f->code, $findings);
    }

    // -------------------------------------------------------------------------
    // Tvar souboru
    // -------------------------------------------------------------------------

    public function testRejectsWrongEnvelope(): void
    {
        $plan = $this->import()->plan(self::file([], ['format' => 'other', 'system' => 'shpd', 'extra' => 1]));

        $this->assertSame(['extra:unknownKey', 'format:format', 'system:system'], self::codes($plan->errors));
        $this->assertSame([], $plan->items);
    }

    public function testUnknownSystemWithoutConfigFails(): void
    {
        $plan = $this->import(withSystems: false)->plan(self::file([self::item()]));

        $this->assertSame(['system:system'], self::codes($plan->errors));
    }

    public function testNonObjectAndBadListFail(): void
    {
        $this->assertSame([':format'], self::codes($this->import()->plan([1, 2])->errors));
        $this->assertSame(
            ['dataSources:format'],
            self::codes($this->import()->plan(self::file([], ['dataSources' => ['a' => 1]]))->errors),
        );
    }

    public function testItemErrorsCarryPaths(): void
    {
        $plan = $this->import()->plan(self::file([
            self::item(),
            self::item(['sourceId' => 'bad id!']),
            self::item(['sourceId' => '2', 'webId' => 'two', 'aliases' => ['ok', 'Bad_Alias', 3], 'url' => 'http://x.example.com', 'admin' => ['email' => 'nope', 'phone' => '1'], 'extra' => true]),
            self::item(['sourceId' => '3', 'webId' => null, 'aliases' => null, 'name' => '  ', 'url' => null, 'server' => str_repeat('s', 101)]),
            'garbage',
        ]));

        $this->assertSame(
            [
                'dataSources.1.sourceId:invalid',
                'dataSources.2.extra:unknownKey',
                'dataSources.2.url:invalid',
                'dataSources.2.admin.phone:unknownKey',
                'dataSources.2.admin.email:invalid',
                'dataSources.2.aliases.1:invalid',
                'dataSources.2.aliases.2:format',
                'dataSources.3.name:required',
                'dataSources.3.url:required',
                'dataSources.3.server:tooLong',
                'dataSources.4:format',
            ],
            self::codes($plan->errors),
        );
    }

    // -------------------------------------------------------------------------
    // Plán
    // -------------------------------------------------------------------------

    public function testNewRowsAreCreatedWithNormalizedValues(): void
    {
        $plan = $this->import()->plan(self::file([
            self::item(['aliases' => [' Example-Old ', 'example', '12345678901234', 'example-old', '777']]),
            self::item(['sourceId' => 'abc', 'webId' => null, 'aliases' => null, 'server' => null, 'admin' => null, 'url' => 'https://abc.example.com']),
        ]));

        $this->assertSame([], $plan->errors);
        $this->assertCount(2, $plan->itemsOf(ImportItem::CREATE));
        $first = $plan->items[0];
        $this->assertSame('example', $first->values['web_id']);
        $this->assertSame('example-old,777', $first->values['aliases'], 'bez duplicit, vlastního webId a sourceId');
        $this->assertSame('srv3', $first->values['source_server']);
        $this->assertSame('admin@example.com', $first->values['admin_email']);

        $save = $first->saveData('oldShipard');
        $this->assertSame('oldShipard', $save['system']);
        $this->assertSame(10, $save['docState']);
        $this->assertArrayNotHasKey('id', $save);

        $second = $plan->items[1]->values;
        $this->assertNull($second['web_id']);
        $this->assertNull($second['aliases']);
        $this->assertNull($second['admin_email']);
    }

    public function testInvalidWebIdBecomesAliasWithWarning(): void
    {
        $plan = $this->import()->plan(self::file([
            self::item(['webId' => '12345', 'aliases' => []]),
            self::item(['sourceId' => '2', 'webId' => 'AB', 'aliases' => [], 'url' => 'https://b.example.com']),
            self::item(['sourceId' => '3', 'webId' => 'not_valid!', 'aliases' => [], 'url' => 'https://c.example.com']),
            // Předpony `new-` / `old-` hlídá jen samoobsluha portálu (#191 D9, D18).
            self::item(['sourceId' => '4', 'webId' => 'Old-Firma', 'aliases' => [], 'url' => 'https://d.example.com']),
        ]));

        $this->assertSame(
            ['dataSources.0.webId:webIdToAlias', 'dataSources.1.webId:webIdToAlias'],
            self::codes($plan->warnings),
        );
        $this->assertSame(['dataSources.2.webId:invalid'], self::codes($plan->errors));
        $this->assertNull($plan->items[0]->values['web_id']);
        $this->assertSame('12345', $plan->items[0]->values['aliases']);
        $this->assertSame('ab', $plan->items[1]->values['aliases']);
        $this->assertSame('old-firma', $plan->items[2]->values['web_id'], 'položka s chybou v plánu není');
        $this->assertNull($plan->items[2]->values['aliases']);
    }

    public function testExistingRowsAreUpdatedUnchangedOrSkipped(): void
    {
        $this->row(['source_id' => '12345678901234', 'name' => 'Example s.r.o.', 'web_id' => 'example', 'aliases' => 'example-old', 'url_app' => 'https://example.shipard.app', 'source_server' => 'srv3', 'admin_email' => 'admin@example.com', 'admin_name' => 'Jana Example']);
        $this->row(['source_id' => 'ABC', 'name' => 'Old', 'url_app' => 'https://abc.example.com', 'docState' => 80]);
        $this->row(['source_id' => 'gone', 'name' => 'Gone', 'url_app' => 'https://gone.example.com', 'docState' => 90]);
        $this->row(['source_id' => 'missing', 'name' => 'Missing', 'url_app' => 'https://m.example.com']);
        $this->row(['source_id' => 'trash-missing', 'docState' => 90]);
        $this->row(['source_id' => 'other-system', 'system' => 'archive']);

        $plan = $this->import()->plan(self::file([
            self::item(),
            ['sourceId' => 'abc', 'name' => 'New name', 'url' => 'https://abc.example.com'],
            ['sourceId' => 'gone', 'name' => 'Gone', 'url' => 'https://gone.example.com'],
        ]));

        $this->assertSame([], $plan->errors);
        $this->assertSame(
            [ImportItem::UNCHANGED, ImportItem::UPDATE, ImportItem::TRASH_SKIPPED],
            array_map(static fn (ImportItem $i): string => $i->action, $plan->items),
        );
        $update = $plan->items[1];
        $this->assertSame('ABC', $update->sourceId, 'source_id zůstává z evidence');
        $this->assertSame(['name'], $update->changedColumns);
        $this->assertSame(['id' => 2, 'name' => 'New name'], $update->saveData('oldShipard'), 'stav zůstává');
        $this->assertSame(['missing'], $plan->missing, 'koš ani jiný systém mezi chybějícími nejsou');

        $report = $plan->toArray(dryRun: true, written: false);
        $this->assertSame(['created' => 0, 'updated' => 1, 'unchanged' => 1, 'trashSkipped' => 1, 'missing' => 1], $report['counts']);
        $this->assertSame([['sourceId' => 'ABC', 'columns' => ['name']]], $report['updated']);
        $this->assertStringNotContainsString('admin@example.com', (string) json_encode($report), 'výpis bez e-mailů');
        $this->assertStringNotContainsString('Jana', (string) json_encode($report), 'výpis bez jmen');
    }

    public function testMissingOptionalFieldsClearExistingValues(): void
    {
        $this->row(['source_id' => '7', 'name' => 'X', 'url_app' => 'https://x.example.com', 'web_id' => 'xx-firma', 'aliases' => 'xx-old', 'admin_email' => 'a@example.com']);

        $plan = $this->import()->plan(self::file([['sourceId' => '7', 'name' => 'X', 'url' => 'https://x.example.com']]));

        $this->assertSame(['web_id', 'aliases', 'admin_email'], $plan->items[0]->changedColumns);
        $this->assertSame(['id' => 1, 'web_id' => null, 'aliases' => null, 'admin_email' => null], $plan->items[0]->saveData('oldShipard'));
    }

    public function testHistoricalWebIdOfPairedRowStaysWebId(): void
    {
        $this->row(['source_id' => '7', 'name' => 'X', 'url_app' => 'https://x.example.com', 'web_id' => 'old-firma']);

        $plan = $this->import()->plan(self::file([['sourceId' => '7', 'name' => 'X', 'webId' => 'old-firma', 'url' => 'https://x.example.com']]));

        $this->assertSame([], $plan->warnings);
        $this->assertSame(ImportItem::UNCHANGED, $plan->items[0]->action);
    }

    // -------------------------------------------------------------------------
    // Kolize klíčů
    // -------------------------------------------------------------------------

    public function testDuplicateSourceIdInFileFails(): void
    {
        $plan = $this->import()->plan(self::file([
            self::item(),
            self::item(['sourceId' => '12345678901234 ', 'webId' => 'other', 'aliases' => []]),
        ]));

        $this->assertSame(['dataSources.1.sourceId:duplicate'], self::codes($plan->errors));
    }

    public function testKeyCollisionsInsideFileFail(): void
    {
        $plan = $this->import()->plan(self::file([
            self::item(),
            self::item(['sourceId' => '2', 'webId' => 'example-old', 'aliases' => ['example'], 'url' => 'https://b.example.com']),
        ]));

        $this->assertSame(['dataSources.1.webId:duplicate', 'dataSources.1.aliases:duplicate'], self::codes($plan->errors));
    }

    public function testKeyCollisionsWithRegistryFail(): void
    {
        $this->db->addKey('dataSources', 6, 'webId', 'example');

        $plan = $this->import()->plan(self::file([
            self::item(),
            self::item(['sourceId' => 'AAAA-bbbb-cccc-dddd', 'webId' => null, 'aliases' => ['www'], 'url' => 'https://b.example.com']),
        ]));

        $this->assertSame(
            ['dataSources.0.webId:duplicate', 'dataSources.1.sourceId:duplicate', 'dataSources.1.aliases:duplicate'],
            self::codes($plan->errors),
        );
        $this->assertStringContainsString('dataSources, row 6', $plan->errors[0]->message);
        $this->assertStringContainsString('reserved name', $plan->errors[2]->message);
    }

    public function testKeysAlreadyHeldByPairedRowAreNotACollision(): void
    {
        $this->row(['source_id' => '7', 'name' => 'X', 'url_app' => 'https://x.example.com', 'web_id' => 'firma']);
        $this->row(['source_id' => '8', 'aliases' => 'druha']);

        $plan = $this->import()->plan(self::file([
            ['sourceId' => '7', 'name' => 'Y', 'webId' => 'firma', 'aliases' => ['druha'], 'url' => 'https://x.example.com'],
            ['sourceId' => '8', 'name' => 'Z', 'aliases' => ['treti'], 'url' => 'https://z.example.com'],
        ]));

        $this->assertSame(['dataSources.0.aliases:duplicate'], self::codes($plan->errors));
    }

    // -------------------------------------------------------------------------
    // Zápis
    // -------------------------------------------------------------------------

    public function testApplySavesCreatesAndUpdatesInOneTransaction(): void
    {
        $this->row(['source_id' => 'abc', 'name' => 'Old', 'url_app' => 'https://abc.example.com']);
        $plan = $this->import()->plan(self::file([
            self::item(),
            ['sourceId' => 'abc', 'name' => 'New', 'url' => 'https://abc.example.com'],
        ]));
        $gateway = ImportFakeGateway::create();
        $db = $this->transactionDb($calls);

        $result = $this->import()->apply($plan, $gateway, $db);

        $this->assertFalse($result->hasErrors());
        $this->assertCount(2, $gateway->saved);
        $this->assertSame('12345678901234', $gateway->saved[0]['source_id']);
        $this->assertSame('oldShipard', $gateway->saved[0]['system']);
        $this->assertSame(['id' => 1, 'name' => 'New'], $gateway->saved[1]);
        $this->assertSame(['begin', 'commit'], $calls);
    }

    public function testApplyRollsBackOnDocumentError(): void
    {
        $plan = $this->import()->plan(self::file([
            self::item(),
            self::item(['sourceId' => '2', 'webId' => 'two', 'aliases' => [], 'url' => 'https://b.example.com']),
        ]));
        $validation = new ValidationResult();
        $validation->addError('aliases', 'Alias je už obsazený.', 'DUPLICATE');
        $gateway = ImportFakeGateway::create([DocumentResult::ok(['id' => 1]), DocumentResult::validationFailed($validation)]);
        $db = $this->transactionDb($calls);

        $result = $this->import()->apply($plan, $gateway, $db);

        $this->assertSame(['dataSources.1.aliases:duplicate'], self::codes($result->errors));
        $this->assertSame(['begin', 'rollback'], $calls);
    }

    public function testApplyDoesNothingForPlanWithErrors(): void
    {
        $plan = new ImportPlan('oldShipard', [], [], [new ImportFinding('x', 'format', 'x')], []);
        $gateway = ImportFakeGateway::create();
        $db = $this->createMock(\Dibi\Connection::class);
        $db->expects($this->never())->method('begin');

        $this->assertSame($plan, $this->import()->apply($plan, $gateway, $db));
        $this->assertSame([], $gateway->saved);
    }

    /** @param list<string>|null $calls */
    private function transactionDb(?array &$calls): \Dibi\Connection
    {
        $calls = [];
        $db = $this->createMock(\Dibi\Connection::class);
        $db->method('fetchSingle')->willReturn(0);
        $db->method('begin')->willReturnCallback(function () use (&$calls): void { $calls[] = 'begin'; });
        $db->method('commit')->willReturnCallback(function () use (&$calls): void { $calls[] = 'commit'; });
        $db->method('rollback')->willReturnCallback(function () use (&$calls): void { $calls[] = 'rollback'; });
        return $db;
    }
}

/** Gateway, která ukládání jen zaznamená a vrátí připravené výsledky. */
class ImportFakeGateway extends TableGateway
{
    /** @var list<array<string, mixed>> */
    public array $saved = [];

    /** @var list<DocumentResult> */
    private array $results = [];

    /** @param list<DocumentResult> $results */
    public static function create(array $results = []): self
    {
        $instance = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $instance->results = $results;
        return $instance;
    }

    public function saveDocument(array $inputData): DocumentResult
    {
        $this->saved[] = $inputData;
        return array_shift($this->results) ?? DocumentResult::ok(['id' => count($this->saved)]);
    }
}
