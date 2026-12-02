<?php

declare(strict_types=1);

namespace Shipard\Core\Markdown;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\RegexHelper;
use League\CommonMark\Util\Xml;

/**
 * Markdown → HTML na serveru (#192 D6) — jediný renderer jádra, cíl říká
 * profil (`MarkdownProfile`).
 *
 * Výstup se vkládá bez dalšího escapování (stránka tisku přes `|raw`,
 * HTML část e-mailu), proto musí být bezpečný sám o sobě:
 *  - HTML ve vstupu se escapuje, nikdy nepropouští (`html_input: escape`);
 *  - obrázek se nahradí svým popiskem — render služba nesmí na síť, pošta
 *    by ho načítala z cizího serveru a `data:` adresu by propustila i volba
 *    `allow_unsafe_links`;
 *  - odkaz podle profilu: tisk vypíše text s adresou v závorce, e-mail
 *    `<a href>` jen pro `http(s)` a `mailto` — jiná adresa (`javascript:`,
 *    `file:`, relativní) se nevypíše a zůstane jen text.
 *
 * Rozsah (D1b, D8): CommonMark, přeškrtnutí, automatické odkazy a tabulky
 * GFM. Jeden konec řádku v odstavci je nový řádek (`<br />`, D4) — stejně
 * ho kreslí editor. Zarovnání sloupce tabulky jde do buňky jako styl
 * `text-align`, ne atribut `align`: pravidlo `text-align` ve stylech tisku
 * by atribut přebilo.
 */
final class MarkdownRenderer
{
    /** @var array<string, MarkdownConverter> převodník podle profilu */
    private array $converters = [];

    public function toHtml(string $markdown, MarkdownProfile $profile): string
    {
        return trim($this->converter($profile)->convert($markdown)->getContent());
    }

    private function converter(MarkdownProfile $profile): MarkdownConverter
    {
        if (!isset($this->converters[$profile->value])) {
            $environment = new Environment([
                'html_input'         => 'escape',
                'allow_unsafe_links' => false,
                'max_nesting_level'  => 20,
                'renderer'           => ['soft_break' => "<br />\n"],
                'table'              => ['alignment_attributes' => [
                    'left'   => ['style' => 'text-align: left'],
                    'center' => ['style' => 'text-align: center'],
                    'right'  => ['style' => 'text-align: right'],
                ]],
            ]);
            $environment->addExtension(new CommonMarkCoreExtension());
            $environment->addExtension(new AutolinkExtension());
            $environment->addExtension(new StrikethroughExtension());
            $environment->addExtension(new TableExtension());
            $environment->addRenderer(Link::class, match ($profile) {
                MarkdownProfile::Print => self::linkAsText(),
                MarkdownProfile::Email => self::linkAsAnchor(),
            }, 10);
            $environment->addRenderer(Image::class, self::imageAsText(), 10);

            $this->converters[$profile->value] = new MarkdownConverter($environment);
        }
        return $this->converters[$profile->value];
    }

    /** „text (adresa)“; adresa shodná s textem nebo nebezpečná se neopakuje. */
    private static function linkAsText(): NodeRendererInterface
    {
        return new class implements NodeRendererInterface {
            public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
            {
                Link::assertInstanceOf($node);

                $text = $childRenderer->renderNodes($node->children());
                $url  = $node->getUrl();
                $shown = preg_replace('/^mailto:/i', '', $url);
                if ($url === '' || RegexHelper::isLinkPotentiallyUnsafe($url)
                    || Xml::escape((string) $shown) === $text || Xml::escape($url) === $text
                ) {
                    return $text;
                }
                return $text . ' (' . Xml::escape((string) $shown) . ')';
            }
        };
    }

    /** `<a href>` jen pro `http(s)` a `mailto`; jinak zůstane text odkazu. */
    private static function linkAsAnchor(): NodeRendererInterface
    {
        return new class implements NodeRendererInterface {
            public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
            {
                Link::assertInstanceOf($node);

                $text = $childRenderer->renderNodes($node->children());
                $url  = $node->getUrl();
                if (preg_match('/^(https?:|mailto:)/i', $url) !== 1) {
                    return $text;
                }
                return '<a href="' . Xml::escape($url) . '">' . $text . '</a>';
            }
        };
    }

    private static function imageAsText(): NodeRendererInterface
    {
        return new class implements NodeRendererInterface {
            public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
            {
                Image::assertInstanceOf($node);

                return $childRenderer->renderNodes($node->children());
            }
        };
    }
}
