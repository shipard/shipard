<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Nález akce Převést u jedné položky (#185 task U5): konflikt, chyba
 * validace cílové tabulky, stav, do kterého záznam nejde převést.
 */
final readonly class AreaConvertFinding
{
    /** Konflikt z plánu převodu — nic se nezapsalo, oblast se nevrací. */
    public const CONFLICT = 'conflict';
    /** Zápis řádku selhal — celá oblast se vrátila. */
    public const FAILED = 'failed';
    /** Po zápisu se cíl stále liší od hodnot konektoru. */
    public const UNSETTLED = 'unsettled';

    public function __construct(
        public string $kind,
        public string $sourceKey,
        public string $label,
        public string $message,
    ) {
    }

    /** @return array{kind: string, sourceKey: string, label: string, message: string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'sourceKey' => $this->sourceKey, 'label' => $this->label, 'message' => $this->message];
    }
}
