<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Viewer\Detail;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Module\ModuleUiExtensions;
use Shipard\Core\Viewer\Detail\RecordAttachmentSection;
use Shipard\Tests\Unit\Core\Module\UiExtensionFixtures;

/**
 * Sdílená služba skupin příloh záznamu (#202 U7): skupiny poskytovatelů
 * `attachmentGroups` v pořadí registru, pak vlastní přílohy bez vyloučených
 * id; prázdné skupiny pryč; poskytovatel, který spadne nebo vrátí něco mimo
 * kontrakt, se přeskočí celý a zbytek se ukáže.
 */
class RecordAttachmentSectionTest extends TestCase
{
    use UiExtensionFixtures;

    private const FILE = ['id' => 101, 'name' => 'faktura.pdf', 'file_name' => 'f.pdf', 'file_size' => 2048, 'mime_type' => 'application/pdf', 'send_with_record' => 0];

    /** @var list<array<int, mixed>> parametry dotazů fetchAll */
    private array $queries = [];

    protected function setUp(): void
    {
        $this->setUpUiExtensionFixtures();
    }

    protected function tearDown(): void
    {
        $this->tearDownUiExtensionFixtures();
    }

    /**
     * @param list<array{0: string, 1?: int}> $providers krátké jméno fixturové třídy + volitelné pořadí
     * @param list<array<string, mixed>> $files řádky core_attachments_files záznamu
     */
    private function section(array $providers, array $files = [], bool $withTableDef = true, string $language = 'en'): RecordAttachmentSection
    {
        $registrations = [];
        foreach ($providers as $entry) {
            $reg = ['table' => self::UI_TABLE, 'class' => self::UI_NAMESPACE . $entry[0]];
            if (isset($entry[1])) {
                $reg['order'] = $entry[1];
            }
            $registrations[] = $reg;
        }
        $extensions = ModuleUiExtensions::fromModules([ModuleDefinition::fromArray([
            'id' => 'test.uiExtensions',
            'name' => 'addon',
            'attachmentGroups' => $registrations,
        ])]);

        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(function (string $sql, mixed ...$params) use ($files): array {
            $this->queries[] = $params;
            return $files;
        });

        $tableDef = $withTableDef
            ? TableDefinition::fromArray([
                'name' => self::UI_TABLE,
                'tableId' => 999,
                'columns' => [['id' => 'id', 'name' => 'ID', 'type' => 'int', 'primaryKey' => true]],
            ])
            : null;

        return new RecordAttachmentSection(
            $extensions,
            new ModuleExtensionContext(self::UI_TABLE, $db, null, null, $language, $tableDef),
        );
    }

    /** @param list<array<string, mixed>> $attachments */
    private function ids(array $attachments): array
    {
        return array_column($attachments, 'id');
    }

    public function testWithoutProvidersOnlyRecordGroup(): void
    {
        $groups = $this->section([], [self::FILE])->forRecord(7);

        $this->assertSame([999, 7], $this->queries[0], 'tableId z definice tabulky + id záznamu');
        $this->assertSame([[
            'kind' => 'record',
            'attachments' => [['id' => 101, 'name' => 'faktura.pdf', 'mime_type' => 'application/pdf', 'file_size' => 2048]],
        ]], $groups);
    }

    public function testNothingToShowGivesEmptyList(): void
    {
        $this->assertSame([], $this->section([])->forRecord(7));
    }

    public function testRecordWithoutIdIsNotAsked(): void
    {
        $this->assertSame([], $this->section([['FixtureAttachmentGroups']], [self::FILE])->forRecord(0));
        $this->assertSame([], $this->queries);
    }

    public function testProviderGroupsComeBeforeRecordGroupAndEmptyOnesAreDropped(): void
    {
        $groups = $this->section([['FixtureAttachmentGroups']], [self::FILE], language: 'cs')->forRecord(7);

        $this->assertSame(['mail', 'record'], array_column($groups, 'kind'));
        $this->assertSame(107, $groups[0]['message_ndx'], 'poskytovatel dostává id záznamu');
        $this->assertSame(self::UI_TABLE . '/cs', $groups[0]['received_at'], 'tabulka a jazyk z kontextu');
        $this->assertSame([5], $this->ids($groups[0]['attachments']));
    }

    public function testExcludedIdsAreLeftOutOfRecordGroup(): void
    {
        $files = [self::FILE, ['id' => 102, 'name' => 'original.eml'] + self::FILE];

        $groups = $this->section([['FixtureAttachmentGroups']], $files)->forRecord(7);

        $this->assertSame([101], $this->ids($groups[1]['attachments']));
    }

    public function testRecordGroupWithEverythingExcludedIsDropped(): void
    {
        $groups = $this->section([['FixtureAttachmentGroups']], [['id' => 102] + self::FILE])->forRecord(7);

        $this->assertSame(['mail'], array_column($groups, 'kind'));
    }

    public function testProviderMayStayOutOfARecord(): void
    {
        // Záznam 404 se fixturového poskytovatele netýká: žádná skupina, nic vyloučeno.
        $groups = $this->section([['FixtureAttachmentGroups']], [['id' => 102] + self::FILE])->forRecord(404);

        $this->assertSame(['record'], array_column($groups, 'kind'));
        $this->assertSame([102], $this->ids($groups[0]['attachments']));
    }

    public function testGroupsFollowRegistryOrderAndExclusionsAddUp(): void
    {
        $files = [self::FILE, ['id' => 102] + self::FILE, ['id' => 103] + self::FILE];

        $groups = $this->section([['FixtureAttachmentGroups'], ['SecondAttachmentGroups', 100]], $files)->forRecord(7);

        $this->assertSame(['source', 'mail', 'record'], array_column($groups, 'kind'), 'nižší order dřív, vlastní přílohy poslední');
        $this->assertSame([101], $this->ids($groups[2]['attachments']));
    }

    public function testThrowingProviderIsSkippedWholeAndTheRestIsShown(): void
    {
        $files = [self::FILE, ['id' => 102] + self::FILE];

        $groups = $this->section([['ThrowingAttachmentGroups', 100], ['FixtureAttachmentGroups']], $files)->forRecord(7);

        $this->assertSame(['mail', 'record'], array_column($groups, 'kind'), 'skupina spadlého poskytovatele chybí');
        $this->assertSame([101], $this->ids($groups[1]['attachments']));

        $failures = $this->uiExtensionFailures();
        $this->assertCount(1, $failures);
        $this->assertSame(ModuleUiExtensions::ATTACHMENT_GROUPS, $failures[0]['kind']);
        $this->assertSame(self::UI_NAMESPACE . 'ThrowingAttachmentGroups', $failures[0]['class']);
        $this->assertSame('attachment provider broke', $failures[0]['message']);
    }

    /** @return array<string, array{int, string}> */
    public static function contractViolations(): array
    {
        return [
            'skupiny nejsou seznam' => [5, 'groups() must return a list of groups'],
            'skupina bez druhu' => [1, 'groups()[0].kind must be a non-empty string'],
            'přílohy nejsou seznam' => [2, 'groups()[0].attachments must be a list'],
            'příloha bez číselného id' => [3, 'groups()[0].attachments[0] must be an attachment with an integer id'],
            'vyloučené id řetězcem' => [4, 'excludedAttachmentIds()[0] must be an integer'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('contractViolations')]
    public function testResultOutsideContractSkipsTheProvider(int $recordId, string $message): void
    {
        $groups = $this->section([['BadAttachmentGroups']], [self::FILE])->forRecord($recordId);

        $this->assertSame(['record'], array_column($groups, 'kind'));
        $this->assertSame([101], $this->ids($groups[0]['attachments']), 'vyloučení poskytovatele mimo kontrakt neplatí');
        $this->assertSame($message, $this->uiExtensionFailures()[0]['message']);
    }

    public function testWithoutTableDefinitionOnlyProviderGroups(): void
    {
        $groups = $this->section([['FixtureAttachmentGroups']], [self::FILE], withTableDef: false)->forRecord(7);

        $this->assertSame(['mail'], array_column($groups, 'kind'));
        $this->assertSame([], $this->queries, 'bez tableId se vlastní přílohy nenačítají');
    }
}
