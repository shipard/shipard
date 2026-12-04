<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records\Format;

/**
 * Co formát záznamů udělal s jedním pokynem ({@see RecordFormat::apply()},
 * {@see RecordFormat::check()}).
 *
 * Nález i poznámka mají tvar `{code, path, message}`. Uložený záznam smí
 * nález nést — doklad uložený s chybou účtování (D119).
 */
final readonly class RecordOutcome
{
    /**
     * @param int|null $savedId id záznamu v cíli; `null` = nic se neuložilo
     * @param list<array{code: string, path: string, message: string}> $findings
     * @param list<array{code: string, path: string, message: string}> $notes
     */
    public function __construct(
        public ?int $savedId = null,
        public array $findings = [],
        public array $notes = [],
    ) {
    }

    /** Pokyn prošel: uložil se, nebo kontrola nenašla chybu. */
    public function passed(): bool
    {
        return $this->savedId !== null || $this->findings === [];
    }
}
