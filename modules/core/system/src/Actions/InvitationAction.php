<?php

declare(strict_types=1);

namespace Shipard\Module\Core\System\Actions;

use Shipard\Core\Auth\InvitationException;
use Shipard\Core\Auth\Invitations;
use Shipard\Core\I18n\CatalogText;
use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionValidationException;

/**
 * Společný základ akcí pozvánek v detailu uživatele (#220 D6): služba
 * `Core\Auth\Invitations` složená z kontextu akce, pravidlo „koho lze
 * pozvat“ pro tlačítko a texty z katalogu modulu. Logika pozvánek je ve
 * službě — akce ji jen volají a výsledek říkají slovy.
 *
 * Akce jsou jen pro administrátora (`admin` v deklaraci).
 */
abstract class InvitationAction implements RecordAction
{
    private const TEXTS = 'core.system.viewerDetailLabels';

    /**
     * @param ?\Closure $invitations `fn (RecordActionContext): Invitations` —
     *        testy podstrkují službu s vlastní frontou pošty; bez ní si ji
     *        akce složí z kontextu.
     */
    public function __construct(private readonly ?\Closure $invitations = null)
    {
    }

    /** Služba pozvánek nad zdrojem dat akce; bez konfigurace zdroje dat není. */
    protected function invitations(RecordActionContext $context): ?Invitations
    {
        if ($this->invitations !== null) {
            return ($this->invitations)($context);
        }

        return $context->dsConfig === null
            ? null
            : new Invitations($context->db, $context->dsConfig, $context->serverConfig);
    }

    /**
     * Lze uživatele pozvat? Aktivní, ne-systémový, s e-mailem — totéž
     * pravidlo vynucuje služba při provedení (`InvitationException`).
     *
     * @param array<string, mixed> $record
     */
    protected static function invitable(array $record, RecordActionContext $context): bool
    {
        return $context->dsConfig !== null
            && (int) ($record['id'] ?? 0) > 0
            && !empty($record['is_active'])
            && empty($record['is_system'])
            && trim((string) ($record['email'] ?? '')) !== '';
    }

    /**
     * Základní adresa zdroje dat z požadavku. Akce bez ní odkaz neskládá —
     * je to chyba serveru, ne odkaz bez adresy.
     */
    protected static function baseUrl(RecordActionContext $context): string
    {
        $baseUrl = trim((string) $context->baseUrl);
        if ($baseUrl === '') {
            throw new \LogicException('Invitation action needs the data source base URL in its context');
        }

        return $baseUrl;
    }

    /** Uživatele mezi vykreslením detailu a provedením pozvat přestalo jít. */
    protected static function refused(InvitationException $e, RecordActionContext $context): RecordActionValidationException
    {
        return RecordActionValidationException::form(match ($e->reason) {
            InvitationException::NO_EMAIL => self::text(
                $context,
                'invitation.refused.noEmail',
                'The user has no e-mail address.',
            ),
            InvitationException::USER_NOT_ACTIVE => self::text(
                $context,
                'invitation.refused.notActive',
                'The user is not active.',
            ),
            default => self::text($context, 'invitation.refused.notFound', 'The user no longer exists.'),
        });
    }

    /** @param array<string, scalar> $params */
    protected static function text(RecordActionContext $context, string $key, string $fallback, array $params = []): string
    {
        $catalog = $context->config?->cfgItem(self::TEXTS);
        return CatalogText::resolve(is_array($catalog) ? ($catalog['texts'] ?? null) : null, $key, $fallback, $params);
    }
}
