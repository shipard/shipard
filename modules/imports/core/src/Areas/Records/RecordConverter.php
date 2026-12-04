<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaConvertRules;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\Records\Format\RecordFormat;
use Shipard\Module\Imports\Core\Areas\ValueReferences;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\RecordKey;
use Shipard\Module\Imports\Core\Connector\RecordSource;
use Shipard\Module\Imports\Core\Connector\RecordSourceRules;
use Shipard\Module\Imports\Core\Connector\SourceRecord;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Imports\Core\Texts;

/**
 * Převod záznamů oblasti `records` (#185 D113, D116–D119, task
 * import-records U5, U6) — jeden běh nad oblastí, Převést i Zkontrolovat.
 *
 * 1. **Předpoklady** jako u Převést ({@see AreaConvertRules}): způsob „ze
 *    zdroje“, odemčený krok, aktuální mapy odkazovaných oblastí a konektor
 *    s `RecordSource`. Zámek zdroje převodu a pravidlo „jedna úloha na
 *    zdroj“ drží ten, kdo běh spouští (úloha).
 * 2. **Zmizelé** (jen úplný běh): řádek cíle s původem z převodu, jehož
 *    klíč zdroj už nedodává, je nález `gone` — převod ho nemaže. Výsledek
 *    záznamu, který zmizel dřív, než v cíli vznikl, se zahodí.
 * 3. **Záznam za záznamem** z konektoru:
 *    - porušení pravidel záznamu ({@see RecordSourceRules}) → `failed`
 *      s kódem `records.connectorError` a řádek v logu; běh pokračuje,
 *    - `blocked` konektoru → `blocked`,
 *    - vyhodnocení pokynu ({@see RecordResolver}) → `skipped` (odkaz na
 *      „nepřevádět“ oblasti ze `skipWhenNotConverted`) / `unresolved`,
 *    - **záznam v cíli už je**: stejný otisk → `converted` beze změny, jiný
 *      → `changed`; i záznam, který by zdroj teď nepřevedl (blokovaný,
 *      přeskočený, nevyřešený), je `changed` — Převést jen zakládá, cesta
 *      zpět je Začít znovu (D116). Bez uloženého otisku se vezme jako
 *      převedený a otisk se zapíše,
 *    - jinak **uložení** aplikátorem formátu ve vlastní transakci → `converted`
 *      (s nálezem `records.accountingError`, když se doklad nezaúčtoval),
 *      odmítnutí → `failed` s nálezy aplikátoru, výjimka → `failed`
 *      s kódem `records.exception` a záznam v logu. Jeden záznam běh
 *      nezastaví.
 * 4. Po **úplném běhu Převést** se oblasti zapíše čas převodu — až od něj
 *    jsou výsledky podkladem pro Hotovo ({@see RecordsRead}).
 *
 * **Zkontrolovat** je tentýž běh s `preview()` místo `apply()`: záznam,
 * který v cíli není, skončí `ready` / `failed` / `blocked` / `unresolved`
 * / `skipped`; záznamů v cíli se kontrola nedotkne, jen jim zapíše čas
 * kontroly.
 *
 * Výsledky se zapisují po dávkách a jen ty, které se změnily — druhý běh
 * nad nezměněným zdrojem a cílem nezapíše nic, ani do tabulky výsledků. Pokyny se v paměti nedrží: iterátor
 * konektoru se spotřebovává průběžně a aplikátor formátu se po dávce
 * zahazuje (drží cache dohledaných záznamů).
 */
final class RecordConverter
{
    public const FINDING_CONNECTOR = 'records.connectorError';
    public const FINDING_EXCEPTION = 'records.exception';
    public const FINDING_BLOCKED = 'records.blocked';
    public const FINDING_UNRESOLVED = 'records.unresolved';
    public const FINDING_CHANGED = 'records.changed';
    public const FINDING_GONE = 'records.gone';
    /** Poznámka u záznamu, který se nepřevádí — `path` nese id odkazované oblasti. */
    public const NOTE_NOT_CONVERTED = 'records.notConverted';

    /** Po tolika záznamech se zapíšou výsledky, ohlásí průběh a zahodí aplikátor. */
    public const BATCH = 200;

    private readonly RecordStore $store;
    private readonly AreaStore $areaStore;

    /**
     * @param array<string, TableDefinition> $tables aktivní tabulky zdroje dat
     * @param AreaConverter $areas stav plánu převodu (předpoklady běhu)
     * @param \Closure(PlanArea): RecordFormat $formats formát záznamů oblasti pro jeden běh
     */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly ?ConfigRuntime $config,
        private readonly DataSourceConfig $dsConfig,
        private readonly array $tables,
        private readonly ConversionPlan $plan,
        private readonly ImportConnectors $connectors,
        private readonly AreaConverter $areas,
        private readonly \Closure $formats,
    ) {
        $this->store = new RecordStore($db);
        $this->areaStore = new AreaStore($db);
    }

    /**
     * @param array<string, mixed> $source řádek zdroje převodu
     * @param (\Closure(int, ?int): void)|null $progress kolik záznamů je
     *        hotovo a kolik jich běh čeká (`null` u běhu s filtrem) — volá
     *        se po dávce a na konci, u úplného běhu i na začátku s nulou
     * @throws AreaRuleException oblast v plánu není, nebo není oblastí záznamů
     */
    public function run(array $source, string $areaId, RecordRunOptions $options = new RecordRunOptions(), ?\Closure $progress = null): RecordRunResult
    {
        $started = microtime(true);
        $status = $this->areas->status($source);
        $area = $status->area($areaId);
        $step = $status->stepOf($areaId);
        if ($area === null || $step === null || !$area->area->isRecords()) {
            throw new AreaRuleException(AreaRuleException::UNKNOWN_AREA, "Conversion plan has no area of records '{$areaId}'.", ['area' => $areaId]);
        }
        $rule = AreaConvertRules::violation($area, $step);
        if ($rule !== null) {
            return RecordRunResult::refused($area->area, $rule, $options->check);
        }

        $planArea = $area->area;
        $sourceId = (int) $source['id'];
        $kind = (string) $source['source_kind'];
        $lineage = RecordLineage::importKind($kind);
        $connector = $this->connectors->get($kind);
        if (!$connector instanceof RecordSource) {
            return RecordRunResult::refused($planArea, AreaRuleException::RECORDS_NOT_SUPPORTED, $options->check);
        }
        $maps = [];
        foreach ($connector->maps() as $definition) {
            $maps[$definition->id] = $definition;
        }

        $format = ($this->formats)($planArea);
        $resolver = new RecordResolver(
            RecordReferences::ofSource(
                new ValueReferences($this->db, $this->tables, (new AreaDiffReader($this->db, $this->tables, $this->config))->archivedStates(...)),
                $this->plan,
                $planArea,
                $sourceId,
                $kind,
            ),
            $format,
            $lineage,
        );

        $tally = new RecordTally();
        $full = $options->filter->isAll();
        $total = null;
        $raw = RawSnapshotReader::forSource($this->db, $this->dsConfig, (string) $source['code']);
        try {
            $period = ImportPeriod::ofSource($source, $raw->snapshotAt());
            $existing = $format->existing($lineage);
            $known = $this->store->known($sourceId, $areaId);

            if ($full) {
                $total = $this->settleVanished($connector->recordKeys($areaId, $raw, $period), $existing, $known, $sourceId, $areaId, $options->check, $tally);
                // Úplný běh zná celek dřív, než začne — průběh ho ukáže od začátku.
                if ($progress !== null) {
                    $progress(0, $total);
                }
            }

            $batch = [];
            $checked = [];
            $done = 0;
            foreach ($connector->records($areaId, $raw, $period, $options->filter) as $record) {
                if ($options->filter->limit !== null && $done >= $options->filter->limit) {
                    break;
                }
                $done++;
                $result = $this->one($record, $planArea, $maps, $resolver, $format, $existing, $known, $options->check, $tally);
                if ($result instanceof RecordResult) {
                    // Výsledek stejný jako minule se nepřepisuje — kontrola mu zapíše jen čas.
                    if (($known[$result->key]['digest'] ?? null) !== RecordStore::digest($result)) {
                        $batch[] = $result;
                    } elseif ($options->check) {
                        $checked[] = $result->key;
                    }
                } elseif (is_string($result)) {
                    $checked[] = $result;
                }
                if ($done % self::BATCH === 0) {
                    $this->flush($sourceId, $areaId, $batch, $checked, $options->check);
                    $format->release();
                    if ($progress !== null) {
                        $progress($done, $total);
                    }
                }
            }
            $this->flush($sourceId, $areaId, $batch, $checked, $options->check);
            if ($progress !== null) {
                $progress($done, $total);
            }
            if ($full && !$options->check) {
                $this->areaStore->markConverted($areaId);
            }
        } finally {
            $format->release();
            $raw->disconnect();
        }

        return $tally->result($planArea, $options->check, $total, microtime(true) - $started);
    }

    /**
     * Záznamy, které zdroj už nedodává: řádek cíle = nález `gone`, výsledek
     * bez řádku cíle se zahodí.
     *
     * @param iterable<RecordKey> $recordKeys
     * @param array<string, array{id: int, label: string, date: ?string}> $existing
     * @param array<string, array{state: RecordState, fingerprint: ?string, targetId: ?int, label: string, group: string, findings: bool, digest: string}> $known
     * @return int kolik záznamů zdroj v období dodává
     */
    private function settleVanished(iterable $recordKeys, array $existing, array $known, int $sourceId, string $areaId, bool $check, RecordTally $tally): int
    {
        $keys = [];
        foreach ($recordKeys as $recordKey) {
            if ($recordKey instanceof RecordKey) {
                $keys[$recordKey->key] = true;
            }
        }

        $gone = [];
        foreach ($existing as $key => $row) {
            $key = (string) $key;
            if (isset($keys[$key])) {
                continue;
            }
            $before = $known[$key] ?? null;
            $result = new RecordResult(
                key: self::storable($key),
                group: (string) ($before['group'] ?? ''),
                label: $row['label'] !== '' ? $row['label'] : $key,
                date: $row['date'],
                state: RecordState::Gone,
                targetId: $row['id'],
                fingerprint: $before['fingerprint'] ?? null,
                findings: [RecordResult::entry(self::FINDING_GONE, Texts::t($this->config, 'records.gone', 'The record is in the data source, but the import source does not deliver it any more.'))],
            );
            $tally->add($result);
            if ($before === null || $before['digest'] !== RecordStore::digest($result)) {
                $gone[] = $result;
            }
        }
        // Kontrola cíl nemění, výsledky ano: nález `gone` platí pro oba běhy.
        // Záznam, který zmizel, mezi záznamy zdroje není — do průběhu se nepočítá.
        $this->store->save($sourceId, $areaId, $gone, $check);

        $forgotten = [];
        foreach (array_keys($known) as $key) {
            $key = (string) $key;
            if (!isset($keys[$key]) && !isset($existing[$key])) {
                $forgotten[] = $key;
            }
        }
        $this->store->drop($sourceId, $areaId, $forgotten);
        return count($keys);
    }

    /**
     * Jeden záznam konektoru.
     *
     * @param array<string, MapDefinition> $maps
     * @param array<string, array{id: int, label: string, date: ?string}> $existing
     * @param array<string, array{state: RecordState, fingerprint: ?string, targetId: ?int, label: string, group: string, findings: bool, digest: string}> $known
     * @return RecordResult|string|null výsledek k zápisu; klíč záznamu, kterému
     *         kontrola zapíše jen čas; `null` = výsledek se nemění
     */
    private function one(
        mixed $record,
        PlanArea $area,
        array $maps,
        RecordResolver $resolver,
        RecordFormat $format,
        array $existing,
        array $known,
        bool $check,
        RecordTally $tally,
    ): RecordResult|string|null {
        if (!$record instanceof SourceRecord) {
            ErrorLogger::warn('Import connector delivered a record that is not a SourceRecord', ['area' => $area->id]);
            $tally->lost();
            return null;
        }
        $key = self::storable($record->key);
        $group = mb_substr($record->group, 0, RecordResult::GROUP_MAX_LENGTH);
        $label = mb_substr($record->label !== '' ? $record->label : $record->key, 0, RecordResult::LABEL_MAX_LENGTH);
        $date = $record->date !== null && ImportPeriod::isDate($record->date) ? $record->date : null;
        $build = static fn (RecordState $state, ?int $targetId = null, ?string $fingerprint = null, array $findings = [], array $notes = []): RecordResult
            => new RecordResult($key, $group, $label, $date, $state, $targetId, $fingerprint, $findings, $notes);

        $violations = RecordSourceRules::recordViolations($record, $area, $maps);
        if ($violations !== []) {
            ErrorLogger::warn('Import connector delivered an invalid record', ['area' => $area->id, 'key' => $record->key, 'violations' => $violations]);
            return $this->counted($tally, $build(RecordState::Failed, findings: array_map(
                static fn (string $violation): array => RecordResult::entry(self::FINDING_CONNECTOR, $violation),
                $violations,
            )));
        }

        $target = $existing[$record->key] ?? null;
        $before = $known[$record->key] ?? null;
        // Kontrola se záznamů v cíli nedotýká — `converted` a `changed` počítá jen Převést.
        if ($target !== null && $check) {
            $state = $before['state'] ?? RecordState::Converted;
            $tally->count($state, $group, $state->isFinding() || ($before['findings'] ?? false));
            return $before === null ? null : $key;
        }

        // Proč by zdroj záznam teď nepřevedl — u záznamu v cíli je to změna.
        $refusal = null;
        $resolved = null;
        if ($record->blocked !== null) {
            $refusal = $build(RecordState::Blocked, findings: [RecordResult::entry(self::FINDING_BLOCKED, $record->blocked)]);
        } else {
            $resolved = $resolver->resolve($record->key, (array) $record->payload);
            if ($resolved->skipped !== null) {
                $refusal = $build(RecordState::Skipped, notes: [RecordResult::entry(
                    self::NOTE_NOT_CONVERTED,
                    Texts::t($this->config, 'records.notConverted', '{area}: {entry} is not converted.', [
                        'area' => $this->plan->area($resolved->skipped['area'])?->name ?? $resolved->skipped['area'],
                        'entry' => $resolved->skipped['label'] !== '' ? $resolved->skipped['label'] : $resolved->skipped['key'],
                    ]),
                    $resolved->skipped['area'],
                )]);
            } elseif ($resolved->unresolved !== []) {
                $findings = [];
                foreach ($resolved->unresolved as $reference) {
                    $findings[] = RecordResult::entry(
                        self::FINDING_UNRESOLVED,
                        ConvertTelling::unresolvedReason($this->config, $reference, $this->plan, $this->tables),
                        $reference->column,
                    );
                }
                $refusal = $build(RecordState::Unresolved, findings: $findings);
            }
        }

        if ($target !== null) {
            $stored = $before['fingerprint'] ?? null;
            if ($refusal === null && $resolved !== null && ($stored === null || $stored === $resolved->fingerprint)) {
                // Beze změny: výsledek se nepřepisuje — ani nálezy účtování, které nese.
                if ($before !== null && $before['state'] === RecordState::Converted && $stored !== null && $before['targetId'] === $target['id']) {
                    $tally->count(RecordState::Converted, $group, $before['findings']);
                    return null;
                }
                return $this->counted($tally, $build(RecordState::Converted, $target['id'], $resolved->fingerprint));
            }
            $reason = $refusal === null
                ? Texts::t($this->config, 'records.changed', 'The record changed in the import source since it was converted — Convert only creates records, Start over rebuilds it.')
                : Texts::t($this->config, 'records.changedRefused', 'The record is in the data source, but the import source would not convert it now: {reason}', [
                    'reason' => (string) (($refusal->findings[0] ?? $refusal->notes[0] ?? [])['message'] ?? ''),
                ]);
            // Otisk zůstává ten z převodu — porovnává se s ním i příště.
            return $this->counted($tally, $build(RecordState::Changed, $target['id'], $stored, [RecordResult::entry(self::FINDING_CHANGED, $reason)]));
        }
        if ($refusal !== null) {
            return $this->counted($tally, $refusal);
        }

        /** @var ResolvedRecord $resolved */
        $payload = (array) $resolved->payload;
        try {
            $outcome = $check ? $format->check($payload) : $format->apply($payload);
        } catch (\Throwable $e) {
            ErrorLogger::logException($e, 'Converting a record of the import source');
            // Aplikátor po výjimce může držet rozpracovaný stav.
            $format->release();
            return $this->counted($tally, $build(RecordState::Failed, findings: [RecordResult::entry(self::FINDING_EXCEPTION, $e->getMessage())]));
        }
        $notes = [...$resolved->notes, ...$outcome->notes];
        if ($outcome->savedId !== null) {
            return $this->counted($tally, $build(RecordState::Converted, $outcome->savedId, $resolved->fingerprint, $outcome->findings, $notes), created: true);
        }
        if ($check && $outcome->passed()) {
            return $this->counted($tally, $build(RecordState::Ready, notes: $notes));
        }
        return $this->counted($tally, $build(RecordState::Failed, findings: $outcome->findings, notes: $notes));
    }

    private function counted(RecordTally $tally, RecordResult $result, bool $created = false): RecordResult
    {
        $tally->add($result, $created);
        return $result;
    }

    /**
     * @param list<RecordResult> $batch
     * @param list<string> $checked
     */
    private function flush(int $sourceId, string $areaId, array &$batch, array &$checked, bool $check): void
    {
        if ($batch !== []) {
            $this->store->save($sourceId, $areaId, $batch, $check);
            $batch = [];
        }
        if ($checked !== []) {
            $this->store->markChecked($sourceId, $areaId, $checked);
            $checked = [];
        }
    }

    /**
     * Klíč, pod kterým jde výsledek uložit. Klíč mimo pravidla (prázdný,
     * delší než sloupec) nahradí jeho otisk — nález konektoru tak má kde
     * být a drží oblast mimo hotovo, dokud ho další úplný běh neuklidí.
     */
    private static function storable(string $key): string
    {
        return $key !== '' && strlen($key) <= RecordResult::KEY_MAX_LENGTH ? $key : '!' . sha1($key);
    }
}
