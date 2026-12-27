<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Mail;

use PHPUnit\Framework\MockObject\MockObject;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Mail\MailOutboxService;

/**
 * Fronta odchozí pošty v paměti pro testy, které potřebují **stav** fronty
 * (vyřízení celé fronty): napojí se na mock spojení a odpovídá na dotazy,
 * které {@see MailOutboxService} pro frontu používá. Dotaz, který nezná,
 * shodí test — tichá prázdná odpověď by test nechala projít naprázdno.
 */
final class MemoryOutbox
{
    /** @var array<int, array<string, mixed>> id → řádek fronty */
    public array $rows = [];
    /** @var list<array<string, mixed>> řádky logu pokusů */
    public array $log = [];
    private int $affected = 0;

    /** @param array<string, mixed> $override */
    public function add(int $id, string $state = 'pending', array $override = []): void
    {
        $this->rows[$id] = $override + [
            'id' => $id, 'state' => $state, 'priority' => 0, 'created' => '2027-01-01 08:00:00',
            'attempt_count' => 0, 'next_attempt' => '2027-01-01 08:00:00', 'claimed_at' => null,
            'email_from' => 'noreply@firma.cz', 'email_to' => 'zakaznik@example.com', 'subject' => 'Faktura',
            'origin_ref' => null, 'last_error' => null, 'sent_at' => null,
        ];
    }

    /** @return array<string, int> stav → počet */
    public function states(): array
    {
        $states = array_count_values(array_column($this->rows, 'state'));
        ksort($states);
        return $states;
    }

    public function attach(DataSourceConnection&MockObject $db): void
    {
        $db->method('execute')->willReturnCallback(function (mixed ...$args): void {
            $this->execute(...$args);
        });
        $db->method('getAffectedRows')->willReturnCallback(fn (): int => $this->affected);
        $db->method('fetchRow')->willReturnCallback(fn (mixed ...$args): ?array => $this->rows[(int) $args[1]] ?? null);
        $db->method('fetchAll')->willReturnCallback(fn (mixed ...$args): array => $this->fetchAll((string) $args[0]));
        $db->method('fetchSingle')->willReturnCallback(fn (mixed ...$args): mixed => $this->fetchSingle(...$args));
        $db->method('updateWhere')->willReturnCallback(
            function (string $table, array $data, string $where, mixed ...$params): void {
                if ($table !== MailOutboxService::TABLE || $where !== 'id = %i') {
                    throw new \LogicException("MemoryOutbox: unexpected update of {$table} where {$where}");
                }
                $this->rows[(int) $params[0]] = $data + $this->rows[(int) $params[0]];
            },
        );
        $db->method('insertRow')->willReturnCallback(function (string $table, array $data): int {
            if ($table !== MailOutboxService::LOG_TABLE) {
                throw new \LogicException("MemoryOutbox: unexpected insert into {$table}");
            }
            $this->log[] = $data;
            return count($this->log);
        });
    }

    private function execute(mixed ...$args): void
    {
        $sql = (string) $args[0];
        $this->affected = 0;
        if (str_contains($sql, "SET state = 'sending'")) {
            // Zámek jedné zprávy: (sql, čas, id).
            $this->transition((int) $args[2], 'pending', ['state' => 'sending', 'claimed_at' => $args[1]]);
        } elseif (str_contains($sql, "WHERE state = 'sending'") && !str_contains($sql, 'claimed_at <')) {
            foreach (array_keys($this->rows) as $id) {
                $this->transition($id, 'sending', ['state' => 'pending', 'claimed_at' => null]);
            }
        } elseif (str_contains($sql, "AND state = 'failed'")) {
            // Návrat selhané zprávy do fronty: (sql, čas, id).
            $this->transition((int) $args[2], 'failed', [
                'state' => 'pending', 'attempt_count' => 0, 'next_attempt' => $args[1], 'last_error' => null,
            ]);
        } else {
            throw new \LogicException("MemoryOutbox: unexpected statement: {$sql}");
        }
    }

    /** @param array<string, mixed> $data */
    private function transition(int $id, string $from, array $data): void
    {
        if (($this->rows[$id]['state'] ?? null) === $from) {
            $this->rows[$id] = $data + $this->rows[$id];
            $this->affected++;
        }
    }

    /** @return list<array{id: int}> */
    private function fetchAll(string $sql): array
    {
        $state = match (true) {
            str_contains($sql, "state = 'failed'") => 'failed',
            str_contains($sql, "state = 'pending'") && !str_contains($sql, 'next_attempt') && !str_contains($sql, 'LIMIT') => 'pending',
            default => throw new \LogicException("MemoryOutbox: unexpected query: {$sql}"),
        };
        $rows = array_filter($this->rows, static fn (array $row): bool => $row['state'] === $state);
        usort($rows, static fn (array $a, array $b): int => [$b['priority'], $a['created'], $a['id']] <=> [$a['priority'], $b['created'], $b['id']]);
        return array_map(static fn (array $row): array => ['id' => $row['id']], $rows);
    }

    private function fetchSingle(mixed ...$args): mixed
    {
        $sql = (string) $args[0];
        if (str_contains($sql, 'COUNT(*)')) {
            $states = isset($args[1]) && is_array($args[1]) ? $args[1] : ['pending', 'sending', 'failed'];
            return count(array_filter($this->rows, static fn (array $row): bool => in_array($row['state'], $states, true)));
        }
        if (str_contains($sql, 'SELECT origin_ref')) {
            return $this->rows[(int) $args[1]]['origin_ref'] ?? null;
        }
        throw new \LogicException("MemoryOutbox: unexpected query: {$sql}");
    }
}
