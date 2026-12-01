<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * Výklad sekce `importSources` v `main.json` zdroje dat (#185 D54, task
 * U3): kód zdroje převodu → druh přenosu a jeho nastavení.
 *
 * ```json
 * "importSources": {
 *     "oldShipard-11111111111111": { "transport": "sshGateway", "remote": "old-1" }
 * }
 * ```
 *
 * Jádro sekci jen podá (`DataSourceConfig::section()`), tvar zná jen tato
 * třída. Neplatná položka je **problém té položky** — ostatní položky
 * platí dál a načtení konfigurace kvůli ní nespadne. Zapisuje jen
 * `shpd-ds raw-source` přes `MainConfigFile::patch()` a čisté transformace
 * {@see withPairing()} / {@see withoutPairing()}.
 *
 * Tady se kontroluje jen tvar. Jestli druh přenosu existuje, nabízí ho
 * konektor a nastavení mu vyhovuje, říká {@see PairingResolver}.
 */
final readonly class ImportSourceSettings
{
    public const SECTION = 'importSources';
    public const TRANSPORT_KEY = 'transport';

    private const TRANSPORT_PATTERN = '/^[a-z][a-zA-Z0-9]*\z/';
    private const SETTING_KEY_PATTERN = '/^[a-z][a-zA-Z0-9]*\z/';
    private const SETTING_MAX_LENGTH = 500;

    /**
     * @param array<string, ImportSourcePairing> $pairings kód zdroje → párování
     * @param array<string, list<string>> $problems klíč položky → co je na ní špatně
     *        (klíč `''` = sekce jako celek)
     */
    private function __construct(
        private array $pairings,
        private array $problems,
    ) {
    }

    public static function fromConfig(DataSourceConfig $config): self
    {
        return self::fromSection($config->section(self::SECTION));
    }

    /** @param mixed $section hodnota klíče `importSources`; `null` = chybí */
    public static function fromSection(mixed $section): self
    {
        if ($section === null || $section === []) {
            return new self([], []);
        }
        if (!is_array($section) || array_is_list($section)) {
            return new self([], ['' => ['importSources must be an object: source code → {transport, …settings}']]);
        }

        $pairings = [];
        $problems = [];
        foreach ($section as $key => $entry) {
            $key = (string) $key;
            $found = [];
            $code = null;
            try {
                $code = SourceCode::parse($key);
            } catch (\InvalidArgumentException $e) {
                $found[] = $e->getMessage();
            }

            $transport = null;
            $settings = [];
            if (!is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                $found[] = 'the pairing must be an object {transport, …settings}';
            } else {
                $transport = $entry[self::TRANSPORT_KEY] ?? null;
                if (!is_string($transport) || preg_match(self::TRANSPORT_PATTERN, $transport) !== 1) {
                    $found[] = "'transport' must name a transport type";
                    $transport = null;
                }
                unset($entry[self::TRANSPORT_KEY]);
                foreach ($entry as $name => $value) {
                    $problem = self::settingProblem((string) $name, $value);
                    if ($problem !== null) {
                        $found[] = $problem;
                    } else {
                        $settings[(string) $name] = $value;
                    }
                }
            }

            if ($found !== [] || $code === null || $transport === null) {
                $problems[$key] = $found;
                continue;
            }
            $pairings[$code->code()] = new ImportSourcePairing($code, $transport, $settings);
        }
        return new self($pairings, $problems);
    }

    public function get(SourceCode $code): ?ImportSourcePairing
    {
        return $this->pairings[$code->code()] ?? null;
    }

    /** @return array<string, ImportSourcePairing> kód zdroje → párování, jen platné položky */
    public function all(): array
    {
        return $this->pairings;
    }

    /** @return array<string, list<string>> klíč položky → problémy; `''` = sekce jako celek */
    public function problems(): array
    {
        return $this->problems;
    }

    /** @return list<string> problémy položky zdroje; prázdné = položka je platná nebo chybí */
    public function problemsOf(SourceCode $code): array
    {
        return $this->problems[$code->code()] ?? [];
    }

    /**
     * Co je špatně na jednom nastavení; `null` = v pořádku. Hodnota je
     * vždy jednořádkový text — nastavení přichází z příkazové řádky a jde
     * do argumentů podprocesů.
     */
    public static function settingProblem(string $name, mixed $value): ?string
    {
        if ($name === self::TRANSPORT_KEY || preg_match(self::SETTING_KEY_PATTERN, $name) !== 1) {
            return "setting '{$name}' is not a valid setting name";
        }
        if (!is_string($value) || $value === '' || mb_strlen($value) > self::SETTING_MAX_LENGTH
            || preg_match('/\p{Cc}/u', $value) !== 0
        ) {
            return "setting '{$name}' must be a non-empty single-line text";
        }
        return null;
    }

    // ── Čisté transformace main.json ───────────────────────────────────────

    /**
     * Zapíše párování zdroje (nové, nebo přepíše dosavadní). Ostatní
     * položky sekce i ostatní klíče konfigurace zůstávají.
     *
     * @param array<string, mixed> $config celý dekódovaný main.json
     * @param array<string, string> $settings
     * @return array<string, mixed>
     * @throws \InvalidArgumentException neplatný druh přenosu nebo nastavení
     */
    public static function withPairing(array $config, SourceCode $code, string $transport, array $settings): array
    {
        if (preg_match(self::TRANSPORT_PATTERN, $transport) !== 1) {
            throw new \InvalidArgumentException("Transport type '{$transport}' must be an identifier");
        }
        foreach ($settings as $name => $value) {
            $problem = self::settingProblem((string) $name, $value);
            if ($problem !== null) {
                throw new \InvalidArgumentException($problem);
            }
        }
        $section = self::sectionOf($config);
        $section[$code->code()] = [self::TRANSPORT_KEY => $transport] + $settings;
        $config[self::SECTION] = $section;
        return $config;
    }

    /**
     * Odebere párování zdroje; prázdná sekce zmizí.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function withoutPairing(array $config, SourceCode $code): array
    {
        $section = self::sectionOf($config);
        unset($section[$code->code()]);
        if ($section === []) {
            unset($config[self::SECTION]);
        } else {
            $config[self::SECTION] = $section;
        }
        return $config;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     * @throws \InvalidArgumentException sekce existuje a není objekt — zápis by ji přepsal
     */
    private static function sectionOf(array $config): array
    {
        $section = $config[self::SECTION] ?? [];
        if (!is_array($section) || ($section !== [] && array_is_list($section))) {
            throw new \InvalidArgumentException(
                'config/main.json: importSources is not an object — fix it by hand before changing a pairing',
            );
        }
        return $section;
    }
}
