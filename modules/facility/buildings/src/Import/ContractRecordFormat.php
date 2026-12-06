<?php

declare(strict_types=1);

namespace Shipard\Module\Facility\Buildings\Import;

use Shipard\Module\Core\Exchange\Records\RecordFormat;
use Shipard\Module\Core\Exchange\Records\RecordFormatContext;
use Shipard\Module\Core\Exchange\Records\RecordOutcome;
use Shipard\Module\Facility\Buildings\ContractDocument;

/**
 * Smlouvy výměnného formátu `shpd.buildings.contract.v1` jako záznamy
 * převodu dat z cizího systému (#185 D128, D130): pokyn ukládá
 * {@see ContractImportApplier}, každou smlouvu ve vlastní transakci.
 *
 * - **Existující smlouva** = řádek s původem z převodu mimo Smazanou —
 *   stejné pravidlo jako aplikátor (opakovaný pokyn je `skipped`).
 * - **Dokončení pokynu:** místo, které vyhodnocení odkazů dalo `null`
 *   (místo, které se v cíli nepřevádí), se ze seznamu vypustí s poznámkou
 *   `places.notConverted`. Schéma formátu `null` mezi místy nepřipouští —
 *   vypouští se tady, ne v aplikátoru.
 * - **Výsledek:** nálezy aplikátoru jsou nálezy záznamu, jeho varování
 *   a poznámky (překryv míst, výchozí místo druhu, hodnota druhu místo
 *   prázdné hodnoty pokynu) poznámky záznamu.
 *
 * Aplikátor drží kontrolu s dohledanými záznamy; {@see release()} ho
 * zahodí a další pokyn si postaví nový.
 */
final class ContractRecordFormat implements RecordFormat
{
    /** Id výměnného formátu — pod ním se formát registruje (`importRecordFormats`). */
    public const FORMAT = ContractImportApplier::FORMAT_ID . '.v' . ContractImportApplier::FORMAT_VERSION;

    public const NOTE_PLACE_NOT_CONVERTED = 'places.notConverted';

    private ?ContractImportApplier $applier = null;

    public function __construct(private readonly RecordFormatContext $context)
    {
    }

    public function existing(string $lineageKind): array
    {
        $existing = [];
        // Vzestupně podle id: z víc živých smluv zůstane nejnovější.
        foreach ($this->context->db->fetchAll(
            'SELECT [id], [number], [title], [date_start], [source_ref] FROM [' . ContractDocument::TABLE . ']'
            . ' WHERE [source_kind] = %s AND [source_ref] IS NOT NULL AND [docState] <> %i ORDER BY [id]',
            $lineageKind,
            ContractDocument::STATE_DELETED,
        ) as $row) {
            $date = $row['date_start'] ?? null;
            $existing[(string) $row['source_ref']] = [
                'id'    => (int) $row['id'],
                'label' => self::label($row['number'] ?? null, $row['title'] ?? null),
                'date'  => $date instanceof \DateTimeInterface
                    ? $date->format('Y-m-d')
                    : (is_string($date) && $date !== '' ? substr($date, 0, 10) : null),
            ];
        }
        return $existing;
    }

    public function finish(array $payload): array
    {
        $places = $payload['places'] ?? null;
        if (!is_array($places)) {
            return [$payload, []];
        }
        $kept = [];
        $notes = [];
        foreach (array_values($places) as $index => $place) {
            if ($place !== null) {
                $kept[] = $place;
                continue;
            }
            $notes[] = [
                'code'    => self::NOTE_PLACE_NOT_CONVERTED,
                'path'    => "places.{$index}",
                'message' => 'Místo se v tomto zdroji dat nepřevádí — smlouva vznikne bez něj.',
            ];
        }
        $payload['places'] = $kept;
        return [$payload, $notes];
    }

    public function apply(array $payload): RecordOutcome
    {
        $result = $this->applier()->apply($payload);
        if (!$result->success || $result->contractId === null) {
            return new RecordOutcome(null, self::failure($result));
        }
        return new RecordOutcome($result->contractId, [], self::notes($result));
    }

    public function check(array $payload): RecordOutcome
    {
        $result = $this->applier()->validate($payload);
        if (!$result->success) {
            return new RecordOutcome(null, self::failure($result));
        }
        return new RecordOutcome(null, [], self::notes($result));
    }

    public function release(): void
    {
        $this->applier = null;
    }

    /** Popisek smlouvy v přehledu převodu: „číslo — název“, koncept jen název. */
    public static function label(mixed $number, mixed $title): string
    {
        $parts = array_filter(
            [trim((string) ($number ?? '')), trim((string) ($title ?? ''))],
            static fn (string $part): bool => $part !== '',
        );
        return implode(' — ', $parts);
    }

    private function applier(): ContractImportApplier
    {
        return $this->applier ??= ContractImportApplier::create(
            $this->context->db->getDibiConnection(),
            $this->context->config,
            $this->context->dsConfig,
            $this->context->documents,
            $this->context->tables,
            $this->context->dispatcher,
        );
    }

    /**
     * Varování a poznámky aplikátoru jako poznámky záznamu.
     *
     * @return list<array{code: string, path: string, message: string}>
     */
    private static function notes(ContractImportResult $result): array
    {
        return array_map(self::entry(...), [...$result->warnings, ...$result->notes]);
    }

    /**
     * Proč aplikátor pokyn odmítl — jeho nálezy, bez nich kód a zpráva odpovědi.
     *
     * @return list<array{code: string, path: string, message: string}>
     */
    private static function failure(ContractImportResult $result): array
    {
        if ($result->issues !== []) {
            return array_map(self::entry(...), $result->issues);
        }
        return [self::entry([
            'code'    => $result->errorCode ?? 'apply_failed',
            'message' => $result->errorMessage ?? '',
        ])];
    }

    /**
     * @param array<string, mixed> $issue
     * @return array{code: string, path: string, message: string}
     */
    private static function entry(array $issue): array
    {
        return [
            'code'    => (string) ($issue['code'] ?? 'invalid'),
            'path'    => (string) ($issue['path'] ?? ''),
            'message' => (string) ($issue['message'] ?? ''),
        ];
    }
}
