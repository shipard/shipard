<?php

declare(strict_types=1);

namespace Shipard\Core\Auth;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Mail\MailOutboxService;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Mail\MailSafetyGuard;
use Shipard\Core\Mail\MailSafetyResult;
use Shipard\Core\Mail\MailServiceFactory;
use Shipard\Core\Mail\MailTemplate;
use Shipard\Core\Mail\OutboundMessage;
use Shipard\Core\Settings\DataSourceName;
use Symfony\Component\Mime\Email;

/**
 * Pozvánky uživatelů (#220 D2–D4, D6) — jediné místo jejich logiky; volají
 * ho akce záznamu v detailu uživatele i endpoint `POST /_users/{id}/invite`.
 *
 * Pozvat lze jen aktivního ne-systémového uživatele s e-mailem, e-mailem
 * ({@see send()}) i odkazem ({@see createLink()}). Obě cesty vydají token
 * téhož účelu a nová pozvánka předchozí čekající ruší — platí vždy jedna.
 *
 * Pojistka odchozí pošty platí bez výjimek (D1): pozvánka e-mailem jde
 * frontou jako každá jiná zpráva a co se s ní stalo, zapíše na řádek tokenu
 * posluchač výsledku transportu (`origin_ref` `auth:invitation:<id tokenu>`,
 * D8). Pod pojistkou pozvánku předá odkaz.
 */
class Invitations
{
    /**
     * Prefix `origin_ref` zprávy pozvánky; za ním id tokenu. Nový prefix,
     * aby se nespletl se staršími řádky `auth:invite:<id uživatele>`.
     */
    public const ORIGIN_REF_PREFIX = 'auth:invitation:';

    private const ORIGIN_MODULE = 'core.system';

    private readonly AuthTokenService $tokens;

    /**
     * @param MailOutboxService|\Closure|null $mail Fronta pošty, nebo funkce,
     *        která ji vrátí (`fn (): MailOutboxService`); bez ní si ji služba
     *        složí sama. Skládá se až při odeslání — odkaz pozvánky ani
     *        odmítnutý uživatel poštu nepotřebují.
     */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly DataSourceConfig $config,
        private readonly ?ServerConfig $serverConfig = null,
        private MailOutboxService|\Closure|null $mail = null,
    ) {
        $this->tokens = new AuthTokenService($db);
    }

    /**
     * Pošle pozvánku e-mailem. Vydání tokenu a zařazení zprávy do fronty
     * jsou jedna transakce — když zprávu zařadit nejde (chybí
     * `mail.defaultFrom`), předchozí pozvánka platí dál a v evidenci nic
     * nepřibude. Pokus o odeslání běží až po ní; výsledek se čte z řádku
     * tokenu, kam ho zapsal posluchač fronty (bez výsledku `queued`).
     *
     * @param string $baseUrl Základní adresa zdroje dat (`Api\RequestBaseUrl`).
     * @throws InvitationException uživatele pozvat nejde
     * @throws \Shipard\Core\Mail\Exception\MailValidationException zprávu nejde zařadit
     */
    public function send(int $userId, ?int $createdBy, string $baseUrl): InvitationDelivery
    {
        $user = $this->invitableUser($userId);
        $email = trim((string) $user['email']);
        $mail = $this->mailService();

        [$tokenId, $outboxId] = $this->db->transactional(function () use ($user, $email, $createdBy, $baseUrl, $mail): array {
            $issued = $this->tokens->issue(
                (int) $user['id'],
                AuthTokenService::PURPOSE_INVITE,
                AuthTokenService::INVITE_TTL_SECONDS,
                $createdBy,
                AuthTokenService::CHANNEL_EMAIL,
            );

            $lang = $this->config->getDefaultLanguage();
            $rendered = $this->mailTemplate()->render('invite', $lang, [
                'full_name' => (string) $user['full_name'],
                'login'     => (string) $user['login'],
                'ds_name'   => DataSourceName::of($this->config, $this->db),
                'link'      => AuthLinkUrl::of($baseUrl, AuthLinkUrl::ACTION_INVITE, $issued->plaintext),
                'ttl'       => $lang === 'cs' ? '7 dní' : '7 days',
            ]);

            $outboxId = $mail->enqueue(new OutboundMessage(
                to: $email,
                subject: $rendered['subject'],
                originModule: self::ORIGIN_MODULE,
                bodyText: $rendered['text'],
                bodyHtml: $rendered['html'],
                originRef: self::ORIGIN_REF_PREFIX . $issued->id,
                priority: MailOutboxService::PRIORITY_HIGH,
                createdBy: $createdBy,
                // Odkaz s tokenem ve frontě po odeslání nezůstává (#220 D5).
                transientBody: true,
            ));

            return [$issued->id, $outboxId];
        });

        // Pozvánka nečeká na cron; selhání pokusu převezme fronta.
        $mail->sendNow($outboxId);

        $delivery = $this->tokens->deliveryOf($tokenId) ?? AuthTokenService::DELIVERY_QUEUED;

        return new InvitationDelivery(
            $tokenId,
            $delivery,
            $email,
            $delivery === AuthTokenService::DELIVERY_REDIRECTED
                ? self::safetyFor($email, $this->serverConfig, $this->config)->redirectTo
                : null,
        );
    }

    /**
     * Vydá pozvánku jako odkaz — mail neposílá. Odkaz nese plaintext tokenu
     * a vrací se jen tady; nikam se neukládá (D4).
     *
     * @param string $baseUrl Základní adresa zdroje dat (`Api\RequestBaseUrl`).
     * @throws InvitationException uživatele pozvat nejde
     */
    public function createLink(int $userId, ?int $createdBy, string $baseUrl): InvitationLink
    {
        $user = $this->invitableUser($userId);

        $issued = $this->tokens->issue(
            (int) $user['id'],
            AuthTokenService::PURPOSE_INVITE,
            AuthTokenService::INVITE_TTL_SECONDS,
            $createdBy,
            AuthTokenService::CHANNEL_LINK,
        );

        return new InvitationLink(
            AuthLinkUrl::of($baseUrl, AuthLinkUrl::ACTION_INVITE, $issued->plaintext),
            $issued->expires,
        );
    }

    /**
     * Zruší čekající pozvánku uživatele — odkaz z e-mailu ani předaný odkaz
     * pak nejde použít.
     *
     * @return bool false = uživatel čekající pozvánku nemá
     */
    public function revoke(int $userId, ?int $by): bool
    {
        return $this->tokens->revoke($userId, AuthTokenService::PURPOSE_INVITE, $by);
    }

    /**
     * Čekající platná pozvánka uživatele, nebo null.
     *
     * @return array{id: int, created: string, expires: string, channel: ?string}|null
     */
    public function pending(int $userId): ?array
    {
        return $this->tokens->pending($userId, AuthTokenService::PURPOSE_INVITE);
    }

    /**
     * Historie pozvánek uživatele, nejnovější první — bez hashe tokenu.
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $userId): array
    {
        return $this->tokens->history($userId, AuthTokenService::PURPOSE_INVITE);
    }

    /**
     * Co výsledná pojistka pošty zdroje dat udělá s pozvánkou na adresu:
     * nic, přesměruje (s cílem), nebo zachytí. Rozhoduje tatáž
     * {@see MailSafetyGuard}, která pak zprávu ve frontě opravdu zpracuje —
     * upozornění před odesláním se tak s výsledkem nerozejde.
     *
     * @param ?ServerConfig $serverConfig null = načte `server.json` sama
     */
    public static function safetyFor(string $email, ?ServerConfig $serverConfig, DataSourceConfig $dsConfig): InvitationSafety
    {
        $safety = MailSafetyConfig::forDataSource(MailSafetyConfig::forServer($serverConfig), $dsConfig);

        try {
            $result = MailSafetyGuard::apply((new Email())->to(trim($email)), $safety);
        } catch (\Throwable) {
            // Adresu nejde složit do zprávy — fronta ji odmítne dřív, než by
            // došlo na pojistku. `drop` na adresu nehledí.
            return new InvitationSafety(
                $safety->mode === MailSafetyConfig::MODE_DROP
                    ? MailSafetyResult::ACTION_DROPPED
                    : MailSafetyResult::ACTION_NONE,
            );
        }

        return new InvitationSafety($result->action, $result->target);
    }

    /**
     * Uživatel, kterého lze pozvat: existuje, je aktivní, není systémový
     * a má e-mail.
     *
     * @return array<string, mixed>
     */
    private function invitableUser(int $userId): array
    {
        $user = $this->db->fetchRow('SELECT * FROM core_system_users WHERE id = %i', $userId);
        if ($user === null) {
            throw InvitationException::userNotFound();
        }
        if (!$user['is_active'] || (bool) ($user['is_system'] ?? false)) {
            throw InvitationException::userNotActive();
        }
        if (trim((string) ($user['email'] ?? '')) === '') {
            throw InvitationException::noEmail();
        }

        return $user;
    }

    private function mailService(): MailOutboxService
    {
        if ($this->mail instanceof \Closure) {
            $this->mail = ($this->mail)();
        }

        return $this->mail ??= MailServiceFactory::create($this->config, $this->db, $this->serverConfig);
    }

    private function mailTemplate(): MailTemplate
    {
        return new MailTemplate(dirname(__DIR__, 3) . '/modules/core/system/mail');
    }
}
