<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Document\DocumentEventDispatcher;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Module\Core\Exchange\Common\TransactionlessTableGateway;
use Shipard\Module\Core\Exchange\Resolve\ReferenceException;
use Shipard\Module\Imports\Core\Texts;

/**
 * „Založit v cíli“ (#185 D35, task U8): záznam cílové tabulky z hodnot
 * konektoru vzniká **stejnou cestou jako uložení formuláře** — Document
 * třída tabulky, její validace a hooky. Existuje-li už záznam se stejným
 * přirozeným klíčem, nic se nezakládá a volající na něj jen namapuje.
 *
 * Transakci neotvírá — založení a změna položky patří do jedné transakce
 * volajícího ({@see EntryDecisions}).
 */
final class TargetCreator
{
    /** Stav „V pořádku“ — založený záznam je hned použitelné nastavení. */
    private const STATE_OK = 40;

    /** @param array<string, TableDefinition> $tables */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly DocumentRegistry $documents,
        private readonly ConfigRuntime $config,
        private readonly DataSourceConfig $dsConfig,
        private readonly array $tables,
        private readonly TargetTables $targets,
        private readonly ?DocumentEventDispatcher $dispatcher = null,
    ) {
    }

    /**
     * @param array<string, mixed>|null $values hodnoty sloupců cílové tabulky
     * @return array{key: string, created: bool}
     * @throws DecisionRefused chybí hodnoty nebo klíč, validace cíle neprošla
     */
    public function ensure(string $table, ?array $values): array
    {
        $definition = $this->tables[$table] ?? null;
        $keyColumn = $this->targets->keyColumn($table);
        $key = $keyColumn === null ? '' : trim((string) ($values[$keyColumn] ?? ''));
        if ($definition === null || $values === null || $key === '') {
            throw new DecisionRefused(Texts::t(
                $this->config,
                'create.noValues',
                'The connector gave no values to create the record from.',
            ));
        }

        try {
            $this->targets->resolver()->resolveByKey($table, $key);
            return ['key' => $key, 'created' => false];
        } catch (ReferenceException $e) {
            if ($e->errorCode !== ReferenceException::NOT_FOUND) {
                throw new DecisionRefused(Texts::t(
                    $this->config,
                    'create.ambiguous',
                    'The target already has more than one record with the key {key}.',
                    ['key' => $key],
                ), 0, $e);
            }
        }

        $payload = $values;
        $payload[$keyColumn] = $key;
        unset($payload['id']);
        if ($definition->docStates !== null) {
            $states = DocStateConfig::fromCfgItem($this->config->cfgItem($definition->docStates->cfgItem));
            $payload[$definition->docStates->stateColumn] = self::STATE_OK;
            $payload[$definition->docStates->mainColumn] = $states->getMainState(self::STATE_OK);
        }

        $gateway = TransactionlessTableGateway::forTable(
            $table,
            $this->db->getDibiConnection(),
            $this->documents,
            $this->config,
            $this->dsConfig,
            $this->tables,
            $this->dispatcher,
        );
        try {
            $result = $gateway->saveDocument($payload);
        } catch (\Dibi\UniqueConstraintViolationException $e) {
            // Klíč drží záznam v koši — reference ho nevidí, index ano.
            throw new DecisionRefused(Texts::t(
                $this->config,
                'create.keyTaken',
                'The key {key} is taken by a record in the trash.',
                ['key' => $key],
            ), 0, $e);
        }
        if (!$result->isSuccess()) {
            $problems = [];
            foreach ($result->getValidation()?->getErrors() ?? [] as $error) {
                $problems[] = $error->column . ': ' . $error->message;
            }
            throw new DecisionRefused(Texts::t(
                $this->config,
                'create.invalid',
                'The record {key} cannot be created: {problems}',
                ['key' => $key, 'problems' => $problems !== [] ? implode('; ', $problems) : (string) $result->getErrorMessage()],
            ));
        }
        return ['key' => $key, 'created' => true];
    }
}
