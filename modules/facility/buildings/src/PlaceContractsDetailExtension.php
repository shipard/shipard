<?php

declare(strict_types=1);

namespace Shipard\Module\Facility\Buildings;

use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\I18n\CatalogText;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Viewer\DetailExtension;
use Shipard\Module\Base\Places\PlaceTree;

/**
 * Smlouvy v detailu místa (`detailExtensions` nad `base_places_places`,
 * #174 D42, D43).
 *
 * **Štítek hlavičky** — obsazenost místa samotného, stejný jako v řádku
 * stromu a seznamu ({@see OccupancyLabel}); volné místo ho nemá.
 *
 * **Záložka Smlouvy** — smlouvy, které mají místo nebo některé jeho
 * podřízené místo (u budovy smlouvy celého podstromu), ve všech stavech
 * kromě Smazaná. Bez smlouvy v podstromu záložka není. Sloupce: číslo,
 * název, nájemce, místo (jen u místa s podřízenými — která místa podstromu
 * smlouva má), platnost a stav; číslo i název jsou odkaz, který smlouvu
 * otevře (koncept číslo nemá). Pořadí:
 *
 *   1. platné dnes (V pořádku / V opravě, dnešek v platnosti),
 *   2. budoucí (V pořádku / V opravě, zahájení po dnešku),
 *   3. koncepty,
 *   4. ostatní — Ukončená, Zrušená a platné s ukončením před dneškem —
 *      ztlumeně;
 *
 * uvnitř skupiny podle zahájení, pak čísla. Je to **seznam smluv, ne
 * obsazenost** — virtuální kanceláře v něm jsou, i když místo neobsazují.
 *
 * Registrace je per tabulka: rozšíření platí v Nastavení → Místa i v sekci
 * Budovy a na id vieweru se neptá.
 */
class PlaceContractsDetailExtension implements DetailExtension
{
    public const TAB_ID = 'contracts';

    private const GROUP_CURRENT = 0;
    private const GROUP_FUTURE = 1;
    private const GROUP_DRAFT = 2;
    private const GROUP_PAST = 3;

    public function tabs(string $table, array $record, ModuleExtensionContext $context): array
    {
        $placeId = (int) ($record['id'] ?? 0);
        if ($placeId <= 0) {
            return [];
        }

        $tree = $this->placeTree($context);
        $subtree = $tree->subtreeIds($placeId);
        $contracts = $this->contractsOf($subtree, $context);
        if ($contracts === []) {
            return [];
        }

        $withPlaces = count($subtree) > 1;
        $states = DocStateConfig::fromCfgItem($this->cfgArray($context, ContractDocument::DOC_STATES_CFG_ITEM));

        $rows = [];
        foreach ($contracts as $contract) {
            $state = (int) $contract['docState'];
            $row = [
                'number'   => (string) ($contract['number'] ?? ''),
                'title'    => (string) ($contract['title'] ?? ''),
                'tenant'   => (string) ($contract['customer_name'] ?? ''),
                'validity' => ContractValidity::text(
                    $contract['date_start'],
                    $contract['date_end'],
                    $context->language,
                    $context->config,
                ) ?? '',
                'state'    => (string) ($states->getState($state)['stateName'] ?? ''),
                '_action'  => [
                    'id'     => 'openContract',
                    'kind'   => 'open_detail',
                    'target' => ['viewerId' => ContractsViewer::VIEWER_ID, 'recordId' => (int) $contract['id']],
                ],
            ];
            if ($withPlaces) {
                $row['place'] = implode(', ', array_map(
                    static fn (int $id): string => self::placeLabel($tree, $id),
                    $contract['places'],
                ));
            }
            if ($contract['group'] === self::GROUP_PAST) {
                $row['_class'] = 'muted';
            }
            $rows[] = $row;
        }

        $columns = [
            ['id' => 'number', 'label' => $this->text($context, 'column.number', 'Number'), 'link' => true],
            // Odkazem je i název: koncept číslo nemá a jinak by otevřít nešel.
            ['id' => 'title', 'label' => $this->text($context, 'column.title', 'Title'), 'link' => true],
            ['id' => 'tenant', 'label' => $this->text($context, 'column.tenant', 'Tenant')],
        ];
        if ($withPlaces) {
            $columns[] = ['id' => 'place', 'label' => $this->text($context, 'column.place', 'Place')];
        }
        $columns[] = ['id' => 'validity', 'label' => $this->text($context, 'column.validity', 'Validity')];
        $columns[] = ['id' => 'state', 'label' => $this->text($context, 'column.state', 'State')];

        return [[
            'id'      => self::TAB_ID,
            'label'   => $this->text($context, 'tab.contracts', 'Contracts'),
            'content' => ['type' => 'table', 'columns' => $columns, 'rows' => $rows],
        ]];
    }

    public function badges(string $table, array $record, ModuleExtensionContext $context): array
    {
        $placeId = (int) ($record['id'] ?? 0);
        if ($placeId <= 0) {
            return [];
        }
        $state = $this->occupancy($context)->states([$placeId], $this->today())[$placeId] ?? null;
        $label = OccupancyLabel::of($state, $context->config, $context->language);
        return $label !== null ? [$label->badge()] : [];
    }

    /**
     * Smlouvy s místem v podstromu — jedna položka na smlouvu s jejími
     * místy uvnitř podstromu (v pořadí vazby), zařazená do skupiny
     * a seřazená podle D43.
     *
     * @param list<int> $placeIds
     * @return list<array{id: int, number: ?string, title: ?string, customer_name: ?string,
     *                    date_start: ?string, date_end: ?string, docState: int, group: int, places: list<int>}>
     */
    private function contractsOf(array $placeIds, ModuleExtensionContext $context): array
    {
        $today = $this->today();
        $contracts = [];
        foreach ($this->loadContractPlaces($placeIds, $context) as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            if (!isset($contracts[$id])) {
                $state = (int) ($row['docState'] ?? 0);
                $start = self::isoDate($row['date_start'] ?? null);
                $end = self::isoDate($row['date_end'] ?? null);
                $contracts[$id] = [
                    'id'            => $id,
                    'number'        => isset($row['number']) ? (string) $row['number'] : null,
                    'title'         => isset($row['title']) ? (string) $row['title'] : null,
                    'customer_name' => isset($row['customer_name']) ? (string) $row['customer_name'] : null,
                    'date_start'    => $start,
                    'date_end'      => $end,
                    'docState'      => $state,
                    'group'         => self::groupOf($state, $start, $end, $today),
                    'places'        => [],
                ];
            }
            $contracts[$id]['places'][] = (int) ($row['place'] ?? 0);
        }

        $contracts = array_values($contracts);
        usort($contracts, static fn (array $a, array $b): int
            => [$a['group'], $a['date_start'] ?? '', $a['number'] ?? '', $a['id']]
            <=> [$b['group'], $b['date_start'] ?? '', $b['number'] ?? '', $b['id']]);
        return $contracts;
    }

    /** Skupina smlouvy v záložce (D43) podle stavu a platnosti ke dni. */
    private static function groupOf(int $state, ?string $start, ?string $end, string $today): int
    {
        if (in_array($state, ContractDocument::VALID_STATES, true)) {
            if ($end !== null && $end < $today) {
                return self::GROUP_PAST;
            }
            return $start !== null && $start > $today ? self::GROUP_FUTURE : self::GROUP_CURRENT;
        }
        return $state === ContractDocument::STATE_DRAFT ? self::GROUP_DRAFT : self::GROUP_PAST;
    }

    private static function placeLabel(PlaceTree $tree, int $placeId): string
    {
        $node = $tree->node($placeId);
        $label = $node !== null ? PlaceTree::labelOf($node) : '';
        return $label !== '' ? $label : '#' . $placeId;
    }

    private function text(ModuleExtensionContext $context, string $key, string $englishFallback): string
    {
        return CatalogText::resolve(
            $context->config?->cfgItem(BuildingsViewerBase::LABELS_CFG_ITEM),
            $key,
            $englishFallback,
        );
    }

    /** @return array<mixed>|null */
    private function cfgArray(ModuleExtensionContext $context, string $cfgItemId): ?array
    {
        $cfg = $context->config?->cfgItem($cfgItemId);
        return is_array($cfg) ? $cfg : null;
    }

    private static function isoDate(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $string = trim((string) ($value ?? ''));
        return $string !== '' ? substr($string, 0, 10) : null;
    }

    // ── Čtení (přepsatelné v testech) ───────────────────────────────────────

    /**
     * Vazby míst podstromu na smlouvy mimo koš, jedním dotazem — řádek na
     * vazbu, místa smlouvy v pořadí vazby.
     *
     * @param list<int> $placeIds
     * @return list<array<string, mixed>> `{id, number, title, date_start, date_end, docState, customer_name, place}`
     */
    protected function loadContractPlaces(array $placeIds, ModuleExtensionContext $context): array
    {
        if ($placeIds === []) {
            return [];
        }
        return $context->db->fetchAll(
            'SELECT c.`id`, c.`number`, c.`title`, c.`date_start`, c.`date_end`, c.`docState`,'
            . ' p.`full_name` AS `customer_name`, cp.`place`'
            . ' FROM `' . ContractDocument::PLACES_TABLE . '` cp'
            . ' JOIN `' . ContractDocument::TABLE . '` c ON c.`id` = cp.`contract`'
            . ' LEFT JOIN `base_persons_persons` p ON p.`id` = c.`customer`'
            . ' WHERE cp.`place` IN %in AND c.`docState` <> %i'
            . ' ORDER BY c.`id`, cp.`order_pos`, cp.`id`',
            $placeIds,
            ContractDocument::STATE_DELETED,
        );
    }

    protected function placeTree(ModuleExtensionContext $context): PlaceTree
    {
        return new PlaceTree($context->db);
    }

    protected function occupancy(ModuleExtensionContext $context): PlaceOccupancy
    {
        return new PlaceOccupancy($context->db->getDibiConnection(), new ContractTypes($context->config));
    }

    protected function today(): string
    {
        return date('Y-m-d');
    }
}
