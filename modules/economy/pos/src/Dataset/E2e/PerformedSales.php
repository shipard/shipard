<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Dataset\E2e;

/**
 * Co scénář kasy zapsal, že provedl (`walkthrough.json` → `performed`):
 * zaplacené prodeje v pořadí, jak vznikaly, a počet zrušených prodejů.
 */
final readonly class PerformedSales
{
    /** @param list<PerformedSale> $sales */
    public function __construct(
        public array $sales,
        public int $cancelled,
    ) {}

    /**
     * @param array<string, mixed> $performed
     * @throws \InvalidArgumentException zápis nemá tvar, který scénář píše —
     *         ověření se odmítne, místo aby nad prázdným seznamem prošlo
     */
    public static function fromArray(array $performed): self
    {
        $sales = $performed['sales'] ?? null;
        if (!is_array($sales) || !array_is_list($sales)) {
            throw new \InvalidArgumentException('scénář nezapsal seznam prodejů (performed.sales)');
        }
        $list = [];
        foreach ($sales as $index => $sale) {
            if (!is_array($sale)) {
                throw new \InvalidArgumentException("performed.sales[{$index}] musí být objekt");
            }
            $list[] = PerformedSale::fromArray($sale, $index);
        }
        $cancelled = $performed['cancelled'] ?? 0;
        if (!is_int($cancelled) || $cancelled < 0) {
            throw new \InvalidArgumentException('performed.cancelled musí být nezáporné celé číslo');
        }
        return new self($list, $cancelled);
    }
}
