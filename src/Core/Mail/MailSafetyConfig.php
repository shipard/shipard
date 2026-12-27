<?php

declare(strict_types=1);

namespace Shipard\Core\Mail;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;

/**
 * Pojistka odchozí pošty (#95) — klíč `mail.safety` v
 * `/etc/shipard/server.json`, vedle `mail.relay`. Na dev a testovacích
 * serverech brání tomu, aby pošta z kopie ostrých dat došla skutečným
 * příjemcům.
 *
 * Zdroj dat smí pojistku serveru jen **zpřísnit** (#191 D32, D33): stejnou
 * sekcí `mail.safety` v `config/main.json`, nebo režimem převodu, který bez
 * sekce znamená `drop`. Co pro zdroj dat platí, říká jen
 * {@see forDataSource()} — pojistka nikdy nepovolí víc, než povolí server,
 * takže kopie zdroje dat si volnější pojistku nepřinese.
 *
 * Režimy: `off` (pošta odchází beze změny), `redirect` (všechno na
 * `redirectTo`), `allowlist` (povolené adresy projdou, ostatní na
 * `redirectTo` nebo pryč), `drop` (nic neodejde).
 *
 * Konfigurace nikdy nevyhazuje výjimku: chybná nebo nečitelná znamená
 * `drop` se `source: invalid` (fail-closed, D2) a problém ukáže
 * `shpd-server doctor`.
 */
final readonly class MailSafetyConfig
{
    public const MODE_OFF       = 'off';
    public const MODE_REDIRECT  = 'redirect';
    public const MODE_ALLOWLIST = 'allowlist';
    public const MODE_DROP      = 'drop';

    public const MODES = [self::MODE_REDIRECT, self::MODE_ALLOWLIST, self::MODE_DROP, self::MODE_OFF];

    /** Režim je ze sekce `mail.safety`. */
    public const SOURCE_CONFIGURED = 'configured';
    /** Sekce chybí — režim podle režimu serveru. */
    public const SOURCE_DEFAULT = 'default';
    /** Sekce je chybná nebo `server.json` nejde načíst — `drop`. */
    public const SOURCE_INVALID = 'invalid';
    /** Zdroj dat v režimu převodu bez vlastní sekce — `drop` (#191 D33). */
    public const SOURCE_CONVERSION = 'conversion';

    /** Pojistka je ze `server.json`. */
    public const SCOPE_SERVER = 'server';
    /** Pojistka je ze zdroje dat — jeho sekce, nebo režim převodu. */
    public const SCOPE_DATA_SOURCE = 'dataSource';

    /** Sekci zdroje dat přebíjí pojistka serveru. */
    public const UNUSED_OVERRIDDEN = 'overridden';
    /** Sekce zdroje dat říká `off` — zdroj dat pojistku vypnout nesmí. */
    public const UNUSED_OFF = 'off';

    /**
     * @param list<string> $allow Povolené adresy a domény (`@doména`), malými písmeny.
     * @param ?string $problem Co je na konfiguraci špatně (jen `source: invalid`).
     * @param string $scope Odkud pojistka je — `server`, nebo `dataSource`.
     */
    private function __construct(
        public string $mode,
        public ?string $redirectTo = null,
        public array $allow = [],
        public string $source = self::SOURCE_CONFIGURED,
        public ?string $problem = null,
        public string $scope = self::SCOPE_SERVER,
    ) {
    }

    /** Vypnutá pojistka — pro testy a volající bez serveru. */
    public static function off(): self
    {
        return new self(self::MODE_OFF);
    }

    /** Konfiguraci nejde použít — nic neodejde. */
    public static function failClosed(string $problem): self
    {
        return self::invalid($problem, self::SCOPE_SERVER);
    }

    private static function invalid(string $problem, string $scope): self
    {
        return new self(self::MODE_DROP, source: self::SOURCE_INVALID, problem: $problem, scope: $scope);
    }

    /**
     * Pojistka serveru; `null` = načte `server.json` sama. Chyba načtení
     * je `drop` — na rozdíl od relay, kde se chyba načtení polyká.
     */
    public static function forServer(?ServerConfig $serverConfig = null): self
    {
        try {
            if ($serverConfig === null) {
                $serverConfig = new ServerConfig();
                $serverConfig->load();
            }
            return $serverConfig->getMailSafety();
        } catch (\Throwable $e) {
            return self::failClosed('server.json cannot be read: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $serverData Dekódovaný `server.json`
     *        (čte se `mode` a `mail.safety`).
     */
    public static function fromServerData(array $serverData): self
    {
        $mail = $serverData['mail'] ?? null;
        if ($mail !== null && !is_array($mail)) {
            return self::failClosed("'mail' must be an object");
        }

        $section = $mail['safety'] ?? null;
        if ($section === null) {
            // Jen server výslovně označený jako produkční posílá bez pojistky.
            return ($serverData['mode'] ?? null) === 'production'
                ? new self(self::MODE_OFF, source: self::SOURCE_DEFAULT)
                : new self(self::MODE_DROP, source: self::SOURCE_DEFAULT);
        }
        return self::parseSection($section, self::SCOPE_SERVER);
    }

    /**
     * Sekce `mail.safety` zdroje dat (#191 D32) — týmž parserem jako sekce
     * serveru; `null` = zdroj dat sekci nemá. Chybná sekce je `drop` se
     * `source: invalid`. Co z ní pro zdroj dat platí, říká až
     * {@see forDataSource()}.
     *
     * @param mixed $mail Klíč `mail` z `main.json`.
     */
    public static function dataSourceSection(mixed $mail): ?self
    {
        if ($mail === null) {
            return null;
        }
        if (!is_array($mail)) {
            return self::invalid("'mail' must be an object", self::SCOPE_DATA_SOURCE);
        }
        $section = $mail['safety'] ?? null;

        return $section === null ? null : self::parseSection($section, self::SCOPE_DATA_SOURCE);
    }

    /**
     * Výsledná pojistka zdroje dat (#191 D32, D33) — jediné místo, které ji
     * počítá:
     *
     *  1. pojistka serveru není `off` → platí server (i `invalid`); sekce
     *     zdroje dat se ignoruje;
     *  2. server `off` a zdroj dat má sekci → platí sekce (chybná = `drop`);
     *  3. server `off`, sekce chybí a zdroj dat je v režimu převodu → `drop`
     *     se `source: conversion`;
     *  4. jinak `off` ze serveru.
     *
     * Sekce zdroje dat s režimem `off` se bere jako chybějící: zdroj dat
     * pojistku vypnout nesmí a ručně zapsané `off` by jinak zrušilo `drop`
     * režimu převodu.
     */
    public static function forDataSource(self $server, DataSourceConfig $dsConfig): self
    {
        return self::resolve($server, $dsConfig->getMailSafetySection(), $dsConfig->isConversion());
    }

    /**
     * Pravidla {@see forDataSource()} nad rozloženými vstupy — pro toho, kdo
     * se ptá na pojistku zdroje dat v **jiném režimu**, než ve kterém právě
     * je: plán přechodu do ostrého provozu ukazuje pojistku, která bude
     * platit po něm (#56 D13, U11).
     */
    public static function resolve(self $server, ?self $section, bool $conversion): self
    {
        if ($server->mode !== self::MODE_OFF) {
            return $server;
        }
        if ($section !== null && $section->mode !== self::MODE_OFF) {
            return $section;
        }
        if ($conversion) {
            return new self(self::MODE_DROP, source: self::SOURCE_CONVERSION, scope: self::SCOPE_DATA_SOURCE);
        }
        return $server;
    }

    /**
     * Proč se sekce zdroje dat nepoužije — pro `doctor` a `ds-mail-safety`;
     * `null` = sekce chybí, nebo platí.
     *
     * @return null|self::UNUSED_*
     */
    public static function unusedSectionReason(self $server, ?self $section): ?string
    {
        return match (true) {
            $section === null                => null,
            $server->mode !== self::MODE_OFF => self::UNUSED_OVERRIDDEN,
            $section->mode === self::MODE_OFF => self::UNUSED_OFF,
            default                          => null,
        };
    }

    /** Jedna sekce `mail.safety` — stejná pravidla pro server i zdroj dat. */
    private static function parseSection(mixed $section, string $scope): self
    {
        if (!is_array($section)) {
            return self::invalid("'mail.safety' must be an object", $scope);
        }

        $mode = $section['mode'] ?? null;
        if (!is_string($mode) || !in_array($mode, self::MODES, true)) {
            return self::invalid("'mail.safety.mode' must be one of: " . implode(', ', self::MODES), $scope);
        }

        $redirectTo = $section['redirectTo'] ?? null;
        if ($redirectTo !== null) {
            if (!is_string($redirectTo) || !AddressList::isValid(trim($redirectTo))) {
                return self::invalid("'mail.safety.redirectTo' is not a valid e-mail address", $scope);
            }
            $redirectTo = trim($redirectTo);
        }

        $allow = [];
        $rawAllow = $section['allow'] ?? [];
        if (!is_array($rawAllow) || !array_is_list($rawAllow)) {
            return self::invalid("'mail.safety.allow' must be a list of addresses and @domains", $scope);
        }
        foreach ($rawAllow as $entry) {
            $normalized = is_string($entry) ? mb_strtolower(trim($entry)) : '';
            if (!self::isAllowEntry($normalized)) {
                return self::invalid(sprintf(
                    "'mail.safety.allow' entry '%s' is neither an e-mail address nor an @domain",
                    is_scalar($entry) ? (string) $entry : gettype($entry),
                ), $scope);
            }
            $allow[] = $normalized;
        }

        if ($mode === self::MODE_REDIRECT && $redirectTo === null) {
            return self::invalid("'mail.safety.redirectTo' is required for mode 'redirect'", $scope);
        }
        if ($mode === self::MODE_ALLOWLIST && $allow === []) {
            return self::invalid("'mail.safety.allow' is required for mode 'allowlist'", $scope);
        }

        return new self($mode, $redirectTo, array_values(array_unique($allow)), scope: $scope);
    }

    /** Pojistka do odchozí pošty zasahuje. */
    public function isActive(): bool
    {
        return $this->mode !== self::MODE_OFF;
    }

    /** Režim a kam pošta jde, jedním řádkem — pro `doctor` a `ds-mail-safety`. */
    public function summary(): string
    {
        return match ($this->mode) {
            self::MODE_REDIRECT  => "redirect → {$this->redirectTo}",
            self::MODE_ALLOWLIST => sprintf(
                'allowlist (%d allowed), others → %s',
                count($this->allow),
                $this->redirectTo ?? 'dropped',
            ),
            self::MODE_DROP      => 'drop — nothing is sent',
            default              => 'off',
        };
    }

    /** Adresa je mezi povolenými — přesně, nebo doménou; bez ohledu na velikost písmen. */
    public function allows(string $address): bool
    {
        $address = mb_strtolower(trim($address));
        if (in_array($address, $this->allow, true)) {
            return true;
        }
        $at = strrpos($address, '@');
        return $at !== false && in_array(substr($address, $at), $this->allow, true);
    }

    /** Celá adresa, nebo `@doména`. */
    private static function isAllowEntry(string $entry): bool
    {
        if ($entry === '') {
            return false;
        }
        return str_starts_with($entry, '@')
            ? AddressList::isValid('x' . $entry)
            : AddressList::isValid($entry);
    }
}
