<?php

declare(strict_types=1);

namespace Shipard\Module\Facility\Buildings\Import;

/**
 * Výsledek kontroly pokynu `shpd.buildings.contract.v1` před zápisem
 * ({@see ContractImportVerifier}): nálezy s cestou do pokynu a to, co
 * kontrola dohledala a aplikátor potřebuje — řádek druhu v cíli (výchozí
 * hodnoty fakturace, výchozí místo) a id jednotek řádků.
 */
final class ContractImportCheck
{
    /**
     * @param list<array{severity: string, path: string, code: string, message: string}> $issues
     * @param array<string, mixed>|null $kind řádek druhu v cíli, null = nedohledán
     * @param array<int, int> $unitIds index řádku pokynu → id jednotky
     */
    public function __construct(
        public readonly array $issues,
        public readonly ?array $kind,
        public readonly array $unitIds,
    ) {
    }

    public function isValid(): bool
    {
        return $this->errors() === [];
    }

    /** @return list<array{severity: string, path: string, code: string, message: string}> */
    public function errors(): array
    {
        return array_values(array_filter($this->issues, static fn (array $issue): bool => $issue['severity'] === 'error'));
    }

    /** @return list<array{code: string, path: string, message: string}> */
    public function warnings(): array
    {
        $warnings = [];
        foreach ($this->issues as $issue) {
            if ($issue['severity'] === 'warning') {
                $warnings[] = ['code' => $issue['code'], 'path' => $issue['path'], 'message' => $issue['message']];
            }
        }
        return $warnings;
    }
}
