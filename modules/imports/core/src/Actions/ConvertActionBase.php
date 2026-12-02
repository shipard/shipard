<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Areas\PlanStatus;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SourceState;

/**
 * Společný základ akcí nad plánem převodu (#185 task U5): stav plánu pro
 * `available()` / `describe()` a konvertor pro `execute()`.
 */
abstract class ConvertActionBase extends ImportActionBase
{
    /** @var array<int, PlanStatus> stav plánu podle id zdroje — jedno čtení na vykreslení detailu */
    private array $statusMemo = [];

    /**
     * Otevřený zdroj převodu zdroje dat — po D75 nejvýš jeden. Víc
     * otevřených zdrojů (stav z doby před D75) akce nad oblastí nerozhodne.
     *
     * @return array<string, mixed>|null
     */
    protected function openSource(RecordActionContext $context): ?array
    {
        $open = array_values(array_filter(
            (new RawRegistry($context->db))->sources(),
            static fn (array $source): bool => (string) $source['state'] === SourceState::Open->value,
        ));
        return count($open) === 1 ? $open[0] : null;
    }

    /**
     * Stav plánu převodu zdroje. Při vykreslení detailu kontext nenese
     * definice tabulek — načtou se z modulů ({@see ImportActionBase::targets()}).
     *
     * @param array<string, mixed> $source
     */
    protected function planStatus(array $source, RecordActionContext $context): PlanStatus
    {
        $connectors = $this->connectors($context);
        return $this->statusMemo[(int) $source['id']] ??= PlanStatus::load(
            $context->db,
            $this->plan($context),
            $connectors,
            new AreaDiffReader($context->db, $this->targets($context)->tables(), $context->config),
            $source,
            ConversionStatus::load($context->db, $connectors, $source),
        );
    }

    /**
     * Na zdroji běží úloha (načtení snímku, Začít znovu) — do cíle se
     * mezitím nezapisuje.
     *
     * @param array<string, mixed> $source
     */
    protected function busy(array $source, RecordActionContext $context): bool
    {
        return $this->jobs($context)->runningOf((int) $source['id']) !== null;
    }

    /** Odmítnutí provedení, když na zdroji běží úloha. */
    protected function refuseWhenBusy(array $source, RecordActionContext $context): void
    {
        if ($this->busy($source, $context)) {
            throw RecordActionValidationException::form(self::text($context, 'convert.jobRunning', 'A job of the import source is running — wait until it ends.'));
        }
    }

    /** Konvertor — jen při provedení, kdy kontext nese dokumenty a tabulky. */
    protected function converter(RecordActionContext $context): AreaConverter
    {
        if ($context->documents === null || $context->config === null || $context->dsConfig === null) {
            throw new \RuntimeException('Conversion needs the document registry and the configuration of the data source');
        }
        return new AreaConverter(
            $context->db,
            $context->documents,
            $context->config,
            $context->dsConfig,
            $this->targets($context)->tables(),
            $this->plan($context),
            $this->connectors($context),
            $context->dispatcher,
        );
    }
}
