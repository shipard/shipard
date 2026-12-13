<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy\MailKeys;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Hosting\Legacy\MailKeys\MailKeyHash;

/** Tvar klíče a hashe shodný se starým Shipardem (`config/mailRouter.json`). */
class MailKeyHashTest extends TestCase
{
    public function testGeneratedKeyHasTheLegacyShape(): void
    {
        $key = MailKeyHash::generate();

        $this->assertMatchesRegularExpression('/^shpd_mr_[0-9a-f]{64}$/', $key);
        $this->assertTrue(MailKeyHash::isKey($key));
        $this->assertNotSame($key, MailKeyHash::generate());
    }

    public function testHashIsSha256OfTheWholeKey(): void
    {
        $key = 'shpd_mr_' . str_repeat('a', 64);
        $hash = MailKeyHash::of($key);

        $this->assertSame('sha256:' . hash('sha256', $key), $hash);
        $this->assertTrue(MailKeyHash::isHash($hash));
        $this->assertFalse(MailKeyHash::isHash('sha256:xyz'));
        $this->assertTrue(MailKeyHash::matches($key, $hash));
        $this->assertFalse(MailKeyHash::matches('shpd_mr_' . str_repeat('b', 64), $hash));
    }
}
