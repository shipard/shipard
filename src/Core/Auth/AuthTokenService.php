<?php

declare(strict_types=1);

namespace Shipard\Core\Auth;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Jednorázové autentizační tokeny (`core_system_auth_tokens`) pro pozvánky
 * a reset hesla. Plaintext `shpd_pt_...` se vrátí jen jednou (jde do mailu
 * nebo do odkazu pozvánky); v DB žije pouze SHA-256 hash — vzor API klíče.
 * Pozvánka je technicky reset s delším TTL a jinou šablonou: obě purposes
 * konzumuje stejná landing page.
 *
 * Řádky jsou zároveň **evidence** (#220 D10): nový token předchozí čekající
 * token téhož uživatele a účelu ruší (`revoked_at`, důvod `replaced`),
 * nemaže; spálení zapíše způsob přijetí (`used_via`); tokeny pozvánek
 * nikdy nezmizí — {@see prune()} maže jen obnovu hesla. Zrušený token
 * neprojde žádnou kontrolou platnosti. Do tabulky zapisuje jen tato služba.
 */
final class AuthTokenService
{
    public const TOKEN_PREFIX = 'shpd_pt_';
    private const TOKEN_RANDOM_BYTES = 32;

    public const PURPOSE_INVITE = 'invite';
    public const PURPOSE_PASSWORD_RESET = 'password_reset';

    /** Kanál pozvánky: e-mailem, nebo odkazem předaným jinak (#220 D2). */
    public const CHANNEL_EMAIL = 'email';
    public const CHANNEL_LINK = 'link';

    /** Doručení pozvánky e-mailem (#220 D8) — zapisuje posluchač fronty. */
    public const DELIVERY_QUEUED = 'queued';
    public const DELIVERY_SENT = 'sent';
    public const DELIVERY_REDIRECTED = 'redirected';
    public const DELIVERY_DROPPED = 'dropped';
    public const DELIVERY_FAILED = 'failed';

    public const DELIVERIES = [
        self::DELIVERY_QUEUED, self::DELIVERY_SENT, self::DELIVERY_REDIRECTED,
        self::DELIVERY_DROPPED, self::DELIVERY_FAILED,
    ];

    /** Jak byl token spálen. */
    public const VIA_PASSWORD = 'password';
    public const VIA_IDENTITY = 'identity';

    /** Důvod zrušení: nahrazen novým tokenem / akce Zrušit pozvánku. */
    public const REASON_REPLACED = 'replaced';
    public const REASON_REVOKED = 'revoked';

    public const RESET_TTL_SECONDS = 3600;          // 1 hodina
    public const INVITE_TTL_SECONDS = 7 * 86400;    // 7 dní

    /** Tokeny obnovy hesla prošlé déle než tohle se mažou v miss větvi consume(). */
    private const PRUNE_AFTER_SECONDS = 30 * 86400;

    public function __construct(private readonly DataSourceConnection $db)
    {
    }

    /**
     * Vygeneruje a uloží nový token. Čekající tokeny téhož uživatele
     * a účelu (nepoužité, nezrušené, neprošlé) zruší s důvodem `replaced`
     * — platí vždy jen poslední vydaný. Prošlý token zůstává prošlým:
     * neplatí tak jako tak a evidence má říkat, co se s ním stalo.
     *
     * Zrušení a vložení jsou jedna transakce. Pozvánka e-mailem
     * (`channel: email`) vzniká s doručením `queued`.
     *
     * @param ?int $createdBy Kdo token vydal; null = systém / zapomenuté heslo.
     * @param ?string $channel Jen pozvánka: {@see self::CHANNEL_EMAIL} | {@see self::CHANNEL_LINK}.
     */
    public function issue(
        int $userId,
        string $purpose,
        int $ttlSeconds,
        ?int $createdBy = null,
        ?string $channel = null,
    ): IssuedToken {
        $plaintext = self::TOKEN_PREFIX . $this->urlSafeToken(self::TOKEN_RANDOM_BYTES);
        $now = date('Y-m-d H:i:s');
        $expires = date('Y-m-d H:i:s', time() + $ttlSeconds);
        $queued = $channel === self::CHANNEL_EMAIL;

        $id = $this->db->transactional(function () use (
            $userId, $purpose, $createdBy, $channel, $plaintext, $now, $expires, $queued,
        ): int {
            $this->revokePending($userId, $purpose, $createdBy, self::REASON_REPLACED);

            return $this->db->insertRow('core_system_auth_tokens', [
                'purpose'       => $purpose,
                'user_id'       => $userId,
                'token_hash'    => hash('sha256', $plaintext),
                'created'       => $now,
                'expires'       => $expires,
                'used_at'       => null,
                'created_by'    => $createdBy,
                'channel'       => $channel,
                'delivery'      => $queued ? self::DELIVERY_QUEUED : null,
                'delivery_at'   => $queued ? $now : null,
                'used_via'      => null,
                'revoked_at'    => null,
                'revoked_by'    => null,
                'revoke_reason' => null,
            ]);
        });

        return new IssuedToken($id, $plaintext, $expires);
    }

    /**
     * Zruší čekající token uživatele a účelu (akce Zrušit pozvánku) —
     * důvod `revoked`. Odkaz z e-mailu ani předaný odkaz pak neprojde.
     *
     * @return bool false = nic čekajícího nebylo (mezitím přijato, prošlo)
     */
    public function revoke(int $userId, string $purpose, ?int $by): bool
    {
        return $this->revokePending($userId, $purpose, $by, self::REASON_REVOKED) > 0;
    }

    /**
     * Čekající platný token uživatele a účelu — nepoužitý, nezrušený,
     * neprošlý; nejvýš jeden (nový token předchozí ruší).
     *
     * @return array{id: int, created: string, expires: string, channel: ?string}|null
     */
    public function pending(int $userId, string $purpose): ?array
    {
        $row = $this->db->fetchRow(
            'SELECT id, created, expires, channel FROM core_system_auth_tokens
             WHERE user_id = %i AND purpose = %s
               AND used_at IS NULL AND revoked_at IS NULL AND expires > %dt
             ORDER BY id DESC LIMIT 1',
            $userId,
            $purpose,
            new \DateTimeImmutable(),
        );

        return $row === null ? null : [
            'id'      => (int) $row['id'],
            'created' => self::dateString($row['created']),
            'expires' => self::dateString($row['expires']),
            'channel' => $row['channel'] === null ? null : (string) $row['channel'],
        ];
    }

    /**
     * Evidence tokenů uživatele a účelu, nejnovější první — bez hashe
     * tokenu, se jménem toho, kdo token vydal.
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $userId, string $purpose): array
    {
        return $this->db->fetchAll(
            'SELECT t.id, t.created, t.created_by, u.full_name AS created_by_name,
                    t.channel, t.delivery, t.delivery_at, t.expires,
                    t.used_at, t.used_via, t.revoked_at, t.revoked_by, t.revoke_reason
             FROM core_system_auth_tokens t
             LEFT JOIN core_system_users u ON u.id = t.created_by
             WHERE t.user_id = %i AND t.purpose = %s
             ORDER BY t.created DESC, t.id DESC',
            $userId,
            $purpose,
        );
    }

    /**
     * Zapíše na token pozvánky stav doručení (posluchač výsledku
     * transportu, #220 D8). Neznámé id nebo token jiného účelu = nic.
     */
    public function recordDelivery(int $tokenId, string $delivery, \DateTimeImmutable $at): void
    {
        if (!in_array($delivery, self::DELIVERIES, true)) {
            throw new \InvalidArgumentException("Unknown invitation delivery '{$delivery}'");
        }

        $this->db->execute(
            'UPDATE core_system_auth_tokens SET delivery = %s, delivery_at = %dt
             WHERE id = %i AND purpose = %s',
            $delivery,
            $at,
            $tokenId,
            self::PURPOSE_INVITE,
        );
    }

    /** Stav doručení tokenu pozvánky; null = token nemá doručení (odkaz) nebo neexistuje. */
    public function deliveryOf(int $tokenId): ?string
    {
        $row = $this->db->fetchRow(
            'SELECT delivery FROM core_system_auth_tokens WHERE id = %i AND purpose = %s',
            $tokenId,
            self::PURPOSE_INVITE,
        );

        return ($row['delivery'] ?? null) === null ? null : (string) $row['delivery'];
    }

    /**
     * Neburning kontrola — vrací user_id platného tokenu, token zůstává
     * použitelný. Umožňuje zvalidovat politiku hesla bez spálení tokenu.
     *
     * @param string[] $purposes
     */
    public function validate(string $token, array $purposes): ?int
    {
        return $this->find($token, $purposes)['userId'] ?? null;
    }

    /**
     * Neburning kontrola jako {@see validate()}, vrací i id řádku tokenu.
     * Kdo token spálí až později a jinde (připojení účtu pozvánkou — OIDC
     * transakce, #44 D9), si pamatuje id, ne plaintext. Účel tokenu říká,
     * jakou stránku odkaz otevře (`token-info`, #44 D18).
     *
     * @param string[] $purposes
     * @return array{id: int, userId: int, purpose: string}|null
     */
    public function find(string $token, array $purposes): ?array
    {
        $row = $this->db->fetchRow(
            'SELECT id, user_id, purpose FROM core_system_auth_tokens
             WHERE token_hash = %s AND purpose IN %in
               AND used_at IS NULL AND revoked_at IS NULL AND expires > %dt',
            hash('sha256', $token),
            $purposes,
            new \DateTimeImmutable(),
        );

        return $row === null ? null : [
            'id'      => (int) $row['id'],
            'userId'  => (int) $row['user_id'],
            'purpose' => (string) $row['purpose'],
        ];
    }

    /**
     * Platný token podle id řádku — neburning protějšek {@see consumeById()}
     * pro toho, kdo si pamatuje jen id (čekající připojení účtu, #44 D17).
     *
     * @param string[] $purposes
     * @return int|null user_id, null = použitý, prošlý nebo zrušený token
     */
    public function findById(int $tokenId, array $purposes): ?int
    {
        $row = $this->db->fetchRow(
            'SELECT user_id FROM core_system_auth_tokens
             WHERE id = %i AND purpose IN %in
               AND used_at IS NULL AND revoked_at IS NULL AND expires > %dt',
            $tokenId,
            $purposes,
            new \DateTimeImmutable(),
        );

        return $row === null ? null : (int) $row['user_id'];
    }

    /**
     * Atomicky označí token jako použitý a vrátí user_id. Single-use i při
     * souběhu — rozhoduje affected rows jediného UPDATE, druhé volání dostane
     * null. Miss větev uklidí dávno expirované tokeny (žádné CLI není třeba).
     *
     * @param string[] $purposes
     * @param ?string $via Způsob přijetí ({@see self::VIA_PASSWORD} |
     *        {@see self::VIA_IDENTITY}) — zapíše se ve stejném UPDATE.
     */
    public function consume(string $token, array $purposes, ?string $via = null): ?int
    {
        $tokenHash = hash('sha256', $token);

        $this->db->execute(
            'UPDATE core_system_auth_tokens SET used_at = %dt, used_via = %s
             WHERE token_hash = %s AND purpose IN %in
               AND used_at IS NULL AND revoked_at IS NULL AND expires > %dt',
            new \DateTimeImmutable(),
            $via,
            $tokenHash,
            $purposes,
            new \DateTimeImmutable(),
        );

        if ($this->db->getAffectedRows() !== 1) {
            $this->prune();
            return null;
        }

        $row = $this->db->fetchRow(
            'SELECT user_id FROM core_system_auth_tokens WHERE token_hash = %s',
            $tokenHash,
        );

        return $row === null ? null : (int) $row['user_id'];
    }

    /**
     * Atomicky spálí token podle id řádku a vrátí user_id — stejné pravidlo
     * jako {@see consume()} (rozhodují affected rows jediného UPDATE), jen
     * bez plaintextu. Token mezitím použitý, prošlý nebo zrušený (nahrazený
     * novou pozvánkou, Zrušit pozvánku) = null. Neuklízí — volá se uvnitř
     * transakce volajícího, která se smí vrátit.
     *
     * @param string[] $purposes
     * @param ?string $via Způsob přijetí — zapíše se ve stejném UPDATE.
     */
    public function consumeById(int $tokenId, array $purposes, ?string $via = null): ?int
    {
        $this->db->execute(
            'UPDATE core_system_auth_tokens SET used_at = %dt, used_via = %s
             WHERE id = %i AND purpose IN %in
               AND used_at IS NULL AND revoked_at IS NULL AND expires > %dt',
            new \DateTimeImmutable(),
            $via,
            $tokenId,
            $purposes,
            new \DateTimeImmutable(),
        );

        if ($this->db->getAffectedRows() !== 1) {
            return null;
        }

        $row = $this->db->fetchRow(
            'SELECT user_id FROM core_system_auth_tokens WHERE id = %i',
            $tokenId,
        );

        return $row === null ? null : (int) $row['user_id'];
    }

    /**
     * Smaže tokeny obnovy hesla prošlé před více než PRUNE_AFTER_SECONDS.
     * Tokeny pozvánek zůstávají jako evidence (#220 D10).
     */
    public function prune(): void
    {
        $this->db->deleteWhere(
            'core_system_auth_tokens',
            'purpose = %s AND expires < %dt',
            self::PURPOSE_PASSWORD_RESET,
            new \DateTimeImmutable('-' . self::PRUNE_AFTER_SECONDS . ' seconds'),
        );
    }

    /**
     * Zruší čekající (nepoužité, nezrušené, neprošlé) tokeny uživatele
     * a účelu — jediný UPDATE, počet zrušených říkají affected rows.
     */
    private function revokePending(int $userId, string $purpose, ?int $by, string $reason): int
    {
        $now = new \DateTimeImmutable();

        $this->db->execute(
            'UPDATE core_system_auth_tokens SET revoked_at = %dt, revoked_by = %i, revoke_reason = %s
             WHERE user_id = %i AND purpose = %s
               AND used_at IS NULL AND revoked_at IS NULL AND expires > %dt',
            $now,
            $by,
            $reason,
            $userId,
            $purpose,
            $now,
        );

        return $this->db->getAffectedRows();
    }

    /**
     * Čas ze sloupce `datetime` jako `Y-m-d H:i:s` — spojení ho vrací jako
     * ISO řetězec (půlnoc jen jako datum).
     */
    private static function dateString(mixed $value): string
    {
        $date = $value instanceof \DateTimeInterface ? $value : new \DateTimeImmutable((string) $value);

        return $date->format('Y-m-d H:i:s');
    }

    private function urlSafeToken(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }
}
