<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\AddressKeys;

/**
 * Unikátní index registru odmítl klíč, který validace dokumentu
 * nezachytila (souběh). `TableGateway::saveDocument()` ji promění
 * v `DocumentResult::domainError()`; zpráva nese jen klíč.
 */
final class KeyTakenException extends \DomainException
{
    public function __construct(public readonly string $key)
    {
        parent::__construct("Address key '{$key}' is already taken.");
    }
}
