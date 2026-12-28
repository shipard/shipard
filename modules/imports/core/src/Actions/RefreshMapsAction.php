<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Connector\ConnectorMissing;
use Shipard\Module\Imports\Core\Maps\MapKeyCollision;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;

/**
 * Akce **Obnovit mapy** na zdroji převodu (#185 task U5): totéž co
 * `shpd-ds import-maps-refresh <kód>`. Nabízí se jen zdroji, který má
 * konektor a aktivní snímek. Běží synchronně.
 */
class RefreshMapsAction extends ImportActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->connectors($context)->has((string) ($record['source_kind'] ?? ''))
            && (new RawRegistry($context->db))->activeSnapshot((int) ($record['id'] ?? 0)) !== null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        return new RecordActionDescriptor(
            self::text($context, 'refresh.label', 'Refresh maps'),
            // Bez úvodního nastavení je dalším krokem ono — to mapy obnoví samo.
            SourceScope::ofSource($record)->isSet() ? RecordActionDescriptor::PRIMARY : RecordActionDescriptor::SECONDARY,
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $dsConfig = $context->dsConfig ?? throw new \RuntimeException('Import actions need the data source configuration');
        $refresher = new MapRefresher($context->db, $dsConfig, $this->connectors($context), $this->targets($context), $this->plan($context));
        try {
            $result = $refresher->refresh((string) ($record['code'] ?? ''));
        } catch (RawSnapshotUnavailable $e) {
            throw RecordActionValidationException::form(self::text($context, 'refresh.noSnapshot', 'The source has no active snapshot.'));
        } catch (MapKeyCollision $e) {
            // Chyba konektoru (D93) — obnova nic nezapsala.
            throw RecordActionValidationException::form($e->describe($context->config));
        } catch (ConnectorMissing $e) {
            throw RecordActionValidationException::form(self::text(
                $context,
                'refresh.noConnector',
                'The source kind {kind} has no connector in this data source.',
                ['kind' => (string) ($record['source_kind'] ?? '')],
            ));
        }

        $message = self::text(
            $context,
            'refresh.done',
            'Maps refreshed: {maps}. Entries new {created}, updated {updated}, missing in the snapshot {vanished}.',
            [
                'maps' => count($result->maps),
                'created' => $result->created(),
                'updated' => $result->updated(),
                'vanished' => $result->vanished(),
            ],
        );
        // Mapy pro oblast mimo plán zdroje dat (D125) — věta na mapu;
        // schválená „stejný kód“ vrácená k rozhodnutí (#195 D153) — jedna věta.
        return RecordActionResult::success(implode(' ', [$message, ...$result->skippedLines($context->config), ...$result->revertedLines($context->config)]));
    }
}
