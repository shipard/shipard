<?php

declare(strict_types=1);

namespace Shipard\Module\Tasks\Core\Upgrade;

use Dibi\Connection;
use Shipard\Core\Markdown\MarkdownEscaper;
use Shipard\Module\Tasks\Core\TaskDocument;

/**
 * Jednorázový převod úkolů z doby před přestavbou (#199 D11, D15, U12).
 *
 * Značkou nepřevedeného řádku je `number IS NULL` — nový úkol dostává číslo
 * hned při založení. Každý řádek se převádí **jedním** příkazem `UPDATE`
 * s podmínkou na značku: číslo, stav, čas uzavření i popis se změní
 * najednou, takže druhý běh už řádek nenajde a popis se nikdy neescapuje
 * podruhé (`MarkdownEscaper::fromPlainText()` není idempotentní).
 *
 *   - číslo: podle pořadí vzniku (`created`, `id`), navazuje na nejvyšší
 *   - stavy: Nový / V práci / Pozastaveno → Otevřený, Hotovo → Vyřešený,
 *     Smazáno → Uzavřený bez řešení
 *   - `closed_at` uzavřených: čas poslední změny, jinak vzniku
 *   - popis: prostý text → Markdown, který vypadá stejně
 */
final class TasksRebuildConversion
{
    public const TABLE         = TaskDocument::TABLE;
    public const MARKER_COLUMN = 'number';

    /** Starý stav → nový stav; neznámý stav skončí jako Otevřený. */
    private const STATE_MAP = [
        10 => TaskDocument::STATE_OPEN,
        20 => TaskDocument::STATE_OPEN,
        30 => TaskDocument::STATE_OPEN,
        40 => TaskDocument::STATE_RESOLVED,
        70 => TaskDocument::STATE_NOT_PLANNED,
        90 => TaskDocument::STATE_NOT_PLANNED,
    ];

    /** `mainState` stavů z `tasks.core.docStatesTasks`. */
    private const MAIN_STATE = [
        TaskDocument::STATE_OPEN        => 1,
        TaskDocument::STATE_RESOLVED    => 4,
        TaskDocument::STATE_NOT_PLANNED => 5,
    ];

    /** @param (\Closure(string, mixed...): int)|null $executor šev pro testy — Dibi `query()` je final */
    public function __construct(
        private readonly Connection $db,
        private readonly ?\Closure $executor = null,
    ) {
    }

    /** @return int počet převedených (očíslovaných) úkolů */
    public function run(): int
    {
        $rows = $this->db->fetchAll(
            'SELECT [id], [description], [docState], [created], [modified] FROM %n'
            . ' WHERE [number] IS NULL ORDER BY [created], [id]',
            self::TABLE,
        );
        if ($rows === []) {
            return 0;
        }

        $number = (int) $this->db->fetchSingle('SELECT COALESCE(MAX([number]), 0) FROM %n', self::TABLE);

        $converted = 0;
        foreach ($rows as $row) {
            $state = self::STATE_MAP[(int) $row['docState']] ?? TaskDocument::STATE_OPEN;

            $set = [
                'number'       => $number + 1,
                'docState'     => $state,
                'docStateMain' => self::MAIN_STATE[$state],
            ];
            if ($state !== TaskDocument::STATE_OPEN) {
                $set['closed_at'] = $row['modified'] ?? $row['created'] ?? date('Y-m-d H:i:s');
            }
            $description = (string) ($row['description'] ?? '');
            if ($description !== '') {
                $set['description'] = MarkdownEscaper::fromPlainText($description, keepTwigTags: false);
            }

            $affected = $this->execute(
                'UPDATE %n SET %a WHERE [id] = %i AND [number] IS NULL',
                self::TABLE,
                $set,
                (int) $row['id'],
            );
            if ($affected > 0) {
                $number++;
                $converted++;
            }
        }

        return $converted;
    }

    private function execute(string $sql, mixed ...$args): int
    {
        if ($this->executor !== null) {
            return (int) ($this->executor)($sql, ...$args);
        }
        $this->db->query($sql, ...$args);
        return $this->db->getAffectedRows();
    }
}
