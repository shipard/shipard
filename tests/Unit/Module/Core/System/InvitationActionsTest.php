<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Auth\AuthTokenService;
use Shipard\Core\Auth\Invitations;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Core\System\Actions\CreateInvitationLinkAction;
use Shipard\Module\Core\System\Actions\RevokeInvitationAction;
use Shipard\Module\Core\System\Actions\SendInvitationAction;
use Shipard\Module\Core\System\InvitationDeliveryListener;
use Shipard\Tests\Fixtures\Core\Auth\InMemoryAuthDb;
use Shipard\Tests\Fixtures\Core\Auth\InvitationQueue;
use Shipard\Tests\Fixtures\Core\Viewer\ViewerTexts;

/**
 * Akce pozvánek v detailu uživatele (#220 D2–D4, D6): Poslat pozvánku
 * (upozornění a výsledek podle pojistky pošty), Vytvořit odkaz pozvánky
 * (odkaz v obsahu výsledku) a Zrušit pozvánku. Logiku nese služba
 * `Invitations` (`InvitationsTest`) — tady jde o dostupnost, potvrzení
 * a znění výsledků.
 */
class InvitationActionsTest extends TestCase
{
    private const TABLE = 'core_system_users';
    private const DS_ID = 'abcd-efgh-ijkl-mnop';
    private const BASE_URL = 'https://firma.example.test';

    private const REDIRECT = ['mode' => 'redirect', 'redirectTo' => 'test@shipard.example'];
    private const DROP = ['mode' => 'drop'];

    private InMemoryAuthDb $db;
    private InvitationQueue $queue;
    private string $dir;
    private int $adminId;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/shpd-invitation-actions-test-' . uniqid();
        mkdir($this->dir . '/ds/config', 0755, true);

        $this->db = InMemoryAuthDb::create();
        $this->queue = InvitationQueue::create();
        $this->queue->listener = new InvitationDeliveryListener($this->db);
        $this->adminId = $this->addUser(['login' => 'admin', 'full_name' => 'Anna Správcová', 'is_admin' => 1]);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/ds/config/main.json');
        @unlink($this->dir . '/server.json');
        @rmdir($this->dir . '/ds/config');
        @rmdir($this->dir . '/ds');
        @rmdir($this->dir);
    }

    /** @param array<string, mixed> $row */
    private function addUser(array $row = []): int
    {
        return $this->db->addUser($row + [
            'login' => 'novy', 'email' => 'novy@example.com', 'full_name' => 'Nový Uživatel',
            'is_active' => 1, 'is_admin' => 0, 'is_system' => 0, 'password_hash' => null,
        ]);
    }

    /** @return array<string, mixed> holý řádek tabulky, jak ho akce dostává */
    private function record(int $userId): array
    {
        return $this->db->users[$userId];
    }

    /**
     * Kontext akce nad produkčním serverem s danou pojistkou pošty.
     *
     * @param ?array<string, mixed> $serverSafety sekce `mail.safety` serveru
     */
    private function context(
        ?array $serverSafety = null,
        ?string $baseUrl = self::BASE_URL,
        string $language = 'cs',
    ): RecordActionContext {
        file_put_contents($this->dir . '/ds/config/main.json', json_encode([
            'id'              => self::DS_ID,
            'name'            => 'Test DS',
            'database_name'   => 'test_db',
            'database_user'   => 'test_user',
            'created'         => '2026-01-01 00:00:00',
            'defaultLanguage' => 'cs',
        ]));
        file_put_contents($this->dir . '/server.json', json_encode([
            'host' => 'localhost', 'port' => 3306, 'admin_user' => 'x', 'admin_password' => 'x',
            'mode' => 'production',
        ] + ($serverSafety === null ? [] : ['mail' => ['safety' => $serverSafety]])));

        $dsConfig = new DataSourceConfig($this->dir . '/ds');
        $serverConfig = new ServerConfig($this->dir . '/server.json');
        $serverConfig->load();
        $this->queue->safety = MailSafetyConfig::forDataSource(MailSafetyConfig::forServer($serverConfig), $dsConfig);

        return new RecordActionContext(
            self::TABLE,
            $this->db,
            ViewerTexts::config([], $language),
            $dsConfig,
            $language,
            userId: $this->adminId,
            isAdmin: true,
            serverConfig: $serverConfig,
            baseUrl: $baseUrl,
        );
    }

    /**
     * Akce se službou pozvánek nad testovací frontou pošty.
     *
     * @template T of RecordAction
     * @param class-string<T> $class
     * @return T
     */
    private function action(string $class): RecordAction
    {
        return new $class(fn (RecordActionContext $context): Invitations => new Invitations(
            $this->db,
            $context->dsConfig,
            $context->serverConfig,
            $this->queue,
        ));
    }

    /** @param class-string<RecordAction> $class */
    private function execute(string $class, int $userId, RecordActionContext $context): RecordActionResult
    {
        return $this->action($class)->execute(self::TABLE, $this->record($userId), new RecordActionInput([]), $context);
    }

    /** @param class-string<RecordAction> $class */
    private function formError(string $class, int $userId, RecordActionContext $context): string
    {
        try {
            $this->execute($class, $userId, $context);
        } catch (RecordActionValidationException $e) {
            return $e->fieldErrors()[RecordActionValidationException::FORM] ?? '';
        }
        $this->fail('Akce měla skončit chybou formuláře');
    }

    // ── deklarace ───────────────────────────────────────────────────────────

    public function testActionsAreDeclaredForAdministratorsBeforeUnlink(): void
    {
        $declared = JsoncParser::parseFile(dirname(__DIR__, 5) . '/modules/core/system/module.jsonc')['recordActions'];
        $byId = array_column($declared, null, 'id');

        $expected = [
            'sendInvitation'       => SendInvitationAction::class,
            'createInvitationLink' => CreateInvitationLinkAction::class,
            'revokeInvitation'     => RevokeInvitationAction::class,
        ];
        foreach ($expected as $id => $class) {
            $this->assertSame($class, $byId[$id]['class']);
            $this->assertSame(self::TABLE, $byId[$id]['table']);
            $this->assertTrue($byId[$id]['admin'], "{$id} jen pro administrátora");
            $this->assertLessThan($byId['unlinkIdentity']['order'], $byId[$id]['order']);
        }
        $this->assertSame(
            ['sendInvitation', 'createInvitationLink', 'revokeInvitation', 'unlinkIdentity'],
            array_keys(array_column($declared, 'order', 'id')),
        );
        $orders = array_column($declared, 'order');
        $sorted = $orders;
        sort($sorted);
        $this->assertSame($sorted, $orders, 'pořadí tlačítek = pořadí deklarace');
    }

    public function testActionsNeedNoConstructorArguments(): void
    {
        foreach ([SendInvitationAction::class, CreateInvitationLinkAction::class, RevokeInvitationAction::class] as $class) {
            $this->assertInstanceOf(RecordAction::class, new $class());
        }
    }

    // ── dostupnost ──────────────────────────────────────────────────────────

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function users(): array
    {
        return [
            'aktivní s e-mailem' => [[], true],
            'neaktivní'          => [['is_active' => 0], false],
            'systémový'          => [['is_system' => 1], false],
            'bez e-mailu'        => [['email' => null], false],
            'prázdný e-mail'     => [['email' => '  '], false],
        ];
    }

    /** @param array<string, mixed> $row */
    #[DataProvider('users')]
    public function testInvitationIsOfferedOnlyForAUserWhoCanBeInvited(array $row, bool $expected): void
    {
        $record = $this->record($this->addUser($row));
        $context = $this->context();

        foreach ([SendInvitationAction::class, CreateInvitationLinkAction::class] as $class) {
            $this->assertSame($expected, $this->action($class)->available(self::TABLE, $record, $context), $class);
        }
    }

    public function testInvitationIsNotOfferedWithoutARecordId(): void
    {
        $this->assertFalse($this->action(SendInvitationAction::class)->available(
            self::TABLE,
            ['is_active' => 1, 'email' => 'novy@example.com'],
            $this->context(),
        ));
    }

    public function testRevokeIsOfferedOnlyWithAPendingInvitation(): void
    {
        $userId = $this->addUser();
        $context = $this->context();
        $revoke = $this->action(RevokeInvitationAction::class);

        $this->assertFalse($revoke->available(self::TABLE, $this->record($userId), $context));

        $this->execute(CreateInvitationLinkAction::class, $userId, $context);
        $this->assertTrue($revoke->available(self::TABLE, $this->record($userId), $context));

        // Účet mezitím někdo vypnul — pozvánku jde zrušit dál.
        $this->db->users[$userId]['is_active'] = 0;
        $this->assertTrue($revoke->available(self::TABLE, $this->record($userId), $context));

        $this->execute(RevokeInvitationAction::class, $userId, $context);
        $this->assertFalse($revoke->available(self::TABLE, $this->record($userId), $context));
    }

    // ── Poslat pozvánku: upozornění předem ──────────────────────────────────

    public function testSendHasNoConfirmWhenTheSafetyDoesNothing(): void
    {
        $action = $this->action(SendInvitationAction::class)
            ->describe(self::TABLE, $this->record($this->addUser()), $this->context())
            ->toArray();

        $this->assertSame('Poslat pozvánku', $action['label']);
        $this->assertSame(RecordActionDescriptor::SECONDARY, $action['variant']);
        $this->assertNull($action['confirm']);
        $this->assertNull($action['dialog']);
    }

    public function testSendWarnsThatTheSafetyHoldsMailBack(): void
    {
        $action = $this->action(SendInvitationAction::class)
            ->describe(self::TABLE, $this->record($this->addUser()), $this->context(self::DROP))
            ->toArray();

        $this->assertSame(
            'Pojistka pošty na tomto zdroji dat poštu zadržuje. Pozvánka uživateli nedorazí.'
            . ' Odkaz můžete vytvořit akcí Vytvořit odkaz pozvánky a předat ho jinak.',
            $action['confirm'],
        );
    }

    public function testSendWarnsWhereTheSafetyRedirects(): void
    {
        $action = $this->action(SendInvitationAction::class)
            ->describe(self::TABLE, $this->record($this->addUser()), $this->context(self::REDIRECT))
            ->toArray();

        $this->assertSame('Pojistka pošty pozvánku přesměruje na test@shipard.example.', $action['confirm']);
    }

    public function testSendDoesNotWarnForAnAllowedAddress(): void
    {
        $safety = ['mode' => 'allowlist', 'allow' => ['@example.com']];
        $allowed = $this->action(SendInvitationAction::class)
            ->describe(self::TABLE, $this->record($this->addUser()), $this->context($safety));
        $other = $this->action(SendInvitationAction::class)->describe(
            self::TABLE,
            $this->record($this->addUser(['login' => 'jiny', 'email' => 'jiny@jinde.example'])),
            $this->context($safety),
        );

        $this->assertNull($allowed->confirm);
        $this->assertNotNull($other->confirm, 'adresa mimo seznam se zadrží');
    }

    // ── Poslat pozvánku: výsledek ───────────────────────────────────────────

    /** @return array<string, array{?array<string, mixed>, bool, string, string}> */
    public static function deliveries(): array
    {
        return [
            'odesláno' => [null, false, 'success', 'Pozvánka byla odeslána na novy@example.com.'],
            'přesměrováno' => [self::REDIRECT, false, 'info', 'Pojistka pošty pozvánku přesměrovala na test@shipard.example.'],
            'zachyceno' => [
                self::DROP, false, 'warning',
                'Pojistka pošty pozvánku zachytila, uživateli nedorazí. Použijte Vytvořit odkaz pozvánky.',
            ],
            've frontě' => [null, true, 'info', 'Pozvánka čeká ve frontě odchozí pošty.'],
        ];
    }

    /** @param ?array<string, mixed> $safety */
    #[DataProvider('deliveries')]
    public function testSendSaysWhatHappenedToTheInvitation(?array $safety, bool $queueHolds, string $level, string $message): void
    {
        $userId = $this->addUser();
        $context = $this->context($safety);
        $this->queue->holds = $queueHolds;

        $result = $this->execute(SendInvitationAction::class, $userId, $context);

        $this->assertSame(['message' => $message, 'level' => $level], $result->toArray());
        $this->assertCount(1, $this->queue->queued);
        $this->assertStringContainsString(self::BASE_URL . '/app/?auth_action=invite&token=', (string) $this->queue->queued[0]->bodyText);
        $this->assertNotNull((new AuthTokenService($this->db))->pending($userId, AuthTokenService::PURPOSE_INVITE));
    }

    public function testSendRecordsWhoSentTheInvitation(): void
    {
        $userId = $this->addUser();
        $this->execute(SendInvitationAction::class, $userId, $this->context());

        $history = (new AuthTokenService($this->db))->history($userId, AuthTokenService::PURPOSE_INVITE);
        $this->assertSame($this->adminId, $history[0]['created_by']);
        $this->assertSame(AuthTokenService::CHANNEL_EMAIL, $history[0]['channel']);
    }

    public function testSendWithoutOutboundMailIsAFormErrorAndIssuesNothing(): void
    {
        $userId = $this->addUser();
        $this->queue->rejects = true;

        $this->assertSame(
            'Odchozí pošta není na tomto zdroji dat nastavená, pozvánku nejde poslat.'
            . ' Můžete místo toho vytvořit odkaz pozvánky.',
            $this->formError(SendInvitationAction::class, $userId, $this->context()),
        );
        $this->assertSame([], $this->db->authTokens);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refusals(): array
    {
        return [
            'vypnutý'     => [['is_active' => 0], 'Uživatel není aktivní.'],
            'bez e-mailu' => [['email' => ''], 'Uživatel nemá e-mail.'],
        ];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('refusals')]
    public function testUserChangedSinceTheDetailWasRenderedIsAFormError(array $change, string $message): void
    {
        $userId = $this->addUser();
        $context = $this->context();
        $stale = $this->record($userId);
        $this->db->users[$userId] = $change + $this->db->users[$userId];

        foreach ([SendInvitationAction::class, CreateInvitationLinkAction::class] as $class) {
            try {
                $this->action($class)->execute(self::TABLE, $stale, new RecordActionInput([]), $context);
                $this->fail('Akce měla skončit chybou formuláře');
            } catch (RecordActionValidationException $e) {
                $this->assertSame($message, $e->fieldErrors()[RecordActionValidationException::FORM]);
            }
        }
        $this->assertSame([], $this->db->authTokens);
        $this->assertSame([], $this->queue->queued);
    }

    // ── Vytvořit odkaz pozvánky ─────────────────────────────────────────────

    public function testCreateLinkAsksBecauseItReplacesThePendingInvitation(): void
    {
        $action = $this->action(CreateInvitationLinkAction::class)
            ->describe(self::TABLE, $this->record($this->addUser()), $this->context(self::DROP))
            ->toArray();

        $this->assertSame('Vytvořit odkaz pozvánky', $action['label']);
        $this->assertSame(
            'Vytvoří se nový odkaz pozvánky; předchozí čekající pozvánka přestane platit.',
            $action['confirm'],
        );
    }

    public function testCreateLinkShowsTheLinkOnceInTheResultContent(): void
    {
        $userId = $this->addUser();
        // Pojistka pošty odkaz nezajímá — mail se neposílá.
        $result = $this->execute(CreateInvitationLinkAction::class, $userId, $this->context(self::DROP))->toArray();

        $this->assertSame('success', $result['level']);
        $this->assertSame('Odkaz pozvánky je vytvořený.', $result['message']);
        $this->assertCount(2, $result['content']);

        [$code, $notice] = $result['content'];
        $this->assertSame('code', $code['type']);
        $this->assertTrue($code['copy']);
        $this->assertMatchesRegularExpression(
            '~^' . preg_quote(self::BASE_URL, '~') . '/app/\?auth_action=invite&token=shpd_pt_[A-Za-z0-9_-]+$~',
            $code['text'],
        );

        $pending = (new AuthTokenService($this->db))->pending($userId, AuthTokenService::PURPOSE_INVITE);
        $this->assertSame(AuthTokenService::CHANNEL_LINK, $pending['channel']);
        $expires = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $pending['expires']);
        $this->assertSame('notice', $notice['type']);
        $this->assertSame('warning', $notice['tone']);
        $this->assertSame(
            'Odkaz platí do ' . $expires->format('d.m.Y H:i') . ' a jde použít jednou. Kdo ho má, získá přístup'
            . ' k účtu — pošlete ho jen uživateli. Odkaz se už nikde znovu nezobrazí.',
            $notice['text'],
        );

        $this->assertSame([], $this->queue->queued, 'odkaz mail neposílá');
        $token = substr($code['text'], strpos($code['text'], 'token=') + 6);
        $this->assertNotNull((new AuthTokenService($this->db))->find($token, [AuthTokenService::PURPOSE_INVITE]));
    }

    public function testCreateLinkReplacesThePreviousInvitation(): void
    {
        $userId = $this->addUser();
        $context = $this->context();
        $this->execute(SendInvitationAction::class, $userId, $context);
        $this->execute(CreateInvitationLinkAction::class, $userId, $context);

        $history = (new AuthTokenService($this->db))->history($userId, AuthTokenService::PURPOSE_INVITE);
        $this->assertCount(2, $history);
        $replaced = array_values(array_filter($history, static fn (array $row): bool => $row['revoked_at'] !== null));
        $this->assertCount(1, $replaced);
        $this->assertSame(AuthTokenService::REASON_REPLACED, $replaced[0]['revoke_reason']);
        $this->assertSame(AuthTokenService::CHANNEL_EMAIL, $replaced[0]['channel']);
    }

    public function testLinkDateFollowsTheLanguage(): void
    {
        $result = $this->execute(CreateInvitationLinkAction::class, $this->addUser(), $this->context(language: 'en'))->toArray();

        $this->assertSame('The invitation link has been created.', $result['message']);
        $this->assertMatchesRegularExpression(
            '~^The link is valid until \d{4}-\d{2}-\d{2} \d{2}:\d{2} and can be used once\.~',
            $result['content'][1]['text'],
        );
    }

    /** @return array<string, array{class-string<RecordAction>}> */
    public static function linkBuildingActions(): array
    {
        return [
            'e-mailem' => [SendInvitationAction::class],
            'odkazem'  => [CreateInvitationLinkAction::class],
        ];
    }

    /** @param class-string<RecordAction> $class */
    #[DataProvider('linkBuildingActions')]
    public function testWithoutTheBaseUrlNoInvitationIsIssued(string $class): void
    {
        $userId = $this->addUser();

        try {
            $this->execute($class, $userId, $this->context(baseUrl: null));
            $this->fail('Bez adresy zdroje dat akce odkaz neskládá');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('base URL', $e->getMessage());
        }
        $this->assertSame([], $this->db->authTokens);
        $this->assertSame([], $this->queue->queued);
    }

    // ── Zrušit pozvánku ─────────────────────────────────────────────────────

    public function testRevokeIsADangerActionWithAConfirm(): void
    {
        $action = $this->action(RevokeInvitationAction::class)
            ->describe(self::TABLE, $this->record($this->addUser()), $this->context())
            ->toArray();

        $this->assertSame('Zrušit pozvánku', $action['label']);
        $this->assertSame(RecordActionDescriptor::DANGER, $action['variant']);
        $this->assertSame(
            'Pozvánka přestane platit. Odkaz z e-mailu ani předaný odkaz už nepůjde použít.',
            $action['confirm'],
        );
    }

    public function testRevokeEndsThePendingInvitation(): void
    {
        $userId = $this->addUser();
        $context = $this->context();
        $link = $this->execute(CreateInvitationLinkAction::class, $userId, $context)->toArray()['content'][0]['text'];
        $token = substr($link, strpos($link, 'token=') + 6);

        $result = $this->execute(RevokeInvitationAction::class, $userId, $context);

        $this->assertSame(['message' => 'Pozvánka je zrušená.', 'level' => 'success'], $result->toArray());
        $tokens = new AuthTokenService($this->db);
        $this->assertNull($tokens->find($token, [AuthTokenService::PURPOSE_INVITE]), 'odkaz už neplatí');
        $history = $tokens->history($userId, AuthTokenService::PURPOSE_INVITE);
        $this->assertSame(AuthTokenService::REASON_REVOKED, $history[0]['revoke_reason']);
        $this->assertSame($this->adminId, $history[0]['revoked_by']);
    }

    public function testRevokeWithNothingPendingIsAFormError(): void
    {
        $this->assertSame(
            'Uživatel už žádnou čekající pozvánku nemá.',
            $this->formError(RevokeInvitationAction::class, $this->addUser(), $this->context()),
        );
    }
}
