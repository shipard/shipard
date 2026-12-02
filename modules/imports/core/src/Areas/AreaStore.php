<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Database\DataSourceConnection;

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

    public function setMode(string $areaId, AreaMode $mode, ?int $userId): void
    {
        $now = new \DateTimeImmutable();
        $this->update($areaId, ['mode' => $mode->value, 'mode_by' => $userId, 'mode_at' => $now]);
    }

    public function setLocked(string $areaId, bool $locked, ?int $userId): void
    {
        $this->update($areaId, [
            'locked' => $locked ? 1 : 0,
            'locked_by' => $locked ? $userId : null,
            'locked_at' => $locked ? new \DateTimeImmutable() : null,
        ]);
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
