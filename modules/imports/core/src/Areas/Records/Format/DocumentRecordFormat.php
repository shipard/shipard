<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records\Format;

use Shipard\Module\Core\Exchange\Common\ApplyResult;
use Shipard\Module\Core\Exchange\Document\DocumentApplier;
use Shipard\Module\Core\Exchange\Records\RecordFormat;
use Shipard\Module\Core\Exchange\Records\RecordFormatContext;
use Shipard\Module\Core\Exchange\Records\RecordOutcome;
use Shipard\Module\Docs\Core\AccountingDateRule;
use Shipard\Module\Docs\Core\Numbering\DocNumberFormula;
use Shipard\Module\Imports\Core\Areas\Records\RecordResult;
use Shipard\Module\Imports\Core\Texts;

/**
 * Doklady výměnného formátu `shpd.docs.document.v1` jako záznamy převodu
 * (#185 D113): pokyn ukládá {@see DocumentApplier} v importním módu, každý
 * doklad ve vlastní transakci aplikátoru.
 *
 * - **Existující doklad** = živý řádek hlavičky s původem z převodu; koš
 *   se nepočítá — stejné pravidlo jako idempotence pokynu (`source.ref`).
 * - **Pořadí čísla (D111):** `applyOptions.importNumber.sequenceNumber`
 *   zůstane, jen když vzorec cílové řady s kódem řady, kódem typu dokladu,
 *   popiskem roku podle účetního data a tímto pořadím dá přesně
 *   `docNumber` ({@see DocNumberFormula}). Jinak je číslo mimo vzorec:
 *   pořadí `null` (čítač řady se neposune) a poznámka
 *   `numberOutsidePattern`.
 * - **Chyba účtování (D119):** doklad uložený s `accounting_state = 2` je
 *   uložený, ale nese nález `records.accountingError`.
 *
 * Aplikátor a jeho resolvery si pamatují dohledané záznamy;
 * {@see release()} je zahodí a další pokyn si postaví nové.
 */
final class DocumentRecordFormat implements RecordFormat
{
    /** Id výměnného formátu — pod ním se formát registruje (`importRecordFormats`, D126). */
    public const FORMAT = 'shpd.docs.document.v1';

    public const NOTE_NUMBER_OUTSIDE_PATTERN = 'numberOutsidePattern';
    public const FINDING_ACCOUNTING_ERROR = 'records.accountingError';

    private const HEADS = 'docs_core_heads';
    private const SERIES = 'docs_core_number_series';
    /** Koš — doklad v koši nový pokyn neblokuje. */
    private const TRASH_STATE = 90;
    private const ACCOUNTING_STATE_ERROR = 2;
    /** Nejvýš tolik zpráv účtování se u dokladu ukládá jako nález. */
    private const ACCOUNTING_MESSAGES_MAX = 5;

    private ?DocumentApplier $applier = null;

    /** @var array<int, array<string, mixed>|null> id řady → řádek řady */
    private array $series = [];

    /** @var array<string, string> rozsah čítače a datum → popisek roku */
    private array $yearLabels = [];

    public function __construct(private readonly RecordFormatContext $context)
    {
    }

    public function existing(string $lineageKind): array
    {
        $existing = [];
        // Vzestupně podle id: z víc živých dokladů zůstane nejnovější.
        foreach ($this->context->db->fetchAll(
            'SELECT [id], [doc_number], [accounting_date], [source_ref] FROM [' . self::HEADS . ']'
            . ' WHERE [source_kind] = %s AND [source_ref] IS NOT NULL AND [docState] <> %i ORDER BY [id]',
            $lineageKind,
            self::TRASH_STATE,
        ) as $row) {
            $date = $row['accounting_date'] ?? null;
            $existing[(string) $row['source_ref']] = [
                'id' => (int) $row['id'],
                'label' => (string) ($row['doc_number'] ?? ''),
                'date' => $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : (is_string($date) && $date !== '' ? substr($date, 0, 10) : null),
            ];
        }
        return $existing;
    }

    public function finish(array $payload): array
    {
        $import = $payload['applyOptions']['importNumber'] ?? null;
        if (!is_array($import) || !is_int($import['sequenceNumber'] ?? null)) {
            return [$payload, []];
        }
        $number = (string) ($import['docNumber'] ?? '');
        $expected = $this->numberOfSeries($payload, $import['sequenceNumber']);
        if ($expected === $number) {
            return [$payload, []];
        }
        $payload['applyOptions']['importNumber']['sequenceNumber'] = null;
        return [$payload, [RecordResult::entry(
            self::NOTE_NUMBER_OUTSIDE_PATTERN,
            $expected === null
                ? Texts::t($this->context->config, 'records.numberWithoutSeries', 'The number {number} cannot be checked against a number series — it is kept as it is and no counter moves.', ['number' => $number])
                : Texts::t($this->context->config, 'records.numberOutsidePattern', 'The number {number} does not follow the pattern of its number series — it is kept as it is and the counter of the series does not move.', ['number' => $number]),
            'applyOptions.importNumber',
        )]];
    }

    public function apply(array $payload): RecordOutcome
    {
        $result = $this->applier()->apply($payload);
        if (!$result->success || $result->savedId === null) {
            return new RecordOutcome(null, self::failure($result));
        }
        return new RecordOutcome($result->savedId, $this->accountingFindings($result->savedId), self::issues($result, 'warning'));
    }

    public function check(array $payload): RecordOutcome
    {
        $result = $this->applier()->preview($payload);
        $errors = self::issues($result, 'error');
        if ($errors === [] && !$result->success) {
            $errors = self::failure($result);
        }
        return new RecordOutcome(null, $errors, self::issues($result, 'warning'));
    }

    public function release(): void
    {
        $this->applier = null;
    }

    private function applier(): DocumentApplier
    {
        return $this->applier ??= DocumentApplier::create(
            $this->context->db->getDibiConnection(),
            $this->context->config,
            $this->context->dsConfig,
            $this->context->documents,
            $this->context->tables,
            $this->context->dispatcher,
        );
    }

    /**
     * Číslo, které by cílová řada pokynu dala dokladu s tímto pořadím;
     * `null` = řadu nejde určit (pokyn ji nenese číslem, v cíli není).
     *
     * @param array<string, mixed> $payload
     */
    private function numberOfSeries(array $payload, int $sequence): ?string
    {
        $seriesId = $payload['numberSeries'] ?? null;
        $series = is_int($seriesId) ? $this->series($seriesId) : null;
        if ($series === null) {
            return null;
        }
        $date = (string) (AccountingDateRule::fromCanonical($payload) ?? '');
        return DocNumberFormula::number(
            (string) ($series['doc_number_pattern'] ?? ''),
            (string) ($series['doc_number_code'] ?? ''),
            DocNumberFormula::docIdCode($this->context->config, DocumentApplier::mapDocTypeValue((string) ($payload['docType'] ?? ''))),
            fn (): string => $this->yearLabel($series, $date),
            $sequence,
        );
    }

    /** @return array<string, mixed>|null */
    private function series(int $id): ?array
    {
        if (!array_key_exists($id, $this->series)) {
            $this->series[$id] = $this->context->db->fetchRow(
                'SELECT [id], [doc_number_pattern], [doc_number_code], [reset_scope] FROM [' . self::SERIES . '] WHERE [id] = %i',
                $id,
            );
        }
        return $this->series[$id];
    }

    /** @param array<string, mixed> $series */
    private function yearLabel(array $series, string $date): string
    {
        $key = (string) ($series['reset_scope'] ?? '') . '|' . $date;
        return $this->yearLabels[$key] ??= DocNumberFormula::yearLabelOfSeries($this->context->db->getDibiConnection(), $series, $date);
    }

    /**
     * Zprávy účtování dokladu uloženého s chybou účtování.
     *
     * @return list<array{code: string, path: string, message: string}>
     */
    private function accountingFindings(int $docId): array
    {
        $definition = $this->context->tables[self::HEADS] ?? null;
        $columns = array_map(static fn ($column): string => $column->id, $definition?->columns ?? []);
        if (!in_array('accounting_state', $columns, true)) {
            return [];
        }
        $row = $this->context->db->fetchRow(
            'SELECT [accounting_state], [accounting_messages] FROM [' . self::HEADS . '] WHERE [id] = %i',
            $docId,
        );
        if ($row === null || (int) ($row['accounting_state'] ?? 0) !== self::ACCOUNTING_STATE_ERROR) {
            return [];
        }
        $messages = is_string($row['accounting_messages'] ?? null) ? json_decode($row['accounting_messages'], true) : null;
        $findings = [];
        foreach (array_slice(is_array($messages) ? $messages : [], 0, self::ACCOUNTING_MESSAGES_MAX) as $message) {
            $text = is_array($message) ? (string) ($message['message'] ?? '') : '';
            if ($text !== '') {
                $findings[] = RecordResult::entry(self::FINDING_ACCOUNTING_ERROR, $text);
            }
        }
        return $findings !== [] ? $findings : [RecordResult::entry(
            self::FINDING_ACCOUNTING_ERROR,
            Texts::t($this->context->config, 'records.accountingError', 'The document was saved, but its accounting failed.'),
        )];
    }

    /**
     * Nálezy aplikátoru dané závažnosti.
     *
     * @return list<array{code: string, path: string, message: string}>
     */
    private static function issues(ApplyResult $result, string $severity): array
    {
        $issues = $result->canonical['_resolve']['issues'] ?? null;
        $entries = [];
        foreach (is_array($issues) ? $issues : [] as $issue) {
            if (is_array($issue) && (string) ($issue['severity'] ?? '') === $severity) {
                $entries[] = RecordResult::entry((string) ($issue['code'] ?? $severity), (string) ($issue['message'] ?? ''), (string) ($issue['path'] ?? ''));
            }
        }
        return $entries;
    }

    /**
     * Proč aplikátor pokyn odmítl — jeho nálezy, bez nich kód a zpráva odpovědi.
     *
     * @return list<array{code: string, path: string, message: string}>
     */
    private static function failure(ApplyResult $result): array
    {
        $errors = self::issues($result, 'error');
        return $errors !== [] ? $errors : [RecordResult::entry((string) ($result->errorCode ?? 'apply_failed'), (string) ($result->errorMessage ?? ''))];
    }
}
