<?php

declare(strict_types=1);

namespace Shipard\Core\Markdown;

use Twig\Environment;
use Twig\Runtime\EscaperRuntime;

/**
 * Escapování hodnot vkládaných do textu, který se pak zpracuje jako
 * Markdown (#90 D50, #192). Text píše uživatel a Markdown v něm je záměr;
 * hodnota z dokladu (název firmy, poznámka, číslo) Markdown být nesmí —
 * `*`, `_` nebo `[odkaz](…)` v datech by změnily vzhled tisku nebo do něj
 * vložily odkaz.
 *
 * CommonMark dovoluje zpětným lomítkem escapovat jakýkoli znak ASCII
 * interpunkce a vypíše ho beze změny. Escapuje se proto všechna — žádné
 * výjimky podle polohy v řádku: `1.210,50` i `2. 10. 2026` vyjdou stejně,
 * jen už nemůžou začít číslovaný seznam.
 */
final class MarkdownEscaper
{
    /** Název strategie autoescape v Twigu textů zpracovaných Markdownem. */
    public const STRATEGY = 'markdown';

    /** Značky Twig — v šabloně jsou pro Markdown atomy (#192 D16). */
    private const TWIG_TAG = '/(\{\{[\s\S]*?\}\}|\{%[\s\S]*?%\}|\{#[\s\S]*?#\})/';

    private const PUNCTUATION = '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~';

    public static function escape(string $value): string
    {
        // Konce řádků hodnoty (adresa, víceřádková poznámka) jako tvrdé
        // zalomení; mezery kolem nich pryč — čtyři mezery na začátku řádku
        // by jinak daly blok kódu.
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = (string) preg_replace('/[ \t]*\n[ \t]*/', "\n", $value);

        $value = addcslashes($value, self::PUNCTUATION);

        return str_replace("\n", "  \n", $value);
    }

    /**
     * Prostý text → Markdown, který se vykreslí stejně (#192 D11, D15) —
     * pro pole, které se na Markdown přepíná, a jeho stávající obsah.
     *
     * Interpunkce se escapuje jako v `escape()`. Konec řádku zůstává koncem
     * řádku (Markdown ho kreslí jako nový řádek, D4) a prázdný řádek dělí
     * odstavce; mezery kolem konců řádků mizí — odsazený řádek by byl blok
     * kódu.
     *
     * Výsledek je Markdown: druhé volání nad ním by escapovalo zpětná
     * lomítka. Kdo převádí uložená data, musí si hotový převod poznamenat.
     *
     * @param bool $keepTwigTags Text je šablona: značky `{{ … }}`, `{% … %}`
     *        a `{# … #}` zůstanou znak po znaku (D16).
     */
    public static function fromPlainText(string $text, bool $keepTwigTags): string
    {
        $text  = str_replace(["\r\n", "\r"], "\n", $text);
        $parts = $keepTwigTags
            ? (preg_split(self::TWIG_TAG, $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text])
            : [$text];

        $markdown = '';
        foreach ($parts as $index => $part) {
            // Dělení se zachycením střídá text (sudé) a značku (liché).
            if ($keepTwigTags && $index % 2 === 1) {
                $markdown .= $part;
                continue;
            }
            $part = (string) preg_replace('/[ \t]*\n[ \t]*/', "\n", $part);
            if ($markdown === '') {
                $part = ltrim($part, " \t");
            }
            $markdown .= addcslashes($part, self::PUNCTUATION);
        }
        return $markdown;
    }

    /**
     * Markdown bez zpětných lomítek před interpunkcí — pro místo, kde se
     * Markdown čte jako prostý text (textová část e-mailu, #192 D10):
     * escapovaná hodnota `14\. 10\. 2026` tam má vyjít `14. 10. 2026`.
     * Formátovací značky, které napsal uživatel, zůstávají.
     */
    public static function unescape(string $markdown): string
    {
        return (string) preg_replace('/\\\\([!-\/:-@\[-`{-~])/', '$1', $markdown);
    }

    /**
     * Zaregistruje v Twigu strategii `markdown`: vypsaná hodnota se escapuje
     * pro Markdown. Twig předává escaperu hodnotu tak, jak je v datech —
     * i null (nevyplněný údaj) nebo číslo. Pole a objekt text nejsou.
     */
    public static function registerTwig(Environment $twig): void
    {
        $twig->getRuntime(EscaperRuntime::class)->setEscaper(
            self::STRATEGY,
            static fn (mixed $value): string => $value === null || is_scalar($value) || $value instanceof \Stringable
                ? self::escape((string) $value)
                : throw new \InvalidArgumentException('Value of type ' . get_debug_type($value) . ' cannot be printed as text'),
        );
    }
}
