<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Prints\Upgrade;

use Dibi\Connection;
use Shipard\Core\Markdown\MarkdownEscaper;
use Shipard\Core\Prints\Texts\PrintTextSlot;
use Shipard\Module\Core\Prints\PrintTextDocument;

/**
 * Převod textů na tiscích z doby před editorem Markdownu (#192 D15).
 *
 * Slot Text e-mailu býval prostý text; od #192 D10 je Markdown. Uložený
 * text by se bez převodu začal číst jinak — hvězdička by dala kurzívu,
 * řádek „1. splátka“ číslovaný seznam. `MarkdownEscaper::fromPlainText()`
 * z něj udělá Markdown, který vypadá stejně; značky Twig nechává znak po
 * znaku (D16). Ostatní sloty Markdown byly vždy, předmět e-mailu zůstává
 * prostým textem — těm se jen zapíše formát.
 *
 * Převod řídí **výhradně** sloupec `text_format` (`NULL` = nepřevedeno),
 * nikdy obsah textu: druhý převod téhož textu by escapoval zpětná lomítka.
 * Text a formát se zapisují jedním příkazem na řádek, takže přerušený běh
 * nenechá řádek napůl; druhý běh už nic nenajde.
 *
 * Volá ho `ds-upgrade` (vždy, i pod `skipProvisioning`). Řádek vložený mimo
 * `PrintTextDocument` (přímý INSERT) má `text_format NULL` a další
 * `ds-upgrade` ho převede — kdo tak text zakládá, formát nastaví sám.
 */
final class PrintTextsMarkdownConversion
{
    public const FORMAT_COLUMN = 'text_format';
    public const FORMAT        = 'markdown';

    public function __construct(
        private readonly Connection $db,
        private readonly ?\Closure $executor = null,
    ) {}

    /** @return int počet převedených textů slotu Text e-mailu */
    public function run(): int
    {
        $rows = $this->db->fetchAll(
            'SELECT [id], [text] FROM %n WHERE [text_format] IS NULL AND [slot] = %s ORDER BY [id]',
            PrintTextDocument::TABLE,
            PrintTextSlot::EmailBody->value,
        );

        $converted = 0;
        foreach ($rows as $row) {
            $converted += $this->execute(
                'UPDATE %n SET %a WHERE [id] = %i AND [text_format] IS NULL',
                PrintTextDocument::TABLE,
                [
                    'text'              => MarkdownEscaper::fromPlainText((string) $row['text'], keepTwigTags: true),
                    self::FORMAT_COLUMN => self::FORMAT,
                ],
                (int) $row['id'],
            );
        }

        $this->execute(
            'UPDATE %n SET %a WHERE [text_format] IS NULL',
            PrintTextDocument::TABLE,
            [self::FORMAT_COLUMN => self::FORMAT],
        );

        return $converted;
    }

    /** Zápis (Dibi `query` je final — `$executor` je šev pro testy). */
    private function execute(string $sql, mixed ...$args): int
    {
        if ($this->executor !== null) {
            return (int) ($this->executor)($sql, ...$args);
        }
        $this->db->query($sql, ...$args);
        return $this->db->getAffectedRows();
    }
}
