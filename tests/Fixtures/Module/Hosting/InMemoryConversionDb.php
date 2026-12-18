<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Module\Hosting;

/**
 * In-memory databáze pro testy akce Zahájit převod (#191 D35): k tabulce
 * starých zdrojů dat a registru adresních klíčů přidá servery hostingu
 * a uživatele. `transactional()` provede práci nad kopií stavu — výjimka
 * vrátí tabulky do stavu před voláním, jako ROLLBACK.
 */
class InMemoryConversionDb extends InMemoryLegacyDb
{
    /** @var list<array<string, mixed>> hosting_core_servers */
    public array $servers = [];
    /** @var list<array<string, mixed>> core_system_users */
    public array $users = [];

    public function fetchAll(mixed ...$args): array
    {
        $sql = (string) $args[0];
        if (str_contains($sql, 'FROM `hosting_core_servers`')) {
            $states = array_map('intval', (array) $args[1]);
            $rows = array_values(array_filter(
                $this->servers,
                static fn (array $r): bool => (int) $r['can_provision'] === 1 && in_array((int) $r['docState'], $states, true),
            ));
            usort($rows, static fn (array $a, array $b): int => [$a['name'], $a['id']] <=> [$b['name'], $b['id']]);
            return $rows;
        }
        if (str_contains($sql, 'FROM `core_system_users`')) {
            $rows = array_values(array_filter(
                $this->users,
                static fn (array $r): bool => (int) $r['is_active'] === 1 && (int) $r['is_system'] === 0,
            ));
            usort($rows, static fn (array $a, array $b): int => [$a['full_name'], $a['login']] <=> [$b['full_name'], $b['login']]);
            return $rows;
        }
        return parent::fetchAll(...$args);
    }

    public function transactional(callable $work): mixed
    {
        $snapshot = [$this->legacy, $this->dataSources, $this->keys];
        try {
            return $work();
        } catch (\Throwable $e) {
            [$this->legacy, $this->dataSources, $this->keys] = $snapshot;
            throw $e;
        }
    }
}
