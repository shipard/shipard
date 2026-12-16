<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Module\Hosting\Legacy\LegacyMailLookupSource;
use Shipard\Module\Hosting\Legacy\LegacySystems;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryLegacyDb;

/** Zdroj záznamů lookupu doplňku (#191 D24, D30). Klíče jsou smyšlené. */
class LegacyMailLookupSourceTest extends TestCase
{
    private DsSecretCipher $cipher;
    private InMemoryLegacyDb $db;

    protected function setUp(): void
    {
        $this->cipher = DsSecretCipher::fromKey(str_repeat('k', 32));
        $this->db = InMemoryLegacyDb::create();
    }

    private function config(array $systems = ['oldShipard' => ['name' => 'Old', 'mail' => 'legacy'], 'archive' => ['name' => 'Archive']]): ConfigRuntime
    {
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnMap([[LegacySystems::CFG_ITEM, $systems]]);
        return $config;
    }

    public function testOnlyDeployedLiveRowsOfMailSystemsWithAllTheirKeys(): void
    {
        $token = 'shpd_mr_' . str_repeat('a', 64);
        $this->db->addLegacy([
            'source_id' => '111', 'web_id' => 'firma', 'aliases' => 'firma-old,999', 'url_app' => 'https://firma.example.com',
            'mail_token' => $this->cipher->encrypt($token), 'mail_key_deployed_at' => '2026-12-13 10:00:00',
        ]);
        $this->db->addLegacy(['source_id' => '222', 'mail_token' => $this->cipher->encrypt('shpd_mr_' . str_repeat('b', 64))]);
        $this->db->addLegacy(['source_id' => '333']);
        $this->db->addLegacy(['source_id' => '444', 'docState' => 10, 'mail_token' => $this->cipher->encrypt('x'), 'mail_key_deployed_at' => '2026-12-13 10:00:00']);
        $this->db->addLegacy(['source_id' => '555', 'system' => 'archive', 'mail_token' => $this->cipher->encrypt('x'), 'mail_key_deployed_at' => '2026-12-13 10:00:00']);

        $entries = (new LegacyMailLookupSource())->entries($this->db, $this->cipher, $this->config());

        $entry = ['api_url' => 'https://firma.example.com', 'api_token' => $token, 'target' => 'legacy'];
        $this->assertSame(['111', 'firma', 'firma-old', '999'], array_map('strval', array_keys($entries)));
        $this->assertSame([$entry, $entry, $entry, $entry], array_values($entries));
    }

    public function testUndecryptableRowIsSkippedNotFatal(): void
    {
        $this->db->addLegacy(['source_id' => '111', 'mail_token' => 'garbage', 'mail_key_deployed_at' => '2026-12-13 10:00:00']);
        $this->db->addLegacy(['source_id' => '222', 'url_app' => 'https://b.example.com', 'mail_token' => $this->cipher->encrypt('shpd_mr_' . str_repeat('c', 64)), 'mail_key_deployed_at' => '2026-12-13 10:00:00']);

        $entries = (new LegacyMailLookupSource())->entries($this->db, $this->cipher, $this->config());

        $this->assertSame(['222'], array_map('strval', array_keys($entries)));
    }

    public function testWithoutMailSystemsNothingIsRead(): void
    {
        $this->db->addLegacy(['source_id' => '111', 'mail_token' => $this->cipher->encrypt('x'), 'mail_key_deployed_at' => '2026-12-13 10:00:00']);

        $this->assertSame([], (new LegacyMailLookupSource())->entries($this->db, $this->cipher, $this->config(['oldShipard' => ['name' => 'Old']])));
        $this->assertSame([], (new LegacyMailLookupSource())->entries($this->db, $this->cipher, null));
    }
}
