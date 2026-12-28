<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\RecordSource;
use Shipard\Module\Imports\Core\Connector\RecordSourceRules;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;

/**
 * Čtení podkladu stavu oblasti záznamů (#185 task import-records U8) —
 * **bez stavby pokynů**: skupiny s počty dává konektor agregačními dotazy
 * nad aktivním snímkem ({@see RecordSource::recordGroups()}), výsledky jsou
 * jedna agregace `imports_core_records` a časy druhá.
 *
 * Výsledky jsou **zastaralé**, dokud nad aktivním snímkem neproběhl úplný
 * běh Převést (čas `converted_at` oblasti): běh s filtrem ani výsledky
 * z doby před načtením snímku oblast vyrovnanou neudělají — nový snímek
 * mohl záznamy přidat i ubrat.
 */
final class RecordsReader
{
    private readonly RecordStore $store;

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly DataSourceConfig $dsConfig,
        private readonly ImportConnectors $connectors,
    ) {
        $this->store = new RecordStore($db);
    }

    /** Dodává konektor zdroje záznamy oblasti? */
    public function hasSource(string $sourceKind, string $areaId): bool
    {
        $connector = $this->connectors->get($sourceKind);
        return $connector !== null && RecordSourceRules::definitionOf($connector, $areaId) !== null;
    }

    /**
     * Záznamy oblasti převedené do cíle — u oblasti, která se nepřevádí,
     * jsou to data z jiného způsobu (D89, #225 D2). Jeden dotaz na evidenci
     * výsledků, zdroj se nečte.
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     */
    public function converted(array $source, PlanArea $area): int
    {
        return $this->store->counts((int) $source['id'], $area->id)->of(RecordState::Converted);
    }

    /**
     * @param array<string, mixed> $source řádek zdroje převodu
     * @param array<string, mixed>|null $areaRow řádek evidence oblasti
     * @param array<string, mixed>|null $snapshot aktivní snímek zdroje
     * @throws \LogicException konektor porušuje pravidla skupin ({@see RecordSourceRules})
     */
    public function read(PlanArea $area, array $source, ?array $areaRow, ?array $snapshot): RecordsRead
    {
        $kind = (string) $source['source_kind'];
        $connector = $this->connectors->get($kind);
        if (!$connector instanceof RecordSource || RecordSourceRules::definitionOf($connector, $area->id) === null) {
            return RecordsRead::failed(RecordsRead::NOT_SUPPORTED);
        }

        $raw = null;
        try {
            $raw = RawSnapshotReader::forSource($this->db, $this->dsConfig, (string) $source['code']);
            $groups = $connector->recordGroups($area->id, $raw, ImportPeriod::ofRecords($source, $raw->snapshotAt()));
        } catch (RawSnapshotUnavailable $e) {
            return RecordsRead::failed(RecordsRead::UNAVAILABLE, $e->getMessage());
        } catch (\Throwable $e) {
            // Chyba konektoru nebo surové databáze přehled neshodí — jde do logu.
            ErrorLogger::logException($e, 'Record groups of an import source');
            return RecordsRead::failed(RecordsRead::UNAVAILABLE);
        } finally {
            $raw?->disconnect();
        }
        $violations = RecordSourceRules::groupViolations($kind, $groups);
        if ($violations !== []) {
            throw new \LogicException(implode('; ', $violations));
        }

        $sourceId = (int) $source['id'];
        $times = $this->store->times($sourceId, $area->id);
        $fullRun = self::stamp($areaRow['converted_at'] ?? null);
        $loaded = self::stamp($snapshot['loaded_at'] ?? null);
        return new RecordsRead(
            groups: array_values($groups),
            counts: $this->store->counts($sourceId, $area->id),
            checkedAt: $times['checkedAt'],
            convertedAt: $times['convertedAt'],
            outdated: $fullRun === null || ($loaded !== null && $fullRun < $loaded),
        );
    }

    private static function stamp(mixed $value): ?int
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        $stamp = strtotime($value);
        return $stamp === false ? null : $stamp;
    }
}
