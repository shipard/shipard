<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\NestedTransaction;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Zámek oblasti převodu (#185 D67, task U7): **Hotovo** a **Odemknout**.
 * Pravidla drží {@see AreaLockRules}, zapisuje {@see AreaStore}.
 *
 * Hotovo zamyká **rozhodnutí, ne převod** (D72): zamčená oblast nemění
 * způsob a položky její mapy jdou jen číst, Převést ji ale smí — aplikuje
 * jen zamrzlá rozhodnutí. Nový snímek jí smí přinést nové položky — oblast
 * zůstává hotová a přehled na ně upozorní.
 */
final class AreaLocks
{
    private readonly AreaStore $areas;
    private readonly RawRegistry $registry;

    public function __construct(private readonly DataSourceConnection $db, private readonly ConversionPlan $plan)
    {
        $this->areas = new AreaStore($db);
        $this->registry = new RawRegistry($db);
    }

    /**
     * Označí oblast Hotovo.
     *
     * @param PlanStatus $status stav plánu otevřeného zdroje převodu
     * @throws AreaRuleException oblast v plánu není, není připravená, je zamčená nebo její krok čeká
     */
    public function lock(PlanStatus $status, string $areaId, ?int $userId): void
    {
        $area = $status->area($areaId);
        $step = $status->stepOf($areaId);
        if ($area === null || $step === null) {
            throw new AreaRuleException(AreaRuleException::UNKNOWN_AREA, "The conversion plan has no area '{$areaId}'.", ['area' => $areaId]);
        }
        $rule = AreaLockRules::lockViolation($area, $step);
        if ($rule !== null) {
            throw new AreaRuleException($rule, "Area '{$areaId}' cannot be marked as done ({$rule}).", ['area' => $area->area->name]);
        }
        $this->areas->setLocked($areaId, true, $userId);
        // Hotová oblast už není „přibylá změnou rozsahu“ (#225 D14).
        $this->registry->dropScopeAdded($areaId);
    }

    /**
     * Smí se změnit první převáděný rok? Rok rozhoduje o položkách oblasti
     * s `decisions: "firstYear"` (etapa 3b) — dokud je zamčená, její
     * rozhodnutí se nemění, a změna roku by se s nimi rozešla.
     *
     * @throws AreaRuleException oblast, o které rok rozhoduje, je zamčená
     */
    public function guardFirstYearChange(): void
    {
        $area = $this->plan->firstYearArea();
        if ($area !== null && AreaStore::isLocked($this->areas->row($area->id))) {
            throw new AreaRuleException(
                AreaRuleException::FIRST_YEAR_LOCKED,
                "The first converted year cannot be changed while area '{$area->id}' is locked.",
                ['area' => $area->name],
            );
        }
    }

    /**
     * Odemkne oblast. Zamčené oblasti navazujících kroků odemčení brání —
     * s `$withDependents` se odemknou s ní (#225 D14): v jedné transakci
     * a od konce plánu, takže pravidlo „odemyká se odzadu“ platí v každém
     * okamžiku. Rozhodnutí ani data se nemění.
     *
     * @return list<PlanArea> oblasti navazujících kroků odemčené s oblastí, v pořadí plánu
     * @throws AreaRuleException oblast v plánu není, není zamčená, nebo je
     *         zamčená oblast navazujícího kroku a odemknout se má jen oblast sama
     */
    public function unlock(string $areaId, ?int $userId, bool $withDependents = false): array
    {
        $area = $this->plan->area($areaId)
            ?? throw new AreaRuleException(AreaRuleException::UNKNOWN_AREA, "The conversion plan has no area '{$areaId}'.", ['area' => $areaId]);
        $rows = $this->areas->rows();
        if (!AreaStore::isLocked($rows[$areaId] ?? null)) {
            throw new AreaRuleException(AreaRuleException::NOT_LOCKED, "Area '{$areaId}' is not locked.", ['area' => $area->name]);
        }
        $blockers = $this->blockers($areaId, $rows);
        if ($blockers !== [] && !$withDependents) {
            $names = implode(', ', array_map(static fn (PlanArea $blocker): string => $blocker->name, $blockers));
            throw new AreaRuleException(
                AreaRuleException::DEPENDENT_LOCKED,
                "Area '{$areaId}' cannot be unlocked while the areas of the following steps are locked: {$names}.",
                ['area' => $area->name, 'areas' => $names],
            );
        }
        NestedTransaction::run($this->db->getDibiConnection(), function () use ($areaId, $blockers, $userId): void {
            foreach (array_reverse($blockers) as $blocker) {
                $this->areas->setLocked($blocker->id, false, $userId);
            }
            $this->areas->setLocked($areaId, false, $userId);
        });
        return $blockers;
    }

    /**
     * Zamčené oblasti navazujících kroků, které odemčení brání.
     *
     * @param array<string, array<string, mixed>>|null $rows řádky evidence, když je volající už má
     * @return list<PlanArea>
     */
    public function blockers(string $areaId, ?array $rows = null): array
    {
        $locked = [];
        foreach ($rows ?? $this->areas->rows() as $id => $row) {
            if (AreaStore::isLocked($row)) {
                $locked[] = (string) $id;
            }
        }
        return AreaLockRules::unlockBlockers($this->plan, $areaId, $locked);
    }
}
