<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting\Actions;

use Shipard\Core\Accounting\RuleDescription;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\I18n\CatalogText;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionDialog;
use Shipard\Core\RecordAction\RecordActionField;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Economy\Items\ItemsWithoutAccount;

/**
 * Akce **Nastavit účet** na účetní položce (#225 D9): položka dostane účet
 * v účetnictví bez otevření formuláře. Volá ji výběr ve sloupci Účet
 * seznamu Položky a karta převodu Doplnit účty položek; z detailu položky
 * má dialog s týmž lookupem.
 *
 * Ukládá přes dokument položky — že účet je aktivní analytický, hlídá
 * `ItemDocument` (syntetický i archivovaný účet odmítne). Sloupec účtu je
 * rozšíření účetnictví, proto akci deklaruje tento modul.
 */
class SetItemAccountAction implements RecordAction
{
    public const string ID = 'economy.accounting.setAccount';
    public const string FIELD = 'account';
    public const string ACCOUNTS = 'economy_accounting_accounts';
    /** Výběr nabízí jen analytické účty — tvrdé pravidlo drží dokument položky. */
    public const array LOOKUP_FILTER = ['account_level' => 4];

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return ItemsWithoutAccount::accepts($record);
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $current = (int) ($record[ItemsWithoutAccount::COLUMN] ?? 0);

        return new RecordActionDescriptor(
            $this->text($context, 'setAccountAction', 'Set the account'),
            dialog: new RecordActionDialog(
                $this->text($context, 'setAccountTitle', 'Account of the item'),
                [RecordActionField::lookup(
                    self::FIELD,
                    $this->text($context, 'setAccountField', 'Account'),
                    self::ACCOUNTS,
                    self::LOOKUP_FILTER,
                    required: true,
                    default: $current > 0 ? $current : null,
                    resolved: $current > 0 ? ['primary' => $this->accountLabel($context, $current)] : null,
                )],
                submitLabel: $this->text($context, 'setAccountSubmit', 'Save'),
            ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $account = $input->int(self::FIELD);
        if ($account === null || $account <= 0) {
            throw RecordActionValidationException::field(self::FIELD, $this->text($context, 'setAccountMissing', 'Choose an account.'));
        }

        $gateway = $this->gateway($table, $context);
        $item = $gateway->loadDocument((int) ($record['id'] ?? 0));
        if ($item === null) {
            throw RecordActionValidationException::form($this->text($context, 'setAccountGone', 'The item no longer exists.'));
        }
        if (!ItemsWithoutAccount::accepts($item)) {
            throw RecordActionValidationException::form($this->text(
                $context,
                'setAccountRefused',
                'Only a live accounting item takes an account.',
            ));
        }
        $item[ItemsWithoutAccount::COLUMN] = $account;

        $result = $gateway->saveDocument($item);
        if (!$result->isSuccess()) {
            $errors = $result->getValidation()?->getErrors() ?? [];
            $message = $errors !== []
                ? $errors[0]->message
                : ($result->getErrorMessage() ?? $this->text($context, 'setAccountFailed', 'The item could not be saved.'));
            // Chyba účtu patří k poli výběru, ostatní k akci.
            throw $errors !== [] && $errors[0]->column === ItemsWithoutAccount::COLUMN
                ? RecordActionValidationException::field(self::FIELD, $message)
                : RecordActionValidationException::form($message);
        }

        return RecordActionResult::success($this->text($context, 'setAccountDone', 'The account of the item has been set.'));
    }

    /** Číslo a název účtu pro předvyplněný výběr. */
    private function accountLabel(RecordActionContext $context, int $accountId): string
    {
        $row = $context->db->fetchRow('SELECT `number`, `name` FROM `' . self::ACCOUNTS . '` WHERE `id` = %i', $accountId);
        return $row === null ? (string) $accountId : trim($row['number'] . ' ' . $row['name']);
    }

    /** Gateway tabulky položek z kontextu akce — šev pro testy. */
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

    /** @param array<string, string|int> $params */
    private function text(ModuleExtensionContext $context, string $key, string $englishFallback, array $params = []): string
    {
        $catalog = $context->config?->cfgItem(RuleDescription::TEXTS_ITEM);
        return CatalogText::resolve(
            is_array($catalog) ? ($catalog['texts'] ?? null) : null,
            $key,
            $englishFallback,
            $params,
        );
    }
}
