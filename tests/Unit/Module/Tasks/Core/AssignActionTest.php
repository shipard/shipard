<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Tasks\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Document\ValidationResult;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Tasks\Core\Actions\AssignAction;
use Shipard\Module\Tasks\Core\TaskDocument;
use Shipard\Module\Tasks\Core\TaskTexts;

/**
 * Akce Přeřadit (#199 D17, U9): jen otevřený úkol, dialog s volbou
 * Nepřiřazeno a aktivními uživateli, uložení přes dokument úkolu; beze
 * změny se neukládá.
 */
class AssignActionTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../../../../modules/tasks/core';

    /** @var list<array<string, mixed>> uložené dokumenty */
    private array $saved = [];

    private function context(): RecordActionContext
    {
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnMap([
            [TaskTexts::CFG_ITEM, self::localized(JsoncParser::parseFile(self::MODULE . '/config/viewerDetailLabels.jsonc'))],
        ]);
        return new RecordActionContext(
            TaskDocument::TABLE,
            $this->createMock(DataSourceConnection::class),
            $config,
            language: 'cs',
            userId: 5,
        );
    }

    /** Katalog v češtině, jak ho vydá zkompilovaná konfigurace. */
    private static function localized(array $catalog): array
    {
        foreach ($catalog['texts'] as $key => $entry) {
            $catalog['texts'][$key] = ['name' => $entry['name:cs']];
        }
        return $catalog;
    }

    /**
     * @param array<string, mixed>|null $stored úkol, který gateway načte
     * @param list<array{value: int, label: string}> $users
     */
    private function action(?array $stored, ?DocumentResult $result = null, array $users = [
        ['value' => 5, 'label' => 'Anna Nová'],
        ['value' => 7, 'label' => 'Petr Svoboda'],
    ]): AssignAction
    {
        $gateway = $this->createMock(TableGateway::class);
        $gateway->method('loadDocument')->willReturn($stored);
        $gateway->method('saveDocument')->willReturnCallback(function (array $data) use ($result): DocumentResult {
            $this->saved[] = $data;
            return $result ?? DocumentResult::ok($data);
        });

        return new class($gateway, $users) extends AssignAction {
            /** @param list<array{value: int, label: string}> $users */
            public function __construct(private readonly TableGateway $testGateway, private readonly array $users)
            {
            }

            protected function userOptions(RecordActionContext $context, ?int $current): array
            {
                return $this->users;
            }

            protected function gateway(string $table, RecordActionContext $context): TableGateway
            {
                return $this->testGateway;
            }
        };
    }

    /** @return array<string, mixed> */
    private static function task(?int $assignee, int $state = TaskDocument::STATE_OPEN): array
    {
        return ['id' => 3, 'number' => 14, 'title' => 'Zavolat', 'docState' => $state, 'assignee' => $assignee];
    }

    public function testActionIsDeclaredOnTheTasksTable(): void
    {
        $actions = JsoncParser::parseFile(self::MODULE . '/module.jsonc')['recordActions'];

        $this->assertCount(1, $actions);
        $this->assertSame('assign', $actions[0]['id']);
        $this->assertSame(TaskDocument::TABLE, $actions[0]['table']);
        $this->assertSame(AssignAction::class, $actions[0]['class']);
        $this->assertArrayNotHasKey('admin', $actions[0], 'přeřadit smí každý přihlášený');
    }

    public function testActionIsOfferedForOpenTasksOnly(): void
    {
        $action = $this->action(null);

        $this->assertTrue($action->available(TaskDocument::TABLE, self::task(5), $this->context()));
        foreach ([TaskDocument::STATE_RESOLVED, TaskDocument::STATE_NOT_PLANNED] as $state) {
            $this->assertFalse($action->available(TaskDocument::TABLE, self::task(5, $state), $this->context()));
        }
    }

    public function testDialogOffersUnassignedAndUsersWithCurrentAssigneePreselected(): void
    {
        $descriptor = $this->action(null)->describe(TaskDocument::TABLE, self::task(7), $this->context());

        $this->assertSame('Přeřadit', $descriptor->label);
        $this->assertNull($descriptor->confirm);
        $dialog = $descriptor->dialog?->toArray();
        $this->assertNotNull($dialog);
        $this->assertSame('Přeřadit úkol', $dialog['title']);
        $this->assertSame('Přeřadit', $dialog['submitLabel']);
        $this->assertCount(1, $dialog['fields']);

        $field = $dialog['fields'][0];
        $this->assertSame('assignee', $field['id']);
        $this->assertSame('select', $field['type']);
        $this->assertSame('Řešitel', $field['label']);
        $this->assertSame(
            [['value' => 0, 'label' => 'Nepřiřazeno'], ['value' => 5, 'label' => 'Anna Nová'], ['value' => 7, 'label' => 'Petr Svoboda']],
            $field['options'],
        );
        $this->assertSame(7, $field['default']);
    }

    public function testUnassignedTaskAndVanishedAssigneePreselectUnassigned(): void
    {
        foreach ([null, 99] as $assignee) {
            $descriptor = $this->action(null)->describe(TaskDocument::TABLE, self::task($assignee), $this->context());

            $this->assertSame(0, $descriptor->dialog?->toArray()['fields'][0]['default']);
        }
    }

    public function testSameAssigneeSavesNothing(): void
    {
        $action = $this->action(self::task(7));

        $result = $action->execute(TaskDocument::TABLE, self::task(7), new RecordActionInput(['assignee' => 7]), $this->context());
        $unassigned = $action->execute(TaskDocument::TABLE, self::task(null), new RecordActionInput(['assignee' => 0]), $this->context());

        $this->assertSame(RecordActionResult::INFO, $result->level);
        $this->assertSame('Řešitel se nezměnil.', $result->message);
        $this->assertSame(RecordActionResult::INFO, $unassigned->level);
        $this->assertSame([], $this->saved);
    }

    public function testNewAssigneeIsSavedThroughTheDocument(): void
    {
        $stored = self::task(5) + ['description' => 'Popis'];

        $result = $this->action($stored)->execute(
            TaskDocument::TABLE, self::task(5), new RecordActionInput(['assignee' => 7]), $this->context(),
        );

        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertSame('Úkol je přeřazený.', $result->message);
        $this->assertCount(1, $this->saved);
        $this->assertSame(7, $this->saved[0]['assignee']);
        // Ukládá se celý načtený dokument — ostatní sloupce beze změny.
        $this->assertSame('Popis', $this->saved[0]['description']);
        $this->assertSame(3, $this->saved[0]['id']);
    }

    public function testUnassignedChoiceClearsTheAssignee(): void
    {
        $this->action(self::task(5))->execute(
            TaskDocument::TABLE, self::task(5), new RecordActionInput(['assignee' => 0]), $this->context(),
        );

        $this->assertCount(1, $this->saved);
        $this->assertNull($this->saved[0]['assignee']);
    }

    public function testValidationErrorOfTheDocumentIsReported(): void
    {
        $validation = (new ValidationResult())->addError('assignee', 'Řešitel musí být aktivní uživatel.', 'invalid_assignee');
        $action = $this->action(self::task(5), DocumentResult::validationFailed($validation));

        try {
            $action->execute(TaskDocument::TABLE, self::task(5), new RecordActionInput(['assignee' => 7]), $this->context());
            $this->fail('očekávána chyba akce');
        } catch (RecordActionValidationException $e) {
            $this->assertSame(['Řešitel musí být aktivní uživatel.'], array_values($e->fieldErrors()));
        }
    }

    public function testTaskDeletedMeanwhileIsReported(): void
    {
        $this->expectException(RecordActionValidationException::class);

        $this->action(null)->execute(
            TaskDocument::TABLE, self::task(5), new RecordActionInput(['assignee' => 7]), $this->context(),
        );
    }
}
