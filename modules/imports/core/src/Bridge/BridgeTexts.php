<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Bridge;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Imports\Core\Texts;

/**
 * Texty převodního můstku účtů (#185 D43) v jazyce požadavku: klíče
 * `bridge.*` katalogu `imports.core.texts`, názvy stavů a druhů návrhu
 * z jejich cfgItemů a částky do zpráv. Bez zkompilované konfigurace anglicky
 * a kódy stavů.
 */
final class BridgeTexts
{
    private const string STATES = 'imports.core.entryStates';
    private const string PROPOSERS = 'imports.core.entryProposers';

    public function __construct(
        private readonly ?ConfigRuntime $config = null,
        private readonly string $language = 'en',
    ) {
    }

    /** @param array<string, scalar> $params */
    public function t(string $key, string $fallback, array $params = []): string
    {
        return Texts::t($this->config, $key, $fallback, $params);
    }

    /** Název stavu položky mapy (schváleno / navrženo / nezmapováno). */
    public function state(string $state): string
    {
        return $this->enumName(self::STATES, $state);
    }

    /** Druh návrhu (stejný kód, nepoužito, založit, AI, uživatel); bez návrhu prázdné. */
    public function proposer(?string $proposer): string
    {
        return $proposer === null || $proposer === '' ? '' : $this->enumName(self::PROPOSERS, $proposer);
    }

    /** Částka do textu zprávy — česky `1 234,50`, jinak `1,234.50`. */
    public function money(float $amount): string
    {
        return $this->language === 'cs'
            ? number_format($amount, 2, ',', "\u{a0}")
            : number_format($amount, 2, '.', ',');
    }

    private function enumName(string $cfgItem, string $value): string
    {
        $defs = $this->config?->cfgItem($cfgItem);
        $name = is_array($defs) ? ($defs[$value]['name'] ?? null) : null;
        return is_string($name) && $name !== '' ? $name : $value;
    }
}
