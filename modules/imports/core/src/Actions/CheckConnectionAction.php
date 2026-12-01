<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Raw\Load\RawLoader;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Transport\RawFetcher;
use Shipard\Module\Imports\Core\Transport\RawFetchRefused;

/**
 * Akce **Ověřit spojení** na zdroji převodu (#185 D57, task U5): totéž co
 * `shpd-ds raw-fetch <kód> --dry-run` — párování, spojení se zdrojem a jeho
 * povolení, synchronně a bez jakéhokoli zápisu. Do evidence úloh se
 * nezapisuje.
 *
 * Úspěch vrací, co o sobě řekl přenos (verze brány a baliče, klient);
 * neúspěch důvod tak, jak ho hlásí přenos.
 */
class CheckConnectionAction extends FetchActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->fetchable($record, $context);
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        return new RecordActionDescriptor(
            self::text($context, 'check.label', 'Check the connection'),
            RecordActionDescriptor::SECONDARY,
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $dsConfig = $context->dsConfig ?? throw new \RuntimeException('Import actions need the data source configuration');

        $fetcher = new RawFetcher(
            $dsConfig,
            new RawRegistry($context->db),
            new RawPaths($dsConfig->getDataSourceDir()),
            $this->resolver($context),
            // Kontrola nanečisto nic nenačítá.
            static fn (): RawLoader => throw new \LogicException('The connection check does not load anything'),
        );
        try {
            $result = $fetcher->fetch(SourceCode::parse((string) ($record['code'] ?? '')), dryRun: true);
        } catch (RawFetchRefused $e) {
            throw RecordActionValidationException::form(self::text(
                $context,
                'check.failed',
                'The connection to the source could not be verified: {reason}',
                ['reason' => implode(' ', [$e->getMessage(), ...$e->problems])],
            ));
        }

        $lines = array_map(static fn (string $line): string => ucfirst($line), $result->info);
        return RecordActionResult::info(implode(' · ', [
            self::text($context, 'check.ok', 'The connection to the source works.'),
            ...$lines,
        ]));
    }
}
