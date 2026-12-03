<?php

declare(strict_types=1);

namespace Shipard\Core\Page;

/**
 * Tělo karty stránky modulu (#194 D2, D3): položky a pod nimi obsah ze
 * sdílených typů (`DetailContent::SHARED_TYPES`). Nese ho karta rovnou,
 * nebo ho vrací `ContentPage::cardBody()` pro kartu načítanou líně.
 *
 * ```json
 * {"items": [{…}], "content": {"type": "table", …}}
 * ```
 */
final readonly class PageCardBody
{
    /**
     * @param list<PageItem> $items
     * @param ?array<string, mixed> $content blok obsahu pod položkami
     */
    public function __construct(
        public array $items = [],
        public ?array $content = null,
    ) {
    }

    /** @return array{items: list<mixed>, content: ?array<string, mixed>} */
    public function toArray(): array
    {
        return [
            'items'   => array_map(
                static fn (mixed $item): mixed => $item instanceof PageItem ? $item->toArray() : $item,
                $this->items,
            ),
            'content' => $this->content,
        ];
    }
}
