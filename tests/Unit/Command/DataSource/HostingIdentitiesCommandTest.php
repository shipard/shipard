<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Command\DataSource;

use PHPUnit\Framework\TestCase;
use Shipard\Command\DataSource\HostingIdentitiesCommand;
use Shipard\Core\Auth\AuthPolicy;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Tests\Fixtures\Core\Auth\InMemoryAuthDb;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `shpd-ds hosting-identities` (#44 D12) nad in-memory databází — příkaz jde
 * skutečnou službou `UserIdentities`.
 */
class HostingIdentitiesCommandTest extends TestCase
{
    private const ISSUER = 'https://portal.example.com/api/v1/_hosting/oidc';

    private InMemoryAuthDb $db;

    protected function setUp(): void
    {
        $this->db = InMemoryAuthDb::create();
    }

    /** @param list<array<string, mixed>> $providers */
    private function tester(array $providers): CommandTester
    {
        $config = $this->createMock(DataSourceConfig::class);
        $config->method('getAuthPolicy')->willReturn(AuthPolicy::fromArray(['providers' => $providers]));

        $command = new HostingIdentitiesCommand($config, $this->db);
        (new Application())->add($command);

        return new CommandTester($command);
    }

    /** @return list<array<string, mixed>> */
    private static function hostingProvider(string $issuer = self::ISSUER): array
    {
        return [[
            'id' => 'shipard-id', 'label' => 'Shipard', 'issuer' => $issuer,
            'clientId' => 'aaaa-aaaa-aaaa-aaaa', 'clientSecret' => 'x',
        ]];
    }

    private function user(string $login, array $overrides = []): int
    {
        return $this->db->addUser($overrides + [
            'login' => $login, 'email' => $login . '@firma.test', 'full_name' => 'Jméno ' . $login,
            'password_hash' => null, 'is_active' => 1, 'is_admin' => 0,
        ]);
    }

    /** @return array<string, mixed> */
    private function json(CommandTester $tester): array
    {
        $this->assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        $display = trim($tester->getDisplay());
        $this->assertStringNotContainsString("\n", $display, 'stdout je jediný řádek');

        return json_decode($display, true, flags: JSON_THROW_ON_ERROR);
    }

    public function testSnapshotCarriesActiveUsersWithTheProviderIssuer(): void
    {
        $this->db->addIdentity(['user_id' => $this->user('admin', ['is_admin' => 1]), 'issuer' => self::ISSUER, 'subject' => '7']);
        $this->db->addIdentity(['user_id' => $this->user('eva'), 'issuer' => self::ISSUER, 'subject' => '12']);
        $this->db->addIdentity(['user_id' => $this->user('byvaly', ['is_active' => 0]), 'issuer' => self::ISSUER, 'subject' => '13']);
        $this->db->addIdentity(['user_id' => $this->user('robot', ['is_system' => 1]), 'issuer' => self::ISSUER, 'subject' => '14']);
        $this->db->addIdentity(['user_id' => $this->user('jinde'), 'issuer' => 'https://github.com', 'subject' => '15']);

        $this->assertSame(
            [
                'issuer' => self::ISSUER,
                'users'  => [
                    ['sub' => '7', 'role' => 'admin'],
                    ['sub' => '12', 'role' => 'member'],
                ],
            ],
            $this->json($this->tester(self::hostingProvider())),
        );
    }

    public function testOutputCarriesNothingAboutTheUsers(): void
    {
        $this->db->addIdentity([
            'user_id' => $this->user('eva'), 'issuer' => self::ISSUER, 'subject' => '12',
            'email_at_link' => 'ucet@firma.test',
        ]);
        $tester = $this->tester(self::hostingProvider());

        $decoded = $this->json($tester);

        $this->assertSame(['issuer', 'users'], array_keys($decoded));
        $this->assertSame(['sub', 'role'], array_keys($decoded['users'][0]));
        foreach (['eva', 'firma.test', 'Jméno'] as $leak) {
            $this->assertStringNotContainsString($leak, $tester->getDisplay());
        }
    }

    public function testIssuerOfTheProviderIsReportedWithoutTrailingSlash(): void
    {
        // Agent zapisuje issuer bez koncového lomítka; tak ho nese i identita.
        $this->db->addIdentity(['user_id' => $this->user('eva'), 'issuer' => self::ISSUER, 'subject' => '12']);

        $decoded = $this->json($this->tester(self::hostingProvider(self::ISSUER . '/')));

        $this->assertSame(self::ISSUER, $decoded['issuer']);
        $this->assertCount(1, $decoded['users']);
    }

    public function testWithoutHostingProviderIssuerIsNull(): void
    {
        $this->db->addIdentity(['user_id' => $this->user('eva'), 'issuer' => 'https://github.com', 'subject' => '15']);

        $decoded = $this->json($this->tester([
            ['id' => 'github', 'kind' => 'github', 'clientId' => 'c', 'clientSecret' => 'x'],
        ]));

        $this->assertSame(['issuer' => null, 'users' => []], $decoded);
    }

    public function testProviderWithoutUsersGivesEmptyList(): void
    {
        $tester = $this->tester(self::hostingProvider());

        $this->assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        $this->assertSame('{"issuer":"' . self::ISSUER . '","users":[]}', trim($tester->getDisplay()));
    }

    public function testBrokenAuthPolicyFailsWithoutOutput(): void
    {
        $config = $this->createMock(DataSourceConfig::class);
        $config->method('getAuthPolicy')->willThrowException(new \RuntimeException('provider needs an id'));
        $command = new HostingIdentitiesCommand($config, $this->db);
        (new Application())->add($command);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(['--json' => true], ['capture_stderr_separately' => true]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertSame('', $tester->getDisplay(), 'chyba nesmí vypadat jako zdroj dat bez Shipard účtu');
        $this->assertStringContainsString('Invalid auth policy', $tester->getErrorOutput());
    }

    public function testHumanOutputListsRolesAndSubjects(): void
    {
        $this->db->addIdentity(['user_id' => $this->user('admin', ['is_admin' => 1]), 'issuer' => self::ISSUER, 'subject' => '7']);
        $tester = $this->tester(self::hostingProvider());

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('Issuer: ' . self::ISSUER, $tester->getDisplay());
        $this->assertStringContainsString('Users:  1', $tester->getDisplay());
        $this->assertStringContainsString('admin', $tester->getDisplay());
    }
}
