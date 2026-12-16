<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\I18n\ConfigLocalizer;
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
}
