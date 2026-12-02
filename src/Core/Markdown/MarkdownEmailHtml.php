<?php

declare(strict_types=1);

namespace Shipard\Core\Markdown;

/**
 * Markdown → HTML část e-mailu (#192 D10): celý dokument s **inline styly**.
 * Poštovní klienti `<style>` v hlavičce často zahazují a třídy neznají,
 * proto každý prvek nese svůj vzhled sám.
 *
 * HTML dává `MarkdownRenderer` v profilu `Email` — vstup je už escapovaný
 * a odkazy omezené; tady se jen doplní atribut `style` podle tagu. Barvy
 * a velikosti odpovídají světlému vzhledu aplikace
 * (`frontend/src/styles/variables.css`), písmo je systémové — pošta si
 * písma aplikace nenačte.
 *
 * Styl, který prvek už má (zarovnání buňky tabulky z rendereru), zůstává
 * a píše se za doplněný — při shodě vlastnosti vyhrává.
 */
final class MarkdownEmailHtml
{
    private const TEXT      = '#0f172a';
    private const SECONDARY = '#5b6878';
    private const RULE      = '#cbd5e1';
    private const HEAD_BG   = '#f6f8fa';
    private const LINK      = '#005089';

    private const FONT = "-apple-system, 'Segoe UI', Roboto, Arial, sans-serif";

    private const HEADING_LARGE = 'margin: 16px 0 8px; font-size: 18px; line-height: 1.3; font-weight: 600';
    private const HEADING_SMALL = 'margin: 16px 0 8px; font-size: 16px; line-height: 1.4; font-weight: 600';

    /** @var array<string, string> tag → styl */
    private const STYLES = [
        'p'          => 'margin: 0 0 12px',
        'h1'         => self::HEADING_LARGE,
        'h2'         => self::HEADING_LARGE,
        'h3'         => self::HEADING_SMALL,
        'h4'         => self::HEADING_SMALL,
        'h5'         => self::HEADING_SMALL,
        'h6'         => self::HEADING_SMALL,
        'ul'         => 'margin: 0 0 12px; padding-left: 24px',
        'ol'         => 'margin: 0 0 12px; padding-left: 24px',
        'li'         => 'margin: 0 0 4px',
        'blockquote' => 'margin: 0 0 12px; padding-left: 12px; border-left: 3px solid ' . self::RULE
            . '; color: ' . self::SECONDARY,
        'table'      => 'margin: 0 0 12px; border-collapse: collapse',
        'th'         => 'padding: 6px 10px; border: 1px solid ' . self::RULE . '; background-color: ' . self::HEAD_BG
            . '; font-weight: 600; text-align: left; vertical-align: top',
        'td'         => 'padding: 6px 10px; border: 1px solid ' . self::RULE . '; vertical-align: top',
        'a'          => 'color: ' . self::LINK . '; text-decoration: underline',
        'hr'         => 'margin: 16px 0; border: 0; border-top: 1px solid ' . self::RULE,
    ];

    private const WRAPPER_STYLE = 'font-family: ' . self::FONT . '; font-size: 14px; line-height: 1.5; color: '
        . self::TEXT;

    public static function document(string $markdown): string
    {
        $html = (new MarkdownRenderer())->toHtml($markdown, MarkdownProfile::Email);

        $document = \Dom\HTMLDocument::createFromString(
            '<!doctype html><html><head><meta charset="utf-8"></head><body><div>' . $html . '</div></body></html>',
            LIBXML_NOERROR,
        );

        $wrapper = $document->body?->firstElementChild;
        if ($wrapper !== null) {
            $wrapper->setAttribute('style', self::WRAPPER_STYLE);
            foreach ($wrapper->getElementsByTagName('*') as $element) {
                $style = self::STYLES[strtolower($element->localName)] ?? null;
                if ($style === null) {
                    continue;
                }
                $own = trim((string) $element->getAttribute('style'), " \t\n;");
                $element->setAttribute('style', $own === '' ? $style : $style . '; ' . $own);
            }
        }

        return $document->saveHtml() . "\n";
    }
}
