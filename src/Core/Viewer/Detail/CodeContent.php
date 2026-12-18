<?php

declare(strict_types=1);

namespace Shipard\Core\Viewer\Detail;

/**
 * Blok obsahu `code` — strojový výpis neproporcionálním písmem (JSON
 * kontextu upozornění, příkazy pro terminál):
 *
 * ```json
 * {"type": "code", "text": "cd /opt/shipard && …", "copy": true}
 * ```
 *
 * `copy` (#191 D41, výchozí `false`) = frontend nabídne tlačítko
 * Kopírovat, které do schránky vloží přesně `text` bloku. Klíč je
 * nepovinný; jiná hodnota než boolean je porušení kontraktu
 * ({@see DetailContent::blockProblems()}).
 */
final class CodeContent
{
    public const TYPE = 'code';

    private function __construct()
    {
    }

    /**
     * @return array{type: string, text: string, copy?: bool}
     */
    public static function block(string $text, bool $copy = false): array
    {
        $block = ['type' => self::TYPE, 'text' => $text];
        if ($copy) {
            $block['copy'] = true;
        }
        return $block;
    }

    /**
     * Co na bloku `code` neodpovídá kontraktu — prázdný seznam = v pořádku.
     *
     * @param array<mixed> $block
     * @return list<string>
     */
    public static function problems(array $block): array
    {
        if (array_key_exists('copy', $block) && !is_bool($block['copy'])) {
            return ['code.copy must be a boolean'];
        }
        return [];
    }
}
