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
use Shipard\Module\Imports\Core\Actions\RebuildAction;
use Shipard\Module\Imports\Core\Areas\DiscardPlan;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Jobs\JobSpawner;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;
use Shipard\Tests\Fixtures\Module\Imports\Core\InMemoryJobsDb;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder;

/**
 * Akce **Přestavět z rozhodnutí** (#185 D72, #196 D146, D150): nabízí se
 * jen v režimu převodu u otevřeného zdroje bez běžící úlohy, dialog nejdřív
 * říká, co zůstane, pak co se smaže, a bez zaškrtnutí se nic nespustí. Běh
 * úlohy hlídá integrační `RebuildJobTest`.
 */
class RebuildActionTest extends TestCase
{
    private const CODE = 'testSystem-a1';
    private const SOURCE_ID = 1;

    private string $dsDir;
    private InMemoryJobsDb $jobsDb;
    private bool $spawnWorks = true;
    /** @var array{tables: int, rows: ?int}|null počty z plánu resetu */
    private ?array $counts = ['tables' => 142, 'rows' => 58300];
    /** Plán zahození (#196 D148) — co dialog říká, že zůstane; `null` = nejde sestavit. */
    private ?DiscardPlan $discard;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shpd_rebuildaction_' . bin2hex(random_bytes(6));
        mkdir($this->dsDir . '/config', 0750, true);
        $this->mainJson(['conversion' => true]);
        $this->jobsDb = InMemoryJobsDb::create([self::SOURCE_ID => self::CODE]);
        $this->discard = new DiscardPlan(11, 48, 12, 5, 9, 3, '2023', ['economy.homeCurrency']);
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

    private function action(): RebuildAction
    {
        return new class ($this->jobs(), $this->spawnWorks, $this->counts, $this->discard) extends RebuildAction {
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

    private function execute(bool $confirmed = true, string $state = 'open'): RecordActionResult
    {
        return $this->action()->execute(
            RawRegistry::SOURCES,
            $this->record($state),
            new RecordActionInput([RebuildAction::FIELD_CONFIRM => $confirmed]),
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

    public function testOfferedOnlyInTheConversionMode(): void
    {
        $this->assertTrue($this->available());

        // Třída dat ani enableReset o mazání z aplikace nerozhodují.
        $this->mainJson(['dataClass' => 'free', 'enableReset' => true, 'skipProvisioning' => true]);
        $this->assertFalse($this->available());
        $this->mainJson(['conversion' => 'yes']);
        $this->assertFalse($this->available());

        // Kopie reálných dat žádnou pojistku navíc nemá — rozhoduje režim převodu.
        $this->mainJson(['conversion' => true, 'dataClass' => 'realCopy']);
        $this->assertTrue($this->available());
    }

    public function testNotOfferedForALockedSource(): void
    {
        $this->assertFalse($this->available('locked'));
    }

    public function testNotOfferedWhileAJobRunsForTheSource(): void
    {
        $running = $this->jobs()->start(Job::KIND_FETCH, self::SOURCE_ID, Job::MODE_SNAPSHOT, Job::ORIGIN_APP, user: 7);
        $this->assertFalse($this->available());

        $this->jobs()->finish($running->id, Job::STATE_FAILED, message: 'x');
        $this->assertTrue($this->available(), 'selhaná úloha neblokuje');
    }

    public function testNotOfferedWithoutTheJobHistory(): void
    {
        $this->jobsDb->tableExists = false;
        $this->assertFalse($this->available());
    }

    // ── Dialog ─────────────────────────────────────────────────────────────

    public function testDialogIsDangerousSaysWhatHappensAndAsksForAConfirmation(): void
    {
        $described = $this->action()->describe(RawRegistry::SOURCES, $this->record(), $this->context());

        $this->assertSame('Rebuild from decisions', $described->label);
        $this->assertSame(RecordActionDescriptor::DANGER, $described->variant);
        $this->assertSame('Rebuild the conversion from the decisions', $described->dialog?->title);
        $this->assertSame('Rebuild', $described->dialog->submitLabel);

        $fields = array_map(static fn ($field): array => $field->toArray(), $described->fields());
        // #196 D150: dialog začíná tím, co zůstane; pak co se smaže; odkaz na Začít od začátku.
        $this->assertSame(['keeps', 'delete', 'startOver', 'background', RebuildAction::FIELD_CONFIRM], array_column($fields, 'id'));
        $this->assertSame(['notice', 'notice', 'notice', 'notice', 'checkbox'], array_column($fields, 'type'));

        // Počty z plánu zahození (#196 D148): schválená rozhodnutí a oblasti Hotovo.
        $this->assertStringStartsWith('The decisions of the conversion stay — decisions in the maps: 12, the modes of the areas, areas marked as done: 3, and the first converted year.', $fields[0]['text']);
        // Cíl se pak postaví sám z rozhodnutí oblastí (D72) — i v zamčených.
        $this->assertStringContainsString('The target is built from them again — also in the areas marked as done.', $fields[0]['text']);
        $this->assertStringStartsWith('Tables to be deleted: 142 (about 58300 rows) — all data of the data source.', $fields[1]['text']);
        $this->assertStringContainsString('The users, the settings of the data source, AI and the snapshots stay.', $fields[1]['text']);
        $this->assertSame('Do you want to discard the decisions too? Use Start from the beginning.', $fields[2]['text']);
        $this->assertStringContainsString('runs in the background', $fields[3]['text']);
        $this->assertSame('I understand that the data of the data source will be deleted', $fields[4]['label']);
        $this->assertFalse($fields[4]['default'] ?? false, 'zaškrtnutí není předvyplněné');
    }

    public function testDialogWorksWithoutTheRowEstimateAndWithoutThePlan(): void
    {
        $this->counts = ['tables' => 142, 'rows' => null];
        $text = $this->action()->describe(RawRegistry::SOURCES, $this->record(), $this->context())->fields()[1]->toArray()['text'];
        $this->assertStringStartsWith('Tables to be deleted: 142 — all data of the data source.', $text);

        $this->counts = null;
        $text = $this->action()->describe(RawRegistry::SOURCES, $this->record(), $this->context())->fields()[1]->toArray()['text'];
        $this->assertStringStartsWith('All data of the data source will be deleted.', $text);

        // Bez plánu zahození říká první poznámka totéž bez čísel.
        $this->discard = null;
        $text = $this->action()->describe(RawRegistry::SOURCES, $this->record(), $this->context())->fields()[0]->toArray()['text'];
        $this->assertSame(
            'The decisions of the conversion stay — the decisions in the maps, the modes of the areas, the areas marked as done and the first converted year. The target is built from them again — also in the areas marked as done.',
            $text,
        );
    }

    public function testTextsComeFromTheCatalog(): void
    {
        $config = ConfigRuntimeFactory::fromItems(['imports.core.texts' => [
            'rebuild.label' => ['name' => 'Přestavět z rozhodnutí'],
            'rebuild.notice.keeps' => ['name' => 'Zůstane rozhodnutí: {decisions}, oblastí Hotovo: {locked}.'],
            'rebuild.notice.deleteRows' => ['name' => 'Smaže se tabulek: {tables} (přibližně řádků: {rows}).'],
        ]]);

        $described = $this->action()->describe(RawRegistry::SOURCES, $this->record(), $this->context($config));

        $this->assertSame('Přestavět z rozhodnutí', $described->label);
        $this->assertSame('Zůstane rozhodnutí: 12, oblastí Hotovo: 3.', $described->fields()[0]->toArray()['text']);
        $this->assertSame('Smaže se tabulek: 142 (přibližně řádků: 58300).', $described->fields()[1]->toArray()['text']);
    }

    // ── Provedení ──────────────────────────────────────────────────────────

    public function testConfirmedActionStartsTheJob(): void
    {
        $result = $this->execute();

        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertSame('Rebuilding from the decisions runs in the background. The progress is in the status bar, the result in the detail of the source.', $result->message);

        $job = $this->jobs()->lastOf(self::SOURCE_ID);
        $this->assertSame(Job::KIND_REBUILD, $job?->kind);
        $this->assertSame(Job::MODE_ALL, $job->mode);
        $this->assertSame(Job::ORIGIN_APP, $job->origin);
        $this->assertSame(7, $job->user);
        $this->assertSame(Job::STATE_RUNNING, $job->state);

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
            [RecordActionValidationException::FORM => 'Confirm that you understand that the data of the data source will be deleted.'],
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
        // Režim převodu mezitím skončil.
        $this->mainJson([]);
        $errors = $this->errorsOf(fn () => $this->execute());
        $this->assertStringContainsString('not in the conversion mode', $errors[RecordActionValidationException::FORM]);

        // Zdroj mezitím někdo zamkl.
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
        $this->assertSame(Job::STATE_FAILED, $job?->state);
        $this->assertSame('The background process could not be started.', $job->message);
        // Selhaná úloha další pokus neblokuje.
        $this->spawnWorks = true;
        $this->assertTrue($this->available());
    }
}
