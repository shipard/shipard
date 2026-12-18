<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Hosting\Legacy\Conversion\SystemConversion;

/**
 * Jediné čtení cfgItem `hosting.legacy.systems` (#191 D27, docs/hosting.md
 * §5.3c): systémy, ve kterých staré zdroje dat běží. Položka nese `name`,
 * `mail` (`legacy`, nebo chybí = systém bez pošty přes router) a nepovinnou
 * sekci `conversion` (čím se zdroje dat systému převádějí, #191 D35 —
 * {@see SystemConversion}). Kód se
 * na klíč systému neptá (`=== 'oldShipard'`), jen na vlastnosti odsud.
 * Bez zkompilované konfigurace žádný systém neexistuje (fail-closed).
 */
final class LegacySystems
{
    public const string CFG_ITEM = 'hosting.legacy.systems';

    /** Druh cíle doručení pošty (`target` lookupu, §5.3). */
    public const string MAIL_LEGACY = 'legacy';

    /** @param array<string, array<string, mixed>> $systems */
    private function __construct(private readonly array $systems)
    {
    }

    public static function fromConfig(?ConfigRuntime $config): self
    {
        $item = $config?->cfgItem(self::CFG_ITEM);
        $systems = [];
        foreach (is_array($item) ? $item : [] as $id => $entry) {
            if (is_string($id) && $id !== '' && is_array($entry)) {
                $systems[$id] = $entry;
            }
        }
        return new self($systems);
    }

    /** @param array<string, array<string, mixed>> $systems */
    public static function of(array $systems): self
    {
        return new self($systems);
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_keys($this->systems);
    }

    public function has(string $system): bool
    {
        return isset($this->systems[$system]);
    }

    public function name(string $system): string
    {
        $name = $this->systems[$system]['name'] ?? null;
        return is_string($name) && $name !== '' ? $name : $system;
    }

    /** Cíl pošty systému; null = systém poštu přes router nemá, nebo ho konfigurace nezná. */
    public function mailOf(string $system): ?string
    {
        $mail = $this->systems[$system]['mail'] ?? null;
        return $mail === self::MAIL_LEGACY ? $mail : null;
    }

    /**
     * Čím se zdroje dat systému převádějí; null = systém převod nemá, nebo
     * ho konfigurace nezná.
     *
     * @throws \UnexpectedValueException sekce `conversion` mimo tvar
     */
    public function conversionOf(string $system): ?SystemConversion
    {
        $section = $this->systems[$system]['conversion'] ?? null;
        return $section === null ? null : SystemConversion::fromArray($system, $section);
    }

    /**
     * Systémy, jejichž pošta jde přes router.
     *
     * @return list<string>
     */
    public function withMail(): array
    {
        return array_values(array_filter($this->ids(), fn (string $id): bool => $this->mailOf($id) !== null));
    }

    /**
     * Nabídka pro select formuláře: klíč → popisek.
     *
     * @return list<array{value: string, label: string}>
     */
    public function options(): array
    {
        return array_map(fn (string $id): array => ['value' => $id, 'label' => $this->name($id)], $this->ids());
    }
}
