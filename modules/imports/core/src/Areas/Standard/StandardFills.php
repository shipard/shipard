<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

/**
 * Registr plničů výchozích dat (#185 D84, task U1): `id` → plnič. Plán
 * převodu na plnič odkazuje přes `id` (`standard`, `ensure` oblasti) —
 * které `id` existují, říká {@see self::IDS} a hlídají pravidla plánu.
 */
final class StandardFills
{
    public const ACCOUNT_CHART = 'accountChart';
    public const SYSTEM_ACCOUNTS = 'systemAccounts';
    public const BALANCES = 'balances';
    public const UNITS = 'units';
    public const ITEM_KINDS = 'itemKinds';
    public const NUMBER_SERIES = 'numberSeries';
    public const PLACE_KINDS = 'placeKinds';
    public const VAT_GROUPS = 'vatGroups';

    /** Plniče, které plán smí jmenovat. */
    public const IDS = [
        self::ACCOUNT_CHART, self::SYSTEM_ACCOUNTS, self::BALANCES, self::UNITS, self::ITEM_KINDS, self::NUMBER_SERIES,
        self::PLACE_KINDS, self::VAT_GROUPS,
    ];

    /**
     * Modul, bez kterého plnič nemá kam zapsat — oblast, která plnič
     * jmenuje, ho musí mít v `requiresModules`.
     */
    public const MODULES = [
        self::ACCOUNT_CHART => 'economy.accounting',
        self::SYSTEM_ACCOUNTS => 'economy.accounting',
        self::BALANCES => 'economy.accbal',
        self::UNITS => 'core.units',
        self::ITEM_KINDS => 'economy.items',
        self::NUMBER_SERIES => 'docs.core',
        self::PLACE_KINDS => 'base.places',
        self::VAT_GROUPS => 'economy.items',
    ];

    /** @param array<string, StandardFill> $fills */
    private function __construct(private readonly array $fills)
    {
    }

    public static function default(): self
    {
        return new self([
            self::ACCOUNT_CHART => new AccountChartFill(),
            self::SYSTEM_ACCOUNTS => new SystemAccountsFill(),
            self::BALANCES => new BalancesFill(),
            self::UNITS => new UnitsFill(),
            self::ITEM_KINDS => new ItemKindsFill(),
            self::NUMBER_SERIES => new NumberSeriesFill(),
            self::PLACE_KINDS => new PlaceKindsFill(),
            self::VAT_GROUPS => new VatGroupsFill(),
        ]);
    }

    /** Registr s jiným plničem pod daným `id` — test nad vlastním seedem. */
    public function with(string $id, StandardFill $fill): self
    {
        if (!in_array($id, self::IDS, true)) {
            throw new \LogicException("Unknown standard fill '{$id}'.");
        }
        return new self([$id => $fill] + $this->fills);
    }

    /** @throws \LogicException plnič s tímto `id` není — plán porušuje pravidla */
    public function get(string $id): StandardFill
    {
        return $this->fills[$id] ?? throw new \LogicException("Unknown standard fill '{$id}'.");
    }
}
