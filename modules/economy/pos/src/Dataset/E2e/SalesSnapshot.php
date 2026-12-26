<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Dataset\E2e;

/**
 * Co po průchodu kasy drží zdroj dat — jen data, která čtou kontroly
 * ({@see WalkthroughChecks}): prodejky kasy, jejich řádky a deník, prodeje
 * kasy, kasy a platební terminály. Plní ho {@see SalesSnapshotReader};
 * testy kontrol ho skládají ručně.
 */
final readonly class SalesSnapshot
{
    /**
     * @param array<int, array{id: int, number: string, docState: int, accountingState: int, total: float, method: int, cashDesk: ?int, terminal: ?int, balancePartner: ?int, sourceRef: ?string}> $receipts
     *        prodejky vzniklé z kasy mimo koš (id → hlavička)
     * @param array<int, list<array{item: ?string, quantity: float, price: float}>> $rows řádky prodejek v pořadí dokladu
     * @param array<int, array{rows: int, errors: int, debit: float, credit: float}> $journal deník prodejek
     * @param list<array{uuid: string, register: ?string, state: string, doc: ?int, method: ?string, paid: ?float}> $sales prodeje kasy
     * @param array<string, int> $registers kód kasy → id pokladny
     * @param array<int, ?int> $terminals id platebního terminálu → osoba terminálu
     */
    public function __construct(
        public array $receipts,
        public array $rows,
        public array $journal,
        public array $sales,
        public array $registers,
        public array $terminals,
    ) {}
}
