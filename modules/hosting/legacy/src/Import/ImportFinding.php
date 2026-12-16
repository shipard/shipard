<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\Import;

/**
 * Nález importu starých zdrojů dat (#191 D22) — chyba nebo varování s cestou
 * do souboru (`dataSources.12.url`). Zpráva nenese hodnoty ze souboru kromě
 * `sourceId` a adresních klíčů — jména a e-maily správců do výpisu nejdou.
 */
final readonly class ImportFinding
{
    public const string WEB_ID_TO_ALIAS = 'webIdToAlias';

    public function __construct(
        public string $path,
        public string $code,
        public string $message,
    ) {
    }

    /** @return array{path: string, code: string, message: string} */
    public function toArray(): array
    {
        return ['path' => $this->path, 'code' => $this->code, 'message' => $this->message];
    }
}
