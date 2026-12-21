<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\System;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleUiExtensions;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Core\System\UsersViewer;
use Shipard\Tests\Fixtures\Core\Viewer\ViewerTexts;
use Shipard\Tests\Fixtures\Module\System\SignInDataSource;

/**
 * Tab Pozvánky v detailu uživatele (#220 D4): historie pozvánek bez
 * odkazu — sloupce, kanál, doručení a stav odvozený z řádku evidence,
 * včetně řádků z doby před evidencí. Viewer vlastní akce detailu nemá.
 */
class UsersInvitationsTabTest extends TestCase
{
    private const TABLE = 'core_system_users';

    /** Detail s akcemi záznamu modulu `core.system` pro správce. */
    private bool $withModuleActions = false;
    private ?string $serverFile = null;

    protected function tearDown(): void
    {
        SignInDataSource::cleanUp();
        if ($this->serverFile !== null) {
            @unlink($this->serverFile);
        }
    }

    /**
     * @param list<array<string, mixed>> $history řádky evidence, jak je vrací `AuthTokenService::history()`
     * @param array<string, mixed> $user
     * @return array<string, mixed> detail uživatele
     */
    private function detail(array $history, array $user = [], string $language = 'cs'): array
    {
        $pending = array_values(array_filter($history, static fn (array $row): bool
            => $row['used_at'] === null && $row['revoked_at'] === null && (string) $row['expires'] > '2026-12-21'))[0] ?? null;

        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturnCallback(static fn (string $sql): ?array
            => str_contains($sql, 'core_system_auth_tokens')
                ? $pending   // AuthTokenService::pending() — akce Zrušit pozvánku
                : $user + [
                    'id' => 5, 'login' => 'jana', 'full_name' => 'Jana Příkladová', 'email' => 'jana@example.test',
                    'is_active' => 1, 'is_admin' => 0, 'is_system' => 0, 'has_password' => 0,
                ]);
        $db->method('fetchAll')->willReturnCallback(function (string $sql, mixed ...$params) use ($history): array {
            if (str_contains($sql, 'core_system_auth_tokens')) {
                $this->assertSame([5, 'invite'], $params, 'pozvánky jen uživatele z detailu');
                $this->assertStringNotContainsString('token_hash', $sql, 'hash tokenu se do detailu nečte');
                return $history;
            }
            return [];
        });

        $viewer = new UsersViewer($db, self::TABLE);
        $viewer->setConfig(ViewerTexts::config([], $language));
        $viewer->setLanguage($language);
        if ($this->withModuleActions) {
            $viewer->setDsConfig(SignInDataSource::config());
            $viewer->setUiExtensions(ModuleUiExtensions::fromModules([ModuleDefinition::fromArray(
                JsoncParser::parseFile(dirname(__DIR__, 5) . '/modules/core/system/module.jsonc'),
            )]));
            $viewer->setRecordActionUser(1, true, $this->serverConfig());
        }

        return $viewer->renderDetail(5);
    }

    /** Produkční server bez pojistky pošty — akce se nesmí ptát skutečného `server.json`. */
    private function serverConfig(): ServerConfig
    {
        $this->serverFile = sys_get_temp_dir() . '/shpd-users-invitations-' . uniqid() . '.json';
        file_put_contents($this->serverFile, json_encode([
            'host' => 'localhost', 'port' => 3306, 'admin_user' => 'x', 'admin_password' => 'x', 'mode' => 'production',
        ]));
        $config = new ServerConfig($this->serverFile);
        $config->load();

        return $config;
    }

    /** @return array<string, mixed> řádek evidence pozvánky e-mailem, která čeká */
    private static function invitation(array $overrides = []): array
    {
        return $overrides + [
            'id' => 12, 'created' => '2026-12-21T09:30:00', 'created_by' => 1, 'created_by_name' => 'Anna Správcová',
            'channel' => 'email', 'delivery' => 'sent', 'delivery_at' => '2026-12-21T09:30:01',
            'expires' => '2099-12-28T09:30:00',
            'used_at' => null, 'used_via' => null, 'revoked_at' => null, 'revoked_by' => null, 'revoke_reason' => null,
        ];
    }

    /** @return array<string, mixed> jediný řádek tabu pro daný řádek evidence */
    private function row(array $overrides): array
    {
        return $this->detail([self::invitation($overrides)])['tabs'][1]['content']['rows'][0];
    }

    public function testInvitationsIsTheSecondTab(): void
    {
        $tabs = $this->detail([self::invitation()])['tabs'];

        $this->assertSame(['overview', 'invitations'], array_column($tabs, 'id'));
        $this->assertSame('Pozvánky', $tabs[1]['label']);
        $this->assertSame('Invitations', $this->detail([], language: 'en')['tabs'][1]['label']);
    }

    public function testUserWithoutInvitationsShowsAnEmptyState(): void
    {
        $this->assertSame(
            ['type' => 'empty', 'text' => 'Uživatel zatím nedostal žádnou pozvánku.'],
            $this->detail([])['tabs'][1]['content'],
        );
    }

    public function testInactiveUserKeepsTheHistory(): void
    {
        $content = $this->detail([self::invitation()], ['is_active' => 0])['tabs'][1]['content'];

        $this->assertSame('table', $content['type']);
        $this->assertCount(1, $content['rows']);
    }

    public function testTableShowsWhenWhoHowAndUntilWhen(): void
    {
        $content = $this->detail([self::invitation()])['tabs'][1]['content'];

        $this->assertSame(
            ['Vytvořeno', 'Vytvořil', 'Kanál', 'Doručení', 'Platí do', 'Stav'],
            array_column($content['columns'], 'label'),
        );
        $this->assertSame([
            'created'   => '21.12.2026 09:30',
            'createdBy' => 'Anna Správcová',
            'channel'   => 'E-mail',
            'delivery'  => 'Odesláno',
            'expires'   => '28.12.2099 09:30',
            'state'     => 'Čeká',
        ], $content['rows'][0]);
        $this->assertSame(
            array_column($content['columns'], 'id'),
            array_keys($content['rows'][0]),
            'řádek nese jen sloupce tabulky — žádný odkaz ani id tokenu',
        );
    }

    public function testRowsKeepTheOrderOfTheHistory(): void
    {
        $content = $this->detail([
            self::invitation(['id' => 13, 'created' => '2026-12-22T10:00:00', 'channel' => 'link', 'delivery' => null]),
            self::invitation(['id' => 12, 'revoked_at' => '2026-12-22T10:00:00', 'revoke_reason' => 'replaced']),
        ])['tabs'][1]['content'];

        $this->assertSame(['22.12.2026 10:00', '21.12.2026 09:30'], array_column($content['rows'], 'created'));
        $this->assertSame(['Čeká', 'Nahrazená'], array_column($content['rows'], 'state'));
    }

    public function testDeliveryOfEachOutcome(): void
    {
        $expected = [
            'sent' => 'Odesláno', 'redirected' => 'Přesměrováno', 'dropped' => 'Zachyceno pojistkou',
            'queued' => 'Ve frontě', 'failed' => 'Selhalo',
        ];
        foreach ($expected as $delivery => $label) {
            $this->assertSame($label, $this->row(['delivery' => $delivery])['delivery']);
        }
    }

    public function testLinkHasNoDelivery(): void
    {
        $row = $this->row(['channel' => 'link', 'delivery' => null]);

        $this->assertSame('Odkaz', $row['channel']);
        $this->assertNull($row['delivery'], 'frontend ukáže „—“');
    }

    public function testStateIsDerivedFromTheRow(): void
    {
        $used = ['used_at' => '2026-12-22T08:00:00'];
        $revoked = ['revoked_at' => '2026-12-22T08:00:00'];

        $this->assertSame('Čeká', $this->row([])['state']);
        $this->assertSame('Přijata — heslem', $this->row($used + ['used_via' => 'password'])['state']);
        $this->assertSame('Přijata — účtem poskytovatele', $this->row($used + ['used_via' => 'identity'])['state']);
        $this->assertSame('Nahrazená', $this->row($revoked + ['revoke_reason' => 'replaced'])['state']);
        $this->assertSame('Zrušená', $this->row($revoked + ['revoke_reason' => 'revoked'])['state']);
        $this->assertSame('Prošlá', $this->row(['expires' => '2020-01-08T09:30:00'])['state']);
        // Přijetí má přednost před koncem platnosti, zrušení taky.
        $this->assertSame(
            'Přijata — heslem',
            $this->row($used + ['used_via' => 'password', 'expires' => '2020-01-08T09:30:00'])['state'],
        );
        $this->assertSame(
            'Zrušená',
            $this->row($revoked + ['revoke_reason' => 'revoked', 'expires' => '2020-01-08T09:30:00'])['state'],
        );
    }

    public function testRowFromBeforeTheEvidenceShowsDashes(): void
    {
        // Token vydaný před #220: bez vydavatele, kanálu, doručení i způsobu přijetí.
        $old = ['created_by' => null, 'created_by_name' => null, 'channel' => null, 'delivery' => null, 'delivery_at' => null];

        $accepted = $this->row($old + ['used_at' => '2026-11-02T08:00:00']);
        $this->assertNull($accepted['createdBy']);
        $this->assertNull($accepted['channel']);
        $this->assertNull($accepted['delivery']);
        $this->assertSame('Přijata', $accepted['state']);

        $this->assertSame('Prošlá', $this->row($old + ['expires' => '2026-11-08T09:30:00'])['state']);
    }

    public function testTextsFollowTheLanguage(): void
    {
        $content = $this->detail([self::invitation(['delivery' => 'dropped'])], language: 'en')['tabs'][1]['content'];

        $this->assertSame(
            ['Created', 'Created by', 'Channel', 'Delivery', 'Valid until', 'State'],
            array_column($content['columns'], 'label'),
        );
        $this->assertSame('Held back by the mail safety', $content['rows'][0]['delivery']);
        $this->assertSame('Pending', $content['rows'][0]['state']);
        $this->assertSame('2026-12-21 09:30', $content['rows'][0]['created']);
    }

    public function testViewerHasNoActionsOfItsOwn(): void
    {
        // Poslat pozvánku a další jsou akce záznamu modulu (`recordActions`);
        // bez registru rozšíření detail žádnou akci nenese.
        $this->assertSame([], $this->detail([self::invitation()])['actions'] ?? []);
    }

    public function testDetailOffersInvitationActionsOfTheModuleInOrder(): void
    {
        $this->withModuleActions = true;

        $actions = $this->detail([self::invitation()])['actions'];
        $this->assertSame(
            ['core.system.sendInvitation', 'core.system.createInvitationLink', 'core.system.revokeInvitation'],
            array_column($actions, 'id'),
        );
        $this->assertSame(
            ['Poslat pozvánku', 'Vytvořit odkaz pozvánky', 'Zrušit pozvánku'],
            array_column($actions, 'label'),
        );
        $this->assertSame(['record_action'], array_values(array_unique(array_column($actions, 'kind'))));
        $this->assertNull($actions[0]['confirm'], 'bez pojistky pošty se pozvánka posílá bez potvrzení');

        // Bez čekající pozvánky není co rušit; neaktivního uživatele pozvat nejde.
        $this->assertSame(
            ['core.system.sendInvitation', 'core.system.createInvitationLink'],
            array_column($this->detail([])['actions'], 'id'),
        );
        $this->assertSame(
            ['core.system.revokeInvitation'],
            array_column($this->detail([self::invitation()], ['is_active' => 0])['actions'], 'id'),
        );
        $this->assertSame([], $this->detail([], ['is_active' => 0])['actions'] ?? []);
    }
}
