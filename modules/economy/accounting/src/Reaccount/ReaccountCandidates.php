<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting\Reaccount;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Kandidáti hromadného přeúčtování (#197 U23): doklady V pořádku
 * s účetním datem v období, typem a řadou podle filtru. Se syntetikou jen
 * doklady, jejichž deník má řádek na účtu syntetiky, s pravidlem té
 * syntetiky, nebo na cílovém účtu pravidla té syntetiky — pravidla
 * v jakémkoli stavu, takže výběr zachytí i doklad, který z pravidla
 * odchází (pravidlo 315 → 311 po archivaci).
 */
class ReaccountCandidates
{
    public const int DOC_STATE_OK = 40;

    public function __construct(private readonly DataSourceConnection $db)
    {
    }

    /** @return list<int> id dokladů vzestupně podle účetního data */
    public function ids(ReaccountFilter $filter): array
    {
        if ($filter->emptyPeriod()) {
            return [];
        }
        [$where, $params] = $this->where($filter);
        $ids = [];
        foreach ($this->db->fetchAll(
            'SELECT h.`id` FROM `docs_core_heads` h WHERE ' . $where . ' ORDER BY h.`accounting_date`, h.`id`',
            ...$params,
        ) as $row) {
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }

    public function count(ReaccountFilter $filter): int
    {
        if ($filter->emptyPeriod()) {
            return 0;
        }
        [$where, $params] = $this->where($filter);
        return (int) $this->db->fetchSingle('SELECT COUNT(*) FROM `docs_core_heads` h WHERE ' . $where, ...$params);
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function where(ReaccountFilter $filter): array
    {
        $conditions = ['h.`docState` = %i'];
        $params = [self::DOC_STATE_OK];
        if ($filter->from !== null) {
            $conditions[] = 'h.`accounting_date` >= %d';
            $params[] = $filter->from;
        }
        if ($filter->to !== null) {
            $conditions[] = 'h.`accounting_date` <= %d';
            $params[] = $filter->to;
        }
        if ($filter->docTypes !== []) {
            $conditions[] = 'h.`doc_type` IN %in';
            $params[] = $filter->docTypes;
        }
        if ($filter->series !== []) {
            $conditions[] = 'h.`number_series` IN %in';
            $params[] = $filter->series;
        }
        if ($filter->synthetic !== null) {
            [$ruleIds, $targets] = $this->syntheticRules($filter->synthetic);
            $journal = ['j.`account_number` LIKE %like~'];
            $params[] = $filter->synthetic;
            if ($ruleIds !== []) {
                $journal[] = 'j.`account_rule` IN %in';
                $params[] = $ruleIds;
            }
            if ($targets !== []) {
                $journal[] = 'j.`account_number` IN %in';
                $params[] = $targets;
            }
            $conditions[] = 'EXISTS (SELECT 1 FROM `economy_accounting_journal` j'
                . ' WHERE j.`doc_head` = h.`id` AND (' . implode(' OR ', $journal) . '))';
        }
        return [implode(' AND ', $conditions), $params];
    }

    /**
     * Pravidla syntetiky v jakémkoli stavu a čísla jejich cílových účtů.
     *
     * @return array{0: list<int>, 1: list<string>}
     */
    protected function syntheticRules(string $synthetic): array
    {
        $ruleIds = [];
        $targets = [];
        foreach ($this->db->fetchAll(
            'SELECT r.`id`, a.`number` FROM `economy_accounting_rules` r'
            . ' LEFT JOIN `economy_accounting_accounts` a ON a.`id` = r.`account`'
            . ' WHERE r.`synthetic` = %s',
            $synthetic,
        ) as $row) {
            $ruleIds[] = (int) $row['id'];
            $number = trim((string) ($row['number'] ?? ''));
            if ($number !== '') {
                $targets[$number] = $number;
            }
        }
        return [$ruleIds, array_values($targets)];
    }
}
