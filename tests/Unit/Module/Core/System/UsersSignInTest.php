<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\System;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Core\System\SignInProviders;
use Shipard\Module\Core\System\UsersViewer;
use Shipard\Tests\Fixtures\Core\Viewer\ViewerTexts;
use Shipard\Tests\Fixtures\Module\System\SignInDataSource;

/**
 * Způsoby přihlášení v detailu uživatele (#44 D4): heslo jen jako příznak
 * a za každý připojený účet poskytovatele položka s názvem z politiky
 * přihlášení zdroje dat.
 */
class UsersSignInTest extends TestCase
{
    private const TABLE = 'core_system_users';

    protected function tearDown(): void
    {
        SignInDataSource::cleanUp();
    }

    /**
     * @param list<array<string, mixed>> $identities
     * @return list<array{label: string, value: string}> položky skupiny Přihlášení
     */
    private function signIn(
        array $identities,
        bool $hasPassword = true,
        ?DataSourceConfig $dsConfig = null,
        string $language = 'cs',
    ): array {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturn([
            'id' => 5, 'login' => 'jana', 'full_name' => 'Jana Příkladová', 'email' => 'jana@example.test',
            'is_active' => 1, 'is_admin' => 0, 'is_system' => 0, 'has_password' => $hasPassword ? 1 : 0,
        ]);
        $db->method('fetchAll')->willReturnCallback(function (string $sql, mixed ...$params) use ($identities): array {
            if (str_contains($sql, 'core_system_auth_tokens')) {
                return []; // tab Pozvánky — hlídá UsersInvitationsTabTest
            }
            $this->assertStringContainsString('core_system_user_identities', $sql);
            $this->assertSame([5], $params, 'identity jen uživatele z detailu');
            return $identities;
        });

        $viewer = new UsersViewer($db, self::TABLE);
        $viewer->setConfig(ViewerTexts::config([], $language));
        $viewer->setLanguage($language);
        if ($dsConfig !== null) {
            $viewer->setDsConfig($dsConfig);
        }

        $groups = $viewer->renderDetail(5)['tabs'][0]['content']['groups'];
        $this->assertSame($language === 'cs' ? 'Přihlášení' : 'Sign-in', $groups[2]['title']);
        return $groups[2]['items'];
    }

    /** @return array<string, mixed> */
    private static function identity(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7, 'user_id' => 5, 'provider' => 'firma', 'issuer' => SignInDataSource::ISSUER,
            'subject' => 'sub-1', 'email_at_link' => 'jana@firma.example',
            'created' => '2026-12-01 09:30:00', 'last_login' => '2026-12-10 14:05:00',
        ];
    }

    public function testUserWithoutAccountsShowsPasswordOnly(): void
    {
        $this->assertSame(
            [['label' => 'Heslo', 'value' => 'nastaveno']],
            $this->signIn([], dsConfig: SignInDataSource::config()),
        );
        $this->assertSame(
            [['label' => 'Heslo', 'value' => 'nenastaveno']],
            $this->signIn([], hasPassword: false, dsConfig: SignInDataSource::config()),
        );
    }

    public function testLinkedAccountShowsProviderLabelEmailAndDates(): void
    {
        $items = $this->signIn([self::identity()], dsConfig: SignInDataSource::config());

        $this->assertCount(2, $items);
        $this->assertSame('Firemní účet', $items[1]['label']);
        $this->assertSame(
            'jana@firma.example · připojeno 01.12.2026 · poslední přihlášení 10.12.2026 14:05',
            $items[1]['value'],
        );
    }

    public function testAccountNeverUsedAndWithoutEmail(): void
    {
        $items = $this->signIn(
            [self::identity(['email_at_link' => null, 'last_login' => null])],
            dsConfig: SignInDataSource::config(),
        );

        $this->assertSame('připojeno 01.12.2026 · zatím bez přihlášení', $items[1]['value']);
    }

    public function testEachAccountHasItsOwnItem(): void
    {
        $items = $this->signIn(
            [self::identity(), self::identity(['id' => 8, 'provider' => 'google', 'email_at_link' => 'jana@gmail.example'])],
            dsConfig: SignInDataSource::config(['firma' => 'Firemní účet', 'google' => 'Google']),
        );

        $this->assertSame(['Heslo', 'Firemní účet', 'Google'], array_column($items, 'label'));
    }

    public function testProviderRemovedFromPolicyIsNamedByIdWithNote(): void
    {
        $items = $this->signIn(
            [self::identity(['provider' => 'stary'])],
            dsConfig: SignInDataSource::config(),
        );

        $this->assertSame('stary (není v nastavení přihlášení)', $items[1]['label']);
    }

    public function testWithoutDataSourceConfigProviderIsItsId(): void
    {
        $items = $this->signIn([self::identity()]);

        $this->assertSame('firma', $items[1]['label']);
    }

    public function testEnglishTexts(): void
    {
        $items = $this->signIn([self::identity()], dsConfig: SignInDataSource::config(), language: 'en');

        $this->assertSame('Password', $items[0]['label']);
        $this->assertSame('set', $items[0]['value']);
        $this->assertSame(
            'jana@firma.example · linked 2026-12-01 · last sign-in 2026-12-10 14:05',
            $items[1]['value'],
        );
    }

    public function testOverviewKeepsAccountGroupWithoutPassword(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturn([
            'id' => 5, 'login' => 'jana', 'full_name' => 'Jana Příkladová', 'email' => 'jana@example.test',
            'is_active' => 1, 'is_admin' => 1, 'is_system' => 0, 'has_password' => 1,
        ]);
        $viewer = new UsersViewer($db, self::TABLE);
        $viewer->setConfig(ViewerTexts::config([]));
        $viewer->setLanguage('cs');

        $groups = $viewer->renderDetail(5)['tabs'][0]['content']['groups'];

        $this->assertSame(['Identifikace', 'Účet', 'Přihlášení'], array_column($groups, 'title'));
        $this->assertCount(2, $groups[1]['items'], 'heslo se přestěhovalo do skupiny Přihlášení');
    }

    // --- SignInProviders ---

    public function testProviderLabelComesFromPolicy(): void
    {
        $config = SignInDataSource::config(['firma' => 'Firemní účet']);

        $this->assertSame('Firemní účet', SignInProviders::label($config, 'firma'));
        $this->assertNull(SignInProviders::label($config, 'jiny'));
        $this->assertNull(SignInProviders::label($config, ''));
        $this->assertNull(SignInProviders::label(null, 'firma'));
    }

    public function testBrokenPolicyDoesNotBreakTheOverview(): void
    {
        // Poskytovatel bez tajemství = neplatná politika (výjimka při čtení).
        $config = SignInDataSource::config(['firma' => 'Firemní účet']);
        foreach (glob(sys_get_temp_dir() . '/shpd-signin-test-*/secrets/oidc-firma.client-secret') ?: [] as $file) {
            unlink($file);
        }

        $this->assertNull(SignInProviders::label($config, 'firma'));
    }
}
