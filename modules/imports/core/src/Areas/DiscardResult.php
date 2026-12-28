<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Co Začít od začátku zahodilo (#196 D148) — počty změřené uvnitř
 * transakce {@see ConversionDiscard::execute()}, ne z dialogu.
 */
final readonly class DiscardResult
{
    /**
     * @param int $maps smazané mapy
     * @param int $entries smazané položky map
     * @param int $aiProposals kolik z nich navrhla AI
     * @param int $areas oblasti vrácené na nerozhodnuto
     * @param bool $firstYearCleared první převáděný rok byl zvolený a je zrušený
     * @param int $settings smazané klíče Nastavení
     * @param bool $scopeCleared rozsah převodu byl vybraný a je zrušený (#225)
     */
    public function __construct(
        public int $maps,
        public int $entries,
        public int $aiProposals,
        public int $areas,
        public bool $firstYearCleared,
        public int $settings,
        public bool $scopeCleared = false,
    ) {
    }

    /** Věta do souhrnu úlohy a výpisu příkazu. */
    public function summary(): string
    {
        return sprintf(
            'Discarded: %d map(s) with %d entries (%d AI proposals), %d area(s) reset%s%s, %d setting(s) cleared.',
            $this->maps,
            $this->entries,
            $this->aiProposals,
            $this->areas,
            $this->firstYearCleared ? ', first year cleared' : '',
            $this->scopeCleared ? ', scope cleared' : '',
            $this->settings,
        );
    }
}
