<?php

declare(strict_types=1);

namespace Shipard\Core\Server;

/**
 * Sekce `conversion` požadavku na zdroj dat (#191 D36, docs/hosting.md
 * §5.2, §5.3d): zdroj dat vzniká v režimu převodu, se zapnutými moduly
 * a spárovaným zdrojem převodu.
 *
 *   {
 *     "source": "<druh>-<id ve zdrojovém systému>",
 *     "transport": "<druh přenosu>",
 *     "settings": {"<klíč>": "<hodnota>"},
 *     "modules": ["<id modulu>", …]
 *   }
 *
 * **Jediné místo tvaru sekce** — čte ho hosting (dokument požadavku, fronta)
 * i agent `hosting-sync`. Sekce je obecná: jádro ji ověří tvarem a předá,
 * nevykládá ji. Co klíče nastavení znamenají a jestli zdroj dat moduly smí
 * zapnout, ví až server, na kterém zdroj dat vzniká.
 *
 * Hodnoty jdou do argv podprocesů agenta, proto každý vzor končí `\z`
 * a hodnota nastavení nesmí nést řídicí znak.
 */
final readonly class ConversionRequest
{
    /** Schopnost agenta, kterou hlásí při stahování fronty (`?capabilities=`). */
    public const string CAPABILITY = 'conversion';

    /** Druh zdroje převodu a id druhu přenosu. */
    public const string KIND_PATTERN = '/^[a-z][A-Za-z0-9]{1,30}\z/';

    /** Id zdroje ve zdrojovém systému. */
    public const string ID_PATTERN = '/^[A-Za-z0-9-]{1,40}\z/';

    public const string SETTING_KEY_PATTERN = '/^[a-z][A-Za-z0-9]{0,30}\z/';

    /** Id modulu — tvar `ModuleDefinition::ID_PATTERN` s pevným koncem. */
    public const string MODULE_PATTERN = '/^[a-z][a-z0-9]*\.[a-z][a-zA-Z0-9]*\z/';

    public const int SETTINGS_MAX = 10;
    public const int SETTING_VALUE_MAX = 200;
    public const int MODULES_MAX = 5;

    private const array KEYS = ['source', 'transport', 'settings', 'modules'];

    /**
     * @param array<string, string> $settings
     * @param list<string> $modules v pořadí zapínání
     */
    private function __construct(
        public string $source,
        public string $transport,
        public array $settings,
        public array $modules,
    ) {
    }

    /**
     * @throws ConversionRequestException s cestou nálezu (`conversion.settings.remote`)
     */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new ConversionRequestException('conversion', 'must be an object');
        }
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                throw new ConversionRequestException('conversion.' . $key, 'is not a known key');
            }
        }

        $source = $data['source'] ?? null;
        if (!is_string($source) || !self::isSourceCode($source)) {
            throw new ConversionRequestException('conversion.source', 'must be a source code <kind>-<id>');
        }

        $transport = $data['transport'] ?? null;
        if (!is_string($transport) || preg_match(self::KIND_PATTERN, $transport) !== 1) {
            throw new ConversionRequestException('conversion.transport', 'must be a transport type identifier');
        }

        $settings = $data['settings'] ?? [];
        if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            throw new ConversionRequestException('conversion.settings', 'must be an object of texts');
        }
        if (count($settings) > self::SETTINGS_MAX) {
            throw new ConversionRequestException('conversion.settings', 'holds at most ' . self::SETTINGS_MAX . ' items');
        }
        $checkedSettings = [];
        foreach ($settings as $name => $value) {
            $name = (string) $name;
            if (preg_match(self::SETTING_KEY_PATTERN, $name) !== 1) {
                throw new ConversionRequestException('conversion.settings.' . $name, 'is not a valid setting name');
            }
            if (!is_string($value) || $value === '' || mb_strlen($value) > self::SETTING_VALUE_MAX
                || preg_match('/\p{Cc}/u', $value) !== 0
            ) {
                throw new ConversionRequestException(
                    'conversion.settings.' . $name,
                    'must be a non-empty single-line text of at most ' . self::SETTING_VALUE_MAX . ' characters',
                );
            }
            $checkedSettings[$name] = $value;
        }
        // Kanonický tvar: pořadí klíčů nastavení nic neznamená.
        ksort($checkedSettings);

        $modules = $data['modules'] ?? null;
        if (!is_array($modules) || !array_is_list($modules) || $modules === []) {
            throw new ConversionRequestException('conversion.modules', 'must be a non-empty list of module ids');
        }
        if (count($modules) > self::MODULES_MAX) {
            throw new ConversionRequestException('conversion.modules', 'holds at most ' . self::MODULES_MAX . ' modules');
        }
        $checkedModules = [];
        foreach ($modules as $index => $module) {
            if (!is_string($module) || preg_match(self::MODULE_PATTERN, $module) !== 1) {
                throw new ConversionRequestException('conversion.modules.' . $index, 'must be a module id');
            }
            if (in_array($module, $checkedModules, true)) {
                throw new ConversionRequestException('conversion.modules.' . $index, 'is listed twice');
            }
            $checkedModules[] = $module;
        }

        return new self($source, $transport, $checkedSettings, $checkedModules);
    }

    /**
     * Sekce z uložené hodnoty sloupce — pole, nebo JSON text.
     *
     * @throws ConversionRequestException
     */
    public static function fromStored(mixed $value): self
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (!is_array($decoded)) {
                throw new ConversionRequestException('conversion', 'is not valid JSON');
            }
            $value = $decoded;
        }
        return self::fromArray($value);
    }

    /** Kód zdroje převodu `<druh>-<id>` — dělí se na první pomlčce. */
    public static function isSourceCode(string $code): bool
    {
        $dash = strpos($code, '-');
        return $dash !== false
            && preg_match(self::KIND_PATTERN, substr($code, 0, $dash)) === 1
            && preg_match(self::ID_PATTERN, substr($code, $dash + 1)) === 1;
    }

    /**
     * Kanonický tvar — pevné pořadí klíčů, nastavení seřazené podle klíče.
     *
     * @return array{source: string, transport: string, settings: array<string, string>, modules: list<string>}
     */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'transport' => $this->transport,
            'settings' => $this->settings,
            'modules' => $this->modules,
        ];
    }

    /** Kanonický JSON pro sloupec — prázdné nastavení je `{}`, ne `[]`. */
    public function toJson(): string
    {
        $data = $this->toArray();
        if ($data['settings'] === []) {
            $data['settings'] = new \stdClass();
        }
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function equals(self $other): bool
    {
        return $this->source === $other->source
            && $this->transport === $other->transport
            && $this->settings === $other->settings
            && $this->modules === $other->modules;
    }
}
