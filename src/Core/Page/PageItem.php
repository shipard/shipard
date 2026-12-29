<?php

declare(strict_types=1);

namespace Shipard\Core\Page;

/**
 * Položka karty stránky modulu (#194 D2) — řádek s názvem (odkazem,
 * nese-li `link`), štítky, doplňkovým textem, akcemi a obsahem pod ním.
 *
 * ```json
 * {"id": "accounts", "title": "Účty",
 *  "link": {"id": "open", "kind": "open_viewer", "target": {"viewerId": "…"}},
 *  "meta": "128 položek, 3 k rozhodnutí",
 *  "badges": [{"label": "K rozhodnutí", "style": "warning"}],
 *  "action": {…}, "secondary": {…}, "actions": [{…}],
 *  "content": {"type": "notice", "tone": "warning", "text": "…"}}
 * ```
 */
final readonly class PageItem
{
    /**
     * @param string $id id položky v rámci těla karty
     * @param ?array<string, mixed> $link akce navigace (`open_viewer` / `open_detail` / `open_page`),
     *        kterou spustí klik na název; popisek nemá, odkazem je název
     * @param ?string $meta doplňkový text za názvem (počty, datum)
     * @param list<array<string, mixed>> $badges štítky `{label, style}`
     * @param ?array<string, mixed> $action hlavní akce položky (tlačítko)
     * @param list<array<string, mixed>> $actions další akce položky (menu)
     * @param ?array<string, mixed> $content blok obsahu pod řádkem
     * @param ?array<string, mixed> $secondary vedlejší akce položky — druhé
     *        viditelné tlačítko vedle hlavního (#225 D11); jen s hlavní akcí
     */
    public function __construct(
        public string $id,
        public string $title,
        public ?array $link = null,
        public ?string $meta = null,
        public array $badges = [],
        public ?array $action = null,
        public array $actions = [],
        public ?array $content = null,
        public ?array $secondary = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'      => $this->id,
            'title'   => $this->title,
            'link'    => $this->link,
            'meta'    => $this->meta,
            'badges'  => $this->badges,
            'action'  => $this->action,
            'secondary' => $this->secondary,
            'actions' => $this->actions,
            'content' => $this->content,
        ];
    }
}
