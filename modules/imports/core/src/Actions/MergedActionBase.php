<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\MergedGroup;
use Shipard\Module\Imports\Core\Maps\MergedTargets;

/**
 * Společný základ akcí nad skupinou položek mapy, které míří na jeden cíl
 * (#225 D13): akce záznamu **položky** platí pro celou její skupinu. Tak
 * je nabízí upozornění nad seznamem Položky map (akce první položky
 * skupiny) i detail kterékoli položky skupiny.
 *
 * Skupinu říká jen {@see MergedTargets}; akce se nabízejí u oblasti
 * s `warnMerge`, jejíž položky jde měnit, a jen dokud se na skupinu
 * upozorňuje.
 */
abstract class MergedActionBase extends ImportActionBase
{
    /** @var array<int, array{map: array<string, mixed>, group: MergedGroup}|null> položka → skupina (jedno čtení na vykreslení) */
    private array $groupMemo = [];

    /**
     * @param array<string, mixed> $record řádek položky mapy
     * @return array{map: array<string, mixed>, group: MergedGroup}|null
     */
    protected function groupOf(array $record, RecordActionContext $context): ?array
    {
        $entryId = (int) ($record['id'] ?? 0);
        if (array_key_exists($entryId, $this->groupMemo)) {
            return $this->groupMemo[$entryId];
        }
        return $this->groupMemo[$entryId] = $this->readGroup($record, $context);
    }

    /**
     * @param array<string, mixed> $record
     * @return array{map: array<string, mixed>, group: MergedGroup}|null
     */
    private function readGroup(array $record, RecordActionContext $context): ?array
    {
        // Do skupiny patří jen položka ve snímku zmapovaná na cíl — ostatní se na skupiny neptají.
        if ((int) ($record['present'] ?? 0) !== 1
            || (string) ($record['action'] ?? '') !== EntryAction::Map->value
            || trim((string) ($record['target_ref'] ?? '')) === ''
        ) {
            return null;
        }
        $mapId = (int) ($record['map'] ?? 0);
        $map = $this->store($context)->map($mapId);
        $area = $map === null ? null : $this->plan($context)->area((string) ($map['area'] ?? ''));
        if ($map === null || $area?->warnMerge === null || $this->mapLocked($mapId, $context)) {
            return null;
        }
        $group = (new MergedTargets($context->db))->groupOf($map, (int) ($record['id'] ?? 0));
        return $group === null ? null : ['map' => $map, 'group' => $group];
    }

    /**
     * Společný cíl skupiny ve větě — klíč a název záznamu ({@see MergedTargets::targetTexts()}).
     *
     * @param array<string, mixed> $map
     */
    protected function targetLabel(array $map, MergedGroup $group, RecordActionContext $context): string
    {
        return MergedTargets::targetTexts($this->targets($context), (string) $map['target_table'], [$group->targetRef], $context->language)[$group->targetRef];
    }
}
