<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport\Ssh;

use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Transport\TransportFailed;

/**
 * Odpověď brány na `hello` (#185 D52, `docs/raw-layer.md` kap. 12.2):
 * verze protokolu, brány a baličů, jméno klienta podle brány a zdroje,
 * které má tento klient povolené.
 */
final readonly class GatewayHello
{
    /**
     * @param array<string, string|null> $packers databázový stroj → verze baliče (`null` = chybí)
     * @param array<string, array{code: string, name: ?string, synthetic: bool, hasAttachments: bool, hasConfig: bool}> $sources kód → zdroj
     *        (`hasConfig` = zdroj má kořen konfigurace; starší brána ho nehlásí = `false`)
     */
    public function __construct(
        public string $protocol,
        public string $gateway,
        public array $packers,
        public string $client,
        public array $sources,
    ) {
    }

    /** @throws TransportFailed odpověď není JSON očekávaného tvaru */
    public static function fromJson(string $json): self
    {
        $data = json_decode(trim($json), true);
        if (!is_array($data) || !is_string($data['protocol'] ?? null)) {
            throw new TransportFailed('the gateway answered hello with something that is not its JSON answer');
        }

        $packers = [];
        foreach (is_array($data['packers'] ?? null) ? $data['packers'] : [] as $engine => $version) {
            $packers[self::text((string) $engine)] = is_string($version) && self::text($version) !== '' ? self::text($version) : null;
        }

        $sources = [];
        foreach (is_array($data['sources'] ?? null) ? $data['sources'] : [] as $source) {
            if (!is_array($source) || !is_string($source['code'] ?? null)) {
                continue;
            }
            $name = $source['name'] ?? null;
            $code = self::text($source['code']);
            $sources[$code] = [
                'code' => $code,
                'name' => is_string($name) && self::text($name) !== '' ? self::text($name) : null,
                'synthetic' => ($source['synthetic'] ?? false) === true,
                'hasAttachments' => ($source['hasAttachments'] ?? false) === true,
                'hasConfig' => ($source['hasConfig'] ?? false) === true,
            ];
        }

        return new self(
            self::text($data['protocol']),
            is_string($data['gateway'] ?? null) ? self::text($data['gateway']) : '?',
            $packers,
            is_string($data['client'] ?? null) ? self::text($data['client']) : '?',
            $sources,
        );
    }

    /** Text cizího serveru jde na terminál — bez řídicích znaků, nejvýš 200 znaků. */
    private static function text(string $value): string
    {
        return mb_substr(trim((string) preg_replace('/\p{Cc}/u', '', mb_scrub($value, 'UTF-8'))), 0, 200);
    }

    public function speaksProtocol(): bool
    {
        return $this->protocol === GatewayClient::PROTOCOL;
    }

    /** @return array{code: string, name: ?string, synthetic: bool, hasAttachments: bool, hasConfig: bool}|null zdroj povolený tomuto klientovi */
    public function source(SourceCode $code): ?array
    {
        return $this->sources[$code->code()] ?? null;
    }
}
