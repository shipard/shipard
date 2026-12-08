<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Docs\Core\DocKinds;

/**
 * Databáze pro testy druhů dokladů (#197 D7): mock rozlišující dotazy podle
 * tabulky — druhy, číselné řady (režim a výchozí druh) a hlavičky dokladů
 * (původní doklad opravného dokladu). Ostatní dotazy vrací prázdno.
 */
trait DocKindsDbTrait
{
    /** @return list<array<string, mixed>> */
    protected function sampleKinds(): array
    {
        return [
            ['id' => 11, 'name' => 'Členské příspěvky', 'code' => 'clenske', 'doc_type' => 'invno', 'docState' => 40],
            ['id' => 12, 'name' => 'Archivní druh', 'code' => 'archiv', 'doc_type' => 'invno', 'docState' => 70],
            ['id' => 13, 'name' => 'Smazaný druh', 'code' => 'smazany', 'doc_type' => 'invno', 'docState' => 90],
            ['id' => 14, 'name' => 'Běžný prodej', 'code' => 'bezny', 'doc_type' => 'invno', 'docState' => 10],
            ['id' => 21, 'name' => 'Zálohy na energie', 'code' => 'energie', 'doc_type' => 'invni', 'docState' => 40],
        ];
    }

    /**
     * @param list<array<string, mixed>>       $kinds  řádky `docs_core_kinds`
     * @param array<int, array<string, mixed>> $series id řady → {doc_kind_mode, doc_kind}
     * @param array<int, array<string, mixed>> $heads  id dokladu → řádek hlavičky
     */
    protected function kindsDb(?array $kinds = null, array $series = [], array $heads = []): DataSourceConnection
    {
        $kinds ??= $this->sampleKinds();
        $live = static fn (string $docType): array => array_values(array_filter(
            $kinds,
            static fn (array $k): bool => $k['doc_type'] === $docType
                && in_array($k['docState'], DocKinds::LIVE_STATES, true),
        ));

        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturnCallback(
            static function (string $sql, mixed ...$params) use ($kinds, $series, $heads, $live): ?array {
                if (str_contains($sql, '`' . DocKinds::TABLE . '`')) {
                    if (str_contains($sql, '`doc_type` = %s')) {
                        return $live((string) $params[0])[0] ?? null;
                    }
                    foreach ($kinds as $kind) {
                        if ($kind['id'] === (int) $params[0]) {
                            return $kind;
                        }
                    }
                    return null;
                }
                if (str_contains($sql, 'economy_codebooks_cash_desks')) {
                    return null;
                }
                if (str_contains($sql, '`docs_core_number_series`')) {
                    $id = (int) $params[0];
                    return isset($series[$id]) ? ['id' => $id] + $series[$id] : null;
                }
                if (str_contains($sql, '`docs_core_heads`')) {
                    return $heads[(int) $params[0]] ?? null;
                }
                return null;
            },
        );
        $db->method('fetchAll')->willReturnCallback(
            static function (string $sql, mixed ...$params) use ($live): array {
                if (!str_contains($sql, '`' . DocKinds::TABLE . '`')) {
                    return [];
                }
                $rows = $live((string) $params[0]);
                usort($rows, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
                return $rows;
            },
        );
        return $db;
    }
}
