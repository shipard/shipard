<?php

declare(strict_types=1);

namespace Shipard\Module\Test\GoLiveHandlers;

use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveFinding;
use Shipard\Core\DataSource\GoLiveHandler;

/**
 * Fixture pro testy služby přechodu: nálezy podle scénáře testu a záznam
 * každého volání — test v něm vidí, v jakém stavu byl zdroj dat, když
 * handler běžel. Před testem {@see reset()}.
 */
final class ScriptedHandler implements GoLiveHandler
{
    /** @var list<GoLiveFinding> co vrací `check()` */
    public static array $check = [];
    /** @var list<list<GoLiveFinding>> co vrací po sobě jdoucí `finishPrevious()`; po vyčerpání prázdno */
    public static array $finish = [];
    /** @var ?\Closure(string, GoLiveContext): void volá se při každém volání (fáze, kontext) */
    public static ?\Closure $observer = null;
    /** @var list<string> fáze v pořadí volání */
    public static array $calls = [];
    public static ?\Throwable $checkFails = null;

    public static function reset(): void
    {
        self::$check = [];
        self::$finish = [];
        self::$observer = null;
        self::$calls = [];
        self::$checkFails = null;
    }

    public function check(GoLiveContext $context): array
    {
        self::$calls[] = 'check';
        if (self::$observer !== null) {
            (self::$observer)('check', $context);
        }
        if (self::$checkFails !== null) {
            throw self::$checkFails;
        }
        return self::$check;
    }

    public function finishPrevious(GoLiveContext $context): array
    {
        self::$calls[] = 'finish';
        if (self::$observer !== null) {
            (self::$observer)('finish', $context);
        }
        return array_shift(self::$finish) ?? [];
    }
}
