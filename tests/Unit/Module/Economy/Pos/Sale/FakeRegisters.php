<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Sale;

use Shipard\Module\Economy\Pos\RegisterDocument;
use Shipard\Module\Economy\Pos\Sale\Registers;

/** Kasy, skupiny a tlačítka v paměti — s pravidlem „prodává V pořádku i V opravě“. */
final class FakeRegisters extends Registers
{
    /**
     * @param array<int, array<string, mixed>> $registers id → sloupce kasy
     * @param list<array<string, mixed>> $groups `{id, register, name}` v pořadí záložek
     * @param list<array<string, mixed>> $buttons `{id, button_group, item, label, color, ask}` v pořadí
     */
    public function __construct(
        public array $registers = [],
        public array $groups = [],
        public array $buttons = [],
    ) {
        parent::__construct(null);
    }

    public function sellable(int $id): ?array
    {
        $register = $this->registers[$id] ?? null;
        if ($register === null || !in_array((int) ($register['docState'] ?? 40), RegisterDocument::SELLING_STATES, true)) {
            return null;
        }
        return ['id' => $id] + $register + [
            'name' => 'Kasa ' . $id, 'cash_desk' => 4, 'pay_cash' => 1, 'pay_card' => 0, 'show_payment_buttons' => 1,
            'allow_item_search' => 1, 'allow_price_change' => 0, 'docState' => 40,
        ];
    }

    public function sellableList(): array
    {
        $out = [];
        foreach (array_keys($this->registers) as $id) {
            $register = $this->sellable($id);
            if ($register !== null) {
                $out[] = $register + ['cash_desk_name' => 'Pokladna'];
            }
        }
        return $out;
    }

    public function groups(int $registerId): array
    {
        return array_values(array_filter(
            $this->groups,
            static fn (array $group): bool => (int) $group['register'] === $registerId,
        ));
    }

    public function buttons(int $registerId): array
    {
        $groupIds = array_column($this->groups($registerId), 'id');
        return array_values(array_filter(
            $this->buttons,
            static fn (array $button): bool => in_array($button['button_group'], $groupIds, true),
        ));
    }
}
