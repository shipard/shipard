<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Form\EnumOptionsHelper;
use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\FormHeaderInfo;
use Shipard\Core\Form\RecalculateResult;
use Shipard\Core\Form\SubtableCellFormatter;
use Shipard\Core\Form\TabBuilder;
use Shipard\Core\Form\TableForm;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\World\Vat\VatRateResolver;

class ItemsForm extends TableForm
{
    /** Typ nové položky podle schématu (Ostatní) — jeho výchozí druh se předvyplní. */
    private const DEFAULT_ITEM_TYPE = 3;

    /**
     * Defaulty nové položky (GET /meta bez id — mutace doletí ke klientovi;
     * dřív stály v buildFormDefinition nad kopií a byly mrtvé, issue #60):
     *  - druh = výchozí druh typu Ostatní (sedí se schéma defaultem
     *    item_type = 3; systémový `other`, ve zdroji dat s druhy na míru živý
     *    druh typu s nejnižším id — `ItemKinds::defaultFor()`, #185 D108),
     *    typ položky odvozený stejnou cestou jako recalculate('item_kind'),
     *  - jednotka = systémová `pcs` (Kus).
     * Bez druhu typu a bez jednotky (DS před provisionerem) zůstává pole prázdné.
     * Explicitní prefill vyhrává.
     */
    public function applyNewRecordDefaults(array &$data): void
    {
        if ($this->db === null) {
            return;
        }
        if (empty($data['item_kind'])) {
            $kindId = (new ItemKinds($this->db))->defaultFor(self::DEFAULT_ITEM_TYPE);
            if ($kindId !== null) {
                $data['item_kind'] = $kindId;
            }
        }
        // I pro prefillnutý druh — typ se zadat přímo nedá, schéma default 3
        // by u jiného druhu nesedělo.
        $this->deriveItemType($data);
        if (empty($data['unit'])) {
            $row = $this->db->fetchRow(
                "SELECT id FROM core_units WHERE system_code = 'pcs'",
            );
            if ($row !== null) {
                $data['unit'] = (int) $row['id'];
            }
        }
    }

    /** item_type z druhu položky — jediné místo odvození (hook i recalculate). */
    private function deriveItemType(array &$data): void
    {
        if (empty($data['item_kind']) || $this->db === null) {
            return;
        }
        $row = $this->db->fetchRow(
            'SELECT item_type FROM economy_items_kinds WHERE id = %i',
            (int) $data['item_kind'],
        );
        if ($row !== null) {
            $data['item_type'] = (int) $row['item_type'];
        }
    }

    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $itemKindOptions = $this->resolveItemKindOptions();
        $unitOptions = $this->resolveUnitOptions();
        $itemTypeOptions = $this->resolveItemTypeOptions();

        // Účet jen pro typ 2 (Účetní položka) — řádek dokladu s pohybem
        // acc.entry se účtuje přímo na tento účet. item_type se odvozuje
        // z item_kind v recalculate (triggers: reload), viditelnost se tedy
        // přepočítá při změně druhu.
        $isAccEntryItem = (int) ($data['item_type'] ?? 0) === 2;

        // ── Tab: Základní údaje ──────────────────────────────────────────────
        $basic = $this->tab('basic', 'Základní údaje')
            ->section()
                ->col()
                    ->input('name', required: true)

            ->section(title: 'Klasifikace')
                ->col()
                    ->select('item_kind',
                        options: $itemKindOptions,
                        required: true,
                        triggers: 'reload',
                    )
                    ->select('item_type',
                        options: $itemTypeOptions,
                        readOnly: true,
                    )
                    ->select('unit',
                        options: $unitOptions,
                        required: true,
                    )

            ->section(title: 'Účetnictví', hidden: !$isAccEntryItem)
                ->col()
                    ->lookup('accounting_account',
                        table: 'economy_accounting_accounts',
                        filter: ['account_level' => 4],
                        placeholder: 'Hledat účet…',
                        hidden: !$isAccEntryItem,
                    )
                    ->multiselect('content_tags',
                        options: $this->resolveContentTagOptions(),
                        hidden: !$isAccEntryItem,
                    )

            ->section(title: 'Cena')
                ->col();
        $basic = $this->addPriceElements($basic, $data)

            ->section(title: 'Platnost')
                ->col()
                    ->date('valid_from')
                    ->date('valid_to')
            ->build();

        // ── Tab: Popis ───────────────────────────────────────────────────────
        $description = $this->tab('description', 'Popis')
            ->section()
                ->col()
                    ->textarea('description')
            ->build();

        // ── Tab: Nastavení (úplně na konci, za Přílohami) ───────────────────
        $settings = $this->tab('settings', 'Nastavení')
            ->section(title: 'Identifikace')
                ->col()
                    ->input('code')
            ->build();

        return new FormDefinition(
            table: $this->table,
            title: 'Položka',
            titleNew: 'Nová položka',
            tabs: [$basic, $description, $this->attachmentsTab(), $settings],
        );
    }

    /**
     * Sekce Cena (#223 D4, D6, U6, U8, U9): daňová skupina s dnešní sazbou
     * a obě ceny. Je-li vyplněná jediná cena, nápověda u druhé ukáže
     * dopočtenou hodnotu — **do dat formuláře se nezapisuje**. Nesouhlasí-li
     * obě zadané ceny, formulář jen upozorní. Neplátce skupinu ani cenu
     * s DPH nevidí, leda když už hodnotu mají.
     *
     * Sazba je k zemi zdroje dat a k dnešku; doklad si kód určí sám ke své
     * registraci DPH a datu sazby.
     *
     * @param array<string, mixed> $data
     */
    private function addPriceElements(TabBuilder $tab, array $data): TabBuilder
    {
        $groupId = (int) ($data['vat_group'] ?? 0);
        $noVat = self::priceOrNull($data['sales_price_no_vat'] ?? null);
        $withVat = self::priceOrNull($data['sales_price_with_vat'] ?? null);

        $vatDisabled = $this->vatAgendaDisabled();
        $groupHidden = $vatDisabled && $groupId <= 0;
        $withVatHidden = $vatDisabled && $withVat === null;

        // Neplátce bez skupiny a bez ceny s DPH: jedna cena jako dřív.
        $rate = $groupHidden && $withVatHidden ? null : $this->vatRate($groupId);
        $pct = $rate?->pct !== null ? $this->pctText($rate->pct) : null;

        $groupHint = null;
        if ($rate !== null && !$groupHidden) {
            $groupHint = match (true) {
                $rate->pct !== null && $rate->fromGroup => $this->formText(
                    'economy.items.formTexts', 'item.vatGroupToday', 'Today: {code} — {pct} %.',
                    ['code' => (string) $rate->code, 'pct' => (string) $pct],
                ),
                $rate->pct !== null => $this->formText(
                    'economy.items.formTexts', 'item.vatGroupNone', 'Without a group the prices are converted at the standard rate ({pct} %).',
                    ['pct' => (string) $pct],
                ),
                $rate->reason === ItemVatRateResult::NO_RATE => $this->formText(
                    'economy.items.formTexts', 'item.vatGroupNoRate', 'VAT code {code} has no rate today — the prices are not converted.',
                    ['code' => (string) $rate->code],
                ),
                $rate->fromGroup => $this->formText(
                    'economy.items.formTexts', 'item.vatGroupNoCode', 'The group has no VAT code today — the prices are not converted.',
                ),
                default => null,
            };
        }

        $noVatHint = null;
        $withVatHint = null;
        $mismatch = null;
        if ($rate?->pct !== null) {
            if ($noVat === null && $withVat !== null) {
                $noVatHint = $this->formText(
                    'economy.items.formTexts', 'item.priceComputed', 'Computed: {price} at {pct} % — shown only, not saved.',
                    ['price' => (string) SubtableCellFormatter::price(ItemPrice::noVat($withVat, $rate->pct)), 'pct' => (string) $pct],
                );
            } elseif ($noVat !== null && $withVat === null && !$withVatHidden) {
                $withVatHint = $this->formText(
                    'economy.items.formTexts', 'item.priceComputed', 'Computed: {price} at {pct} % — shown only, not saved.',
                    ['price' => (string) SubtableCellFormatter::money(ItemPrice::withVat($noVat, $rate->pct)), 'pct' => (string) $pct],
                );
            } elseif ($noVat !== null && $withVat !== null && !ItemPrice::matches($noVat, $withVat, $rate->pct)) {
                $mismatch = $this->formText(
                    'economy.items.formTexts', 'item.priceMismatch', 'The two prices do not match at {pct} %: the price without VAT gives {withVat} with VAT. Both are saved as entered.',
                    ['pct' => (string) $pct, 'withVat' => (string) SubtableCellFormatter::money(ItemPrice::withVat($noVat, $rate->pct))],
                );
            }
        }

        $tab = $tab
            ->select(
                'vat_group',
                options: $this->resolveVatGroupOptions($groupId),
                triggers: 'reload',
                required: false,
                hidden: $groupHidden,
                hint: $groupHint,
            )
            ->number('sales_price_no_vat', hint: $noVatHint, triggers: $withVatHidden ? null : 'reload')
            ->number('sales_price_with_vat', hidden: $withVatHidden, hint: $withVatHint, triggers: 'reload');

        if ($mismatch !== null) {
            $tab = $tab->content([['type' => 'notice', 'tone' => 'warning', 'text' => $mismatch]]);
        }
        return $tab;
    }

    /** Cena z dat formuláře; prázdná nebo nečíselná hodnota = `null`. */
    private static function priceOrNull(mixed $value): ?float
    {
        return $value !== null && $value !== '' && is_numeric($value) ? (float) $value : null;
    }

    /** Sazba, kterou se dnes přepočítávají ceny položky; `null` bez databáze nebo konfigurace. */
    private function vatRate(int $groupId): ?ItemVatRateResult
    {
        if ($this->db === null || $this->config === null) {
            return null;
        }
        $rates = new VatRateResolver($this->config);
        return new ItemVatRate(new VatGroupResolver($this->db, $rates), $rates)
            ->at($groupId > 0 ? $groupId : null, $this->dsConfig?->getCountry() ?? 'cz', $this->today());
    }

    private function pctText(float $pct): string
    {
        return new VatCodeTexts(new VatRateResolver($this->config), $this->language)->formatPct($pct);
    }

    /** Neplátce (#223 U6): `economy.vatAgenda` je výslovně vypnutá. */
    protected function vatAgendaDisabled(): bool
    {
        return $this->db !== null
            && (new SettingsStore($this->db))->get('economy.vatAgenda') === false;
    }

    /** Dnešek v zóně zdroje dat (přepsatelné v testech). */
    protected function today(): string
    {
        return date('Y-m-d');
    }

    /**
     * Živé daňové skupiny, základní první; skupina, kterou položka už nese,
     * je v nabídce i z archivu.
     *
     * @return list<array{value: int, label: string}>
     */
    private function resolveVatGroupOptions(int $currentId): array
    {
        if ($this->db === null) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT `id`, `name` FROM `' . VatGroupDocument::TABLE . '`'
            . ' WHERE `docState` IN %in OR `id` = %i'
            . ' ORDER BY `sort_order` ASC, `name` ASC, `id` ASC',
            VatGroupDocument::LIVE_STATES,
            $currentId,
        );
        $options = [];
        foreach ($rows as $row) {
            $options[] = ['value' => (int) $row['id'], 'label' => (string) $row['name']];
        }
        return $options;
    }

    public function buildHeaderInfo(array $data): ?FormHeaderInfo
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            return null;
        }

        $info = [];

        $kindName = $this->resolveItemKindName((int) ($data['item_kind'] ?? 0));
        if ($kindName !== '') {
            $info[] = ['label' => 'Druh', 'value' => $kindName];
        }

        $code = trim((string) ($data['code'] ?? ''));
        if ($code !== '') {
            $info[] = ['label' => 'Kód', 'value' => $code];
        }

        $validity = $this->formatValidityRange(
            $data['valid_from'] ?? null,
            $data['valid_to'] ?? null,
        );
        if ($validity !== '') {
            $info[] = ['label' => 'Platí', 'value' => $validity];
        }

        return new FormHeaderInfo(
            title: $name,
            info: $info,
            icon: 'box',
        );
    }

    /**
     * Resolvuje jméno druhu položky z FK item_kind. Vrací prázdný string,
     * pokud druh není vybraný, není DB k dispozici, nebo druh již neexistuje
     * (referenční integrita je aplikační). Archivované druhy (`docState=70`)
     * se schválně nefiltrují — položka může být v archivovaném druhu a uživatel
     * to pořád potřebuje vidět.
     */
    protected function resolveItemKindName(int $kindId): string
    {
        if ($kindId === 0 || $this->db === null) {
            return '';
        }
        $row = $this->db->fetchRow(
            'SELECT `name` FROM `economy_items_kinds` WHERE `id` = %i',
            $kindId,
        );
        if (!is_array($row) || empty($row['name'])) {
            return '';
        }
        return trim((string) $row['name']);
    }

    /**
     * Formátuje rozsah platnosti položky pro subtitle hlavičky:
     *   - oba data:   „14.05.2024 – 31.12.2024"
     *   - jen od:     „od 14.05.2024"
     *   - jen do:     „do 31.12.2024"
     *   - ani jedno:  prázdný string (volající pak položku v info vynechá)
     */
    protected function formatValidityRange(mixed $validFrom, mixed $validTo): string
    {
        $from = $this->formatDate($validFrom) ?? '';
        $to   = $this->formatDate($validTo) ?? '';

        if ($from !== '' && $to !== '') {
            return $from . ' – ' . $to;
        }
        if ($from !== '') {
            return 'od ' . $from;
        }
        if ($to !== '') {
            return 'do ' . $to;
        }
        return '';
    }

    public function recalculate(string $changedColumn, array $data): RecalculateResult
    {
        if ($changedColumn === 'item_kind') {
            $this->deriveItemType($data);
        }

        $isNew = !isset($data['id']) || $data['id'] === null;
        return new RecalculateResult(
            $this->buildFormDefinition($data, $isNew),
            $data,
        );
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    private function resolveItemKindOptions(): array
    {
        if ($this->db === null) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT id, name FROM economy_items_kinds'
            . ' WHERE docState IN %in'
            . ' ORDER BY name ASC',
            ItemKinds::LIVE_STATES,
        );
        $options = [];
        foreach ($rows as $row) {
            $options[] = ['value' => (int) $row['id'], 'label' => (string) $row['name']];
        }
        return $options;
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    private function resolveUnitOptions(): array
    {
        if ($this->db === null) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT id, name, shortcut FROM core_units'
            . ' WHERE docState IN (10, 40, 80)'
            . ' ORDER BY name ASC',
        );
        $options = [];
        foreach ($rows as $row) {
            $name = (string) ($row['name'] ?? '');
            $shortcut = (string) ($row['shortcut'] ?? '');
            $label = $shortcut !== '' ? "{$name} ({$shortcut})" : $name;
            $options[] = ['value' => (int) $row['id'], 'label' => $label];
        }
        return $options;
    }

    /**
     * Options obsahových štítků z globální taxonomie core.exchange.contentTags.
     * Pořadí = pořadí v cfgItem souboru (klíč `order` je tam pro čitelnost).
     *
     * @return list<array{value: int|string, label: string}>
     */
    private function resolveContentTagOptions(): array
    {
        if ($this->config === null) {
            return [];
        }
        $cfgData = $this->config->cfgItem('core.exchange.contentTags');
        if (!is_array($cfgData)) {
            return [];
        }
        return EnumOptionsHelper::fromCfgData($cfgData, 'enumString', 'core.exchange.contentTags');
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    private function resolveItemTypeOptions(): array
    {
        if ($this->config === null) {
            return [];
        }
        $cfgData = $this->config->cfgItem('economy.items.itemTypes');
        if (!is_array($cfgData)) {
            return [];
        }
        $options = [];
        foreach ($cfgData as $key => $entry) {
            if (is_array($entry) && isset($entry['name'])) {
                $options[] = ['value' => (int) $key, 'label' => (string) $entry['name']];
            }
        }
        return $options;
    }
}
