<?php

declare(strict_types=1);

namespace Shipard\Module\Docs\Core;

use Shipard\Core\Accounting\JournalDimension;
use Shipard\Core\Accounting\JournalDimensionSet;
use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\TabBuilder;
use Shipard\Core\Form\RecalculateResult;
use Shipard\Core\Form\SubtableCellFormatter;
use Shipard\Core\Form\TableForm;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Docs\Core\Defaults\DocRowDefaults;
use Shipard\Module\Docs\Core\Defaults\RowVatCode;
use Shipard\Module\Docs\Core\Defaults\RowVatCodeSource;
use Shipard\Module\Economy\Items\VatGroupDocument;
use Shipard\Module\World\Vat\VatRateResolver;

/**
 * Sub-form for docs_core_rows (Phase 3).
 *
 * Loads parent header context (vat_registration → country, doc_type →
 * direction, vat_place, effective_rate_date = VAT rate date of the document
 * (`VatRateDates::headDate`),
 * vat_mode, doc_currency) on every render in order to filter VAT codes and
 * resolve vat_pct.
 *
 * Cena, základ, DPH a celkem řádku se přepočítávají živě při každém
 * recalculate stejným kódem jako při uložení (`DocRowCalculator`, #71) —
 * viz applyLiveCalculation.
 *
 * Výběr položky přepisuje text, jednotku, kód DPH a cenu řádku (#223 U21–
 * U23): kód dává daňová skupina položky, cenu režim dokladu — obojí
 * z `DocRowDefaults`, stejně jako pokynu. Ruční změna kódu cenu nemění.
 */
class DocRowsForm extends TableForm
{
    /** Sloupec karty majetku na řádku (extension economy.assets, vlajka `rowAsset`). */
    private const ASSET_COLUMN = 'asset';

    /** Společná pravidla výchozích hodnot řádku — viz rowDefaults(). */
    private ?DocRowDefaults $rowDefaults = null;

    /**
     * Výchozí hodnoty řádku nového dokladu — společné s pokynem výměnného
     * formátu (#166 D40, D42, D43).
     */
    private function rowDefaults(): DocRowDefaults
    {
        return $this->rowDefaults ??= new DocRowDefaults($this->db, $this->config);
    }

    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $headContext = $this->loadHeadContext($data['doc_head'] ?? null);

        $rowKind = (int) ($data['row_kind'] ?? 1);
        $isText = $rowKind === 0;
        $headHasVat = $this->headHasVat($headContext);

        // Systémovou operaci (asset.*) nabídka nezná; uložený řádek s ní ji
        // dostane, aby select ukázal název — řádek je pak celý read-only.
        $operationOptions = $this->buildOperationOptions($headContext, (string) ($data['operation'] ?? ''));

        if ($isNew) {
            $data['row_kind'] = $rowKind;
            if (!isset($data['price_calc_mode'])) {
                $data['price_calc_mode'] = 0;
            }
        }

        // Kontační řádek účetního dokladu: operace s deklarovanou vlajkou
        // `rowSide` (1 = strana na řádku, protějšek sideSrc: "row" předpisu;
        // 0 = strany fixní z kroků předpisu — kurzové rozdíly). Vlastní layout
        // bez položkového bloku; faktury — včetně operací s přímým účtem
        // (zálohy, majetek), kde stranu určuje krok předpisu — jdou položkovou
        // větví níže.
        $opAttrs = $this->resolveOperationAttrs((string) ($data['operation'] ?? ''));
        if (!$isText && $this->hasRowSideLayout($opAttrs)) {
            $rowAccount = $opAttrs['rowAccount'] ?? null;
            return $this->buildContationDefinition(
                $operationOptions,
                $opAttrs,
                $rowAccount !== null ? (string) $rowAccount : null,
                $headContext,
                (int) ($data['doc_head'] ?? 0),
            );
        }

        $showVat = $headHasVat && !$isText;
        // Datum sazby DPH řádku (#159 D5): vlastní pole jen při zdroji
        // „vlastní datum na řádcích“; nabídka kódů i předmětů plnění se řídí
        // datem sazby tohoto řádku (D7, U7).
        $rateDate = $this->rowRateDate($data, $headContext);
        $showRateDate = $showVat
            && (int) ($headContext['vat_rate_source'] ?? 0) === VatRateDates::SOURCE_ROWS;
        // Předmět plnění jen u kódu tuzemského přenesení (#89 D14) — po změně
        // kódu DPH (triggers: 'reload') se viditelnost přepočítá.
        $showSubject = $showVat
            && ReverseChargeSubjects::fieldVisible($headContext, $this->config, $data['vat_code'] ?? null);
        // Způsob výpočtu řídí, které cenové pole je read-only (#71): z ceny za
        // jednotku (0) se dopočítává Cena celkem, z celkové (1) Cena/jednotka.
        $calcMode = (int) ($data['price_calc_mode'] ?? 0);
        $directAccount = is_array($opAttrs)
            && ($opAttrs['rowAccount'] ?? null) === 'direct';

        $col = $this->tab('basic', 'Řádek')
            ->section()
                ->col()
                    ->select('row_kind',
                        options: $this->resolveCfgItemOptions('docs.core.rowKinds'),
                        triggers: 'reload',
                        required: true,
                    )
                    ->select('operation',
                        options: $operationOptions,
                        triggers: 'reload',
                        required: !$isText,
                        hidden: $isText,
                    );

        // Přímý účet (zálohy, majetek) nahrazuje položku — účet definuje
        // zaúčtování, položka by s ním soupeřila.
        if ($directAccount) {
            $col->lookup('account',
                table: 'economy_accounting_accounts',
                filter: ['account_level' => 4],
                placeholder: 'Hledat účet…',
                required: true,
            );
            // Karta majetku na řádku pořízení (rowAsset "optional", D61) —
            // jde ji z řádku rovnou založit.
            if (!empty($opAttrs['rowAsset'])) {
                $col->lookup(self::ASSET_COLUMN,
                    table: 'economy_assets_assets',
                    label: 'Majetek',
                    placeholder: 'Hledat kartu majetku…',
                    required: DocRowOperationRules::isAssetRequired($opAttrs),
                    editForm: true,
                    createForm: true,
                    // Nová karta se předvyplní z řádku a hlavičky (D62).
                    createDefaults: true,
                );
            }
        } else {
            $col->lookup('item',
                table: 'economy_items',
                placeholder: 'Hledat položku…',
                triggers: 'reload',
                hidden: $isText,
                editForm: true,
                createForm: true,
                editTriggers: true,
            );
        }

        $col->input('description');
        $this->appendDimensionFields($col, $opAttrs, $headContext, (int) ($data['doc_head'] ?? 0), hidden: $isText);

        $col
                    ->separator('Množství a cena', hidden: $isText)
                    // triggers: 'reload' na cenových polích = živý přepočet
                    // (applyLiveCalculation v recalculate, #71); NumberInput
                    // trigger spouští při opuštění pole (#24 B).
                    ->number('quantity', hidden: $isText, triggers: 'reload')
                    ->select('unit',
                        options: $this->resolveUnitOptions(),
                        hidden: $isText,
                    )
                    ->number('unit_price', hidden: $isText, readOnly: $calcMode === 1, triggers: 'reload')
                    ->number('total_price', hidden: $isText, readOnly: $calcMode === 0, triggers: 'reload')
                    ->select('price_calc_mode',
                        options: $this->resolveCfgItemOptions('docs.core.priceCalcModes'),
                        hidden: $isText,
                        triggers: 'reload',
                    )

                    ->separator('Sleva', hidden: $isText)
                    ->number('discount_pct', hidden: $isText, hint: 'Sleva v %', triggers: 'reload')
                    ->number('discount_amount', hidden: $isText, hint: 'Sleva absolutně', triggers: 'reload')

                    ->separator('DPH', hidden: !$showVat)
                    ->date(VatRateDates::COLUMN,
                        triggers: 'reload',
                        hidden: !$showRateDate,
                        hint: 'Prázdné = podle dokladu',
                    )
                    ->select('vat_code',
                        options: $this->buildVatCodeOptions($headContext, $data),
                        triggers: 'reload',
                        required: $showVat,
                        hidden: !$showVat,
                        hint: $showVat ? $this->vatCodeHint($data, $headContext) : null,
                    )
                    ->select(ReverseChargeSubjects::COLUMN,
                        options: ReverseChargeSubjects::options($headContext, $this->config, $rateDate),
                        required: $showSubject,
                        hidden: !$showSubject,
                    );
        // Procento DPH není pole formuláře (#159 D1) — odvozuje se z kódu
        // a data sazby; je vidět v popisku kódu a v živém pruhu. Vypočtené
        // vat_base / vat_amount / vat_total ukazuje živý pruh také
        // (buildLiveSummary). V $data dál žijí a save je pošle; autoritativně
        // je zapisuje persistRowComputedColumns.

        $this->appendRowIdentityFields($col, $opAttrs);

        // Pořadí řádku se needituje ručně: nový řádek dostane order_pos
        // automaticky (DocRowsDocument::beforeSave), přesun řeší šipky
        // v sub-tabulce (issue #53, fáze 3).

        return new FormDefinition(
            table: $this->table,
            title: 'Řádek dokladu',
            titleNew: 'Nový řádek',
            tabs: [$col->build()],
            liveSummary: $this->buildLiveSummary($data, $headContext),
        );
    }

    /**
     * Živý pruh součtů nad obsahem formuláře (`FormDefinition::$liveSummary`,
     * #71): Základ · DPH · Celkem <měna> z vat_* aktuálních $data. Sestavuje
     * se při každém buildFormDefinition (load i recalculate), takže na rozdíl
     * od header_info odráží neuložený stav; hlavička modalu zůstává uložený
     * stav. Bez DPH na hlavičce jen Celkem. Jen položkový řádek s vypočteným
     * celkem — jinak prázdné pole a klient nic nerenderuje.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $headContext
     * @return list<array{label: string, value: string}>
     */
    private function buildLiveSummary(array $data, ?array $headContext): array
    {
        if ((int) ($data['row_kind'] ?? 1) !== 1) {
            return [];
        }
        $total = SubtableCellFormatter::money($data['vat_total'] ?? null);
        if ($total === null) {
            return [];
        }
        $currency = strtoupper((string) ($headContext['doc_currency'] ?? ''));
        $totalLabel = $currency !== '' ? 'Celkem ' . $currency : 'Celkem';
        // Řádek „Mimo DPH“ není plnění (#164 D1) — základ ani daň nemá,
        // pruh ukazuje jen částku, jako na dokladu bez DPH.
        if (!$this->headHasVat($headContext)
            || VatLineScope::isOutOfScope($data, $this->resolveVatCodesForRow($headContext))
        ) {
            return [['label' => $totalLabel, 'value' => $total]];
        }
        // Procento se nezadává (#159 D1) — pruh ho ukazuje u částky daně.
        $pct = $data['vat_pct'] ?? null;
        $vatLabel = $pct !== null && $pct !== '' && !empty($data['vat_code'])
            ? 'DPH ' . DocHeadVatContext::formatPct((float) $pct) . ' %'
            : 'DPH';
        return [
            ['label' => 'Základ', 'value' => SubtableCellFormatter::money($data['vat_base'] ?? null) ?? '0,00'],
            ['label' => $vatLabel, 'value' => SubtableCellFormatter::money($data['vat_amount'] ?? null) ?? '0,00'],
            ['label' => $totalLabel, 'value' => $total],
        ];
    }

    /**
     * Definice formuláře pro kontační řádek účetního dokladu. Skrývá položkový
     * blok (množství/cena/sleva/DPH) a zobrazuje: stranu MD/DAL, částku, popis
     * a per-řádkovou saldo identitu dle vlajek operace. `price_calc_mode` je
     * skryté a fixní 1 (z celkové) — částka se zadává přímo, nedopočítává se.
     *
     * Vstup účtu/položky se zobrazí jen u operací s `rowAccount`
     * (`direct`/`item`). U saldokontních operací (`$rowAccount === null`) je
     * účet implicitní z kategorie účtovacího předpisu (311/321) — vstup se
     * nestaví.
     *
     * Select strany MD/DAL se zobrazí jen při `rowSide: 1`. Operace s
     * `rowSide: 0` (kurzové rozdíly) mají strany fixní z kroků předpisu —
     * řádek nese jen kladnou částku, směr určuje volba operace.
     *
     * @param list<array{value: string, label: string}> $operationOptions
     * @param array<string, mixed> $opAttrs
     * @param array<string, mixed>|null $headContext
     */
    private function buildContationDefinition(
        array $operationOptions,
        array $opAttrs,
        ?string $rowAccount,
        ?array $headContext,
        int $headId,
    ): FormDefinition {
        // Řádek se systémovou operací (asset.*) sestavila služba — jen k nahlédnutí.
        $system = !empty($opAttrs['system']);

        $section = $this->tab('basic', 'Řádek kontace')
            ->section()
                ->col()
                    ->select('row_kind',
                        options: $this->resolveCfgItemOptions('docs.core.rowKinds'),
                        triggers: 'reload',
                        required: true,
                        readOnly: $system,
                    )
                    ->select('operation',
                        options: $operationOptions,
                        triggers: 'reload',
                        required: true,
                        readOnly: $system,
                    );

        // Karta majetku (rowAsset, dimenze deníku) — sloupec z extension
        // economy.assets; v kontačním layoutu jen systémové operace asset.*.
        if (!empty($opAttrs['rowAsset'])) {
            $section->lookup(self::ASSET_COLUMN,
                table: 'economy_assets_assets',
                label: 'Majetek',
                required: DocRowOperationRules::isAssetRequired($opAttrs),
                readOnly: $system,
            );
        }

        if ($rowAccount === 'item') {
            $section->lookup('item',
                table: 'economy_items',
                filter: ['item_type' => 2],
                placeholder: 'Hledat účetní položku…',
                triggers: 'reload',
                required: true,
            );
        } elseif ($rowAccount === 'direct') {
            $section->lookup('account',
                table: 'economy_accounting_accounts',
                filter: ['account_level' => 4],
                placeholder: 'Hledat účet…',
                required: true,
                readOnly: $system,
            );
        }

        if (!empty($opAttrs['rowSide'])) {
            $section->select('acc_side',
                options: $this->resolveCfgItemOptions('docs.core.accSides'),
                required: true,
                readOnly: $system,
            );
        }

        $section
            ->number('total_price', label: 'Částka', required: true, readOnly: $system)
            ->input('description', readOnly: $system)
            ->number('price_calc_mode', hidden: true);

        $this->appendDimensionFields($section, $opAttrs, $headContext, $headId, readOnly: $system);
        $this->appendRowIdentityFields($section, $opAttrs);

        return new FormDefinition(
            table: $this->table,
            title: 'Řádek kontace',
            titleNew: 'Nový řádek kontace',
            tabs: [$section->build()],
        );
    }

    /**
     * Defaulty nového řádku z kontextu hlavičky (prefill `defaults[doc_head]`)
     * dává {@see DocRowDefaults} — stejné pravidlo doplní i pokyn výměnného
     * formátu, když je payload neuvádí (#166 D40):
     *  - pohyb = první pohyb nabídky typu dokladu (nejnižší order); u řádku
     *    s položkou podle mapy `docs.core.applyRowOperations` a typu položky
     *    — tu ale nový řádek většinou ještě nemá, přenastaví ho až výběr
     *    položky v recalculate,
     *  - Kód DPH = první z nabídky pro zemi registrace / směr / místo plnění
     *    hlavičky se sazbou k datu sazby (CZ tuzemsko → „Základní"), nikdy
     *    „Mimo DPH“ (#164 U4),
     *  - Množství = 1 (položkový řádek bez množství nemá v módu „z ceny za
     *    jednotku" cenu celkem — po výběru položky tak Cena celkem hned ukáže
     *    1 × cena).
     * Formulář přidává dopočet vat_pct stejnou cestou jako recalculate
     * (issue #60) a živý přepočet, aby vat_* byly konzistentní od prvního
     * zobrazení (#71).
     * Textový řádek nemá nic z toho; kontační řádek (rowSide) nemá DPH blok,
     * default by zapsal hodnotu do skrytého pole. Explicitní prefill vyhrává
     * a prefillnutý pohyb neblokuje ostatní defaulty.
     */
    public function applyNewRecordDefaults(array &$data): void
    {
        if ((int) ($data['row_kind'] ?? 1) !== 1) {
            return;
        }
        $headContext = $this->loadHeadContext($data['doc_head'] ?? null);

        // Prázdné pole = nezadáno; společná třída doplňuje jen chybějící klíč.
        foreach (['operation', 'vat_code', 'quantity'] as $column) {
            if (array_key_exists($column, $data) && ($data[$column] === null || $data[$column] === '')) {
                unset($data[$column]);
            }
        }
        $filled = $this->rowDefaults()->apply($data, $headContext);
        if (in_array('operation', $filled, true)) {
            $this->applyContationRowDefaults($data);
        }
        if ($this->hasRowSideLayout($this->resolveOperationAttrs((string) ($data['operation'] ?? '')))) {
            return;
        }
        $this->deriveVatPct($data, $headContext);
        $this->applyLiveCalculation($data, $headContext);
    }

    /**
     * Má hlavička DPH (vat_mode !== 0)? Bez kontextu hlavičky ne. Jediné
     * místo pravidla pro build i hook.
     *
     * @param array<string, mixed>|null $headContext
     */
    private function headHasVat(?array $headContext): bool
    {
        return DocRowDefaults::headHasVat($headContext);
    }

    /**
     * Datum sazby DPH řádku ({@see VatRateDates::lineDate()}): při zdroji
     * „vlastní datum na řádcích“ datum řádku, prázdné = automatika; jinak
     * datum sazby dokladu. Kontext hlavičky nese sloupce, ze kterých ho
     * pravidla určují. Bez kontextu null.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $headContext
     */
    private function rowRateDate(array $data, ?array $headContext): ?string
    {
        return $headContext !== null ? VatRateDates::lineDate($headContext, $data, $this->config) : null;
    }

    /**
     * Procento DPH řádku z kódu a data sazby řádku (#159 D1) — stejné
     * pravidlo jako při uložení (`VatRateDates::pct`). Procento se nezadává;
     * kód bez sazby k datu (uložený kód po změně data) ho nechává, jak je —
     * hlásí to validace při uložení. Sdílené hookem a recalculate.
     *
     * @param array<string, mixed>|null $headContext
     */
    private function deriveVatPct(array &$data, ?array $headContext): void
    {
        if ($headContext === null || empty($headContext['country']) || $this->config === null) {
            return;
        }
        $pct = VatRateDates::pct(
            new VatRateResolver($this->config),
            (string) $headContext['country'],
            $data['vat_code'] ?? null,
            $this->rowRateDate($data, $headContext),
        );
        if ($pct !== null) {
            $data['vat_pct'] = $pct;
        }
    }

    /**
     * Kontační řádek má `price_calc_mode = 1` (z celkové), aby
     * `calculateRowPrice` nepřepsal ručně zadanou `total_price` výpočtem
     * z množství × cena.
     */
    private function applyContationRowDefaults(array &$data): void
    {
        $attrs = $this->resolveOperationAttrs((string) ($data['operation'] ?? ''));
        if ($this->hasRowSideLayout($attrs)) {
            $data['price_calc_mode'] = 1;
        }
    }

    /**
     * Kontační layout = operace s deklarovanou vlajkou `rowSide` — účetní
     * doklad (cmnbkp). `rowSide: 1` = strana MD/DAL na řádku (protějšek
     * sideSrc: "row" předpisu); `rowSide: 0` = strany fixní z kroků předpisu
     * (kurzové rozdíly), select strany se nestaví. Operace s
     * `rowAccount`/`rowPartner`/`rowPaymentId` bez `rowSide` (zálohy,
     * majetek na fakturách) zůstávají v položkovém layoutu.
     *
     * @param array<string, mixed>|null $attrs
     */
    private function hasRowSideLayout(?array $attrs): bool
    {
        return DocRowOperationRules::entryHasRowSide($attrs);
    }

    /**
     * Pole analytických dimenzí deníku na řádku (`journalDimensions[].forms`
     * modulu dimenze, assets D59) — lookup do tabulky dimenze nad sloupcem
     * `rowColumn`. Typ dokladu a nastavení řeší `JournalDimensionSet::forForm`.
     * Řádek, který hodnotu nese sám (`rowFlag` dimenze — karta majetku
     * u operace s vlajkou `rowAsset`), má pole z layoutu operace (povinné /
     * nepovinné) a tady se nezdvojuje.
     *
     * @param array<string, mixed>|null $opAttrs
     * @param array<string, mixed>|null $headContext
     */
    private function appendDimensionFields(
        TabBuilder $col,
        ?array $opAttrs,
        ?array $headContext,
        int $headId,
        bool $hidden = false,
        bool $readOnly = false,
    ): void {
        $docType = (string) ($headContext['doc_type'] ?? '');
        if ($docType === '') {
            return;
        }
        $dimensions = JournalDimensionSet::fromConfig($this->config)->forForm(
            $docType,
            false,
            $this->db !== null ? new SettingsStore($this->db) : null,
        );
        foreach ($dimensions as $dimension) {
            if ($dimension->isOwnedByRow($opAttrs)) {
                continue;
            }
            $col->lookup($dimension->rowColumn,
                table: $dimension->table,
                label: $dimension->name,
                placeholder: $this->headDimensionPlaceholder($dimension, $headId),
                readOnly: $readOnly,
                hidden: $hidden,
            );
        }
    }

    /**
     * Placeholder pole dimenze: „Z hlavičky: MA0007 — Soustruh“, má-li
     * hlavička výchozí hodnotu (`headColumn`) — řádek bez vlastní ji zdědí
     * (assets D60). Hlavička bez hodnoty nebo dimenze bez `headColumn` = null.
     */
    private function headDimensionPlaceholder(JournalDimension $dimension, int $headId): ?string
    {
        if ($dimension->headColumn === null || $headId <= 0 || $this->db === null) {
            return null;
        }
        $columns = array_values(array_unique(['id', ...$dimension->labelColumns()]));
        $record = $this->db->fetchRow(
            'SELECT d.`' . implode('`, d.`', $columns) . '` FROM `' . $dimension->table . '` d'
            . ' JOIN `docs_core_heads` h ON h.`' . $dimension->headColumn . '` = d.`id`'
            . ' WHERE h.`id` = %i',
            $headId,
        );
        if ($record === null) {
            return null;
        }
        return 'Z hlavičky: ' . ($dimension->label($record) ?? '#' . (int) $record['id']);
    }

    /**
     * Per-řádková saldo identita dle vlajek operace (`rowPartner` /
     * `rowPaymentId`) — sdílené kontačním i položkovým layoutem. Bez vlajek
     * (běžné fakturní operace, text) nepřidá nic.
     *
     * @param array<string, mixed>|null $opAttrs
     */
    private function appendRowIdentityFields(TabBuilder $col, ?array $opAttrs): void
    {
        if (!is_array($opAttrs)) {
            return;
        }
        if (!empty($opAttrs['rowPartner']) || !empty($opAttrs['rowPaymentId'])) {
            $col->separator('Saldo identita');
        }
        if (!empty($opAttrs['rowPartner'])) {
            $col->lookup('partner',
                table: 'base_persons_persons',
                placeholder: 'Hledat partnera…',
            );
        }
        if (!empty($opAttrs['rowPaymentId'])) {
            $col
                ->input('payment_reference', label: 'Variabilní symbol')
                ->input('specific_symbol', label: 'Specifický symbol')
                ->input('constant_symbol', label: 'Konstantní symbol')
                ->date('due_date', label: 'Splatnost');
        }
    }

    /**
     * Atributy operace z cfgItem `docs.core.rowOperations` (vlajky rowPartner /
     * rowPaymentId / rowAccount). Null, když operace není známá.
     *
     * @return array<string, mixed>|null
     */
    private function resolveOperationAttrs(string $operation): ?array
    {
        if ($operation === '' || $this->config === null) {
            return null;
        }
        $cfg = $this->config->cfgItem('docs.core.rowOperations');
        if (!is_array($cfg)) {
            return null;
        }
        $entry = $cfg[$operation] ?? null;
        return is_array($entry) ? $entry : null;
    }

    public function recalculate(string $changedColumn, array $data): RecalculateResult
    {
        $headContext = $this->loadHeadContext($data['doc_head'] ?? null);

        if ($changedColumn === 'row_kind') {
            if ((int) ($data['row_kind'] ?? 1) !== 1) {
                $data['operation'] = null;
            } elseif (empty($data['operation'])) {
                $operation = $this->rowDefaults()->operationFor(
                    $headContext,
                    $this->rowDefaults()->item($data['item'] ?? null)['item_type'] ?? null,
                );
                if ($operation !== null) {
                    $data['operation'] = $operation;
                }
            }
        }

        if ($changedColumn === 'item' && !empty($data['item'])) {
            $item = $this->rowDefaults()->item($data['item']);
            if ($item !== null) {
                // Položka = řádek: název, jednotka, kód DPH a prodejní cena z položky
                // se vždy propisují do řádku (#166 D42 — pokyn jimi jen doplňuje, co
                // payload neuvádí). Platí pro výběr z dropdownu, vytvoření nové položky,
                // i edit existující položky (editTriggers: true na lookup). Uživatelské
                // úpravy unit_price (sleva) se řeší přes samostatná pole
                // discount_pct / discount_amount, ne přepisem unit_price.
                $data['description'] = $item['description'];
                if ($item['unit'] !== null) {
                    $data['unit'] = $item['unit'];
                }
                // Nejdřív kód, potom cena (#223 U23): chybějící cena se dopočítá
                // sazbou kódu, který řádek po výběru položky nese. Položka bez
                // ceny pro režim dokladu cenu řádku nemění.
                $this->applyItemVatCode($data, $headContext);
                $unitPrice = $this->rowDefaults()->unitPriceFor($data, $headContext);
                if ($unitPrice !== null) {
                    $data['unit_price'] = $unitPrice;
                }
                // Pohyb podle typu položky — jen když ho uživatel nezvolil sám:
                // prázdný a automatický pohyb se přenastaví, ručně zvolený
                // zvláštní pohyb (odpočet zálohy, majetek) zůstává.
                $current = (string) ($data['operation'] ?? '');
                if ($this->rowDefaults()->isAutomaticOperation($headContext, $current)) {
                    $operation = $this->rowDefaults()->operationFor($headContext, $item['item_type']);
                    if ($operation !== null && $operation !== $current) {
                        $data['operation'] = $operation;
                        $this->applyContationRowDefaults($data);
                    }
                }
            }
        }

        if ($changedColumn === 'vat_code') {
            // Kód bez přenesení předmět plnění nenese (#89 D7).
            if (!ReverseChargeSubjects::fieldVisible($headContext, $this->config, $data['vat_code'] ?? null)) {
                $data[ReverseChargeSubjects::COLUMN] = null;
            }
        }
        // Procento z kódu a data sazby řádku (#159 D1) — při změně kódu
        // i data řádku; vždy, je to idempotentní jako živý přepočet níž.
        $this->deriveVatPct($data, $headContext);

        // Kontační řádek (cmnbkp): při změně operace / typu řádku zajisti
        // price_calc_mode = 1, ať se ručně zadaná částka nepřepíše výpočtem.
        if ($changedColumn === 'operation' || $changedColumn === 'row_kind') {
            $this->applyContationRowDefaults($data);
        }

        // Živý přepočet vždy, ne per sloupec — je idempotentní a levný,
        // větvení podle sloupce by přineslo jen chyby z opomenutí.
        $this->applyLiveCalculation($data, $headContext);

        $isNew = !isset($data['id']) || $data['id'] === null || $data['id'] === '';
        return new RecalculateResult(
            $this->buildFormDefinition($data, $isNew),
            $data,
        );
    }

    /**
     * Kód DPH řádku po výběru položky (#223 U21, U22). Daňová skupina položky
     * kód řádku **přepíše** — i tím, že k datu sazby žádný nemá: řádek pak
     * zůstane bez kódu a nic se nedosazuje (D12). Dvě výjimky:
     *
     *  - položka bez skupiny (i každý doklad mimo prodej v tuzemsku) kód
     *    nemění — řádek smí zůstat s kódem předchozí položky a formulář na
     *    to upozorní ({@see vatCodeHint()});
     *  - kód, který daňová skupina nést nesmí (tuzemské přenesení daňové
     *    povinnosti — {@see VatRateResolver::itemVatCodes()}), zůstává: volí
     *    ho uživatel podle odběratele a oprava karty položky z řádku by ho
     *    jinak zahodila.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $headContext
     */
    private function applyItemVatCode(array &$data, ?array $headContext): void
    {
        $vatCode = $this->rowDefaults()->vatCodeFor($data, $headContext);
        if (!$vatCode->decidedByGroup()) {
            return;
        }
        $current = trim((string) ($data['vat_code'] ?? ''));
        if ($current !== '' && !$this->isItemVatCode($headContext, $current)) {
            return;
        }
        $data['vat_code'] = $vatCode->code;
    }

    /**
     * Nápověda pole Kód DPH u řádku prodeje v tuzemsku s položkou (#223 D12,
     * U22) — počítá se z toho, co řádek právě nese, ne z toho, co se stalo:
     *
     *  - kód, který skupina položky dávala k jinému datu sazby (#223 U41):
     *    tentýž důvod jako varování dokladu `vat_code_group_changed`
     *    ({@see DocRowDefaults::staleGroupCode()}) — po otevření řádku je
     *    jasné, co vybrat. Uložení řádku varování navíc nepřidává;
     *  - řádek bez kódu a daňová skupina položky k datu sazby kód nemá: proč
     *    je pole prázdné (název skupiny a datum);
     *  - položka bez skupiny a kód jiný než výchozí: výběr položky kód
     *    nezměnil, ať si ho uživatel zkontroluje. Kód, který skupina nést
     *    nesmí (přenesení daňové povinnosti), volí uživatel podle odběratele
     *    a nápovědu nedostává.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $headContext
     */
    private function vatCodeHint(array $data, ?array $headContext): ?string
    {
        if (empty($data['item']) || !DocRowDefaults::isDomesticSale($headContext)) {
            return null;
        }
        $item = $this->rowDefaults()->item($data['item']);
        if ($item === null) {
            return null;
        }
        $stale = $this->rowDefaults()->staleGroupCode($data, $headContext);
        if ($stale !== null) {
            return $this->staleGroupCodeHint($stale, $data, $headContext);
        }
        $vatCode = $this->rowDefaults()->vatCodeFor($data, $headContext);
        $current = trim((string) ($data['vat_code'] ?? ''));

        if ($vatCode->source === RowVatCodeSource::GroupWithoutCode) {
            if ($current !== '') {
                return null;
            }
            $group = $this->vatGroupName((int) $vatCode->vatGroup);
            return $group === null
                ? $this->formText(
                    'docs.core.formTexts',
                    'vatCode.groupUnknown',
                    'The tax group of the item no longer exists. Choose the VAT code yourself.',
                )
                : $this->formText(
                    'docs.core.formTexts',
                    'vatCode.groupNoCode',
                    'Tax group {group} has no VAT code at {date}. Choose the code yourself, or complete the group.',
                    ['group' => $group, 'date' => (string) $this->formatDate($vatCode->date)],
                );
        }
        if ($vatCode->source === RowVatCodeSource::Default
            && $item['vat_group'] === null
            && $current !== ''
            && $current !== (string) $vatCode->code
            && $this->isItemVatCode($headContext, $current)
        ) {
            return $this->formText(
                'docs.core.formTexts',
                'vatCode.itemWithoutGroup',
                'The item has no tax group, so selecting it did not change the VAT code. Check the code.',
            );
        }
        return null;
    }

    /**
     * Nápověda u kódu, který skupina položky dávala k jinému datu (U41) —
     * skupina, datum sazby řádku, kód skupiny k němu (nebo že žádný nemá)
     * a kód řádku, jmény kódů.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $headContext
     */
    private function staleGroupCodeHint(RowVatCode $expected, array $data, ?array $headContext): string
    {
        $codes = $this->resolveVatCodesForRow($headContext) ?? [];
        $label = static fn (string $code): string => (string) ($codes[$code]['fullName'] ?? $codes[$code]['name'] ?? $code);
        $params = [
            'group'   => (string) $this->rowDefaults()->vatGroupName((int) $expected->vatGroup),
            'date'    => (string) $this->formatDate($expected->date),
            'current' => $label(trim((string) ($data['vat_code'] ?? ''))),
        ];

        return $expected->code === null
            ? $this->formText(
                'docs.core.formTexts',
                'vatCode.groupChangedNoCode',
                'Tax group {group} has no VAT code at {date}, the row has {current}. Check the code.',
                $params,
            )
            : $this->formText(
                'docs.core.formTexts',
                'vatCode.groupChanged',
                'Tax group {group} gives the code {expected} at {date}, the row has {current}. Check the code.',
                $params + ['expected' => $label($expected->code)],
            );
    }

    /**
     * Smí kód nést daňová skupina položky ({@see VatRateResolver::itemVatCodes()})?
     * Bez země a konfigurace ne — kód se pak bere jako volba uživatele.
     *
     * @param array<string, mixed>|null $headContext
     */
    private function isItemVatCode(?array $headContext, string $vatCode): bool
    {
        if ($headContext === null || empty($headContext['country']) || $this->config === null) {
            return false;
        }
        return array_key_exists(
            $vatCode,
            (new VatRateResolver($this->config))->itemVatCodes((string) $headContext['country']),
        );
    }

    /** Název daňové skupiny pro nápovědu; `null` = skupina v číselníku není. */
    private function vatGroupName(int $vatGroupId): ?string
    {
        $row = $this->db?->fetchRow(
            'SELECT `name` FROM `' . VatGroupDocument::TABLE . '` WHERE `id` = %i',
            $vatGroupId,
        );
        $name = trim((string) ($row['name'] ?? ''));
        return $name !== '' ? $name : null;
    }

    /**
     * Živý přepočet řádku stejným kódem jako save (`DocRowCalculator`, #71):
     * cena podle způsobu výpočtu, základ / DPH / celkem podle DPH režimu
     * hlavičky. Volá se z recalculate (každý trigger) a z defaultů nového
     * řádku.
     *
     *  - Textový řádek dostane null jako při uložení (calculateRowPrice /
     *    calculateRowVat pro row_kind 0), aby ve skrytých polích nezůstaly
     *    a neuložily se zbytky z doby, kdy byl položkový.
     *  - Kontační řádek (rowSide) se přeskakuje: částka je zadaná ručně,
     *    price_calc_mode fixní 1 a žádné DPH — mód 1 by mu přepsal unit_price
     *    a computeVat zapsal vat_* do řádku bez DPH bloku.
     *  - `total_price` se zapisuje PŘED slevou (past P1) — sleva se promítne
     *    jen do vat_* přes net_total.
     *  - Bez kontextu hlavičky se počítá jako bez DPH (základ = celkem),
     *    stejně degradovaně jako save bez země.
     *
     * @param array<string, mixed>|null $headContext
     */
    private function applyLiveCalculation(array &$data, ?array $headContext): void
    {
        if ((int) ($data['row_kind'] ?? 1) !== 1) {
            $data['total_price'] = null;
            $data['vat_base']    = null;
            $data['vat_amount']  = null;
            $data['vat_total']   = null;
            return;
        }
        $opAttrs = $this->resolveOperationAttrs((string) ($data['operation'] ?? ''));
        if ($this->hasRowSideLayout($opAttrs)) {
            return;
        }

        $price = DocRowCalculator::computePrice($data);
        $data['unit_price']  = $price['unit_price'];
        $data['total_price'] = $price['total_price'];

        $vat = DocRowCalculator::computeVat(
            $price['net_total'],
            $data,
            (int) ($headContext['vat_mode'] ?? 0),
            $this->resolveVatCodesForRow($headContext),
        );
        $data['vat_base']   = $vat['vat_base'];
        $data['vat_amount'] = $vat['vat_amount'];
        $data['vat_total']  = $vat['vat_total'];
    }

    /**
     * Definice DPH kódů země registrace hlavičky pro živý výpočet. Volání je
     * shodné s `DocDocument::resolveVatCodesForDoc` — bez směru a místa,
     * `includeHidden: true` — jinak by noPayTax kódy vyšly ve formuláři jinak
     * než při uložení. `buildVatCodeOptions` filtruje pro nabídku a pro výpočet
     * se nepoužívá. Null bez země / configu / konfigurace země = výpočet bez
     * sémantiky kódů.
     *
     * @param array<string, mixed>|null $headContext
     * @return array<string, array<string, mixed>>|null
     */
    private function resolveVatCodesForRow(?array $headContext): ?array
    {
        if ($headContext === null || empty($headContext['country']) || $this->config === null) {
            return null;
        }
        try {
            return (new VatRateResolver($this->config))->getVatCodes(
                (string) $headContext['country'],
                direction: null,
                place: null,
                includeHidden: true,
            );
        } catch (\LogicException) {
            return null;
        }
    }

    /**
     * @return array{
     *     country: ?string,
     *     direction: ?string,
     *     place: string,
     *     vat_duzp: ?string,
     *     vat_rate_source: int,
     *     effective_rate_date: ?string,
     *     automatic_rate_date: ?string,
     *     vat_mode: int,
     *     doc_type: string,
     *     cash_dir: int,
     *     vat_place: int,
     *     doc_currency: string,
     * }|null
     */
    private function loadHeadContext(mixed $docHeadId): ?array
    {
        return DocHeadVatContext::load($this->db, $this->config, $docHeadId);
    }

    /**
     * Nabídka kódů DPH k datu sazby řádku, s procentem v popisku (#159 D7,
     * U9); uložený kód bez sazby k datu zůstává vidět s označením. „Mimo
     * DPH“ je poslední a bez procenta (#164 U3, U4).
     *
     * @param array<string, mixed>|null $context
     * @param array<string, mixed> $data řádek
     * @return list<array{value: string, label: string}>
     */
    private function buildVatCodeOptions(?array $context, array $data = [], bool $includeOutOfScope = true): array
    {
        return DocHeadVatContext::vatCodeOptions(
            $context,
            $this->config,
            $this->rowRateDate($data, $context),
            $data['vat_code'] ?? null,
            $this->formText('docs.core.formTexts', 'vatCode.noRate', '{label} — no rate at this date'),
            $includeOutOfScope,
        );
    }

    /** @return list<array{value: int, label: string}> */
    private function resolveUnitOptions(): array
    {
        if ($this->db === null) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT `id`, `name`, `shortcut` FROM `core_units`'
            . ' WHERE `docState` IN (10, 40, 80)'
            . ' ORDER BY `name` ASC',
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
     * Options pohybů podle `doc_type` hlavičky a směru pokladního dokladu,
     * řazené dle `docTypes[docType].order` — nabídku drží
     * {@see DocRowDefaults::operationOptions()}, protože z ní plyne i výchozí
     * pohyb nového řádku.
     *
     * @param array<string, mixed>|null $headContext
     * @return list<array{value: string, label: string}>
     */
    private function buildOperationOptions(?array $headContext, string $currentOperation = ''): array
    {
        return $this->rowDefaults()->operationOptions($headContext, $currentOperation);
    }

    /** @return list<array{value: int, label: string}> */
    private function resolveCfgItemOptions(string $cfgItemId): array
    {
        if ($this->config === null) {
            return [];
        }
        $cfg = $this->config->cfgItem($cfgItemId);
        if (!is_array($cfg)) {
            return [];
        }
        $options = [];
        foreach ($cfg as $key => $entry) {
            if (is_array($entry) && isset($entry['name'])) {
                $options[] = ['value' => (int) $key, 'label' => (string) $entry['name']];
            }
        }
        return $options;
    }
}
