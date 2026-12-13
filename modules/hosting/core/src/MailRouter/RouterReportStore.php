<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\MailRouter;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyRegistry;
use Shipard\Module\Hosting\Core\AddressKeys\DataSourcesKeyOwner;

/**
 * Zápis reportu mail-routeru (#208 U16, U18, U19, docs/hosting.md §5.3a)
 * — **jediný zápis** do `hosting_core_mail_router_days`,
 * `hosting_core_mail_router_refusals` a snímku na řádku routeru. Vše
 * v jedné transakci:
 *
 *   1. klíče DS (`ds_id` nebo web-id) jedním dotazem do registru
 *      adresních klíčů (#191 D29); dva klíče téhož DS v jednom dni se
 *      sečtou, klíč jiného vlastníka (cizí evidence) se jen přeskočí,
 *      neznámý klíč se přeskočí a započte (do logu jde počet, nikdy
 *      klíče),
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
            if (!array_key_exists($row['key'], $keyMap)) {
                $unknown[$row['key']] = true;
                continue;
            }
            $dsId = $keyMap[$row['key']];
            if ($dsId === null) {
                // Klíč jiného vlastníka (cizí evidence) — známý, ale bez řádku DS.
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
     * Klíč z reportu → id řádku `hosting_core_data_sources` podle registru
     * adresních klíčů (#191 D29, `hosting_core_address_keys`). Jeden dotaz
     * na report. Klíč jiného vlastníka (doplněk cizí evidence, rezervované
     * jméno) je **známý** — vrací `null`: do denních počtů nejde a do
     * `unknownKeys` se nepočítá. Klíč, který registr nemá, je neznámý;
     * koš klíče uvolňuje, takže historie smazaného DS je od #191 neznámá
     * (docs/hosting.md §5.3a).
     *
     * @param list<string> $keys
     * @return array<string, int|null>
     */
    private function resolveKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT `key`, `owner`, `owner_id` FROM `' . AddressKeyRegistry::TABLE . '` WHERE `key` IN %in',
            $keys,
        );
        $wanted = array_fill_keys($keys, true);
        $map = [];
        foreach ($rows as $row) {
            $value = (string) $row['key'];
            // Shoda v MariaDB (ascii_bin) je přesná; pojistka pro jiný collation.
            if (!isset($wanted[$value]) || array_key_exists($value, $map)) {
                continue;
            }
            $map[$value] = (string) $row['owner'] === DataSourcesKeyOwner::ID ? (int) $row['owner_id'] : null;
        }
        return $map;
    }
}
