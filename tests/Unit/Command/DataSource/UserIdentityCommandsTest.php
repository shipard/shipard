<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Command\DataSource;

use PHPUnit\Framework\TestCase;
use Shipard\Command\DataSource\UserIdentityListCommand;
use Shipard\Command\DataSource\UserIdentityUnlinkCommand;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Tests\Fixtures\Core\Auth\InMemoryAuthDb;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `shpd-ds user-identity-list` a `user-identity-unlink` (#44 D10, D11) nad
 * in-memory databází — příkazy jdou skutečnou službou `UserIdentities`.
 */
class UserIdentityCommandsTest extends TestCase
{
    private const ISSUER = 'https://portal.example.com/api/v1/_hosting/oidc';

    private InMemoryAuthDb $db;
    private int $admin;
    private int $eva;
    private int $evaIdentity;

    protected function setUp(): void
    {
        $this->db = InMemoryAuthDb::create();
        $this->admin = $this->db->addUser([
            'login' => 'admin', 'email' => 'admin@example.com', 'password_hash' => null,
            'is_active' => 1, 'is_admin' => 1,
        ]);
        $this->eva = $this->db->addUser([
            'login' => 'eva', 'email' => 'eva@example.com', 'password_hash' => null,
            'is_active' => 1, 'is_admin' => 0,
        ]);
        $this->db->addIdentity([
            'user_id' => $this->admin, 'provider' => 'shipard-id', 'issuer' => self::ISSUER, 'subject' => '7',
            'email_at_link' => 'admin@example.com', 'created' => '2026-12-01T08:15:42', 'last_login' => '2026-12-10 17:03:11',
        ]);
        $this->evaIdentity = $this->db->addIdentity([
            'user_id' => $this->eva, 'provider' => 'github', 'issuer' => 'https://github.com', 'subject' => '4242',
            'created' => '2026-12-02 09:00:00',
        ]);
    }

    private function tester(Command $command): CommandTester
    {
        $app = new Application();
        $app->add($command);

        return new CommandTester($command);
    }

    private function listTester(): CommandTester
    {
        return $this->tester(new UserIdentityListCommand($this->createMock(DataSourceConfig::class), $this->db));
    }

    private function unlinkTester(): CommandTester
    {
        return $this->tester(new UserIdentityUnlinkCommand($this->createMock(DataSourceConfig::class), $this->db));
    }

    // --- user-identity-list ---

    public function testListPrintsAllIdentities(): void
    {
        $tester = $this->listTester();

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        foreach (['admin', 'shipard-id', self::ISSUER, 'admin@example.com', '2026-12-01 08:15', '2026-12-10 17:03',
            'eva', 'github', '4242'] as $expected) {
            $this->assertStringContainsString($expected, $display);
        }
    }

    public function testListAsJson(): void
    {
        $tester = $this->listTester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--json' => true, '--login' => 'eva']));
        $this->assertSame(
            ['identities' => [[
                'id'          => $this->evaIdentity,
                'userId'      => $this->eva,
                'login'       => 'eva',
                'provider'    => 'github',
                'issuer'      => 'https://github.com',
                'subject'     => '4242',
                'emailAtLink' => null,
                'linkedAt'    => '2026-12-02 09:00',
                'lastLoginAt' => null,
            ]]],
            json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testListWithUnknownLoginFails(): void
    {
        $tester = $this->listTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--login' => 'nikdo']));
        $this->assertStringContainsString("User with login 'nikdo' not found", $tester->getDisplay());
    }

    public function testListWithoutIdentities(): void
    {
        $this->db->identities = [];
        $tester = $this->listTester();

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('No identities linked.', $tester->getDisplay());
    }

    // --- user-identity-unlink ---

    public function testUnlinkWithYesRemovesIdentityAndLogsCliEvent(): void
    {
        $this->db->addSession(['user_id' => $this->eva, 'token' => 'shpd_st_eva']);
        $tester = $this->unlinkTester();

        $exitCode = $tester->execute(['id' => (string) $this->evaIdentity, '--yes' => true], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString("unlinked from user 'eva'", $tester->getDisplay());
        $this->assertArrayNotHasKey($this->evaIdentity, $this->db->identities);
        $this->assertSame([], $this->db->sessions, 'uživatel je všude odhlášen');

        $event = array_values($this->db->identityEvents)[0];
        $this->assertSame('unlinked', $event['event']);
        $this->assertSame('cli', $event['via']);
        $this->assertSame($this->eva, $event['user_id']);
        $this->assertNull($event['actor_user_id']);
    }

    public function testUnlinkNonInteractiveWithoutYesChangesNothing(): void
    {
        $tester = $this->unlinkTester();

        $exitCode = $tester->execute(['id' => (string) $this->evaIdentity], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Aborted. No changes made.', $tester->getDisplay());
        $this->assertArrayHasKey($this->evaIdentity, $this->db->identities);
        $this->assertSame([], $this->db->identityEvents);
    }

    public function testUnlinkAsksAndProceedsOnYes(): void
    {
        $tester = $this->unlinkTester();
        $tester->setInputs(['y']);

        $this->assertSame(Command::SUCCESS, $tester->execute(['id' => (string) $this->evaIdentity]));
        $this->assertArrayNotHasKey($this->evaIdentity, $this->db->identities);
    }

    public function testUnlinkOfUnknownIdentityFails(): void
    {
        $tester = $this->unlinkTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['id' => '999', '--yes' => true]));
        $this->assertStringContainsString('Identity 999 not found', $tester->getDisplay());
    }

    public function testUnlinkRejectsNonNumericId(): void
    {
        $tester = $this->unlinkTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['id' => 'eva', '--yes' => true]));
        $this->assertStringContainsString('must be a positive number', $tester->getDisplay());
    }

    public function testUnlinkRefusesLastLoginOfTheLastAdmin(): void
    {
        $adminIdentity = array_key_first($this->db->identities);
        $tester = $this->unlinkTester();

        $exitCode = $tester->execute(['id' => (string) $adminIdentity, '--yes' => true]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('last active admin', $tester->getDisplay());
        $this->assertStringContainsString('auth-emergency-login', $tester->getDisplay());
        $this->assertArrayHasKey($adminIdentity, $this->db->identities);
        $this->assertSame([], $this->db->identityEvents);
    }

    // --- user-identity-unlink podle issueru a subjectu (#44 D14) ---

    /** @return array<string, mixed> */
    private function unlinkJson(array $input, int $expectedExit = Command::SUCCESS): array
    {
        $tester = $this->unlinkTester();
        $exitCode = $tester->execute($input + ['--json' => true, '--yes' => true], ['capture_stderr_separately' => true]);

        $this->assertSame($expectedExit, $exitCode);
        $display = trim($tester->getDisplay());
        $this->assertStringNotContainsString("\n", $display, 'stdout je jediný řádek');

        return json_decode($display, true, flags: JSON_THROW_ON_ERROR);
    }

    public function testUnlinkByAccountViaPortal(): void
    {
        $result = $this->unlinkJson(['--issuer' => 'https://github.com', '--subject' => '4242', '--via' => 'portal']);

        $this->assertSame(['status' => 'ok'], $result);
        $this->assertArrayNotHasKey($this->evaIdentity, $this->db->identities);

        $event = array_values($this->db->identityEvents)[0];
        $this->assertSame('unlinked', $event['event']);
        $this->assertSame('portal', $event['via']);
        $this->assertNull($event['actor_user_id']);
    }

    public function testUnlinkByAccountDefaultsToCli(): void
    {
        $this->unlinkJson(['--issuer' => 'https://github.com', '--subject' => '4242']);

        $this->assertSame('cli', array_values($this->db->identityEvents)[0]['via']);
    }

    public function testUnlinkOfUnknownAccountIsNotLinked(): void
    {
        $result = $this->unlinkJson(['--issuer' => self::ISSUER, '--subject' => '999', '--via' => 'portal']);

        $this->assertSame(['status' => 'notLinked'], $result);
        $this->assertCount(2, $this->db->identities);
        $this->assertSame([], $this->db->identityEvents);
    }

    public function testUnlinkByAccountMatchesExactly(): void
    {
        // Collation sloupce najde i jinou velikost písmen — účet to není.
        $result = $this->unlinkJson(['--issuer' => 'https://GitHub.com', '--subject' => '4242']);

        $this->assertSame(['status' => 'notLinked'], $result);
        $this->assertArrayHasKey($this->evaIdentity, $this->db->identities);
    }

    public function testUnlinkByAccountRefusedForTheLastAdmin(): void
    {
        $result = $this->unlinkJson(
            ['--issuer' => self::ISSUER, '--subject' => '7', '--via' => 'portal'],
            Command::FAILURE,
        );

        $this->assertSame(['status' => 'refused', 'reason' => 'lastAdmin'], $result);
        $this->assertCount(2, $this->db->identities);
        $this->assertSame([], $this->db->identityEvents);
    }

    public function testUnlinkByIdAsJson(): void
    {
        $this->assertSame(['status' => 'ok'], $this->unlinkJson(['id' => (string) $this->evaIdentity]));
    }

    public function testUnlinkRejectsUnknownVia(): void
    {
        $tester = $this->unlinkTester();

        $exitCode = $tester->execute(['id' => (string) $this->evaIdentity, '--via' => 'admin', '--yes' => true]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('--via must be one of: cli, portal', $tester->getDisplay());
        $this->assertArrayHasKey($this->evaIdentity, $this->db->identities);
    }

    public function testUnlinkRejectsIdTogetherWithAccount(): void
    {
        $tester = $this->unlinkTester();

        $exitCode = $tester->execute([
            'id' => (string) $this->evaIdentity, '--issuer' => 'https://github.com', '--subject' => '4242', '--yes' => true,
        ]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('not both', $tester->getDisplay());
        $this->assertArrayHasKey($this->evaIdentity, $this->db->identities);
    }

    public function testUnlinkRejectsIssuerWithoutSubject(): void
    {
        $tester = $this->unlinkTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--issuer' => 'https://github.com', '--yes' => true]));
        $this->assertStringContainsString('must be given together', $tester->getDisplay());
    }

    public function testUnlinkWithoutAnySelectorFails(): void
    {
        $tester = $this->unlinkTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--yes' => true]));
        $this->assertStringContainsString('is required', $tester->getDisplay());
    }

    public function testJsonRequiresYes(): void
    {
        $tester = $this->unlinkTester();

        $exitCode = $tester->execute(['id' => (string) $this->evaIdentity, '--json' => true], ['interactive' => false]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('--json requires --yes', $tester->getDisplay());
        $this->assertArrayHasKey($this->evaIdentity, $this->db->identities);
    }
}
