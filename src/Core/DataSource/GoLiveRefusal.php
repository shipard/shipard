<?php

declare(strict_types=1);

namespace Shipard\Core\DataSource;

/**
 * Požadavek na přechod do ostrého provozu, který pravidla nedovolí
 * (tabulka U10, #56 D13) — volba dat, která k režimu a datům zdroje dat
 * nepatří. Kód je pro aplikaci, věta (anglicky) pro konzoli.
 */
final class GoLiveRefusal extends \RuntimeException
{
    /** Z převodu data vždy zůstávají — prázdný začátek je Začít od začátku. */
    public const string EMPTY_IN_CONVERSION = 'emptyInConversion';
    /** Zdroj dat drží ukázkovou sadu — ostrý provoz jen prázdný. */
    public const string KEEP_WITH_DATASET = 'keepWithDataset';
    /** Zdroj dat drží ukázkovou sadu a volba `empty` nepřišla — mazání dat musí být výslovné. */
    public const string DATASET_NEEDS_EMPTY = 'datasetNeedsEmpty';

    public function __construct(public readonly string $rule, string $message)
    {
        parent::__construct($message);
    }
}
