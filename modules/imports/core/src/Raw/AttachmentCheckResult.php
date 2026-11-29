<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

/** Výsledek kontroly příloh snímku proti seznamu ({@see AttachmentCheck}). */
final readonly class AttachmentCheckResult
{
    /**
     * @param list<string> $missingPaths prvních N chybějících
     * @param list<array{path: string, expected: int, actual: int}> $sizeMismatchPaths prvních N s jinou velikostí
     */
    public function __construct(
        public int $listed,
        public int $missing,
        public int $sizeMismatch,
        public int $extra,
        public array $missingPaths,
        public array $sizeMismatchPaths,
    ) {
    }

    public function isComplete(): bool
    {
        return $this->missing === 0 && $this->sizeMismatch === 0;
    }

    public function state(): AttState
    {
        return $this->isComplete() ? AttState::Complete : AttState::Incomplete;
    }
}
