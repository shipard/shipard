<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Actions;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Actions\StartOverAction;
use Shipard\Module\Imports\Core\Areas\DiscardPlan;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Jobs\JobSpawner;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;
use Shipard\Tests\Fixtures\Module\Imports\Core\InMemoryJobsDb;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder;

/**
 * Akce **Začít od začátku** (#196 D146, D147, D149, D150): nabízí se jako
 * Přestavět z rozhodnutí — jen v režimu převodu u otevřeného zdroje bez
 * běžící úlohy —, dialog říká, co se zahodí (s počty, návrhy AI vlastní
 * větou jen když jsou), co se smaže, co zůstane a co bude pak, a bez
 * zaškrtnutí se nic nespustí. Běh úlohy hlídá integrační `StartOverJobTest`.
 */
class StartOverActionTest extends TestCase
{
    private const CODE = 'testSystem-a1';
    private const SOURCE_ID = 1;

    private string $dsDir;
    private InMemoryJobsDb $jobsDb;
    private bool $spawnWorks = true;
    /** @var array{tables: int, rows: ?int}|null počty z plánu resetu */
    private ?array $counts = ['tables' => 142, 'rows' => 58300];
    /** Plán zahození (#196 D148) — co dialog říká, že se zahodí; `null` = nejde sestavit. */
    private ?DiscardPlan $discard;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shpd_startoveraction_' . bin2hex(random_bytes(6));
        mkdir($this->dsDir . '/config', 0750, true);
        $this->mainJson(['conversion' => true]);
        $this->jobsDb = InMemoryJobsDb::create([self::SOURCE_ID => self::CODE]);
        $this->discard = new DiscardPlan(11, 48, 12, 5, 9, 3, '2023', ['economy.homeCurrency', 'economy.accountChart']);
    }

    protected function tearDown(): void
    {
        RawPackageBuilder::removeDir($this->dsDir);
    }

    /** @param array<string, mixed> $extra */
    private function mainJson(array $extra): void
    {
        file_put_contents($this->dsDir . '/config/main.json', json_encode($extra + [
            'id' => 'abcd-efgh-ijkl-mnop',
            'name' => 'Test',
            'database_name' => 'abcd_efgh_ijkl_mnop',
            'database_user' => 'shpd_abcdefgh',
            'created' => '2026-01-01T00:00:00+00:00',
        ], JSON_THROW_ON_ERROR));
    }

    private function jobs(): JobLog
    {
        return new JobLog(
            $this->jobsDb,
            static fn (string $code): bool => false,
            static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-01 10:00:00'),
            static fn (callable $work): mixed => $work(),
        );
    }

    private function context(mixed $config = null): RecordActionContext
    {
        return new RecordActionContext(
            RawRegistry::SOURCES,
            $this->createStub(DataSourceConnection::class),
            $config,
            new DataSourceConfig($this->dsDir),
            'en',
            userId: 7,
            isAdmin: true,
        );
    }

    /** @return array<string, mixed> řádek zdroje převodu */
    private function record(string $state = 'open'): array
    {
        return ['id' => self::SOURCE_ID, 'code' => self::CODE, 'source_kind' => 'testSystem', 'state' => $state];
    }

    private function action(): StartOverAction
    {
        return new class ($this->jobs(), $this->spawnWorks, $this->counts, $this->discard) extends StartOverAction {
            /** @param array{tables: int, rows: ?int}|null $testCounts */
            public function __construct(
                private readonly JobLog $testJobs,
                private readonly bool $spawnWorks,
                private readonly ?array $testCounts,
                private readonly ?DiscardPlan $testDiscard,
            ) {
            }

            protected function jobs(RecordActionContext $context): JobLog
            {
                return $this->testJobs;
            }

            protected function resetCounts(RecordActionContext $context): ?array
            {
                return $this->testCounts;
            }

            protected function discardPlan(array $record, RecordActionContext $context): ?DiscardPlan
            {
                return $this->testDiscard;
            }

            protected function spawner(string $dataSourceDir): JobSpawner
            {
                // `true` místo `shpd-ds`; v adresáři, který není, proces spustit nejde.
                return new JobSpawner($this->spawnWorks ? $dataSourceDir : $dataSourceDir . '/missing', ['true'], '/dev/null');
            }
        };
    }

    private function available(string $state = 'open'): bool
    {
        return $this->action()->available(RawRegistry::SOURCES, $this->record($state), $this->context());
    }

    /** @return list<array<string, mixed>> pole dialogu */
    private function fields(mixed $config = null): array
    {
        return array_map(static fn ($field): array => $field->toArray(), $this->action()->describe(RawRegistry::SOURCES, $this->record(), $this->context($config))->fields());
    }

    private function execute(bool $confirmed = true, string $state = 'open'): RecordActionResult
    {
        return $this->action()->execute(
            RawRegistry::SOURCES,
            $this->record($state),
            new RecordActionInput([StartOverAction::FIELD_CONFIRM => $confirmed]),
            $this->context(),
        );
    }

    /** @return array<string, string> chyby, se kterými akce skončila */
    private function errorsOf(\Closure $run): array
    {
        try {
            $run();
        } catch (RecordActionValidationException $e) {
            return $e->fieldErrors();
        }
        $this->fail('akce měla skončit chybou');
    }

    // ── Kdy se nabízí ──────────────────────────────────────────────────────

    public function testOfferedOnlyInTheConversionModeForAnOpenSourceWithoutAJob(): void
    {
        $this->assertTrue($this->available());
        $this->assertFalse($this->available('locked'));

        $this->mainJson(['dataClass' => 'free', 'enableReset' => true]);
        $this->assertFalse($this->available(), 'mimo režim převodu se nenabízí');
        $this->mainJson(['conversion' => true, 'dataClass' => 'realCopy']);
        $this->assertTrue($this->available(), 'kopie reálných dat žádnou pojistku navíc nemá');

        $running = $this->jobs()->start(Job::KIND_REBUILD, self::SOURCE_ID, Job::MODE_ALL, Job::ORIGIN_APP, user: 7);
        $this->assertFalse($this->available());
        $this->jobs()->finish($running->id, Job::STATE_FAILED, message: 'x');
        $this->assertTrue($this->available(), 'selhaná úloha neblokuje');

        $this->jobsDb->tableExists = false;
        $this->assertFalse($this->available(), 'bez evidence úloh se nenabízí');
    }

    // ── Dialog ─────────────────────────────────────────────────────────────

    public function testDialogIsDangerousSaysWhatIsDiscardedAndAsksForAConfirmation(): void
    {
        $described = $this->action()->describe(RawRegistry::SOURCES, $this->record(), $this->context());

        $this->assertSame('Start from the beginning', $described->label);
        $this->assertSame(RecordActionDescriptor::DANGER, $described->variant);
        $this->assertSame('Start the conversion from the beginning', $described->dialog?->title);
        $this->assertSame('Start from the beginning', $described->dialog->submitLabel);

        $fields = $this->fields();
        // #196 D150: co se zahodí (s počty), návrhy AI, co se smaže, co zůstane, co bude pak.
        $this->assertSame(['discard', 'ai', 'delete', 'keeps', 'after', StartOverAction::FIELD_CONFIRM], array_column($fields, 'id'));
        $this->assertSame(['notice', 'notice', 'notice', 'notice', 'notice', 'checkbox'], array_column($fields, 'type'));

        $this->assertSame(
            'All decisions of the conversion will be discarded: approved entries of the maps: 12, AI proposals: 5, modes of areas: 9, Done marks: 3, the scope of the conversion with the first converted year and parameters of Settings from the settings areas: 2.',
            $fields[0]['text'],
        );
        $this->assertSame('The AI proposals are discarded too — creating them cost money.', $fields[1]['text']);
        // Co se smaže, bez věty o rozhodnutích — ta se zahazují.
        $this->assertSame('Tables to be deleted: 142 (about 58300 rows) — all data of the data source.', $fields[2]['text']);
        $this->assertSame(
            'The snapshots and the attachments stay (nothing is fetched again), as well as the pairing of the source, the job history, the users, the other settings of the data source and AI.',
            $fields[3]['text'],
        );
        $this->assertStringStartsWith('The conversion then starts with the choice of what to convert.', $fields[4]['text']);
        $this->assertStringContainsString('runs in the background', $fields[4]['text']);
        $this->assertSame('I understand that the data of the data source and the decisions of the conversion will be deleted', $fields[5]['label']);
        $this->assertFalse($fields[5]['default'] ?? false, 'zaškrtnutí není předvyplněné');
    }

    public function testSentenceAboutAiProposalsOnlyWhenThereAreSome(): void
    {
        $this->discard = new DiscardPlan(11, 48, 12, 0, 9, 3, null, []);
        $fields = $this->fields();

        $this->assertSame(['discard', 'delete', 'keeps', 'after', StartOverAction::FIELD_CONFIRM], array_column($fields, 'id'));
        $this->assertStringContainsString('AI proposals: 0,', $fields[0]['text']);
        $this->assertStringEndsWith('parameters of Settings from the settings areas: 0.', $fields[0]['text']);
    }

    public function testDialogWorksWithoutTheRowEstimateAndWithoutThePlan(): void
    {
        $this->counts = ['tables' => 142, 'rows' => null];
        $this->assertSame('Tables to be deleted: 142 — all data of the data source.', $this->fields()[2]['text']);

        $this->counts = null;
        $this->assertSame('All data of the data source will be deleted.', $this->fields()[2]['text']);

        // Bez plánu zahození říká první poznámka totéž bez čísel a věta o AI chybí.
        $this->discard = null;
        $fields = $this->fields();
        $this->assertSame(['discard', 'delete', 'keeps', 'after', StartOverAction::FIELD_CONFIRM], array_column($fields, 'id'));
        $this->assertSame(
            'All decisions of the conversion will be discarded: the approved entries of the maps, the AI proposals, the modes of the areas, the Done marks, the scope of the conversion with the first converted year and the parameters of Settings from the settings areas.',
            $fields[0]['text'],
        );
    }

    public function testTextsComeFromTheCatalog(): void
    {
        $config = ConfigRuntimeFactory::fromItems(['imports.core.texts' => [
            'startOver.label' => ['name' => 'Začít od začátku'],
            'startOver.notice.discard' => ['name' => 'Zahodí se schválených: {approved}, návrhů AI: {aiProposals}, způsobů: {decidedAreas}, Hotovo: {lockedAreas}, parametrů: {settings}.'],
            'startOver.notice.ai' => ['name' => 'Návrhy AI stály peníze.'],
            'startOver.notice.deleteRows' => ['name' => 'Smaže se tabulek: {tables} (přibližně řádků: {rows}).'],
        ]]);

        $described = $this->action()->describe(RawRegistry::SOURCES, $this->record(), $this->context($config));
        $fields = $this->fields($config);

        $this->assertSame('Začít od začátku', $described->label);
        $this->assertSame('Zahodí se schválených: 12, návrhů AI: 5, způsobů: 9, Hotovo: 3, parametrů: 2.', $fields[0]['text']);
        $this->assertSame('Návrhy AI stály peníze.', $fields[1]['text']);
        $this->assertSame('Smaže se tabulek: 142 (přibližně řádků: 58300).', $fields[2]['text']);
    }

    // ── Provedení ──────────────────────────────────────────────────────────

    public function testConfirmedActionStartsTheJob(): void
    {
        $result = $this->execute();

        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertSame('Starting from the beginning runs in the background. The progress is in the status bar, the result in the detail of the source.', $result->message);

        $job = $this->jobs()->lastOf(self::SOURCE_ID);
        $this->assertSame([Job::KIND_START_OVER, Job::MODE_ALL, Job::ORIGIN_APP, 7, Job::STATE_RUNNING], [$job?->kind, $job->mode, $job->origin, $job->user, $job->state]);

        // Úloha běží: akce se nenabízí a druhé spuštění se odmítne.
        $this->assertFalse($this->available());
        $errors = $this->errorsOf(fn () => $this->execute());
        $this->assertSame([RecordActionValidationException::FORM => 'A job is already running for this source.'], $errors);
        $this->assertCount(1, $this->jobs()->recentOf(self::SOURCE_ID));
    }

    public function testWithoutTheConfirmationNothingStarts(): void
    {
        $errors = $this->errorsOf(fn () => $this->execute(confirmed: false));

        $this->assertSame(
            [RecordActionValidationException::FORM => 'Confirm that you understand that the data of the data source and the decisions of the conversion will be deleted.'],
            $errors,
        );
        $this->assertNull($this->jobs()->lastOf(self::SOURCE_ID));

        // Chybějící hodnota je totéž co nezaškrtnuto.
        $errors = $this->errorsOf(fn () => $this->action()->execute(RawRegistry::SOURCES, $this->record(), new RecordActionInput([]), $this->context()));
        $this->assertArrayHasKey(RecordActionValidationException::FORM, $errors);
        $this->assertNull($this->jobs()->lastOf(self::SOURCE_ID));
    }

    public function testConditionsAreCheckedAgainWhenTheActionRuns(): void
    {
        $this->mainJson([]);
        $errors = $this->errorsOf(fn () => $this->execute());
        $this->assertSame(
            [RecordActionValidationException::FORM => 'Starting from the beginning is not possible now: the data source is not in the conversion mode or the source is locked.'],
            $errors,
        );

        $this->mainJson(['conversion' => true]);
        $errors = $this->errorsOf(fn () => $this->execute(state: 'locked'));
        $this->assertStringContainsString('the source is locked', $errors[RecordActionValidationException::FORM]);

        $this->assertNull($this->jobs()->lastOf(self::SOURCE_ID));
    }

    public function testFailedSpawnClosesTheJobAsFailed(): void
    {
        $this->spawnWorks = false;

        $errors = $this->errorsOf(fn () => $this->execute());
        $this->assertStringContainsString('could not be started', $errors[RecordActionValidationException::FORM]);

        $job = $this->jobs()->lastOf(self::SOURCE_ID);
        $this->assertSame([Job::KIND_START_OVER, Job::STATE_FAILED], [$job?->kind, $job->state]);
        $this->assertSame('The background process could not be started.', $job->message);
        // Selhaná úloha další pokus neblokuje.
        $this->spawnWorks = true;
        $this->assertTrue($this->available());
    }
}
