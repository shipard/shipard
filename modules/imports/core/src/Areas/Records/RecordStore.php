<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Výsledky převodu po záznamech (#185 D117, task import-records U4) —
 * **jediný zápis** tabulky `imports_core_records`. O stavu záznamu
 * nerozhoduje: zapisuje, co mu dá převod záznamů, a čte agregace pro stav
 * oblasti a prohlížeč.
 *
 * Tabulka není v `keepOnReset` — po Začít znovu je prázdná a čtení se
 * chová jako u oblasti, která ještě neběžela.
 */
final class RecordStore
{
    public const TABLE = 'imports_core_records';

    public function __construct(private readonly DataSourceConnection $db)
    {
    }

    /**
     * Co o záznamech oblasti víme z minulých běhů — podklad pro porovnání
     * otisku a pro úklid výsledků záznamů, které ze zdroje zmizely.
     *
     * @return array<string, array{state: RecordState, fingerprint: ?string, targetId: ?int, label: string, group: string, findings: bool, digest: string}>
     *         klíč záznamu → poslední výsledek (`findings` = nese nálezy,
     *         `digest` = otisk uloženého výsledku, {@see digest()})
     */
    public function known(int $sourceId, string $areaId): array
    {
        $known = [];
        foreach ($this->db->fetchAll(
            'SELECT [source_key], [state], [fingerprint], [target_id], [label], [record_group], [findings] IS NOT NULL AS [has_findings],'
            . " SHA1(CONCAT_WS('|', [state], IFNULL([target_id], ''), IFNULL([fingerprint], ''), [record_group], [label],"
            . " IFNULL([record_date], ''), IFNULL([findings], ''), IFNULL([notes], ''))) AS [digest]"
            . ' FROM [' . self::TABLE . ']'
            . ' WHERE [source] = %i AND [area] = %s ORDER BY [id]',
            $sourceId,
            $areaId,
        ) as $row) {
            $state = RecordState::tryFrom((string) $row['state']);
            if ($state === null) {
                continue;
            }
            $known[(string) $row['source_key']] = [
                'state' => $state,
                'fingerprint' => $row['fingerprint'] === null ? null : (string) $row['fingerprint'],
                'targetId' => $row['target_id'] === null ? null : (int) $row['target_id'],
                'label' => (string) $row['label'],
                'group' => (string) $row['record_group'],
                'findings' => (int) $row['has_findings'] === 1,
                'digest' => (string) $row['digest'],
            ];
        }
        return $known;
    }

    /**
     * Otisk výsledku, jak by se uložil — shodný s `digest` z {@see known()}
     * znamená, že zápis nic nezmění (běh nad nezměněným zdrojem tabulku
     * výsledků nepřepisuje).
     */
    public static function digest(RecordResult $result): string
    {
        return sha1(implode('|', [
            $result->state->value,
            $result->targetId === null ? '' : (string) $result->targetId,
            $result->fingerprint ?? '',
            mb_substr($result->group, 0, RecordResult::GROUP_MAX_LENGTH),
            mb_substr($result->label, 0, RecordResult::LABEL_MAX_LENGTH),
            $result->date ?? '',
            self::json($result->findings) ?? '',
            self::json($result->notes) ?? '',
        ]));
    }

    /**
     * Zapíše výsledky běhu. Běh kontroly (`$check`) razítkuje čas kontroly,
     * běh převodu čas převodu u záznamů, které skončily převedené; druhý
     * z časů zůstává, jak byl.
     *
     * @param list<RecordResult> $results
     */
    public function save(int $sourceId, string $areaId, array $results, bool $check, ?\DateTimeImmutable $now = null): void
    {
        $now ??= new \DateTimeImmutable();
        foreach ($results as $result) {
            $values = [
                'record_group' => mb_substr($result->group, 0, RecordResult::GROUP_MAX_LENGTH),
                'label' => mb_substr($result->label, 0, RecordResult::LABEL_MAX_LENGTH),
                'record_date' => $result->date,
                'state' => $result->state->value,
                'target_id' => $result->targetId,
                'fingerprint' => $result->fingerprint,
                'findings' => self::json($result->findings),
                'notes' => self::json($result->notes),
                'updated' => $now,
            ];
            if ($check) {
                $values['checked_at'] = $now;
            } elseif ($result->state === RecordState::Converted) {
                $values['converted_at'] = $now;
            }
            $this->db->execute(
                'INSERT INTO [' . self::TABLE . '] %v ON DUPLICATE KEY UPDATE %a',
                ['source' => $sourceId, 'area' => $areaId, 'source_key' => $result->key, 'created' => $now] + $values,
                $values,
            );
        }
    }

    /**
     * Čas kontroly u záznamů, kterých se kontrola jinak nedotkla (už jsou
     * v cíli) — stav ani nálezy se nemění.
     *
     * @param list<string> $keys
     */
    public function markChecked(int $sourceId, string $areaId, array $keys, ?\DateTimeImmutable $now = null): void
    {
        $now ??= new \DateTimeImmutable();
        foreach (array_chunk($keys, 500) as $chunk) {
            $this->db->execute(
                'UPDATE [' . self::TABLE . '] SET [checked_at] = %dt WHERE [source] = %i AND [area] = %s AND [source_key] IN %in',
                $now,
                $sourceId,
                $areaId,
                $chunk,
            );
        }
    }

    /**
     * Smaže výsledky záznamů — těch, které ze zdroje zmizely dřív, než
     * v cíli vznikly (není co hlásit).
     *
     * @param list<string> $keys
     */
    public function drop(int $sourceId, string $areaId, array $keys): void
    {
        foreach (array_chunk($keys, 500) as $chunk) {
            $this->db->execute(
                'DELETE FROM [' . self::TABLE . '] WHERE [source] = %i AND [area] = %s AND [source_key] IN %in',
                $sourceId,
                $areaId,
                $chunk,
            );
        }
    }

    /** Počty po stavu a skupině — jeden dotaz. */
    public function counts(int $sourceId, string $areaId): RecordCounts
    {
        $rows = [];
        foreach ($this->db->fetchAll(
            'SELECT [state], [record_group], COUNT(*) AS [records], SUM([findings] IS NOT NULL) AS [with_findings]'
            . ' FROM [' . self::TABLE . '] WHERE [source] = %i AND [area] = %s GROUP BY [state], [record_group]'
            . ' ORDER BY [record_group], [state]',
            $sourceId,
            $areaId,
        ) as $row) {
            $state = RecordState::tryFrom((string) $row['state']);
            if ($state !== null) {
                $rows[] = [
                    'state' => $state,
                    'group' => (string) $row['record_group'],
                    'count' => (int) $row['records'],
                    'withFindings' => (int) $row['with_findings'],
                ];
            }
        }
        return new RecordCounts($rows);
    }

    /**
     * Nálezy oblasti seskupené podle stavu, skupiny a kódu prvního nálezu —
     * pro detail oblasti: počet a jeden příklad (popis a text nálezu).
     *
     * @return list<array{state: RecordState, group: string, code: string, count: int, label: string, message: string}>
     */
    public function findingSummary(int $sourceId, string $areaId): array
    {
        $code = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT([findings], '$[0].code')), '')";
        $summary = [];
        foreach ($this->db->fetchAll(
            'SELECT [state], [record_group], ' . $code . ' AS [code], COUNT(*) AS [records], MIN([id]) AS [example]'
            . ' FROM [' . self::TABLE . '] WHERE [source] = %i AND [area] = %s'
            . ' AND ([state] IN %in OR ([state] = %s AND [findings] IS NOT NULL))'
            . ' GROUP BY [state], [record_group], ' . $code
            . ' ORDER BY [records] DESC, [state], [record_group]',
            $sourceId,
            $areaId,
            RecordState::findingValues(),
            RecordState::Converted->value,
        ) as $row) {
            $state = RecordState::tryFrom((string) $row['state']);
            if ($state === null) {
                continue;
            }
            $example = $this->db->fetchRow('SELECT [label], [findings] FROM [' . self::TABLE . '] WHERE [id] = %i', (int) $row['example']);
            $summary[] = [
                'state' => $state,
                'group' => (string) $row['record_group'],
                'code' => (string) $row['code'],
                'count' => (int) $row['records'],
                'label' => (string) ($example['label'] ?? ''),
                'message' => (string) (self::decode($example['findings'] ?? null)[0]['message'] ?? ''),
            ];
        }
        return $summary;
    }

    /**
     * Čas poslední kontroly a posledního převodu oblasti.
     *
     * @return array{checkedAt: ?\DateTimeImmutable, convertedAt: ?\DateTimeImmutable}
     */
    public function times(int $sourceId, string $areaId): array
    {
        $row = $this->db->fetchRow(
            'SELECT MAX([checked_at]) AS [checked], MAX([converted_at]) AS [converted] FROM [' . self::TABLE . ']'
            . ' WHERE [source] = %i AND [area] = %s',
            $sourceId,
            $areaId,
        );
        return ['checkedAt' => self::time($row['checked'] ?? null), 'convertedAt' => self::time($row['converted'] ?? null)];
    }

    /**
     * Nálezy nebo poznámky řádku tabulky jako pole.
     *
     * @return list<array{code: string, path: string, message: string}>
     */
    public static function decode(mixed $stored): array
    {
        $stored = is_string($stored) ? json_decode($stored, true) : $stored;
        $entries = [];
        foreach (is_array($stored) ? $stored : [] as $entry) {
            if (is_array($entry) && is_string($entry['code'] ?? null)) {
                $entries[] = [
                    'code' => $entry['code'],
                    'path' => (string) ($entry['path'] ?? ''),
                    'message' => (string) ($entry['message'] ?? ''),
                ];
            }
        }
        return $entries;
    }

    /** @param list<array{code: string, path: string, message: string}> $entries */
    private static function json(array $entries): ?string
    {
        return $entries === []
            ? null
            : json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
