<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw\Package;

/**
 * Balík surové vrstvy nejde přijmout. Nese všechny nálezy najednou, aby je
 * člověk u baliče opravil jedním průchodem.
 */
final class PackageException extends \RuntimeException
{
    /** @param list<string> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode('; ', $problems));
    }

    public static function single(string $problem): self
    {
        return new self([$problem]);
    }
}
