<?php

declare(strict_types=1);

namespace Shipard\Core\Settings;

/**
 * Jediná cesta zápisu parametrů vrstvy C mimo konzoli (#185 D73): průvodce
 * nastavením (`SetupController`) i převodník importu jdou tudy, takže
 * hodnota z převodu projde toutéž validací jako hodnota z Nastavení.
 *
 * Hodnoty validuje výhradně {@see LayerCParameters::validate()} — tady se
 * jen normalizuje typ z JSON na textovou podobu, kterou validace bere.
 * Provisionery zápis nespouští; to je věc volajícího.
 */
final class LayerCParameterWriter
{
    public const UNKNOWN_PARAMETER = 'UNKNOWN_PARAMETER';
    public const INVALID_TYPE = 'INVALID_TYPE';
    public const INVALID_VALUE = 'INVALID_VALUE';

    public function __construct(private readonly SettingsStore $settings)
    {
    }

    /**
     * Hodnota parametru ve tvaru k uložení.
     *
     * @throws \InvalidArgumentException neznámý klíč, neskalární nebo neplatná hodnota
     */
    public static function normalize(string $key, mixed $value): string|int|bool
    {
        if (!in_array($key, LayerCParameters::keys(), true)) {
            throw new \InvalidArgumentException("Unknown layer C parameter: {$key}");
        }
        if (!is_scalar($value)) {
            throw new \InvalidArgumentException('Value must be a scalar');
        }
        return LayerCParameters::validate($key, is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
    }

    /**
     * Zvaliduje celý payload před prvním zápisem — uloží se všechno, nebo
     * nic. `null` znamená smazání klíče, tedy návrat do nerozhodnutého stavu.
     *
     * @param array<array-key, mixed> $values klíč → hodnota z JSON
     * @return array{values: array<string, string|int|bool|null>, errors: list<array{field: string, code: string, message: string}>}
     */
    public static function check(array $values): array
    {
        $known = LayerCParameters::keys();
        $checked = [];
        $errors = [];
        foreach ($values as $key => $raw) {
            $key = (string) $key;
            if (!in_array($key, $known, true)) {
                $errors[] = ['field' => $key, 'code' => self::UNKNOWN_PARAMETER, 'message' => "Unknown layer C parameter: {$key}"];
                continue;
            }
            if ($raw === null) {
                $checked[$key] = null;
                continue;
            }
            if (!is_scalar($raw)) {
                $errors[] = ['field' => $key, 'code' => self::INVALID_TYPE, 'message' => 'Value must be a scalar or null'];
                continue;
            }
            try {
                $checked[$key] = self::normalize($key, $raw);
            } catch (\InvalidArgumentException $e) {
                $errors[] = ['field' => $key, 'code' => self::INVALID_VALUE, 'message' => $e->getMessage()];
            }
        }
        return ['values' => $checked, 'errors' => $errors];
    }

    /**
     * Zapíše zvalidované hodnoty ({@see check()}); `null` klíč smaže.
     *
     * @param array<string, string|int|bool|null> $values
     */
    public function write(array $values): void
    {
        foreach ($values as $key => $value) {
            $this->settings->set($key, $value);
        }
    }
}
