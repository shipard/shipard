<?php

declare(strict_types=1);

namespace Shipard\Module\Core\System\Actions;

use Shipard\Core\Auth\LastAdminLoginException;
use Shipard\Core\Auth\UserIdentities;
use Shipard\Core\Auth\UserIdentityNotFoundException;
use Shipard\Core\I18n\CatalogText;
use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionDialog;
use Shipard\Core\RecordAction\RecordActionField;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Core\System\SignInProviders;

/**
 * Akce **Odpojit účet** v detailu uživatele (#44 D4, D11): administrátor
 * odpojí účet poskytovatele přihlášení. Odpojení provádí služba
 * `UserIdentities::unlink()` — smaže identitu, zapíše událost s cestou
 * `admin` a zneplatní relace uživatele; stejná služba jako příkaz
 * `user-identity-unlink`. Poslednímu aktivnímu administrátorovi poslední
 * způsob přihlášení nevezme — služba odmítne a dialog to řekne u pole.
 *
 * Jen pro administrátora (`admin` v deklaraci) a jen u uživatele s aspoň
 * jedním připojeným účtem.
 */
class UnlinkIdentityAction implements RecordAction
{
    private const FIELD = 'identity';
    private const TEXTS = 'core.system.viewerDetailLabels';

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->identities($record, $context) !== [];
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $options = [];
        foreach ($this->identities($record, $context) as $identity) {
            $options[] = ['value' => (int) $identity['id'], 'label' => $this->optionLabel($identity, $context)];
        }

        return new RecordActionDescriptor(
            self::text($context, 'unlink.label', 'Unlink account'),
            RecordActionDescriptor::DANGER,
            dialog: new RecordActionDialog(
                self::text($context, 'unlink.title', 'Unlink a provider account'),
                [
                    RecordActionField::select(
                        self::FIELD,
                        self::text($context, 'unlink.identity', 'Account'),
                        $options,
                        required: true,
                        // Povinný výběr nemá prázdnou volbu — první účet je
                        // předvybraný, aby hodnota odpovídala tomu, co je vidět.
                        default: $options[0]['value'],
                    ),
                    RecordActionField::notice('signOut', self::text(
                        $context,
                        'unlink.notice',
                        'The user will no longer be able to sign in with this account and will be signed out everywhere. The account can be linked again with a new invitation.',
                    )),
                ],
                submitLabel: self::text($context, 'unlink.submit', 'Unlink'),
            ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $identityId = (int) $input->value(self::FIELD);
        $service = new UserIdentities($context->db);

        // Identita musí patřit uživateli, v jehož detailu akce běží —
        // id z dialogu samo o sobě nestačí.
        $identity = $service->find($identityId);
        if ($identity === null || (int) $identity['user_id'] !== (int) ($record['id'] ?? 0)) {
            throw RecordActionValidationException::form(
                self::text($context, 'unlink.gone', 'This account is no longer linked to the user.'),
            );
        }

        try {
            $service->unlink($identityId, UserIdentities::VIA_ADMIN, $context->userId);
        } catch (LastAdminLoginException) {
            throw RecordActionValidationException::field(self::FIELD, self::text(
                $context,
                'unlink.lastAdmin',
                'This is the only way the last active administrator can sign in. Set a password for them or make another user an administrator first.',
            ));
        } catch (UserIdentityNotFoundException) {
            // Mezi kontrolou a odpojením ji odpojil někdo jiný.
            throw RecordActionValidationException::form(
                self::text($context, 'unlink.gone', 'This account is no longer linked to the user.'),
            );
        }

        return RecordActionResult::success(self::text($context, 'unlink.done', 'The account has been unlinked.'));
    }

    /** @return list<array<string, mixed>> připojené účty uživatele */
    private function identities(array $record, RecordActionContext $context): array
    {
        $userId = (int) ($record['id'] ?? 0);
        return $userId > 0 ? (new UserIdentities($context->db))->listForUser($userId) : [];
    }

    /**
     * Popisek účtu v nabídce: název poskytovatele z politiky (jinak jeho
     * id) a e-mail při připojení; bez e-mailu identifikátor účtu
     * u poskytovatele, aby šly rozeznat dva účty téhož poskytovatele.
     */
    private function optionLabel(array $identity, RecordActionContext $context): string
    {
        $providerId = (string) ($identity['provider'] ?? '');
        $email = trim((string) ($identity['email_at_link'] ?? ''));

        return self::text($context, 'unlink.option', '{provider} — {account}', [
            'provider' => SignInProviders::label($context->dsConfig, $providerId) ?? $providerId,
            'account'  => $email !== '' ? $email : (string) ($identity['subject'] ?? ''),
        ]);
    }

    /** @param array<string, scalar> $params */
    private static function text(RecordActionContext $context, string $key, string $fallback, array $params = []): string
    {
        $catalog = $context->config?->cfgItem(self::TEXTS);
        return CatalogText::resolve(is_array($catalog) ? ($catalog['texts'] ?? null) : null, $key, $fallback, $params);
    }
}
