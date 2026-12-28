<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Connector\AreaModeProposal;

/**
 * Evidence oblastí převodu (#185 D67, task U3) — **jediný zápis** tabulky
 * `imports_core_areas`. Pravidla (kdy jde změnit způsob, zamknout,
 * odemknout) tu nejsou: drží je {@see AreaModes} a zámky oblastí.
 *
 * Čtení bere chybějící řádek jako nerozhodnutou, nezamčenou oblast — zdroj
 * dat před `ds-upgrade` s provisionerem tak nic nerozbije.
 */
final class AreaStore
{
    public const TABLE = 'imports_core_areas';

    public function __construct(private readonly DataSourceConnection $db)
    {
    }

    /** @return array<string, array<string, mixed>> id oblasti → řádek */
    public function rows(): array
    {
        $rows = [];
        foreach ($this->db->fetchAll('SELECT * FROM [' . self::TABLE . '] ORDER BY [id]') as $row) {
            $rows[(string) $row['area']] = $row;
        }
        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function row(string $areaId): ?array
    {
        return $this->db->fetchRow('SELECT * FROM [' . self::TABLE . '] WHERE [area] = %s', $areaId);
    }

    public function mode(string $areaId): AreaMode
    {
        return self::modeOf($this->row($areaId));
    }

    /** @param array<string, mixed>|null $row */
    public static function modeOf(?array $row): AreaMode
    {
        return AreaMode::tryFrom((string) ($row['mode'] ?? '')) ?? AreaMode::Undecided;
    }

    /** @param array<string, mixed>|null $row */
    public static function isLocked(?array $row): bool
    {
        return !empty($row['locked']);
    }

    /**
     * Způsoby oblastí z řádků evidence — podklad pravidla, kdy jde oblast
     * nepřevádět ({@see Scope\ScopeResolver::neededBy()}).
     *
     * @param array<string, array<string, mixed>> $rows řádky z {@see rows()}
     * @return array<string, AreaMode> id oblasti → způsob
     */
    public static function modesOf(array $rows): array
    {
        return array_map(self::modeOf(...), $rows);
    }

    /**
     * Doplní řádky oblastí plánu, které v evidenci chybí — se způsobem
     * `undecided`. Řádky oblastí mimo plán nechává být.
     *
     * @return array{created: int, existing: int}
     */
    public function ensure(ConversionPlan $plan): array
    {
        $known = $this->rows();
        $created = 0;
        foreach ($plan->areas() as $area) {
            if (!isset($known[$area->id])) {
                $this->insert($area->id);
                $created++;
            }
        }
        return ['created' => $created, 'existing' => count($plan->areas()) - $created];
    }

    /**
     * Nálezy posledního běhu Převést uložené u oblasti — to, co plán
     * převodu nezná: zápis, který selhal, a řádek, který se po zápisu
     * stále liší ({@see setConvertFindings()}).
     *
     * @param array<string, mixed>|null $row
     * @return list<array{kind: string, sourceKey: string, label: string, message: string}>
     */
    public static function convertFindingsOf(?array $row): array
    {
        $stored = $row['convert_findings'] ?? null;
        $stored = is_string($stored) ? json_decode($stored, true) : $stored;
        $findings = [];
        foreach (is_array($stored) ? $stored : [] as $finding) {
            if (is_array($finding) && is_string($finding['kind'] ?? null)) {
                $findings[] = [
                    'kind' => $finding['kind'],
                    'sourceKey' => (string) ($finding['sourceKey'] ?? ''),
                    'label' => (string) ($finding['label'] ?? ''),
                    'message' => (string) ($finding['message'] ?? ''),
                ];
            }
        }
        return $findings;
    }

    /**
     * Způsob, který pro oblast navrhuje zdroj (D82) — `null` = nic.
     *
     * @param array<string, mixed>|null $row
     */
    public static function proposedModeOf(?array $row): ?AreaMode
    {
        $mode = AreaMode::tryFrom((string) ($row['proposed_mode'] ?? ''));
        return in_array($mode, [AreaMode::Source, AreaMode::Skip], true) ? $mode : null;
    }

    /** @param array<string, mixed>|null $row */
    public static function proposedReasonOf(?array $row): string
    {
        return self::proposedModeOf($row) === null ? '' : (string) ($row['proposed_reason'] ?? '');
    }

    /**
     * Zapíše návrhy způsobu od konektoru (D82): navržené oblasti dostanou
     * způsob a důvod, všem ostatním se návrh vymaže — prázdný seznam tak
     * vymaže vše. Zapisuje jen řádky, které se mění; způsob oblasti nemění.
     *
     * @param list<AreaModeProposal> $proposals návrhy, které prošly `AreaModeSourceRules`
     * @param list<string>|null $areaIds jen tyto oblasti — plán zdroje dat;
     *        řádek oblasti mimo něj (krok vypnutého modulu) si návrh nechává,
     *        jak byl (D125). `null` = všechny řádky
     */
    public function setModeProposals(array $proposals, ?array $areaIds = null): void
    {
        $wanted = [];
        foreach ($proposals as $proposal) {
            $wanted[$proposal->area] = ['proposed_mode' => $proposal->mode->value, 'proposed_reason' => $proposal->reason];
        }
        $rows = $this->rows();
        foreach (array_unique([...array_keys($rows), ...array_keys($wanted)]) as $areaId) {
            $areaId = (string) $areaId;
            if ($areaIds !== null && !in_array($areaId, $areaIds, true)) {
                continue;
            }
            $row = $rows[$areaId] ?? null;
            $values = $wanted[$areaId] ?? ['proposed_mode' => null, 'proposed_reason' => null];
            $stored = ['proposed_mode' => $row['proposed_mode'] ?? null, 'proposed_reason' => $row['proposed_reason'] ?? null];
            if ($values !== $stored) {
                $this->update($areaId, $values);
            }
        }
    }

    /** Změna způsobu zahodí i nálezy posledního běhu Převést — patřily k jinému způsobu. */
    public function setMode(string $areaId, AreaMode $mode, ?int $userId): void
    {
        $now = new \DateTimeImmutable();
        $this->update($areaId, ['mode' => $mode->value, 'mode_by' => $userId, 'mode_at' => $now, 'convert_findings' => null]);
    }

    /**
     * Zapíše nálezy posledního běhu Převést; prázdný seznam je vymaže.
     * Beze změny nic nezapisuje.
     *
     * @param list<AreaConvertFinding> $findings
     */
    public function setConvertFindings(string $areaId, array $findings): void
    {
        $values = array_map(static fn (AreaConvertFinding $finding): array => $finding->toArray(), $findings);
        if ($values === self::convertFindingsOf($this->row($areaId))) {
            return;
        }
        $this->update($areaId, [
            'convert_findings' => $values === []
                ? null
                : json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
    }

    public function setLocked(string $areaId, bool $locked, ?int $userId): void
    {
        $this->update($areaId, [
            'locked' => $locked ? 1 : 0,
            'locked_by' => $locked ? $userId : null,
            'locked_at' => $locked ? new \DateTimeImmutable() : null,
        ]);
    }

    /**
     * Co by Začít od začátku zahodilo (#196 D148): oblasti se zvoleným
     * způsobem a oblasti označené Hotovo.
     *
     * @return array{decided: int, locked: int}
     */
    public function discardCounts(): array
    {
        $row = $this->db->fetchRow(
            'SELECT SUM(CASE WHEN [mode] <> %s THEN 1 ELSE 0 END) AS [decided], SUM(CASE WHEN [locked] = 1 THEN 1 ELSE 0 END) AS [locked]'
            . ' FROM [' . self::TABLE . ']',
            AreaMode::Undecided->value,
        );
        return ['decided' => (int) ($row['decided'] ?? 0), 'locked' => (int) ($row['locked'] ?? 0)];
    }

    /**
     * Všechny oblasti zpět na začátek (#196 D148, jen
     * {@see ConversionDiscard}): nerozhodnuto, bez návrhu způsobu,
     * odemčené, bez času převodu a nálezů. Řádky zůstávají — plán je
     * nezakládá znovu. Všechny řádky: zdroj dat má nejvýš jeden otevřený
     * zdroj převodu (D75).
     *
     * @return int počet řádků
     */
    public function resetAll(): int
    {
        $this->db->updateWhere(self::TABLE, [
            'mode' => AreaMode::Undecided->value,
            'proposed_mode' => null,
            'proposed_reason' => null,
            'mode_by' => null,
            'mode_at' => null,
            'locked' => 0,
            'locked_by' => null,
            'locked_at' => null,
            'converted_at' => null,
            'convert_findings' => null,
            'updated' => new \DateTimeImmutable(),
        ], '[id] > %i', 0);
        return $this->db->getAffectedRows();
    }

    /** Čas posledního potvrzeného Převést. */
    public function markConverted(string $areaId): void
    {
        $this->update($areaId, ['converted_at' => new \DateTimeImmutable()]);
    }

    /** @param array<string, mixed> $values */
    private function update(string $areaId, array $values): void
    {
        if ($this->row($areaId) === null) {
            $this->insert($areaId);
        }
        $this->db->updateWhere(self::TABLE, $values + ['updated' => new \DateTimeImmutable()], '[area] = %s', $areaId);
    }

    private function insert(string $areaId): void
    {
        $now = new \DateTimeImmutable();
        $this->db->insertRow(self::TABLE, [
            'area' => $areaId,
            'mode' => AreaMode::Undecided->value,
            'locked' => 0,
            'created' => $now,
            'updated' => $now,
        ]);
    }
}
