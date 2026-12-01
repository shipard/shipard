<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Raw\SourceState;
use Shipard\Module\Imports\Core\Transport\ImportSourceSettings;
use Shipard\Module\Imports\Core\Transport\ImportTransports;
use Shipard\Module\Imports\Core\Transport\PairingResolver;
use Shipard\Module\Imports\Core\Transport\ResolvedPairing;

/**
 * Společný základ akcí nad přenosem snímku (#185 D57, task U5): **Načíst
 * nový snímek** a **Ověřit spojení**. Nabízejí se jen zdroji, který je
 * spárovaný se vzdáleným zdrojem v `importSources` (`main.json`), jeho
 * párování jde použít a není zamčený — a jen tam, kde zdroj dat má tabulku
 * evidence úloh. Párování se ověřuje bez sítě ({@see PairingResolver});
 * z aplikace ho nastavit nejde (D54).
 */
abstract class FetchActionBase extends ImportActionBase
{
    /** Druhy přenosu zdroje dat (přepsatelné v testech). */
    protected function transports(RecordActionContext $context): ImportTransports
    {
        return ImportTransports::fromConfig($context->config);
    }

    /** Evidence úloh se sondou zámku zdroje (přepsatelné v testech). */
    protected function jobs(RecordActionContext $context): JobLog
    {
        return JobLog::forDataSource($context->db, $context->dsConfig);
    }

    protected function resolver(RecordActionContext $context): PairingResolver
    {
        return new PairingResolver($this->connectors($context), $this->transports($context));
    }

    /**
     * Párování zdroje podle `main.json`; `null` = zdroj spárovaný není nebo
     * ho nejde přečíst.
     *
     * @param array<string, mixed> $record
     */
    protected function pairing(array $record, RecordActionContext $context): ?ResolvedPairing
    {
        if ($context->dsConfig === null) {
            return null;
        }
        try {
            return $this->resolver($context)->resolve(
                SourceCode::parse((string) ($record['code'] ?? '')),
                ImportSourceSettings::fromConfig($context->dsConfig),
            );
        } catch (\Throwable $e) {
            ErrorLogger::logException($e, 'Pairing of an import source for its fetch action');
            return null;
        }
    }

    /**
     * Jde ze zdroje stahovat? Spárovaný s použitelným párováním, otevřený,
     * a zdroj dat má evidenci úloh.
     *
     * @param array<string, mixed> $record
     */
    protected function fetchable(array $record, RecordActionContext $context): bool
    {
        if ((string) ($record['state'] ?? '') === SourceState::Locked->value) {
            return false;
        }
        if ($this->pairing($record, $context)?->usable() !== true) {
            return false;
        }
        return $this->jobs($context)->available();
    }
}
