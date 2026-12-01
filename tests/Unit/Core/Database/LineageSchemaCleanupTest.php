<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Database;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\LineageSchemaCleanup;

/**
 * Jednorázový úklid schématu po sjednocení původu záznamu (#185 D70, U7):
 * staré schéma přejmenuje a smaže, čisté nechá být, druhý běh nic nedělá.
 *
 * SMAZAT PO RESETU VŠECH ZDROJŮ DAT (D77) spolu s `LineageSchemaCleanup`.
 */
class LineageSchemaCleanupTest extends TestCase
{
    /** @return array{0: array<string, list<string>>, 1: array<string, list<string>>} sloupce a indexy před úklidem */
    private static function oldSchema(): array
    {
        return [
            [
                'core_mail_outbox'        => ['id', 'created_by', 'source_module', 'source_ref', 'subject'],
                'core_mail_sent_messages' => ['id', 'subject', 'send_trigger', 'import_ref', 'created'],
                'base_persons_persons'    => ['id', 'full_name', 'source_kind', 'source_ref', 'source_imported_at'],
                'economy_items'           => ['id', 'code', 'source_kind', 'source_ref', 'source_imported_at'],
                'docs_core_heads'         => ['id', 'doc_number', 'source_kind', 'source_ref', 'imported'],
            ],
            [
                'core_mail_outbox'        => ['idx_state', 'idx_source_ref'],
                'core_mail_sent_messages' => ['idx_target', 'unq_import_ref'],
                'base_persons_persons'    => ['unq_person_id'],
                'economy_items'           => ['unq_code'],
                'docs_core_heads'         => ['idx_source_message', 'idx_source_ref'],
            ],
        ];
    }

    /** @return array{0: array<string, list<string>>, 1: array<string, list<string>>} schéma podle dnešních definic */
    private static function cleanSchema(): array
    {
        return [
            [
                'core_mail_outbox'        => ['id', 'created_by', 'origin_module', 'origin_ref', 'subject'],
                'core_mail_sent_messages' => ['id', 'subject', 'send_trigger', 'source_kind', 'source_ref', 'created'],
                'base_persons_persons'    => ['id', 'full_name', 'source_kind', 'source_ref'],
                'economy_items'           => ['id', 'code', 'source_kind', 'source_ref'],
                'docs_core_heads'         => ['id', 'doc_number', 'source_kind', 'source_ref', 'imported'],
            ],
            [
                'core_mail_outbox'        => ['idx_state', 'idx_origin_ref'],
                'core_mail_sent_messages' => ['idx_target', 'idx_source'],
                'base_persons_persons'    => ['unq_person_id', 'idx_source'],
                'economy_items'           => ['unq_code', 'idx_source'],
                'docs_core_heads'         => ['idx_source_message', 'idx_source'],
            ],
        ];
    }

    public function testOldSchemaIsRenamedAndDropped(): void
    {
        [$columns, $indexes] = self::oldSchema();

        $this->assertSame([
            'ALTER TABLE `core_mail_outbox` RENAME INDEX `idx_source_ref` TO `idx_origin_ref`',
            'ALTER TABLE `core_mail_outbox` RENAME COLUMN `source_module` TO `origin_module`',
            'ALTER TABLE `core_mail_outbox` RENAME COLUMN `source_ref` TO `origin_ref`',
            'ALTER TABLE `docs_core_heads` RENAME INDEX `idx_source_ref` TO `idx_source`',
            'ALTER TABLE `core_mail_sent_messages` DROP INDEX `unq_import_ref`',
            'ALTER TABLE `core_mail_sent_messages` DROP COLUMN `import_ref`',
            'ALTER TABLE `base_persons_persons` DROP COLUMN `source_imported_at`',
            'ALTER TABLE `economy_items` DROP COLUMN `source_imported_at`',
        ], LineageSchemaCleanup::plan($columns, $indexes));
    }

    public function testCleanSchemaNeedsNothing(): void
    {
        [$columns, $indexes] = self::cleanSchema();
        $this->assertSame([], LineageSchemaCleanup::plan($columns, $indexes));
    }

    public function testEmptyDatabaseNeedsNothing(): void
    {
        $this->assertSame([], LineageSchemaCleanup::plan([], []));
    }

    public function testSecondRunNeedsNothing(): void
    {
        [$columns, $indexes] = self::oldSchema();
        foreach (LineageSchemaCleanup::plan($columns, $indexes) as $statement) {
            [$columns, $indexes] = self::apply($statement, $columns, $indexes);
        }

        // Po prvním běhu zůstaly jen přejmenované sloupce a indexy; lineage
        // sloupce a jejich indexy doplní až srovnání schématu.
        $this->assertSame(['id', 'created_by', 'origin_module', 'origin_ref', 'subject'], $columns['core_mail_outbox']);
        $this->assertSame(['idx_state', 'idx_origin_ref'], $indexes['core_mail_outbox']);
        $this->assertSame(['idx_source_message', 'idx_source'], $indexes['docs_core_heads']);
        $this->assertNotContains('import_ref', $columns['core_mail_sent_messages']);
        $this->assertNotContains('source_imported_at', $columns['base_persons_persons']);

        $this->assertSame([], LineageSchemaCleanup::plan($columns, $indexes));
    }

    /**
     * Mezistav po `ds-upgrade` bez tohoto kroku: srovnání schématu už nové
     * sloupce a indexy přidalo, staré zůstaly — ty se jen zahodí.
     */
    public function testHalfUpgradedSchemaDropsTheOldNames(): void
    {
        $columns = [
            'core_mail_outbox' => ['id', 'source_module', 'source_ref', 'origin_module', 'origin_ref'],
            'docs_core_heads'  => ['id', 'source_kind', 'source_ref'],
        ];
        $indexes = [
            'core_mail_outbox' => ['idx_source_ref', 'idx_origin_ref'],
            'docs_core_heads'  => ['idx_source_ref', 'idx_source'],
        ];

        $this->assertSame([
            'ALTER TABLE `core_mail_outbox` DROP INDEX `idx_source_ref`',
            'ALTER TABLE `core_mail_outbox` DROP COLUMN `source_module`',
            'ALTER TABLE `core_mail_outbox` DROP COLUMN `source_ref`',
            'ALTER TABLE `docs_core_heads` DROP INDEX `idx_source_ref`',
        ], LineageSchemaCleanup::plan($columns, $indexes));
    }

    /** Sloupce původu dokladů, osob a položek (`source_ref`) úklid nemaže ani nepřejmenovává. */
    public function testLineageColumnsOutsideTheOutboxStay(): void
    {
        [$columns, $indexes] = self::oldSchema();
        $plan = implode("\n", LineageSchemaCleanup::plan($columns, $indexes));

        foreach (['docs_core_heads', 'base_persons_persons', 'economy_items'] as $table) {
            $this->assertStringNotContainsString("`{$table}` RENAME COLUMN", $plan);
            $this->assertStringNotContainsString("`{$table}` DROP COLUMN `source_ref`", $plan);
            $this->assertStringNotContainsString("`{$table}` DROP COLUMN `source_kind`", $plan);
        }
    }

    public function testRunReadsTheSchemaAndExecutesThePlan(): void
    {
        [$columns, $indexes] = self::oldSchema();
        // Zdroj dat bez modulu pošty: tabulky Odeslané pošty neexistují.
        unset($columns['core_mail_sent_messages'], $indexes['core_mail_sent_messages']);

        $executed = [];
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('getTableColumns')->willReturnCallback(
            static fn (string $table): array => array_fill_keys($columns[$table] ?? [], 'varchar(10)'),
        );
        $db->method('getTableIndexes')->willReturnCallback(
            static fn (string $table): array => $indexes[$table] ?? [],
        );
        $db->method('executeSQL')->willReturnCallback(static function (string $sql) use (&$executed): void {
            $executed[] = $sql;
        });

        $result = LineageSchemaCleanup::run($db);

        $this->assertSame($executed, $result);
        $this->assertCount(6, $executed);
        $this->assertStringNotContainsString('core_mail_sent_messages', implode("\n", $executed));
    }

    public function testRunOnCleanSchemaExecutesNothing(): void
    {
        [$columns, $indexes] = self::cleanSchema();
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('getTableColumns')->willReturnCallback(
            static fn (string $table): array => array_fill_keys($columns[$table] ?? [], 'varchar(10)'),
        );
        $db->method('getTableIndexes')->willReturnCallback(
            static fn (string $table): array => $indexes[$table] ?? [],
        );
        $db->expects($this->never())->method('executeSQL');

        $this->assertSame([], LineageSchemaCleanup::run($db));
    }

    /**
     * Provede příkaz úklidu nad modelem schématu (jen tvary, které plán umí).
     *
     * @param array<string, list<string>> $columns
     * @param array<string, list<string>> $indexes
     * @return array{0: array<string, list<string>>, 1: array<string, list<string>>}
     */
    private static function apply(string $sql, array $columns, array $indexes): array
    {
        $matched = preg_match(
            '/^ALTER TABLE `(\w+)` (RENAME INDEX|RENAME COLUMN|DROP INDEX|DROP COLUMN) `(\w+)`(?: TO `(\w+)`)?$/',
            $sql,
            $m,
        );
        self::assertSame(1, $matched, $sql);
        [, $table, $operation, $name] = $m;
        $target = $m[4] ?? null;

        $list = str_ends_with($operation, 'INDEX') ? $indexes[$table] : $columns[$table];
        self::assertContains($name, $list, $sql);
        $list = str_starts_with($operation, 'RENAME')
            ? array_map(static fn (string $item): string => $item === $name ? (string) $target : $item, $list)
            : array_values(array_filter($list, static fn (string $item): bool => $item !== $name));

        if (str_ends_with($operation, 'INDEX')) {
            $indexes[$table] = $list;
        } else {
            $columns[$table] = $list;
        }
        return [$columns, $indexes];
    }
}
