<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Sale;

use Shipard\Module\Economy\Pos\Sale\Registers;
use Shipard\Module\Economy\Pos\Sale\TodaySales;
use Shipard\Module\Economy\Pos\Texts;

/** Dnešní prodeje nad připravenými řádky — pamatuje si, na co se dotaz ptal. */
final class FakeTodaySales extends TodaySales
{
    /** @var list<array{register: int, from: string, to: string, limit: int}> */
    public array $asked = [];

    /** @param list<array<string, mixed>> $found řádky dotazu v pořadí odpovědi */
    public function __construct(Registers $registers, Texts $texts, public array $found = [])
    {
        parent::__construct(null, $registers, $texts);
    }

    protected function rows(int $registerId, string $from, string $to, int $limit): array
    {
        $this->asked[] = ['register' => $registerId, 'from' => $from, 'to' => $to, 'limit' => $limit];

        return array_slice($this->found, 0, $limit);
    }
}
