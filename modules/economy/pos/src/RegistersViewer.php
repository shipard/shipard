<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Form\SubtableCellFormatter;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Core\Viewer\TableViewer;

/**
 * Kasy (Nastavení → Maloobchodní kasa, #222 U2).
 *
 * Seznam ukazuje pokladnu, povolené úhrady a počet tlačítek — počty jedním
 * dotazem se stránkou řádků. Detail má Přehled a záložku Tlačítka se všemi
 * skupinami kasy a štítkem u tlačítka, které dnes prodat nejde
 * ({@see ButtonAvailability}, U9). Skupiny a tlačítka samostatný seznam
 * nemají, spravují se z formuláře kasy.
 */
class RegistersViewer extends TableViewer
{
    protected ?string $docStatesCfgItem = RegisterDocument::DOC_STATES_CFG_ITEM;

    public const string LABELS_CFG_ITEM = 'economy.pos.viewerDetailLabels';

    private const string SELECT = 'SELECT r.*, cd.`code` AS cash_desk_code, cd.`name` AS cash_desk_name,'
        . ' (SELECT COUNT(*) FROM `' . ButtonDocument::TABLE . '` b'
        . ' JOIN `' . GroupDocument::TABLE . '` g ON g.`id` = b.`button_group`'
        . ' WHERE g.`register` = r.`id`) AS button_count'
        . ' FROM `' . RegisterDocument::TABLE . '` r'
        . ' LEFT JOIN `economy_codebooks_cash_desks` cd ON cd.`id` = r.`cash_desk`';

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $sql = self::SELECT;
        $conditions = [];
        $params = [];

        $viewGroup = 'active';
        foreach ($filters as $filter) {
            if ($filter['id'] === 'viewGroup') {
                $viewGroup = (string) $filter['value'];
            }
        }
        if ($viewGroup !== 'all') {
            [$vgSql, $vgParams] = $this->buildViewGroupFilter($this->docStatesCfgItem, $viewGroup);
            if ($vgSql !== '') {
                $conditions[] = 'r.' . $vgSql;
                $params = array_merge($params, $vgParams);
            }
        }

        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = SearchCondition::anyContains(['r.`name`', 'r.`code`', 'cd.`name`', 'cd.`code`'], $search);
            $conditions[] = $searchSql;
            $params = array_merge($params, $searchParams);
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $sql .= ' ORDER BY r.`docStateMain` ASC, r.`sort_order` ASC, r.`name` ASC, r.`id` ASC';

        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        return $this->db->fetchAll($sql, ...$params);
    }

    public function renderRow(array $rowData): array
    {
        $docState = (int) ($rowData['docState'] ?? 10);

        $t2 = [];
        $desk = $this->cashDeskText($rowData);
        if ($desk !== null) {
            $t2[] = ['text' => $desk, 'class' => 'muted'];
        }
        $payments = $this->paymentsText($rowData);
        if ($payments !== '') {
            $t2[] = ['text' => $payments, 'class' => 'muted'];
        }
        $stateTag = $this->rowStateTag($docState);
        if ($stateTag !== null) {
            $t2[] = $stateTag;
        }

        return [
            'id'         => (int) $rowData['id'],
            't1'         => (string) ($rowData['name'] ?? ''),
            'i1'         => ($rowData['code'] ?? '') !== '' ? (string) $rowData['code'] : null,
            't2'         => $t2 !== [] ? $t2 : null,
            't3'         => $this->text('rowButtons', 'Buttons: {count}', ['count' => (int) ($rowData['button_count'] ?? 0)]),
            'stateStyle' => $this->resolveStateStyle($docState),
        ];
    }

    protected function loadDetailRecord(int $recordId): ?array
    {
        return $this->db->fetchRow(self::SELECT . ' WHERE r.`id` = %i', $recordId);
    }

    protected function detailTabs(array $record): array
    {
        $register = [];
        $this->addItem($register, $this->columnLabel('code', 'Code'), trim((string) ($record['code'] ?? '')));
        $this->addItem($register, $this->columnLabel('cash_desk', 'Cash desk'), $this->cashDeskText($record));
        $this->addItem($register, $this->columnLabel('notice', 'Note'), trim((string) ($record['notice'] ?? '')));
        $this->addItem($register, $this->columnLabel('sort_order', 'Order'), (string) (int) ($record['sort_order'] ?? 0));

        $sale = [];
        $this->addItem($sale, $this->text('payments', 'Payments'), $this->paymentsText($record));
        $this->addItem($sale, $this->columnLabel('show_payment_buttons', 'Show payment buttons'), $this->yesNoText(!empty($record['show_payment_buttons'])));
        $this->addItem($sale, $this->columnLabel('allow_item_search', 'Item search'), $this->yesNoText(!empty($record['allow_item_search'])));
        $this->addItem($sale, $this->columnLabel('allow_price_change', 'Price change'), $this->yesNoText(!empty($record['allow_price_change'])));
        $this->addItem($sale, $this->columnLabel('receipt_print', 'Receipt printing'), $this->cfgLabel(RegisterDocument::RECEIPT_PRINT_CFG, (string) ($record['receipt_print'] ?? '')));
        $this->addItem($sale, $this->columnLabel('receipt_width', 'Receipt width'), $this->cfgLabel(RegisterDocument::RECEIPT_WIDTH_CFG, (string) (int) ($record['receipt_width'] ?? RegisterDocument::RECEIPT_WIDTH_DEFAULT)));
        $this->addItem($sale, $this->columnLabel('open_drawer', 'Open the drawer on cash'), $this->yesNoText(!empty($record['open_drawer'])));

        return [
            $this->propertiesTab([
                ['title' => $this->text('groupRegister', 'Register'), 'items' => $register],
                ['title' => $this->text('groupSale', 'Sale'), 'items' => $sale],
            ]),
            $this->buttonsTab((int) $record['id']),
        ];
    }

    /**
     * Záložka Tlačítka — všechna tlačítka kasy po skupinách, nebo prázdný stav.
     *
     * @return array{id: string, label: string, content: array<string, mixed>}
     */
    private function buttonsTab(int $registerId): array
    {
        $label = $this->detailTabLabel(self::LABELS_CFG_ITEM, 'buttons', 'Buttons');
        $buttons = $this->loadButtons($registerId);
        if ($buttons === []) {
            return [
                'id'      => 'buttons',
                'label'   => $label,
                'content' => ['type' => 'empty', 'text' => $this->text('noButtons', 'The register has no buttons yet.')],
            ];
        }

        $availability = $this->availability();
        $availability?->preload(array_column($buttons, 'item'));
        $texts = Texts::of($this->config);

        $rows = [];
        foreach ($buttons as $button) {
            $ask = (string) ($button['ask'] ?? ButtonDocument::ASK_NONE);
            $state = $availability?->of((int) $button['item'], $ask);
            $ownLabel = trim((string) ($button['label'] ?? ''));
            $rows[] = [
                'group'  => (string) ($button['group_name'] ?? ''),
                'button' => $ownLabel !== '' ? $ownLabel : (string) ($button['item_name'] ?? ''),
                'price'  => SubtableCellFormatter::money($state?->price) ?? '',
                'ask'    => $ask === ButtonDocument::ASK_NONE ? '' : $this->cfgLabel(ButtonDocument::ASKS_CFG, $ask),
                'state'  => $state?->reason !== null ? ButtonAvailability::reasonLabel($texts, $state->reason) : '',
            ];
        }

        return [
            'id'      => 'buttons',
            'label'   => $label,
            'content' => [
                'type'    => 'table',
                'columns' => [
                    ['id' => 'group',  'label' => $this->text('columnGroup', 'Group')],
                    ['id' => 'button', 'label' => $this->text('columnButton', 'Button')],
                    ['id' => 'price',  'label' => $this->text('columnPrice', 'Price'), 'align' => 'right'],
                    ['id' => 'ask',    'label' => $this->columnLabel('ask', 'Ask for', ButtonDocument::TABLE)],
                    ['id' => 'state',  'label' => $this->text('columnState', 'Cannot be sold')],
                ],
                'rows' => $rows,
            ],
        ];
    }

    // ── Data a služby (přepsatelné v testech) ───────────────────────────────

    /**
     * Tlačítka kasy v pořadí skupin a tlačítek, se jménem skupiny a položky.
     *
     * @return list<array<string, mixed>>
     */
    protected function loadButtons(int $registerId): array
    {
        return $this->db->fetchAll(
            'SELECT b.`id`, b.`item`, b.`label`, b.`ask`, g.`name` AS group_name, i.`name` AS item_name'
            . ' FROM `' . ButtonDocument::TABLE . '` b'
            . ' JOIN `' . GroupDocument::TABLE . '` g ON g.`id` = b.`button_group`'
            . ' LEFT JOIN `economy_items` i ON i.`id` = b.`item`'
            . ' WHERE g.`register` = %i'
            . ' ORDER BY g.`order_pos` ASC, g.`id` ASC, b.`order_pos` ASC, b.`id` ASC',
            $registerId,
        );
    }

    /** Prodejnost položek k dnešku; `null` bez konfigurace. */
    protected function availability(): ?ButtonAvailability
    {
        if ($this->config === null) {
            return null;
        }
        return ButtonAvailability::create($this->db, $this->config, $this->dsConfig, new SettingsStore($this->db), date('Y-m-d'));
    }

    // ── Texty ───────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $record */
    private function cashDeskText(array $record): ?string
    {
        $code = trim((string) ($record['cash_desk_code'] ?? ''));
        $name = trim((string) ($record['cash_desk_name'] ?? ''));
        if ($code === '' && $name === '') {
            return null;
        }
        return $code !== '' && $name !== '' ? "{$code} — {$name}" : ($code !== '' ? $code : $name);
    }

    /**
     * Povolené úhrady slovy („hotově, kartou“).
     *
     * @param array<string, mixed> $record
     */
    private function paymentsText(array $record): string
    {
        $parts = [];
        if (!empty($record['pay_cash'])) {
            $parts[] = $this->text('payCash', 'cash');
        }
        if (!empty($record['pay_card'])) {
            $parts[] = $this->text('payCard', 'card');
        }
        return implode(', ', $parts);
    }

    private function cfgLabel(string $cfgItem, string $value): string
    {
        $cfg = $this->config?->cfgItem($cfgItem);
        return is_array($cfg) && isset($cfg[$value]['name']) ? (string) $cfg[$value]['name'] : $value;
    }

    private function resolveStateStyle(int $docState): string
    {
        if ($this->config === null || $this->docStatesCfgItem === null) {
            return 'concept';
        }
        $cfg = DocStateConfig::fromCfgItem($this->config->cfgItem($this->docStatesCfgItem));
        return $cfg->getState($docState)['stateStyle'] ?? 'concept';
    }

    /**
     * Text vieweru z katalogu `economy.pos.viewerDetailLabels` (sekce `texts`).
     *
     * @param array<string, scalar> $params
     */
    private function text(string $key, string $englishFallback, array $params = []): string
    {
        return $this->detailText(self::LABELS_CFG_ITEM, $key, $englishFallback, $params);
    }

    /** @param array<int, array{label: string, value: string}> $items */
    private function addItem(array &$items, string $label, mixed $value): void
    {
        if ($value !== null && $value !== '') {
            $items[] = ['label' => $label, 'value' => (string) $value];
        }
    }
}
