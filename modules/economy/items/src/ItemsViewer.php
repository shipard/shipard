<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Core\Viewer\TableViewer;

/**
 * Seznam Položky. Vedle seznamu má tabulku (grid) se sloupci Kód, Název,
 * Druh, Cena a — ve zdroji dat s účetnictvím — Účet.
 *
 * **Účetní položky bez účtu** (#225 D9): filtr `account` = `missing`
 * a výběr účtu přímo v řádku tabulky. Sloupec účtu přidává položce
 * rozšíření modulu účetnictví, který nese i akci výběru — viewer o ní ví
 * jen její id a bez ní (nebo bez sloupce) je buňka prostý text. Které
 * položky to jsou, říká {@see ItemsWithoutAccount}.
 */
class ItemsViewer extends TableViewer
{
    /** Filtr „Účetní bez účtu“ a jeho jediná hodnota. */
    public const string FILTER_ACCOUNT = 'account';
    public const string ACCOUNT_MISSING = 'missing';

    /** Akce záznamu, kterou volá výběr účtu v řádku — deklaruje ji modul účetnictví. */
    private const string ACCOUNT_ACTION = 'economy.accounting.setAccount';
    private const string ACCOUNT_FIELD = 'account';
    private const string ACCOUNTS = 'economy_accounting_accounts';

    protected ?string $docStatesCfgItem = 'core.system.docStatesArchive';

    private const LABELS_CFG_ITEM = 'economy.items.viewerDetailLabels';

    /**
     * Přípona ceny se symbolem domácí měny (` Kč`); prázdná bez nastavené
     * domácí měny. Načítá se jednou na instanci — ne dotaz na každý řádek.
     */
    private ?string $priceSuffix = null;

    /** Neplátce (`economy.vatAgenda` výslovně vypnutá) — načítá se jednou na instanci. */
    private ?bool $vatAgendaDisabled = null;

    private ?SettingsStore $settings = null;

    private ?bool $withAccount = null;

    /** Má položka ve zdroji dat sloupec účtu (rozšíření účetnictví)? */
    private function withAccount(): bool
    {
        return $this->withAccount ??= ItemsWithoutAccount::applies($this->tables);
    }

    /** Výběr řádků seznamu i tabulky — s účtem jen tam, kde ho položka má. */
    private function selectSql(): string
    {
        return 'SELECT i.`id`, i.`code`, i.`name`, i.`description`, i.`item_kind`, i.`item_type`,'
            . ' i.`unit`, i.`sales_price_no_vat`, i.`sales_price_with_vat`, i.`docState`, i.`docStateMain`,'
            . ' k.`name` AS kind_name, u.`shortcut` AS unit_shortcut'
            . ($this->withAccount()
                ? ', i.`' . ItemsWithoutAccount::COLUMN . '`, a.`number` AS account_number, a.`name` AS account_name'
                : '')
            . ' FROM `' . $this->table . '` i'
            . ' LEFT JOIN `economy_items_kinds` k ON k.`id` = i.`item_kind`'
            . ' LEFT JOIN `core_units` u ON u.`id` = i.`unit`'
            . ($this->withAccount()
                ? ' LEFT JOIN `' . self::ACCOUNTS . '` a ON a.`id` = i.`' . ItemsWithoutAccount::COLUMN . '`'
                : '');
    }

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $sql = $this->selectSql();

        $conditions = [];
        $params = [];

        $viewGroup = 'active';
        foreach ($filters as $filter) {
            if ($filter['id'] === 'viewGroup') {
                $viewGroup = (string) $filter['value'];
            } elseif ($filter['id'] === self::FILTER_ACCOUNT && (string) $filter['value'] === self::ACCOUNT_MISSING && $this->withAccount()) {
                $conditions[] = ItemsWithoutAccount::condition('i.');
            }
        }

        if ($viewGroup !== 'all' && $this->docStatesCfgItem !== null && $this->config !== null) {
            $cfg = DocStateConfig::fromCfgItem($this->config->cfgItem($this->docStatesCfgItem));
            $states = $cfg->getViewGroupStates($viewGroup);
            if ($states !== []) {
                $placeholders = implode(', ', array_fill(0, count($states), '%i'));
                $conditions[] = 'i.`docState` IN (' . $placeholders . ')';
                $params = array_merge($params, $states);
            } elseif ($viewGroup !== 'active') {
                $conditions[] = '1=0';
            }
        }

        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = SearchCondition::anyContains([
                'i.`name`', 'i.`code`', 'i.`description`',
            ], $search);
            $conditions[] = $searchSql;
            $params = array_merge($params, $searchParams);
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $sql .= ' ORDER BY i.`docStateMain` ASC, i.`name` ASC, i.`id` ASC';

        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        return $this->db->fetchAll($sql, ...$params);
    }

    public function renderRow(array $rowData): array
    {
        $docState = (int) ($rowData['docState'] ?? 10);
        $stateStyle = $this->resolveStateStyle($docState);

        $row = [
            'id'         => (int) $rowData['id'],
            't1'         => (string) ($rowData['name'] ?? ''),
            'i1'         => $rowData['code'] ?? null,
            'stateStyle' => $stateStyle,
        ];

        $t2 = [];
        $itemTypeLabel = $this->resolveItemTypeLabel((int) ($rowData['item_type'] ?? 3));
        if ($itemTypeLabel !== '') {
            $t2[] = ['text' => $itemTypeLabel, 'class' => 'muted'];
        }
        if (!empty($rowData['kind_name'])) {
            $t2[] = ['text' => (string) $rowData['kind_name']];
        }
        $stateTag = $this->rowStateTag($docState);
        if ($stateTag !== null) {
            $t2[] = $stateTag;
        }
        $row['t2'] = $t2 !== [] ? $t2 : null;

        $row['t3'] = $this->listPrice($rowData);

        return $row;
    }

    /**
     * Filtr „Účetní bez účtu“ (#225 D9) — jen ve zdroji dat, kde položka
     * účet nese.
     */
    public function getFilters(): array
    {
        if (!$this->withAccount()) {
            return [];
        }
        return [[
            'id'      => self::FILTER_ACCOUNT,
            'label'   => $this->columnLabel(ItemsWithoutAccount::COLUMN, 'Accounting account'),
            'type'    => 'select',
            'keyword' => 'account',
            'options' => [['value' => self::ACCOUNT_MISSING, 'label' => $this->text('accountMissing', 'Accounting without an account')]],
        ]];
    }

    /** Tabulka: Kód, Název, Druh, Cena a — s účetnictvím — Účet. Výchozí zůstává seznam. */
    public function getGridColumns(): ?array
    {
        $columns = [
            ['id' => 'code', 'label' => $this->columnLabel('code', 'Code'), 'width' => 130],
            ['id' => 'name', 'label' => $this->columnLabel('name', 'Name'), 'grow' => true],
            ['id' => 'kind', 'label' => $this->columnLabel('item_kind', 'Item kind'), 'width' => 170],
            ['id' => 'price', 'label' => $this->text('groupPrice', 'Price'), 'width' => 170, 'align' => 'right'],
        ];
        if ($this->withAccount()) {
            $columns[] = ['id' => 'account', 'label' => $this->columnLabel(ItemsWithoutAccount::COLUMN, 'Accounting account'), 'grow' => true];
        }
        return $columns;
    }

    public function renderGridRow(array $rowData): array
    {
        $docState = (int) ($rowData['docState'] ?? 10);
        $cells = [
            'code'  => (string) ($rowData['code'] ?? ''),
            'name'  => (string) ($rowData['name'] ?? ''),
            'kind'  => (string) ($rowData['kind_name'] ?? ''),
            'price' => $this->listPrice($rowData),
        ];
        if ($this->withAccount()) {
            $cells['account'] = $this->accountCell($rowData);
        }
        return [
            'id'         => (int) $rowData['id'],
            'cells'      => $cells,
            'stateStyle' => $this->resolveStateStyle($docState),
        ];
    }

    /** Řádek po výběru účtu — bez ohledu na filtry, aby položka z „Účetní bez účtu“ nezmizela pod rukama. */
    public function gridRecord(int $id): ?array
    {
        return $this->db->fetchRow($this->selectSql() . ' WHERE i.`id` = %i', $id);
    }

    /**
     * Buňka Účet: u živé účetní položky výběr z analytických účtů, jinak
     * text. Výběr dostane jen uživatel, který akci smí provést — jinak je
     * i tady text ({@see TableViewer::choiceCell()}).
     *
     * @param array<string, mixed> $rowData
     * @return array{choice: array<string, mixed>}|string|null
     */
    private function accountCell(array $rowData): array|string|null
    {
        $accountId = (int) ($rowData[ItemsWithoutAccount::COLUMN] ?? 0);
        $number = trim((string) ($rowData['account_number'] ?? ''));
        $name = trim((string) ($rowData['account_name'] ?? ''));
        $label = $accountId <= 0 ? null : ($number !== '' && $name !== '' ? "{$number} — {$name}" : ($number . $name ?: '#' . $accountId));

        $choice = ItemsWithoutAccount::accepts($rowData)
            ? $this->choiceCell(
                (int) $rowData['id'],
                self::ACCOUNT_ACTION,
                self::ACCOUNT_FIELD,
                ['table' => self::ACCOUNTS, 'filter' => ['account_level' => 4]],
                $accountId > 0 ? $accountId : null,
                $label === null ? null : ['primary' => $label],
                $this->text('accountChoose', 'Choose an account'),
            )
            : null;
        return $choice ?? $label;
    }

    /**
     * Cena v seznamu (#223): cena s DPH, je-li vyplněná, jinak cena bez DPH —
     * vždy s označením, o kterou jde. Dopočtená cena se neukazuje. Neplátce
     * má jedinou cenu, ta zůstává bez označení.
     *
     * @param array<string, mixed> $rowData
     */
    private function listPrice(array $rowData): ?string
    {
        $withVat = $rowData['sales_price_with_vat'] ?? null;
        $noVat = $rowData['sales_price_no_vat'] ?? null;

        if ($withVat !== null && $withVat !== '') {
            $formatted = $this->text('priceWithVat', '{price} incl. VAT', ['price' => $this->money($withVat)]);
        } elseif ($noVat !== null && $noVat !== '') {
            $formatted = $this->vatAgendaDisabled()
                ? $this->money($noVat)
                : $this->text('priceNoVat', '{price} excl. VAT', ['price' => $this->money($noVat)]);
        } else {
            return null;
        }

        $shortcut = (string) ($rowData['unit_shortcut'] ?? '');
        return $shortcut !== '' ? $formatted . ' / ' . $shortcut : $formatted;
    }

    /** Částka na dvě místa se symbolem domácí měny. */
    private function money(mixed $amount): string
    {
        return number_format((float) $amount, 2, ',', ' ') . $this->priceSuffix();
    }

    protected function loadDetailRecord(int $recordId): ?array
    {
        return $this->db->fetchRow(
            'SELECT i.*, k.`name` AS kind_name, u.`name` AS unit_name, u.`shortcut` AS unit_shortcut,'
            . ' g.`name` AS vat_group_name'
            . ' FROM `' . $this->table . '` i'
            . ' LEFT JOIN `economy_items_kinds` k ON k.`id` = i.`item_kind`'
            . ' LEFT JOIN `core_units` u ON u.`id` = i.`unit`'
            . ' LEFT JOIN `' . VatGroupDocument::TABLE . '` g ON g.`id` = i.`vat_group`'
            . ' WHERE i.`id` = %i',
            $recordId,
        );
    }

    /**
     * Přehled: klasifikace, cena, detaily. Kód a název jsou v hlavičce
     * (deklarace `detailHeader`), přílohy položky dodá builder na konec
     * Přehledu (#136 D21).
     */
    protected function detailTabs(array $record): array
    {
        $classificationItems = [];
        $this->addItem($classificationItems, $this->columnLabel('item_kind', 'Item kind'), $record['kind_name'] ?? null);
        $this->addItem($classificationItems, $this->columnLabel('item_type', 'Item type'), $this->resolveItemTypeLabel((int) ($record['item_type'] ?? 3)));

        $pricingItems = [];
        $this->addItem($pricingItems, $this->columnLabel('vat_group', 'VAT group'), $record['vat_group_name'] ?? null);
        $price = $record['sales_price_no_vat'] ?? null;
        if ($price !== null && $price !== '') {
            $this->addItem(
                $pricingItems,
                $this->columnLabel('sales_price_no_vat', 'Sales price (no VAT)'),
                $this->money($price),
            );
        }
        $priceWithVat = $record['sales_price_with_vat'] ?? null;
        if ($priceWithVat !== null && $priceWithVat !== '') {
            $this->addItem(
                $pricingItems,
                $this->columnLabel('sales_price_with_vat', 'Sales price (incl. VAT)'),
                $this->money($priceWithVat),
            );
        }
        $unitName = trim((string) ($record['unit_name'] ?? ''));
        $unitShort = trim((string) ($record['unit_shortcut'] ?? ''));
        $unitLabel = $unitShort !== '' && $unitName !== '' ? "{$unitName} ({$unitShort})" : ($unitName !== '' ? $unitName : $unitShort);
        $this->addItem($pricingItems, $this->columnLabel('unit', 'Unit'), $unitLabel);

        $detailItems = [];
        $this->addItem($detailItems, $this->columnLabel('description', 'Description'), $record['description'] ?? null);
        $this->addItem($detailItems, $this->columnLabel('valid_from', 'Valid from'), $this->formatDate($record['valid_from'] ?? null));
        $this->addItem($detailItems, $this->columnLabel('valid_to', 'Valid to'), $this->formatDate($record['valid_to'] ?? null));

        return [$this->propertiesTab([
            ['title' => $this->text('groupClassification', 'Classification'), 'items' => $classificationItems],
            ['title' => $this->text('groupPrice', 'Price'), 'items' => $pricingItems],
            ['title' => $this->text('groupDetails', 'Details'), 'items' => $detailItems],
        ])];
    }

    private function resolveStateStyle(int $docState): string
    {
        if ($this->config === null || $this->docStatesCfgItem === null) {
            return 'concept';
        }
        $cfg = DocStateConfig::fromCfgItem($this->config->cfgItem($this->docStatesCfgItem));
        return $cfg->getState($docState)['stateStyle'] ?? 'concept';
    }

    private function resolveItemTypeLabel(int $key): string
    {
        if ($this->config !== null) {
            $cfg = $this->config->cfgItem('economy.items.itemTypes');
            if (is_array($cfg) && isset($cfg[(string) $key]['name'])) {
                return (string) $cfg[(string) $key]['name'];
            }
        }
        // Bez zkompilované konfigurace anglicky — holá pole `economy.items.itemTypes`.
        return match ($key) {
            0 => 'Service',
            1 => 'Stock',
            2 => 'Accounting',
            default => 'Other',
        };
    }

    /**
     * Mezera + symbol domácí měny za cenu: kód z nastavení
     * `economy.homeCurrency`, symbol z `world.base.currencies` (bez symbolu
     * kód měny velkými písmeny). Bez nastavené domácí měny prázdný řetězec
     * — cena se ukáže jen jako číslo.
     */
    private function priceSuffix(): string
    {
        if ($this->priceSuffix === null) {
            $value = $this->settings()->get('economy.homeCurrency');
            $code = is_string($value) ? strtolower(trim($value)) : '';
            if ($code === '') {
                $this->priceSuffix = '';
            } else {
                $currencies = $this->config?->cfgItem('world.base.currencies');
                $symbol = is_array($currencies) ? ($currencies[$code]['symbol'] ?? null) : null;
                $this->priceSuffix = ' ' . (is_string($symbol) && $symbol !== '' ? $symbol : strtoupper($code));
            }
        }
        return $this->priceSuffix;
    }

    private function vatAgendaDisabled(): bool
    {
        return $this->vatAgendaDisabled ??= $this->settings()->get('economy.vatAgenda') === false;
    }

    private function settings(): SettingsStore
    {
        return $this->settings ??= new SettingsStore($this->db);
    }

    /**
     * Text vieweru z katalogu `economy.items.viewerDetailLabels` (sekce `texts`).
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
