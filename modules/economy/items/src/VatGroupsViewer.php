<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Module\World\Vat\VatRateResolver;

/**
 * Číselník Daňové skupiny (#223): název, kód, dnešní kód DPH se sazbou pro
 * zemi zdroje dat a štítek základní skupiny. Detail ukazuje přiřazení kódů
 * (u základní skupiny z konfigurace země) a počet položek, které skupinu
 * nesou. Kód k dnešku dává jen `VatGroupResolver`.
 */
class VatGroupsViewer extends TableViewer
{
    private const LABELS = 'economy.items.viewerDetailLabels';

    protected ?string $docStatesCfgItem = 'core.system.docStatesArchive';

    private ?VatGroupResolver $resolver = null;

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $sql = 'SELECT `id`, `name`, `code`, `system_code`, `docState`, `docStateMain`'
            . ' FROM `' . $this->table . '`';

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
                $conditions[] = $vgSql;
                $params = array_merge($params, $vgParams);
            }
        }

        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = $this->buildSearchCondition(['name', 'code'], $search);
            if ($searchSql !== '') {
                $conditions[] = $searchSql;
                $params = array_merge($params, $searchParams);
            }
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $sql .= ' ORDER BY `docStateMain` ASC, `sort_order` ASC, `name` ASC, `id` ASC';

        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        $rows = $this->db->fetchAll($sql, ...$params);
        // Skupiny stránky naráz — dnešní kód pak nestojí dotaz na řádek.
        $this->groupResolver()?->preload(array_map(static fn(array $row): int => (int) $row['id'], $rows));
        return $rows;
    }

    public function renderRow(array $rowData): array
    {
        $docState = (int) ($rowData['docState'] ?? 10);

        $row = [
            'id'         => (int) $rowData['id'],
            't1'         => (string) ($rowData['name'] ?? ''),
            'i1'         => $this->todayCodeText((int) $rowData['id']),
            'stateStyle' => $this->resolveStateStyle($docState),
        ];

        $t2 = [];
        if (!empty($rowData['code'])) {
            $t2[] = ['text' => (string) $rowData['code']];
        }
        if (!empty($rowData['system_code'])) {
            $t2[] = ['text' => $this->text('vatGroupBase', 'Basic'), 'class' => 'muted'];
        }
        $stateTag = $this->rowStateTag($docState);
        if ($stateTag !== null) {
            $t2[] = $stateTag;
        }
        $row['t2'] = $t2 !== [] ? $t2 : null;

        return $row;
    }

    protected function detailBadges(array $record): array
    {
        return VatGroupCodeGenerator::systemCode($record) !== null
            ? [['label' => $this->text('vatGroupBase', 'Basic'), 'style' => 'neutral']]
            : [];
    }

    /** Přehled a tab Kódy DPH (přiřazení kódů podle země a platnosti). */
    protected function detailTabs(array $record): array
    {
        $recordId = (int) $record['id'];

        $items = [];
        $this->addProperty($items, $this->columnLabel('code', 'Code'), (string) ($record['code'] ?? ''));
        $this->addProperty($items, $this->text('vatGroupToday', 'VAT code today'), $this->todayCodeText($recordId));
        $this->addProperty($items, $this->text('vatGroupItemCount', 'Items in the group'), (string) $this->itemCount($recordId));
        $this->addProperty($items, $this->columnLabel('notice', 'Note'), (string) ($record['notice'] ?? ''));

        return [
            $this->propertiesTab([['title' => $this->text('groupVatGroup', 'VAT group'), 'items' => $items]]),
            [
                'id'      => 'vatCodes',
                'label'   => $this->detailTabLabel(self::LABELS, 'vatCodes', 'VAT codes'),
                'content' => $this->codesContent($record),
            ],
        ];
    }

    /**
     * Přiřazení kódů skupiny: základní z konfigurace zemí, vlastní z řádků.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function codesContent(array $record): array
    {
        $rates = $this->rates();
        $texts = $rates !== null ? new VatCodeTexts($rates, $this->language) : null;
        $systemCode = VatGroupCodeGenerator::systemCode($record);

        $assignments = [];
        if ($systemCode !== null) {
            foreach ($rates?->countries() ?? [] as $country) {
                foreach ($rates->getItemVatGroups($country)[$systemCode]['codes'] ?? [] as $entry) {
                    $assignments[] = [$country, $entry['code'], $entry['validFrom'], $entry['validTo']];
                }
            }
        } else {
            $rows = $this->db->fetchAll(
                'SELECT `country`, `vat_code`, `valid_from`, `valid_to` FROM `' . VatGroupRowDocument::TABLE . '`'
                . ' WHERE `vat_group` = %i ORDER BY `country`, `valid_from`, `id`',
                (int) $record['id'],
            );
            foreach ($rows as $row) {
                $assignments[] = [
                    strtolower((string) $row['country']),
                    (string) $row['vat_code'],
                    $row['valid_from'] ?? null,
                    $row['valid_to'] ?? null,
                ];
            }
        }

        if ($assignments === []) {
            return ['type' => 'empty', 'text' => $this->text('vatGroupNoCodes', 'The group has no VAT codes yet.')];
        }

        $table = VatGroupRowDocument::TABLE;
        $names = $this->config?->cfgItem('world.base.countries');
        $out = [];
        foreach ($assignments as [$country, $code, $from, $to]) {
            $out[] = [
                'country'    => (string) (is_array($names) ? ($names[$country]['name'] ?? $country) : $country),
                'vat_code'   => $texts?->titled($country, $code) ?? $code,
                'valid_from' => $this->formatDate($from) ?? '',
                'valid_to'   => $this->formatDate($to) ?? '',
            ];
        }

        return [
            'type'    => 'table',
            'columns' => [
                ['id' => 'country', 'label' => $this->columnLabel('country', 'Country', $table)],
                ['id' => 'vat_code', 'label' => $this->columnLabel('vat_code', 'VAT code', $table)],
                ['id' => 'valid_from', 'label' => $this->columnLabel('valid_from', 'Valid from', $table)],
                ['id' => 'valid_to', 'label' => $this->columnLabel('valid_to', 'Valid to', $table)],
            ],
            'rows' => $out,
        ];
    }

    /**
     * Dnešní kód DPH skupiny se sazbou pro zemi zdroje dat; skupina bez
     * kódu k dnešku a kód bez sazby (#223 D12, U13) to říkají slovy.
     */
    private function todayCodeText(int $groupId): string
    {
        $resolver = $this->groupResolver();
        $rates = $this->rates();
        if ($resolver === null || $rates === null) {
            return '';
        }
        $country = $this->dsConfig?->getCountry() ?? 'cz';
        $today = $this->today();

        $resolution = $resolver->resolve($groupId, $country, $today);
        if (!$resolution->hasCode()) {
            return $this->text('vatGroupNoCode', 'no VAT code today');
        }
        $code = (string) $resolution->code;
        if ($rates->isOutOfScopeCode($country, $code)) {
            // „Mimo DPH“ sazbu nemá a mít nemá.
            return new VatCodeTexts($rates, $this->language)->titled($country, $code);
        }
        $pct = new VatCodeTexts($rates, $this->language)->pct($country, $code, $today);
        return $pct !== null
            ? $this->text('vatGroupCodeRate', '{code} — {pct} %', ['code' => $code, 'pct' => $pct])
            : $this->text('vatGroupCodeNoRate', '{code} — no rate today', ['code' => $code]);
    }

    /** Kolik položek mimo koš skupinu nese. */
    private function itemCount(int $groupId): int
    {
        return (int) $this->db->fetchSingle(
            'SELECT COUNT(*) FROM `economy_items` WHERE `vat_group` = %i AND `docState` <> %i',
            $groupId,
            VatGroupDocument::STATE_DELETED,
        );
    }

    /** Dnešek v zóně zdroje dat (přepsatelné v testech). */
    protected function today(): string
    {
        return date('Y-m-d');
    }

    private function rates(): ?VatRateResolver
    {
        return $this->config !== null ? new VatRateResolver($this->config) : null;
    }

    private function groupResolver(): ?VatGroupResolver
    {
        if ($this->resolver === null && $this->config !== null) {
            $this->resolver = new VatGroupResolver($this->db, new VatRateResolver($this->config));
        }
        return $this->resolver;
    }

    /** @param array<string, string> $params */
    private function text(string $key, string $fallback, array $params = []): string
    {
        return $this->detailText(self::LABELS, $key, $fallback, $params);
    }

    private function resolveStateStyle(int $docState): string
    {
        if ($this->config === null || $this->docStatesCfgItem === null) {
            return 'concept';
        }
        $cfg = DocStateConfig::fromCfgItem($this->config->cfgItem($this->docStatesCfgItem));
        return $cfg->getState($docState)['stateStyle'] ?? 'concept';
    }

    /** @param list<array{label: string, value: string}> $items */
    private function addProperty(array &$items, string $label, string $value): void
    {
        if ($value !== '') {
            $items[] = ['label' => $label, 'value' => $value];
        }
    }
}
