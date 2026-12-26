<?php

declare(strict_types=1);

namespace Shipard\Module\Docs\Core\Defaults;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Docs\Core\DocHeadVatContext;
use Shipard\Module\Docs\Core\DocRowOperationRules;
use Shipard\Module\Docs\Core\VatRateDates;
use Shipard\Module\Economy\Items\ItemPrice;
use Shipard\Module\Economy\Items\VatGroupResolver;
use Shipard\Module\World\Vat\VatRateResolver;

/**
 * Výchozí hodnoty řádku nového dokladu (#166 D40, D42, D43) — jedno místo
 * pro formulář řádku (`DocRowsForm`) i pro pokyn výměnného formátu
 * (`DocumentApplier`). Pracuje nad sloupci `docs_core_rows` a kontextem
 * hlavičky z `DocHeadVatContext` (uložená hlavička i data hlavičky, která
 * ještě uložená není).
 *
 * **Kontrakt** je stejný jako u {@see DocHeadDefaults}: doplňuje se jen
 * sloupec, jehož klíč v datech **chybí**; přítomný klíč vyhrává i s hodnotou
 * `null` („záměrně prázdné“, D50).
 *
 * Týká se jen položkového řádku (`row_kind` 1); textový řádek výchozí
 * hodnoty nemá. Řádek kontace (strana `acc_side`, pohyb s `rowSide`)
 * dostane jen pohyb — částku a účet zadává uživatel přímo.
 *
 *  - **Pohyb** ({@see operationFor()}): u řádku s položkou mapa
 *    `docs.core.applyRowOperations` podle typu položky; u řádku bez položky
 *    a u typu dokladu bez záznamu v mapě první pohyb nabídky. Řádek
 *    s pohybem, který nese stranu (`rowSide`, účetní doklad), dál nic
 *    nedostane — částku zadává uživatel přímo.
 *  - **Obsah** (`$content`): text a jednotka z položky, množství 1, kód DPH
 *    ({@see vatCodeFor()}) a cena ({@see unitPriceFor()}). Importní mód
 *    obsah nedoplňuje (D49) — historický řádek by jinak tiše dostal cenu
 *    z dnešní karty položky a dnešní kód.
 *
 * **Kód DPH a cena z položky** (#223 D7, D8, D10, D12, U23–U26) mají pravidlo
 * jen tady — čte ho `apply()`, formulář řádku dokladu i řádek předpisu
 * periodické fakturace:
 *
 *  - kód: u **prodeje v tuzemsku** ({@see isDomesticSale()}) dává kód daňová
 *    skupina položky k zemi registrace DPH a datu sazby řádku; skupina bez
 *    kódu k datu nechává řádek výslovně bez kódu. Jinak první kód nabídky
 *    hlavičky (nikdy „Mimo DPH“);
 *  - cena: **nejdřív kód, potom cena** — doklad bere cenu položky podle
 *    svého režimu a chybějící dopočítá sazbou skutečného kódu řádku.
 *
 * Výchozí hodnota platí k datu sazby ve chvíli, kdy řádek vzniká. Že řádek
 * po změně data drží kód jiného období své skupiny, říká
 * {@see staleGroupCode()} (#223 U37) — nic nepřepisuje, jen to pojmenuje.
 */
final class DocRowDefaults
{
    /** Sloupce karty položky, které řádek čte ({@see item()}, {@see preload()}). */
    private const ITEM_COLUMNS = '`name`, `sales_price_no_vat`, `sales_price_with_vat`, `vat_group`, `unit`, `item_type`';

    /**
     * @var array<int, array{description: string, unit: ?int, item_type: ?int,
     *     price_no_vat: ?float, price_with_vat: ?float, vat_group: ?int}|null>
     */
    private array $itemCache = [];

    private ?VatRateResolver $rates = null;
    private ?VatGroupResolver $vatGroups = null;
    /** Neplátce (`economy.vatAgenda` výslovně vypnutá) — čte se jednou na instanci. */
    private ?bool $nonPayer = null;

    public function __construct(
        private readonly ?DataSourceConnection $db,
        private readonly ?ConfigRuntime $config,
    ) {
    }

    /**
     * Doplní chybějící sloupce řádku.
     *
     * @param array<string, mixed> $row sloupce řádku
     * @param array<string, mixed>|null $headContext {@see DocHeadVatContext}; null = hlavička není známá
     * @param bool $content doplnit obsah řádku (položka, množství, kód DPH); false = jen pohyb
     * @return list<string> doplněné sloupce
     */
    public function apply(array &$row, ?array $headContext, bool $content = true): array
    {
        if ((int) ($row['row_kind'] ?? 1) !== 1) {
            return [];
        }
        $filled = [];
        $item = $this->item($row['item'] ?? null);

        if (!array_key_exists('operation', $row)) {
            $operation = $this->operationFor($headContext, $item['item_type'] ?? null);
            if ($operation !== null) {
                $row['operation'] = $operation;
                $filled[] = 'operation';
            }
        }
        if (!$content || $this->isContation($row)) {
            return $filled;
        }

        // Kód před cenou (#223 U23): chybějící cena se dopočítává sazbou kódu,
        // který řádek skutečně nese — doplněného tady, nebo poslaného.
        // Skupina bez kódu k datu zapíše `null` a hlásí ho mezi doplněnými:
        // řádek je záměrně bez kódu a odpověď pokynu to má ukázat (D12).
        $vatCodeFilled = false;
        if (!array_key_exists('vat_code', $row) && self::headHasVat($headContext)) {
            $vatCode = $this->vatCodeFor($row, $headContext);
            if ($vatCode->code !== null || $vatCode->source === RowVatCodeSource::GroupWithoutCode) {
                $row['vat_code'] = $vatCode->code;
                $vatCodeFilled = true;
            }
        }

        // Výčet doplněných sloupců drží pořadí sloupců řádku, ne pořadí výpočtu.
        foreach (['description', 'unit_price', 'unit'] as $column) {
            if (array_key_exists($column, $row) || $item === null) {
                continue;
            }
            $value = $column === 'unit_price' ? $this->unitPriceFor($row, $headContext) : $item[$column];
            if ($value !== null) {
                $row[$column] = $value;
                $filled[] = $column;
            }
        }
        if (!array_key_exists('quantity', $row)) {
            $row['quantity'] = 1;
            $filled[] = 'quantity';
        }
        if ($vatCodeFilled) {
            $filled[] = 'vat_code';
        }

        return $filled;
    }

    /**
     * Sloupce, které by řádek dostal výchozí hodnotou, kdyby v něm chyběly —
     * stejné podmínky jako {@see apply()}: jen položkový řádek; obsah z karty
     * jen u řádku s položkou, kód DPH jen u hlavičky s DPH, řádek kontace
     * jen pohyb.
     *
     * Čte je export dokladu: prázdný sloupec z tohoto výčtu píše výslovným
     * `null` („záměrně prázdné“, D50), jinak by ho pokyn při načtení
     * doplnil a round-trip doklad změnil.
     *
     * @param array<string, mixed> $row sloupce řádku
     * @return list<string>
     */
    public function defaultableColumns(array $row, bool $headHasVat): array
    {
        if ((int) ($row['row_kind'] ?? 1) !== 1) {
            return [];
        }
        $columns = ['operation'];
        if ($this->isContation($row)) {
            return $columns;
        }
        if (!empty($row['item'])) {
            array_push($columns, 'description', 'unit_price', 'unit');
        }
        $columns[] = 'quantity';
        if ($headHasVat) {
            $columns[] = 'vat_code';
        }
        return $columns;
    }

    /**
     * Hodnoty, které řádek přebírá z karty položky: název jako text řádku
     * a jednotka; `item_type` pro výchozí pohyb; obě prodejní ceny
     * (`price_no_vat`, `price_with_vat` — jen vyplněné) a daňová skupina
     * (`vat_group`), ze kterých cenu a kód řádku určují
     * {@see unitPriceFor()} a {@see vatCodeFor()}. Null = položka neexistuje.
     *
     * Formulář jimi při výběru položky řádek **přepisuje** vždy, pokyn jimi
     * jen doplňuje, co payload neuvádí (D42).
     *
     * @return array{description: string, unit: ?int, item_type: ?int,
     *     price_no_vat: ?float, price_with_vat: ?float, vat_group: ?int}|null
     */
    public function item(mixed $itemId): ?array
    {
        $id = (int) ($itemId ?? 0);
        if ($id <= 0 || $this->db === null) {
            return null;
        }
        if (array_key_exists($id, $this->itemCache)) {
            return $this->itemCache[$id];
        }
        $row = $this->db->fetchRow(
            'SELECT ' . self::ITEM_COLUMNS . ' FROM `economy_items` WHERE `id` = %i',
            $id,
        );

        return $this->itemCache[$id] = $row !== null ? self::itemValues($row) : null;
    }

    /**
     * Načte položky řádků a jejich daňové skupiny hromadně — jeden dotaz na
     * položky, dva na skupiny, ať je řádků kolik chce. Volá ho kontrola
     * celého dokladu před {@see staleGroupCode()}; co už instance zná, se
     * znovu nenačítá.
     *
     * @param iterable<mixed> $rows řádky dokladu (sloupec `item`)
     */
    public function preload(iterable $rows): void
    {
        if ($this->db === null) {
            return;
        }
        $ids = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? (int) ($row['item'] ?? 0) : 0;
            if ($id > 0 && !array_key_exists($id, $this->itemCache)) {
                $ids[$id] = true;
            }
        }
        if ($ids !== []) {
            $ids = array_keys($ids);
            foreach ($ids as $id) {
                $this->itemCache[$id] = null;
            }
            foreach ($this->db->fetchAll(
                'SELECT `id`, ' . self::ITEM_COLUMNS . ' FROM `economy_items` WHERE `id` IN %in',
                $ids,
            ) as $item) {
                $this->itemCache[(int) $item['id']] = self::itemValues($item);
            }
        }

        $groups = [];
        foreach ($rows as $row) {
            $group = is_array($row) ? ($this->itemCache[(int) ($row['item'] ?? 0)]['vat_group'] ?? null) : null;
            if ($group !== null) {
                $groups[$group] = true;
            }
        }
        if ($groups !== []) {
            $this->vatGroups()?->preload(array_keys($groups));
        }
    }

    /**
     * @param array<string, mixed> $row řádek `economy_items` (sloupce {@see ITEM_COLUMNS})
     * @return array{description: string, unit: ?int, item_type: ?int,
     *     price_no_vat: ?float, price_with_vat: ?float, vat_group: ?int}
     */
    private static function itemValues(array $row): array
    {
        // Cena 0 na kartě = nevyplněná (řádek by jinak dostal cenu 0 místo prázdné).
        $price = static fn (mixed $value): ?float => (float) ($value ?? 0) !== 0.0 ? (float) $value : null;

        return [
            'description'    => (string) ($row['name'] ?? ''),
            'unit'           => !empty($row['unit']) ? (int) $row['unit'] : null,
            'item_type'      => isset($row['item_type']) && $row['item_type'] !== '' ? (int) $row['item_type'] : null,
            'price_no_vat'   => $price($row['sales_price_no_vat'] ?? null),
            'price_with_vat' => $price($row['sales_price_with_vat'] ?? null),
            'vat_group'      => !empty($row['vat_group']) ? (int) $row['vat_group'] : null,
        ];
    }

    /**
     * Kód DPH, který řádku dává jeho položka v kontextu hlavičky (#223 D8,
     * D10, D12) — čte ho {@see apply()} i formulář řádku.
     *
     * **Prodej v tuzemsku** ({@see isDomesticSale()}) a položka s daňovou
     * skupinou: kód skupiny k zemi registrace DPH a datu sazby řádku
     * (`VatRateDates::lineDate()`). Skupina, která k datu kód nemá — i
     * skupina, kterou číselník nezná —, nedosazuje nic: výsledek je výslovně
     * „bez kódu“. Jinak (položka bez skupiny, řádek bez položky, přijatý
     * doklad, plnění do EU a třetích zemí, řádek bez data sazby) první kód
     * nabídky hlavičky jako dřív. Hlavička bez DPH kód nedává žádný.
     *
     * Kód skupiny se proti nabídce hlavičky neověřuje — kód bez sazby
     * k datu řádek dostane a hlásí ho validace (`vat_rate_missing`).
     *
     * @param array<string, mixed> $row sloupce řádku (`item`, při zdroji 2 `vat_rate_date`)
     * @param array<string, mixed>|null $headContext {@see DocHeadVatContext}
     */
    public function vatCodeFor(array $row, ?array $headContext): RowVatCode
    {
        if (!self::headHasVat($headContext)) {
            return RowVatCode::default(null);
        }
        $vatGroup = $this->item($row['item'] ?? null)['vat_group'] ?? null;
        $date = VatRateDates::lineDate($headContext, $row, $this->config);
        $resolver = $this->vatGroups();

        if ($vatGroup !== null && $date !== null && $resolver !== null && self::isDomesticSale($headContext)) {
            $resolution = $resolver->resolve($vatGroup, (string) $headContext['country'], $date);
            return $resolution->hasCode()
                ? RowVatCode::fromGroup((string) $resolution->code, $vatGroup, $date)
                : RowVatCode::groupWithoutCode($vatGroup, $date);
        }
        return RowVatCode::default($this->firstOfferedVatCode($row, $headContext));
    }

    /**
     * Nese řádek kód DPH, který jeho daňová skupina dávala k **jinému datu**
     * (#223 U37, U38)? Jediné místo pravidla — čte ho kontrola dokladu
     * (`vat_code_group_changed`) i nápověda pole Kód DPH; vlastní podmínky
     * nemají. Čte jen to, co řádek a hlavička právě nesou, ne co se změnilo:
     * nález trvá, dokud se řádek neopraví.
     *
     * Nález je, když zároveň:
     *
     *  - jde o položkový řádek prodeje v tuzemsku s položkou, která má
     *    daňovou skupinu (o kódu rozhoduje skupina — {@see vatCodeFor()});
     *  - skupina k datu sazby řádku dává **jiný kód**, nebo žádný;
     *  - kód řádku je kód, který **tatáž skupina dává v jiném období** v téže
     *    zemi. Kód, který skupina nedává nikdy, zvolil uživatel a nález nemá.
     *
     * Bez zdvojení (U38): řádek bez kódu hlásí jen `vat_code_missing` a kód
     * bez sazby k datu jen `vat_rate_missing` — tady nález nemají. Textový
     * a kontační řádek také ne.
     *
     * @param array<string, mixed> $row sloupce řádku (`item`, `vat_code`, při zdroji 2 `vat_rate_date`)
     * @param array<string, mixed>|null $headContext {@see DocHeadVatContext}
     * @return RowVatCode|null co skupina dává k datu sazby řádku — skupina,
     *     datum a očekávaný kód (`null` = skupina k datu kód nemá); `null` = bez nálezu
     */
    public function staleGroupCode(array $row, ?array $headContext): ?RowVatCode
    {
        if ((int) ($row['row_kind'] ?? 1) !== 1 || empty($row['item']) || $this->isContation($row)) {
            return null;
        }
        $current = trim((string) ($row['vat_code'] ?? ''));
        if ($current === '') {
            return null;
        }
        $expected = $this->vatCodeFor($row, $headContext);
        if (!$expected->decidedByGroup() || $expected->code === $current) {
            return null;
        }
        $country = (string) ($headContext['country'] ?? '');
        $rates = $this->rates();
        if ($rates === null || VatRateDates::pct($rates, $country, $current, $expected->date) === null) {
            return null;
        }
        return $this->vatGroups()?->givesCodeEver((int) $expected->vatGroup, $country, $current) === true
            ? $expected
            : null;
    }

    /** Název daňové skupiny pro text nálezu; `null` = skupina v číselníku není. */
    public function vatGroupName(int $vatGroupId): ?string
    {
        return $this->vatGroups()?->name($vatGroupId);
    }

    /**
     * Cena za jednotku, kterou řádek přebírá z položky (#223 D7, U23–U26) —
     * podle režimu DPH hlavičky, směru a místa plnění a **skutečného kódu
     * řádku** (`vat_code` v `$row`, k datu sazby řádku). Null = položka
     * cenu pro tento řádek nemá (i řádek bez položky).
     *
     *  - **Doklad Bez DPH** (U26): cena bez DPH; není-li vyplněná, vezme
     *    neplátce (`economy.vatAgenda === false`) cenu s DPH — jinou nemá —,
     *    u plátce zůstane prázdná. Nic se nepočítá.
     *  - **Mimo prodej v tuzemsku** (U25): cena bez DPH, je-li vyplněná. Nic
     *    se nepočítá.
     *  - **Prodej v tuzemsku:** režim ze základu a kód, u kterého odběratel
     *    daň neplatí (`noPayTax`, U24 — celá cena řádku je základ), berou cenu
     *    bez DPH; režim z ceny celkem cenu s DPH. Chybějící se dopočítá
     *    z druhé sazbou kódu řádku ({@see ItemPrice}); „Mimo DPH“ je sazba 0.
     *    Řádek bez kódu a kód bez sazby k datu nic nepočítají — řádek pak
     *    dostane cenu svého režimu, jen je-li na položce vyplněná přímo.
     *
     * @param array<string, mixed> $row sloupce řádku (`item`, `vat_code`, při zdroji 2 `vat_rate_date`)
     * @param array<string, mixed>|null $headContext {@see DocHeadVatContext}; null = jako doklad Bez DPH
     */
    public function unitPriceFor(array $row, ?array $headContext): ?float
    {
        $item = $this->item($row['item'] ?? null);
        if ($item === null) {
            return null;
        }
        $noVat = $item['price_no_vat'];
        $withVat = $item['price_with_vat'];

        if (!self::headHasVat($headContext)) {
            return $noVat ?? ($this->isNonPayer() ? $withVat : null);
        }
        if (!self::isDomesticSale($headContext)) {
            return $noVat;
        }

        $country = (string) $headContext['country'];
        $code = trim((string) ($row['vat_code'] ?? ''));
        $definition = $code !== '' ? $this->vatCodeDefinition($country, $code) : null;
        // Režim 1 = ze základu; ostatní hodnoty počítá doklad shora (DocRowCalculator).
        $wantsWithVat = (int) ($headContext['vat_mode'] ?? 0) !== 1 && empty($definition['noPayTax']);

        [$direct, $other] = $wantsWithVat ? [$withVat, $noVat] : [$noVat, $withVat];
        if ($direct !== null || $other === null) {
            return $direct;
        }
        $pct = $this->vatPct($country, $code, $definition, VatRateDates::lineDate($headContext, $row, $this->config));
        if ($pct === null) {
            return null;
        }
        return $wantsWithVat ? ItemPrice::withVat($other, $pct) : ItemPrice::noVat($other, $pct);
    }

    /**
     * Prodej v tuzemsku (#223 D10): doklad směru výstup s místem plnění
     * tuzemsko a známou zemí registrace DPH. Jen tam platí daňová skupina
     * položky a dopočet ceny.
     *
     * @param array<string, mixed>|null $headContext
     */
    public static function isDomesticSale(?array $headContext): bool
    {
        return $headContext !== null
            && ($headContext['direction'] ?? null) === 'output'
            && ($headContext['place'] ?? null) === 'domestic'
            && !empty($headContext['country']);
    }

    /**
     * Výchozí pohyb řádku. **S položkou:** mapa `docs.core.applyRowOperations`
     * typu dokladu podle typu položky, pro typ mimo mapu její `default`.
     * **Bez položky**, u typu dokladu bez záznamu v mapě a když mapa ukazuje
     * na pohyb, který doklad nenabízí: první pohyb nabídky
     * ({@see operationOptions()}). Null bez nabídky.
     *
     * Výchozí pohyb mapy (`default`) se řádku bez položky nedává záměrně:
     * u přijaté faktury je to *Účetní položka*, která bez položky nejde
     * potvrdit (`item_required_for_acc_entry`) — řádek jen s textem a cenou
     * by tak nikdy nešel dát do V pořádku. Návrh z pošty si `default` drží
     * (`DocumentApplier::defaultRowOperationsForApply()`), tam ho doplňuje
     * obohacení o účetní položku.
     *
     * @param array<string, mixed>|null $headContext
     * @param int|null $itemType `economy.items.itemTypes`; null = řádek bez položky
     */
    public function operationFor(?array $headContext, ?int $itemType): ?string
    {
        $offered = array_column($this->operationOptions($headContext), 'value');
        if ($offered === []) {
            return null;
        }
        if ($itemType !== null) {
            $map = $this->operationMap((string) ($headContext['doc_type'] ?? ''));
            $code = $map['byItemType'][(string) $itemType] ?? ($map['default'] ?? null);
            if (is_string($code) && in_array($code, $offered, true)) {
                return $code;
            }
        }
        return $offered[0];
    }

    /**
     * Je pohyb „automatický“ — prázdný, nebo takový, jaký by řádek dostal
     * bez zásahu uživatele (hodnota mapy typu dokladu, první pohyb nabídky)?
     * Formulář podle toho pozná, zda smí pohyb při výběru položky přenastavit;
     * ručně zvolený zvláštní pohyb (odpočet zálohy, majetek) zůstává.
     *
     * @param array<string, mixed>|null $headContext
     */
    public function isAutomaticOperation(?array $headContext, string $operation): bool
    {
        if ($operation === '') {
            return true;
        }
        $map = $this->operationMap((string) ($headContext['doc_type'] ?? ''));
        $automatic = array_values(is_array($map['byItemType'] ?? null) ? $map['byItemType'] : []);
        $automatic[] = $map['default'] ?? null;
        $automatic[] = $this->operationOptions($headContext)[0]['value'] ?? null;
        return in_array($operation, $automatic, true);
    }

    /**
     * Nabídka pohybů podle `doc_type` hlavičky (a u pokladního dokladu podle
     * `cash_dir` — pohyb s `cashDir` se nabízí jen pro shodný směr), řazená
     * podle `docTypes[docType].order` vzestupně. `name` z cfgItem je už
     * lokalizované compiled configem.
     *
     * Systémové operace zakládá jen služba (assets D48) — v nabídce nejsou,
     * leda jako operace právě zobrazeného řádku (`$currentOperation`).
     *
     * @param array<string, mixed>|null $headContext
     * @return list<array{value: string, label: string}>
     */
    public function operationOptions(?array $headContext, string $currentOperation = ''): array
    {
        $docType = (string) ($headContext['doc_type'] ?? '');
        $cfg = $this->operations();
        if ($docType === '' || $cfg === []) {
            return [];
        }
        $cashDir = (int) ($headContext['cash_dir'] ?? 0);

        $entries = [];
        foreach ($cfg as $key => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $docTypeAttrs = $entry['docTypes'][$docType] ?? null;
            if (!is_array($docTypeAttrs)) {
                continue;
            }
            if (isset($docTypeAttrs['cashDir']) && (int) $docTypeAttrs['cashDir'] !== $cashDir) {
                continue;
            }
            if (!empty($entry['system']) && (string) $key !== $currentOperation) {
                continue;
            }
            $entries[] = [
                'value' => (string) $key,
                'label' => (string) ($entry['name'] ?? $key),
                'order' => (int) ($docTypeAttrs['order'] ?? 0),
            ];
        }
        usort($entries, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_map(
            static fn (array $e): array => ['value' => $e['value'], 'label' => $e['label']],
            $entries,
        );
    }

    /**
     * Řádek kontace: nese stranu (`acc_side`), nebo pohyb se stranou
     * (`rowSide`). Obsah z položky, množství ani kód DPH nedostává.
     *
     * @param array<string, mixed> $row
     */
    private function isContation(array $row): bool
    {
        return ($row['acc_side'] ?? null) !== null || $this->hasRowSide((string) ($row['operation'] ?? ''));
    }

    /** Nese pohyb stranu účtování na řádku (`rowSide` — kontační řádek účetního dokladu)? */
    public function hasRowSide(string $operation): bool
    {
        $entry = $this->operations()[$operation] ?? null;
        return DocRowOperationRules::entryHasRowSide(is_array($entry) ? $entry : null);
    }

    /**
     * Má hlavička DPH (`vat_mode` ≠ 0)? Bez kontextu hlavičky ne.
     *
     * @param array<string, mixed>|null $headContext
     */
    public static function headHasVat(?array $headContext): bool
    {
        return $headContext !== null && (int) ($headContext['vat_mode'] ?? 0) !== 0;
    }

    /**
     * První kód nabídky hlavičky k datu sazby řádku — nikdy „Mimo DPH“
     * (#164 U4): je v nabídce poslední, a kdyby byl jediný, zůstane řádek
     * bez kódu.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $headContext
     */
    private function firstOfferedVatCode(array $row, ?array $headContext): ?string
    {
        $options = DocHeadVatContext::vatCodeOptions(
            $headContext,
            $this->config,
            $headContext !== null ? VatRateDates::lineDate($headContext, $row, $this->config) : null,
            includeOutOfScope: false,
        );
        return $options !== [] ? (string) $options[0]['value'] : null;
    }

    /**
     * Sazba kódu řádku k datu pro dopočet ceny: „Mimo DPH“ je 0 (cena s DPH
     * se rovná ceně bez DPH), řádek bez kódu, neznámý kód a kód bez sazby
     * k datu `null` — nic se nepočítá (#223 U23).
     *
     * @param array<string, mixed>|null $definition definice kódu
     */
    private function vatPct(string $country, string $code, ?array $definition, ?string $date): ?float
    {
        if ($definition === null) {
            return null;
        }
        if (VatRateResolver::isOutOfScopeDefinition($definition)) {
            return 0.0;
        }
        $rates = $this->rates();
        return $rates !== null ? VatRateDates::pct($rates, $country, $code, $date) : null;
    }

    /** @return array<string, mixed>|null definice kódu DPH země; null = neznámý kód, země bez konfigurace */
    private function vatCodeDefinition(string $country, string $code): ?array
    {
        try {
            return $this->rates()?->getVatCode($country, $code);
        } catch (\LogicException) {
            return null;
        }
    }

    private function rates(): ?VatRateResolver
    {
        if ($this->rates === null && $this->config !== null) {
            $this->rates = new VatRateResolver($this->config);
        }
        return $this->rates;
    }

    /** Resolver daňových skupin; bez databáze nebo konfigurace `null` — skupina se pak nepoužije. */
    private function vatGroups(): ?VatGroupResolver
    {
        $rates = $this->rates();
        if ($this->vatGroups === null && $this->db !== null && $rates !== null) {
            $this->vatGroups = new VatGroupResolver($this->db, $rates);
        }
        return $this->vatGroups;
    }

    /** Neplátce: agenda DPH je výslovně vypnutá; nerozhodnutý klíč se chová jako plátce. */
    private function isNonPayer(): bool
    {
        return $this->nonPayer ??= $this->db !== null
            && (new SettingsStore($this->db))->get('economy.vatAgenda') === false;
    }

    /** @return array<string, mixed> `docs.core.rowOperations` */
    private function operations(): array
    {
        $cfg = $this->config?->cfgItem('docs.core.rowOperations');
        return is_array($cfg) ? $cfg : [];
    }

    /** @return array<string, mixed> záznam `docs.core.applyRowOperations` typu dokladu; bez něj prázdný */
    private function operationMap(string $docType): array
    {
        $cfg = $this->config?->cfgItem('docs.core.applyRowOperations');
        return is_array($cfg) && is_array($cfg[$docType] ?? null) ? $cfg[$docType] : [];
    }
}
