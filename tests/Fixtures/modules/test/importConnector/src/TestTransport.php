<?php

declare(strict_types=1);

namespace Shipard\Module\Test\ImportConnector;

use Shipard\Module\Imports\Core\Transport\FetchContext;
use Shipard\Module\Imports\Core\Transport\FetchedPackage;
use Shipard\Module\Imports\Core\Transport\FetchProgress;
use Shipard\Module\Imports\Core\Transport\ImportTransport;
use Shipard\Module\Imports\Core\Transport\TransportCheck;
use Shipard\Module\Imports\Core\Transport\TransportFailed;

/**
 * Fixture: druh přenosu `testTransport` (#185 D50) — jen pro testy registru
 * a párování. Nabídka musí nést parametr `label`, nastavení jen `remote`
 * z malých písmen. Nic nestahuje.
 */
final class TestTransport implements ImportTransport
{
    public const TYPE = 'testTransport';

    public function checkOffer(array $params): array
    {
        return is_string($params['label'] ?? null) ? [] : ["parameter 'label' is missing"];
    }

    public function checkSettings(array $settings): array
    {
        $problems = [];
        if (preg_match('/^[a-z]+$/', (string) ($settings['remote'] ?? '')) !== 1) {
            $problems[] = "setting 'remote' must be lower-case letters";
        }
        foreach (array_diff(array_keys($settings), ['remote']) as $unknown) {
            $problems[] = "unknown setting '{$unknown}'";
        }
        return $problems;
    }

    public function check(FetchContext $context): TransportCheck
    {
        return new TransportCheck(info: ['test transport of ' . $context->source]);
    }

    public function fetchPackage(FetchContext $context, string $targetDir, FetchProgress $progress): FetchedPackage
    {
        throw new TransportFailed('The test transport does not fetch anything.');
    }

    public function cleanupPackage(FetchContext $context, FetchedPackage $package): void
    {
    }

    public function syncAttachments(FetchContext $context, string $attDir, FetchProgress $progress): void
    {
        throw new TransportFailed('The test transport does not fetch anything.');
    }
}
