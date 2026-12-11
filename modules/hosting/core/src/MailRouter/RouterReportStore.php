<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\MailRouter;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;

/**
 * Zápis reportu mail-routeru (#208 U16, U18, U19, docs/hosting.md §5.3a)
 * — **jediný zápis** do `hosting_core_mail_router_days`,
 * `hosting_core_mail_router_refusals` a snímku na řádku routeru. Vše
 * v jedné transakci:
 *
 *   1. klíče DS (`ds_id` nebo web-id) jedním dotazem na řádky
 *      `hosting_core_data_sources` bez ohledu na stav; dva klíče téhož DS
 *      v jednom dni se sečtou, neznámý klíč se přeskočí a jen započte
 *      (do logu jde počet, nikdy klíče),
 *   2. `last_report_at` = čas hostingu, `last_report` = snímek,
 *   3. dny okna routeru se smažou a vloží znovu (řádek s nulami ne) —
 *      opakovaný report je idempotentní, den, který z reportu zmizel, má
 *      nuly, dny mimo okno se nemění,
 *   4. řádky routeru starší než 90 dní (podle `day`, vůči dnešku UTC
 *      hostingu) se smažou.
 */
final class RouterReportStore
{
    public const string ROUTERS = 'hosting_core_mail_routers';
    public const string DAYS = 'hosting_core_mail_router_days';
    public const string REFUSALS = 'hosting_core_mail_router_refusals';

    /** Jak dlouho se denní počty drží (D10). */
    public const int RETENTION_DAYS = 90;

    public function __construct(private readonly DataSourceConnection $db) {}

    public function save(int $routerId, RouterReport $report, \DateTimeImmutable $now): RouterReportSaved
    {
        $this->db->begin();
        try {
            $saved = $this->write($routerId, $report, $now);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        if ($saved->unknownKeys > 0) {
            ErrorLogger::warn('hosting mail report: neznámé klíče zdrojů dat přeskočeny', [
                'router' => $routerId,
                'unknownKeys' => $saved->unknownKeys,
            ]);
        }
        return $saved;
    }

    private function write(int $routerId, RouterReport $report, \DateTimeImmutable $now): RouterReportSaved
    {
        $keyMap = $this->resolveKeys($report->dataSourceKeys());

        $days = [];
        $unknown = [];
        foreach ($report->dataSources as $row) {
            $dsId = $keyMap[$row['key']] ?? null;
            if ($dsId === null) {
                $unknown[$row['key']] = true;
                continue;
            }
            $k = $dsId . "\0" . $row['day'];
            $days[$k] ??= ['data_source' => $dsId, 'day' => $row['day'], 'accepted' => 0, 'delivered' => 0, 'dead_letter' => 0];
            $days[$k]['accepted'] += $row['accepted'];
            $days[$k]['delivered'] += $row['delivered'];
            $days[$k]['dead_letter'] += $row['deadLetter'];
        }

        $this->db->updateWhere(self::ROUTERS, [
            'last_report_at' => $now->format('Y-m-d H:i:s'),
            'last_report' => json_encode($report->snapshot(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ], 'id = %i', $routerId);

        $this->db->deleteWhere(
            self::DAYS,
            'router = %i AND day >= %s AND day <= %s',
            $routerId,
            $report->windowFrom,
            $report->windowTo,
        );
        $this->db->deleteWhere(
            self::REFUSALS,
            'router = %i AND day >= %s AND day <= %s',
            $routerId,
            $report->windowFrom,
            $report->windowTo,
        );

        $dayRows = 0;
        foreach ($days as $row) {
            if ($row['accepted'] === 0 && $row['delivered'] === 0 && $row['dead_letter'] === 0) {
                continue;
            }
            $this->db->insertRow(self::DAYS, ['router' => $routerId] + $row);
            $dayRows++;
        }

        $refusalRows = 0;
        foreach ($report->refusals as $row) {
            if ($row['count'] === 0) {
                continue;
            }
            $this->db->insertRow(self::REFUSALS, [
                'router' => $routerId,
                'day' => $row['day'],
                'verdict' => $row['verdict'],
                'reason' => $row['reason'],
                'count' => $row['count'],
            ]);
            $refusalRows++;
        }

        $cutoff = $now->setTimezone(new \DateTimeZone('UTC'))
            ->modify('-' . self::RETENTION_DAYS . ' days')
            ->format('Y-m-d');
        $this->db->deleteWhere(self::DAYS, 'router = %i AND day < %s', $routerId, $cutoff);
        $this->db->deleteWhere(self::REFUSALS, 'router = %i AND day < %s', $routerId, $cutoff);

        return new RouterReportSaved($dayRows, $refusalRows, count($unknown));
    }

    /**
     * Klíč z reportu → id řádku `hosting_core_data_sources` (podle `ds_id`
     * i `web_id`, bez ohledu na `docState` a `lifecycle` — historie
     * smazaného DS se počítá dál). Jeden dotaz na report.
     *
     * @param list<string> $keys
     * @return array<string, int>
     */
    private function resolveKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT id, ds_id, web_id FROM hosting_core_data_sources WHERE ds_id IN %in OR web_id IN %in ORDER BY id ASC',
            $keys,
            $keys,
        );
        $wanted = array_fill_keys($keys, true);
        $map = [];
        foreach ($rows as $row) {
            foreach (['ds_id', 'web_id'] as $column) {
                $value = (string) ($row[$column] ?? '');
                // Shoda v MariaDB nerozlišuje velikost písmen — klíč bere jen přesnou.
                if ($value !== '' && isset($wanted[$value])) {
                    $map[$value] ??= (int) $row['id'];
                }
            }
        }
        return $map;
    }
}
