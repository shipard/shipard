<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw\Package;

/**
 * Balík, který prošel {@see PackageValidator} — manifest a cesty k souborům.
 * `configDir` je adresář `config/` balíku, když nese aspoň jeden
 * konfigurační soubor zdroje (D74), jinak `null`.
 */
final readonly class ValidatedPackage
{
    public function __construct(
        public string $dir,
        public PackageManifest $manifest,
        public string $dumpPath,
        public ?string $attachmentListPath,
        public ?string $configDir = null,
    ) {
    }
}
