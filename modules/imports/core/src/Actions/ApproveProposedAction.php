<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Maps\EntryProposer;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Akce **Schválit návrhy** (#225 D11) — schválí všechny nabízené návrhy
 * bez ohledu na druh: na **oblasti**, na **mapě**, nebo na **zdroji
 * převodu** napříč jeho mapami. Tatáž třída je deklarovaná nad třemi
 * tabulkami; rozsah říká tabulka záznamu.
 *
 * Schvaluje přesně záložku „S návrhem“ agendy Položky map: položky ve
 * snímku s návrhem, které se nabízejí (`need > 0`). Popisek nese počet
 * a potvrzení rozepíše, co se stane, po druzích návrhu — na zdroji po
 * mapách — a za rozpis větu o závislých záznamech, které se schválením
 * návrhů „zmapovat“ nepřevedou (#225 D20, vlastnost oblasti
 * `warnLostChildren`). Kdo chce schválit jen část, má akce podle druhu
 * návrhu ({@see ApproveProposalsAction}).
 *
 * Mapa, jejíž položky jdou jen číst (zamčená oblast, rozhodnutí odvozená
 * plánem), se neschvaluje; na zdroji ani mapa s politikou `skip`. Na
 * oblasti se akce nabízí, jen když oblast návrhy nabízí
 * ({@see \Shipard\Module\Imports\Core\Areas\AreaStatus::proposalsToApprove()})
 * — oblast, jejíž výchozí data ještě nejsou doplněná, má první Převést.
 */
class ApproveProposedAction extends PlanActionBase
{
    use ApprovesEntries;

    /** Pořadí druhů návrhu v potvrzení: nejdřív co se zmapuje, pak založí, nakonec co se nepřevádí. */
    private const array KIND_ORDER = ['sameCode', 'samePrefix', 'filledIn', 'sameType', 'create', 'unused'];

    /** @var array<string, list<array{map: array<string, mixed>, label: string, counts: array<string, int>}>> */
    private array $scopeMemo = [];

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->total($table, $record, $context) > 0;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $scope = $this->scope($table, $record, $context);
        $lines = [];
        foreach ($scope as ['map' => $map, 'label' => $label, 'counts' => $counts]) {
            $breakdown = $this->breakdown($map, $counts, $context);
            // Na zdroji se nejdřív vyjmenují mapy — každá na svém řádku.
            $lines[] = $table === RawRegistry::SOURCES
                ? self::text($context, 'approveProposed.map', '{map} ({count}) — {kinds}', [
                    'map' => $label,
                    'count' => self::number(array_sum($counts), $context),
                    'kinds' => $breakdown,
                ])
                : $breakdown;
        }
        // Co schválením „zmapovat“ zanikne (#225 D20) — za rozpis, po oblastech.
        foreach ($scope as ['map' => $map]) {
            $lost = $this->lostChildren($map, $context);
            if ($lost !== null) {
                $lines[] = $lost;
            }
        }
        return new RecordActionDescriptor(
            self::text($context, 'approveProposed.label', 'Approve proposals ({count})', [
                'count' => self::number($this->total($table, $record, $context), $context),
            ]),
            confirm: implode("\n", $lines),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $store = $this->store($context);
        $scope = $this->scope($table, $record, $context);
        $groups = [];
        foreach ($scope as ['map' => $map, 'label' => $label]) {
            $groups[] = [
                'map' => $map,
                'entries' => $store->proposedBy((int) $map['id'], null),
                'prefix' => count($scope) > 1 ? $label . ' / ' : '',
            ];
        }
        return $this->approveGroups($groups, $context);
    }

    /** @param array<string, mixed> $record */
    private function total(string $table, array $record, RecordActionContext $context): int
    {
        return array_sum(array_map(
            static fn (array $item): int => array_sum($item['counts']),
            $this->scope($table, $record, $context),
        ));
    }

    /**
     * Mapy, jejichž návrhy akce schválí, s počty po druzích návrhu — jen
     * mapy, které nějaký nabízený návrh mají.
     *
     * @param array<string, mixed> $record řádek oblasti, mapy, nebo zdroje převodu
     * @return list<array{map: array<string, mixed>, label: string, counts: array<string, int>}>
     */
    private function scope(string $table, array $record, RecordActionContext $context): array
    {
        return $this->scopeMemo[$table . ':' . (int) ($record['id'] ?? 0)] ??= match ($table) {
            AreaStore::TABLE => $this->areaScope($record, $context),
            MapStore::MAPS => $this->mapsScope([$record], $context),
            RawRegistry::SOURCES => $this->mapsScope(
                array_values(array_filter(
                    $this->store($context)->mapsOf((int) ($record['id'] ?? 0)),
                    static fn (array $map): bool => (string) $map['policy'] !== MapPolicy::Skip->value,
                )),
                $context,
            ),
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $record řádek evidence oblasti
     * @return list<array{map: array<string, mixed>, label: string, counts: array<string, int>}>
     */
    private function areaScope(array $record, RecordActionContext $context): array
    {
        $area = $this->areaOf($record, $context)['area'] ?? null;
        if ($area === null || $area->map === null || $area->proposalsToApprove() === 0) {
            return [];
        }
        return [['map' => $area->map, 'label' => $area->area->name, 'counts' => array_filter($area->counts->offeredProposed ?? [])]];
    }

    /**
     * @param list<array<string, mixed>> $maps řádky map jednoho zdroje
     * @return list<array{map: array<string, mixed>, label: string, counts: array<string, int>}>
     */
    private function mapsScope(array $maps, RecordActionContext $context): array
    {
        if ($maps === []) {
            return [];
        }
        $store = $this->store($context);
        $sourceId = (int) $maps[0]['source'];
        $counts = $store->entryCounts($sourceId);
        $locked = $store->readOnlyMaps($this->plan($context), $sourceId);
        $sourceKind = null;
        $scope = [];
        foreach ($maps as $map) {
            $mapId = (int) $map['id'];
            $offered = array_filter(($counts[$mapId] ?? null)?->offeredProposed ?? []);
            // Mapa s položkami jen ke čtení se neschvaluje.
            if (isset($locked[$mapId]) || $offered === []) {
                continue;
            }
            $sourceKind ??= (string) $store->sourceKindOf($mapId);
            $mapKey = (string) $map['map_id'];
            $scope[] = [
                'map' => $map,
                'label' => $this->connectors($context)->map($sourceKind, $mapKey)?->nameIn($context->language) ?? $mapKey,
                'counts' => $offered,
            ];
        }
        return $scope;
    }

    /**
     * Co se schválením stane, po druzích návrhu: „Založit: 730. Nepřevádět,
     * protože se od roku 2026 nepoužily: 2 261.“
     *
     * @param array<string, mixed> $map řádek mapy (rok, od kterého se měří použití)
     * @param array<string, int> $counts druh návrhu → počet
     */
    private function breakdown(array $map, array $counts, RecordActionContext $context): string
    {
        $ordered = [];
        foreach (self::KIND_ORDER as $kind) {
            if (isset($counts[$kind])) {
                $ordered[$kind] = $counts[$kind];
            }
        }
        $ordered += $counts;

        $from = $map['period_from'] ?? null;
        $year = $from instanceof \DateTimeInterface ? $from->format('Y') : substr((string) $from, 0, 4);
        $sentences = [];
        foreach ($ordered as $kind => $count) {
            $params = ['count' => self::number($count, $context)];
            $sentences[] = match ($kind) {
                EntryProposer::SameCode->value => self::text($context, 'approveProposed.sameCode', 'Map to the record with the same code: {count}.', $params),
                EntryProposer::SameType->value => self::text($context, 'approveProposed.sameType', 'To the only default record of the same type: {count}.', $params),
                EntryProposer::SamePrefix->value => self::text($context, 'approveProposed.samePrefix', 'To the only account under the same synthetic account: {count}.', $params),
                EntryProposer::FilledIn->value => self::text($context, 'approveProposed.filledIn', 'To the value filled in at the items: {count}.', $params),
                EntryProposer::Create->value => self::text($context, 'approveProposed.create', 'Create: {count}.', $params),
                EntryProposer::Unused->value => $year === ''
                    ? self::text($context, 'approveProposed.unused', 'Do not convert, because they were not used: {count}.', $params)
                    : self::text($context, 'approveProposed.unusedSince', 'Do not convert, because they were not used since {year}: {count}.', $params + ['year' => $year]),
                default => self::text($context, 'approveProposed.other', 'As proposed: {count}.', $params),
            };
        }
        return implode(' ', $sentences);
    }

    /**
     * Věta o závislých záznamech, které se schválením návrhů „zmapovat“
     * nepřevedou (#225 D20) — pravidla účtování druhu položek. Větu nese
     * plán oblasti ({@see \Shipard\Module\Imports\Core\Areas\LostChildrenWarning});
     * ve způsobu „ze zdroje“ se neříká — tam se hodnoty zakládají i se
     * závislými záznamy.
     *
     * @param array<string, mixed> $map řádek mapy
     */
    private function lostChildren(array $map, RecordActionContext $context): ?string
    {
        $area = $this->plan($context)->area((string) ($map['area'] ?? ''));
        $warning = $area?->warnLostChildren;
        if ($area === null || $warning === null || (new AreaStore($context->db))->mode($area->id) === AreaMode::Source) {
            return null;
        }
        return $warning->sentence(
            $this->store($context)->proposedMapsWithChildren((int) $map['id']),
            self::text($context, 'scope.mode.source', 'From the old system'),
            self::text($context, 'scope.label', 'What to convert'),
            $context->language,
        );
    }

    /** Počet s oddělovačem tisíců — jako v řádku oblasti. */
    private static function number(int $value, RecordActionContext $context): string
    {
        return number_format($value, 0, ',', ' ');
    }
}
