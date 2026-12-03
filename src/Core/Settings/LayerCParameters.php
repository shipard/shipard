<?php

declare(strict_types=1);

namespace Shipard\Core\Settings;

/**
 * Parametry vrstvy C (docs/ds-setup.md §5.2, D2) — jediné místo pravdy.
 *
 * Sdílí ho `[TODO]` výpis nerozhodnutých parametrů v ds-upgrade, whitelist
 * a validace hodnot v `ds-setting` a (Fáze 3) setup checky. Sada klíčů je
 * po ds-setup Tasku 04 kompletní — případné další parametry vrstvy C patří
 * sem, nikam jinam.
 *
 * Absence klíče v core_system_settings = nerozhodnuto; provisionery pak
 * neseedují (D6). Žádný fallback na main.json (D9).
 *
 * `economy.vatAgenda` je PŘEDVOLBA („vede agendu DPH" — řídí výchozí
 * vat_mode nových dokladů a viditelnost agendy DPH v navigaci), NE zdroj
 * pravdy o plátcovství. Tou jsou (ne)existující Registrace DPH pro dané
 * datum (D5); renderování existujících dokladů řídí jejich vlastní
 * vat_mode (D10).
 */
final class LayerCParameters
{
    /**
     * klíč => [
     *   module:  modul, který parametr čte — [TODO] výpis se gate-uje na
     *            jeho aktivitu (DS bez ekonomiky nemá hlásit osnovu),
     *   example: ukázková hodnota do [TODO] výpisu,
     * ]
     */
    public const SPECS = [
        // Druh osnovy a doplňování výchozí osnovy jsou dva parametry
        // (#185 D90) — čtení a převod starých hodnot drží AccountChartParameters.
        AccountChartParameters::KIND => [
            'module'  => 'economy.accounting',
            'example' => 'default',
        ],
        AccountChartParameters::SEED => [
            'module'  => 'economy.accounting',
            'example' => 'true',
        ],
        'economy.fiscalYearStartMonth' => [
            'module'  => 'economy.codebooks',
            'example' => '1',
        ],
        'economy.vatAgenda' => [
            'module'  => 'economy.codebooks',
            'example' => 'true',
        ],
        // Změna na běžícím DS mění jen NOVÉ záznamy — existující doklady
        // a fiskální roky mají měnu uloženou a nikdo je nepřepočítává.
        'economy.homeCurrency' => [
            'module'  => 'economy.codebooks',
            'example' => 'czk',
        ],
        // Řada účetních dokladů (cmnbkp) pro zaúčtování přiznání DPH (#55
        // F4b). Bez ní se použije jediná aktivní řada typu; při více řadách
        // je parametr povinný — žádný tichý výběr první.
        'economy.vat.filingAccountingSeries' => [
            'module'   => 'economy.vat',
            'example'  => '7',
            // Volitelný: nepatří do průvodce nastavením ani do [TODO] výpisu
            // ds-upgrade — DS s jedinou řadou ho nepotřebuje vůbec.
            'optional' => true,
        ],
    ];

    /** @return list<string> Všechny klíče (whitelist `ds-setting set`). */
    public static function keys(): array
    {
        return array_keys(self::SPECS);
    }

    /** @return list<string> Klíče, o kterých má DS rozhodnout — průvodce nastavením, [TODO] v ds-upgrade. */
    public static function setupKeys(): array
    {
        return array_values(array_filter(self::keys(), static fn (string $key): bool => !self::isOptional($key)));
    }

    public static function isOptional(string $key): bool
    {
        return (bool) (self::SPECS[$key]['optional'] ?? false);
    }

    /**
     * Zvaliduje syrovou CLI hodnotu parametru vrstvy C a vrátí hodnotu
     * k uložení (správného typu). Neznámé klíče sem nepatří — volající
     * je má odfiltrovat whitelistem.
     *
     * @throws \InvalidArgumentException s výčtem povolených hodnot
     */
    public static function validate(string $key, string $raw): string|int|bool
    {
        switch ($key) {
            case AccountChartParameters::KIND:
                $allowed = AccountChartParameters::KINDS;
                if ($raw === AccountChartParameters::LEGACY_NONE) {
                    // Hodnota z doby před rozdělením (#185 D90) — hláška
                    // říká, kam se vlastní osnova přestěhovala.
                    throw new \InvalidArgumentException(
                        'Vlastní osnova se nastavuje parametrem Doplňovat výchozí osnovu = Ne ('
                        . AccountChartParameters::SEED . " false). Povolené hodnoty {$key}: "
                        . implode(', ', $allowed),
                    );
                }
                if (!in_array($raw, $allowed, true)) {
                    throw new \InvalidArgumentException(
                        "Invalid value '{$raw}' for {$key}. Allowed: " . implode(', ', $allowed),
                    );
                }
                return $raw;

            case AccountChartParameters::SEED:
                return self::boolean($key, $raw);

            case 'economy.fiscalYearStartMonth':
                if (!ctype_digit($raw) || (int) $raw < 1 || (int) $raw > 12) {
                    throw new \InvalidArgumentException(
                        "Invalid value '{$raw}' for {$key}. Allowed: integer 1-12 (1 = January)",
                    );
                }
                return (int) $raw;

            case 'economy.vatAgenda':
                return self::boolean($key, $raw);

            case 'economy.homeCurrency':
                // Jen tvar (ISO 4217 lower-case) — ds-setting běží před
                // kompilací configu, world číselník tu není k dispozici.
                if (!preg_match('/^[a-z]{3}$/', $raw)) {
                    throw new \InvalidArgumentException(
                        "Invalid value '{$raw}' for {$key}. Allowed: three-letter lower-case ISO 4217 code (e.g. czk)",
                    );
                }
                return $raw;

            case 'economy.vat.filingAccountingSeries':
                if (!ctype_digit($raw) || (int) $raw < 1) {
                    throw new \InvalidArgumentException(
                        "Invalid value '{$raw}' for {$key}. Allowed: positive integer (id of a cmnbkp number series)",
                    );
                }
                return (int) $raw;
        }

        throw new \InvalidArgumentException("Unknown layer C parameter: {$key}");
    }

    /** Boolean parametr: `true` / `false` / `1` / `0`. */
    private static function boolean(string $key, string $raw): bool
    {
        if (in_array($raw, ['true', '1'], true)) {
            return true;
        }
        if (in_array($raw, ['false', '0'], true)) {
            return false;
        }
        throw new \InvalidArgumentException(
            "Invalid value '{$raw}' for {$key}. Allowed: true, false",
        );
    }
}
