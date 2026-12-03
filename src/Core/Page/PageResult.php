<?php

declare(strict_types=1);

namespace Shipard\Core\Page;

/**
 * Stránka modulu, jak ji složila třída stránky (#194 D2): hlavička, akce
 * stránky, hlášky a karty. Tvar hlídá {@see PageContract} před odesláním —
 * objekt sám nic nekontroluje.
 *
 * ```json
 * {"title": "Převod dat", "subtitle": "Zdroj: Starý systém",
 *  "badges": [{"label": "Běží", "style": "info"}],
 *  "actions": [{"id": "…", "kind": "record_action", "label": "…", "target": {…}}],
 *  "notices": [{"type": "notice", "tone": "warning", "text": "…"}],
 *  "cards": [{…}],
 *  "refreshSeconds": 5}
 * ```
 */
final readonly class PageResult
{
    /**
     * @param list<array<string, mixed>> $badges štítky `{label, style}`
     * @param list<array<string, mixed>> $actions akce stránky — první je hlavní (tlačítko), ostatní jdou do menu
     * @param list<array<string, mixed>> $notices bloky `notice` (`{type: "notice", tone, text}`)
     * @param list<PageCard> $cards
     * @param ?int $refreshSeconds stránka se má sama načíst znovu po N sekundách (běžící úloha);
     *        `null` = bez obnovy
     */
    public function __construct(
        public string $title,
        public ?string $subtitle = null,
        public array $badges = [],
        public array $actions = [],
        public array $notices = [],
        public array $cards = [],
        public ?int $refreshSeconds = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'title'          => $this->title,
            'subtitle'       => $this->subtitle,
            'badges'         => $this->badges,
            'actions'        => $this->actions,
            'notices'        => $this->notices,
            'cards'          => array_map(
                static fn (mixed $card): mixed => $card instanceof PageCard ? $card->toArray() : $card,
                $this->cards,
            ),
            'refreshSeconds' => $this->refreshSeconds,
        ];
    }
}
