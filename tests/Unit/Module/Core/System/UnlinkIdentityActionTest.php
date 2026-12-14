<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\System;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Auth\UserIdentities;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Core\System\Actions\UnlinkIdentityAction;
use Shipard\Tests\Fixtures\Core\Auth\InMemoryAuthDb;
use Shipard\Tests\Fixtures\Core\Viewer\ViewerTexts;
use Shipard\Tests\Fixtures\Module\System\SignInDataSource;

/**
 * Akce Odpojit účet v detailu uživatele (#44 D4, D11): jen administrátor
 * (deklarace), jen uživatel s připojeným účtem, odpojení přes službu
 * identit s cestou `admin` a pojistkou posledního správce.
 */
class UnlinkIdentityActionTest extends TestCase
{
    private const TABLE = 'core_system_users';
    private const ADMIN = 900;

    private InMemoryAuthDb $db;
    private UnlinkIdentityAction $action;

    protected function setUp(): void
    {
        $this->db = InMemoryAuthDb::create();
        $this->action = new UnlinkIdentityAction();
    }

    protected function tearDown(): void
    {
        SignInDataSource::cleanUp();
    }

    private function context(?DataSourceConfig $dsConfig = null, string $language = 'cs'): RecordActionContext
    {
        return new RecordActionContext(
            self::TABLE,
            $this->db,
            ViewerTexts::config([], $language),
            $dsConfig ?? SignInDataSource::config(),
            $language,
            userId: self::ADMIN,
            isAdmin: true,
        );
    }

    private function user(array $overrides = []): int
    {
        return $this->db->addUser($overrides + [
            'login' => 'jana', 'email' => 'jana@example.test', 'password_hash' => 'hash',
            'is_active' => 1, 'is_admin' => 0,
        ]);
    }

    private function identity(int $userId, array $overrides = []): int
    {
        return $this->db->addIdentity($overrides + [
            'user_id' => $userId, 'provider' => 'firma', 'issuer' => SignInDataSource::ISSUER,
            'subject' => 'sub-' . $userId, 'email_at_link' => 'jana@firma.example',
        ]);
    }

    /** @return array<string, mixed> */
    private function record(int $userId): array
    {
        return $this->db->users[$userId];
    }

    private function unlink(int $userId, mixed $identityId): string
    {
        return $this->action->execute(
            self::TABLE,
            $this->record($userId),
            new RecordActionInput(['identity' => $identityId]),
            $this->context(),
        )->toArray()['message'];
    }

    public function testActionIsDeclaredForAdministratorsOnly(): void
    {
        $actions = JsoncParser::parseFile(dirname(__DIR__, 5) . '/modules/core/system/module.jsonc')['recordActions'];

        $this->assertCount(1, $actions);
        $this->assertSame('unlinkIdentity', $actions[0]['id']);
        $this->assertSame(self::TABLE, $actions[0]['table']);
        $this->assertSame(UnlinkIdentityAction::class, $actions[0]['class']);
        $this->assertTrue($actions[0]['admin']);
    }

    public function testActionIsOfferedOnlyWithLinkedAccount(): void
    {
        $with = $this->user();
        $without = $this->user(['login' => 'petr']);
        $this->identity($with);

        $this->assertTrue($this->action->available(self::TABLE, $this->record($with), $this->context()));
        $this->assertFalse($this->action->available(self::TABLE, $this->record($without), $this->context()));
        $this->assertFalse($this->action->available(self::TABLE, [], $this->context()));
    }

    public function testDialogOffersAccountsOfThisUserOnly(): void
    {
        $userId = $this->user();
        $other = $this->user(['login' => 'petr']);
        $first = $this->identity($userId);
        $second = $this->identity($userId, ['provider' => 'stary', 'subject' => 'sub-old', 'email_at_link' => null]);
        $this->identity($other, ['email_at_link' => 'petr@firma.example']);

        $descriptor = $this->action->describe(self::TABLE, $this->record($userId), $this->context());
        $action = $descriptor->toArray();
        $fields = $action['dialog']['fields'];

        $this->assertSame('Odpojit účet', $action['label']);
        $this->assertSame(RecordActionDescriptor::DANGER, $action['variant']);
        $this->assertNull($action['confirm']);
        $this->assertSame('Odpojit účet poskytovatele', $action['dialog']['title']);
        $this->assertSame('Odpojit', $action['dialog']['submitLabel']);

        $this->assertSame('select', $fields[0]['type']);
        $this->assertTrue($fields[0]['required']);
        $this->assertSame([
            // Název z politiky a e-mail při připojení.
            ['value' => $first, 'label' => 'Firemní účet — jana@firma.example'],
            // Poskytovatel mimo politiku = jeho id; bez e-mailu identifikátor účtu.
            ['value' => $second, 'label' => 'stary — sub-old'],
        ], $fields[0]['options']);
        $this->assertSame($first, $fields[0]['default']);

        $this->assertSame('notice', $fields[1]['type']);
        $this->assertStringContainsString('bude všude odhlášen', $fields[1]['text']);
    }

    public function testUnlinkRemovesIdentityLogsAdminEventAndSignsUserOut(): void
    {
        $userId = $this->user();
        $identityId = $this->identity($userId);
        $this->db->addSession(['user_id' => $userId, 'token_hash' => 'h1']);

        $message = $this->unlink($userId, $identityId);

        $this->assertSame('Účet je odpojený.', $message);
        $this->assertArrayNotHasKey($identityId, $this->db->identities);
        $this->assertSame([], $this->db->sessions, 'relace uživatele jsou zneplatněné');

        $event = array_values($this->db->identityEvents)[0];
        $this->assertSame(UserIdentities::EVENT_UNLINKED, $event['event']);
        $this->assertSame(UserIdentities::VIA_ADMIN, $event['via']);
        $this->assertSame(self::ADMIN, $event['actor_user_id']);
        $this->assertSame($userId, $event['user_id']);
    }

    public function testValueFromJsonMayBeString(): void
    {
        $userId = $this->user();
        $identityId = $this->identity($userId);

        $this->unlink($userId, (string) $identityId);

        $this->assertSame([], $this->db->identities);
    }

    public function testAccountOfAnotherUserIsRefused(): void
    {
        $userId = $this->user();
        $other = $this->user(['login' => 'petr']);
        $this->identity($userId);
        $foreign = $this->identity($other);

        try {
            $this->unlink($userId, $foreign);
            $this->fail('cizí účet se odpojit nesmí');
        } catch (RecordActionValidationException $e) {
            $this->assertSame(['_form' => 'Tento účet už k uživateli připojený není.'], $e->fieldErrors());
        }
        $this->assertArrayHasKey($foreign, $this->db->identities);
        $this->assertSame([], $this->db->identityEvents);
    }

    public function testAccountAlreadyUnlinkedIsReported(): void
    {
        $userId = $this->user();
        $this->identity($userId);

        $this->expectException(RecordActionValidationException::class);
        $this->unlink($userId, 999);
    }

    public function testLastSignInOfLastAdministratorIsKept(): void
    {
        $userId = $this->user(['is_admin' => 1, 'password_hash' => null]);
        $identityId = $this->identity($userId);

        try {
            $this->unlink($userId, $identityId);
            $this->fail('poslední správce nesmí přijít o poslední způsob přihlášení');
        } catch (RecordActionValidationException $e) {
            $errors = $e->fieldErrors();
            $this->assertSame(['identity'], array_keys($errors));
            $this->assertStringContainsString('posledního aktivního administrátora', $errors['identity']);
        }
        $this->assertArrayHasKey($identityId, $this->db->identities);
        $this->assertSame([], $this->db->identityEvents);
    }

    public function testEnglishTexts(): void
    {
        $userId = $this->user();
        $this->identity($userId);

        $action = $this->action->describe(self::TABLE, $this->record($userId), $this->context(language: 'en'))->toArray();

        $this->assertSame('Unlink account', $action['label']);
        $this->assertSame('Unlink', $action['dialog']['submitLabel']);
    }
}
