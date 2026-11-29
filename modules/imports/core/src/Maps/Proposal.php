<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

/**
 * Návrh pro položku mapy bez rozhodnutí člověka (#185 task U6): stav, akce,
 * cíl a kdo to navrhl. Nezmapovaná položka nemá akci, cíl ani navrhovatele.
 */
final readonly class Proposal
{
    public function __construct(
        public EntryState $state,
        public ?EntryAction $action = null,
        public ?string $targetRef = null,
        public ?EntryProposer $proposedBy = null,
    ) {
    }

    public static function unmapped(): self
    {
        return new self(EntryState::Unmapped);
    }

    /**
     * Sloupce položky, které návrh nastavuje — včetně vynulování stop po
     * dřívějším rozhodnutí.
     *
     * @return array<string, mixed>
     */
    public function columns(): array
    {
        return [
            'state' => $this->state->value,
            'action' => $this->action?->value,
            'target_ref' => $this->targetRef,
            'proposed_by' => $this->proposedBy?->value,
            'reason' => null,
            'approved_by' => null,
            'approved_at' => null,
        ];
    }
}
