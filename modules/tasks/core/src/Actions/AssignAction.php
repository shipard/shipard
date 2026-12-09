<?php

declare(strict_types=1);

namespace Shipard\Module\Tasks\Core\Actions;

use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionDialog;
use Shipard\Core\RecordAction\RecordActionField;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Core\System\ActiveUsersOptions;
use Shipard\Module\Tasks\Core\TaskDocument;
use Shipard\Module\Tasks\Core\TaskTexts;

/**
 * Akce **Přeřadit** na otevřeném úkolu (#199 D17, U9): dialog s jedním
 * polem Řešitel („Nepřiřazeno“ + aktivní uživatelé). Řešitele ukládá přes
 * dokument úkolu — událost do časové osy zapíše `TaskDocument`, akce sama
 * do osy nepíše.
 */
class AssignAction implements RecordAction
{
    private const FIELD = 'assignee';

    /** Hodnota volby „Nepřiřazeno“ — nabídka selectu nezná prázdnou hodnotu. */
    private const NONE = 0;

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return (int) ($record['docState'] ?? 0) === TaskDocument::STATE_OPEN;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $current = TaskDocument::userId($record['assignee'] ?? null);

        $options = [['value' => self::NONE, 'label' => self::text($context, 'unassigned', 'Unassigned')]];
        foreach ($this->userOptions($context, $current) as $option) {
            $options[] = ['value' => (int) $option['value'], 'label' => (string) $option['label']];
        }
        $known = array_column($options, 'value');

        return new RecordActionDescriptor(
            self::text($context, 'assign.label', 'Reassign'),
            icon: 'user',
            dialog: new RecordActionDialog(
                self::text($context, 'assign.title', 'Reassign task'),
                [
                    RecordActionField::select(
                        self::FIELD,
                        self::text($context, 'assign.assignee', 'Assignee'),
                        $options,
                        required: true,
                        // Řešitel, který už neexistuje, v nabídce není — předvybere se Nepřiřazeno.
                        default: $current !== null && in_array($current, $known, true) ? $current : self::NONE,
                    ),
                ],
                submitLabel: self::text($context, 'assign.label', 'Reassign'),
            ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $assignee = TaskDocument::userId($input->value(self::FIELD));
        if ($assignee === TaskDocument::userId($record['assignee'] ?? null)) {
            return RecordActionResult::info(self::text($context, 'assign.unchanged', 'The assignee has not changed.'));
        }

        $gateway = $this->gateway($table, $context);
        $task = $gateway->loadDocument((int) ($record['id'] ?? 0));
        if ($task === null) {
            throw RecordActionValidationException::form(self::text($context, 'assign.gone', 'The task no longer exists.'));
        }
        $task[self::FIELD] = $assignee;

        $result = $gateway->saveDocument($task);
        if (!$result->isSuccess()) {
            $errors = $result->getValidation()?->getErrors() ?? [];
            throw RecordActionValidationException::form(
                $errors !== []
                    ? $errors[0]->message
                    : ($result->getErrorMessage() ?? self::text($context, 'assign.failed', 'The task could not be saved.')),
            );
        }

        return RecordActionResult::success(self::text($context, 'assign.done', 'The task has been reassigned.'));
    }

    /**
     * Aktivní uživatelé a současný řešitel (i neaktivní) — šev pro testy.
     *
     * @return list<array{value: int, label: string}>
     */
    protected function userOptions(RecordActionContext $context, ?int $current): array
    {
        return ActiveUsersOptions::forForm($context->db, $current, $context->language);
    }

    /** Gateway tabulky úkolů z kontextu akce — šev pro testy. */
    protected function gateway(string $table, RecordActionContext $context): TableGateway
    {
        $definition = $context->tables[$table] ?? $context->tableDef;
        return new TableGateway(
            $table,
            $context->db->getDibiConnection(),
            $context->documents ?? new DocumentRegistry(),
            $definition?->childTables,
            $context->config,
            $context->dsConfig,
            $context->dispatcher,
            $definition?->docStates,
            $definition,
        );
    }

    /** @param array<string, scalar> $params */
    private static function text(RecordActionContext $context, string $key, string $fallback, array $params = []): string
    {
        return TaskTexts::text($context->config, $key, $fallback, $params);
    }
}
