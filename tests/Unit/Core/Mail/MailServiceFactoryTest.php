<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Mail;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Mail\MailComposer;
use Shipard\Core\Mail\MailOutboxService;
use Shipard\Core\Mail\MailServiceFactory;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Core\Attachments\AttachmentService;
use Shipard\Module\Core\Mail\Sent\SentMessageOutboxListener;
use Shipard\Module\Core\Mail\Sent\SentMessageStore;

/**
 * Služba odchozí pošty podle aktivních modulů zdroje dat: posluchače
 * a přílohy dostane jen tam, kde je modul, který je nese — a složí se
 * i ve zdroji dat hostingu bez agendy pošty.
 */
class MailServiceFactoryTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/shpd-mail-factory-' . uniqid();
        mkdir($this->tmpDir . '/ds/config', 0755, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->tmpDir . '/ds/config/main.json');
        @unlink($this->tmpDir . '/server.json');
        @rmdir($this->tmpDir . '/ds/config');
        @rmdir($this->tmpDir . '/ds');
        @rmdir($this->tmpDir);
    }

    /** @param list<string> $modules */
    private function service(array $modules, bool $passModulePaths = true): MailOutboxService
    {
        file_put_contents($this->tmpDir . '/ds/config/main.json', json_encode([
            'id'            => 'test-0001-test-0001',
            'name'          => 'Test DS',
            'database_name' => 'test_0001_test_0001',
            'database_user' => 'shpd_test',
            'created'       => '2026-07-03T10:00:00+02:00',
            'modules'       => $modules,
        ]));
        file_put_contents($this->tmpDir . '/server.json', json_encode([
            'host' => 'localhost', 'port' => 3306, 'admin_user' => 'x', 'admin_password' => 'x',
            'mode' => 'development',
        ]));
        $serverConfig = new ServerConfig($this->tmpDir . '/server.json');
        $serverConfig->load();

        return MailServiceFactory::create(
            new DataSourceConfig($this->tmpDir . '/ds'),
            $this->createMock(DataSourceConnection::class),
            $serverConfig,
            $passModulePaths ? new ModulePathResolver([dirname(__DIR__, 4) . '/modules']) : null,
        );
    }

    /** @return array<string, object> */
    private function listenersOf(MailOutboxService $service): array
    {
        return (new \ReflectionProperty(MailOutboxService::class, 'originListeners'))->getValue($service);
    }

    private function attachmentsOf(MailOutboxService $service): ?AttachmentService
    {
        $composer = (new \ReflectionProperty(MailOutboxService::class, 'composer'))->getValue($service);
        return (new \ReflectionProperty(MailComposer::class, 'attachments'))->getValue($composer);
    }

    public function testDataSourceWithMailGetsTheSentMailListenerAndAttachments(): void
    {
        $service = $this->service(['install.base']);

        $listeners = $this->listenersOf($service);
        $this->assertSame([SentMessageStore::ORIGIN_REF_PREFIX], array_keys($listeners));
        $this->assertInstanceOf(SentMessageOutboxListener::class, $listeners[SentMessageStore::ORIGIN_REF_PREFIX]);
        $this->assertInstanceOf(AttachmentService::class, $this->attachmentsOf($service));
    }

    public function testHostingDataSourceGetsAPlainQueue(): void
    {
        // Pozvánky a obnova hesla: fronta bez posluchačů a bez příloh.
        $service = $this->service(['install.hosting']);

        $this->assertSame([], $this->listenersOf($service));
        $this->assertNull($this->attachmentsOf($service));
    }

    public function testFactoryFindsModulesWithoutAResolverFromTheCaller(): void
    {
        // Příkazy a PasswordController resolver nepředávají.
        $service = $this->service(['install.base'], passModulePaths: false);

        $this->assertSame([SentMessageStore::ORIGIN_REF_PREFIX], array_keys($this->listenersOf($service)));
    }
}
