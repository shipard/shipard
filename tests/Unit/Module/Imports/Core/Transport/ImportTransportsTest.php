<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Transport;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Imports\Core\Connector\TransportOffer;
use Shipard\Module\Imports\Core\Connector\TransportOffering;
use Shipard\Module\Imports\Core\Transport\ImportTransports;
use Shipard\Module\Test\ImportConnector\NotAConnector;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\TestTransport;

/**
 * Registr druhů přenosu (#185 D50, D51, task U1, U2): registrace z dalšího
 * kořene modulů přes `importTransports` → cfgItem → instance, chyby
 * deklarace a nabídka přenosů konektoru.
 */
class ImportTransportsTest extends TestCase
{
    private string $tmpDir;

    private static function root(): string
    {
        return dirname(__DIR__, 6);
    }

    private static function fixtureRoot(): string
    {
        return self::root() . '/tests/Fixtures/modules';
    }

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/shpd_test_' . uniqid();
        mkdir($this->tmpDir . '/config/configuration', 0755, true);
        ModuleClassLoader::register(new ModulePathResolver([self::root() . '/modules', self::fixtureRoot()]));
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([self::root() . '/modules']));
        exec('rm -rf ' . escapeshellarg($this->tmpDir));
    }

    /** @param list<ModuleDefinition> $modules */
    private function compiled(array $modules, ModulePathResolver $resolver): ConfigRuntime
    {
        ConfigCompiler::compile($modules, $resolver, ['en'], $this->tmpDir . '/config/configuration');
        return ConfigRuntime::load($this->tmpDir, 'en');
    }

    public function testTransportFromAnExtraRootIsRegistered(): void
    {
        $resolver = new ModulePathResolver([self::fixtureRoot()]);
        $module = ModuleLoader::loadModule($resolver->getPath('test.importConnector'));

        $transports = ImportTransports::fromConfig($this->compiled([$module], $resolver));

        $this->assertSame([TestTransport::TYPE], $transports->types());
        $this->assertInstanceOf(TestTransport::class, $transports->get(TestTransport::TYPE));
        $this->assertTrue($transports->has(TestTransport::TYPE));
        $this->assertNull($transports->get('sshGateway'));
        $this->assertFalse($transports->has('sshGateway'));
    }

    public function testDataSourceWithoutTransportsHasAnEmptyRegistry(): void
    {
        $this->assertSame([], ImportTransports::fromConfig(null)->types());

        $resolver = new ModulePathResolver([self::fixtureRoot()]);
        $this->assertSame([], ImportTransports::fromConfig($this->compiled([], $resolver))->types());
    }

    public function testDeclaredClassMustExistAndImplementTheInterface(): void
    {
        foreach ([
            ['Shipard\\Module\\Test\\ImportConnector\\Missing', 'not found'],
            [NotAConnector::class, 'does not implement ImportTransport'],
        ] as $index => [$class, $message]) {
            $id = 'test.broken' . $index;
            $path = $this->tmpDir . '/modules/' . str_replace('.', '/', $id);
            mkdir($path, 0755, true);
            file_put_contents($path . '/module.jsonc', '');
            $module = ModuleDefinition::fromArray([
                'id' => $id,
                'name' => $id,
                'importTransports' => [['id' => 'broken', 'class' => $class]],
            ]);
            // Resolver čte strom při vzniku — až po založení modulu.
            $config = $this->compiled([$module], new ModulePathResolver([$this->tmpDir . '/modules']));
            try {
                ImportTransports::fromConfig($config);
                $this->fail($message);
            } catch (\LogicException $e) {
                $this->assertStringContainsString("importTransports 'broken'", $e->getMessage());
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testRegistryRefusesAnInstanceWithoutTheInterface(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("Import transport 'x' does not implement ImportTransport");
        new ImportTransports(['x' => new NotAConnector()]);
    }

    public function testRegistryIsTheCompilerItem(): void
    {
        $this->assertSame(ConfigCompiler::IMPORT_TRANSPORTS_ITEM, ImportTransports::CFG_ITEM);
    }

    public function testConnectorOffersTransportsWithParameters(): void
    {
        $connector = new TestSystemConnector();
        $this->assertInstanceOf(TransportOffering::class, $connector);

        $offers = [];
        foreach ($connector->transports() as $offer) {
            $offers[$offer->type] = $offer->params;
        }
        $this->assertSame(['sshGateway', TestTransport::TYPE], array_keys($offers));
        $this->assertSame(['label' => 'test'], $offers[TestTransport::TYPE]);
        // Profil baliče staví konektor ze svého adresáře.
        $this->assertFileExists($offers['sshGateway']['profile']);
        $this->assertSame([], (new TestTransport())->checkOffer($offers[TestTransport::TYPE]));
        $this->assertSame(["parameter 'label' is missing"], (new TestTransport())->checkOffer([]));
    }

    public function testOfferTypeMustBeAnIdentifier(): void
    {
        $this->assertSame([], (new TransportOffer('sshGateway'))->params);
        foreach (['ssh-gateway', 'SshGateway', '', 'ssh gateway'] as $type) {
            try {
                new TransportOffer($type);
                $this->fail($type);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('must be an identifier', $e->getMessage());
            }
        }
    }
}
