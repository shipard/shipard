<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting\Reaccount;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Accounting\RuleDescription;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Economy\Accounting\Actions\ReaccountRuleAction;
use Shipard\Module\Economy\Accounting\AccountingRuleDocument;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountCandidates;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountFilter;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountLock;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountSpawner;
use Shipard\Module\Economy\Accounting\Reaccount\RuleReaccountLog;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Přeúčtovat doklady (#197 U24): dostupná ve všech stavech, ne při běžícím
 * přeúčtování; potvrzení s počtem a obdobím; spuštění na pozadí se zápisem
 * na pravidlo.
 */
class ReaccountRuleActionTest extends TestCase
{
    private const RULE = ['id' => 7, 'synthetic' => '602', 'valid_from' => '2026-01-01', 'valid_to' => null, 'docState' => 70];

    private bool $running = false;
    private int $count = 128;
    private ?bool $spawned = true;
    /** @var list<string> */
    private array $calls = [];
    private ?ReaccountFilter $filter = null;

    private function action(): ReaccountRuleAction
    {
        $lock = $this->createMock(ReaccountLock::class);
        $lock->method('isRunning')->willReturnCallback(fn(): bool => $this->running);
        $candidates = $this->createMock(ReaccountCandidates::class);
        $candidates->method('count')->willReturnCallback(function (ReaccountFilter $f): int {
            $this->filter = $f;
            return $this->count;
        });
        $log = $this->createMock(RuleReaccountLog::class);
        $log->method('start')->willReturnCallback(function (int $id): void {
            $this->calls[] = 'start ' . $id;
        });
        $log->method('notStarted')->willReturnCallback(function (int $id): void {
            $this->calls[] = 'notStarted ' . $id;
        });
        $spawner = $this->createMock(ReaccountSpawner::class);
        $spawner->method('spawn')->willReturnCallback(function (int $id): bool {
            $this->calls[] = 'spawn ' . $id;
            return (bool) $this->spawned;
        });

        return new class ($lock, $candidates, $log, $this->spawned === null ? null : $spawner) extends ReaccountRuleAction {
            public function __construct(
                private readonly ReaccountLock $l,
                private readonly ReaccountCandidates $c,
                private readonly RuleReaccountLog $g,
                private readonly ?ReaccountSpawner $s,
            ) {
            }

            protected function lock(RecordActionContext $context): ReaccountLock
            {
                return $this->l;
            }

            protected function candidates(RecordActionContext $context): ReaccountCandidates
            {
                return $this->c;
            }

            protected function log(RecordActionContext $context): RuleReaccountLog
            {
                return $this->g;
            }

            protected function spawner(RecordActionContext $context): ?ReaccountSpawner
            {
                return $this->s;
            }
        };
    }

    private function context(string $language = 'en'): RecordActionContext
    {
        $config = null;
        if ($language === 'cs') {
            $texts = [];
            foreach (JsoncParser::parseFile(dirname(__DIR__, 6) . '/modules/economy/accounting/config/viewerDetailLabels.jsonc')['texts'] as $key => $def) {
                $texts[$key] = ['name' => $def['name:cs'] ?? $def['name']];
            }
            $config = ConfigRuntimeFactory::fromItems([RuleDescription::TEXTS_ITEM => ['texts' => $texts]]);
        }
        return new RecordActionContext(AccountingRuleDocument::TABLE, $this->createMock(DataSourceConnection::class), $config, language: $language);
    }

    public function testActionIsDeclaredOnRules(): void
    {
        $actions = JsoncParser::parseFile(dirname(__DIR__, 6) . '/modules/economy/accounting/module.jsonc')['recordActions'];

        $this->assertSame('reaccount', $actions[0]['id']);
        $this->assertSame(AccountingRuleDocument::TABLE, $actions[0]['table']);
        $this->assertSame(ReaccountRuleAction::class, $actions[0]['class']);
    }

    public function testAvailableInAnyStateUnlessReaccountingRuns(): void
    {
        $this->assertTrue($this->action()->available(AccountingRuleDocument::TABLE, self::RULE, $this->context()));

        $this->running = true;
        $this->assertFalse($this->action()->available(AccountingRuleDocument::TABLE, self::RULE, $this->context()));
    }

    public function testConfirmTellsCountSyntheticAndPeriod(): void
    {
        $descriptor = $this->action()->describe(AccountingRuleDocument::TABLE, self::RULE, $this->context());

        $this->assertSame('Reaccount documents', $descriptor->label);
        $this->assertSame(
            'Reaccount 128 confirmed documents with synthetic account 602 from 2026-01-01? Locked documents are skipped.',
            $descriptor->confirm,
        );
        $this->assertSame(7, $this->filter?->ruleId);
        $this->assertSame('2026-01-01', $this->filter?->from);

        $cs = $this->action()->describe(AccountingRuleDocument::TABLE, self::RULE, $this->context('cs'));
        $this->assertSame('Přeúčtovat doklady', $cs->label);
        $this->assertSame(
            'Přeúčtovat doklady V pořádku se syntetikou 602 od 01.01.2026 (dokladů: 128)? Zamčené doklady se přeskočí.',
            $cs->confirm,
        );
    }

    public function testConfirmWithoutCandidatesSaysNothingToDo(): void
    {
        $this->count = 0;
        $descriptor = $this->action()->describe(AccountingRuleDocument::TABLE, ['valid_from' => null] + self::RULE, $this->context());

        $this->assertSame('Nothing to reaccount — no confirmed document with synthetic account 602.', $descriptor->confirm);

        $result = $this->action()->execute(AccountingRuleDocument::TABLE, self::RULE, new RecordActionInput([]), $this->context());
        $this->assertSame(RecordActionResult::INFO, $result->level);
        $this->assertSame([], $this->calls, 'bez kandidátů se nic nespouští ani nezapisuje');
    }

    public function testExecuteWritesStartAndSpawns(): void
    {
        $result = $this->action()->execute(AccountingRuleDocument::TABLE, self::RULE, new RecordActionInput([]), $this->context());

        $this->assertSame(['start 7', 'spawn 7'], $this->calls);
        $this->assertStringContainsString('in the background', $result->message);
    }

    public function testProcessThatDidNotStartIsWrittenAsNotStarted(): void
    {
        $this->spawned = false;
        $result = $this->action()->execute(AccountingRuleDocument::TABLE, self::RULE, new RecordActionInput([]), $this->context());

        $this->assertSame(['start 7', 'spawn 7', 'notStarted 7'], $this->calls);
        $this->assertSame(RecordActionResult::WARNING, $result->level);

        $this->calls = [];
        $this->spawned = null; // zdroj dat bez adresáře
        $this->action()->execute(AccountingRuleDocument::TABLE, self::RULE, new RecordActionInput([]), $this->context());
        $this->assertSame(['start 7', 'notStarted 7'], $this->calls);
    }
}
