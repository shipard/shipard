<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Export;

use Dibi\Connection;
use Shipard\Core\Accounting\JournalDimension;
use Shipard\Core\Accounting\JournalDimensionSet;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Time\LocalDateTime;
use Shipard\Module\Core\Exchange\Dataset\ExportedRecord;
use Shipard\Module\Core\Exchange\Dataset\RecordExporter;
use Shipard\Module\Core\Exchange\Dataset\ValueNormalizer as V;
use Shipard\Module\Core\Exchange\Document\RoundingModeNames;
use Shipard\Module\Core\Exchange\Resolve\ReferenceResolver;
use Shipard\Module\Docs\Core\Defaults\DocRowDefaults;
use Shipard\Module\Docs\Core\DocTypes;

/**
 * `docs_core_heads` (+ řádky, rekapitulace DPH) → `shpd.docs.document.v1`.
 * Inverze `DocumentApplier::transform()` / `transformRows()`.
 *
 * Každý odkaz na záznam je reference přirozeným klíčem (#166 D30, D34):
 * partner jako objekt s `ref` (`"@<person_id>"`) a daty (identifikátory +
 * adresa + banka z denormalizovaných `partner_bank_*` — v importním módu
 * z nich vzniká dobový snapshot), položka řádku `{ref: "@<kód>", name}`,
 * účet `"@<číslo>"`, řada `numberSeries`, vlastní bankovní účet
 * `payment.ownBankAccount`, registrace DPH `vat.registration`, dimenze,
 * původní doklad opravného dokladu `correction.originalDoc`. Jednotka je
 * holý `system_code`. Záznam bez hodnoty klíče = varování a pole se
 * vynechá. Pokladna (`cashDesk`, #59 D12 — u pokladního dokladu a prodejky určuje
 * řadu, u faktury placené hotově jde do `cash_desk` hlavičky).
 *
 * Číslo dokladu se zachovává režimem `applyOptions.importNumber`;
 * koncepty bez čísla ho nemají a číslo dostanou až při potvrzení.
 * Odvozené sloupce (fiskální rok, DPH období, částky v domácí měně,
 * snapshoty partnera, účetní stav) se neexportují — `DocDocument` je při
 * seedu spočítá znovu. Zaokrouhlení: příznak automatiky vždy
 * (`totals.totalRoundingAuto`, #73 D8), mód celkové částky a mód DPH jen
 * s nevýchozí hodnotou (`totals.totalRoundingMode` při vypnuté automatice,
 * `vat.roundingMode`; #166 D25) — pokyn mód neodhaduje, bez pole je na
 * haléře. Částky `totals` jsou při seedu kontrolní součet (#166 D4).
 *
 * Partner hlavičky účetního dokladu jde polem `partner` (objekt s `ref`
 * a daty jako strana), partner řádku polem `rows[].partner` (reference
 * `"@<person_id>"`) — #166 D30. U pokladního dokladu a prodejky nese
 * partnera hlavičky strana podle směru (s bankovním spojením dodavatele).
 */
final class DocumentExporter implements RecordExporter
{
    private const ACTIVE_STATES = [10, 40, 80];

    private const DOC_TYPE_NAMES = [
        'invni'   => 'invoiceReceived',
        'invno'   => 'invoiceIssued',
        'invpo'   => 'proformaIssued',
        'invpi'   => 'proformaReceived',
        'cmnbkp'  => 'accountingDocument',
        'cash'    => 'cashDocument',
        'cashreg' => 'cashRegisterDocument',
    ];

    private const VAT_MODE_NAMES = [0 => 'none', 1 => 'fromBase', 2 => 'fromTotal'];
    private const VAT_PLACE_NAMES = [0 => 'domestic', 1 => 'intracom', 2 => 'thirdCountry'];
    private const VAT_RECAP_SOURCE_NAMES = [0 => 'computed', 1 => 'declared'];
    private const VAT_CALC_SOURCE_NAMES = [0 => 'header', 1 => 'rows'];
    /**
     * docs_core_heads.vat_rate_source → canonical vat.rateSource (#159 D11).
     * Automatika (0) v mapě chybí záměrně: klíč se pak nevypíše a doklad
     * v automatice se exportuje beze změny.
     */
    private const VAT_RATE_SOURCE_NAMES = [1 => 'document', 2 => 'rows'];

    /** docs_core_heads.cs_mode → canonical vat.controlStatementMode (#77). */
    private const CS_MODE_NAMES = [0 => 'auto', 1 => 'detail', 2 => 'aggregate', 3 => 'exclude'];
    private const PAYMENT_METHOD_NAMES = [0 => 'cash', 1 => 'bankTransfer', 2 => 'card', 3 => 'cashOnDelivery', 4 => 'setOff', 5 => 'paymentGateway'];
    private const PRICE_CALC_MODE_NAMES = [0 => 'fromUnitPrice', 1 => 'fromTotal'];
    private const ROW_KIND_NAMES = [0 => 'text', 1 => 'item', 2 => 'section'];

    /** Sloupec řádku s výchozí hodnotou → klíč řádku ve formátu (kód DPH je v objektu `vat`). */
    private const ROW_DEFAULT_KEYS = [
        'operation' => 'operation', 'description' => 'description',
        'unit_price' => 'unitPrice', 'unit' => 'unit', 'quantity' => 'quantity',
    ];

    private ?bool $hasAccounting = null;

    /** @var array<int, ?array<string, mixed>> */
    private array $partyCache = [];

    /** @var list<string> */
    private array $warnings = [];

    /**
     * Dimenze deníku, jejichž cílová tabulka má přirozený klíč
     * (`exchangeKey` v definici tabulky, #110 T2, #166 D8) — jen ty, jejichž
     * cílovou tabulku sada nese v sekci setup (středisko) nebo ve vlastní sekci
     * (`$sectionTables`: zakázky v `workOrders/`, #131 fáze 2b; karty
     * majetku v `assets/`, fáze 2c). Dimenze mířící na záznamy mimo sadu
     * se nepřenáší: seed by jinak doklad odmítl (`dimension_not_found`),
     * i když je zbytek dat v pořádku.
     *
     * @var list<JournalDimension>
     */
    private readonly array $dimensions;

    /** @var list<JournalDimension> dimenze, jejichž hodnotu sada neumí obnovit */
    private readonly array $unportableDimensions;

    /** @var array<string, string> id nepřenosné dimenze → důvod do varování */
    private readonly array $unportableReasons;

    /** Přirozený klíč záznamu cílové tabulky dimenze (`keyOf`). */
    private readonly ReferenceResolver $references;

    /** Které sloupce řádku mají výchozí hodnotu — pro výslovné `null` (#166 D50). */
    private readonly DocRowDefaults $rowDefaults;

    /** @var list<list<string>> prázdné sloupce s výchozí hodnotou řádků právě exportovaného dokladu */
    private array $rowDefaultColumns = [];

    /** @var array<string, array<string, true>> id dimenze → doklady, kde se hodnota zahodila */
    private array $droppedDimensions = [];

    /** @var array<int, true>|null doklady zaúčtování majetku (řádky `asset.*`) — líně jedním dotazem */
    private ?array $assetPostingDocs = null;

    /**
     * @param list<string> $sectionTables cílové tabulky dimenzí, které sada
     *        nese ve vlastní sekci (dump je předá jen při aktivní tabulce)
     * @param array<string, TableDefinition> $tables aktivní tabulky DS —
     *        přirozený klíč cílových tabulek dimenzí. Dimenze, jejíž cílová
     *        tabulka mezi nimi není (modul není aktivní — dimenze deklaruje
     *        `economy.accounting`, který na zakázkách ani majetku nezávisí)
     *        nebo nemá `exchangeKey`, se nepřenáší; varování vznikne, jen
     *        když ji některý doklad opravdu nese.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly ?ConfigRuntime $config = null,
        array $sectionTables = [],
        array $tables = [],
    ) {
        $this->references = new ReferenceResolver($db, $tables);
        $this->rowDefaults = new DocRowDefaults(null, $config);
        $portableTables = [...array_column(SetupExporter::TABLES, 'table'), ...$sectionTables];
        $portable = [];
        $unportable = [];
        $reasons = [];
        foreach (JournalDimensionSet::fromConfig($config) as $dimension) {
            $reason = match (true) {
                !isset($tables[$dimension->table])
                    => "tabulka {$dimension->table} není mezi aktivními tabulkami zdroje dat",
                !$this->references->hasKey($dimension->table)
                    => "tabulka {$dimension->table} nemá přirozený klíč (exchangeKey)",
                !in_array($dimension->table, $portableTables, true)
                    => "záznamy {$dimension->table} nejsou součást sady",
                default => null,
            };
            if ($reason === null) {
                $portable[] = $dimension;
            } else {
                $unportable[] = $dimension;
                $reasons[$dimension->id] = $reason;
            }
        }
        $this->dimensions = $portable;
        $this->unportableDimensions = $unportable;
        $this->unportableReasons = $reasons;
    }

    public function section(): string
    {
        return 'docs';
    }

    public function exportAll(): array
    {
        return $this->exportRows($this->db->fetchAll(
            $this->selectSql() . ' WHERE [h.docState] <> 90 ' . $this->orderSql(),
        ));
    }

    public function exportByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        return $this->exportRows($this->db->fetchAll(
            $this->selectSql() . ' WHERE [h.id] IN %in AND [h.docState] <> 90 ' . $this->orderSql(),
            $ids,
        ));
    }

    public function getWarnings(): array
    {
        $warnings = $this->warnings;
        // Jedno varování per dimenze, ne per doklad — DS po importu majetku má
        // kartu na stovkách dokladů.
        foreach ($this->droppedDimensions as $dimensionId => $labels) {
            $dimension = null;
            foreach ($this->unportableDimensions as $candidate) {
                if ($candidate->id === $dimensionId) {
                    $dimension = $candidate;
                }
            }
            $warnings[] = sprintf(
                'docs: dimenze %s se do sady nepřenáší (%d dokladů) — %s',
                $dimension?->name ?? $dimensionId,
                count($labels),
                $this->unportableReasons[$dimensionId] ?? '?',
            );
        }
        return $warnings;
    }

    private function selectSql(): string
    {
        return 'SELECT [h.*], [ns.doc_number_code], [ns.code] AS [series_code], [ns.cash_desk] AS [series_cash_desk],'
            . ' [vr.code] AS [vat_reg_code], [ba.code] AS [own_bank_code],'
            . ' [cd.code] AS [cash_desk_code], [od.doc_number] AS [corrected_ref_number],'
            . ' [dk.code] AS [doc_kind_code]'
            . ' FROM [docs_core_heads] AS [h]'
            . ' LEFT JOIN [docs_core_number_series] AS [ns] ON [ns.id] = [h.number_series]'
            . ' LEFT JOIN [economy_codebooks_vat_registrations] AS [vr] ON [vr.id] = [h.vat_registration]'
            . ' LEFT JOIN [economy_codebooks_bank_accounts] AS [ba] ON [ba.id] = [h.bank_account]'
            . ' LEFT JOIN [economy_codebooks_cash_desks] AS [cd] ON [cd.id] = [h.cash_desk]'
            . ' LEFT JOIN [docs_core_heads] AS [od] ON [od.id] = [h.corrected_doc]'
            . ' LEFT JOIN [docs_core_kinds] AS [dk] ON [dk.id] = [h.doc_kind]';
    }

    /**
     * Pořadí = pořadí seedu. Opravné doklady (#92 task B U5) až za běžnými
     * doklady téhož typu — odkaz na původní doklad je reference číslem
     * (`correction.originalDoc`), takže původní doklad musí být v sadě dřív
     * (i v jiné řadě, jejíž kód řadí před řadu původního dokladu).
     */
    private function orderSql(): string
    {
        return 'ORDER BY [h.doc_type], [h.corrective], [ns.doc_number_code], [h.sequence_number], [h.doc_number], [h.issue_date], [h.id]';
    }

    private function hasAccounting(): bool
    {
        if ($this->hasAccounting === null) {
            $row = $this->db->fetch("SHOW TABLES LIKE 'economy_accounting_accounts'");
            $this->hasAccounting = $row !== null;
        }
        return $this->hasAccounting;
    }

    /**
     * @param iterable<\Dibi\Row|array<string, mixed>> $rows
     * @return list<ExportedRecord>
     */
    private function exportRows(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $row = is_array($row) ? $row : $row->toArray();
            // Zaúčtování majetku (#131 fáze 2c, D38): doklad s řádky `asset.*`
            // je odvozený z evidence — po seedu ho založí znovu Odpisy za
            // období; applier by řádky systémových operací stejně odmítl.
            if ($this->isAssetPosting((int) $row['id'])) {
                $label = V::str($row['doc_number'] ?? null) ?? '#' . (int) $row['id'];
                $this->warnings[] = "docs {$label}: doklad zaúčtování majetku (řádky asset.*) se nepřenáší — po seedu ho založí znovu Odpisy za období";
                continue;
            }
            $out[] = $this->exportDocument($row);
        }
        return $out;
    }

    private function isAssetPosting(int $headId): bool
    {
        if ($this->assetPostingDocs === null) {
            $this->assetPostingDocs = [];
            foreach ($this->db->fetchAll(
                'SELECT DISTINCT [doc_head] FROM [docs_core_rows] WHERE [operation] LIKE %like~',
                'asset.',
            ) as $r) {
                $r = is_array($r) ? $r : $r->toArray();
                $this->assetPostingDocs[(int) $r['doc_head']] = true;
            }
        }
        return isset($this->assetPostingDocs[$headId]);
    }

    /**
     * @param array<string, mixed> $h
     */
    public function exportDocument(array $h): ExportedRecord
    {
        $id = (int) $h['id'];
        $docTypeCode = (string) $h['doc_type'];
        $docType = self::DOC_TYPE_NAMES[$docTypeCode] ?? $docTypeCode;
        $docState = (int) ($h['docState'] ?? 10);
        $docNumber = V::str($h['doc_number'] ?? null);
        $label = $docNumber ?? "#{$id}";

        // Strana partnera: přijatá faktura (i zálohová) → my jsme odběratel,
        // partner dodavatel; vydaná (i zálohová) a prodejka → naopak;
        // pokladní doklad podle směru (`cash_dir` 1 příjem → jako vydaná,
        // 2 výdej → jako přijatá vč. bankovního spojení dodavatele; zrcadlí
        // `DocDocument::resolveTradeDir`); účetní doklad strany nemá — jeho
        // nepovinný partner hlavičky jde polem `partner` (#166 D30).
        $cashDir = V::int($h['cash_dir'] ?? null);
        [$selfParty, $partnerSide] = match ($docTypeCode) {
            'invno', 'invpo', 'cashreg' => ['supplier', 'customer'],
            'cash'   => $cashDir === 2 ? ['customer', 'supplier'] : ['supplier', 'customer'],
            'cmnbkp' => [null, null],
            default  => ['customer', 'supplier'],
        };

        $partner = $this->party(V::int($h['partner'] ?? null));
        if ($partnerSide === 'supplier' && $partner !== null) {
            $partner['bankAccount'] = V::prune([
                'accountNumber' => V::str($h['partner_bank_account'] ?? null),
                'iban'          => V::str($h['partner_bank_iban'] ?? null),
                'bic'           => V::str($h['partner_bank_bic'] ?? null),
            ]) ?: null;
        }

        $applyOptions = [
            'targetDocState' => in_array($docState, [10, 40, 30, 80], true) ? $docState : 10,
        ];
        if ($docNumber !== null) {
            $seq = V::int($h['sequence_number'] ?? null);
            $applyOptions['importNumber'] = [
                'docNumber'      => $docNumber,
                'sequenceNumber' => ($seq !== null && $seq > 0) ? $seq : null,
            ];
        } elseif ($docState === 80) {
            // 80 bez čísla schema/validátor nepovolí (jen s importNumber).
            $applyOptions['targetDocState'] = 10;
        }
        // Reference přirozeným klíčem (#166 D30). Záznam bez hodnoty klíče
        // = varování a pole se vynechá.
        // Řada: u typu vázaného na pokladnu ji určuje pokladna — nevyváží se.
        $seriesRef = null;
        if (V::int($h['number_series'] ?? null) !== null && V::int($h['series_cash_desk'] ?? null) === null) {
            $seriesRef = self::keyReference($h['series_code'] ?? null);
            if ($seriesRef === null) {
                $this->warnings[] = "docs {$label}: číselná řada #{$h['number_series']} nemá kód — nelze přenést (doplní ho ds-upgrade)";
            }
        }
        $ownBankRef = self::keyReference($h['own_bank_code'] ?? null);
        if ($ownBankRef === null && V::int($h['bank_account'] ?? null) !== null) {
            $this->warnings[] = "docs {$label}: vlastní bankovní účet #{$h['bank_account']} nemá kód v číselníku — nelze přenést";
        }
        $cashDeskRef = self::keyReference($h['cash_desk_code'] ?? null);
        if ($cashDeskRef === null && V::int($h['cash_desk'] ?? null) !== null) {
            // Kód je v číselníku povinný — chybí jen u osiřelé vazby; u
            // pokladního dokladu / prodejky by seed skončil validační chybou.
            $this->warnings[] = "docs {$label}: pokladna #{$h['cash_desk']} není v číselníku — nelze přenést";
        }
        $vatRegistrationRef = self::keyReference($h['vat_reg_code'] ?? null);
        if ($vatRegistrationRef === null && V::int($h['vat_registration'] ?? null) !== null) {
            $this->warnings[] = "docs {$label}: registrace DPH #{$h['vat_registration']} nemá kód — nelze přenést (doplní ho ds-upgrade)";
        }
        // Druh dokladu (#197 D7, U6) — kódem; doklad bez druhu ho nese
        // výslovně jako `null` (viz níže), jinak by ho seed vzal z řady.
        $kindRef = self::keyReference($h['doc_kind_code'] ?? null);
        if ($kindRef === null && V::int($h['doc_kind'] ?? null) !== null) {
            $this->warnings[] = "docs {$label}: druh dokladu #{$h['doc_kind']} není v číselníku nebo nemá kód — doklad se přenese bez druhu";
        }
        // Původní doklad opravného dokladu — jen když odkaz existuje.
        $originalDocRef = self::keyReference($h['corrected_ref_number'] ?? null);
        if ($originalDocRef === null && V::int($h['corrected_doc'] ?? null) !== null) {
            $this->warnings[] = "docs {$label}: původní doklad #{$h['corrected_doc']} nemá číslo — odkaz nelze přenést";
        }

        $canonical = [
            'format'        => 'shpd.docs.document',
            'formatVersion' => '1.0',
            'source'        => V::prune([
                'kind'        => V::str($h['source_kind'] ?? null),
                // Identifikátor ve zdroji (#166 D46): sady nesou původ. Apply
                // sady nad zdrojem dat, kde doklad s touž dvojicí žije, vrátí
                // ten existující — opakovaný seed bez resetu doklady nezdvojí.
                'ref'         => V::str($h['source_ref'] ?? null),
                // Okamžik s posunem zóny zdroje dat (#179 D6) — ne V::dateTime(),
                // to je místní čas bez posunu pro sekce datových sad.
                'extractedAt' => LocalDateTime::toIso($h['source_extracted_at'] ?? null),
            ]) ?: null,
            'docType'       => $docType,
            'docNumber'     => V::str($h['partner_doc_number'] ?? null),
            'docText'       => V::str($h['doc_text'] ?? null),
            'selfParty'     => $selfParty,
            // Pokladna (#59 D12): u pokladního dokladu a prodejky povinná
            // (určuje vázanou řadu), u faktury placené hotově jde do
            // `cash_desk` hlavičky. Doklad bez pokladny klíč nenese (prune).
            'cashDesk'      => $cashDeskRef,
            'numberSeries'  => $seriesRef,
            // Směr jen u pokladního dokladu (1 příjem / 2 výdej); prodejka
            // má směr pevně a faktura žádný — tam `cash_dir` zůstává 0.
            'cashDirection' => $docTypeCode === 'cash' ? ($cashDir ?: null) : null,
            // Druh dokladu (#197 D7) — u každého dokladu, i `null` (U6).
            'kind'          => $kindRef,
            'supplier'      => $partnerSide === 'supplier' ? $partner : null,
            'customer'      => $partnerSide === 'customer' ? $partner : null,
            // Jen ruční plátce (#72): odvozený (terminál / dopravce / partner)
            // si cílový DS odvodí sám, export by ho zbytečně zmrazil.
            'balanceParty'  => !empty($h['partner_balance_manual'])
                ? $this->party(isset($h['partner_balance']) ? (int) $h['partner_balance'] : null)
                : null,
            // Partner hlavičky účetního dokladu (#166 D30); ostatní typy ho
            // nesou stranou.
            'partner'       => $docTypeCode === 'cmnbkp' ? $partner : null,
            'dates'         => [
                'issueDate'         => V::date($h['issue_date'] ?? null),
                'dueDate'           => V::date($h['due_date'] ?? null),
                'accountingDate'    => V::date($h['accounting_date'] ?? null),
                'taxPointDate'      => V::date($h['vat_duzp'] ?? null),
                'vatObligationDate' => V::date($h['vat_dppd'] ?? null),
                // Vlastní datum sazby DPH dokladu (#159 D11) — jen vyplněné.
                'vatRateDate'       => V::date($h['vat_rate_date'] ?? null),
                'periodFrom'        => V::date($h['period_from'] ?? null),
                'periodTo'          => V::date($h['period_to'] ?? null),
            ],
            // Otevírací / uzávěrkový doklad (#69 D20) — bez něj by seed
            // vrátil doklad do běžného měsíce a saldo by ho vzalo jako úhradu.
            'fiscalPeriodType' => V::str($h['fiscal_period_type'] ?? null),
            'currency'      => V::currencyUpper($h['doc_currency'] ?? null),
            'exchangeRate'  => V::float($h['exchange_rate'] ?? null),
            'vat'           => [
                'mode'                => self::VAT_MODE_NAMES[(int) ($h['vat_mode'] ?? 1)] ?? null,
                'place'               => self::VAT_PLACE_NAMES[(int) ($h['vat_place'] ?? 0)] ?? null,
                'registration'        => $vatRegistrationRef,
                // Autorita rekapitulace a metoda výpočtu — bez nich by
                // round-trip (dump → seed) změnil doklad s převzatou
                // rekapitulací na přepočítaný a přepsal částky z dokladu.
                'recapSource'         => self::VAT_RECAP_SOURCE_NAMES[(int) ($h['vat_recap_source'] ?? 0)] ?? null,
                'calcSource'          => self::VAT_CALC_SOURCE_NAMES[(int) ($h['vat_calc_source'] ?? 0)] ?? null,
                // Ruční zařazení do KH — bez něj by seed vrátil doklad
                // do automatiky a hlášení by vyšlo jinak než podané.
                'controlStatementMode' => self::CS_MODE_NAMES[(int) ($h['cs_mode'] ?? 0)] ?? null,
                // Přepínač „Sazby DPH podle“ (#159 D11) — jen mimo automatiku;
                // bez něj by seed vlastní data sazby zahodil a procenta
                // řádků ve staré sazbě přepočítal.
                'rateSource'          => self::VAT_RATE_SOURCE_NAMES[(int) ($h['vat_rate_source'] ?? 0)] ?? null,
                // Zaokrouhlení DPH (#166 D25) — jen mimo výchozí „na haléře“,
                // aby se dump dokladů, kterých se to netýká, nezměnil.
                'roundingMode'        => self::nonDefaultMode(
                    RoundingModeNames::vatName((int) ($h['vat_rounding_mode'] ?? 0)),
                ),
            ],
            'payment'       => [
                'method'           => self::PAYMENT_METHOD_NAMES[(int) ($h['payment_method'] ?? 1)] ?? null,
                'ownBankAccount'   => $ownBankRef,
                'paymentReference' => V::str($h['payment_reference'] ?? null),
                'specificSymbol'   => V::str($h['specific_symbol'] ?? null),
                'constantSymbol'   => V::str($h['constant_symbol'] ?? null),
            ],
            'notes'         => [
                'internal'   => V::str($h['notice'] ?? null),
                'onDocument' => V::str($h['doc_notice'] ?? null),
            ],
            'dimensions'    => $this->dimensionValues($h, true, $label),
            // Opravný daňový doklad (#92 D10, task B U5): odkaz na původní
            // doklad referencí číslem (původní doklad je v dumpu dřív, viz
            // orderSql), číslo, datum plnění a důvod ze sloupců. Samé null =
            // jen příznak (viz doplnění po prune).
            'correction'    => !empty($h['corrective']) ? [
                'originalDoc'          => $originalDocRef,
                'originalDocNumber'    => V::str($h['corrected_doc_number'] ?? null),
                'originalTaxPointDate' => V::date($h['corrected_doc_date'] ?? null),
                'reason'               => V::str($h['correction_reason'] ?? null),
            ] : null,
            'rows'          => $this->rows($id, $label, (int) ($h['vat_mode'] ?? 1) !== 0),
            'vatRecap'      => $this->vatRecap($id),
            'totals'        => [
                'totalBase'     => V::float($h['total_base'] ?? null),
                'totalVat'      => V::float($h['total_vat'] ?? null),
                'totalAmount'   => V::float($h['total_amount'] ?? null),
                'totalRounding' => V::float($h['total_rounding'] ?? null),
                // Explicitní příznak, aby dump → seed zachoval automatiku
                // (#73 D8): pokyn ji bez pole zapne všude, kde platí (#166 U4),
                // návrh by ji podle deklarované částky vypnul.
                'totalRoundingAuto' => V::bool($h['total_rounding_auto'] ?? null),
                // Ručně zvolený mód (#166 D25): jen při vypnuté automatice
                // (jinak ho určuje způsob úhrady) a jen mimo „na haléře“.
                'totalRoundingMode' => empty($h['total_rounding_auto'])
                    ? self::nonDefaultMode(RoundingModeNames::totalName((int) ($h['total_rounding_mode'] ?? 0)))
                    : null,
            ],
            'applyOptions'  => $applyOptions,
        ];

        $slug = $docNumber !== null ? $docNumber : "koncept {$docTypeCode}";

        $pruned = V::prune($canonical);
        // Druh dokladu výslovně u každého dokladu (#197 U6): nastavení druhu
        // na řadě sada nenese, takže chybějící klíč by při seedu znamenal
        // „podle řady“ a round-trip by doklad změnil. Klíč drží místo
        // v pořadí polí hlavičky.
        if ($kindRef === null) {
            $ordered = [];
            foreach (array_keys($canonical) as $key) {
                if ($key === 'kind') {
                    $ordered['kind'] = null;
                } elseif (array_key_exists($key, $pruned)) {
                    $ordered[$key] = $pruned[$key];
                }
            }
            $pruned = $ordered;
        }
        // Explicitní `sequenceNumber: null` (číslo mimo vzorec řady) je ve
        // schématu povinný klíč — prune ho nesmí odstranit.
        if (isset($pruned['applyOptions']['importNumber']) && !array_key_exists('sequenceNumber', $pruned['applyOptions']['importNumber'])) {
            $pruned['applyOptions']['importNumber']['sequenceNumber'] = null;
        }
        // Opravný doklad bez údajů (import ze starého Shipardu nese jen příznak):
        // prune prázdný objekt odstranil, příznak ale přenést musíme.
        if (!empty($h['corrective']) && !isset($pruned['correction'])) {
            $pruned['correction'] = ['originalDocNumber' => null, 'originalTaxPointDate' => null, 'reason' => null];
        }
        // Výslovné `null` = „záměrně prázdné“ (#166 D50, U6): pole s výchozí
        // hodnotou, které je na dokladu prázdné, by pokyn při načtení doplnil
        // (výchozí vlastní účet, výchozí registrace DPH) a round-trip by
        // doklad změnil. Podmínky jsou tytéž jako u výchozí hodnoty: účet jen
        // u typu, který ho nese, registrace jen u dokladu s DPH. Záznam, který
        // existuje, ale nemá klíč (varování výš), se sem nepočítá.
        if (V::int($h['bank_account'] ?? null) === null && DocTypes::usesOwnBankAccount($this->config, $docTypeCode)) {
            $pruned['payment']['ownBankAccount'] = null;
        }
        if (V::int($h['vat_registration'] ?? null) === null && (int) ($h['vat_mode'] ?? 1) !== 0) {
            $pruned['vat']['registration'] = null;
        }
        if (is_array($pruned['rows'] ?? null)) {
            $pruned['rows'] = $this->withRowNulls($pruned['rows']);
        }

        return new ExportedRecord($id, $slug, $pruned);
    }

    /** Reference přirozeným klíčem (`"@klíč"`); prázdný klíč = null. */
    private static function keyReference(mixed $key): ?string
    {
        $key = V::str($key);
        return $key !== null ? '@' . $key : null;
    }

    /** Název módu zaokrouhlení pro export: výchozí `cent` a kód bez názvu se nevypisují. */
    private static function nonDefaultMode(?string $name): ?string
    {
        return $name === 'cent' ? null : $name;
    }

    // ── dimenze deníku ──────────────────────────────────────────────────────

    /**
     * Objekt `dimensions` hlavičky (`headColumn`) / řádku (`rowColumn`):
     * id dimenze → reference přirozeným klíčem. Prázdné hodnoty se vynechají
     * (prune), nepřenositelná dimenze s hodnotou se zaznamená do varování.
     *
     * @param array<string, mixed> $record
     * @return array<string, string>
     */
    private function dimensionValues(array $record, bool $head, string $label): array
    {
        $out = [];
        foreach ($this->dimensions as $dimension) {
            $recordId = V::int($record[$head ? $dimension->headColumn : $dimension->rowColumn] ?? null);
            if ($recordId === null) {
                continue;
            }
            $key = $this->dimensionKey($dimension, $recordId);
            if ($key === null) {
                $this->warnings[] = "docs {$label}: dimenze {$dimension->name} #{$recordId} nemá klíč {$this->references->keyColumn($dimension->table)} — nepřenáší se";
                continue;
            }
            $out[$dimension->id] = '@' . $key;
        }
        foreach ($this->unportableDimensions as $dimension) {
            if (V::int($record[$head ? $dimension->headColumn : $dimension->rowColumn] ?? null) !== null) {
                $this->droppedDimensions[$dimension->id][$label] = true;
            }
        }
        return $out;
    }

    private function dimensionKey(JournalDimension $dimension, int $recordId): ?string
    {
        return V::str($this->references->keyOf($dimension->table, $recordId));
    }

    // ── partner ─────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>|null
     */
    private function party(?int $personId): ?array
    {
        if ($personId === null || $personId <= 0) {
            return null;
        }
        if (array_key_exists($personId, $this->partyCache)) {
            return $this->partyCache[$personId];
        }

        return $this->partyCache[$personId] = CanonicalParty::withReference($this->db, $personId, keyReference: true);
    }

    // ── rows / recap ────────────────────────────────────────────────────────

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(int $headId, string $label, bool $headHasVat): array
    {
        $this->rowDefaultColumns = [];
        $accountSelect = $this->hasAccounting() ? ', [a.number] AS [account_number]' : ', NULL AS [account_number]';
        $accountJoin = $this->hasAccounting()
            ? ' LEFT JOIN [economy_accounting_accounts] AS [a] ON [a.id] = [r.account]'
            : '';
        $rows = $this->db->fetchAll(
            'SELECT [r.*], [i.code] AS [item_code], [i.name] AS [item_name],'
            . ' [u.system_code] AS [unit_code], [u.shortcut] AS [unit_shortcut],'
            . ' [p.person_id] AS [partner_person_id]'
            . $accountSelect
            . ' FROM [docs_core_rows] AS [r]'
            . ' LEFT JOIN [economy_items] AS [i] ON [i.id] = [r.item]'
            . ' LEFT JOIN [core_units] AS [u] ON [u.id] = [r.unit]'
            . ' LEFT JOIN [base_persons_persons] AS [p] ON [p.id] = [r.partner]'
            . $accountJoin
            . ' WHERE [r.doc_head] = %i ORDER BY [r.order_pos], [r.id]',
            $headId,
        );

        $out = [];
        foreach ($rows as $r) {
            $r = is_array($r) ? $r : $r->toArray();
            // Partner řádku (#166 D30) — reference číslem osoby.
            $partnerRef = self::keyReference($r['partner_person_id'] ?? null);
            if ($partnerRef === null && V::int($r['partner'] ?? null) !== null) {
                $this->warnings[] = "docs {$label}: řádek {$r['order_pos']} — partner #{$r['partner']} nemá číslo osoby, nelze přenést";
            }
            $accSide = V::int($r['acc_side'] ?? null);
            $itemRef = self::keyReference($r['item_code'] ?? null);
            if ($itemRef === null && V::int($r['item'] ?? null) !== null) {
                $this->warnings[] = "docs {$label}: řádek {$r['order_pos']} — položka #{$r['item']} nemá kód, nelze přenést";
            }
            // Pokyn bere jen systémový kód jednotky (#166 D37).
            $unitCode = V::str($r['unit_code'] ?? null);
            if ($unitCode === null && V::int($r['unit'] ?? null) !== null) {
                $this->warnings[] = "docs {$label}: řádek {$r['order_pos']} — jednotka #{$r['unit']} nemá systémový kód, nelze přenést";
            }
            $row = V::prune([
                'rowKind'        => self::ROW_KIND_NAMES[(int) ($r['row_kind'] ?? 1)] ?? 'item',
                'operation'      => V::str($r['operation'] ?? null),
                'orderPos'       => V::int($r['order_pos'] ?? null),
                'item'           => $itemRef !== null ? [
                    'ref'  => $itemRef,
                    'name' => V::str($r['item_name'] ?? null),
                ] : null,
                'unit'           => $unitCode,
                'quantity'       => V::float($r['quantity'] ?? null),
                'unitPrice'      => V::float($r['unit_price'] ?? null),
                'totalPrice'     => V::float($r['total_price'] ?? null),
                'priceCalcMode'  => self::PRICE_CALC_MODE_NAMES[(int) ($r['price_calc_mode'] ?? 0)] ?? null,
                'discountPct'    => V::float($r['discount_pct'] ?? null),
                'discountAmount' => V::float($r['discount_amount'] ?? null),
                'vat'            => array_filter([
                    'code' => V::str($r['vat_code'] ?? null),
                    'pct'  => V::float($r['vat_pct'] ?? null),
                    // Předmět plnění tuzemského přenesení (#89 D10) — klíč
                    // jen když ho řádek nese, ostatní řádky beze změny.
                    'reverseChargeCode' => V::str($r['reverse_charge_code'] ?? null),
                    // Vlastní datum sazby DPH řádku (#159 D11) — totéž.
                    'rateDate' => V::date($r['vat_rate_date'] ?? null),
                ], static fn (mixed $v, string $k): bool => !in_array($k, ['reverseChargeCode', 'rateDate'], true) || $v !== null, ARRAY_FILTER_USE_BOTH),
                'computed'       => [
                    'vatBase'   => V::float($r['vat_base'] ?? null),
                    'vatAmount' => V::float($r['vat_amount'] ?? null),
                    'vatTotal'  => V::float($r['vat_total'] ?? null),
                ],
                'description'      => V::str($r['description'] ?? null),
                'account'          => self::keyReference($r['account_number'] ?? null),
                'accSide'          => $accSide === null ? null : ($accSide === 1 ? 'credit' : 'debit'),
                'paymentReference' => V::str($r['payment_reference'] ?? null),
                'specificSymbol'   => V::str($r['specific_symbol'] ?? null),
                'constantSymbol'   => V::str($r['constant_symbol'] ?? null),
                'dueDate'          => V::date($r['due_date'] ?? null),
                'partner'          => $partnerRef,
                'dimensions'       => $this->dimensionValues($r, false, $label),
            ]);
            // Prázdné sloupce s výchozí hodnotou — po závěrečném prune se
            // doplní výslovným `null` ({@see withRowNulls()}). Rozhoduje
            // sloupec dokladu: jednotka, která existuje, ale nemá systémový
            // kód (varování výš), se sem nepočítá.
            $this->rowDefaultColumns[] = array_values(array_filter(
                $this->rowDefaults->defaultableColumns($r, $headHasVat),
                static fn (string $column): bool => ($r[$column] ?? null) === null || $r[$column] === '',
            ));
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Výslovné `null` u prázdných sloupců řádku s výchozí hodnotou (#166 D50,
     * U6) — řádek konceptu bez kódu DPH, bez jednotky nebo bez pohybu by
     * pokyn jinak doplnil z karty položky a z nabídky. Až po závěrečném
     * prune, který by `null` odstranil; pořadí řádků prune nemění.
     *
     * @param array<int, mixed> $rows řádky po prune
     * @return array<int, mixed>
     */
    private function withRowNulls(array $rows): array
    {
        foreach ($rows as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ($this->rowDefaultColumns[$i] ?? [] as $column) {
                if ($column === 'vat_code') {
                    $row['vat'] = ['code' => null] + (is_array($row['vat'] ?? null) ? $row['vat'] : []);
                } else {
                    $row[self::ROW_DEFAULT_KEYS[$column]] = null;
                }
            }
            $rows[$i] = $row;
        }
        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function vatRecap(int $headId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM [docs_core_vat_recap] WHERE [doc_head] = %i ORDER BY [order_pos], [vat_code], [id]',
            $headId,
        );
        $out = [];
        foreach ($rows as $r) {
            $r = is_array($r) ? $r : $r->toArray();
            $out[] = V::prune([
                'vatCode'       => V::str($r['vat_code'] ?? null),
                'vatPct'        => V::float($r['vat_pct'] ?? null),
                'base'          => V::float($r['base'] ?? null),
                'tax'           => V::float($r['tax'] ?? null),
                'total'         => V::float($r['total'] ?? null),
                'isReversePair' => ((int) ($r['is_reverse_pair'] ?? 0)) === 1 ? true : null,
                'reverseChargeCode' => V::str($r['reverse_charge_code'] ?? null),
                // Vlastní datum sazby DPH řádku rekapitulace (#159 D11).
                'rateDate'      => V::date($r['vat_rate_date'] ?? null),
            ]);
        }
        return $out;
    }
}
