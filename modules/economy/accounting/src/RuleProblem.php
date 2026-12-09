<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting;

/**
 * Problém odkazu pravidla účtování (#197 D9, U22) — kód chyby, sloupec
 * pravidla a česká věta pro validaci formuláře. Upozornění Neplatné
 * pravidlo skládá vlastní text podle kódu.
 */
final class RuleProblem
{
    public const string REQUIRED = 'required';
    public const string SYNTHETIC_NOT_FOUND = 'synthetic_not_found';
    public const string ACCOUNT_INVALID = 'account_invalid';
    public const string ACCOUNT_KIND_MISMATCH = 'account_kind_mismatch';
    public const string CONDITION_VALUE_INVALID = 'condition_value_invalid';

    public function __construct(
        public readonly string $code,
        public readonly string $column,
        public readonly string $message,
    ) {}
}
