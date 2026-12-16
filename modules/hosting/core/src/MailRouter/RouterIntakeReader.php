<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\MailRouter;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Čtení denních počtů z reportů mail-routerů pro admina hostingu (#208
 * U22): detail routeru (tab Příjem) a detail zdroje dat (tab Pošta). SQL
 * nad `hosting_core_mail_router_days` / `_refusals` je jen tady; zapisuje
 * výhradně `RouterReportStore`. Dny jsou dny UTC.
 */
final class RouterIntakeReader
{
    /** Kolik dní (včetně dneška) detail ukazuje. */
    public const int DAYS = 7;

    public function __construct(private readonly DataSourceConnection $db) {}

    /**
     * Okno posledních dní UTC včetně dneška.
     *
     * @return array{from: string, to: string}
     */
    public static function window(\DateTimeImmutable $now, int $days = self::DAYS): array
    {
        $today = $now->setTimezone(new \DateTimeZone('UTC'));
        return [
            'from' => $today->modify('-' . ($days - 1) . ' days')->format('Y-m-d'),
            'to' => $today->format('Y-m-d'),
        ];
    }

    /**
     * Příjem routeru po dnech a zdrojích dat, nejnovější den první.
     *
     * @param array{from: string, to: string} $window
     * @return list<array{day: string, dataSource: int, dsName: string, accepted: int, delivered: int, deadLetter: int}>
     */
    public function routerDays(int $routerId, array $window): array
    {
        $rows = $this->db->fetchAll(
            'SELECT d.day, d.data_source, ds.name AS ds_name, ds.ds_id, d.accepted, d.delivered, d.dead_letter'
            . ' FROM ' . RouterReportStore::DAYS . ' d'
            . ' LEFT JOIN hosting_core_data_sources ds ON ds.id = d.data_source'
            . ' WHERE d.router = %i AND d.day >= %s AND d.day <= %s'
            . ' ORDER BY d.day DESC, ds.name ASC, d.data_source ASC',
            $routerId,
            $window['from'],
            $window['to'],
        );
        $out = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['ds_name'] ?? ''));
            $out[] = [
                'day' => self::day($row['day'] ?? null),
                'dataSource' => (int) $row['data_source'],
                'dsName' => $name !== '' ? $name : (string) ($row['ds_id'] ?? ('#' . (int) $row['data_source'])),
                'accepted' => (int) $row['accepted'],
                'delivered' => (int) $row['delivered'],
                'deadLetter' => (int) $row['dead_letter'],
            ];
        }
        return $out;
    }

    /**
     * Odmítnutí routeru po dnech, verdiktu a důvodu, nejnovější den první.
     *
     * @param array{from: string, to: string} $window
     * @return list<array{day: string, verdict: string, reason: string, count: int}>
     */
    public function routerRefusals(int $routerId, array $window): array
    {
        $rows = $this->db->fetchAll(
            'SELECT day, verdict, reason, count FROM ' . RouterReportStore::REFUSALS
            . ' WHERE router = %i AND day >= %s AND day <= %s'
            . ' ORDER BY day DESC, verdict ASC, reason ASC',
            $routerId,
            $window['from'],
            $window['to'],
        );
        return array_map(static fn (array $row): array => [
            'day' => self::day($row['day'] ?? null),
            'verdict' => trim((string) $row['verdict']),
            'reason' => (string) $row['reason'],
            'count' => (int) $row['count'],
        ], $rows);
    }

    /**
     * Příjem zdroje dat po dnech, součet ze všech routerů, nejnovější den první.
     *
     * @param array{from: string, to: string} $window
     * @return list<array{day: string, accepted: int, delivered: int, deadLetter: int}>
     */
    public function dataSourceDays(int $dataSourceId, array $window): array
    {
        $rows = $this->db->fetchAll(
            'SELECT day, SUM(accepted) AS accepted, SUM(delivered) AS delivered, SUM(dead_letter) AS dead_letter'
            . ' FROM ' . RouterReportStore::DAYS
            . ' WHERE data_source = %i AND day >= %s AND day <= %s'
            . ' GROUP BY day ORDER BY day DESC',
            $dataSourceId,
            $window['from'],
            $window['to'],
        );
        return array_map(static fn (array $row): array => [
            'day' => self::day($row['day'] ?? null),
            'accepted' => (int) $row['accepted'],
            'delivered' => (int) $row['delivered'],
            'deadLetter' => (int) $row['dead_letter'],
        ], $rows);
    }

    /** Sloupec date — Dibi vrací DateTime i řetězec. */
    private static function day(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        return substr((string) $value, 0, 10);
    }
}
