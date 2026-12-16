<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Hosting\Legacy\LegacyKeys;

class LegacyKeysTest extends TestCase
{
    public function testParseAliasesNormalizesDedupesAndKeepsNumericAsString(): void
    {
        $this->assertSame(['example-old', '777', 'druha'], LegacyKeys::parseAliases(' Example-Old , 777,, example-old , druha'));
        $this->assertSame(['a', 'b'], LegacyKeys::parseAliases(['A', ' b ', 'a']));
        $this->assertSame([], LegacyKeys::parseAliases(null));
        $this->assertSame('example-old,777', LegacyKeys::formatAliases(['example-old', '777']));
        $this->assertNull(LegacyKeys::formatAliases([]));
    }

    public function testInvalidAliasesFollowTheRegistryShape(): void
    {
        $this->assertSame(['bad_alias', str_repeat('x', 41)], LegacyKeys::invalidAliases(['ok', 'bad_alias', str_repeat('x', 41), '12']));
    }

    public function testKeysOfOrdersAndDedupesAgainstOwnKeys(): void
    {
        $keys = LegacyKeys::keysOf([
            'source_id' => '12345678901234',
            'web_id' => 'Example',
            'aliases' => 'example,12345678901234,example-old, 777',
        ]);

        $this->assertSame([
            ['kind' => 'sourceId', 'key' => '12345678901234'],
            ['kind' => 'webId', 'key' => 'example'],
            ['kind' => 'alias', 'key' => 'example-old'],
            ['kind' => 'alias', 'key' => '777'],
        ], $keys);

        $this->assertSame([['kind' => 'sourceId', 'key' => 'abc']], LegacyKeys::keysOf(['source_id' => 'ABC', 'web_id' => null, 'aliases' => null]));
        $this->assertSame([], LegacyKeys::keysOf([]));
    }

    public function testColumnOfKind(): void
    {
        $this->assertSame('source_id', LegacyKeys::columnOf('sourceId'));
        $this->assertSame('web_id', LegacyKeys::columnOf('webId'));
        $this->assertSame('aliases', LegacyKeys::columnOf('alias'));
        $this->assertSame('aliases', LegacyKeys::columnOf(''));
    }
}
