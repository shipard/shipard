<?php

declare(strict_types=1);

namespace Shipard\Module\Facility\Buildings\Import;

/**
 * Odpověď aplikátoru smlouvy ({@see ContractImportApplier}): `created` nebo
 * `skipped` s id a číslem smlouvy, varování a poznámky `{code, path,
 * message}`; nebo chyba s kódem a nálezy s cestou do pokynu.
 *
 * Varování říká, proč se nic nezměnilo (smlouva v cíli už je). Poznámka
 * říká, co uložení udělalo jinak, než pokyn doslova psal (výchozí místo
 * druhu, hodnota druhu místo prázdné hodnoty pokynu), a nese varování
 * dokumentu (překryv míst) — uložení nezastavuje.
 */
final class ContractImportResult
{
    /**
     * @param list<array{code: string, path: string, message: string}> $warnings
     * @param list<array{code: string, path: string, message: string}> $notes
     * @param list<array{severity: string, path: string, code: string, message: string}> $issues
     */
    private function __construct(
        public readonly bool $success,
        public readonly int $statusCode,
        public readonly ?string $status,
        public readonly ?int $contractId,
        public readonly ?string $number,
        public readonly array $warnings,
        public readonly array $notes,
        public readonly ?string $errorCode,
        public readonly ?string $errorMessage,
        public readonly array $issues,
    ) {
    }

    /**
     * @param list<array{code: string, path: string, message: string}> $warnings
     * @param list<array{code: string, path: string, message: string}> $notes
     */
    public static function ok(
        string $status,
        ?int $contractId,
        ?string $number,
        array $warnings = [],
        array $notes = [],
        int $statusCode = 200,
    ): self {
        return new self(true, $statusCode, $status, $contractId, $number, $warnings, $notes, null, null, []);
    }

    /** @param list<array{severity: string, path: string, code: string, message: string}> $issues */
    public static function error(string $code, string $message, array $issues = [], int $statusCode = 422): self
    {
        return new self(false, $statusCode, null, null, null, [], [], $code, $message, $issues);
    }

    /**
     * Týž výsledek pro kontrolu bez zápisu: smlouva po vrácení transakce
     * neexistuje, id proto odpověď nenese (číslo zůstává jako náhled toho,
     * co by potvrzení přidělilo).
     */
    public function withoutRecord(): self
    {
        if (!$this->success || $this->contractId === null) {
            return $this;
        }
        return new self(true, 200, $this->status, null, $this->number, $this->warnings, $this->notes, null, null, []);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'status'     => $this->status,
            'contractId' => $this->contractId,
            'number'     => $this->number,
            'warnings'   => $this->warnings,
            'notes'      => $this->notes,
        ];
    }
}
