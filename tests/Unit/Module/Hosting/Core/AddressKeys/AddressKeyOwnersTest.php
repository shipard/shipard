<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core\AddressKeys;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyOwners;
use Shipard\Module\Hosting\Core\AddressKeys\DataSourcesKeyOwner;
use Shipard\Module\Hosting\Core\AddressKeys\ReservedKeyOwner;
use Shipard\Module\Hosting\Core\MailRouter\MailLookupSources;

/** Registry instancí z cfgItem (#191 D29, D30): pořadí podle id, líné instance, kontrola id. */
class AddressKeyOwnersTest extends TestCase
{
    private function config(array $items): ConfigRuntime
    {
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(static fn (string $id): mixed => $items[$id] ?? null);
        return $config;
    }

    public function testOwnersFromConfigAreOrderedAndInstantiatedLazily(): void
    {
        $owners = AddressKeyOwners::fromConfig($this->config([
            AddressKeyOwners::CFG_ITEM => [
                'reserved' => ['class' => ReservedKeyOwner::class],
                'dataSources' => ['class' => DataSourcesKeyOwner::class],
            ],
        ]));

        $this->assertSame(['dataSources', 'reserved'], $owners->ids());
        $this->assertTrue($owners->has('reserved'));
        $this->assertFalse($owners->has('legacyDataSources'));
        $this->assertInstanceOf(DataSourcesKeyOwner::class, $owners->get('dataSources'));
        $this->assertSame(['dataSources', 'reserved'], array_map(static fn ($o) => $o->id(), $owners->all()));
    }

    public function testMissingCfgItemMeansNoOwners(): void
    {
        $this->assertSame([], AddressKeyOwners::fromConfig(null)->ids());
        $this->assertSame([], AddressKeyOwners::fromConfig($this->config([]))->ids());
    }

    public function testUnknownOwnerIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("'legacyDataSources' is not registered");
        AddressKeyOwners::fromConfig(null)->get('legacyDataSources');
    }

    public function testClassReportingAnotherIdIsAnError(): void
    {
        $owners = AddressKeyOwners::fromConfig($this->config([
            AddressKeyOwners::CFG_ITEM => ['typo' => ['class' => ReservedKeyOwner::class]],
        ]));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("reports id 'reserved'");
        $owners->get('typo');
    }

    public function testLookupSourcesRegistryHasTheSameShape(): void
    {
        $this->assertSame([], MailLookupSources::none()->ids());
        $this->assertSame([], MailLookupSources::fromConfig(null)->all());
        $sources = MailLookupSources::fromConfig($this->config([
            MailLookupSources::CFG_ITEM => ['x' => ['class' => 'Shipard\\Module\\Nope\\Missing']],
        ]));
        $this->assertSame(['x'], $sources->ids());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('does not implement');
        $sources->get('x');
    }
}
