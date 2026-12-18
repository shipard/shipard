<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Server\ConversionRequest;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Hosting\Legacy\LegacySystems;

class LegacySystemsTest extends TestCase
{
    private const string FILE = __DIR__ . '/../../../../../modules/hosting/legacy/config/systems.jsonc';

    public function testRepoCatalogHasOldShipardWithMail(): void
    {
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnMap([
            [LegacySystems::CFG_ITEM, ConfigLocalizer::localize(JsoncParser::parseFile(self::FILE), 'cs')],
        ]);
        $systems = LegacySystems::fromConfig($config);

        $this->assertSame(['oldShipard'], $systems->ids());
        $this->assertTrue($systems->has('oldShipard'));
        $this->assertFalse($systems->has('shpd'));
        $this->assertSame('Starý Shipard', $systems->name('oldShipard'));
        $this->assertSame('legacy', $systems->mailOf('oldShipard'));
        $this->assertSame(['oldShipard'], $systems->withMail());
        $this->assertSame([['value' => 'oldShipard', 'label' => 'Starý Shipard']], $systems->options());

        // Sekce převodu (#191 D35, D36): druh zdroje převodu je klíč systému.
        $conversion = $systems->conversionOf('oldShipard');
        $this->assertNotNull($conversion);
        $this->assertSame('sshGateway', $conversion->transport);
        $this->assertSame('remote', $conversion->remoteSetting);
        $request = $conversion->requestFor('oldShipard', '12345678901234', 'old-1.example.test');
        $this->assertSame('oldShipard-12345678901234', $request['source']);
        $this->assertSame(['remote' => 'old-1.example.test'], $request['settings']);
        $this->assertSame([$conversion->connectorModule], $request['modules']);
        // Sekce požadavku projde tvarem, který hlídá jádro.
        $this->assertSame($request, ConversionRequest::fromArray($request)->toArray());

        // Brána starého Shipardu (#191 D41) — cesty podle README brány v jeho repu.
        $gateway = $conversion->gateway;
        $this->assertNotNull($gateway);
        $this->assertSame('shpd', $gateway->user);
        $this->assertSame(22, $gateway->port);
        $this->assertSame('/usr/lib/shipard/tools/raw-export/shpd-raw-export.py', $gateway->script);
        $this->assertSame(
            '/usr/lib/shipard/tools/raw-export/oldshipard-register.py register 12345678901234',
            $gateway->registerFor('12345678901234'),
        );
    }

    public function testWithoutConfigNothingExists(): void
    {
        $systems = LegacySystems::fromConfig(null);
        $this->assertSame([], $systems->ids());
        $this->assertFalse($systems->has('oldShipard'));
        $this->assertNull($systems->mailOf('oldShipard'));
        $this->assertSame('oldShipard', $systems->name('oldShipard'));
    }

    public function testSystemWithoutMailAndUnknownMailValue(): void
    {
        $systems = LegacySystems::of([
            'archive' => ['name' => 'Archive'],
            'other' => ['name' => 'Other', 'mail' => 'something'],
            'old' => ['name' => 'Old', 'mail' => 'legacy'],
        ]);
        $this->assertNull($systems->mailOf('archive'));
        $this->assertNull($systems->mailOf('other'), 'jiný cíl než legacy není podporovaný');
        $this->assertSame(['old'], $systems->withMail());
    }

    public function testSystemWithoutConversionSection(): void
    {
        $systems = LegacySystems::of(['archive' => ['name' => 'Archive', 'mail' => 'legacy']]);

        $this->assertNull($systems->conversionOf('archive'));
        $this->assertNull($systems->conversionOf('unknown'));
        $this->assertNull(LegacySystems::fromConfig(null)->conversionOf('oldShipard'));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidConversionSections(): iterable
    {
        $valid = ['connectorModule' => 'imports.testSystem', 'transport' => 'testTransport', 'remoteSetting' => 'remote'];

        yield 'not an object' => ['old', 'imports.testSystem'];
        yield 'a list' => ['old', ['imports.testSystem']];
        yield 'unknown key' => ['old', $valid + ['cron' => true]];
        yield 'module missing' => ['old', array_diff_key($valid, ['connectorModule' => 1])];
        yield 'module without dot' => ['old', ['connectorModule' => 'imports'] + $valid];
        yield 'transport with dash' => ['old', ['transport' => 'ssh-gateway'] + $valid];
        yield 'setting key uppercase' => ['old', ['remoteSetting' => 'Remote'] + $valid];
        yield 'setting key missing' => ['old', array_diff_key($valid, ['remoteSetting' => 1])];
        // Klíč systému je druh zdroje převodu — musí mít jeho tvar.
        yield 'system key not a source kind' => ['old-system', $valid];
    }

    #[DataProvider('invalidConversionSections')]
    public function testInvalidConversionSectionIsAnErrorOfTheCatalog(string $system, mixed $section): void
    {
        $systems = LegacySystems::of([$system => ['name' => 'Old', 'conversion' => $section]]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage("Legacy system '{$system}'");
        $systems->conversionOf($system);
    }
}
