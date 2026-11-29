<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Help;

use Shipard\Core\DevUpdate\Upstream;

/**
 * Odkazy na stránky nápovědy na GitHubu (#178 U6). Aplikace čtečku nápovědy
 * nemá — člověk ji čte v repozitáři, větev `stable`. Adresa stránky se
 * skládá jen tady.
 *
 * Stránky modulu = stránky, které ho nesou v hlavičce `modules:`
 * ({@see HelpPage::$modules}); stránka Doplňky je ukazuje u doplňku vždy,
 * ať je zapnutý, nebo ne — návod na zapnutí je právě na nich.
 */
final class HelpLinks
{
    public function __construct(private readonly HelpLibrary $library)
    {
    }

    /** Adresa stránky `help/<cesta>` na GitHubu. */
    public static function url(string $path): string
    {
        $segments = array_map(rawurlencode(...), explode('/', ltrim($path, '/')));
        return Upstream::BLOB_URL . Upstream::BRANCH . '/help/' . implode('/', $segments);
    }

    /**
     * Stránky nápovědy modulu, seřazené podle cesty.
     *
     * @return list<array{title: string, url: string}>
     */
    public function forModule(string $moduleId): array
    {
        $links = [];
        foreach ($this->library->pages() as $page) {
            if (in_array($moduleId, $page->modules, true)) {
                $links[] = ['title' => $page->title, 'url' => self::url($page->path)];
            }
        }
        return $links;
    }
}
