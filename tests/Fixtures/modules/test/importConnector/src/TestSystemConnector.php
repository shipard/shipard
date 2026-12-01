<?php

declare(strict_types=1);

namespace Shipard\Module\Test\ImportConnector;

use Shipard\Module\Imports\Core\Connector\AccountTurnover;
use Shipard\Module\Imports\Core\Connector\AccountTurnoverSource;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\SourceFiscalYear;
use Shipard\Module\Imports\Core\Connector\SourceStats;
use Shipard\Module\Imports\Core\Connector\SourceValue;
use Shipard\Module\Imports\Core\Connector\TransportOffer;
use Shipard\Module\Imports\Core\Connector\TransportOffering;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;

/**
 * Konektor syntetického druhu zdroje `testSystem` (#185 task U11) — jen pro
 * testy. Čte databázi z `tests/Fixtures/raw/converter.sql`: fiskální roky,
 * střediska, bankovní účty a doklady, které je používají, účty a deník.
 *
 * Mapy:
 * - `costCenters` — smí zakládat a „založit“ i navrhuje; je volitelná
 *   (dimenze, kterou jde v úvodním nastavení vypnout),
 * - `bankAccounts` — smí zakládat, ale nenavrhuje to (hodnota bez shody
 *   zůstane nezmapovaná),
 * - `accounts` — účty deníku; smí zakládat a „založit“ navrhuje. Je to mapa
 *   převodního můstku účtů ({@see AccountTurnoverSource}).
 *
 * Nabízí i přenosy snímku ({@see TransportOffering}, #185 D51).
 */
final class TestSystemConnector implements ImportConnector, AccountTurnoverSource, TransportOffering
{
    /** Profil baliče syntetické zdrojové databáze (`tests/Fixtures/raw/source.sql`). */
    public const PACKER_PROFILE = __DIR__ . '/../../../../raw/profile.json';

    /**
     * Zdroj umí snímek dodat bránou (profil baliče z fixtur) i testovacím
     * přenosem.
     */
    public function transports(): array
    {
        return [
            new TransportOffer('sshGateway', ['profile' => self::PACKER_PROFILE]),
            new TransportOffer(TestTransport::TYPE, ['label' => 'test']),
        ];
    }

    public const KIND = 'testSystem';
    public const MAP_COST_CENTERS = 'costCenters';
    public const MAP_BANK_ACCOUNTS = 'bankAccounts';
    public const MAP_ACCOUNTS = 'accounts';

    public function fiscalYears(RawSnapshotReader $raw): array
    {
        $rows = $raw->connection()->query(
            'SELECT y.[code], y.[name], y.[date_begin], y.[date_end],'
            . ' (SELECT COUNT(*) FROM [docs] d WHERE d.[doc_date] BETWEEN y.[date_begin] AND y.[date_end]) AS [docs_count]'
            . ' FROM [fiscal_years] y ORDER BY y.[date_begin]',
        )->fetchAll();

        $years = [];
        foreach ($rows as $row) {
            $years[] = new SourceFiscalYear(
                key: (string) $row['code'],
                name: (string) $row['name'],
                dateBegin: (string) self::date($row['date_begin']),
                dateEnd: (string) self::date($row['date_end']),
                docsCount: (int) $row['docs_count'],
            );
        }
        return $years;
    }

    public function maps(): array
    {
        return [
            new MapDefinition(
                id: self::MAP_COST_CENTERS,
                name: 'Cost centers',
                targetTable: 'economy_codebooks_cost_centers',
                names: ['cs' => 'Střediska', 'en' => 'Cost centers'],
                order: 10,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: true,
                optional: true,
            ),
            new MapDefinition(
                id: self::MAP_BANK_ACCOUNTS,
                name: 'Bank accounts',
                targetTable: 'economy_codebooks_bank_accounts',
                names: ['cs' => 'Bankovní účty', 'en' => 'Bank accounts'],
                order: 20,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: false,
            ),
            new MapDefinition(
                id: self::MAP_ACCOUNTS,
                name: 'Accounts',
                targetTable: 'economy_accounting_accounts',
                names: ['cs' => 'Účty', 'en' => 'Accounts'],
                order: 30,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: true,
            ),
        ];
    }

    public function accountsMapId(): string
    {
        return self::MAP_ACCOUNTS;
    }

    public function accountTurnovers(RawSnapshotReader $raw, string $dateFrom, string $dateTo): iterable
    {
        $rows = $raw->connection()->query(
            'SELECT a.[number], SUM(j.[debit]) AS [debit], SUM(j.[credit]) AS [credit], COUNT(*) AS [cnt]'
            . ' FROM [journal] j JOIN [accounts] a ON a.[id] = j.[account]'
            . ' WHERE j.[doc_date] BETWEEN %s AND %s'
            . ' GROUP BY a.[id], a.[number] ORDER BY a.[number]',
            $dateFrom,
            $dateTo,
        )->fetchAll();

        foreach ($rows as $row) {
            yield new AccountTurnover(
                key: (string) $row['number'],
                debit: (float) $row['debit'],
                credit: (float) $row['credit'],
                count: (int) $row['cnt'],
            );
        }
    }

    public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        if ($mapId === self::MAP_ACCOUNTS) {
            yield from $this->accountValues($raw, $period);
            return;
        }
        [$table, $docColumn] = match ($mapId) {
            self::MAP_COST_CENTERS => ['cost_centers', 'cost_center'],
            self::MAP_BANK_ACCOUNTS => ['bank_accounts', 'bank_account'],
            default => throw new \InvalidArgumentException("Unknown map '{$mapId}'"),
        };
        $from = $period->fromOrMin();
        $to = $period->to;

        $rows = $raw->connection()->query(
            'SELECT c.[code], c.[name],'
            . ' COUNT(d.[id]) AS [count_total],'
            . ' COALESCE(SUM(d.[doc_date] BETWEEN %s AND %s), 0) AS [count_period],'
            . ' SUM(IF(d.[doc_date] BETWEEN %s AND %s, d.[amount], NULL)) AS [amount_period],'
            . ' MIN(IF(d.[doc_date] BETWEEN %s AND %s, d.[doc_date], NULL)) AS [first_use],'
            . ' MAX(IF(d.[doc_date] BETWEEN %s AND %s, d.[doc_date], NULL)) AS [last_use],'
            . ' MAX(d.[doc_date]) AS [last_use_total]'
            . ' FROM %n c LEFT JOIN [docs] d ON d.%n = c.[id]'
            . ' GROUP BY c.[id], c.[code], c.[name] ORDER BY c.[code]',
            $from, $to, $from, $to, $from, $to, $from, $to,
            $table, $docColumn,
        )->fetchAll();

        foreach ($rows as $row) {
            $code = (string) $row['code'];
            $name = (string) $row['name'];
            yield new SourceValue(
                key: $code,
                label: $code . ' — ' . $name,
                stats: new SourceStats(
                    count: (int) $row['count_period'],
                    countTotal: (int) $row['count_total'],
                    amount: $row['amount_period'] === null ? null : (float) $row['amount_period'],
                    firstUse: self::date($row['first_use']),
                    lastUse: self::date($row['last_use']),
                    lastUseTotal: self::date($row['last_use_total']),
                ),
                sameCodeCandidate: $code,
                createValues: ['code' => $code, 'name' => $name],
            );
        }
    }

    /** @return iterable<SourceValue> účty se statistikou řádků deníku */
    private function accountValues(RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        $from = $period->fromOrMin();
        $to = $period->to;

        $rows = $raw->connection()->query(
            'SELECT a.[number], a.[name],'
            . ' COUNT(j.[id]) AS [count_total],'
            . ' COALESCE(SUM(j.[doc_date] BETWEEN %s AND %s), 0) AS [count_period],'
            . ' SUM(IF(j.[doc_date] BETWEEN %s AND %s, j.[debit] + j.[credit], NULL)) AS [amount_period],'
            . ' MIN(IF(j.[doc_date] BETWEEN %s AND %s, j.[doc_date], NULL)) AS [first_use],'
            . ' MAX(IF(j.[doc_date] BETWEEN %s AND %s, j.[doc_date], NULL)) AS [last_use],'
            . ' MAX(j.[doc_date]) AS [last_use_total]'
            . ' FROM [accounts] a LEFT JOIN [journal] j ON j.[account] = a.[id]'
            . ' GROUP BY a.[id], a.[number], a.[name] ORDER BY a.[number]',
            $from, $to, $from, $to, $from, $to, $from, $to,
        )->fetchAll();

        foreach ($rows as $row) {
            $number = (string) $row['number'];
            $name = (string) $row['name'];
            yield new SourceValue(
                key: $number,
                label: $number . ' — ' . $name,
                stats: new SourceStats(
                    count: (int) $row['count_period'],
                    countTotal: (int) $row['count_total'],
                    amount: $row['amount_period'] === null ? null : (float) $row['amount_period'],
                    firstUse: self::date($row['first_use']),
                    lastUse: self::date($row['last_use']),
                    lastUseTotal: self::date($row['last_use_total']),
                ),
                sameCodeCandidate: $number,
                createValues: ['number' => $number, 'name' => $name],
            );
        }
    }

    private static function date(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }
}
