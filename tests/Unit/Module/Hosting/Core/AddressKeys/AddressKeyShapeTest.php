<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core\AddressKeys;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyShape;
use Shipard\Module\Hosting\Core\AddressKeys\ReservedNames;
use Shipard\Module\Hosting\Core\HostingDataSourceDocument;

class AddressKeyShapeTest extends TestCase
{
    public function testNormalizeTrimsAndLowercases(): void
    {
        $this->assertSame('firma-x', AddressKeyShape::normalize('  Firma-X '));
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function cases(): iterable
    {
        yield 'web id ok' => ['webId', 'nova-firma', null];
        yield 'web id too short' => ['webId', 'ab', 'format'];
        yield 'web id underscore' => ['webId', 'nova_firma', 'format'];
        yield 'web id dash at end' => ['webId', 'nova-', 'format'];
        yield 'web id uppercase is not normalized here' => ['webId', 'Nova', 'format'];
        yield 'web id digits only' => ['webId', '12345', 'format'];
        yield 'web id digits with dash ok' => ['webId', '123-4', null];
        yield 'web id reserved name' => ['webId', 'www', 'reserved'];
        yield 'web id reserved hq' => ['webId', 'hq', 'reserved'];
        yield 'web id reserved old' => ['webId', 'old', 'reserved'];
        // Předpony převodu hlídá jen samoobsluha portálu (#191 D9, D18).
        yield 'web id prefix new- is for the admin' => ['webId', 'new-firma', null];
        yield 'web id prefix old- is for the admin' => ['webId', 'old-firma', null];
        yield 'web id newer is not a prefix' => ['webId', 'newer', null];
        yield 'reserved kind skips reservation check' => ['reserved', 'www', null];
        yield 'reserved kind may be short' => ['reserved', 'hq', null];
        yield 'reserved kind still wants the common shape' => ['reserved', 'a_b', 'format'];
        yield 'source id ok' => ['sourceId', '12345678901234', null];
        yield 'source id single char ok' => ['sourceId', 'a', null];
        yield 'source id too long' => ['sourceId', str_repeat('a', 41), 'format'];
        yield 'alias ok' => ['alias', 'firma-old', null];
        yield 'alias with dot' => ['alias', 'firma.old', 'format'];
        yield 'ds id ok' => ['dsId', 'abcd-1234-ijkl-mnop', null];
        yield 'ds id wrong shape' => ['dsId', 'abcd-ef12-ijkl', 'format'];
        yield 'key over 60 chars' => ['webId', str_repeat('a', 61), 'format'];
        yield 'empty key' => ['alias', '', 'format'];
    }

    #[DataProvider('cases')]
    public function testCheck(string $kind, string $key, ?string $expected): void
    {
        $this->assertSame($expected, AddressKeyShape::check($kind, $key));
    }

    /** @return iterable<string, array{string, ?string, ?string}> klíč, pravidla pro každého, samoobsluha */
    public static function webIds(): iterable
    {
        yield 'ok' => ['nova-firma', null, null];
        yield 'prefix new-' => ['new-example', null, 'reserved'];
        yield 'prefix old-' => ['old-example', null, 'reserved'];
        yield 'newer is not a prefix' => ['newer', null, null];
        yield 'reserved name' => ['www', 'reserved', 'reserved'];
        yield 'reserved name old' => ['old', 'reserved', 'reserved'];
        yield 'format wins over the prefix' => ['new-', 'format', 'format'];
        yield 'digits only' => ['12345', 'format', 'format'];
    }

    #[DataProvider('webIds')]
    public function testSelfServiceAddsTheReservedPrefixes(string $key, ?string $everyone, ?string $selfService): void
    {
        $this->assertSame($everyone, AddressKeyShape::checkWebId($key));
        $this->assertSame($selfService, AddressKeyShape::checkSelfServiceWebId($key));
    }

    public function testUnknownKindIsAnError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AddressKeyShape::check('hostname', 'x');
    }

    public function testReservedNamesCoverTheHistoricalListPlusHqAndOld(): void
    {
        foreach (HostingDataSourceDocument::RESERVED_WEB_IDS as $name) {
            $this->assertContains($name, ReservedNames::WEB_IDS);
        }
        $this->assertContains('hq', ReservedNames::WEB_IDS);
        $this->assertContains('old', ReservedNames::WEB_IDS);
        $this->assertSame(ReservedNames::WEB_IDS, array_values(array_unique(ReservedNames::WEB_IDS)));
        foreach (ReservedNames::WEB_IDS as $name) {
            $this->assertSame('reserved', AddressKeyShape::check('webId', $name), $name);
        }
    }

    public function testWebIdPatternIsSharedWithTheDocument(): void
    {
        $this->assertSame(HostingDataSourceDocument::WEB_ID_PATTERN, AddressKeyShape::WEB_ID_PATTERN);
    }
}
