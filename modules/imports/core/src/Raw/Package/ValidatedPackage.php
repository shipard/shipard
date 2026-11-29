<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw\Package;

/** Balík, který prošel {@see PackageValidator} — manifest a cesty k souborům. */
final readonly class ValidatedPackage
{
    public function __construct(
        public string $dir,
        public PackageManifest $manifest,
        public string $dumpPath,
        public ?string $attachmentListPath,
    ) {
    }
}
