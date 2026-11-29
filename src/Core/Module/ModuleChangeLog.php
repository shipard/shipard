<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Evidence změn modulů zdroje dat — **jediný zápis** do
 * `core_system_module_changes` (#178 D6, D11, U1, U3).
 *
 * Životní cyklus řádku:
 *
 *   start() ─ running ─┬─ markConfigWritten() ─┬─ close(done)
 *                      │                       └─ close(incomplete)   upgrade selhal / neběžel
 *                      └─ close(failed)                               nic se nezapsalo
 *
 * Změnu ze stránky Doplňky založí request ({@see start()} se zdrojem `app`)
 * a odpojený `shpd-ds ds-module … --change=<id>` ji převezme
 * ({@see takeOver()}). Úspěšný `ds-upgrade` — jakkoli spuštěný — uzavře
 * nedokončené změny ({@see closeIncomplete()}).
 *
 * Stav *Přerušeno* se neukládá, odvozuje ho {@see ModuleChange::effectiveState()}.
 */
final class ModuleChangeLog
{
    public const string TABLE = 'core_system_module_changes';

    /** Kolik bajtů konce výpisu se ukládá. */
    public const int OUTPUT_TAIL_BYTES = 4096;

    private const array ACTIONS = [ModuleChange::ACTION_ENABLE, ModuleChange::ACTION_DISABLE, ModuleChange::ACTION_UPGRADE];
    private const array SOURCES = [ModuleChange::SOURCE_APP, ModuleChange::SOURCE_CLI];
    private const array FINAL_STATES = [ModuleChange::STATE_DONE, ModuleChange::STATE_FAILED, ModuleChange::STATE_INCOMPLETE];

    /**
     * Změna, kterou právě dělá tento proces (`ds-module` → `ds-upgrade` ve
     * stejném procesu): upgrade ji při uzavírání nedokončených změn vynechá.
     */
    private static ?int $activeChangeId = null;

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock šev pro testy
     */
    public function __construct(
        private readonly DataSourceConnection $db,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
    }

    /**
     * Má zdroj dat tabulku evidence? Chybí před prvním `ds-upgrade` na verzi,
     * která ji zavedla — volající pak změnu provede bez záznamu.
     */
    public function available(): bool
    {
        try {
            return $this->db->getTableColumns(self::TABLE) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    public function now(): \DateTimeImmutable
    {
        return ($this->clock)();
    }

    /** Označí (nebo `null` zruší) změnu, kterou právě dělá tento proces. */
    public static function holdActive(?int $changeId): void
    {
        self::$activeChangeId = $changeId;
    }

    public static function activeChange(): ?int
    {
        return self::$activeChangeId;
    }

    /**
     * Založí běžící změnu.
     *
     * @param list<array<string, mixed>> $findings nálezy kontrol před vypnutím,
     *     které uživatel potvrdil nebo CLI přebilo
     */
    public function start(
        string $module,
        string $action,
        string $source,
        ?int $user = null,
        ?string $osUser = null,
        array $findings = [],
        bool $forced = false,
        bool $configWritten = false,
    ): ModuleChange {
        if (!in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException("Unknown module change action '{$action}'");
        }
        if (!in_array($source, self::SOURCES, true)) {
            throw new \InvalidArgumentException("Unknown module change source '{$source}'");
        }

        $id = $this->db->insertRow(self::TABLE, [
            'module' => $module,
            'action' => $action,
            'source' => $source,
            'user' => $source === ModuleChange::SOURCE_APP ? $user : null,
            'os_user' => $source === ModuleChange::SOURCE_CLI ? $osUser : null,
            'state' => ModuleChange::STATE_RUNNING,
            'config_written' => $configWritten ? 1 : 0,
            'forced' => $forced ? 1 : 0,
            'findings' => $findings === [] ? null : self::json($findings),
            'created' => $this->now(),
        ]);

        return $this->get($id) ?? throw new \RuntimeException('Module change row disappeared after insert');
    }

    /**
     * Převezme změnu, kterou založil request stránky Doplňky — jen řádek ve
     * stavu `running` se stejným modulem a akcí.
     *
     * @throws \RuntimeException řádek není, není běžící, nebo patří jiné změně
     */
    public function takeOver(int $id, string $module, string $action): ModuleChange
    {
        $change = $this->get($id);
        if ($change === null) {
            throw new \RuntimeException("Change {$id} does not exist");
        }
        if ($change->state !== ModuleChange::STATE_RUNNING) {
            throw new \RuntimeException("Change {$id} is not running (state '{$change->state}')");
        }
        if ($change->module !== $module || $change->action !== $action) {
            throw new \RuntimeException(sprintf(
                "Change %d belongs to '%s %s', not '%s %s'",
                $id,
                $change->action,
                $change->module,
                $action,
                $module,
            ));
        }
        return $change;
    }

    /** `config/main.json` je zapsaný — od teď je přerušená změna Nedokončená. */
    public function markConfigWritten(int $id): void
    {
        $this->db->updateWhere(self::TABLE, ['config_written' => 1], 'id = %i', $id);
    }

    /**
     * Doplní běžící změně nálezy kontrol a příznak vynucení (CLI s `--force`
     * a změna převzatá z aplikace, které kontroly proběhly znovu pod zámkem).
     *
     * @param list<array<string, mixed>> $findings
     */
    public function recordFindings(int $id, array $findings, bool $forced): void
    {
        $this->db->updateWhere(self::TABLE, [
            'findings' => $findings === [] ? null : self::json($findings),
            'forced' => $forced ? 1 : 0,
        ], 'id = %i', $id);
    }

    /** Uzavře změnu jedním z konečných stavů. */
    public function close(int $id, string $state, ?string $message = null, ?string $outputTail = null): void
    {
        if (!in_array($state, self::FINAL_STATES, true)) {
            throw new \InvalidArgumentException("'{$state}' is not a final module change state");
        }
        $this->db->updateWhere(self::TABLE, [
            'state' => $state,
            'message' => $message,
            'output_tail' => $outputTail === null ? null : self::tail($outputTail),
            'finished' => $this->now(),
        ], 'id = %i', $id);
    }

    /**
     * Úspěšný `ds-upgrade` doběhl: uzavře nedokončené změny, aby stránka
     * neukazovala starou chybu (U3). Volá se pod zámkem zdroje dat, takže
     * `running` s už zapsaným `main.json` je přerušená změna — kromě té,
     * kterou právě dělá volající (`$exceptId`). Čerstvý řádek z aplikace
     * (`running`, `main.json` ještě nezapsaný) čeká na svůj proces a zůstává.
     *
     * @return int kolik změn uzavřel
     */
    public function closeIncomplete(?int $exceptId = null): int
    {
        $exceptId ??= self::$activeChangeId;
        $rows = $this->db->fetchAll(
            'SELECT id, state FROM ' . self::TABLE
            . ' WHERE completed_later IS NULL AND (state = %s OR (state = %s AND config_written = 1))',
            ModuleChange::STATE_INCOMPLETE,
            ModuleChange::STATE_RUNNING,
        );

        $closed = 0;
        $now = $this->now();
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if ($id === $exceptId) {
                continue;
            }
            $data = ['completed_later' => $now];
            if ((string) $row['state'] === ModuleChange::STATE_RUNNING) {
                $data['state'] = ModuleChange::STATE_INCOMPLETE;
                $data['finished'] = $now;
            }
            $this->db->updateWhere(self::TABLE, $data, 'id = %i', $id);
            $closed++;
        }
        return $closed;
    }

    public function get(int $id): ?ModuleChange
    {
        $row = $this->db->fetchRow('SELECT * FROM ' . self::TABLE . ' WHERE id = %i', $id);
        return $row === null ? null : ModuleChange::fromRow($row);
    }

    /** @return list<ModuleChange> posledních `$limit` změn všech modulů, od nejnovější */
    public function recent(int $limit = 10): array
    {
        $rows = $this->db->fetchAll('SELECT * FROM ' . self::TABLE . ' ORDER BY id DESC LIMIT %i', max(1, $limit));
        return array_map(ModuleChange::fromRow(...), array_values($rows));
    }

    /**
     * Živá běžící změna zdroje dat (nejvýš jedna, D4) — `running`, kterou
     * {@see ModuleChange::effectiveState()} nevyhodnotí jako přerušenou.
     *
     * @param bool $lockHeld drží zámek zdroje dat někdo jiný než volající
     */
    public function running(bool $lockHeld): ?ModuleChange
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM ' . self::TABLE . ' WHERE state = %s ORDER BY id DESC',
            ModuleChange::STATE_RUNNING,
        );
        $now = $this->now();
        foreach ($rows as $row) {
            $change = ModuleChange::fromRow($row);
            if (!$change->isInterrupted($lockHeld, $now)) {
                return $change;
            }
        }
        return null;
    }

    /**
     * Poslední změna modulu, nebo `null`. `$exceptId` vynechá řádek, který
     * volající právě zapisuje (převzatá změna `finish`).
     */
    public function lastOf(string $module, ?int $exceptId = null): ?ModuleChange
    {
        $row = $this->db->fetchRow(
            'SELECT * FROM ' . self::TABLE . ' WHERE module = %s AND id <> %i ORDER BY id DESC LIMIT 1',
            $module,
            $exceptId ?? 0,
        );
        return $row === null ? null : ModuleChange::fromRow($row);
    }

    /** Konec výpisu v mezích {@see OUTPUT_TAIL_BYTES}, bez rozseknutého znaku. */
    public static function tail(string $output): string
    {
        $output = rtrim($output);
        if (strlen($output) <= self::OUTPUT_TAIL_BYTES) {
            return $output;
        }
        return mb_strcut($output, strlen($output) - self::OUTPUT_TAIL_BYTES, null, 'UTF-8');
    }

    /** @param list<array<string, mixed>> $findings */
    private static function json(array $findings): string
    {
        return (string) json_encode($findings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
