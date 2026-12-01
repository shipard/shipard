<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Transport;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\TransportOffer;
use Shipard\Module\Imports\Core\Connector\TransportOffering;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Transport\ImportSourceSettings;
use Shipard\Module\Imports\Core\Transport\ImportTransports;
use Shipard\Module\Imports\Core\Transport\PairingResolver;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\TestTransport;

/**
 * Ověření párování proti konektoru a registru přenosů (#185 D51, D54):
 * zdroj dat si vybírá jen z nabídky konektoru a nastavení posuzuje přenos.
 */
class PairingResolverTest extends TestCase
{
    protected function setUp(): void
    {
        $root = dirname(__DIR__, 6);
        ModuleClassLoader::register(new ModulePathResolver([$root . '/modules', $root . '/tests/Fixtures/modules']));
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 6) . '/modules']));
    }

    /** Konektor bez nabídky přenosů — jen ruční načtení. */
    private static function manualConnector(): ImportConnector
    {
        return new class implements ImportConnector {
            public function fiscalYears(RawSnapshotReader $raw): array
            {
                return [];
            }

            public function maps(): array
            {
                return [];
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                return [];
            }
        };
    }

    /** @param list<TransportOffer> $offers */
    private static function offeringConnector(array $offers): ImportConnector
    {
        return new class ($offers) implements ImportConnector, TransportOffering {
            /** @param list<TransportOffer> $offers */
            public function __construct(private readonly array $offers)
            {
            }

            public function fiscalYears(RawSnapshotReader $raw): array
            {
                return [];
            }

            public function maps(): array
            {
                return [];
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                return [];
            }

            public function transports(): array
            {
                return $this->offers;
            }
        };
    }

    private function resolver(): PairingResolver
    {
        return new PairingResolver(
            new ImportConnectors([
                'testSystem' => new TestSystemConnector(),
                'manualOnly' => self::manualConnector(),
                'badOffer' => self::offeringConnector([new TransportOffer(TestTransport::TYPE, [])]),
            ]),
            new ImportTransports([TestTransport::TYPE => new TestTransport()]),
        );
    }

    public function testOfferedAndRegisteredTransportWithValidSettingsIsUsable(): void
    {
        $code = SourceCode::parse('testSystem-1');
        $resolved = $this->resolver()->check($code, TestTransport::TYPE, ['remote' => 'old']);

        $this->assertSame([], $resolved->problems);
        $this->assertTrue($resolved->usable());
        $this->assertInstanceOf(TestTransport::class, $resolved->transport);
        $this->assertSame(['label' => 'test'], $resolved->offer?->params);
        $this->assertSame(TestTransport::TYPE, $resolved->transportType);
        $this->assertSame(['remote' => 'old'], $resolved->settings);
    }

    public function testConnectorOffersAreListedPerKind(): void
    {
        $resolver = $this->resolver();
        $this->assertSame(['sshGateway', TestTransport::TYPE], $resolver->offeredTypes('testSystem'));
        $this->assertSame([], $resolver->offeredTypes('manualOnly'));
        $this->assertNull($resolver->offeredTypes('unknownKind'));
    }

    public function testEveryReasonIsReported(): void
    {
        $resolver = $this->resolver();
        foreach ([
            // Druh zdroje bez konektoru.
            ['unknownKind-1', TestTransport::TYPE, ['remote' => 'old'], ["source kind 'unknownKind' has no connector"]],
            // Konektor bez nabídky — jen ruční načtení.
            ['manualOnly-1', TestTransport::TYPE, ['remote' => 'old'], ["does not offer the transport 'testTransport' — it offers no transport"]],
            // Přenos v nabídce je, ale ve zdroji dat není registrovaný.
            ['testSystem-1', 'sshGateway', [], ["transport 'sshGateway' is not registered in this data source — registered: testTransport"]],
            // Přenos, který konektor nenabízí ani není registrovaný.
            ['testSystem-1', 'upload', [], ["does not offer the transport 'upload' — it offers: sshGateway, testTransport", "transport 'upload' is not registered"]],
            // Nastavení posuzuje přenos.
            ['testSystem-1', TestTransport::TYPE, ['remote' => 'OLD', 'extra' => 'x'], ["setting 'remote' must be lower-case letters", "unknown setting 'extra'"]],
            // Parametry nabídky konektoru posuzuje přenos také.
            ['badOffer-1', TestTransport::TYPE, ['remote' => 'old'], ["offer of the connector for 'testTransport': parameter 'label' is missing"]],
        ] as [$code, $transport, $settings, $expected]) {
            $resolved = $resolver->check(SourceCode::parse($code), $transport, $settings);
            $this->assertFalse($resolved->usable(), $code);
            $this->assertCount(count($expected), $resolved->problems, implode(' | ', $resolved->problems));
            foreach ($expected as $index => $message) {
                $this->assertStringContainsString($message, $resolved->problems[$index]);
            }
        }
    }

    public function testResolveReadsThePairingOfTheDataSource(): void
    {
        $resolver = $this->resolver();
        $settings = ImportSourceSettings::fromSection([
            'testSystem-1' => ['transport' => TestTransport::TYPE, 'remote' => 'old'],
            'testSystem-2' => ['transport' => 'upload'],
            'testSystem-3' => ['remote' => 'old'],
        ]);

        $this->assertTrue($resolver->resolve(SourceCode::parse('testSystem-1'), $settings)?->usable());
        $this->assertNull($resolver->resolve(SourceCode::parse('testSystem-9'), $settings), 'zdroj bez párování');

        $unknown = $resolver->resolve(SourceCode::parse('testSystem-2'), $settings);
        $this->assertFalse($unknown?->usable());
        $this->assertSame('upload', $unknown?->transportType);

        // Položka neplatného tvaru se vrací se svým problémem, ne jako „nespárováno“.
        $invalid = $resolver->resolve(SourceCode::parse('testSystem-3'), $settings);
        $this->assertNotNull($invalid);
        $this->assertNull($invalid->transportType);
        $this->assertSame(["importSources in config/main.json: 'transport' must name a transport type"], $invalid->problems);
    }

    public function testUnusablePairingHasNoContext(): void
    {
        $resolved = $this->resolver()->check(SourceCode::parse('testSystem-1'), 'upload', []);
        $this->expectException(\LogicException::class);
        $resolved->context(
            $this->createStub(\Shipard\Core\Config\DataSourceConfig::class),
            new \Shipard\Module\Imports\Core\Raw\RawPaths('/nonexistent'),
        );
    }
}
