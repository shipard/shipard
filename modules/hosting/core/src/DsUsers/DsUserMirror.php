<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\DsUsers;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Hosting\HostingUrls;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Settings\SettingsStore;

/**
 * Vazby uživatel ↔ zdroj dat na portálu jako zrcadlo identit hostingu ve
 * zdrojích dat (#44 D5, D12, D13) — **jediný zápis** do
 * `hosting_core_ds_users`.
 *
 * Agent za každý zdroj dat posílá snímek `(issuer, sub, role)` uživatelů,
 * kteří se do něj přihlašují Shipard účtem; snímek vazby zdroje dat
 * **nahradí**: chybějící vazba vznikne, existující dostane roli ze snímku
 * a vazba, která ve snímku není, se smaže (odvozená data — `last_entered`
 * se tím ztrácí). Jediná vazba, která nevzniká snímkem, je vlastník při
 * založení zdroje dat ({@see ensureOwnerLink()}); jeho identitu zakládá
 * agent tímtéž provisioningem, takže ji první snímek potvrdí.
 *
 * Hosting o uživatelích zdrojů dat nic neví (D1): snímek nese jen `sub` =
 * id uživatele hostingu a roli.
 */
final class DsUserMirror
{
    public const string TABLE = 'hosting_core_ds_users';
    public const string DATA_SOURCES = 'hosting_core_data_sources';

    /**
     * Vypínač zrcadlení (checkbox na stránce Hosting). Vypnuté = snímky se
     * jen vyhodnotí a vazby se nemění — první ostrý snímek smaže vazby bez
     * identity, proto ho správce zapíná až po kontrole plánu (D13).
     */
    public const string SETTING_ENABLED = 'hosting.dsUsers.mirror';

    public const string ROLE_ADMIN = 'admin';
    public const string ROLE_MEMBER = 'member';

    private const array ROLES = [self::ROLE_ADMIN, self::ROLE_MEMBER];

    /** Ne-archivní stavy modelu core.system.docStatesArchive. */
    private const array ACTIVE_DOC_STATES = [10, 40, 80];
    private const int DOC_STATE_OK = 40;
    private const int DOC_STATE_MAIN_OK = 3;

    private readonly SettingsStore $settings;

    public function __construct(
        private readonly DataSourceConnection $db,
        ?SettingsStore $settings = null,
    ) {
        $this->settings = $settings ?? new SettingsStore($db);
    }

    /** Zrcadlení je zapnuté — snímky mění vazby. */
    public function isEnabled(): bool
    {
        return in_array($this->settings->get(self::SETTING_ENABLED), [true, 1, '1', 'true'], true);
    }

    /** Issuer hostingu, se kterým se snímek porovnává (prázdný = nenastaven). */
    public function issuer(): string
    {
        return HostingUrls::issuerFromSetting($this->settings->get('hosting.oidc.issuer'));
    }

    /**
     * Vazba vlastníka při založení zdroje dat (U1): zdroj dat se mu na
     * portálu ukáže hned, ne až s prvním snímkem. Idempotentní.
     */
    public function ensureOwnerLink(int $dataSourceRowId, int $userId): void
    {
        $existing = $this->db->fetchRow(
            'SELECT id FROM ' . self::TABLE . ' WHERE user = %i AND data_source = %i',
            $userId,
            $dataSourceRowId,
        );
        if ($existing !== null) {
            return;
        }
        $this->insertLink($dataSourceRowId, $userId, self::ROLE_ADMIN, date('Y-m-d H:i:s'));
    }

    /**
     * Uplatní snímky identit zdrojů dat jednoho serveru. `$dryRun` nic
     * nezapíše a vrátí jen plán.
     *
     * Zdroj dat se přeskočí (vazby se nemění, varování v logu), když
     * serveru nepatří, není aktivní, snímek nemá platný tvar nebo nese jiný
     * issuer než hosting. `issuer: null` = zdroj dat bez Shipard účtu —
     * všechny jeho vazby zmizí.
     *
     * @param list<mixed> $dataSources položky `{ds_id, issuer, users: [{sub, role}]}`
     */
    public function apply(int $serverId, array $dataSources, bool $dryRun): DsUserMirrorResult
    {
        $expectedIssuer = $this->issuer();
        $now = date('Y-m-d H:i:s');
        $accepted = 0;
        $plan = [];

        foreach ($dataSources as $item) {
            $dsId = is_array($item) && is_string($item['ds_id'] ?? null) ? $item['ds_id'] : '';
            if ($dsId === '') {
                continue;
            }
            $context = ['server' => $serverId, 'dsId' => $dsId];

            $ds = $this->db->fetchRow(
                'SELECT * FROM ' . self::DATA_SOURCES . ' WHERE ds_id = %s AND server = %i',
                $dsId,
                $serverId,
            );
            if ($ds === null) {
                ErrorLogger::warn('hosting ds-users: neznámé nebo cizí ds_id — snímek přeskočen', $context);
                continue;
            }
            if ((string) $ds['lifecycle'] !== 'active'
                || !in_array((int) $ds['docState'], self::ACTIVE_DOC_STATES, true)) {
                ErrorLogger::warn('hosting ds-users: zdroj dat není aktivní — snímek přeskočen', $context);
                continue;
            }
            if (!array_key_exists('issuer', $item) || !is_array($item['users'] ?? null)) {
                ErrorLogger::warn('hosting ds-users: snímek nemá issuer nebo seznam users — přeskočen', $context);
                continue;
            }

            $issuer = $item['issuer'];
            $rowId = (int) $ds['id'];
            if ($issuer === null) {
                // Zdroj dat provider hostingu nemá — nikdo se do něj Shipard
                // účtem nepřihlásí, vazby nemají co zrcadlit.
                $desired = [];
            } elseif (!is_string($issuer) || $expectedIssuer === '' || $issuer !== $expectedIssuer) {
                ErrorLogger::warn('hosting ds-users: snímek nese jiný issuer než hosting — vazby se nemění', $context);
                // Snímek dorazil — kadence se kvůli němu nemá točit naprázdno.
                if (!$dryRun) {
                    $this->stampSynced($rowId, $now);
                }
                continue;
            } else {
                $desired = $this->desiredLinks($item['users'], $context);
            }

            $changes = $this->changesFor($rowId, $desired);
            foreach ($changes as $change) {
                $plan[] = ['ds_id' => $dsId, 'user' => $change['user'], 'change' => $change['change']];
            }
            $accepted++;

            if (!$dryRun) {
                $this->db->transactional(function () use ($rowId, $changes, $now): void {
                    $this->write($rowId, $changes, $now);
                    $this->stampSynced($rowId, $now);
                });
            }
        }

        return new DsUserMirrorResult($dryRun, $accepted, $plan);
    }

    /**
     * Má server poslat snímky všech zdrojů dat? Ano, když je zrcadlení
     * zapnuté a některý jeho aktivní zdroj dat **z nahlášené inventury**
     * snímek nemá, nebo ho má starší než `$freshMinutes`. Zdroj dat, který
     * na serveru není, kadenci nedrží — snímek za něj nikdy nepřijde.
     *
     * @param list<string> $reportedDsIds
     */
    public function usersWanted(int $serverId, array $reportedDsIds, int $freshMinutes): bool
    {
        if ($reportedDsIds === [] || !$this->isEnabled()) {
            return false;
        }
        $stale = (int) $this->db->fetchSingle(
            'SELECT COUNT(*) FROM ' . self::DATA_SOURCES
            . ' WHERE server = %i AND lifecycle = %s AND ds_id IN %in'
            . ' AND (users_synced_at IS NULL OR users_synced_at < %s)',
            $serverId,
            'active',
            $reportedDsIds,
            date('Y-m-d H:i:s', time() - $freshMinutes * 60),
        );

        return $stale > 0;
    }

    /**
     * Vazby, které má zdroj dat podle snímku mít: id uživatele hostingu →
     * role. Položka s neplatným `sub`, neznámou rolí nebo uživatelem, který
     * na hostingu není (nebo je systémový), se přeskočí s varováním.
     *
     * @param list<mixed> $users
     * @param array<string, mixed> $context
     * @return array<int, string>
     */
    private function desiredLinks(array $users, array $context): array
    {
        $roles = [];
        foreach ($users as $user) {
            $sub = is_array($user) ? ($user['sub'] ?? null) : null;
            $role = is_array($user) ? ($user['role'] ?? null) : null;
            // `sub` je přesně to, co OP dává do id_tokenu: id uživatele
            // hostingu jako řetězec číslic.
            if (!is_string($sub) || preg_match('/^[1-9][0-9]{0,9}\z/', $sub) !== 1
                || !in_array($role, self::ROLES, true)) {
                ErrorLogger::warn('hosting ds-users: položka snímku nemá platný sub nebo roli — přeskočena', $context);
                continue;
            }
            $userId = (int) $sub;
            // Dva účty téhož uživatele ve zdroji dat: stačí, aby byl správce jednou.
            if (($roles[$userId] ?? null) !== self::ROLE_ADMIN) {
                $roles[$userId] = $role;
            }
        }
        if ($roles === []) {
            return [];
        }

        $known = [];
        foreach ($this->db->fetchAll(
            'SELECT id FROM core_system_users WHERE id IN %in AND is_system = 0',
            array_keys($roles),
        ) as $row) {
            $known[(int) $row['id']] = true;
        }
        foreach (array_keys($roles) as $userId) {
            if (!isset($known[$userId])) {
                ErrorLogger::warn(
                    'hosting ds-users: sub ze snímku není uživatel hostingu — položka přeskočena',
                    $context + ['user' => $userId],
                );
                unset($roles[$userId]);
            }
        }

        return $roles;
    }

    /**
     * Rozdíl mezi vazbami zdroje dat a snímkem.
     *
     * @param array<int, string> $desired id uživatele → role
     * @return list<array{change: string, user: int, role: ?string, id: ?int}>
     */
    private function changesFor(int $dataSourceRowId, array $desired): array
    {
        $existing = [];
        foreach ($this->db->fetchAll(
            'SELECT * FROM ' . self::TABLE . ' WHERE data_source = %i ORDER BY id ASC',
            $dataSourceRowId,
        ) as $row) {
            $existing[(int) $row['user']] = $row;
        }

        $changes = [];
        foreach ($desired as $userId => $role) {
            $row = $existing[$userId] ?? null;
            if ($row === null) {
                $changes[] = ['change' => DsUserMirrorResult::CHANGE_ADD, 'user' => $userId, 'role' => $role, 'id' => null];
                continue;
            }
            // Vazba ve snímku je živá vazba — i když ji někdo dřív archivoval.
            if ((string) $row['role'] !== $role || (int) ($row['docState'] ?? self::DOC_STATE_OK) !== self::DOC_STATE_OK) {
                $changes[] = ['change' => DsUserMirrorResult::CHANGE_ROLE, 'user' => $userId, 'role' => $role, 'id' => (int) $row['id']];
            }
        }
        foreach ($existing as $userId => $row) {
            if (!isset($desired[$userId])) {
                $changes[] = ['change' => DsUserMirrorResult::CHANGE_REMOVE, 'user' => $userId, 'role' => null, 'id' => (int) $row['id']];
            }
        }

        return $changes;
    }

    /** @param list<array{change: string, user: int, role: ?string, id: ?int}> $changes */
    private function write(int $dataSourceRowId, array $changes, string $now): void
    {
        foreach ($changes as $change) {
            switch ($change['change']) {
                case DsUserMirrorResult::CHANGE_ADD:
                    $this->insertLink($dataSourceRowId, $change['user'], (string) $change['role'], $now);
                    break;
                case DsUserMirrorResult::CHANGE_ROLE:
                    // Požadavek na odpojení (`leave_*`) zůstává — agent ho
                    // ještě neprovedl.
                    $this->db->updateWhere(self::TABLE, [
                        'role'         => $change['role'],
                        'docState'     => self::DOC_STATE_OK,
                        'docStateMain' => self::DOC_STATE_MAIN_OK,
                        'modified'     => $now,
                    ], 'id = %i', (int) $change['id']);
                    break;
                case DsUserMirrorResult::CHANGE_REMOVE:
                    $this->db->deleteWhere(self::TABLE, 'id = %i', (int) $change['id']);
                    break;
            }
        }
    }

    private function insertLink(int $dataSourceRowId, int $userId, string $role, string $now): void
    {
        $this->db->insertRow(self::TABLE, [
            'user'        => $userId,
            'data_source' => $dataSourceRowId,
            'role'        => $role,
            'created'     => $now,
            'modified'    => $now,
        ]);
    }

    private function stampSynced(int $dataSourceRowId, string $now): void
    {
        $this->db->updateWhere(self::DATA_SOURCES, ['users_synced_at' => $now], 'id = %i', $dataSourceRowId);
    }
}
