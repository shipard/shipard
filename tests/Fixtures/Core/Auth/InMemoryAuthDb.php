<?php
declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Core\Auth;

use Shipard\Core\Database\DataSourceConnection;

/**
 * In-memory náhrada DataSourceConnection pro auth/OIDC testy. Interpretuje
 * jen SQL, které IdentityMapper / UserIdentities / OidcController /
 * SessionService skutečně posílají (match podle podřetězců). Instancuje se
 * přes ReflectionClass::newInstanceWithoutConstructor().
 *
 * `transactional()` provede práci nad snímkem dat — výjimka vrátí stav
 * před voláním, jako rollback skutečné transakce.
 */
class InMemoryAuthDb extends DataSourceConnection
{
	/** @var array<int, array> */
	public array $users = [];
	/** @var array<int, array> */
	public array $identities = [];
	/** @var array<int, array> evidence připojení a odpojení identit */
	public array $identityEvents = [];
	/** @var array<int, array> */
	public array $transactions = [];
	/** @var array<int, array> */
	public array $sessions = [];
	/** @var array<int, array> */
	public array $authTokens = [];
	public array $executedQueries = [];
	private int $nextId = 1;
	private int $affectedRows = 0;

	public static function create(): self
	{
		$ref = new \ReflectionClass(self::class);
		/** @var self $db */
		$db = $ref->newInstanceWithoutConstructor();
		return $db;
	}

	public function addUser(array $row): int
	{
		return $this->insert($this->users, $row);
	}

	public function addIdentity(array $row): int
	{
		// Nullable sloupce vrací reálná DB vždy — doplnit jako NULL.
		return $this->insert($this->identities, $row + [
			'provider' => 'test', 'email_at_link' => null, 'created' => '2026-01-01 00:00:00', 'last_login' => null,
		]);
	}

	public function transactional(callable $work): mixed
	{
		$snapshot = [
			$this->users, $this->identities, $this->identityEvents,
			$this->transactions, $this->sessions, $this->authTokens,
		];
		try {
			return $work();
		} catch (\Throwable $e) {
			[
				$this->users, $this->identities, $this->identityEvents,
				$this->transactions, $this->sessions, $this->authTokens,
			] = $snapshot;
			throw $e;
		}
	}

	public function addTransaction(array $row): int
	{
		return $this->insert($this->transactions, $row);
	}

	public function addSession(array $row): int
	{
		return $this->insert($this->sessions, $row);
	}

	public function insertRow(string $table, array $data): int
	{
		return match ($table) {
			'core_system_users'             => $this->insert($this->users, $data),
			'core_system_user_identities'   => $this->insert($this->identities, $data),
			'core_system_user_identity_events' => $this->insert($this->identityEvents, $data),
			// Nullable sloupce vrací reálná DB vždy — doplnit jako NULL.
			'core_system_auth_transactions' => $this->insert(
				$this->transactions,
				$data + [
					'handoff_code' => null, 'session_token' => null, 'return_to' => null,
					'link_token_id' => null, 'browser_binding' => null,
					'pending_identity' => null, 'confirm_code' => null,
					'native_challenge' => null,
				],
			),
			'core_system_sessions'          => $this->insert($this->sessions, $data),
			'core_system_auth_tokens'       => $this->insert($this->authTokens, $data),
			default => throw new \LogicException("InMemoryAuthDb: unexpected insert into {$table}"),
		};
	}

	public function fetchRow(mixed ...$args): ?array
	{
		$sql = (string) $args[0];

		if (str_contains($sql, 'core_system_user_identities')) {
			if (str_contains($sql, 'COUNT(*)')) {
				// UserIdentities — ostatní identity uživatele: user_id = %i AND id != %i
				$count = 0;
				foreach ($this->identities as $row) {
					if ((int) $row['user_id'] === (int) $args[1] && (int) $row['id'] !== (int) $args[2]) {
						$count++;
					}
				}
				return ['cnt' => $count];
			}
			if (str_contains($sql, 'WHERE id =')) {
				return $this->identities[(int) $args[1]] ?? null;
			}
			// WHERE issuer = %s AND subject = %s
			foreach ($this->identities as $row) {
				if ($row['issuer'] === $args[1] && $row['subject'] === $args[2]) {
					return $row;
				}
			}
			return null;
		}
		if (str_contains($sql, 'core_system_users')) {
			if (str_contains($sql, 'COUNT(*)')) {
				// Aktivní správci: is_admin = 1 AND is_active = 1
				$count = 0;
				foreach ($this->users as $row) {
					if (!empty($row['is_admin']) && !empty($row['is_active'])) {
						$count++;
					}
				}
				return ['cnt' => $count];
			}
			if (str_contains($sql, 'WHERE id =')) {
				$row = $this->users[(int) $args[1]] ?? null;
				if ($row !== null && str_contains($sql, 'has_password')) {
					$row += ['is_admin' => 0, 'is_active' => 0];
					$row['has_password'] = ($row['password_hash'] ?? null) !== null ? 1 : 0;
				}
				return $row;
			}
			if (str_contains($sql, 'WHERE login =')) {
				foreach ($this->users as $row) {
					if ($row['login'] === $args[1]) {
						return $row;
					}
				}
				return null;
			}
		}
		if (str_contains($sql, 'core_system_auth_transactions')) {
			$column = match (true) {
				str_contains($sql, 'WHERE handoff_code') => 'handoff_code',
				str_contains($sql, 'WHERE confirm_code') => 'confirm_code',
				default                                  => 'state',
			};
			foreach ($this->transactions as $row) {
				if (($row[$column] ?? null) === $args[1]) {
					return $row;
				}
			}
			return null;
		}
		if (str_contains($sql, 'core_system_auth_tokens')) {
			if (str_contains($sql, 'SELECT delivery')) {
				// AuthTokenService::deliveryOf() — id + purpose.
				$row = $this->authTokens[(int) $args[1]] ?? null;
				return $row !== null && $row['purpose'] === $args[2]
					? ['delivery' => $row['delivery'] ?? null] : null;
			}
			if (str_contains($sql, 'WHERE user_id =')) {
				// AuthTokenService::pending() — poslední čekající platný token.
				$found = null;
				foreach ($this->authTokens as $row) {
					if ((int) $row['user_id'] === (int) $args[1]
						&& $row['purpose'] === $args[2]
						&& $this->isPending($row, $args[3])) {
						$found = $row;
					}
				}
				return $found === null ? null : [
					'id' => $found['id'], 'created' => $found['created'],
					'expires' => $found['expires'], 'channel' => $found['channel'] ?? null,
				];
			}
			// AuthTokenService::validate() — hash + purpose IN + nepoužitý +
			// nezrušený + neexpirovaný; post-consume lookup je jen WHERE token_hash.
			if (str_contains($sql, 'used_at IS NULL') && str_contains($sql, 'WHERE id =')) {
				// AuthTokenService::findById()
				$row = $this->authTokens[(int) $args[1]] ?? null;
				return $row !== null
					&& in_array($row['purpose'], (array) $args[2], true)
					&& $this->isPending($row, $args[3])
						? ['user_id' => $row['user_id']] : null;
			}
			if (str_contains($sql, 'used_at IS NULL')) {
				foreach ($this->authTokens as $row) {
					if ($row['token_hash'] === $args[1]
						&& in_array($row['purpose'], (array) $args[2], true)
						&& $this->isPending($row, $args[3])) {
						return ['id' => $row['id'], 'user_id' => $row['user_id'], 'purpose' => $row['purpose']];
					}
				}
				return null;
			}
			if (str_contains($sql, 'WHERE id =')) {
				// AuthTokenService::consumeById() — lookup po spálení.
				$row = $this->authTokens[(int) $args[1]] ?? null;
				return $row === null ? null : ['user_id' => $row['user_id']];
			}
			foreach ($this->authTokens as $row) {
				if ($row['token_hash'] === $args[1]) {
					return ['user_id' => $row['user_id']];
				}
			}
			return null;
		}
		if (str_contains($sql, 'core_system_sessions')) {
			foreach ($this->sessions as $row) {
				if ($row['token'] === $args[1]) {
					return $row;
				}
			}
			return null;
		}

		throw new \LogicException("InMemoryAuthDb: unexpected fetchRow: {$sql}");
	}

	public function fetchAll(mixed ...$args): array
	{
		$sql = (string) $args[0];

		if (str_contains($sql, 'FROM core_system_user_identities') && str_contains($sql, 'u.is_system = 0')) {
			// UserIdentities::snapshotForIssuer() — identity issueru u aktivních
			// ne-systémových uživatelů. Issuer se porovnává bez ohledu na
			// velikost písmen jako collation sloupce; přesnou shodu dělá služba.
			$result = [];
			foreach ($this->identities as $row) {
				$user = $this->users[(int) $row['user_id']] ?? null;
				if ($user === null || !($user['is_active'] ?? 0) || ($user['is_system'] ?? 0)) {
					continue;
				}
				if (mb_strtolower((string) $row['issuer']) !== mb_strtolower((string) $args[1])) {
					continue;
				}
				$result[] = ['issuer' => $row['issuer'], 'subject' => $row['subject'], 'is_admin' => $user['is_admin'] ?? 0];
			}
			return $result;
		}

		if (str_contains($sql, 'FROM core_system_user_identities')) {
			// UserIdentities::listForUser() (user_id = %i) a listWithLogins()
			// (JOIN na uživatele, volitelně u.login = %s).
			$withLogins = str_contains($sql, 'JOIN core_system_users');
			$result = [];
			foreach ($this->identities as $row) {
				$login = $this->users[(int) $row['user_id']]['login'] ?? null;
				if ($withLogins) {
					if (str_contains($sql, 'u.login =') && $login !== $args[1]) {
						continue;
					}
					$row['login'] = $login;
				} elseif ((int) $row['user_id'] !== (int) $args[1]) {
					continue;
				}
				$result[] = $row;
			}
			return $result;
		}

		if (str_contains($sql, 'FROM core_system_auth_tokens t')) {
			// AuthTokenService::history() — tokeny uživatele a účelu,
			// nejnovější první, se jménem vydavatele a bez hashe.
			$result = [];
			foreach ($this->authTokens as $row) {
				if ((int) $row['user_id'] !== (int) $args[1] || $row['purpose'] !== $args[2]) {
					continue;
				}
				unset($row['token_hash'], $row['user_id'], $row['purpose']);
				$row['created_by_name'] = $this->users[(int) ($row['created_by'] ?? 0)]['full_name'] ?? null;
				$result[] = $row;
			}
			usort($result, static fn (array $a, array $b): int => [$b['created'], $b['id']] <=> [$a['created'], $a['id']]);
			return $result;
		}

		if (str_contains($sql, 'core_system_users') && str_contains($sql, 'email =')) {
			$result = [];
			foreach ($this->users as $row) {
				if (($row['email'] ?? null) === $args[1] && ($row['is_active'] ?? 0)) {
					$result[] = $row;
				}
			}
			return $result;
		}

		if (str_contains($sql, 'core_system_sessions') && str_contains($sql, 'user_id =')) {
			$result = [];
			foreach ($this->sessions as $row) {
				if ((int) $row['user_id'] === (int) $args[1]) {
					$result[] = $row;
				}
			}
			return $result;
		}

		throw new \LogicException("InMemoryAuthDb: unexpected fetchAll: {$sql}");
	}

	public function fetchSingle(mixed ...$args): mixed
	{
		$sql = (string) $args[0];

		// SettingsStore::get() — testy settings neplní, ds_name padá na
		// config->getName().
		if (str_contains($sql, 'core_system_settings')) {
			return null;
		}

		throw new \LogicException("InMemoryAuthDb: unexpected fetchSingle: {$sql}");
	}

	public function execute(mixed ...$args): void
	{
		$this->executedQueries[] = $args;
		$sql = (string) $args[0];

		if (str_contains($sql, 'UPDATE core_system_user_identities SET last_login')) {
			$this->identities[(int) $args[2]]['last_login'] = $args[1];
			return;
		}
		if (str_contains($sql, 'DELETE FROM core_system_user_identities WHERE id =')) {
			$this->affectedRows = isset($this->identities[(int) $args[1]]) ? 1 : 0;
			unset($this->identities[(int) $args[1]]);
			return;
		}
		if (str_contains($sql, 'UPDATE core_system_auth_transactions SET handoff_code')) {
			$id = (int) $args[4];
			$this->transactions[$id]['handoff_code'] = $args[1];
			$this->transactions[$id]['session_token'] = $args[2];
			$this->transactions[$id]['expires'] = $args[3];
			return;
		}
		if (str_contains($sql, 'UPDATE core_system_auth_transactions SET pending_identity')) {
			$id = (int) $args[4];
			$this->transactions[$id]['pending_identity'] = $args[1];
			$this->transactions[$id]['confirm_code'] = $args[2];
			$this->transactions[$id]['expires'] = $args[3];
			return;
		}
		if (str_contains($sql, 'DELETE FROM core_system_auth_transactions WHERE id =')) {
			$this->affectedRows = isset($this->transactions[(int) $args[1]]) ? 1 : 0;
			unset($this->transactions[(int) $args[1]]);
			return;
		}
		if (str_contains($sql, 'DELETE FROM core_system_auth_transactions WHERE expires <')) {
			foreach ($this->transactions as $id => $row) {
				if ($row['expires'] < $args[1]) {
					unset($this->transactions[$id]);
				}
			}
			return;
		}
		if (str_contains($sql, 'DELETE FROM core_system_sessions WHERE token =')) {
			foreach ($this->sessions as $id => $row) {
				if ($row['token'] === $args[1]) {
					unset($this->sessions[$id]);
				}
			}
			return;
		}
		if (str_contains($sql, 'DELETE FROM core_system_sessions WHERE id =')) {
			$this->affectedRows = 0;
			foreach ($this->sessions as $id => $row) {
				if ((int) $row['id'] === (int) $args[1] && (int) $row['user_id'] === (int) $args[2]) {
					unset($this->sessions[$id]);
					$this->affectedRows++;
				}
			}
			return;
		}
		if (str_contains($sql, 'DELETE FROM core_system_sessions WHERE user_id =')) {
			$keepToken = str_contains($sql, 'token !=') ? $args[2] : null;
			$this->affectedRows = 0;
			foreach ($this->sessions as $id => $row) {
				if ((int) $row['user_id'] === (int) $args[1]
					&& ($keepToken === null || $row['token'] !== $keepToken)) {
					unset($this->sessions[$id]);
					$this->affectedRows++;
				}
			}
			return;
		}
		if (str_contains($sql, 'UPDATE core_system_auth_tokens SET used_at')) {
			// AuthTokenService::consume() / consumeById() — atomický
			// single-use UPDATE, klíčem je hash tokenu nebo id řádku;
			// způsob přijetí se zapisuje tamtéž.
			$byId = str_contains($sql, 'WHERE id =');
			$this->affectedRows = 0;
			foreach ($this->authTokens as $id => $row) {
				if (($byId ? (int) $row['id'] === (int) $args[3] : $row['token_hash'] === $args[3])
					&& in_array($row['purpose'], (array) $args[4], true)
					&& $this->isPending($row, $args[5])) {
					$this->authTokens[$id]['used_at'] = $this->toDateString($args[1]);
					$this->authTokens[$id]['used_via'] = $args[2];
					$this->affectedRows++;
				}
			}
			return;
		}
		if (str_contains($sql, 'UPDATE core_system_auth_tokens SET revoked_at')) {
			// AuthTokenService::revokePending() — čekající tokeny uživatele
			// a účelu (nový token, Zrušit pozvánku).
			$this->affectedRows = 0;
			foreach ($this->authTokens as $id => $row) {
				if ((int) $row['user_id'] === (int) $args[4]
					&& $row['purpose'] === $args[5]
					&& $this->isPending($row, $args[6])) {
					$this->authTokens[$id]['revoked_at'] = $this->toDateString($args[1]);
					$this->authTokens[$id]['revoked_by'] = $args[2];
					$this->authTokens[$id]['revoke_reason'] = $args[3];
					$this->affectedRows++;
				}
			}
			return;
		}
		if (str_contains($sql, 'UPDATE core_system_auth_tokens SET delivery')) {
			// AuthTokenService::recordDelivery() — id + purpose.
			$id = (int) $args[3];
			$this->affectedRows = 0;
			if (isset($this->authTokens[$id]) && $this->authTokens[$id]['purpose'] === $args[4]) {
				$this->authTokens[$id]['delivery'] = $args[1];
				$this->authTokens[$id]['delivery_at'] = $this->toDateString($args[2]);
				$this->affectedRows = 1;
			}
			return;
		}
		if (str_contains($sql, 'UPDATE core_system_users SET password_hash')) {
			$this->users[(int) $args[2]]['password_hash'] = $args[1];
			return;
		}

		throw new \LogicException("InMemoryAuthDb: unexpected execute: {$sql}");
	}

	public function deleteWhere(string $table, string $where, mixed ...$whereParams): void
	{
		if ($table === 'core_system_auth_tokens' && str_contains($where, 'expires <')) {
			// AuthTokenService::prune() — jen daný účel (obnova hesla).
			foreach ($this->authTokens as $id => $row) {
				if ($row['purpose'] === $whereParams[0] && $row['expires'] < $this->toDateString($whereParams[1])) {
					unset($this->authTokens[$id]);
				}
			}
			return;
		}

		throw new \LogicException("InMemoryAuthDb: unexpected deleteWhere: {$table} WHERE {$where}");
	}

	public function getAffectedRows(): int
	{
		return $this->affectedRows;
	}

	/** Nepoužitý, nezrušený a neprošlý token — pravidlo všech kontrol platnosti. */
	private function isPending(array $row, mixed $now): bool
	{
		return $row['used_at'] === null
			&& ($row['revoked_at'] ?? null) === null
			&& $row['expires'] > $this->toDateString($now);
	}

	private function toDateString(mixed $value): string
	{
		return $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : (string) $value;
	}

	private function insert(array &$storage, array $data): int
	{
		$id = $this->nextId++;
		$data['id'] = $id;
		$storage[$id] = $data;
		return $id;
	}
}
