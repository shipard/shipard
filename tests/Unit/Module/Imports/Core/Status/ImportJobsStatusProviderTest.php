<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Status;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Status\StatusContext;
use Shipard\Core\Status\StatusItem;
use Shipard\Core\Status\StatusItemCollector;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Status\ImportJobsStatusProvider;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Položka stavového řádku s běžící úlohou převodu (#185 D60, task U6): jen
 * správce, jen úloha, která opravdu běží, a průběh jen při stahování se
 * známým celkem.
 */
final class ImportJobsStatusProviderTest extends TestCase
{
    private const TABLES = [JobLog::TABLE => true];

    /** @param array<string, mixed> $overrides */
    private static function job(array $overrides = []): array
    {
        return $overrides + [
            'id' => 4,
            'kind' => Job::KIND_FETCH,
            'source' => 7,
            'source_code' => 'testSystem-a1',
            'mode' => Job::MODE_SNAPSHOT,
            'state' => Job::STATE_RUNNING,
            'origin' => Job::ORIGIN_APP,
            'user' => 3,
            'os_user' => null,
            'started_at' => new \DateTimeImmutable('-10 seconds'),
            'taken_at' => new \DateTimeImmutable('-9 seconds'),
            'finished_at' => null,
            'phase' => Job::PHASE_PACKAGE,
            'progress_done' => 1_048_576,
            'progress_total' => 4_194_304,
            'progress_at' => new \DateTimeImmutable('-1 second'),
            'snapshot' => null,
            'att_state' => null,
            'message' => null,
            'output_tail' => null,
        ];
    }

    /**
     * @param list<array<string, mixed>> $jobs řádky, které vrátí dotaz na běžící úlohy
     * @param array<string, mixed>|null $user řádek uživatele, který úlohu spustil
     */
    private function db(array $jobs, ?array $user = ['full_name' => 'Jana Nováková', 'login' => 'jana']): DataSourceConnection
    {
        $db = $this->createStub(DataSourceConnection::class);
        $db->method('fetchAll')->willReturn($jobs);
        $db->method('fetchRow')->willReturn($user);
        return $db;
    }

    /**
     * @param array<string, mixed> $tables
     * @return list<StatusItem>
     */
    private function collect(DataSourceConnection $db, bool $isAdmin = true, array $tables = self::TABLES, mixed $config = null, string $language = 'en'): array
    {
        // Zámek zdroje nikdo nedrží — adresář zdroje dat v testu neexistuje.
        $dsConfig = $this->createStub(DataSourceConfig::class);
        $dsConfig->method('getDataSourceDir')->willReturn(sys_get_temp_dir() . '/shpd_no_such_ds_' . bin2hex(random_bytes(4)));

        return (new ImportJobsStatusProvider())->collect(new StatusContext(
            $db,
            $config,
            $dsConfig,
            null,
            $language,
            userId: 1,
            isAdmin: $isAdmin,
            tables: $tables,
        ));
    }

    public function testOnlyTheAdministratorSeesTheJob(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->expects($this->never())->method('fetchAll');

        $this->assertSame([], $this->collect($db, isAdmin: false));
    }

    public function testWithoutTheTableNothingIsQueried(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->expects($this->never())->method('fetchAll');

        $this->assertSame([], $this->collect($db, tables: []));
    }

    public function testNoRunningJobGivesNoItem(): void
    {
        $this->assertSame([], $this->collect($this->db([])));
    }

    public function testOneJobShowsTheSourceThePhaseAndWhoStartedIt(): void
    {
        $items = $this->collect($this->db([self::job()]));

        $this->assertCount(1, $items);
        $item = $items[0];
        $this->assertSame(
            ['imports.core.jobs', 'jobs', 'info', 'cloud-download', 'Fetching a snapshot'],
            [$item->id, $item->group, $item->tone, $item->icon, $item->label],
        );
        $this->assertStringStartsWith('Source testSystem-a1 — package. Started by Jana Nováková at ', $item->text);
        $this->assertStringEndsWith('Downloaded 1.0 MB of 4.0 MB.', $item->text);
        $this->assertSame(['done' => 1_048_576, 'total' => 4_194_304], $item->progress);
        $this->assertSame(
            [[
                'id' => 'openSource',
                'label' => 'Open the import source',
                'kind' => 'open_viewer',
                'target' => ['viewerId' => 'imports.core.sources', 'recordId' => 7],
            ]],
            $item->actions,
        );
        $this->assertNull(StatusItemCollector::actionProblem($item->actions[0]));
    }

    public function testProgressIsShownOnlyWhileDownloadingWithAKnownTotal(): void
    {
        // Fáze mimo stahování průběh nemá, i kdyby v řádku zůstal.
        foreach ([Job::PHASE_CHECK, Job::PHASE_LOAD, Job::PHASE_ATTACHMENTS_CHECK, Job::PHASE_MAPS] as $phase) {
            $item = $this->collect($this->db([self::job(['phase' => $phase])]))[0];
            $this->assertNull($item->progress, $phase);
            $this->assertStringNotContainsString('Downloaded', $item->text, $phase);
        }

        // Stahování příloh se známým celkem; `done` nepřeroste `total`.
        $item = $this->collect($this->db([self::job(['phase' => Job::PHASE_ATTACHMENTS, 'progress_done' => 900, 'progress_total' => 500])]))[0];
        $this->assertSame(['done' => 500, 'total' => 500], $item->progress);

        // Bez celku nebo před prvním zápisem průběhu.
        foreach ([['progress_total' => null], ['progress_done' => null, 'progress_total' => null], ['progress_total' => 0]] as $overrides) {
            $item = $this->collect($this->db([self::job($overrides)]))[0];
            $this->assertNull($item->progress);
        }
    }

    public function testJobBeforeItsFirstPhaseIsStarting(): void
    {
        $item = $this->collect($this->db([self::job(['phase' => null, 'taken_at' => null, 'progress_done' => null, 'progress_total' => null])]))[0];

        $this->assertStringContainsString('Source testSystem-a1 — starting.', $item->text);
        $this->assertNull($item->progress);
    }

    public function testAttachmentsOnlyJobHasItsOwnLabel(): void
    {
        $item = $this->collect($this->db([self::job(['mode' => Job::MODE_ATTACHMENTS, 'phase' => Job::PHASE_ATTACHMENTS])]))[0];

        $this->assertSame('Fetching attachments', $item->label);
    }

    public function testRestartJobHasItsOwnLabelIconAndPhases(): void
    {
        // #185 D72: štítek podle druhu úlohy, fáze z číselníku.
        $item = $this->collect($this->db([self::job([
            'kind' => Job::KIND_REBUILD, 'mode' => Job::MODE_ALL, 'phase' => Job::PHASE_RESET,
            'progress_done' => null, 'progress_total' => null, 'progress_at' => null,
        ])]))[0];

        $this->assertSame(['refresh', 'Rebuilding from decisions'], [$item->icon, $item->label]);
        $this->assertStringStartsWith('Source testSystem-a1 — reset. Started by Jana Nováková at ', $item->text);
        $this->assertNull($item->progress);

        $config = ConfigRuntimeFactory::fromItems([
            ImportJobsStatusProvider::TEXTS_ITEM => ['jobs.label.rebuild' => ['text' => 'Přestavuji z rozhodnutí']],
            ImportJobsStatusProvider::PHASES_ITEM => [Job::PHASE_UPGRADE => ['name' => 'Zakládání schématu']],
        ]);
        $item = $this->collect($this->db([self::job([
            'kind' => Job::KIND_REBUILD, 'mode' => Job::MODE_ALL, 'phase' => Job::PHASE_UPGRADE,
            'progress_done' => null, 'progress_total' => null, 'progress_at' => null,
        ])]), config: $config, language: 'cs')[0];
        $this->assertSame('Přestavuji z rozhodnutí', $item->label);
        $this->assertStringContainsString('zakládání schématu', $item->text);
    }

    public function testStartOverJobHasItsOwnLabelAndPhase(): void
    {
        // #196 D146: Začít od začátku — vlastní štítek, fáze zahození z číselníku.
        $item = $this->collect($this->db([self::job([
            'kind' => Job::KIND_START_OVER, 'mode' => Job::MODE_ALL, 'phase' => Job::PHASE_DISCARD,
            'progress_done' => null, 'progress_total' => null, 'progress_at' => null,
        ])]))[0];

        $this->assertSame(['refresh', 'Starting from the beginning'], [$item->icon, $item->label]);
        $this->assertStringStartsWith('Source testSystem-a1 — discard. Started by Jana Nováková at ', $item->text);
        $this->assertNull($item->progress);

        $config = ConfigRuntimeFactory::fromItems([
            ImportJobsStatusProvider::TEXTS_ITEM => ['jobs.label.startOver' => ['text' => 'Začínám převod od začátku']],
            ImportJobsStatusProvider::PHASES_ITEM => [Job::PHASE_DISCARD => ['name' => 'Zahození rozhodnutí']],
        ]);
        $item = $this->collect($this->db([self::job([
            'kind' => Job::KIND_START_OVER, 'mode' => Job::MODE_ALL, 'phase' => Job::PHASE_DISCARD,
            'progress_done' => null, 'progress_total' => null, 'progress_at' => null,
        ])]), config: $config, language: 'cs')[0];
        $this->assertSame('Začínám převod od začátku', $item->label);
        $this->assertStringContainsString('zahození rozhodnutí', $item->text);
    }

    public function testRecordsJobCountsRecordsInsteadOfBytes(): void
    {
        // #185 D118: převod záznamů — průběh počtem, ne velikostí.
        $records = [
            'kind' => Job::KIND_RECORDS, 'mode' => Job::MODE_CONVERT, 'area' => 'documents', 'phase' => Job::PHASE_RECORDS,
            'progress_done' => 120, 'progress_total' => 216,
        ];
        $item = $this->collect($this->db([self::job($records)]))[0];

        $this->assertSame(['refresh', 'Converting documents'], [$item->icon, $item->label]);
        $this->assertStringStartsWith('Source testSystem-a1 — records. Started by Jana Nováková at ', $item->text);
        $this->assertStringEndsWith('Done 120 of 216.', $item->text);
        $this->assertSame(['done' => 120, 'total' => 216], $item->progress);

        // Kontrola bez zápisu má vlastní štítek i fázi.
        $item = $this->collect($this->db([self::job(['mode' => Job::MODE_CHECK, 'phase' => Job::PHASE_RECORDS_CHECK, 'progress_done' => 0] + $records)]))[0];
        $this->assertSame(['list-check', 'Checking documents'], [$item->icon, $item->label]);
        $this->assertStringEndsWith('Done 0 of 216.', $item->text);
        $this->assertSame(['done' => 0, 'total' => 216], $item->progress);

        // Před první fází nebo bez celku průběh není.
        $item = $this->collect($this->db([self::job(['phase' => null, 'progress_done' => null, 'progress_total' => null] + $records)]))[0];
        $this->assertNull($item->progress);
        $this->assertStringNotContainsString('Done', $item->text);

        // Přestavět z rozhodnutí převádí záznamy jako svou poslední fázi — štítek zůstává jeho.
        $item = $this->collect($this->db([self::job(['kind' => Job::KIND_REBUILD, 'mode' => Job::MODE_ALL, 'area' => null] + $records)]))[0];
        $this->assertSame('Rebuilding from decisions', $item->label);
        $this->assertStringEndsWith('Done 120 of 216.', $item->text);
    }

    public function testJobFromTheConsoleNamesTheSystemUser(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturn([self::job(['origin' => Job::ORIGIN_CLI, 'user' => null, 'os_user' => 'jana'])]);
        $db->expects($this->never())->method('fetchRow');

        $this->assertStringContainsString('Started by jana (console) at ', $this->collect($db)[0]->text);
    }

    public function testUserWithoutANameFallsBackToTheLogin(): void
    {
        $text = $this->collect($this->db([self::job()], ['full_name' => ' ', 'login' => 'jana']))[0]->text;
        $this->assertStringContainsString('Started by jana at ', $text);

        $text = $this->collect($this->db([self::job()], null))[0]->text;
        $this->assertStringContainsString('Started by an unknown user at ', $text);
    }

    public function testInterruptedJobIsNotShown(): void
    {
        // Řádek zůstal `running`, ale proces už neběží: zámek nikdo nedrží a lhůta uplynula.
        $stale = self::job(['started_at' => new \DateTimeImmutable('-1 hour'), 'taken_at' => new \DateTimeImmutable('-59 minutes')]);
        $this->assertSame([], $this->collect($this->db([$stale])));

        // Úloha, kterou nikdo nepřevzal.
        $orphan = self::job(['started_at' => new \DateTimeImmutable('-2 minutes'), 'taken_at' => null, 'phase' => null]);
        $this->assertSame([], $this->collect($this->db([$orphan])));

        // Vedle živé úlohy se nepočítá.
        $items = $this->collect($this->db([self::job(), $stale]));
        $this->assertSame('Fetching a snapshot', $items[0]->label);
    }

    public function testMoreJobsGiveOneItemWithTheirCount(): void
    {
        $items = $this->collect($this->db([
            self::job(['id' => 5, 'source' => 9, 'source_code' => 'testSystem-b2']),
            self::job(),
        ]));

        $this->assertCount(1, $items);
        $item = $items[0];
        $this->assertSame('Import jobs (2)', $item->label);
        $this->assertSame('Import jobs running in the background: 2 (sources: testSystem-a1, testSystem-b2).', $item->text);
        $this->assertNull($item->progress);
        $this->assertSame(
            [['id' => 'openSources', 'label' => 'Open import sources', 'kind' => 'open_viewer', 'target' => ['viewerId' => 'imports.core.sources']]],
            $item->actions,
        );
        $this->assertNull(StatusItemCollector::actionProblem($item->actions[0]));
    }

    public function testTextsAndPhaseNamesComeFromTheCatalogInTheUserLanguage(): void
    {
        $config = ConfigRuntimeFactory::fromItems([
            ImportJobsStatusProvider::TEXTS_ITEM => [
                'jobs.label.fetch' => ['text' => 'Načítání snímku'],
                'jobs.text.one' => ['text' => 'Zdroj {code} — {phase}. Úlohu spustil uživatel {who}, {when}.'],
                'jobs.text.progress' => ['text' => 'Staženo {done} z {total}.'],
                'jobs.action.source' => ['text' => 'Otevřít zdroj převodu'],
            ],
            ImportJobsStatusProvider::PHASES_ITEM => [
                Job::PHASE_PACKAGE => ['name' => 'Balení a stahování balíku'],
            ],
        ]);

        $item = $this->collect($this->db([self::job()]), config: $config, language: 'cs')[0];

        $this->assertSame('Načítání snímku', $item->label);
        $this->assertStringStartsWith('Zdroj testSystem-a1 — balení a stahování balíku. Úlohu spustil uživatel Jana Nováková, ', $item->text);
        $this->assertMatchesRegularExpression('/, \d{2}\.\d{2}\.\d{4} \d{2}:\d{2}\. Staženo /', $item->text);
        $this->assertSame('Otevřít zdroj převodu', $item->actions[0]['label']);
    }
}
