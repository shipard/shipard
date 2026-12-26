<?php

declare(strict_types=1);

namespace Shipard\Module\Docs\Core;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Document\ValidationResult;
use Shipard\Core\I18n\DisplayDate;
use Shipard\Core\Numbering\SequenceCounter;
use Shipard\Core\Numbering\SequenceStorage;
use Shipard\Module\Docs\Core\Defaults\DocRowDefaults;
use Shipard\Module\Docs\Core\Defaults\RowVatCode;
use Shipard\Module\Docs\Core\Numbering\DocNumberFormula;
use Shipard\Module\Economy\Codebooks\FiscalMonthLookup;
use Shipard\Module\Economy\Codebooks\FiscalYearLookup;
use Shipard\Module\World\Vat\VatRateResolver;

/**
 * Base class for all document types (issued invoice, received invoice, …).
 *
 * Polymorphism: docs_core_heads has `doc_type` (enumString) which resolves
 * to a specific subclass via cfgItem docs.core.docTypes (`subclass` attr).
 * In Phase 1/2 the only concrete subclass is DocsHeadsDocument; Phase 6
 * adds IssuedInvoiceDocument / ReceivedInvoiceDocument in docs.invoicesOut
 * / docs.invoicesIn.
 *
 * The orchestration pipeline runs in `beforeSave`:
 *   1. denormalize doc_type (+ cash_desk for bound types) from number_series
 *   1b. resolve partner_balance (+ payment_terminal) — osoba pro saldokonto
 *      (PartnerBalanceResolver, #72; běží i ve validate, idempotentní)
 *   1c. sloupce opravného dokladu (#92): typ bez příznaku je nuluje,
 *      s odkazem se číslo a datum plnění přepíší z původního dokladu
 *   2. apply date defaults (accounting_date, vat_duzp, vat_dppd, due_date;
 *      nedaňový typ — docTypes[].tax_document: false — DUZP/DPPD nuluje)
 *   3. apply home_currency from DS config
 *   4. resolve fiscal_year/fiscal_month (vat_period/cs_period/rs_period plní
 *      economy.vat přes beforeSave documentEventHandler — docs.core o nich neví)
 *   5. calculateRowPrice + calculateRowVat for each row       ┐ computeAmounts()
 *   6. buildVatRecapitulation (with reverse charge pairs)     │ — veřejný blok
 *   7. sumTotals + apply rounding + reconcileRowsToRecap      │ bez uložení,
 *      (obě měny) + apply exchange rate to *_dom              ┘ volá i náhled
 *   8. processStateTransition (assignNumber {0,10}→{40}, releaseNumber 80→10)
 *   9. maintainSnapshots (buildSnapshots when partner changes / first time)
 *  10. applyPaymentReferenceDefault from sequence_number
 */
abstract class DocDocument extends Document
{
    /** Default split for due_date when partner has no payment_term_days. */
    private const DEFAULT_PAYMENT_TERM_DAYS = 14;

    /** Snapshots are built/refreshed when entering Done or while being edited. */
    private const SNAPSHOT_STATES = [40, 80];

    /**
     * Vazba řady (docTypes[].series_binding) → sloupec hlavičky, do kterého
     * se hodnota z řady denormalizuje. Sklad zatím na hlavičce sloupec nemá
     * (přijde se skladovými doklady), proto tu není.
     */
    private const BINDING_HEAD_COLUMNS = ['cash_desk' => 'cash_desk'];

    /**
     * True while saving a migrated document (`_importNumber` present).
     * Import never builds snapshots from today's person data — that would
     * be factually wrong for historical documents. Not building from the
     * directory does NOT mean leaving them empty, though: the partner side
     * is persisted verbatim from the canonical payload when present
     * (`_importPartnerSnapshot`, era-correct data assembled by the
     * exporter), and the own side builds normally (own company + head's
     * bank_account/vat_registration). See buildImportSnapshots().
     */
    private bool $importMode = false;

    /**
     * Dobový snapshot partnera z canonical payloadu (`_importPartnerSnapshot`),
     * konzumovaný v beforeSave. Null = payload snapshot nenese (kanonické
     * zdroje bez stran) — partnerský sloupec zůstává NULL.
     *
     * @var array<string, mixed>|null
     */
    private ?array $importPartnerSnapshot = null;

    /**
     * Mez dorovnání řádků na **převzatou** rekapitulaci — základ pro
     * `max(0,02; 0,01 × počet řádků skupiny)`. Nad ní se řádky nedorovnávají
     * a validace vydá warning `rows_recap_mismatch`: takový rozdíl už není
     * haléřové zaokrouhlení, ale chybějící nebo špatně zadané řádky.
     */
    protected const DECLARED_RECAP_TOLERANCE = 0.02;

    /**
     * True, když se v posledním `beforeSave` použila **převzatá** rekapitulace
     * (a je neprázdná). Pak je autoritou celého dokladu: součty hlavičky se
     * berou jen z ní a z řádků „Mimo DPH“ (#164 D7), ostatní řádky mimo ni se
     * nepřičítají — jinak by se u importu (kód řádku se s kódem rekapitulace
     * nemusí krýt) základ započítal dvakrát.
     */
    private bool $recapDeclared = false;

    /**
     * Definice kódů DPH země dokladu z posledního `computeAmounts()` — podle
     * nich součty hlavičky a dorovnání řádků poznají řádek „Mimo DPH“
     * ({@see VatLineScope}). Stav instance místo parametru: `sumTotals()`
     * přetěžují subclassy. Null = země nebo konfigurace se nedohledala.
     *
     * @var array<string, array<string, mixed>>|null
     */
    private ?array $computeVatCodes = null;

    private ?VatRateResolver $vatRateResolver = null;
    private ?OwnCompanyResolver $ownCompanyResolver = null;
    private ?PersonSnapshotBuilder $personSnapshotBuilder = null;

    /**
     * Rows after the compute pipeline (prices, VAT, _dom amounts) from the
     * last beforeSave run. afterPersist persists their computed columns to
     * DB — Phase 2 (accounting engine) reads row values from DB, so they
     * must stay current even for rows managed via the sub-form.
     *
     * @var array<int, array<string, mixed>>
     */
    protected array $computedRows = [];

    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();

        if (empty($data['number_series'])) {
            $result->addError('number_series', 'Číselná řada je povinná', 'required');
        }
        if (empty($data['issue_date'])) {
            $result->addError('issue_date', 'Datum vystavení je povinné', 'required');
        }
        if (empty($data['accounting_date'])) {
            $result->addError('accounting_date', 'Účetní datum je povinné', 'required');
        }
        // Ruční zařazení do kontrolního hlášení (extension economy.vat,
        // cfgItem economy.vat.controlStatementModes, #77): enumInt se při
        // uložení proti číselníku nekontroluje, hodnoty 0–3 jsou 1:1 se
        // starým vatCS. docs.core na economy.vat nezávisí — proto rozsah
        // natvrdo, ne konstanta kalkulátoru.
        if (isset($data['cs_mode']) && $data['cs_mode'] !== ''
            && !in_array((int) $data['cs_mode'], [0, 1, 2, 3], true)
        ) {
            $result->addError('cs_mode', 'Neplatný režim zařazení do kontrolního hlášení', 'invalid_value');
        }

        // validate() běží před beforeSave — typ, pokladna z řady a směr se
        // kontrolují nad denormalizovanými hodnotami (idempotentní, 1 SELECT).
        $this->denormalizeFromSeries($data);
        // DPPD prodejního dokladu následuje změnu DUZP (#159 U13) už tady —
        // kontroly sazeb níž čtou datum sazby z dat, ne z výsledku beforeSave.
        $this->followVatObligationDate($data, $this->storedVatDates($data));
        $this->validateBindingAndDirection($data, $result);
        // Plátce (osoba pro saldokonto) se odvozuje už tady, aby validace
        // brány / plátce (CashDeskDocumentBase) běžely nad odvozenou hodnotou.
        $this->resolvePartnerBalance($data);
        $this->validatePaymentIntermediary($data, $result);
        $this->validateCorrective($data, $result);
        $this->validateDocKind($data, $result);

        $newState = (int) ($data['docState'] ?? 10);

        if (in_array($newState, [40, 80], true)) {
            if ($this->headPartnerRequired() && empty($data['partner'])) {
                $result->addError('partner', 'Partner je povinný', 'required');
            }
            $vatMode = (int) ($data['vat_mode'] ?? 1);
            if ($vatMode !== 0 && empty($data['vat_registration'])) {
                $result->addError('vat_registration', 'Registrace DPH je povinná', 'required');
            }
            // Header-only save (řádky spravuje sub-form, v payloadu nejsou)
            // nesmí falešně padat na no_rows — fallback čte řádky z DB.
            if (count($this->resolveRowsForCompute($data)) === 0) {
                $result->addError('rows', 'Doklad musí mít alespoň jeden řádek', 'no_rows');
            }
            // Domácí měna z dat, jinak z nastavení: `home_currency` je system
            // sloupec, který formulář ani applier neposílají — bez fallbacku
            // by kontrola vystřelila jen při změně stavu z načteného řádku
            // a doklad v cizí měně bez kurzu by přes „Vystavit a uzavřít“
            // prošel do V pořádku s částkami × 1 (#121 U5).
            $rate = $data['exchange_rate'] ?? null;
            if (!empty($data['doc_currency'])
                && strtolower((string) $data['doc_currency']) !== $this->homeCurrencyFor($data)
                && ($rate === null || $rate === '' || (float) $rate <= 0)
            ) {
                $result->addError('exchange_rate', 'Kurz je povinný pro cizí měnu', 'required');
            }

            // Own company must be configured before confirming any document
            if ($this->db !== null) {
                $resolver = $this->ownCompanyResolver();
                if ($resolver->getOwnPersonId() === null) {
                    $result->addError(
                        ValidationError::FIELD_FORM,
                        'Není nastavena vlastní firma. Otevři Osoby a označ záznam jako vlastní firmu.',
                        'no_own_company',
                    );
                }
            }
        }

        if ($newState === 40) {
            $this->validateRowOperations($data, $result);
        }

        $this->validateReverseChargeSubjects($data, $result, $newState === 40);
        $this->validateVatCodesFilled($data, $result, $newState === 40);
        $this->validateVatRates($data, $result, $newState === 40 || $this->isLockExempt($data));
        $this->validateVatGroupCodes($data, $result);
        $this->validateDeclaredRecap($data, $result);
        $this->validateTotalRounding($data, $result);

        return $result;
    }

    /**
     * Varování k zaokrouhlení částky při vypnuté automatice (#73 D7, U8) —
     * jen prodejní doklad ({@see TotalRoundingAuto::applies()}), mimo import
     * mód; uložení neblokuje:
     *
     *  - `cash_rounding_mismatch` — hotovostní úhrada s jiným módem, než dává
     *    pravidlo pro měnu a zemi (text jmenuje očekávaný mód z číselníku);
     *  - `non_cash_rounding` — nehotovostní úhrada se zaokrouhlením u dokladu
     *    s DPH: zaokrouhlovací rozdíl je mimo základ daně jen u hotovosti
     *    (§ 36 odst. 5 ZDPH, tasks/doc-rounding-modes.md P5).
     *
     * @param array<string, mixed> $data
     */
    protected function validateTotalRounding(array $data, ValidationResult $result): void
    {
        if ($this->config === null || $this->isLockExempt($data) || !empty($data['total_rounding_auto'])) {
            return;
        }
        $applies = TotalRoundingAuto::applies(
            $this->config,
            (string) ($data['doc_type'] ?? ''),
            (int) ($data['cash_dir'] ?? 0),
        );
        if (!$applies) {
            return;
        }
        $paymentMethod = (int) ($data['payment_method'] ?? 1);
        $expected = TotalRoundingAuto::modeFor(
            $this->config,
            $paymentMethod,
            $this->docCurrencyFor($data),
            $this->dsConfig?->getCountry(),
        );
        if ($expected === null) {
            return;
        }
        $mode = (int) ($data['total_rounding_mode'] ?? 0);

        if (TotalRoundingAuto::isCashPayment($this->config, $paymentMethod)) {
            if ($mode !== $expected) {
                $modes = $this->config->cfgItem('docs.core.roundingModes');
                $name = is_array($modes) && is_array($modes[$expected] ?? null)
                    ? (string) ($modes[$expected]['name'] ?? $expected)
                    : (string) $expected;
                $result->addWarning(
                    'total_rounding_mode',
                    "Doklad hrazený hotově se zaokrouhluje „{$name}“ — zkontroluj zaokrouhlení částky,"
                    . ' nebo zapni automatické zaokrouhlení.',
                    'cash_rounding_mismatch',
                );
            }
            return;
        }

        if ($mode !== RoundingModes::ON_CENT && (int) ($data['vat_mode'] ?? 1) !== 0) {
            $result->addWarning(
                'total_rounding_mode',
                'Zaokrouhlení celkové částky mimo základ daně je možné jen u hotovostní platby'
                . ' (§ 36 odst. 5 ZDPH) — u bezhotovostní úhrady nech částku na haléře.',
                'non_cash_rounding',
            );
        }
    }

    /**
     * Kontroly **převzaté** rekapitulace (spec `docs/vat-calculation.md` § 5).
     * První dvě jsou warningy — uložení neblokují: rekapitulace dodavatele je
     * fakt i když je haléřově „špatně" (nárok na odpočet je částka z faktury),
     * úkolem kontroly je nesrovnalost zviditelnit. Třetí je chyba.
     *
     * - `vat_recap_out_of_scope` — řádek rekapitulace s kódem „Mimo DPH“
     *   (#164 U6); chyba vždy. Řádky dokladu s tímto kódem do žádné skupiny
     *   nepatří a kontroly níž je přeskakují.
     * - `vat_recap_inconsistent` — řádek si vnitřně neodpovídá (`base + tax`
     *   ≠ `total`, daň ≠ sazba ze základu). Sazba není vstup (#159 D1, D8):
     *   odvodí se z kódu a data sazby řádku ({@see applyVatRatesToRecap}),
     *   takže rekapitulace dodavatele v jiné sazbě se ukáže právě tady.
     *   Kód bez sazby k datu hlásí {@see validateVatRates}. Oddaňovací páry
     *   a nulové sazby se přeskakují.
     * - `rows_recap_mismatch` — Σ řádkových cen per (kód, sazba) neodpovídá
     *   rekapitulaci (v mode 1 základu, v mode 2 celkem). Mez je stejná jako
     *   u dorovnání řádků ({@see reconcileRowsToRecap}), takže warning padne
     *   právě tehdy, když se řádky odmítly dorovnat a invariant „Σ řádků =
     *   rekapitulace" pro tu skupinu neplatí.
     *
     * Přepočítaná rekapitulace kontroly nepotřebuje — vzniká z řádků, takže
     * jim vyhoví konstrukčně.
     *
     * @param array<string, mixed> $data
     */
    protected function validateDeclaredRecap(array &$data, ValidationResult $result): void
    {
        if ((int) ($data['vat_recap_source'] ?? 0) !== 1) {
            return;
        }
        $recap = isset($data['vatRecap']) && is_array($data['vatRecap']) && $data['vatRecap'] !== []
            ? $data['vatRecap']
            : $this->loadVatRecapFromDb($data['id'] ?? null);
        if ($recap === []) {
            return;
        }

        $resolved = $this->resolveVatCodesForDoc($data);
        $vatCodes = $resolved['codes'] ?? null;
        // validate() běží před beforeSave — procento ze vstupu se tu odvodí
        // stejně jako při uložení, kontroly níž čtou už odvozenou sazbu.
        $this->applyVatRatesToRecap($recap, $data, $resolved);

        foreach ($recap as $r) {
            // „Mimo DPH“ není plnění — řádek rekapitulace s ním je chyba
            // vždy (#164 U6), i v importním módu: základ by se do součtů
            // hlavičky dostal podruhé vedle řádků dokladu.
            if (is_array($r) && VatLineScope::isOutOfScopeCode($r['vat_code'] ?? null, $vatCodes)) {
                $code = (string) $r['vat_code'];
                $result->addError(
                    'recap',
                    "Rekapitulace DPH: kód „Mimo DPH“ ({$code}) do rekapitulace nepatří — řádek rekapitulace odstraň.",
                    VatLineScope::RECAP_OUT_OF_SCOPE,
                );
            }
        }

        foreach ($recap as $r) {
            if (!is_array($r) || !empty($r['is_reverse_pair'])) {
                continue;
            }
            $pct = (float) ($r['vat_pct'] ?? 0);
            if ($pct === 0.0) {
                continue;
            }
            $base  = round((float) ($r['base'] ?? 0), 2);
            $tax   = round((float) ($r['tax'] ?? 0), 2);
            $total = round((float) ($r['total'] ?? 0), 2);
            $code  = (string) ($r['vat_code'] ?? '');
            $noPayTax = !empty(($vatCodes[$code] ?? [])['noPayTax']);

            $problems = [];
            // U noPayTax (PDP, EU pořízení, osvobozená plnění) se daň
            // dodavateli neplatí — celkem je základ, daň je informativní.
            $expectedTotal = $noPayTax ? $base : round($base + $tax, 2);
            if (abs($expectedTotal - $total) > 0.02) {
                $problems[] = $noPayTax
                    ? "celkem {$total} ≠ základ {$base} (daň se neplatí dodavateli)"
                    : "základ {$base} + daň {$tax} ≠ celkem {$total}";
            }
            if (!($noPayTax && $tax === 0.0)) {
                $expectedTax = round($base * $pct / 100.0, 2);
                if (abs($tax - $expectedTax) > max(0.05, abs($base) * 0.001)) {
                    $problems[] = "daň {$tax} neodpovídá sazbě {$pct} % ze základu {$base}"
                        . " (očekáváno ~{$expectedTax})";
                }
            }
            if ($problems !== []) {
                $result->addWarning(
                    'recap',
                    "Rekapitulace DPH, řádek {$code} {$pct} %: " . implode('; ', $problems) . '.',
                    'vat_recap_inconsistent',
                );
            }
        }

        $this->checkRowsAgainstDeclaredRecap($data, $recap, $resolved, $result);
    }

    /**
     * Σ řádkových cen per (kód, sazba) proti převzaté rekapitulaci — viz
     * `rows_recap_mismatch` v {@see validateDeclaredRecap}.
     *
     * @param array<string, mixed> $data
     * @param array<int, array<string, mixed>> $recap rekapitulace s už odvozenou sazbou
     * @param array{country: string, codes: array<string, array<string, mixed>>}|null $resolved
     */
    private function checkRowsAgainstDeclaredRecap(
        array $data,
        array $recap,
        ?array $resolved,
        ValidationResult $result,
    ): void {
        $rows = $this->resolveRowsForCompute($data);
        if ($rows === []) {
            return;
        }
        // Stejný klíč skupiny jako při výpočtu — validate() běží před
        // beforeSave, řádky i rekapitulace jsou tu ještě nenormalizované
        // (předmět plnění, procento k datu sazby).
        $vatCodes = $resolved['codes'] ?? null;
        $this->applyVatRatesToRows($rows, $data, $resolved);
        $this->normalizeReverseChargeSubjects($rows, $vatCodes);
        $this->normalizeReverseChargeSubjects($recap, $vatCodes);
        $fromTotal = (int) ($data['vat_mode'] ?? 1) === 2;

        $sums = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !VatLineScope::inRecap($row, $vatCodes)) {
                continue;
            }
            $key = $this->vatGroupKeyOf($row);
            $sums[$key] ??= ['sum' => 0.0, 'count' => 0];
            $sums[$key]['sum'] += DocRowCalculator::computePrice($row)['net_total'];
            $sums[$key]['count']++;
        }

        foreach ($recap as $r) {
            if (!is_array($r) || !empty($r['is_reverse_pair'])) {
                continue;
            }
            $key = $this->vatGroupKeyOf($r);
            $rowSum = round($sums[$key]['sum'] ?? 0.0, 2);
            $count  = $sums[$key]['count'] ?? 0;
            $expected = round((float) ($fromTotal ? ($r['total'] ?? 0) : ($r['base'] ?? 0)), 2);
            $limit = max(self::DECLARED_RECAP_TOLERANCE, 0.01 * $count);

            if (abs($rowSum - $expected) <= $limit) {
                continue;
            }
            $label = $fromTotal ? 'celkem' : 'základu';
            $result->addWarning(
                'rows',
                sprintf(
                    'Součet řádků %s %s %% (%s) neodpovídá %s v rekapitulaci (%s)'
                        . ' — řádky mohou být neúplné nebo špatně zadané.',
                    (string) ($r['vat_code'] ?? ''),
                    (string) (float) ($r['vat_pct'] ?? 0),
                    number_format($rowSum, 2, ',', ' '),
                    $label,
                    number_format($expected, 2, ',', ' '),
                ),
                'rows_recap_mismatch',
            );
        }
    }

    /**
     * Pokladna a směr podle typu dokladu (docs.core.docTypes):
     *
     * - typ se `series_binding: cash_desk` → `cash_desk` musí přijít z řady
     *   (řada bez pokladny = chyba formuláře `series_binding_missing`);
     * - nevázaný typ → `cash_desk` smí být vyplněná jen při platbě
     *   v hotovosti (`payment_method = 0`), jinak `cash_desk_requires_cash_payment`;
     * - typ s `trade_dir_column: cash_dir` → `cash_dir` je 1 nebo 2;
     *   ostatní typy musí mít 0.
     *
     * Neznámý typ (bez cfg) se nekontroluje — číselná řada už chybí výše.
     */
    protected function validateBindingAndDirection(array $data, ValidationResult $result): void
    {
        $docTypes = $this->config?->cfgItem('docs.core.docTypes');
        $docTypeKey = (string) ($data['doc_type'] ?? '');
        if (!is_array($docTypes) || !is_array($docTypes[$docTypeKey] ?? null)) {
            return;
        }
        $docType = $docTypes[$docTypeKey];

        if (($docType['series_binding'] ?? null) === 'cash_desk') {
            if (empty($data['cash_desk'])) {
                $result->addError(
                    ValidationError::FIELD_FORM,
                    'Číselná řada nemá přiřazenou pokladnu',
                    'series_binding_missing',
                );
            }
        } elseif (!empty($data['cash_desk']) && (int) ($data['payment_method'] ?? 1) !== 0) {
            $result->addError(
                'cash_desk',
                'Pokladnu lze zadat jen při platbě v hotovosti',
                'cash_desk_requires_cash_payment',
            );
        }

        $cashDir = (int) ($data['cash_dir'] ?? 0);
        if (($docType['trade_dir_column'] ?? null) === 'cash_dir') {
            if (CashDirection::tryFrom($cashDir)?->tradeDir() === null) {
                $result->addError(
                    'cash_dir',
                    'Směr pokladního dokladu musí být příjem nebo výdej',
                    'invalid_value',
                );
            }
        } elseif ($cashDir !== 0) {
            $result->addError(
                'cash_dir',
                'Směr pokladního dokladu se u tohoto typu dokladu nepoužívá',
                'invalid_value',
            );
        }
    }

    /**
     * Je hlavičkový partner povinný při potvrzení (stavy 40/80)?
     * Faktury ano; účetní doklad (cmnbkp) ne — partner žije per řádek
     * (zápočet má dva partnery, mzda závazek bez hlavičkového partnera).
     */
    protected function headPartnerRequired(): bool
    {
        return true;
    }

    /**
     * Předmět plnění u tuzemského přenesení daňové povinnosti (#89 D7):
     * kód DPH s příznakem `reverseCharge` ho vyžaduje při potvrzení dokladu
     * (stav 40 — Koncept ani V opravě se bez něj uložit smí, jinak by starý
     * doklad bez předmětu nešel otevřít k opravě); předmět mimo číselník
     * nebo neplatný k datu sazby svého řádku
     * ({@see VatRateDates::lineDate()}, #159 U7) je chyba vždy. Platí i v importním módu — nic se tiše nedoplňuje.
     *
     * Řádky: `rows.{index}.reverse_charge_code`. Řádky převzaté rekapitulace
     * (jen `vat_recap_source` 1 — přepočítaná vzniká z řádků): pole `recap`.
     * Předmět u jiného kódu chybou není, při uložení se vynuluje.
     *
     * @param array<string, mixed> $data
     */
    protected function validateReverseChargeSubjects(
        array &$data,
        ValidationResult $result,
        bool $requireFilled,
    ): void {
        if ((int) ($data['vat_mode'] ?? 1) === 0) {
            return;
        }
        // Kandidáti = položkové řádky s kódem DPH a řádky převzaté
        // rekapitulace; bez nich se země ani číselník nehledají.
        $rows = array_filter(
            $this->resolveRowsForCompute($data),
            static fn (mixed $row): bool => is_array($row)
                && (int) ($row['row_kind'] ?? 1) === 1 && !empty($row['vat_code']),
        );
        $recap = [];
        if ((int) ($data['vat_recap_source'] ?? 0) === 1) {
            $recap = isset($data['vatRecap']) && is_array($data['vatRecap']) && $data['vatRecap'] !== []
                ? $data['vatRecap']
                : $this->loadVatRecapFromDb($data['id'] ?? null);
        }
        if ($rows === [] && $recap === []) {
            return;
        }
        $resolved = $this->resolveVatCodesForDoc($data);
        if ($resolved === null) {
            return;
        }
        $country  = $resolved['country'];
        $vatCodes = $resolved['codes'];
        $resolver = $this->vatRateResolver();

        foreach ($rows as $i => $row) {
            $rateDate = VatRateDates::lineDate($data, $row, $this->config);
            $problem = ReverseChargeSubjects::problem($resolver, $country, $vatCodes, $row, $rateDate, $requireFilled);
            if ($problem !== null) {
                $result->addError(
                    "rows.{$i}." . ReverseChargeSubjects::COLUMN,
                    $problem['message'],
                    $problem['code'],
                );
            }
        }

        foreach ($recap as $r) {
            if (!is_array($r) || !empty($r['is_reverse_pair'])) {
                continue;
            }
            $rateDate = VatRateDates::lineDate($data, $r, $this->config);
            $problem = ReverseChargeSubjects::problem($resolver, $country, $vatCodes, $r, $rateDate, $requireFilled);
            if ($problem !== null) {
                $code = (string) ($r['vat_code'] ?? '');
                $pct  = (float) ($r['vat_pct'] ?? 0);
                $result->addError(
                    'recap',
                    "Rekapitulace DPH, řádek {$code} {$pct} %: {$problem['message']}.",
                    $problem['code'],
                );
            }
        }
    }

    /**
     * Řádek dokladu s DPH bez kódu DPH znamená „nevyplněno“ (#164 D2, U8):
     * nález `vat_code_missing` na `rows.{index}.vat_code`. Chyba při
     * potvrzení dokladu (stav 40, stejná podmínka jako chybějící předmět
     * plnění), jinak varování. Importní mód výjimku nemá (#166 D22): zdroj
     * posílá validní kód; řádek, který není plněním, má kód „Mimo DPH“.
     *
     * Netýká se dokladu Bez DPH (`vat_mode` 0, D3), textových řádků ani
     * kontačních řádků ({@see DocRowOperationRules::hasRowSide()} — formulář
     * jim pole Kód DPH nenabízí). Bez země registrace nebo konfigurace se
     * nekontroluje, jako u ostatních kontrol DPH.
     *
     * @param array<string, mixed> $data
     */
    protected function validateVatCodesFilled(array &$data, ValidationResult $result, bool $confirming): void
    {
        if ((int) ($data['vat_mode'] ?? 1) === 0) {
            return;
        }
        $rowOperations = $this->config?->cfgItem('docs.core.rowOperations');
        $rowOperations = is_array($rowOperations) ? $rowOperations : [];
        $missing = array_filter(
            $this->resolveRowsForCompute($data),
            static fn (mixed $row): bool => is_array($row)
                && VatLineScope::lacksCode($row)
                && !DocRowOperationRules::hasRowSide((string) ($row['operation'] ?? ''), $rowOperations),
        );
        if ($missing === [] || $this->resolveVatCodesForDoc($data) === null) {
            return;
        }
        foreach (array_keys($missing) as $i) {
            $confirming
                ? $result->addError("rows.{$i}.vat_code", VatLineScope::MISSING_CODE_MESSAGE, VatLineScope::MISSING_CODE)
                : $result->addWarning("rows.{$i}.vat_code", VatLineScope::MISSING_CODE_MESSAGE, VatLineScope::MISSING_CODE);
        }
    }

    /**
     * Kontroly data sazby DPH (#159 D9, D15, U4, U11) — nálezy dává
     * {@see VatRateDates}:
     *
     *  - `vat_rate_missing` — kód DPH řádku nebo řádku převzaté rekapitulace
     *    nemá k datu sazby sazbu. Chyba v přísném režimu (potvrzení dokladu,
     *    importní mód), v rozpracovaném dokladu varování: jinak by změna DPPD
     *    na hlavičce nešla uložit, dokud nejsou opravené řádky, a ty se řídí
     *    uloženou hlavičkou;
     *  - `vat_rate_date_required` — „vlastní datum dokladu“ bez data; chyba
     *    jen v přísném režimu, do té doby platí automatika;
     *  - `vat_rate_date_late` — vlastní datum pozdější než automatické;
     *    varování vždy.
     *
     * Řádky: `rows.{index}.vat_code` / `rows.{index}.vat_rate_date`; řádky
     * převzaté rekapitulace: pole `recap`. Oddaňovací pár vlastní kontrolu
     * nemá (U6). Bez země registrace nebo konfigurace se nekontroluje (U8).
     *
     * @param array<string, mixed> $data
     */
    protected function validateVatRates(array &$data, ValidationResult $result, bool $strict): void
    {
        if ((int) ($data['vat_mode'] ?? 1) === 0) {
            return;
        }
        foreach (VatRateDates::headProblems($data, $this->config, $strict) as $problem) {
            $this->addVatRateProblem($result, $problem, $problem['column'], $problem['message']);
        }

        $rows = array_filter(
            $this->resolveRowsForCompute($data),
            static fn (mixed $row): bool => is_array($row)
                && (int) ($row['row_kind'] ?? 1) === 1 && !empty($row['vat_code']),
        );
        $recap = [];
        if ((int) ($data['vat_recap_source'] ?? 0) === 1) {
            $recap = isset($data['vatRecap']) && is_array($data['vatRecap']) && $data['vatRecap'] !== []
                ? $data['vatRecap']
                : $this->loadVatRecapFromDb($data['id'] ?? null);
        }
        if ($rows === [] && $recap === []) {
            return;
        }
        $resolved = $this->resolveVatCodesForDoc($data);
        if ($resolved === null) {
            return;
        }
        $resolver = $this->vatRateResolver();

        foreach ($rows as $i => $row) {
            $problems = VatRateDates::lineProblems($resolver, $resolved['country'], $data, $row, $this->config, $strict);
            foreach ($problems as $problem) {
                $this->addVatRateProblem($result, $problem, "rows.{$i}.{$problem['column']}", $problem['message']);
            }
        }

        foreach ($recap as $r) {
            if (!is_array($r) || !empty($r['is_reverse_pair'])) {
                continue;
            }
            $problems = VatRateDates::lineProblems($resolver, $resolved['country'], $data, $r, $this->config, $strict);
            foreach ($problems as $problem) {
                $message = rtrim($problem['message'], '.');
                $this->addVatRateProblem($result, $problem, 'recap', "Rekapitulace DPH: {$message}.");
            }
        }
    }

    /**
     * Kód DPH řádku neodpovídá daňové skupině položky k datu sazby (#223
     * U37–U42): řádek dostal kód při výběru položky k tehdejšímu datu
     * a změna data (typicky DUZP přes hranici platnosti skupiny) mu ho
     * nechala. Nález `vat_code_group_changed` na `rows.{index}.vat_code` —
     * **vždy varování**, i při potvrzení: starý kód může být záměr. Kód ani
     * cena řádku se samy nepřepisují (U40).
     *
     * Kdy nález vzniká, říká jen {@see DocRowDefaults::staleGroupCode()} —
     * prodej v tuzemsku, položka se skupinou, kód, který tatáž skupina dává
     * v jiném období. Kód bez sazby k datu hlásí dál jen
     * {@see validateVatRates()}, řádek bez kódu {@see validateVatCodesFilled()}.
     * Importní mód nález nehlásí — převzatý doklad je fakt (U39).
     *
     * Kontext hlavičky je z **ukládaných** dat (DPPD už následuje DUZP).
     * Položky a skupiny řádků se načtou hromadně, počet dotazů na počtu
     * řádků nezávisí. Zpráva jmenuje řádek sama — banner varování u `rows.*`
     * popisek pole nemá (U42).
     *
     * @param array<string, mixed> $data
     */
    protected function validateVatGroupCodes(array &$data, ValidationResult $result): void
    {
        if ((int) ($data['vat_mode'] ?? 1) === 0
            || $this->isLockExempt($data)
            || $this->db === null
            || $this->config === null
        ) {
            return;
        }
        $resolved = $this->resolveVatCodesForDoc($data);
        if ($resolved === null) {
            return;
        }
        $context = DocHeadVatContext::fromHead($data, null, $this->config, $resolved['country']);
        if (!DocRowDefaults::isDomesticSale($context)) {
            return;
        }
        $rows = array_filter(
            $this->resolveRowsForCompute($data),
            static fn (mixed $row): bool => is_array($row)
                && (int) ($row['row_kind'] ?? 1) === 1 && !empty($row['item']) && !empty($row['vat_code']),
        );
        if ($rows === []) {
            return;
        }

        // Nová instance na každou validaci: pamatuje si položky a skupiny,
        // které se mezi dvěma uloženími mohly změnit.
        $defaults = new DocRowDefaults(new DataSourceConnection($this->db), $this->config);
        $defaults->preload($rows);

        foreach ($rows as $i => $row) {
            $expected = $defaults->staleGroupCode($row, $context);
            if ($expected === null) {
                continue;
            }
            $result->addWarning(
                "rows.{$i}.vat_code",
                self::vatGroupCodeMessage(
                    (int) $i + 1,
                    $row,
                    $expected,
                    $defaults->vatGroupName((int) $expected->vatGroup),
                    $resolved['codes'],
                ),
                'vat_code_group_changed',
            );
        }
    }

    /**
     * Text nálezu `vat_code_group_changed` (U42): číslo řádku, jeho text
     * a názvy kódů nese sama zpráva.
     *
     * @param array<string, mixed> $row
     * @param array<string, array<string, mixed>> $vatCodes definice kódů DPH země
     */
    private static function vatGroupCodeMessage(
        int $position,
        array $row,
        RowVatCode $expected,
        ?string $groupName,
        array $vatCodes,
    ): string {
        $label = static function (string $code) use ($vatCodes): string {
            $definition = $vatCodes[$code] ?? [];
            return (string) ($definition['fullName'] ?? $definition['name'] ?? $code);
        };
        $text = trim((string) ($row['description'] ?? ''));
        if (mb_strlen($text) > 40) {
            $text = rtrim(mb_substr($text, 0, 39)) . '…';
        }
        $date = (string) $expected->date;
        $date = DisplayDate::date($date, 'cs') ?? $date;
        $group = $groupName !== null ? "daňová skupina {$groupName}" : 'daňová skupina položky';
        $current = $label(trim((string) ($row['vat_code'] ?? '')));

        return "Řádek {$position}" . ($text !== '' ? " ({$text})" : '') . ": {$group} "
            . ($expected->code !== null
                ? "dává k {$date} kód {$label($expected->code)}, řádek má {$current}."
                : "nemá k {$date} kód DPH, řádek má {$current}.")
            . ' Zkontroluj ho.';
    }

    /** @param array{code: string, warning: bool} $problem */
    private function addVatRateProblem(ValidationResult $result, array $problem, string $column, string $message): void
    {
        $problem['warning']
            ? $result->addWarning($column, $message, $problem['code'])
            : $result->addError($column, $message, $problem['code']);
    }

    /**
     * Záchytná síť pro pohyby řádků při přechodu do 40 (V pořádku): řádky
     * uložené před zavedením pohybů nebo importem nešly přes
     * DocRowsDocument::validate, proto se tady zvalidují všechny znovu.
     * Chyby s konvencí `rows.{index}.{column}`.
     */
    protected function validateRowOperations(array &$data, ValidationResult $result): void
    {
        $cfg = $this->config?->cfgItem('docs.core.rowOperations');
        if (!is_array($cfg)) {
            return;
        }

        // Idempotentní — validate() i beforeSave() denormalizují také; tady
        // kvůli přímým voláním z podtříd / testů.
        $this->denormalizeFromSeries($data);
        $docType = (string) ($data['doc_type'] ?? '');
        if ($docType === '') {
            return;
        }

        $cashDir = (int) ($data['cash_dir'] ?? 0);
        // Systémové operace (asset.*) smí nést jen doklad ukládaný službou.
        $systemAllowed = !empty($data[DocRowOperationRules::SYSTEM_OPERATIONS_KEY]);
        foreach ($this->resolveRowsForCompute($data) as $i => $row) {
            foreach (DocRowOperationRules::validateRow($row, $docType, $cfg, $cashDir, $systemAllowed) as $err) {
                $result->addError("rows.{$i}.{$err['column']}", $err['message'], $err['code']);
            }
        }
    }

    /**
     * Opravný daňový doklad (#92 D2, D5; U4, U5) — jen při zapnutém
     * `corrective`; na typu bez příznaku (`docTypes[].corrective`) ho
     * `applyCorrectiveColumns` při uložení zahodí, takže se tam nekontroluje.
     *
     * U4 (vždy, i v konceptu a v import módu): vyplněný odkaz musí vést na
     * existující doklad typu s příznakem a ne na doklad sám
     * (`corrective_doc_invalid`); při potvrzení (40) navíc původní doklad
     * V pořádku (`corrective_doc_state`) a stejný partner
     * (`corrective_doc_partner_mismatch`). Opravný doklad k opravnému dokladu
     * je povolený. Bez databáze se kontroly odkazu přeskočí.
     *
     * U5 (potvrzení, i v importním módu — #166 D22): důvod opravy je
     * povinný (`correction_reason_required`); prázdný odkaz i číslo původního
     * dokladu je souhrnný opravný doklad — jen varování
     * (`correction_original_missing`), vymezení původních dokladů patří do
     * důvodu opravy.
     *
     * Běží ve `validate()`, tedy před `beforeSave` — odkaz čte z dat,
     * původní doklad z databáze, na pořadí hooků nespoléhá.
     *
     * @param array<string, mixed> $data
     */
    protected function validateCorrective(array $data, ValidationResult $result): void
    {
        if (empty($data['corrective'])) {
            return;
        }
        if ($this->config !== null && !DocTypes::isCorrective($this->config, (string) ($data['doc_type'] ?? ''))) {
            return;
        }
        $confirm = (int) ($data['docState'] ?? 10) === 40;
        $correctedId = (int) ($data['corrected_doc'] ?? 0);

        if ($correctedId > 0 && $this->db !== null) {
            $original = $this->loadCorrectedDoc($correctedId);
            if ($original === null) {
                $result->addError('corrected_doc', 'Původní doklad neexistuje', 'corrective_doc_invalid');
            } elseif ($correctedId === (int) ($data['id'] ?? 0)) {
                $result->addError('corrected_doc', 'Doklad nemůže opravovat sám sebe', 'corrective_doc_invalid');
            } elseif ($this->config !== null
                && !DocTypes::isCorrective($this->config, (string) ($original['doc_type'] ?? ''))
            ) {
                $result->addError(
                    'corrected_doc',
                    'Původní doklad není typu, ke kterému jde vystavit opravný doklad',
                    'corrective_doc_invalid',
                );
            } elseif ($confirm) {
                if ((int) ($original['docState'] ?? 0) !== 40) {
                    $result->addError(
                        'corrected_doc',
                        'Původní doklad musí být ve stavu V pořádku',
                        'corrective_doc_state',
                    );
                }
                if ((int) ($original['partner'] ?? 0) !== (int) ($data['partner'] ?? 0)) {
                    $result->addError(
                        'corrected_doc',
                        'Původní doklad má jiného partnera než opravný doklad',
                        'corrective_doc_partner_mismatch',
                    );
                }
            }
        }

        if (!$confirm) {
            return;
        }
        if (trim((string) ($data['correction_reason'] ?? '')) === '') {
            $result->addError('correction_reason', 'Důvod opravy je povinný', 'correction_reason_required');
        }
        if ($correctedId <= 0 && trim((string) ($data['corrected_doc_number'] ?? '')) === '') {
            $result->addWarning(
                'corrected_doc_number',
                'Opravný doklad nemá číslo původního dokladu — u souhrnné opravy uveď vymezení'
                . ' původních dokladů v důvodu opravy.',
                'correction_original_missing',
            );
        }
    }

    /**
     * Sloupce opravy při uložení (#92 U2, U3). Typ bez příznaku
     * (`docTypes[].corrective`) příznak zahodí a ostatní čtyři sloupce
     * vynuluje — bez konfigurace se o typu nic neví a krok neběží (vzor
     * `applyTotalRoundingAuto`). Doklad s příznakem v datech vypnutým (klíč
     * přítomný a prázdný) sloupce opravy vynuluje; chybějící klíč (uložení
     * bez formuláře) nic nemění. S odkazem na původní doklad přepíše číslo
     * (`doc_number`) a datum plnění (`vat_duzp`, bez něj `issue_date`)
     * původního dokladu — dokument je autorita, formulář je jen předvyplní.
     * Bez odkazu zůstávají ruční hodnoty (souhrnný opravný doklad).
     *
     * @param array<string, mixed> $data
     */
    protected function applyCorrectiveColumns(array &$data): void
    {
        if ($this->config !== null && !DocTypes::isCorrective($this->config, (string) ($data['doc_type'] ?? ''))) {
            $data['corrective'] = 0;
            $this->clearCorrectionColumns($data);
            return;
        }
        if (!array_key_exists('corrective', $data)) {
            return;
        }
        if (empty($data['corrective'])) {
            $data['corrective'] = 0;
            $this->clearCorrectionColumns($data);
            return;
        }
        $data['corrective'] = 1;
        $correctedId = (int) ($data['corrected_doc'] ?? 0);
        if ($correctedId <= 0 || $this->db === null) {
            return;
        }
        $original = $this->loadCorrectedDoc($correctedId);
        if ($original === null) {
            return;
        }
        $number = trim((string) ($original['doc_number'] ?? ''));
        $data['corrected_doc_number'] = $number !== '' ? $number : null;
        $data['corrected_doc_date'] = self::dateString($original['vat_duzp'] ?? null)
            ?? self::dateString($original['issue_date'] ?? null);
    }

    /** @param array<string, mixed> $data */
    private function clearCorrectionColumns(array &$data): void
    {
        foreach (['corrected_doc', 'corrected_doc_number', 'corrected_doc_date', 'correction_reason'] as $column) {
            $data[$column] = null;
        }
    }

    /**
     * Druh dokladu (#197 D7, U2, U5): musí existovat, nebýt smazaný
     * (archivovaný projde — historie, import) a patřit k typu dokladu.
     * Režim druhu číselné řady se nevynucuje: řídí jen formulář a výchozí
     * hodnotu, pokyn i převzatá historie smějí nést jiný druh. Platí i
     * v importním módu. Běží po `denormalizeFromSeries()` — typ je z řady.
     *
     * @param array<string, mixed> $data
     */
    protected function validateDocKind(array &$data, ValidationResult $result): void
    {
        if (!array_key_exists('doc_kind', $data)) {
            return;
        }
        $kindId = (int) ($data['doc_kind'] ?? 0);
        if ($kindId <= 0) {
            $data['doc_kind'] = null;
            return;
        }
        $kind = $this->loadDocKind($kindId);
        if ($kind === false) {
            return;
        }
        if ($kind === null) {
            $result->addError('doc_kind', 'Druh dokladu neexistuje', 'not_found');
        } elseif ($kind['docState'] === DocKinds::STATE_DELETED) {
            $result->addError('doc_kind', 'Druh dokladu je smazaný', 'invalid_state');
        } elseif ($kind['doc_type'] !== (string) ($data['doc_type'] ?? '')) {
            $result->addError(
                'doc_kind',
                "Druh „{$kind['name']}“ patří k jinému typu dokladu",
                'doc_kind_type_mismatch',
            );
        }
    }

    /**
     * Druh dokladu podle id; null = neexistuje, false = nejde ověřit (bez DB).
     *
     * @return array{id: int, name: string, code: string, doc_type: string, docState: int}|null|false
     */
    protected function loadDocKind(int $id): array|null|false
    {
        if ($this->db === null) {
            return false;
        }
        return DocKinds::find(new DataSourceConnection($this->db), $id);
    }

    /**
     * Původní doklad opravného dokladu z databáze — sloupce pro validaci
     * (typ, stav, partner) i denormalizaci (číslo, datum plnění). Null =
     * neexistuje. Sdílí `validateCorrective` a `applyCorrectiveColumns`.
     *
     * @return array<string, mixed>|null
     */
    protected function loadCorrectedDoc(int $id): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $row = $this->db->fetch(
            'SELECT [id], [doc_type], [docState], [partner], [doc_number], [vat_duzp], [issue_date]'
            . ' FROM [docs_core_heads] WHERE [id] = %i',
            $id,
        );
        return $row?->toArray();
    }

    /** Datum z databáze (Dibi DateTime) nebo z dat (string) jako `Y-m-d`; prázdné → null. */
    private static function dateString(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $text = trim((string) ($value ?? ''));
        return $text !== '' ? substr($text, 0, 10) : null;
    }

    /**
     * Import mód (#55 D26) zrcadlí doklad z cizího systému, needituje ho —
     * zámek období (documentLockProviders) obchází. Tentýž marker čte
     * beforeSave; tady je v `$data` ještě přítomný, protože gateway se ptá
     * před ním. Přiřazení ukazatelů do zamčené instance handlerem
     * (DocsHeadsVatPeriodHandler) import mód nijak neomezuje.
     */
    public function isLockExempt(array $data): bool
    {
        return is_array($data['_importNumber'] ?? null);
    }

    /**
     * Trvalý příznak dokladu převzatého importem (`imported`, #171 U11).
     * Marker `_importNumber` žije jen do beforeSave — handlery událostí ani
     * pozdější kontroly ho nevidí, proto se importní mód při vzniku dokladu
     * zapíše do sloupce. Nastavuje se jen při insertu; update hodnotu
     * nemění, takže převzatý doklad zůstává převzatý i po opravě mimo
     * importní mód a doklad pořízený v aplikaci se úpravou v importním módu
     * převzatým nestane. Hodnotu z payloadu nebere nikdy (sloupec je
     * systémový) — mimo import zůstává klíč nepřítomný a platí výchozí 0.
     */
    private function markImported(array &$data, ?array $originalData): void
    {
        unset($data['imported']);
        if ($originalData === null && $this->importMode) {
            $data['imported'] = 1;
        }
    }

    public function beforeSave(array &$data, ?array $originalData = null): void
    {
        // Import mode marker — virtual field, must be consumed + removed before
        // SQL. TableGateway::insertRow does not filter unknown columns, so a
        // leftover `_importNumber` would reach the INSERT and blow up with
        // "unknown column". Pull it out first, branch on it at the end.
        $importNumber = $data['_importNumber'] ?? null;
        unset($data['_importNumber']);
        // Marker služby se systémovými operacemi (validate ho už přečetl).
        unset($data[DocRowOperationRules::SYSTEM_OPERATIONS_KEY]);
        // Reset per save — the instance may be reused across documents.
        $this->importMode = is_array($importNumber);
        $this->markImported($data, $originalData);

        // Dobový snapshot partnera — druhé virtuální pole importu; stejně
        // jako `_importNumber` nesmí dojít do SQL. Mimo import mód se
        // ignoruje (transform ho mimo import ani neposílá).
        $snapshotPayload = $data['_importPartnerSnapshot'] ?? null;
        unset($data['_importPartnerSnapshot']);
        $this->importPartnerSnapshot = $this->importMode && is_array($snapshotPayload)
            ? $snapshotPayload
            : null;

        $this->trackStateChange($data, $originalData);

        // Před denormalizeFromSeries — resolver čte řadu z dat tak, jak přišla.
        $this->applyAuthorDefault($data, $originalData);

        $this->denormalizeFromSeries($data);
        $this->resolvePartnerBalance($data);
        $this->applyCorrectiveColumns($data);
        $this->followVatObligationDate($data, $originalData);
        $this->applyDateDefaults($data);
        $this->applyVatRateSource($data, $originalData);
        $this->applyHomeCurrency($data);
        $this->applyHomeCurrencyRate($data);
        $this->resolveAccountingPeriods($data);

        $this->computeAmounts($data, $originalData);

        // Number assignment: import mode forces the document's own number;
        // otherwise normal state-transition assignment from the series counter.
        if (is_array($importNumber)) {
            $this->applyImportNumber($data, $importNumber);
        } else {
            $this->processStateTransition($data, $originalData);
        }

        $this->maintainSnapshots($data, $originalData);
        $this->applyPaymentReferenceDefault($data);
    }

    /**
     * Výpočet částek dokladu bez uložení: řádky (`calculateRowPrice` /
     * `calculateRowVat`), rekapitulace DPH (převzatá nebo přepočítaná), součty
     * hlavičky, zaokrouhlení, dorovnání řádků a domácí měna. Jediný výpočetní
     * blok pro uložení (`beforeSave`) i náhled návrhu
     * (`DocumentApplier::preview`, tasks/exchange-preview-vat-recompute.md D1)
     * — náhled tak ukazuje přesně to, co skončí na dokladu.
     *
     * Bez vedlejších efektů mimo instanci: žádný zápis do DB, číslování,
     * snapshoty ani přechody stavů. Z DB čte jen zemi registrace DPH a
     * (u uloženého dokladu bez řádků v payloadu) aktuální řádky či
     * rekapitulaci. Nastavuje stav instance `$recapDeclared` a
     * `$computeVatCodes` (čtou je součty hlavičky během `sumTotals`
     * a dorovnání řádků) a `$computedRows` (čte
     * `persistRowComputedColumns()`); všechny na začátku resetuje — instance
     * může jít přes víc dokladů.
     *
     * Součty skončí v `$data` (`total_base`, `total_vat`, `total_amount`,
     * `total_rounding`), rekapitulace v `$data['vatRecap']`. Řádky se do
     * `$data['rows']` propagují jen když klíč existuje — přidáním by
     * header-only save přes child sync smazal řádky v DB.
     *
     * Subclassy přetěžují dílčí kroky (`sumTotals`,
     * `headTotalsIncludeRowsOutsideRecap`) nebo tuto metodu
     * (`AccountingDocument` vynucuje `vat_mode` 0) — proto je výpočet metodou
     * dokumentu, ne statickým kalkulátorem.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $originalData Stav v DB při update —
     *        rozhoduje přechod zdroje rekapitulace ({@see useDeclaredRecap}).
     * @return array{rows: array<int, array<string, mixed>>, recap: array<int, array<string, mixed>>, recapDeclared: bool}
     */
    public function computeAmounts(array &$data, ?array $originalData = null): array
    {
        // Reset per výpočet — viz docblock.
        $this->recapDeclared = false;
        $this->computedRows = [];
        $this->computeVatCodes = null;

        // Resolve rows for computation. Two scenarios:
        //   1. Client sent rows in payload (e.g. future mass-edit flow) — use them.
        //   2. Header-only save — rows are managed via sub-form, so they're
        //      not in the payload. Load current state from DB so totals and
        //      VAT recap reflect reality.
        // We compute on a local variable and never write rows back to $data:
        // TableGateway only syncs child sets that are present in $data, so
        // omitting them protects existing DB rows from being wiped.
        $vatMode = (int) ($data['vat_mode'] ?? 1);
        $resolved = $this->resolveVatCodesForDoc($data);
        $vatCodes = $resolved['codes'] ?? null;
        $this->computeVatCodes = $vatCodes;
        $rowsForCompute = $this->resolveRowsForCompute($data);
        // Předmět plnění jen u kódů přenesení (#89 D7): řádky z payloadu se
        // s vynulovanou hodnotou i uloží; řádky ze sub-formuláře nuluje
        // DocRowsDocument, tady jde jen o klíč skupiny rekapitulace.
        $this->normalizeReverseChargeSubjects($rowsForCompute, $vatCodes);
        // Procento se nezadává (#159 D1): odvodí se z kódu a data sazby řádku
        // dřív, než z něj řádek spočítá daň a rekapitulace složí skupiny.
        $this->applyVatRatesToRows($rowsForCompute, $data, $resolved);
        foreach ($rowsForCompute as &$row) {
            $this->calculateRowPrice($row);
            $this->calculateRowVat($row, $vatMode, $vatCodes);
        }
        unset($row);

        $declared = $this->useDeclaredRecap($data, $originalData);
        $recap = $declared
            ? $this->takeOverVatRecapitulation($data, $resolved)
            : $this->buildVatRecapitulation($data, $rowsForCompute, $resolved);
        $this->recapDeclared = $declared && $recap !== [];
        $data['vatRecap'] = $recap;
        $tolerance = $this->recapDeclared ? self::DECLARED_RECAP_TOLERANCE : null;

        $this->sumTotals($data, $recap, $rowsForCompute);
        $this->applyTotalRoundingAuto($data);
        $this->applyTotalRounding($data);
        // Dorovnání řádků na rekapitulaci v měně dokladu (I5) — v domácí
        // měně ho dělá applyDomesticAmounts nad už dorovnanými cur hodnotami,
        // takže při kurzu 1 jsou obě měny shodné.
        $this->reconcileRowsToRecap($rowsForCompute, $recap, '', $tolerance);
        $this->applyDomesticAmounts($data, $rowsForCompute, $recap, $vatCodes, $tolerance);

        // Propagate computed values back into the payload child set so the
        // gateway's child sync writes them (covers new rows without id).
        // Only when the key already exists — adding it would trigger child
        // sync and wipe DB rows on header-only saves.
        if (array_key_exists('rows', $data) && is_array($data['rows'])) {
            $data['rows'] = $rowsForCompute;
        }
        $this->computedRows = $rowsForCompute;

        return [
            'rows'          => $rowsForCompute,
            'recap'         => $recap,
            'recapDeclared' => $this->recapDeclared,
        ];
    }

    /**
     * Get the rows we should compute on. If the client provided rows in the
     * payload, use those. Otherwise read current state from the database.
     * Returns an empty array for new records (no id yet).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function resolveRowsForCompute(array $data): array
    {
        if (array_key_exists('rows', $data) && is_array($data['rows'])) {
            return $data['rows'];
        }
        if (empty($data['id']) || $this->db === null) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT * FROM [docs_core_rows] WHERE [doc_head] = %i ORDER BY [order_pos]',
            (int) $data['id'],
        );
        return array_map(
            fn($r) => $r instanceof \Dibi\Row ? $r->toArray() : (array) $r,
            $rows,
        );
    }

    /**
     * Přechod docState (Document::trackStateChange) + čas poslední změny
     * stavu `doc_state_changed_at` — vstup pro alert check
     * `docs.core.stale_in_repair` (doklady visící v 80 V opravě > 24 h).
     */
    protected function trackStateChange(array &$data, ?array $originalData): void
    {
        parent::trackStateChange($data, $originalData);

        // Nový záznam i změna stavu: NOW. Stejný stav: zachovej původní
        // hodnotu (sloupec je `system: true`, klient ji neposílá); fallback
        // NOW pro řádek před backfillem (defenzivně).
        // Místní čas zdroje dat (#179 D1) — čte ho mimo jiné evidence tržeb
        // jako čas tržby.
        if ($originalData === null || $this->stateTransition !== null) {
            $data['doc_state_changed_at'] = $this->currentTime()->format('Y-m-d H:i:s');
            return;
        }
        $data['doc_state_changed_at'] = $originalData['doc_state_changed_at']
            ?? $this->currentTime()->format('Y-m-d H:i:s');
    }

    public function afterPersist(array $data): void
    {
        if ($this->db === null || empty($data['id'])) {
            return;
        }

        $this->ensureDocNumberPlaceholder($data);
        $this->persistRowComputedColumns();
    }

    private function ensureDocNumberPlaceholder(array $data): void
    {
        $current = $this->db?->fetch(
            'SELECT [doc_number] FROM [docs_core_heads] WHERE [id] = %i',
            (int) $data['id'],
        );
        if ($current === null) {
            return;
        }

        $docNumber = (string) ($current['doc_number'] ?? '');
        if ($docNumber !== '') {
            return;
        }

        $placeholder = '!' . str_pad((string) $data['id'], 10, '0', STR_PAD_LEFT);
        $this->executeSql(
            'UPDATE [docs_core_heads] SET [doc_number] = %s WHERE [id] = %i',
            $placeholder,
            (int) $data['id'],
        );
    }

    /**
     * Persist computed row columns from the last beforeSave run by direct
     * per-id UPDATEs — never through the child-sync payload (missing 'rows'
     * key must keep protecting DB rows from a wipe). Rows without id (new
     * rows in a full-sync payload) are written by the gateway's child sync
     * instead, because beforeSave propagates computed values into
     * $data['rows'].
     *
     * Public: DocRowsDocument::recomputeHeader calls it inside its own
     * transaction after re-running the compute pipeline.
     */
    public function persistRowComputedColumns(): void
    {
        if ($this->db === null) {
            return;
        }
        foreach ($this->computedRows as $row) {
            $rowId = (int) ($row['id'] ?? 0);
            if ($rowId === 0) {
                continue;
            }
            $columns = [
                'vat_base'       => $row['vat_base']       ?? null,
                'vat_amount'     => $row['vat_amount']     ?? null,
                'vat_total'      => $row['vat_total']      ?? null,
                'vat_base_dom'   => $row['vat_base_dom']   ?? null,
                'vat_amount_dom' => $row['vat_amount_dom'] ?? null,
                'vat_total_dom'  => $row['vat_total_dom']  ?? null,
            ];
            // Procento a datum sazby (#159 D1, D6): uložení hlavičky bez řádků
            // v payloadu (změna DPPD nebo přepínače) je tudy propíše do řádků
            // v DB. Jen klíče, které řádek nese — řádek z payloadu bez
            // procenta, u kterého se nic neodvodilo (U8), uložené nepřepíše.
            foreach (['vat_pct', VatRateDates::COLUMN] as $column) {
                if (array_key_exists($column, $row)) {
                    $columns[$column] = $row[$column];
                }
            }
            $this->executeSql('UPDATE [docs_core_rows] SET %a WHERE [id] = %i', $columns, $rowId);
        }
    }

    // ── Defaults ────────────────────────────────────────────────────────────

    /**
     * Denormalizace z číselné řady: `doc_type` vždy; pro typ se
     * `series_binding` i vázaná entita (BINDING_HEAD_COLUMNS) — hodnota
     * z řady přepíše payload bez ohledu na to, co poslal klient (pokladna
     * je u vázaných typů systémová jako doc_type). Pro nevázané typy se
     * `cash_desk` z payloadu nechává (uživatelský u hotově placené faktury).
     */
    /**
     * Osoba pro saldokonto (`partner_balance`, #72 D2) + terminál / brána
     * (`payment_terminal`): jediná autorita je PartnerBalanceResolver, volaný
     * z validate() i beforeSave() (idempotentní). V import módu se explicitně
     * poslaný ruční plátce respektuje — ve validate import poznáme podle
     * `_importNumber` v payloadu, v beforeSave podle `$importMode`.
     *
     * @return string zdroj hodnoty (PartnerBalanceResolver::SOURCE_*)
     */
    protected function resolvePartnerBalance(array &$data): string
    {
        $import = $this->importMode || $this->isLockExempt($data);
        return (new PartnerBalanceResolver($this->db, $this->config))->resolve($data, $import);
    }

    /**
     * Platba bránou (payment_method 5) na prodejním dokladu vyžaduje vybranou
     * bránu — bez ní by pohledávka neměla plátce. Ostatní kombinace bez chyby:
     * DS bez terminálů funguje jako dřív (plátce = partner).
     */
    protected function validatePaymentIntermediary(array $data, ValidationResult $result): void
    {
        if (PartnerBalanceResolver::isSalesDirection($data, $this->config)
            && (int) ($data['payment_method'] ?? 1) === PartnerBalanceResolver::METHOD_GATEWAY
            && empty($data['payment_terminal'])
        ) {
            $result->addError(
                'payment_terminal',
                'Platba bránou vyžaduje vybranou platební bránu — založ ji v číselníku Platební terminály a brány',
                'payment_terminal_required',
            );
        }
    }

    /**
     * Autor dokladu („Vystavil“, #93 D1) — jen při vzniku a jen když ho
     * volající neurčil (pořadí drží DocAuthorResolver). Update autora nemění,
     * pokud ho nepošle formulář.
     */
    protected function applyAuthorDefault(array &$data, ?array $originalData): void
    {
        if ($originalData !== null || $this->db === null) {
            return;
        }
        (new DocAuthorResolver($this->db, $this->settings))->apply($data);
    }

    protected function denormalizeFromSeries(array &$data): void
    {
        if (empty($data['number_series']) || $this->db === null) {
            return;
        }
        $row = $this->db->fetch(
            'SELECT [doc_type], [cash_desk], [warehouse] FROM [docs_core_number_series] WHERE [id] = %i',
            (int) $data['number_series'],
        );
        if ($row === null) {
            return;
        }
        $series = $row->toArray();
        if (isset($series['doc_type'])) {
            $data['doc_type'] = (string) $series['doc_type'];
        }

        $docTypes = $this->config?->cfgItem('docs.core.docTypes');
        $binding = is_array($docTypes) ? ($docTypes[$data['doc_type']]['series_binding'] ?? null) : null;
        if (is_string($binding) && isset(self::BINDING_HEAD_COLUMNS[$binding])) {
            $value = $series[$binding] ?? null;
            $data[self::BINDING_HEAD_COLUMNS[$binding]] = $value !== null ? (int) $value : null;
        }
    }

    protected function applyDateDefaults(array &$data): void
    {
        // Nedaňový doklad (zálohová faktura, #79 D1) DUZP ani DPPD nemá —
        // nuluje se i hodnota z payloadu / importu. Rozhoduje atribut typu,
        // ne subclass: DocHeadRecomputer instancuje base a jede tudy taky.
        $taxDocument = DocTypes::isTaxDocument($this->config, (string) ($data['doc_type'] ?? ''));
        if (!$taxDocument) {
            $data['vat_duzp'] = null;
            $data['vat_dppd'] = null;
        }
        if (!empty($data['issue_date'])) {
            if ($taxDocument && empty($data['vat_duzp'])) {
                $data['vat_duzp'] = $data['issue_date'];
            }
            // Přijatá faktura patří do období DUZP (#103 D78, AccountingDateRule),
            // ostatní typy k datu vystavení — DUZP se proto doplňuje první.
            if (empty($data['accounting_date'])) {
                $data['accounting_date'] = AccountingDateRule::usesDuzp((string) ($data['doc_type'] ?? '')) && !empty($data['vat_duzp'])
                    ? $data['vat_duzp']
                    : $data['issue_date'];
            }
        }
        if ($taxDocument && !empty($data['vat_duzp']) && empty($data['vat_dppd'])) {
            $data['vat_dppd'] = $data['vat_duzp'];
        }
        if (!empty($data['issue_date']) && empty($data['due_date'])) {
            $days = $this->resolvePartnerPaymentTermDays($data['partner'] ?? null)
                ?? self::DEFAULT_PAYMENT_TERM_DAYS;
            $data['due_date'] = (new \DateTimeImmutable((string) $data['issue_date']))
                ->modify("+{$days} days")
                ->format('Y-m-d');
        }
    }

    /**
     * DPPD následuje změnu DUZP u daňového dokladu směru prodej (#159 U13,
     * pravidlo {@see VatRateDates::followObligationDate()}): formulář faktury
     * vydané, prodejky ani příjmového pokladního dokladu DPPD neukazuje
     * a `applyDateDefaults` ho doplňuje jen prázdné. Přijatý doklad má DPPD
     * jako samostatný viditelný údaj (DUZP dodavatele) — tam se nenásleduje.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $originalData uložený stav; null = nový doklad
     */
    protected function followVatObligationDate(array &$data, ?array $originalData): void
    {
        if ($originalData === null || !$this->vatObligationDateFollows($data)) {
            return;
        }
        VatRateDates::followObligationDate($data, $originalData);
    }

    /** @param array<string, mixed> $data */
    private function vatObligationDateFollows(array $data): bool
    {
        return self::resolveTradeDir($data, $this->config) === 1
            && DocTypes::isTaxDocument($this->config, (string) ($data['doc_type'] ?? ''));
    }

    /**
     * Uložené DUZP a DPPD pro {@see followVatObligationDate()} ve validaci
     * (ta originál nedostává). null = nový doklad, doklad bez DB, nebo typ,
     * u kterého se DPPD nenásleduje — pak se do DB nesahá.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    private function storedVatDates(array $data): ?array
    {
        if (empty($data['id']) || $this->db === null || !$this->vatObligationDateFollows($data)) {
            return null;
        }
        $row = $this->db->fetch(
            'SELECT [vat_duzp], [vat_dppd] FROM [docs_core_heads] WHERE [id] = %i',
            (int) $data['id'],
        );
        if ($row === null || $row === false) {
            return null;
        }
        return $row instanceof \Dibi\Row ? $row->toArray() : (array) $row;
    }

    protected function resolvePartnerPaymentTermDays(mixed $partnerId): ?int
    {
        if ($partnerId === null || $this->db === null) {
            return null;
        }
        $row = $this->db->fetch(
            'SELECT [payment_term_days] FROM [base_persons_persons] WHERE [id] = %i',
            (int) $partnerId,
        );
        if ($row === null) {
            return null;
        }
        $days = $row['payment_term_days'] ?? null;
        return $days !== null ? (int) $days : null;
    }

    /**
     * Domácí měna pro validaci: z dat, jinak z nastavení `economy.homeCurrency`
     * (stejně jako applyHomeCurrency, které běží až po validate).
     */
    protected function homeCurrencyFor(array $data): string
    {
        if (!empty($data['home_currency'])) {
            return strtolower((string) $data['home_currency']);
        }
        $value = $this->settings?->get('economy.homeCurrency');
        return is_string($value) && $value !== '' ? strtolower($value) : 'czk';
    }

    /**
     * Doklad v domácí měně má vždy kurz 1 (#121 U4): přepnutí měny z cizí na
     * domácí ve formuláři nechávalo skrytý kurz a částky `_dom` vycházely
     * vynásobené. Běží hned za applyHomeCurrency, před computeAmounts.
     */
    protected function applyHomeCurrencyRate(array &$data): void
    {
        if (strtolower((string) ($data['doc_currency'] ?? '')) === strtolower((string) ($data['home_currency'] ?? ''))) {
            $data['exchange_rate'] = 1;
        }
    }

    protected function applyHomeCurrency(array &$data): void
    {
        if (empty($data['home_currency'])) {
            // Settings `economy.homeCurrency` (ds-setup.md §5.2); nerozhodnutý
            // klíč → 'czk', tedy dnešní chování. Store injektuje TableGateway.
            $value = $this->settings?->get('economy.homeCurrency');
            $data['home_currency'] = is_string($value) && $value !== '' ? $value : 'czk';
        }
        if (empty($data['doc_currency'])) {
            $data['doc_currency'] = $data['home_currency'];
        }
    }

    // ── Accounting period resolvers ─────────────────────────────────────────

    /**
     * Doklad otevíracího / uzávěrkového období (`fiscal_period_type`, #69
     * D20) jde do jednodenního měsíce Otevření / Uzavření roku účetního
     * data, ne do běžného měsíce; ostatní doklady do běžného měsíce.
     */
    protected function resolveAccountingPeriods(array &$data): void
    {
        if (!empty($data['accounting_date'])) {
            $data['fiscal_year']  = $this->resolveFiscalYearId((string) $data['accounting_date']);
            $periodType = FiscalMonthLookup::PERIOD_TYPE_BY_CODE[(string) ($data['fiscal_period_type'] ?? '')] ?? null;
            $data['fiscal_month'] = $periodType !== null && $data['fiscal_year'] !== null && $this->db !== null
                ? FiscalMonthLookup::monthIdForYearAndType($this->db, (int) $data['fiscal_year'], $periodType)
                : $this->resolveFiscalMonthId((string) $data['accounting_date']);
        }
        // Zařazení do instancí tvrzení DPH (vat_period/cs_period/rs_period) je
        // věc economy.vat — DocsHeadsVatPeriodHandler (beforeSave event).
    }

    /** Fiskální rok účetního data — sdílený dotaz FiscalYearLookup (čítač čísel ho klíčuje). */
    protected function resolveFiscalYearId(string $accountingDate): ?int
    {
        if ($this->db === null) {
            return null;
        }
        return FiscalYearLookup::yearIdForDate($this->db, $accountingDate);
    }

    /**
     * Běžný měsíc (period_type 1) obsahující účetní datum — sdílený dotaz
     * FiscalMonthLookup, tentýž používá FiscalMonthLockProvider pro nový
     * měsíc dokladu před uložením (#55 D27).
     */
    protected function resolveFiscalMonthId(string $accountingDate): ?int
    {
        if ($this->db === null || $accountingDate === '') {
            return null;
        }
        return FiscalMonthLookup::monthIdForDate($this->db, $accountingDate);
    }

    // ── Row calculations ────────────────────────────────────────────────────

    /**
     * Cena řádku — tenká obálka nad DocRowCalculator::computePrice (sdílený
     * s živým přepočtem v DocRowsForm, #71). Záměrně zachovává dočasnou
     * mutaci `total_price` = cena PO slevě: na ní stojí calculateRowVat
     * (dostává $row), buildVatRecapitulation (fallback na total_price)
     * i sumTotals. Do DB z řádku jdou jen vat_* (persistRowComputedColumns),
     * takže zlevněná hodnota se neuloží. Kdo mutaci „opraví", rozbije součty
     * i rekapitulaci — hlídají to DocDocument*Test.
     */
    protected function calculateRowPrice(array &$row): void
    {
        if ((int) ($row['row_kind'] ?? 1) !== 1) {
            $row['total_price'] = null;
            return;
        }
        $price = DocRowCalculator::computePrice($row);
        $row['unit_price']  = $price['unit_price'];
        $row['total_price'] = $price['net_total'];
    }

    /**
     * DPH řádku — obálka nad DocRowCalculator::computeVat nad `total_price`
     * po slevě (viz calculateRowPrice).
     *
     * @param array<string, array<string, mixed>>|null $vatCodes VAT code
     *        definitions for the document's country (from resolveVatCodesForDoc).
     *        Null = country/config unresolved → compute without code semantics.
     */
    protected function calculateRowVat(array &$row, int $vatMode, ?array $vatCodes = null): void
    {
        $vat = DocRowCalculator::computeVat(
            (float) ($row['total_price'] ?? 0),
            $row,
            $vatMode,
            $vatCodes,
        );
        $row['vat_base']   = $vat['vat_base'];
        $row['vat_amount'] = $vat['vat_amount'];
        $row['vat_total']  = $vat['vat_total'];
    }

    // ── VAT recapitulation ──────────────────────────────────────────────────

    /**
     * Rekapitulace DPH per (kód, sazba) — autorita dokladu (viz
     * `docs/vat-calculation.md`). Metodu výpočtu vybírá `vat_calc_source`
     * dokladu: `0 z hlavičky` (norma § 37 odst. 1 ZDPH — daň se počítá
     * jednou ze součtu řádkových cen ve sazbě) nebo `1 z řádků` (historický
     * režim — součet řádkových, samostatně zaokrouhlených hodnot).
     *
     * @param array<int, array<string, mixed>> $rowsOverride Pre-computed rows; falls back to $data['rows'] when empty.
     * @return array<int, array<string, mixed>>
     */
    protected function buildVatRecapitulation(array &$data, array $rowsOverride = [], ?array $resolved = null): array
    {
        $rows = $rowsOverride !== []
            ? $rowsOverride
            : ($data['rows'] ?? []);
        if (!is_array($rows) || $rows === []) {
            return [];
        }

        $resolved ??= $this->resolveVatCodesForDoc($data);
        if ($resolved === null) {
            return [];
        }
        $vatCodes = $resolved['codes'];
        $vatMode = (int) ($data['vat_mode'] ?? 1);
        $calcSource = (int) ($data['vat_calc_source'] ?? 0);

        // Předmět plnění jen u kódů přenesení (#89 D7) — přímé volání mimo
        // computeAmounts dostává řádky tak, jak jsou; idempotentní.
        $this->normalizeReverseChargeSubjects($rows, $vatCodes);

        // 1. Group rows by (vat_code, vat_pct, předmět plnění) — co se sčítá,
        //    určuje metoda
        $grouped = $calcSource === 1
            ? $this->groupRowVatForRecap($rows, $vatCodes)
            : $this->groupRowPricesForRecap($rows, $vatCodes);

        // Datum sazby skupiny = datum jejího prvního řádku, jen při zdroji
        // „vlastní datum na řádcích“ (#159 U5); klíč skupiny ho neobsahuje.
        $withRateDates = VatRateDates::source($data, $this->config) === VatRateDates::SOURCE_ROWS;

        // 2. For each group build primary line + optional reverse charge pair
        $recap = [];
        $sortOrder = 0;
        $exchRate = (float) ($data['exchange_rate'] ?? 1.0);
        if ($exchRate <= 0) {
            $exchRate = 1.0;
        }
        $vatRoundingMode = (int) ($data['vat_rounding_mode'] ?? 0);

        foreach ($grouped as $entry) {
            $code = $entry['vat_code'];
            if (!isset($vatCodes[$code])) {
                // Řádek s neexistujícím DPH kódem je datová chyba, kterou musí
                // uživatel opravit — ne tichá ztráta skupiny ze součtů.
                throw new \DomainException("Neznámý DPH kód '{$code}' — opravte řádky dokladu.");
            }
            $codeDef = $vatCodes[$code];

            // Samovyměření (kód s reverseVatCode): primární řádek nese
            // spočtenou daň — je to nárok na odpočet (DPH přiznání ř. 43/44)
            // a předloha pro stranu MD v účetnictví. Do total se ale počítá
            // jen daň placená dodavateli, u noPayTax tedy zůstává jen základ.
            $selfAssessed = !empty($codeDef['reverseVatCode'])
                && isset($vatCodes[(string) $codeDef['reverseVatCode']]);

            $amounts = $calcSource === 1
                ? $this->recapAmountsFromRows($entry)
                : $this->recapAmountsFromHeader($entry, $vatMode, $codeDef, $selfAssessed, $vatRoundingMode);
            $base = $amounts['base'];
            $tax  = $amounts['tax'];
            $payableTax = empty($codeDef['noPayTax']) ? $tax : 0.0;

            $rateDate = $withRateDates ? ($entry['rate_date'] ?? null) : null;

            $primary = [
                'vat_code'        => $code,
                'vat_pct'         => $entry['vat_pct'],
                VatRateDates::COLUMN => $rateDate,
                ReverseChargeSubjects::COLUMN => $entry['subject'] ?? null,
                'base'            => $base,
                'tax'             => $tax,
                'total'           => round($base + $payableTax, 2),
                'sum_base'        => (int) ($codeDef['sumBase']  ?? 1),
                'sum_tax'         => (int) ($codeDef['sumTax']   ?? 1),
                'sum_total'       => (int) ($codeDef['sumTotal'] ?? 1),
                'is_reverse_pair' => 0,
                'order_pos'       => $sortOrder++,
            ];
            $primary['base_dom']  = self::toHome($primary['base'], $exchRate);
            $primary['tax_dom']   = self::toHome($primary['tax'], $exchRate);
            $primary['total_dom'] = self::toHome($primary['total'], $exchRate);
            if ($selfAssessed && $exchRate !== 1.0) {
                // Samovyměření v cizí měně (#103 D80, docs/vat-calculation.md):
                // daň v domácí měně = základ v domácí měně × sazba, ne přepočet
                // daně spočtené v měně dokladu — ten se liší o haléře.
                $primary['tax_dom']   = $this->homeTax($primary['base_dom'], (float) $entry['vat_pct'], $vatRoundingMode);
                $primary['total_dom'] = round($primary['base_dom'] + (empty($codeDef['noPayTax']) ? $primary['tax_dom'] : 0.0), 2);
            }
            $recap[] = $primary;

            // Reverse charge — generate paired (oddanění) row. Samovyměření je
            // z definice ve stejné sazbě jako nárok na odpočet, takže pár dědí
            // vat_pct i daň primární skupiny — žádný rate resolver není třeba.
            if ($selfAssessed) {
                $reverseCodeKey = (string) $codeDef['reverseVatCode'];
                $reverseDef     = $vatCodes[$reverseCodeKey];

                $paired = [
                    'vat_code'        => $reverseCodeKey,
                    'vat_pct'         => $entry['vat_pct'],
                    VatRateDates::COLUMN => $rateDate,
                    // Oddaňovací pár nese předmět své skupiny (#89 D7).
                    ReverseChargeSubjects::COLUMN => $entry['subject'] ?? null,
                    'base'            => $base,
                    'tax'             => $tax,
                    'total'           => round($base + $tax, 2),
                    'sum_base'        => (int) ($reverseDef['sumBase']  ?? 1),
                    'sum_tax'         => (int) ($reverseDef['sumTax']   ?? 1),
                    'sum_total'       => (int) ($reverseDef['sumTotal'] ?? 1),
                    'is_reverse_pair' => 1,
                    'order_pos'       => $sortOrder++,
                ];
                // Oddaňovací pár nese tytéž částky v domácí měně jako primární
                // skupina (vč. daně ze základu v domácí měně, D80).
                $paired['base_dom']  = $primary['base_dom'];
                $paired['tax_dom']   = $primary['tax_dom'];
                $paired['total_dom'] = round($paired['base_dom'] + $paired['tax_dom'], 2);
                $recap[] = $paired;
            }
        }

        return $recap;
    }

    /**
     * Seskupení pro metodu `0 z hlavičky`: sčítá **ceny řádků** (`total_price`
     * po slevě — viz calculateRowPrice). Co cena znamená, řeší `vat_mode`
     * v recapAmountsFromHeader (mode 1 základ, mode 2 celkem s daní).
     *
     * Do rekapitulace patří položkový řádek s DPH kódem, který není „Mimo
     * DPH“ ({@see VatLineScope::inRecap()}); `vat_pct` smí být legitimně 0
     * (osvobozeno / 0% kódy), takže filtrovat přes `empty($row['vat_pct'])`
     * nelze — základ té skupiny by ze recapu i ze součtů hlavičky zmizel.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, array<string, mixed>>|null $vatCodes
     * @return array<string, array{vat_code: string, vat_pct: float, rate_date: ?string, subject: ?string, price: float, base: float, tax: float}>
     */
    private function groupRowPricesForRecap(array $rows, ?array $vatCodes): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            if (!VatLineScope::inRecap($row, $vatCodes)) {
                continue;
            }
            $key = $this->vatGroupKeyOf($row);
            $grouped[$key] ??= [
                'vat_code' => (string) $row['vat_code'],
                'vat_pct'  => (float) ($row['vat_pct'] ?? 0),
                'rate_date' => VatRateDates::dateString($row[VatRateDates::COLUMN] ?? null),
                'subject'  => ReverseChargeSubjects::value($row[ReverseChargeSubjects::COLUMN] ?? null),
                'price'    => 0.0,
                'base'     => 0.0,
                'tax'      => 0.0,
            ];
            $grouped[$key]['price'] += (float) ($row['total_price'] ?? $row['vat_base'] ?? 0);
        }
        return $grouped;
    }

    /**
     * Seskupení pro historickou metodu `1 z řádků`: sčítá řádkové,
     * samostatně zaokrouhlené `vat_base` / `vat_amount` (calculateRowVat).
     * Sémantiku kódu (noPayTax, samovyměření) i režimu už nesou řádkové
     * hodnoty, takže recapAmountsFromRows je jen jejich součet.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, array<string, mixed>>|null $vatCodes
     * @return array<string, array{vat_code: string, vat_pct: float, rate_date: ?string, subject: ?string, price: float, base: float, tax: float}>
     */
    private function groupRowVatForRecap(array $rows, ?array $vatCodes): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            if (!VatLineScope::inRecap($row, $vatCodes)) {
                continue;
            }
            $key = $this->vatGroupKeyOf($row);
            $grouped[$key] ??= [
                'vat_code' => (string) $row['vat_code'],
                'vat_pct'  => (float) ($row['vat_pct'] ?? 0),
                'rate_date' => VatRateDates::dateString($row[VatRateDates::COLUMN] ?? null),
                'subject'  => ReverseChargeSubjects::value($row[ReverseChargeSubjects::COLUMN] ?? null),
                'price'    => 0.0,
                'base'     => 0.0,
                'tax'      => 0.0,
            ];
            $grouped[$key]['base'] += (float) ($row['vat_base'] ?? $row['total_price'] ?? 0);
            $grouped[$key]['tax']  += (float) ($row['vat_amount'] ?? 0);
        }
        return $grouped;
    }

    /**
     * Metoda `0 z hlavičky` (norma § 37 odst. 1 ZDPH): daň se počítá **jednou**
     * ze součtu cen skupiny, ne po řádcích. `vat_rounding_mode` se aplikuje na
     * dokladové úrovni — při `vat_mode` 1 na daň, při `vat_mode` 2 na základ
     * (daň je pak rozdíl, aby celková částka dokladu byla přesně Σ řádkových
     * cen).
     *
     * `noPayTax` (tuzemská PDP, EU pořízení, osvobozená plnění) zůstává zdola:
     * cena je základ i celkem, daň je informativní nárok na odpočet jen
     * u samovyměření — i v mode 2, kde by zpětný rozpočet byl chybný
     * (shodně s DocRowCalculator::computeVat).
     *
     * @param array{vat_pct: float, price: float} $entry
     * @param array<string, mixed> $codeDef
     * @return array{base: float, tax: float}
     */
    private function recapAmountsFromHeader(
        array $entry,
        int $vatMode,
        array $codeDef,
        bool $selfAssessed,
        int $vatRoundingMode,
    ): array {
        $pct = (float) $entry['vat_pct'];
        $sum = round((float) $entry['price'], 2);

        if (!empty($codeDef['noPayTax'])) {
            return [
                'base' => $sum,
                'tax'  => $selfAssessed
                    ? $this->applyRounding($sum * $pct / 100.0, $vatRoundingMode)
                    : 0.0,
            ];
        }

        if ($vatMode === 2) {
            $base = $this->applyRounding($sum / (1.0 + $pct / 100.0), $vatRoundingMode);
            return ['base' => $base, 'tax' => round($sum - $base, 2)];
        }

        return [
            'base' => $sum,
            'tax'  => $this->applyRounding($sum * $pct / 100.0, $vatRoundingMode),
        ];
    }

    /**
     * Metoda `1 z řádků` (historický režim — řádek = samostatná účtenka
     * v jednom pokladním lístku): rekapitulace je součet řádkových hodnot,
     * jak je spočetl calculateRowVat. Součet už respektuje režim i sémantiku
     * kódu, takže se tu nic nedopočítává; `total` skládá volající z base
     * a placené daně.
     *
     * @param array{base: float, tax: float} $entry
     * @return array{base: float, tax: float}
     */
    private function recapAmountsFromRows(array $entry): array
    {
        return [
            'base' => round((float) $entry['base'], 2),
            'tax'  => round((float) $entry['tax'], 2),
        ];
    }

    /**
     * Má se rekapitulace **převzít** místo přepočtu? (`vat_recap_source = 1`,
     * spec `docs/vat-calculation.md` § 5.)
     *
     * Rozhodnutí I3 — přechody zdroje řeší porovnání se stavem v DB:
     * - `přepočítaná → převzatá` = false: startovní převzatá vznikne kopií
     *   aktuální přepočítané (přegeneruje se z řádků a uloží se pod novým
     *   zdrojem), editace se odemkne až pro další uložení;
     * - `převzatá → přepočítaná` = false: recap se přegeneruje z řádků;
     * - uložení už převzatého dokladu = true, i když payload rekapitulaci
     *   nenese (uložení hlavičky, interní přepočet z DocRowsDocument).
     *
     * Bez `$originalData` (applier, interní přepočet) rozhoduje payload:
     * přišla-li rekapitulace, převezme se; u už uloženého dokladu (má `id`)
     * se převezme ta v DB. Nový doklad se zdrojem 1 a bez rekapitulace
     * spadne na přepočet — nemá co převzít.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $originalData
     */
    /**
     * Bude mít doklad po uložení neprázdnou rekapitulaci DPH? Totéž pravidlo,
     * podle kterého beforeSave rekapitulaci staví (`buildVatRecapitulation`
     * / `useDeclaredRecap`), jen bez výpočtu částek a bez DB: režim DPH
     * ≠ 0, registrace DPH a aspoň jeden položkový řádek (`row_kind` 1)
     * s kódem DPH, který není „Mimo DPH“ ({@see VatLineScope::inRecap()}),
     * nebo převzatá rekapitulace v payloadu. Doklad jen s řádky „Mimo DPH“
     * rekapitulaci nemá (#164 U6). Payload bez klíče
     * `rows` (header-only save, přechod stavu) řádky nemění — rozhoduje
     * uložený stav (`$storedRecap`), stejně jako `resolveRowsForCompute`
     * spadne na řádky z DB.
     *
     * Používá `VatPeriodLockProvider` (economy.vat, #55 D23) k rozhodnutí,
     * zda se doklad **po uložení** bude počítat do zamčené instance — proto
     * statická a čistá, aby se pravidlo od beforeSave nerozjelo.
     *
     * @param array<string, mixed> $data nový stav dokladu
     * @param bool $storedRecap má uložený doklad řádky v docs_core_vat_recap
     * @param array<string, array<string, mixed>>|null $vatCodes definice kódů
     *        země registrace dokladu; bez nich se „Mimo DPH“ nepozná a každý
     *        řádek s kódem se bere jako řádek rekapitulace.
     */
    public static function willHaveVatRecap(array $data, bool $storedRecap, ?array $vatCodes = null): bool
    {
        if ((int) ($data['vat_mode'] ?? 1) === 0 || empty($data['vat_registration'])) {
            return false;
        }
        $declared = (int) ($data['vat_recap_source'] ?? 0) === 1;
        if ($declared && isset($data['vatRecap']) && is_array($data['vatRecap']) && $data['vatRecap'] !== []) {
            return true;
        }
        if (!array_key_exists('rows', $data) || !is_array($data['rows'])) {
            return $storedRecap;
        }
        foreach ($data['rows'] as $row) {
            if (is_array($row) && VatLineScope::inRecap($row, $vatCodes)) {
                return true;
            }
        }
        // Převzatá rekapitulace u už uloženého dokladu žije v DB, řádky
        // ji nenesou (useDeclaredRecap → takeOver z DB).
        return $declared && $storedRecap;
    }

    protected function useDeclaredRecap(array $data, ?array $originalData): bool
    {
        if ((int) ($data['vat_recap_source'] ?? 0) !== 1) {
            return false;
        }
        if ($originalData !== null) {
            return (int) ($originalData['vat_recap_source'] ?? 0) === 1;
        }
        if (isset($data['vatRecap']) && is_array($data['vatRecap']) && $data['vatRecap'] !== []) {
            return true;
        }
        return !empty($data['id']);
    }

    /**
     * Převzatá rekapitulace: částky ze vstupu se **nepřepočítávají**, jen
     * normalizují. Zdroj je payload (formulář, applier), jinak stav v DB
     * (uložení hlavičky bez dotčené rekapitulace).
     *
     * Procento vstupem není (#159 D1, D8): odvodí se z kódu a data sazby
     * řádku ({@see applyVatRatesToRecap}); datum řádku se drží jen při
     * zdroji „vlastní datum na řádcích“.
     *
     * Z definice kódu se vždy doplní flagy sčítání (`sum_*`) — autoritou je
     * definice, ne vstup; `total` se dopočte jen když ho vstup nenese
     * (u `noPayTax` bez placené daně = základ). `id` řádku se zachovává, aby
     * child sync `TableGateway` aktualizoval na místě a ručně editovaná
     * rekapitulace nepřišla o identitu. Domácí měnu dopočítá
     * `applyDomesticAmounts` jako u přepočítané (I2).
     *
     * Neznámý DPH kód je datová chyba k opravě — stejně jako u přepočítané
     * rekapitulace končí `DomainException` (gateway z něj dělá domain error).
     * Řádek bez kódu se zahodit nedá jinak než přeskočením: `vat_code` je
     * NOT NULL a bez kódu nejdou určit ani flagy sčítání.
     *
     * @param array<string, mixed> $data
     * @param array{country: string, codes: array<string, array<string, mixed>>}|null $resolved
     * @return array<int, array<string, mixed>>
     */
    protected function takeOverVatRecapitulation(array &$data, ?array $resolved = null): array
    {
        $incoming = isset($data['vatRecap']) && is_array($data['vatRecap']) && $data['vatRecap'] !== []
            ? $data['vatRecap']
            : $this->loadVatRecapFromDb($data['id'] ?? null);
        if ($incoming === []) {
            return [];
        }

        $resolved ??= $this->resolveVatCodesForDoc($data);
        $vatCodes = $resolved['codes'] ?? null;
        $this->applyVatRatesToRecap($incoming, $data, $resolved);

        $exchRate = (float) ($data['exchange_rate'] ?? 1.0);
        if ($exchRate <= 0) {
            $exchRate = 1.0;
        }
        $vatRoundingMode = (int) ($data['vat_rounding_mode'] ?? 0);

        $recap = [];
        $sortOrder = 0;
        foreach ($incoming as $r) {
            if (!is_array($r)) {
                continue;
            }
            $code = trim((string) ($r['vat_code'] ?? ''));
            if ($code === '') {
                continue;
            }
            if ($vatCodes !== null && !isset($vatCodes[$code])) {
                throw new \DomainException(
                    "Neznámý DPH kód '{$code}' v rekapitulaci — opravte rekapitulaci dokladu.",
                );
            }
            $codeDef = $vatCodes[$code] ?? [];

            $base = round((float) ($r['base'] ?? 0), 2);
            $tax  = round((float) ($r['tax'] ?? 0), 2);
            $hasTotal = array_key_exists('total', $r) && $r['total'] !== null && $r['total'] !== '';
            $total = $hasTotal
                ? round((float) $r['total'], 2)
                : round($base + (empty($codeDef['noPayTax']) ? $tax : 0.0), 2);

            $line = [
                'vat_code'        => $code,
                'vat_pct'         => (float) ($r['vat_pct'] ?? 0),
                VatRateDates::COLUMN => $r[VatRateDates::COLUMN] ?? null,
                // Předmět plnění se přebírá ze vstupu (#89 D7) — jen u kódu
                // přenesení a u oddaňovacího páru, jinde se nuluje.
                ReverseChargeSubjects::COLUMN => $vatCodes !== null
                    ? ReverseChargeSubjects::normalized(['vat_code' => $code] + $r, $vatCodes)
                    : ReverseChargeSubjects::value($r[ReverseChargeSubjects::COLUMN] ?? null),
                'base'            => $base,
                'tax'             => $tax,
                'total'           => $total,
                'sum_base'        => (int) ($codeDef['sumBase']  ?? 1),
                'sum_tax'         => (int) ($codeDef['sumTax']   ?? 1),
                'sum_total'       => (int) ($codeDef['sumTotal'] ?? 1),
                'is_reverse_pair' => empty($r['is_reverse_pair']) ? 0 : 1,
                'order_pos'       => $sortOrder++,
            ];
            if (!empty($r['id'])) {
                $line['id'] = (int) $r['id'];
            }
            $line['base_dom']  = self::toHome($base, $exchRate);
            $line['tax_dom']   = self::toHome($tax, $exchRate);
            $line['total_dom'] = self::toHome($total, $exchRate);
            if ($exchRate !== 1.0 && (!empty($codeDef['reverseVatCode']) || !empty($r['is_reverse_pair']))) {
                // Samovyměření v cizí měně: daň v domácí měně ze základu v domácí měně (D80).
                $line['tax_dom'] = $this->homeTax($line['base_dom'], (float) $line['vat_pct'], $vatRoundingMode);
            }

            $recap[] = $line;
        }

        return $recap;
    }

    /**
     * Rekapitulace uložená u dokladu — stejný fallback jako
     * resolveRowsForCompute pro řádky.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function loadVatRecapFromDb(mixed $headId): array
    {
        $headId = (int) $headId;
        if ($headId <= 0 || $this->db === null) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT * FROM [docs_core_vat_recap] WHERE [doc_head] = %i ORDER BY [order_pos], [id]',
            $headId,
        );
        return array_map(
            fn($r) => $r instanceof \Dibi\Row ? $r->toArray() : (array) $r,
            $rows,
        );
    }

    protected function resolveCountryFromVatRegistration(mixed $vatRegId): ?string
    {
        if ($vatRegId === null || $this->db === null) {
            return null;
        }
        $row = $this->db->fetch(
            'SELECT [country] FROM [economy_codebooks_vat_registrations] WHERE [id] = %i',
            (int) $vatRegId,
        );
        // Registrace bez země se bere jako nedohledaná — kontroly DPH se
        // pak neuplatní, stejně jako bez registrace.
        $country = $row !== null ? ($row['country'] ?? null) : null;
        return $country !== null && $country !== '' ? (string) $country : null;
    }

    /**
     * Rozliší zemi + definice DPH kódů dokladu na jednom místě, aby řádkový
     * výpočet (`calculateRowVat`, noPayTax) i rekapitulace sdílely stejný
     * lookup. Vrací `null`, když zemi nelze dohledat z `vat_registration`
     * nebo chybí DPH konfigurace — volající to berou jako „počítej řádky bez
     * sémantiky kódů, rekapitulace je prázdná".
     *
     * @return array{country: string, codes: array<string, array<string, mixed>>}|null
     */
    private function resolveVatCodesForDoc(array $data): ?array
    {
        $countryCode = $this->resolveCountryFromVatRegistration($data['vat_registration'] ?? null);
        if ($countryCode === null) {
            return null;
        }
        try {
            $vatCodes = $this->vatRateResolver()->getVatCodes(
                $countryCode,
                direction: null,
                place: null,
                includeHidden: true,
            );
        } catch (\LogicException) {
            return null;
        }
        return ['country' => $countryCode, 'codes' => $vatCodes];
    }

    // ── Totals, rounding, exchange ──────────────────────────────────────────

    /**
     * Zda součty hlavičky tohoto typu dokladu zahrnují i řádky mimo DPH
     * rekapitulaci (řádky „Mimo DPH“, řádky bez kódu, doklady z období
     * neplátcovství). Faktury ano — jinak by doklad bez DPH měl total_* = 0
     * a deník bez strany 321. Subclassy s vlastní logikou součtů (cmnbkp
     * sčítá z řádků) hook vypnou.
     *
     * Které z těch řádků se přičtou, řídí {@see sumRowsOutsideRecap()}:
     * u převzaté rekapitulace jen řádky „Mimo DPH“ (#164 D7).
     */
    protected function headTotalsIncludeRowsOutsideRecap(): bool
    {
        return true;
    }

    /**
     * Součet řádkových hodnot item řádků mimo rekapitulaci:
     *
     *  - řádky **„Mimo DPH“** ({@see VatLineScope::isOutOfScope()}) vždy —
     *    i u převzaté rekapitulace (#164 D7): odpočet nezdaněné zálohy by
     *    jinak z částky importovaného dokladu vypadl;
     *  - ostatní řádky, jejichž skupina (`vatGroupKey`) není v rekapitulaci
     *    — řádky bez `vat_code`, nebo všechny řádky když je recap prázdný
     *    (neplátce / nedohledaná země) — jen u **přepočítané** rekapitulace.
     *    Převzatá je autorita celého dokladu ({@see $recapDeclared}).
     *
     * Řádek „Mimo DPH“ i řádek bez kódu má vat_amount 0 a vat_total =
     * vat_base, takže fallback je konzistentní se součty z recapu.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, array<string, mixed>> $recap
     * @return array{base: float, vat: float, total: float, base_dom: float, vat_dom: float}
     */
    private function sumRowsOutsideRecap(array $rows, array $recap): array
    {
        $recapKeys = [];
        foreach ($recap as $r) {
            $recapKeys[$this->vatGroupKeyOf($r)] = true;
        }

        $sum = ['base' => 0.0, 'vat' => 0.0, 'total' => 0.0, 'base_dom' => 0.0, 'vat_dom' => 0.0];
        foreach ($rows as $row) {
            if ((int) ($row['row_kind'] ?? 1) !== 1) {
                continue;
            }
            if (!VatLineScope::isOutOfScope($row, $this->computeVatCodes)
                && ($this->recapDeclared || isset($recapKeys[$this->vatGroupKeyOf($row)]))
            ) {
                continue;
            }
            $sum['base']     += (float) ($row['vat_base'] ?? 0);
            $sum['vat']      += (float) ($row['vat_amount'] ?? 0);
            $sum['total']    += (float) ($row['vat_total'] ?? 0);
            $sum['base_dom'] += (float) ($row['vat_base_dom'] ?? 0);
            $sum['vat_dom']  += (float) ($row['vat_amount_dom'] ?? 0);
        }
        return $sum;
    }

    /**
     * Součty hlavičky z rekapitulace DPH. Doplněné o řádky mimo rekapitulaci
     * („Mimo DPH“, bezkódové / doklady bez DPH) přes sumRowsOutsideRecap,
     * jinak by měly total_* = 0. Subclassy bez DPH (cmnbkp) mají vlastní
     * override.
     *
     * @param array<int, array<string, mixed>> $rows Řádky po compute pipeline.
     */
    protected function sumTotals(array &$data, array $recap, array $rows = []): void
    {
        $base = 0.0;
        $vat  = 0.0;
        $total = 0.0;

        foreach ($recap as $r) {
            if (!empty($r['sum_base']))  { $base  += (float) $r['base']; }
            if (!empty($r['sum_tax']))   { $vat   += (float) $r['tax']; }
            if (!empty($r['sum_total'])) { $total += (float) $r['total']; }
        }

        if ($this->headTotalsIncludeRowsOutsideRecap()) {
            $extra = $this->sumRowsOutsideRecap($rows, $recap);
            $base  += $extra['base'];
            $vat   += $extra['vat'];
            $total += $extra['total'];
        }

        $data['total_base']     = round($base, 2);
        $data['total_vat']      = round($vat, 2);
        $data['total_amount']   = round($total, 2);
        $data['total_rounding'] = 0.0;
    }

    protected function applyTotalRounding(array &$data): void
    {
        $original = (float) ($data['total_amount'] ?? 0);
        $mode = (int) ($data['total_rounding_mode'] ?? 0);
        $rounded = $this->applyRounding($original, $mode);
        $data['total_amount']   = $rounded;
        $data['total_rounding'] = round($rounded - $original, 2);
    }

    /**
     * Automatické zaokrouhlení podle způsobu úhrady (#73 D4, U5): při
     * zapnutém `total_rounding_auto` na prodejním dokladu přepíše
     * `total_rounding_mode` výsledkem {@see TotalRoundingAuto::modeFor()}
     * (měna dokladu, země zdroje dat). Běží před `applyTotalRounding`, takže
     * uložení i náhled applieru sdílejí výsledek. Na dokladu, kde automatika
     * neplatí (typ bez příznaku, výdajový pokladní doklad), se zapnutý
     * příznak vynuluje; chybějící klíč se nedoplňuje (U6 — platí výchozí
     * hodnota sloupce 0). Bez konfigurace nebo bez země se nic nemění —
     * nikdy tiché Na haléře.
     */
    protected function applyTotalRoundingAuto(array &$data): void
    {
        if ($this->config === null) {
            return;
        }
        $applies = TotalRoundingAuto::applies(
            $this->config,
            (string) ($data['doc_type'] ?? ''),
            (int) ($data['cash_dir'] ?? 0),
        );
        if (!$applies) {
            if (!empty($data['total_rounding_auto'])) {
                $data['total_rounding_auto'] = 0;
            }
            return;
        }
        if (empty($data['total_rounding_auto'])) {
            return;
        }
        $mode = TotalRoundingAuto::modeFor(
            $this->config,
            (int) ($data['payment_method'] ?? 1),
            $this->docCurrencyFor($data),
            $this->dsConfig?->getCountry(),
        );
        if ($mode !== null) {
            $data['total_rounding_mode'] = $mode;
        }
    }

    /**
     * Měna dokladu pro pravidlo zaokrouhlení; náhled applieru volá
     * computeAmounts před applyHomeCurrency, proto fallback na domácí měnu.
     */
    private function docCurrencyFor(array $data): string
    {
        $currency = strtolower((string) ($data['doc_currency'] ?? ''));
        return $currency !== '' ? $currency : $this->homeCurrencyFor($data);
    }

    /** Sémantika kódů (krok, směr, chování u dobropisů): {@see RoundingModes}. */
    protected function applyRounding(float $amount, int $mode): float
    {
        return RoundingModes::apply($amount, $mode);
    }

    /**
     * Přepočet do domácí měny na haléře v desítkové aritmetice (#103 nález I):
     * `round(x * kurz, 2)` nad floatem zaokrouhlí součin padající na přesnou
     * půlku haléře dolů (45 × 24,345 = 1 095,525 je binárně 1 095,5249…).
     * Částky mají nejvýš 2 a kurz 6 desetinných míst, `bcmul` je tedy přesný;
     * `bcround` zaokrouhluje půlku od nuly jako `round()`.
     */
    protected static function toHome(float $amount, float $rate): float
    {
        return (float) bcround(bcmul(number_format($amount, 6, '.', ''), number_format($rate, 6, '.', ''), 12), 2);
    }

    /** Daň samovyměření v domácí měně ze základu v domácí měně (D80), součin v desítkové aritmetice jako {@see toHome()}. */
    private function homeTax(float $baseDom, float $pct, int $mode): float
    {
        $product = bcmul(number_format($baseDom, 6, '.', ''), number_format($pct / 100.0, 6, '.', ''), 12);
        return $mode === RoundingModes::ON_CENT ? (float) bcround($product, 2) : $this->applyRounding((float) $product, $mode);
    }

    /**
     * Domácí měna pro řádky, rekapitulaci a hlavičku + dorovnání řádků
     * v domácí měně.
     *
     * Závazné jsou head totals: rekapitulace se nedopočítává (base_dom/tax_dom
     * = round(cur × rate) z buildVatRecapitulation), head se sčítá z ní a
     * řádky se dorovnávají na rekapitulaci. Výsledné invarianty (testované):
     *
     *   Σ rows.vat_base_dom   (per vat_code+pct) == recap.base_dom
     *   Σ rows.vat_amount_dom (per vat_code+pct) == recap.tax_dom
     *   Σ recap.base_dom (sum_base=1) == total_base_dom
     *   Σ recap.tax_dom  (sum_tax=1)  == total_vat_dom
     *   total_base_dom + total_vat_dom + total_rounding_dom == total_amount_dom
     *
     * total_rounding_dom je odvozený (amount − base − vat), ne kurzový —
     * absorbuje haléřový rozdíl, takže poslední invariant platí konstrukčně.
     * Dorovnání v měně dokladu dělá {@see reconcileRowsToRecap} už v
     * beforeSave (I5), takže při rate = 1 jsou diffy tady nulové a _dom je
     * kopie cur hodnot.
     *
     * @param array<int, array<string, mixed>> $rows Rows after calculateRowPrice/Vat
     * @param array<int, array<string, mixed>> $recap From buildVatRecapitulation
     * @param array<string, array<string, mixed>>|null $vatCodes Definice kódů
     *        země dokladu (z resolveVatCodesForDoc); null = dohledá si je sám.
     * @param float|null $tolerance Mez dorovnání — viz reconcileRowsToRecap.
     */
    protected function applyDomesticAmounts(
        array &$data,
        array &$rows,
        array $recap,
        ?array $vatCodes = null,
        ?float $tolerance = null,
    ): void {
        $exchRate = (float) ($data['exchange_rate'] ?? 1.0);
        if ($exchRate <= 0) {
            $exchRate = 1.0;
        }

        // 1. Per-row domestic amounts; text rows stay NULL
        foreach ($rows as &$row) {
            if ((int) ($row['row_kind'] ?? 1) !== 1) {
                $row['vat_base_dom']   = null;
                $row['vat_amount_dom'] = null;
                $row['vat_total_dom']  = null;
                continue;
            }
            $row['vat_base_dom']   = self::toHome((float) ($row['vat_base'] ?? 0), $exchRate);
            $row['vat_amount_dom'] = self::toHome((float) ($row['vat_amount'] ?? 0), $exchRate);
        }
        unset($row);

        // 2. Head: base/vat as recap sums (same sum flags as sumTotals — NOT
        //    an independent rate conversion), amount by rate, rounding derived.
        //    Řádky mimo rekapitulaci („Mimo DPH“, bezkódové) se přičtou
        //    z jejich _dom hodnot spočtených v kroku 1 — stejný fallback
        //    jako sumTotals.
        $baseDom = 0.0;
        $vatDom  = 0.0;
        foreach ($recap as $r) {
            if (!empty($r['sum_base'])) { $baseDom += (float) ($r['base_dom'] ?? 0); }
            if (!empty($r['sum_tax']))  { $vatDom  += (float) ($r['tax_dom']  ?? 0); }
        }
        if ($this->headTotalsIncludeRowsOutsideRecap()) {
            $extra = $this->sumRowsOutsideRecap($rows, $recap);
            $baseDom += $extra['base_dom'];
            $vatDom  += $extra['vat_dom'];
        }
        $data['total_base_dom']     = round($baseDom, 2);
        $data['total_vat_dom']      = round($vatDom, 2);
        $data['total_amount_dom']   = self::toHome((float) ($data['total_amount'] ?? 0), $exchRate);
        $data['total_rounding_dom'] = round(
            (float) $data['total_amount_dom']
            - (float) $data['total_base_dom']
            - (float) $data['total_vat_dom'],
            2,
        );

        // 3. Dorovnání řádků na rekapitulaci v domácí měně (v měně dokladu
        //    proběhlo už v beforeSave — I5).
        $this->reconcileRowsToRecap($rows, $recap, '_dom', $tolerance);

        // 4. Celkem na řádku z dorovnaných částí
        $this->finalizeRowVatTotals($rows, $data, $exchRate, $vatCodes);
    }

    /**
     * Dorovnání řádkových `vat_base` / `vat_amount` na rekapitulaci per
     * skupina (kód, sazba) — top-down, v jedné měně (spec `docs/vat-calculation.md`
     * § 7). Rekapitulace je autorita; řádkové hodnoty jsou z ní odvozené,
     * takže haléřový rozdíl dokladové metody (i kurzového přepočtu) absorbuje
     * **poslední řádek skupiny s nenulovou hodnotou v měně dokladu** — cena
     * řádku (`total_price`) se nikdy nemění, jen odvozený rozpad.
     *
     * Nenulovost se v obou průchodech testuje na cur hodnotách: řádek s nulou
     * v měně dokladu má nulu i v domácí, takže cíl dorovnání je pro obě měny
     * týž řádek a `vat_total` zůstává konzistentní.
     *
     * Oddaňovací páry reverse charge nemají řádky dokladu — přeskakují se.
     * Řádky „Mimo DPH“ do žádné skupiny nepatří ({@see VatLineScope}).
     *
     * @param array<int, array<string, mixed>> $rows Řádky po compute pipeline
     * @param array<int, array<string, mixed>> $recap Rekapitulace dokladu
     * @param string $suffix `''` = měna dokladu, `'_dom'` = domácí měna
     * @param float|null $tolerance Mez dorovnání na skupinu; efektivní mez je
     *        `max($tolerance, 0,01 × počet řádků skupiny)`. `null` = bez meze
     *        (přepočítaná rekapitulace — rozdíl je konstrukčně haléřový).
     *        U převzaté rekapitulace se předává 0,02: větší rozdíl znamená
     *        chybějící nebo špatně zadané řádky, ty se nedorovnávají a uložení
     *        vydá `rows_recap_mismatch`.
     */
    protected function reconcileRowsToRecap(
        array &$rows,
        array $recap,
        string $suffix = '',
        ?float $tolerance = null,
    ): void {
        $rowBaseKey   = 'vat_base' . $suffix;
        $rowAmountKey = 'vat_amount' . $suffix;
        $recapBaseKey = 'base' . $suffix;
        $recapTaxKey  = 'tax' . $suffix;

        foreach ($recap as $r) {
            if (!empty($r['is_reverse_pair'])) {
                continue;
            }
            $key = $this->vatGroupKeyOf($r);

            $sumBase = 0.0;
            $sumAmount = 0.0;
            $count = 0;
            $lastIdx = null;
            $lastBaseIdx = null;
            $lastAmountIdx = null;
            foreach ($rows as $i => $row) {
                if (!VatLineScope::inRecap($row, $this->computeVatCodes)
                    || $this->vatGroupKeyOf($row) !== $key
                ) {
                    continue;
                }
                $sumBase   += (float) ($row[$rowBaseKey] ?? 0);
                $sumAmount += (float) ($row[$rowAmountKey] ?? 0);
                $count++;
                $lastIdx = $i;
                if ((float) ($row['vat_base'] ?? 0) !== 0.0)   { $lastBaseIdx = $i; }
                if ((float) ($row['vat_amount'] ?? 0) !== 0.0) { $lastAmountIdx = $i; }
            }
            if ($lastIdx === null) {
                continue;
            }
            $limit = $tolerance === null ? null : max($tolerance, 0.01 * $count);

            $diffBase = round((float) ($r[$recapBaseKey] ?? 0) - $sumBase, 2);
            if ($diffBase !== 0.0 && ($limit === null || abs($diffBase) <= $limit)) {
                $t = $lastBaseIdx ?? $lastIdx;
                $rows[$t][$rowBaseKey] = round((float) ($rows[$t][$rowBaseKey] ?? 0) + $diffBase, 2);
            }
            $diffAmount = round((float) ($r[$recapTaxKey] ?? 0) - $sumAmount, 2);
            if ($diffAmount !== 0.0 && ($limit === null || abs($diffAmount) <= $limit)) {
                $t = $lastAmountIdx ?? $lastIdx;
                $rows[$t][$rowAmountKey] = round((float) ($rows[$t][$rowAmountKey] ?? 0) + $diffAmount, 2);
            }
        }
    }

    /**
     * `vat_total` / `vat_total_dom` řádku po dorovnání obou měn. Politiku
     * drží {@see DocRowCalculator::computeVat}: celkem řádku je součet částí
     * jen tam, kde daň je součástí placené ceny (mode 1 s běžným kódem).
     * U `noPayTax` (tuzemská PDP, EU pořízení, osvobozená plnění) a v mode 2
     * je autoritou cena řádku — informativní daň se do celkem nepřičítá,
     * domácí celkem je proto kurzový přepočet celkem v měně dokladu.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed> $data
     * @param array<string, array<string, mixed>>|null $vatCodes
     */
    private function finalizeRowVatTotals(
        array &$rows,
        array $data,
        float $exchRate,
        ?array $vatCodes,
    ): void {
        $vatMode = (int) ($data['vat_mode'] ?? 1);
        $vatCodes ??= $this->resolveVatCodesForDoc($data)['codes'] ?? null;

        foreach ($rows as &$row) {
            if ((int) ($row['row_kind'] ?? 1) !== 1) {
                continue;
            }
            $codeDef = $vatCodes[(string) ($row['vat_code'] ?? '')] ?? null;
            $noPayTax = $codeDef !== null && !empty($codeDef['noPayTax']);

            if ($vatMode !== 2 && !$noPayTax) {
                $row['vat_total'] = round(
                    (float) ($row['vat_base'] ?? 0) + (float) ($row['vat_amount'] ?? 0),
                    2,
                );
            }
            $row['vat_total_dom'] = $noPayTax
                ? self::toHome((float) ($row['vat_total'] ?? 0), $exchRate)
                : round(
                    (float) ($row['vat_base_dom'] ?? 0) + (float) ($row['vat_amount_dom'] ?? 0),
                    2,
                );
        }
        unset($row);
    }

    /**
     * Normalized group key matching buildVatRecapitulation's grouping —
     * pct via float cast so '21.00' (DB) and 21.0 (recap) compare equal.
     *
     * Třetí složka = předmět plnění tuzemského přenesení (#89 D7): dva řádky
     * se stejným kódem a sazbou, ale jiným předmětem jsou dvě skupiny.
     * Prázdný předmět dává klíč beze změny — doklady bez přenesení se
     * seskupují jako dřív.
     */
    private function vatGroupKey(mixed $vatCode, mixed $vatPct, mixed $subject = null): string
    {
        $key = (string) $vatCode . '|' . (string) (float) $vatPct;
        $subject = ReverseChargeSubjects::value($subject);
        return $subject === null ? $key : $key . '|' . $subject;
    }

    /**
     * Klíč skupiny řádku dokladu nebo řádku rekapitulace — jediné místo,
     * které ví, ze kterých sloupců se klíč skládá.
     *
     * @param array<string, mixed> $line
     */
    private function vatGroupKeyOf(array $line): string
    {
        return $this->vatGroupKey(
            $line['vat_code'] ?? '',
            $line['vat_pct'] ?? 0,
            $line[ReverseChargeSubjects::COLUMN] ?? null,
        );
    }

    /**
     * Přepínač „Sazby DPH podle“ a vlastní datum dokladu k uložení (#159 D2,
     * D4, D6): zdroj 0 u nedaňového dokladu a dokladu bez DPH, vlastní datum
     * jen při zdroji 1 ({@see VatRateDates::normalizeHead()}). Payload bez
     * těchto klíčů (částečný zápis) uložené hodnoty nemění.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $originalData
     */
    protected function applyVatRateSource(array &$data, ?array $originalData): void
    {
        if ($originalData !== null) {
            foreach ([VatRateDates::SOURCE_COLUMN, VatRateDates::COLUMN] as $column) {
                if (!array_key_exists($column, $data)) {
                    $data[$column] = $originalData[$column] ?? null;
                }
            }
        }
        VatRateDates::normalizeHead($data, $this->config);
    }

    /**
     * Datum sazby a procento řádků dokladu (#159 D1, D5, D6): vlastní datum
     * řádku jen při zdroji „vlastní datum na řádcích“, procento položkového
     * řádku s kódem DPH z kódu a data sazby řádku.
     *
     * Procento zůstává, jak je, když ho není z čeho odvodit: bez země
     * registrace nebo konfigurace (U8) a u kódu bez sazby k datu (U4 —
     * hlásí {@see validateVatRates}).
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed> $head
     * @param array{country: string, codes: array<string, array<string, mixed>>}|null $resolved
     */
    private function applyVatRatesToRows(array &$rows, array $head, ?array $resolved): void
    {
        $keepsRowDates = VatRateDates::source($head, $this->config) === VatRateDates::SOURCE_ROWS;
        foreach ($rows as &$row) {
            if (!is_array($row)) {
                continue;
            }
            // Při zdroji 2 se řádku bez klíče datum nepřidává — částečný
            // řádek z payloadu by jinak uložené datum smazal.
            if (!$keepsRowDates || array_key_exists(VatRateDates::COLUMN, $row)) {
                VatRateDates::normalizeLine($head, $row, $this->config);
            }
            if ($resolved === null || (int) ($row['row_kind'] ?? 1) !== 1 || empty($row['vat_code'])) {
                continue;
            }
            $pct = VatRateDates::pct(
                $this->vatRateResolver(),
                $resolved['country'],
                $row['vat_code'],
                VatRateDates::lineDate($head, $row, $this->config),
            );
            if ($pct !== null) {
                $row['vat_pct'] = $pct;
            }
        }
        unset($row);
    }

    /**
     * Datum sazby a procento řádků **převzaté** rekapitulace (#159 D1, D8):
     * stejné pravidlo jako u řádků dokladu. Oddaňovací pár (U6) procento
     * i datum dědí z primární skupiny — z nejbližšího předchozího řádku,
     * jehož kód na něj ukazuje (`reverseVatCode`); bez něj zůstává vstup.
     *
     * @param array<int, mixed> $recap řádky rekapitulace ze vstupu nebo z DB
     * @param array<string, mixed> $head
     * @param array{country: string, codes: array<string, array<string, mixed>>}|null $resolved
     */
    private function applyVatRatesToRecap(array &$recap, array $head, ?array $resolved): void
    {
        $vatCodes = $resolved['codes'] ?? [];
        $primary = null;
        foreach ($recap as &$line) {
            if (!is_array($line)) {
                continue;
            }
            VatRateDates::normalizeLine($head, $line, $this->config);
            $code = trim((string) ($line['vat_code'] ?? ''));
            if (!empty($line['is_reverse_pair'])) {
                $primaryCode = trim((string) ($primary['vat_code'] ?? ''));
                if ($primary !== null && (string) ($vatCodes[$primaryCode]['reverseVatCode'] ?? '') === $code) {
                    $line['vat_pct'] = $primary['vat_pct'] ?? 0;
                    $line[VatRateDates::COLUMN] = $primary[VatRateDates::COLUMN] ?? null;
                }
                continue;
            }
            if ($resolved !== null && $code !== '') {
                $pct = VatRateDates::pct(
                    $this->vatRateResolver(),
                    $resolved['country'],
                    $code,
                    VatRateDates::lineDate($head, $line, $this->config),
                );
                if ($pct !== null) {
                    $line['vat_pct'] = $pct;
                }
            }
            $primary = $line;
        }
        unset($line);
    }

    /**
     * Předmět plnění smí nést jen řádek s kódem přenesení (a oddaňovací pár
     * rekapitulace) — jinde se nuluje bez hlášky. Bez definic kódů (neplátce,
     * nedohledaná země) se hodnota jen ořízne.
     *
     * @param array<int, array<string, mixed>> $lines řádky dokladu nebo rekapitulace
     * @param array<string, array<string, mixed>>|null $vatCodes
     */
    private function normalizeReverseChargeSubjects(array &$lines, ?array $vatCodes): void
    {
        foreach ($lines as &$line) {
            if (!is_array($line)) {
                continue;
            }
            $subject = $vatCodes === null
                ? ReverseChargeSubjects::value($line[ReverseChargeSubjects::COLUMN] ?? null)
                : ReverseChargeSubjects::normalized($line, $vatCodes);
            if ($subject === null && !array_key_exists(ReverseChargeSubjects::COLUMN, $line)) {
                continue;
            }
            $line[ReverseChargeSubjects::COLUMN] = $subject;
        }
        unset($line);
    }

    // ── Number assignment ───────────────────────────────────────────────────

    protected function processStateTransition(array &$data, ?array $originalData): void
    {
        // Jediné místo pravdy pro detekci přechodu je trackStateChange (běží
        // v beforeSave jako první, se správným fallbackem na originál).
        // Data-save bez změny stavu nesmí nikdy sáhnout na číslo dokladu.
        $t = $this->stateTransition;
        if ($t === null) {
            return;
        }
        // Číslo se přiděluje při každém opuštění Konceptu do 40 — vedle
        // UI přechodu 10→40 i přímý insert ve finálním stavu (old = 0,
        // exchange apply „Vystavit a uzavřít“). Import mode se sem nedostane
        // (beforeSave větví na applyImportNumber dřív).
        if (in_array($t['old'], [0, 10], true) && $t['new'] === 40) {
            $this->assignDocumentNumber($data);
            return;
        }
        // Návrat V opravě → Koncept uvolní číslo (jen poslední doklad v řadě).
        if ($t['old'] === 80 && $t['new'] === 10) {
            $this->releaseDocumentNumber($data, $originalData);
        }
    }

    /**
     * Import mode: store the document's own number + sequence verbatim and sync
     * the series counter to the highest used sequence. Replaces
     * assignDocumentNumber for migrated documents.
     *
     * Counter sync uses GREATEST so it is:
     *   - idempotent (re-importing the same doc never lowers the counter),
     *   - order-independent (importing 7, then 3, leaves counter at 7),
     *   - hole-tolerant (deleted source docs leave gaps; counter still ends at
     *     the true maximum so the next new doc continues correctly).
     *
     * The counter key (number_series, fiscal_year) is computed identically to
     * assignDocumentNumber — same reset_scope handling, same NULL-safe `<=>`
     * match — otherwise the sync would miss and the next new doc would not
     * continue from the imported sequence.
     *
     * Explicit sequenceNumber = null means the number sits outside the series
     * formula (migrated duplicate keys get a suffixed docNumber): stored with
     * sequence_number = NULL — UNIQUE treats NULLs as distinct, so any count
     * of them coexists in unq_series_seq — and the counter is NOT synced (an
     * out-of-formula number must never advance the series).
     *
     * @param array<string, mixed> $importNumber {docNumber: string, sequenceNumber: int|null}
     */
    protected function applyImportNumber(array &$data, array $importNumber): void
    {
        $docNumber = (string) ($importNumber['docNumber'] ?? '');

        if (array_key_exists('sequenceNumber', $importNumber)
            && $importNumber['sequenceNumber'] === null
            && $docNumber !== '') {
            $data['doc_number']      = $docNumber;
            $data['sequence_number'] = null;
            return;
        }

        $sequence = (int) ($importNumber['sequenceNumber'] ?? 0);

        if ($docNumber === '' || $sequence <= 0) {
            // Defensive: malformed import payload — fall back to normal
            // assignment rather than persisting an empty/placeholder number.
            $this->processStateTransition($data, null);
            return;
        }

        $data['doc_number']      = $docNumber;
        $data['sequence_number'] = $sequence;

        $seriesId = (int) ($data['number_series'] ?? 0);
        if ($seriesId === 0 || $this->db === null) {
            return;
        }

        // Mirror assignDocumentNumber's counter key: per (number_series,
        // fiscal_year) for reset_scope = 'fiscal_year', else fiscal_year = NULL.
        $resetScope = $this->numberSeriesResetScope($seriesId);
        $fyId = ($resetScope === 'fiscal_year')
            ? self::counterScope($data['fiscal_year'] ?? null)   // already resolved by resolveAccountingPeriods()
            : null;

        $this->sequenceCounter()->syncImported($seriesId, $fyId, $sequence);
    }

    /**
     * Read a number series' reset_scope (default 'fiscal_year'). Used by
     * applyImportNumber to compute the same counter key as
     * assignDocumentNumber.
     */
    protected function numberSeriesResetScope(int $seriesId): string
    {
        if ($this->db === null || $seriesId === 0) {
            return 'fiscal_year';
        }
        $row = $this->db->fetch(
            'SELECT [reset_scope] FROM [docs_core_number_series] WHERE [id] = %i',
            $seriesId,
        );
        return $row !== null ? (string) ($row['reset_scope'] ?? 'fiscal_year') : 'fiscal_year';
    }

    protected function assignDocumentNumber(array &$data): void
    {
        if ($this->db === null) {
            throw new \LogicException('No DB connection available');
        }
        $seriesId = (int) ($data['number_series'] ?? 0);
        if ($seriesId === 0) {
            throw new \LogicException('Cannot assign number — number_series missing');
        }

        $seriesRow = $this->db->fetch(
            'SELECT * FROM [docs_core_number_series] WHERE [id] = %i',
            $seriesId,
        );
        if ($seriesRow === null) {
            throw new \LogicException("Number series id={$seriesId} not found");
        }
        $series = $seriesRow->toArray();

        $resetScope = (string) ($series['reset_scope'] ?? 'fiscal_year');
        $fyId = ($resetScope === 'fiscal_year')
            ? $this->resolveFiscalYearId((string) ($data['accounting_date'] ?? ''))
            : null;

        // Uvnitř transakce Applieru (externalTransaction) se vlastní begin
        // nesmí otevřít — implicitně by ji commitnul (MariaDB, viz
        // Document::$externalTransaction). FOR UPDATE zámek counteru funguje
        // ve vnější transakci stejně, jen se drží do jejího commitu.
        $data['sequence_number'] = $this->sequenceCounter()->next($seriesId, $fyId, !$this->externalTransaction);
        $data['fiscal_year']     = $fyId;
        $data['doc_number']      = $this->resolvePattern(
            (string) $series['doc_number_pattern'],
            $data,
            $series,
        );
    }

    /**
     * Přechod →10 (Koncept) uvolňuje číslo dokladu a smí ho provést jen
     * poslední doklad v řadě (releaseDocumentNumber jinak padá
     * DomainException). Neposlednímu dokladu se proto přechod →10 v UI
     * vůbec nenabízí. Doklad bez čísla (defenzivně) nabídku nemění —
     * release je pro něj no-op.
     */
    public function filterStateTransitions(array $transitions, array $row): array
    {
        $offersDraft = array_filter(
            $transitions,
            fn(array $t): bool => (int) ($t['state'] ?? 0) === 10,
        ) !== [];
        if (!$offersDraft || $this->db === null) {
            return $transitions;
        }

        $seriesId = (int) ($row['number_series'] ?? 0);
        $sequence = (int) ($row['sequence_number'] ?? 0);
        if ($seriesId === 0 || $sequence === 0) {
            return $transitions;
        }

        // Stejný guard jako v releaseDocumentNumber.
        $maxSeq = $this->sequenceCounter()->maxSequence($seriesId, self::counterScope($row['fiscal_year'] ?? null));
        if ($maxSeq === $sequence) {
            return $transitions;
        }

        return array_values(array_filter(
            $transitions,
            fn(array $t): bool => (int) ($t['state'] ?? 0) !== 10,
        ));
    }

    protected function releaseDocumentNumber(array &$data, ?array $originalData): void
    {
        if ($this->db === null || $originalData === null) {
            throw new \LogicException('Cannot release number without original data');
        }

        $seriesId = (int) ($originalData['number_series'] ?? 0);
        $fyId     = self::counterScope($originalData['fiscal_year'] ?? null);
        $sequence = (int) ($originalData['sequence_number'] ?? 0);

        if ($seriesId === 0 || $sequence === 0) {
            $data['sequence_number'] = null;
            $data['doc_number']      = '';
            return;
        }

        $counter = $this->sequenceCounter();
        $maxSeq  = $counter->maxSequence($seriesId, $fyId);
        if ($maxSeq !== $sequence) {
            throw new \DomainException(
                "Doklad #{$sequence} není poslední v řadě (poslední je #{$maxSeq}). "
                . "Vrácení do Konceptu by vytvořilo díru v sekvenci.",
            );
        }

        // Stejný kontrakt jako assignDocumentNumber: uvnitř externí transakce
        // žádný vlastní begin/commit.
        $counter->release($seriesId, $fyId, $sequence, !$this->externalTransaction);

        $data['sequence_number'] = null;
        $data['fiscal_year']     = null;
        $data['doc_number']      = !empty($data['id'])
            ? '!' . str_pad((string) $data['id'], 10, '0', STR_PAD_LEFT)
            : '';
        $data['supplier_snapshot'] = null;
        $data['customer_snapshot'] = null;
    }

    /** Rozsah čítače z hodnoty `fiscal_year` hlavičky: NULL / '' = průběžná řada (shodně s `%iN`). */
    private static function counterScope(mixed $fiscalYear): ?int
    {
        return $fiscalYear === null || $fiscalYear === '' ? null : (int) $fiscalYear;
    }

    /**
     * Vzorec čísla dokladu nad jádrem NumberPattern (#110 D17): doménový
     * placeholder `%D` = kód typu dokladu, popisek roku líně (dotaz do
     * fiskálních let až po přidělení pořadí z čítače).
     *
     * @param array<string, mixed> $series
     */
    protected function resolvePattern(string $pattern, array $data, array $series): string
    {
        return DocNumberFormula::number(
            $pattern,
            (string) ($series['doc_number_code'] ?? ''),
            DocNumberFormula::docIdCode($this->config, (string) ($data['doc_type'] ?? '')),
            fn (): string => DocNumberFormula::yearLabel($this->db, $data['fiscal_year'] ?? null, (string) ($data['accounting_date'] ?? '')),
            (int) ($data['sequence_number'] ?? 0),
        );
    }

    // ── Snapshots ───────────────────────────────────────────────────────────

    protected function maintainSnapshots(array &$data, ?array $originalData): void
    {
        // Chybějící docState v payloadu = stav se nemění (gateway ho injektuje,
        // fallback na originál kryje volání mimo gateway — recomputeHeader).
        $newState = (int) ($data['docState'] ?? $originalData['docState'] ?? 10);
        if (!in_array($newState, self::SNAPSHOT_STATES, true)) {
            return;
        }

        // Import mód: nestavět z dnešního adresáře — dobová data by přepsal
        // dnešními. Partnerská strana přijde dobová v payloadu (je-li),
        // vlastní strana se staví standardně.
        if ($this->importMode) {
            $this->buildImportSnapshots($data);
            return;
        }

        $partnerChanged = ($data['partner'] ?? null) !== ($originalData['partner'] ?? null);
        $needsBuild = empty($data['supplier_snapshot'])
                    || empty($data['customer_snapshot'])
                    || $partnerChanged;

        if (!$needsBuild) {
            return;
        }

        $this->buildSnapshots($data);
    }

    protected function buildSnapshots(array &$data): void
    {
        $tradeDir = self::resolveTradeDir($data, $this->config);
        if ($tradeDir === null) {
            return;
        }

        // Partner bez vybrané adresy dostane sídlo (bez něj první adresu) —
        // doklad z applieru ani z akce Vystavit opravný doklad
        // `partner_address` nenese.
        $partnerId   = (int) ($data['partner'] ?? 0);
        $partnerSnap = $this->db === null || $partnerId === 0
            ? []
            : $this->personSnapshotBuilder()->buildPartner($partnerId, $data['partner_address'] ?? null);
        $ownSnap = $this->buildOwnSnapshot($data);

        $this->assignSnapshots($data, $tradeDir, $partnerSnap, $ownSnap);
    }

    /**
     * Import mód: partnerská strana = dobový snapshot z payloadu (je-li;
     * jinak sloupec zůstává NULL — kanonické zdroje bez stran), vlastní
     * strana standardně z dnešního adresáře (vlastní firma se nemění, DIČ
     * nese vat_registration z hlavičky dokladu).
     */
    protected function buildImportSnapshots(array &$data): void
    {
        $tradeDir = self::resolveTradeDir($data, $this->config);
        if ($tradeDir === null) {
            return;
        }
        $this->assignSnapshots(
            $data,
            $tradeDir,
            $this->importPartnerSnapshot ?? [],
            $this->buildOwnSnapshot($data),
        );
    }

    /**
     * Směr obchodu dokladu — jediná autorita pro snapshoty, DocRowsForm
     * (směr DPH kódů), DocsHeadsViewer (strany detailu) i DocumentApplier.
     *
     *   1 = výstup (my dodavatel, partner odběratel), 2 = vstup (my odběratel).
     *   null = typ bez stran (cmnbkp) nebo neznámý typ — snapshoty se nestaví.
     *
     * Typ s pevným `trade_dir` 1/2 ho vrací; typ s `trade_dir: 0` a
     * `trade_dir_column` čte směr per doklad ze sloupce hlavičky (zatím jen
     * `cash_dir`: příjem → 1, výdej → 2, nepoužito → null).
     *
     * @param array<string, mixed> $data hlavička (potřebuje `doc_type` + případný `trade_dir_column`)
     */
    public static function resolveTradeDir(array $data, ?ConfigRuntime $config): ?int
    {
        $docTypes = $config?->cfgItem('docs.core.docTypes');
        $docTypeKey = (string) ($data['doc_type'] ?? '');
        if (!is_array($docTypes) || !is_array($docTypes[$docTypeKey] ?? null)) {
            return null;
        }
        $docType = $docTypes[$docTypeKey];

        $tradeDir = (int) ($docType['trade_dir'] ?? 0);
        if ($tradeDir === 1 || $tradeDir === 2) {
            return $tradeDir;
        }

        $column = $docType['trade_dir_column'] ?? null;
        if ($tradeDir === 0 && $column === 'cash_dir') {
            return CashDirection::tryFrom((int) ($data['cash_dir'] ?? 0))?->tradeDir();
        }

        return null;
    }

    /**
     * Snapshot vlastní firmy: HQ adresa + bank_account/vat_registration
     * z hlavičky dokladu.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function buildOwnSnapshot(array $data): array
    {
        $own = $this->ownCompanyResolver();
        $ownPersonId = $own->getOwnPersonId();
        if ($ownPersonId === null) {
            throw new \DomainException(
                'Není nastavena vlastní firma (base_persons_persons.is_own = 1).',
            );
        }
        $ownHqAddress = $own->getOwnHeadquartersAddress();

        return $this->buildPersonSnapshot(
            personId:  $ownPersonId,
            addressId: $ownHqAddress !== null ? (int) $ownHqAddress['id'] : null,
            bankAccountId: $data['bank_account'] ?? null,
            vatRegistrationId: $data['vat_registration'] ?? null,
        );
    }

    /**
     * Zapíše snapshoty do sloupců dle `trade_dir`.
     *
     * Snapshots must hit the database as JSON strings, not PHP arrays.
     * The columns are typed `json` in JSONC (= LONGTEXT in MariaDB), and
     * dibi has no automatic array→JSON serialization for that type — if
     * we pass a 2-D array, dibi treats it as a multi-row insert payload
     * and produces broken SQL. DocsHeadsForm::decodeSnapshot reverses
     * this on read.
     *
     * @param array<string, mixed> $partnerSnap
     * @param array<string, mixed> $ownSnap
     */
    private function assignSnapshots(array &$data, int $tradeDir, array $partnerSnap, array $ownSnap): void
    {
        if ($tradeDir === 1) {
            // Output (issued invoice) — we are supplier
            $data['supplier_snapshot'] = $this->encodeSnapshot($ownSnap);
            $data['customer_snapshot'] = $this->encodeSnapshot($partnerSnap);
        } else {
            // Input (received invoice) — we are customer
            $data['supplier_snapshot'] = $this->encodeSnapshot($partnerSnap);
            $data['customer_snapshot'] = $this->encodeSnapshot($ownSnap);
        }
    }

    /**
     * Encode a snapshot array as JSON string for storage in a `json` column.
     * Returns null for empty snapshots so the column ends up NULL rather than
     * an empty JSON object string.
     *
     * @param array<string, mixed> $snap
     */
    private function encodeSnapshot(array $snap): ?string
    {
        if ($snap === []) {
            return null;
        }
        $json = json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? null : $json;
    }

    /**
     * Thin delegation to the shared PersonSnapshotBuilder — kept as a method
     * so existing subclasses and tests overriding/calling it keep working.
     *
     * @return array<string, mixed>
     */
    protected function buildPersonSnapshot(
        int $personId,
        mixed $addressId,
        mixed $bankAccountId,
        mixed $vatRegistrationId,
    ): array {
        if ($this->db === null || $personId === 0) {
            return [];
        }
        return $this->personSnapshotBuilder()->build(
            $personId,
            $addressId,
            $bankAccountId,
            $vatRegistrationId,
        );
    }

    // ── Other defaults ──────────────────────────────────────────────────────

    protected function applyPaymentReferenceDefault(array &$data): void
    {
        if (!empty($data['payment_reference'])) {
            return;
        }
        if (!empty($data['sequence_number'])) {
            $data['payment_reference'] = (string) $data['sequence_number'];
        }
    }

    /**
     * Thin wrapper around Dibi\Connection::query() to make it overridable in
     * tests (Connection::query() is `final` so PHPUnit cannot mock it).
     */
    protected function executeSql(mixed ...$args): void
    {
        $this->db?->query(...$args);
    }

    // ── Lazy service factories ──────────────────────────────────────────────

    /**
     * Čítač čísel dokladů (#110 D17) nad `docs_core_number_counters`
     * a `docs_core_heads`; zápisy vede přes executeSql (testovací šev).
     * Levná konstrukce per volání — žádná cache, ať DB injektovaná později
     * nezůstane za zastaralou instancí.
     */
    protected function sequenceCounter(): SequenceCounter
    {
        if ($this->db === null) {
            throw new \LogicException('No DB connection available');
        }
        return new SequenceCounter(
            $this->db,
            new SequenceStorage(
                countersTable: 'docs_core_number_counters',
                counterSeriesColumn: 'number_series',
                counterScopeColumn: 'fiscal_year',
                counterValueColumn: 'last_assigned',
                recordsTable: 'docs_core_heads',
                recordSeriesColumn: 'number_series',
                recordScopeColumn: 'fiscal_year',
                recordSequenceColumn: 'sequence_number',
            ),
            function (mixed ...$args): void {
                $this->executeSql(...$args);
            },
        );
    }

    protected function vatRateResolver(): VatRateResolver
    {
        if ($this->vatRateResolver === null) {
            if ($this->config === null) {
                throw new \LogicException('VatRateResolver requires ConfigRuntime injection');
            }
            $this->vatRateResolver = new VatRateResolver($this->config);
        }
        return $this->vatRateResolver;
    }

    protected function ownCompanyResolver(): OwnCompanyResolver
    {
        if ($this->ownCompanyResolver === null) {
            if ($this->db === null) {
                throw new \LogicException('OwnCompanyResolver requires Dibi connection');
            }
            $this->ownCompanyResolver = new OwnCompanyResolver($this->db);
        }
        return $this->ownCompanyResolver;
    }

    protected function personSnapshotBuilder(): PersonSnapshotBuilder
    {
        if ($this->personSnapshotBuilder === null) {
            if ($this->db === null) {
                throw new \LogicException('PersonSnapshotBuilder requires Dibi connection');
            }
            $this->personSnapshotBuilder = new PersonSnapshotBuilder($this->db);
        }
        return $this->personSnapshotBuilder;
    }
}
