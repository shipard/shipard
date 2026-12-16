<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy\MailKeys;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Module\Hosting\Legacy\LegacySystems;
use Shipard\Module\Hosting\Legacy\MailKeys\MailKeyHash;
use Shipard\Module\Hosting\Legacy\MailKeys\MailKeyService;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryLegacyDb;
use Shipard\Tests\Fixtures\Module\Hosting\LegacyFakeGateway;

/** Poštovní klíče starých zdrojů dat (#191 D23, D25). Klíče jsou smyšlené. */
class MailKeyServiceTest extends TestCase
{
    private const string KEY_A = 'shpd_mr_' . 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string KEY_B = 'shpd_mr_' . 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private DsSecretCipher $cipher;
    private InMemoryLegacyDb $db;
    private LegacyFakeGateway $gateway;
    private \DateTimeImmutable $now;
    /** @var list<string> */
    private array $nextKeys = [];

    protected function setUp(): void
    {
        $this->cipher = DsSecretCipher::fromKey(str_repeat('k', 32));
        $this->db = InMemoryLegacyDb::create();
        $this->gateway = LegacyFakeGateway::create($this->db, $this->cipher);
        $this->now = new \DateTimeImmutable('2026-12-13 14:30:00', new \DateTimeZone('Europe/Prague'));
    }

    private function service(array $systems = ['oldShipard' => ['name' => 'Old', 'mail' => 'legacy'], 'archive' => ['name' => 'Archive']]): MailKeyService
    {
        return new MailKeyService(
            $this->db,
            $this->gateway,
            $this->cipher,
            LegacySystems::of($systems),
            fn (): string => array_shift($this->nextKeys) ?? MailKeyHash::generate(),
        );
    }

    private function encrypted(string $key): string
    {
        return $this->cipher->encrypt($key);
    }

    // -------------------------------------------------------------------------
    // generate
    // -------------------------------------------------------------------------

    public function testGenerateGivesKeysOnlyToLiveRowsWithoutOne(): void
    {
        $this->nextKeys = [self::KEY_A, self::KEY_B];
        $a = $this->db->addLegacy(['source_id' => '111']);
        $this->db->addLegacy(['source_id' => '222', 'mail_token' => $this->encrypted('x'), 'mail_key_deployed_at' => '2026-12-01 10:00:00']);
        $this->db->addLegacy(['source_id' => '333', 'docState' => 10]);
        $this->db->addLegacy(['source_id' => '444', 'system' => 'archive']);
        $b = $this->db->addLegacy(['source_id' => '555']);

        $result = $this->service()->generate();

        $this->assertSame(['generated' => ['111', '555']], $result);
        $this->assertSame(self::KEY_A, $this->cipher->decrypt($this->db->legacy[$a]['mail_token']));
        $this->assertSame(self::KEY_B, $this->cipher->decrypt($this->db->legacy[$b]['mail_token']));
        $this->assertNull($this->db->legacy[$a]['mail_key_deployed_at']);
        $this->assertSame(['generated' => []], $this->service()->generate(), 'druhý běh nic nepřidá');
    }

    public function testGenerateRejectsUnknownOrMaillessSystem(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("'archive'");
        $this->service()->generate('archive');
    }

    public function testGenerateWithoutMailSystemsFails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->service(['archive' => ['name' => 'Archive']])->generate();
    }

    public function testGenerateFailingSaveIsAnError(): void
    {
        $this->db->addLegacy(['source_id' => '111']);
        $this->gateway->failWith = 'db down';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('oldShipard/111');
        $this->service()->generate();
    }

    // -------------------------------------------------------------------------
    // export
    // -------------------------------------------------------------------------

    public function testExportHashesOfNotDeployedKeysOrAll(): void
    {
        $this->db->addLegacy(['source_id' => '111', 'mail_token' => $this->encrypted(self::KEY_A)]);
        $this->db->addLegacy(['source_id' => '222', 'mail_token' => $this->encrypted(self::KEY_B), 'mail_key_deployed_at' => '2026-12-01 10:00:00']);
        $this->db->addLegacy(['source_id' => '333']);
        $this->db->addLegacy(['source_id' => '444', 'docState' => 10, 'mail_token' => $this->encrypted('x')]);

        $pending = $this->service()->export(null, false, $this->now);

        $this->assertSame('shpd.hosting.mailKeyHashes.v1', $pending['format']);
        $this->assertSame('oldShipard', $pending['system']);
        $this->assertSame('2026-12-13T13:30:00Z', $pending['createdAt']);
        $this->assertSame([['sourceId' => '111', 'keyHash' => MailKeyHash::of(self::KEY_A)]], $pending['keys']);
        $this->assertStringNotContainsString(self::KEY_A, (string) json_encode($pending));

        $all = $this->service()->export('oldShipard', true, $this->now);
        $this->assertSame(['111', '222'], array_column($all['keys'], 'sourceId'));
    }

    public function testExportNeedsOneSystem(): void
    {
        $service = $this->service(['oldShipard' => ['name' => 'Old', 'mail' => 'legacy'], 'other' => ['name' => 'Other', 'mail' => 'legacy']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('--system');
        $service->export(null, false, $this->now);
    }

    // -------------------------------------------------------------------------
    // confirm
    // -------------------------------------------------------------------------

    private static function receipt(array $deployed, array $top = []): array
    {
        return $top + [
            'format' => 'shpd.hosting.mailKeyReceipt.v1',
            'system' => 'oldShipard',
            'server' => 'srv3.example.com',
            'appliedAt' => '2026-12-13T13:00:00Z',
            'deployed' => $deployed,
            'notHere' => 2,
        ];
    }

    public function testConfirmSetsDeploymentOnlyWhenTheHashMatches(): void
    {
        $a = $this->db->addLegacy(['source_id' => '111', 'mail_token' => $this->encrypted(self::KEY_A)]);
        $b = $this->db->addLegacy(['source_id' => '222', 'mail_token' => $this->encrypted(self::KEY_B)]);
        $this->db->addLegacy(['source_id' => '333', 'mail_token' => $this->encrypted(self::KEY_A), 'mail_key_deployed_at' => '2026-12-01 10:00:00']);
        $this->db->addLegacy(['source_id' => '444']);
        $this->db->addLegacy(['source_id' => '555', 'docState' => 90, 'mail_token' => $this->encrypted(self::KEY_A)]);

        $result = $this->service()->confirm(self::receipt([
            ['sourceId' => '111', 'keyHash' => MailKeyHash::of(self::KEY_A), 'result' => 'written'],
            ['sourceId' => '222', 'keyHash' => MailKeyHash::of(self::KEY_A), 'result' => 'written'],
            ['sourceId' => '333', 'keyHash' => MailKeyHash::of(self::KEY_A), 'result' => 'unchanged'],
            ['sourceId' => '444', 'keyHash' => MailKeyHash::of(self::KEY_A), 'result' => 'written'],
            ['sourceId' => '555', 'keyHash' => MailKeyHash::of(self::KEY_A), 'result' => 'written'],
            ['sourceId' => '999', 'keyHash' => MailKeyHash::of(self::KEY_A), 'result' => 'written'],
        ]), $this->now);

        $this->assertSame([], $result['errors']);
        $this->assertSame('oldShipard', $result['system']);
        $this->assertSame('srv3.example.com', $result['server']);
        $this->assertSame(['111'], $result['confirmed']);
        $this->assertSame(['333'], $result['alreadyConfirmed']);
        $this->assertSame(['222', '444'], $result['mismatched'], 'jiný klíč i řádek bez klíče');
        $this->assertSame(['555', '999'], $result['unknown'], 'koš je pro potvrzení neznámý');
        $this->assertSame(2, $result['notHere']);
        $this->assertSame('2026-12-13 14:30:00', $this->db->legacy[$a]['mail_key_deployed_at']);
        $this->assertNull($this->db->legacy[$b]['mail_key_deployed_at']);
        $this->assertSame(self::KEY_A, $this->cipher->decrypt($this->db->legacy[$a]['mail_token']), 'potvrzení klíč nemění');
    }

    public function testConfirmRejectsBadReceipts(): void
    {
        $service = $this->service();

        $this->assertSame(['The receipt is not a JSON object.'], $service->confirm([1], $this->now)['errors']);

        $wrong = $service->confirm(self::receipt([], ['format' => 'x', 'system' => 'archive', 'deployed' => 'no']), $this->now);
        $this->assertCount(3, $wrong['errors']);

        $item = $service->confirm(self::receipt([['sourceId' => '111', 'keyHash' => 'nope', 'result' => 'written']]), $this->now);
        $this->assertSame(['deployed.0: expected sourceId, keyHash (sha256:<hex>) and result written | unchanged.'], $item['errors']);
        $this->assertSame([], $this->gateway->saved);
    }

    // -------------------------------------------------------------------------
    // status
    // -------------------------------------------------------------------------

    public function testStatusCountsAndListsBlockingRows(): void
    {
        $this->db->addLegacy(['source_id' => '111', 'mail_token' => $this->encrypted(self::KEY_A), 'mail_key_deployed_at' => '2026-12-01 10:00:00']);
        $this->db->addLegacy(['source_id' => '222', 'mail_token' => $this->encrypted(self::KEY_B)]);
        $this->db->addLegacy(['source_id' => '333']);
        $this->db->addLegacy(['source_id' => '444', 'docState' => 10]);
        $this->db->addLegacy(['source_id' => '555', 'docState' => 80]);
        $this->db->addLegacy(['source_id' => '666', 'docState' => 90]);
        $this->db->addLegacy(['source_id' => '777', 'system' => 'archive']);

        $status = $this->service()->status();

        $this->assertSame(['ready' => 1, 'concept' => 1, 'noKey' => 1, 'notDeployed' => 1], $status['counts']);
        $this->assertSame([
            ['system' => 'oldShipard', 'sourceId' => '222', 'reason' => 'notDeployed'],
            ['system' => 'oldShipard', 'sourceId' => '333', 'reason' => 'noKey'],
            ['system' => 'oldShipard', 'sourceId' => '444', 'reason' => 'concept'],
        ], $status['blocking']);

        $this->assertSame(['counts' => ['ready' => 0, 'concept' => 0, 'noKey' => 0, 'notDeployed' => 0], 'blocking' => []], $this->service(['archive' => ['name' => 'A']])->status());
    }
}
