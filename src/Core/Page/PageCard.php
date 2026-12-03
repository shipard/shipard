<?php

declare(strict_types=1);

namespace Shipard\Core\Page;

/**
 * Karta stránky modulu (#194 D2): hlavička (název, podtitul, štítky, hlavní
 * akce, menu) a tělo — položky a obsah. Tělo přijde buď rovnou (`body`),
 * nebo líně (`lazy`, D3): frontend si ho vyžádá zvláštním voláním
 * (`ContentPage::cardBody()`), až uživatel kartu rozbalí.
 *
 * ```json
 * {"id": "chart", "title": "Účetní rozvrh", "subtitle": "3 oblasti",
 *  "badges": [{"label": "Hotovo", "style": "success"}],
 *  "tone": "success", "muted": false, "open": false,
 *  "action": {…}, "actions": [{…}],
 *  "lazy": false, "items": [{…}], "content": null}
 * ```
 *
 * Karta s `lazy: true` klíče `items` a `content` nenese.
 */
final readonly class PageCard
{
    public const string TONE_NEUTRAL = 'neutral';
    public const string TONE_INFO    = 'info';
    public const string TONE_SUCCESS = 'success';
    public const string TONE_WARNING = 'warning';
    public const string TONE_DANGER  = 'danger';

    /** Tón karty = barva jejího rámečku. */
    public const array TONES = [
        self::TONE_NEUTRAL, self::TONE_INFO, self::TONE_SUCCESS, self::TONE_WARNING, self::TONE_DANGER,
    ];

    /**
     * @param string $id id karty v rámci stránky — jde do adresy líného těla
     *        ({@see PageContract::CARD_ID_PATTERN})
     * @param list<array<string, mixed>> $badges štítky `{label, style}`
     * @param bool $muted tlumený vzhled — krok, na který ještě nedošlo
     * @param bool $open výchozí rozbalení; co uživatel rozbalil nebo sbalil, si drží frontend
     * @param ?array<string, mixed> $action hlavní akce karty (tlačítko v hlavičce)
     * @param list<array<string, mixed>> $actions další akce karty (menu)
     * @param ?PageCardBody $body tělo karty; `null` bez `lazy` = prázdné tělo
     * @param bool $lazy tělo se načte až po rozbalení — s `body` se vylučuje
     */
    public function __construct(
        public string $id,
        public string $title,
        public ?string $subtitle = null,
        public array $badges = [],
        public string $tone = self::TONE_NEUTRAL,
        public bool $muted = false,
        public bool $open = false,
        public ?array $action = null,
        public array $actions = [],
        public ?PageCardBody $body = null,
        public bool $lazy = false,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $card = [
            'id'       => $this->id,
            'title'    => $this->title,
            'subtitle' => $this->subtitle,
            'badges'   => $this->badges,
            'tone'     => $this->tone,
            'muted'    => $this->muted,
            'open'     => $this->open,
            'action'   => $this->action,
            'actions'  => $this->actions,
            'lazy'     => $this->lazy,
        ];
        if ($this->lazy && $this->body === null) {
            return $card;
        }
        return $card + ($this->body ?? new PageCardBody())->toArray();
    }
}
