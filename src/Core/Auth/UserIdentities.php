<?php

declare(strict_types=1);

namespace Shipard\Core\Auth;

use Dibi\UniqueConstraintViolationException;
use Shipard\Api\SessionService;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Server\HostingIdentitiesMarker;

/**
 * Připojené účty poskytovatelů u uživatelů zdroje dat (#44 D10, D11) —
 * **jediný zápis** do `core_system_user_identities` i do evidence událostí
 * `core_system_user_identity_events` (hlídá `UserIdentitiesWriteTest`).
 *
 * Každé připojení a odpojení zapíše řádek evidence: kdo, jakou cestou
 * a jaký účet. Odpojená identita se z tabulky identit maže — zůstává jen
 * v evidenci.
 *
 * Po připojení i odpojení založí značku změny pro agenta hostingu
 * ({@see HostingIdentitiesMarker}, #44 D12) — vazby na portálu se tak
 * srovnají s dalším během agenta, ne až s pravidelným snímkem. Značka je
 * jen urychlení: její selhání je varování v logu, nikdy chyba připojení.
 * Změna `is_active` / `is_admin` uživatele značku nezakládá.
 */
final class UserIdentities
{
    public const string VIA_INVITE = 'invite';
    public const string VIA_AUTO_LINK = 'autoLink';
    public const string VIA_JIT = 'jit';
    public const string VIA_CLI = 'cli';
    public const string VIA_ADMIN = 'admin';
    public const string VIA_PORTAL = 'portal';

    /** Hodnoty cfgItem `core.system.identityEventVia`. */
    public const array VIA = [
        self::VIA_INVITE, self::VIA_AUTO_LINK, self::VIA_JIT,
        self::VIA_CLI, self::VIA_ADMIN, self::VIA_PORTAL,
    ];

    /** Hodnoty cfgItem `core.system.identityEvents`. */
    public const string EVENT_LINKED = 'linked';
    public const string EVENT_UNLINKED = 'unlinked';

    /**
     * @param HostingIdentitiesMarker|null $marker šev pro testy; výchozí je
     *   značka zdroje dat, ke kterému spojení patří (spojení bez adresáře
     *   zdroje dat značku nezakládá)
     */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly SessionService $sessions = new SessionService(),
        private readonly ?HostingIdentitiesMarker $marker = null,
    ) {}

    /**
     * Připojí účet `(issuer, subject)` k uživateli. Účet už připojený
     * k témuž uživateli = `alreadyLinked`, k jinému = `takenByOther` —
     * v obou případech se nic nezapíše, ani událost. Jinak vznikne identita
     * a událost `linked`.
     *
     * Transakci drží volající (připojení pozvánkou ji sdílí se spálením
     * tokenu). Nová identita nemá poslední přihlášení — kdo účet připojil
     * přihlášením, volá {@see touchLogin()}.
     */
    public function link(
        int $userId,
        string $provider,
        string $issuer,
        string $subject,
        ?string $email,
        string $via,
        ?int $actorUserId,
    ): LinkResult {
        self::assertVia($via);

        $existing = $this->findByAccount($issuer, $subject);
        if ($existing !== null) {
            return self::existingResult($existing, $userId);
        }

        $email = $email !== null && $email !== '' ? $email : null;
        $now = date('Y-m-d H:i:s');

        try {
            $identityId = $this->db->insertRow('core_system_user_identities', [
                'user_id'       => $userId,
                'provider'      => $provider,
                'issuer'        => $issuer,
                'subject'       => $subject,
                'email_at_link' => $email,
                'created'       => $now,
                'last_login'    => null,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Souběh: tentýž účet mezitím připojil jiný požadavek.
            $existing = $this->findByAccount($issuer, $subject);
            if ($existing === null) {
                throw $e;
            }
            return self::existingResult($existing, $userId);
        }

        $this->logEvent(self::EVENT_LINKED, $userId, $via, $provider, $issuer, $subject, $email, $actorUserId, $now);
        // Transakci drží volající — značka tak může vzniknout o okamžik dřív,
        // než je identita potvrzená. Mine-li ji agent, srovná to pravidelný snímek.
        $this->markChanged();

        return new LinkResult(LinkResult::LINKED, $identityId, $userId);
    }

    /**
     * Odpojí účet: smaže identitu, zapíše událost `unlinked` a zneplatní
     * všechny relace uživatele — vše v jedné transakci.
     *
     * @throws UserIdentityNotFoundException identita neexistuje
     * @throws LastAdminLoginException poslednímu aktivnímu správci by
     *         nezůstal žádný způsob přihlášení (D11)
     */
    public function unlink(int $identityId, string $via, ?int $actorUserId): void
    {
        self::assertVia($via);

        $identity = $this->find($identityId);
        if ($identity === null) {
            throw new UserIdentityNotFoundException($identityId);
        }
        $userId = (int) $identity['user_id'];

        if ($this->isLastLoginOfLastAdmin($userId, $identityId)) {
            throw new LastAdminLoginException($userId);
        }

        $this->db->transactional(function () use ($identity, $identityId, $userId, $via, $actorUserId): void {
            $this->db->execute('DELETE FROM core_system_user_identities WHERE id = %i', $identityId);
            if ($this->db->getAffectedRows() !== 1) {
                // Souběh: identitu mezitím odpojil jiný požadavek.
                throw new UserIdentityNotFoundException($identityId);
            }
            $this->logEvent(
                self::EVENT_UNLINKED,
                $userId,
                $via,
                (string) $identity['provider'],
                (string) $identity['issuer'],
                (string) $identity['subject'],
                $identity['email_at_link'] !== null ? (string) $identity['email_at_link'] : null,
                $actorUserId,
                date('Y-m-d H:i:s'),
            );
            $this->sessions->invalidateAllForUser($userId, $this->db);
        });

        $this->markChanged();
    }

    /** Zapíše k identitě čas posledního přihlášení (teď). */
    public function touchLogin(int $identityId): void
    {
        $this->db->execute(
            'UPDATE core_system_user_identities SET last_login = %s WHERE id = %i',
            date('Y-m-d H:i:s'),
            $identityId,
        );
    }

    /** Řádek identity podle id, nebo null. */
    public function find(int $identityId): ?array
    {
        return $this->db->fetchRow(
            'SELECT * FROM core_system_user_identities WHERE id = %i',
            $identityId,
        );
    }

    /** Řádek identity podle účtu poskytovatele, nebo null. */
    public function findByAccount(string $issuer, string $subject): ?array
    {
        return $this->db->fetchRow(
            'SELECT * FROM core_system_user_identities WHERE issuer = %s AND subject = %s',
            $issuer,
            $subject,
        );
    }

    /**
     * Identity jednoho uživatele v pořadí připojení.
     *
     * @return list<array<string, mixed>>
     */
    public function listForUser(int $userId): array
    {
        return array_values($this->db->fetchAll(
            'SELECT * FROM core_system_user_identities WHERE user_id = %i ORDER BY created ASC, id ASC',
            $userId,
        ));
    }

    /**
     * Identity všech uživatelů s přihlašovacím jménem (`login`) — přehled
     * pro `user-identity-list`. S `$login` jen identity toho uživatele.
     *
     * @return list<array<string, mixed>>
     */
    public function listWithLogins(?string $login = null): array
    {
        $sql = 'SELECT i.*, u.login FROM core_system_user_identities i'
            . ' LEFT JOIN core_system_users u ON u.id = i.user_id';

        $rows = $login === null
            ? $this->db->fetchAll($sql . ' ORDER BY u.login ASC, i.created ASC, i.id ASC')
            : $this->db->fetchAll($sql . ' WHERE u.login = %s ORDER BY i.created ASC, i.id ASC', $login);

        return array_values($rows);
    }

    /**
     * Snímek pro hosting (#44 D12): účty poskytovatele s daným issuerem
     * u aktivních ne-systémových uživatelů, v pořadí připojení. Nese jen
     * subject a příznak správce — login, jméno ani e-mail ven nejdou.
     *
     * Issuer se porovnává **přesně** (collation sloupce dává jen kandidáty).
     *
     * @return list<array{subject: string, isAdmin: bool}>
     */
    public function snapshotForIssuer(string $issuer): array
    {
        $rows = $this->db->fetchAll(
            'SELECT i.issuer, i.subject, u.is_admin FROM core_system_user_identities i'
            . ' JOIN core_system_users u ON u.id = i.user_id'
            . ' WHERE i.issuer = %s AND u.is_active = 1 AND u.is_system = 0'
            . ' ORDER BY i.created ASC, i.id ASC',
            $issuer,
        );

        $snapshot = [];
        foreach ($rows as $row) {
            if ((string) $row['issuer'] !== $issuer) {
                continue;
            }
            $snapshot[] = ['subject' => (string) $row['subject'], 'isAdmin' => (bool) $row['is_admin']];
        }

        return $snapshot;
    }

    /**
     * Pojistka D11: uživatel je aktivní správce, je posledním aktivním
     * správcem zdroje dat (stejný dotaz jako `user-set-admin`) a po odpojení
     * této identity by mu nezůstalo heslo ani jiná identita.
     */
    private function isLastLoginOfLastAdmin(int $userId, int $identityId): bool
    {
        $user = $this->db->fetchRow(
            'SELECT id, is_admin, is_active, (password_hash IS NOT NULL) AS has_password'
            . ' FROM core_system_users WHERE id = %i',
            $userId,
        );
        if ($user === null || !$user['is_active'] || !$user['is_admin'] || $user['has_password']) {
            return false;
        }

        $activeAdmins = $this->db->fetchRow(
            'SELECT COUNT(*) AS cnt FROM core_system_users WHERE is_admin = 1 AND is_active = 1',
        );
        if ((int) ($activeAdmins['cnt'] ?? 0) > 1) {
            return false;
        }

        $others = $this->db->fetchRow(
            'SELECT COUNT(*) AS cnt FROM core_system_user_identities WHERE user_id = %i AND id != %i',
            $userId,
            $identityId,
        );

        return (int) ($others['cnt'] ?? 0) === 0;
    }

    /** Značka změny pro agenta hostingu — selhání jen do logu. */
    private function markChanged(): void
    {
        $marker = $this->marker ?? HostingIdentitiesMarker::forConnection($this->db);
        if ($marker === null) {
            return;
        }
        try {
            $marker->touch();
        } catch (\Throwable $e) {
            ErrorLogger::warn('user identities: značku změny pro hosting se nepodařilo zapsat', [
                'path'  => $marker->path(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function logEvent(
        string $event,
        int $userId,
        string $via,
        string $provider,
        string $issuer,
        string $subject,
        ?string $email,
        ?int $actorUserId,
        string $created,
    ): void {
        $this->db->insertRow('core_system_user_identity_events', [
            'user_id'       => $userId,
            'event'         => $event,
            'via'           => $via,
            'provider'      => $provider,
            'issuer'        => $issuer,
            'subject'       => $subject,
            'email'         => $email,
            'actor_user_id' => $actorUserId,
            'created'       => $created,
        ]);
    }

    /** @param array<string, mixed> $identity */
    private static function existingResult(array $identity, int $userId): LinkResult
    {
        $ownerId = (int) $identity['user_id'];

        return new LinkResult(
            $ownerId === $userId ? LinkResult::ALREADY_LINKED : LinkResult::TAKEN_BY_OTHER,
            (int) $identity['id'],
            $ownerId,
        );
    }

    private static function assertVia(string $via): void
    {
        if (!in_array($via, self::VIA, true)) {
            throw new \InvalidArgumentException("Unknown identity event source '{$via}'");
        }
    }
}
