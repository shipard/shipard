<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\Conversion;

use Shipard\Core\Server\ConversionRequest;

/**
 * Sekce `conversion` systému v číselníku `hosting.legacy.systems` (#191
 * D35, D36): čím se zdroje dat systému převádějí.
 *
 *   {"connectorModule": "<id modulu konektoru>", "transport": "<druh přenosu>",
 *    "remoteSetting": "<klíč nastavení přenosu se jménem zdrojového serveru>",
 *    "gateway": {…}}
 *
 * Nepovinná `gateway` ({@see SystemGateway}, #191 D41) nese údaje brány
 * zdrojového systému pro příkazy propojení; systém bez ní příkazy nemá.
 *
 * Druh zdroje převodu je klíč systému (D16 — klíče systémů jsou id
 * konektorů). Požadavek na nový zdroj dat nese ze sekce jen modul konektoru:
 * moduly, na kterých konektor závisí, zapne zdroj dat s ním.
 */
final readonly class SystemConversion
{
    private const array KEYS = ['connectorModule', 'transport', 'remoteSetting', 'gateway'];

    private function __construct(
        public string $connectorModule,
        public string $transport,
        public string $remoteSetting,
        public ?SystemGateway $gateway = null,
    ) {
    }

    /**
     * @throws \UnexpectedValueException sekce mimo tvar
     */
    public static function fromArray(string $system, mixed $data): self
    {
        $fail = static fn (string $problem): \UnexpectedValueException => new \UnexpectedValueException(
            "Legacy system '{$system}': conversion {$problem}",
        );
        if (!is_array($data) || array_is_list($data)) {
            throw $fail('must be an object');
        }
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                throw $fail("has an unknown key '{$key}'");
            }
        }
        // Druh zdroje převodu = klíč systému.
        if (preg_match(ConversionRequest::KIND_PATTERN, $system) !== 1) {
            throw $fail('needs a system key usable as an import source kind');
        }
        $module = $data['connectorModule'] ?? null;
        if (!is_string($module) || preg_match(ConversionRequest::MODULE_PATTERN, $module) !== 1) {
            throw $fail('connectorModule must be a module id');
        }
        $transport = $data['transport'] ?? null;
        if (!is_string($transport) || preg_match(ConversionRequest::KIND_PATTERN, $transport) !== 1) {
            throw $fail('transport must be a transport id');
        }
        $setting = $data['remoteSetting'] ?? null;
        if (!is_string($setting) || preg_match(ConversionRequest::SETTING_KEY_PATTERN, $setting) !== 1) {
            throw $fail('remoteSetting must be a setting key');
        }
        $gateway = array_key_exists('gateway', $data) ? SystemGateway::fromArray($system, $data['gateway']) : null;
        return new self($module, $transport, $setting, $gateway);
    }

    /**
     * Sekce `conversion` požadavku na nový zdroj dat pro starý zdroj dat
     * systému.
     *
     * @return array{source: string, transport: string, settings: array<string, string>, modules: list<string>}
     */
    public function requestFor(string $system, string $sourceId, string $sourceServer): array
    {
        return [
            'source' => $system . '-' . $sourceId,
            'transport' => $this->transport,
            'settings' => [$this->remoteSetting => $sourceServer],
            'modules' => [$this->connectorModule],
        ];
    }
}
