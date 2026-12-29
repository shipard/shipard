<?php

declare(strict_types=1);

namespace Shipard\Core\Page;

use Shipard\Core\Viewer\Detail\DetailContent;

/**
 * Kontrola kontraktu stránky modulu před odesláním (#194 D2, D4): obsah jen
 * ze sdílených typů (`DetailContent::SHARED_TYPES`, i ve vnořeném
 * `composite` — jako u `detailExtensions`), akce jen z {@see ACTION_KINDS}
 * s cílem, který jejich druh potřebuje, štítky `{label, style}`, hlášky jako
 * bloky `notice`, jedinečná id karet a položek.
 *
 * Porušení je `UnexpectedValueException` s cestou k místu
 * (`cards[1].items[0].content`) — chyba třídy stránky, kterou endpoint
 * zaloguje a nahradí chybovou hláškou (D5). Kontrola nic neopravuje ani
 * nezahazuje: vrací, co stránka složila, nebo nic.
 */
final class PageContract
{
    /**
     * Druhy akcí stránky → klíče cíle (`target`), které druh potřebuje;
     * hodnota `int` = celé číslo, `string` = neprázdný text.
     */
    public const array ACTION_KINDS = [
        'record_action' => ['table' => 'string', 'recordId' => 'int'],
        'open_viewer'   => ['viewerId' => 'string'],
        'open_detail'   => ['viewerId' => 'string', 'recordId' => 'int'],
        'open_page'     => ['pageId' => 'string'],
    ];

    /** Akce navigace — jen ty smí nést odkaz položky (`PageItem::$link`). */
    public const array NAVIGATION_KINDS = ['open_viewer', 'open_detail', 'open_page'];

    /** Tóny hlášky stránky (blok `notice`). */
    public const array NOTICE_TONES = ['info', 'success', 'warning', 'danger'];

    /** Id karty — jde do adresy líného těla (`/_ui/pages/{stránka}/cards/{karta}`). */
    public const string CARD_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,79}\z/';

    private function __construct()
    {
    }

    /**
     * @return array<string, mixed> stránka ve tvaru `PageResult::toArray()`
     * @throws \UnexpectedValueException stránka porušuje kontrakt
     */
    public static function result(PageResult $result): array
    {
        self::text($result->title, 'title');
        self::badges($result->badges, 'badges');
        self::actions($result->actions, 'actions');
        self::notices($result->notices);

        if (!array_is_list($result->cards)) {
            throw new \UnexpectedValueException('cards must be a list');
        }
        $seen = [];
        foreach ($result->cards as $idx => $card) {
            $where = "cards[{$idx}]";
            if (!$card instanceof PageCard) {
                throw new \UnexpectedValueException("{$where} must be a PageCard");
            }
            self::card($card, $where);
            if (isset($seen[$card->id])) {
                throw new \UnexpectedValueException("{$where}.id '{$card->id}' is used twice");
            }
            $seen[$card->id] = true;
        }

        if ($result->refreshSeconds !== null && $result->refreshSeconds < 1) {
            throw new \UnexpectedValueException('refreshSeconds must be a positive number of seconds');
        }

        return $result->toArray();
    }

    /**
     * @return array<string, mixed> tělo karty ve tvaru `PageCardBody::toArray()`
     * @throws \UnexpectedValueException tělo porušuje kontrakt
     */
    public static function cardBody(PageCardBody $body): array
    {
        self::body($body, 'body');
        return $body->toArray();
    }

    private static function card(PageCard $card, string $where): void
    {
        if (preg_match(self::CARD_ID_PATTERN, $card->id) !== 1) {
            throw new \UnexpectedValueException("{$where}.id must match [A-Za-z0-9][A-Za-z0-9._-]*, at most 80 characters");
        }
        self::text($card->title, "{$where}.title");
        self::badges($card->badges, "{$where}.badges");
        if (!in_array($card->tone, PageCard::TONES, true)) {
            throw new \UnexpectedValueException(
                "{$where}.tone '{$card->tone}' is not a card tone (allowed: " . implode(', ', PageCard::TONES) . ')',
            );
        }
        if ($card->action !== null) {
            self::action($card->action, "{$where}.action");
        }
        self::actions($card->actions, "{$where}.actions");

        if ($card->lazy && $card->body !== null) {
            throw new \UnexpectedValueException("{$where} is lazy and carries a body — it must be one or the other");
        }
        if ($card->body !== null) {
            self::body($card->body, $where);
        }
    }

    private static function body(PageCardBody $body, string $where): void
    {
        if (!array_is_list($body->items)) {
            throw new \UnexpectedValueException("{$where}.items must be a list");
        }
        $seen = [];
        foreach ($body->items as $idx => $item) {
            $itemWhere = "{$where}.items[{$idx}]";
            if (!$item instanceof PageItem) {
                throw new \UnexpectedValueException("{$itemWhere} must be a PageItem");
            }
            self::text($item->id, "{$itemWhere}.id");
            if (isset($seen[$item->id])) {
                throw new \UnexpectedValueException("{$itemWhere}.id '{$item->id}' is used twice");
            }
            $seen[$item->id] = true;

            self::text($item->title, "{$itemWhere}.title");
            self::badges($item->badges, "{$itemWhere}.badges");
            if ($item->link !== null) {
                self::action($item->link, "{$itemWhere}.link", self::NAVIGATION_KINDS, labelled: false);
            }
            if ($item->action !== null) {
                self::action($item->action, "{$itemWhere}.action");
            }
            if ($item->secondary !== null) {
                if ($item->action === null) {
                    throw new \UnexpectedValueException("{$itemWhere}.secondary needs the main action of the item");
                }
                self::action($item->secondary, "{$itemWhere}.secondary");
            }
            self::actions($item->actions, "{$itemWhere}.actions");
            if ($item->content !== null) {
                self::content($item->content, "{$itemWhere}.content");
            }
        }

        if ($body->content !== null) {
            self::content($body->content, "{$where}.content");
        }
    }

    private static function text(string $value, string $where): void
    {
        if (trim($value) === '') {
            throw new \UnexpectedValueException("{$where} must be a non-empty string");
        }
    }

    /** @param array<mixed> $content */
    private static function content(array $content, string $where): void
    {
        $unshared = DetailContent::unsharedTypes($content);
        if ($unshared !== []) {
            throw new \UnexpectedValueException(
                "{$where} uses type '{$unshared[0]}' (allowed: " . implode(', ', DetailContent::SHARED_TYPES) . ')',
            );
        }
        $problems = DetailContent::blockProblems($content);
        if ($problems !== []) {
            throw new \UnexpectedValueException("{$where}: {$problems[0]}");
        }
    }

    /** @param array<mixed> $badges */
    private static function badges(array $badges, string $where): void
    {
        if (!array_is_list($badges)) {
            throw new \UnexpectedValueException("{$where} must be a list");
        }
        foreach ($badges as $idx => $badge) {
            if (!is_array($badge)) {
                throw new \UnexpectedValueException("{$where}[{$idx}] must be an array");
            }
            foreach (['label', 'style'] as $key) {
                if (!is_string($badge[$key] ?? null) || $badge[$key] === '') {
                    throw new \UnexpectedValueException("{$where}[{$idx}].{$key} must be a non-empty string");
                }
            }
        }
    }

    /** @param array<mixed> $notices */
    private static function notices(array $notices): void
    {
        if (!array_is_list($notices)) {
            throw new \UnexpectedValueException('notices must be a list');
        }
        foreach ($notices as $idx => $notice) {
            $where = "notices[{$idx}]";
            if (!is_array($notice) || ($notice['type'] ?? null) !== 'notice') {
                throw new \UnexpectedValueException("{$where} must be a notice block");
            }
            if (!is_string($notice['text'] ?? null) || trim($notice['text']) === '') {
                throw new \UnexpectedValueException("{$where}.text must be a non-empty string");
            }
            if (array_key_exists('tone', $notice) && !in_array($notice['tone'], self::NOTICE_TONES, true)) {
                throw new \UnexpectedValueException(
                    "{$where}.tone is not a notice tone (allowed: " . implode(', ', self::NOTICE_TONES) . ')',
                );
            }
        }
    }

    /** @param array<mixed> $actions */
    private static function actions(array $actions, string $where): void
    {
        if (!array_is_list($actions)) {
            throw new \UnexpectedValueException("{$where} must be a list");
        }
        $seen = [];
        foreach ($actions as $idx => $action) {
            if (!is_array($action)) {
                throw new \UnexpectedValueException("{$where}[{$idx}] must be an array");
            }
            self::action($action, "{$where}[{$idx}]");
            if (isset($seen[$action['id']])) {
                throw new \UnexpectedValueException("{$where}[{$idx}].id '{$action['id']}' is used twice");
            }
            $seen[$action['id']] = true;
        }
    }

    /**
     * @param array<mixed> $action
     * @param ?list<string> $kinds povolené druhy, výchozí všechny z {@see ACTION_KINDS}
     * @param bool $labelled akce je tlačítko nebo položka menu a potřebuje popisek
     */
    private static function action(array $action, string $where, ?array $kinds = null, bool $labelled = true): void
    {
        $kinds ??= array_keys(self::ACTION_KINDS);

        if (!is_string($action['id'] ?? null) || $action['id'] === '') {
            throw new \UnexpectedValueException("{$where}.id must be a non-empty string");
        }
        $kind = $action['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, $kinds, true)) {
            throw new \UnexpectedValueException(
                "{$where}.kind '" . (is_string($kind) ? $kind : '') . "' is not allowed here (allowed: " . implode(', ', $kinds) . ')',
            );
        }
        if ($labelled && (!is_string($action['label'] ?? null) || trim($action['label']) === '')) {
            throw new \UnexpectedValueException("{$where}.label must be a non-empty string");
        }

        $target = $action['target'] ?? null;
        if (!is_array($target)) {
            throw new \UnexpectedValueException("{$where}.target must be an object");
        }
        foreach (self::ACTION_KINDS[$kind] as $key => $type) {
            $value = $target[$key] ?? null;
            $valid = $type === 'int' ? is_int($value) : (is_string($value) && $value !== '');
            if (!$valid) {
                throw new \UnexpectedValueException(
                    "{$where}.target.{$key} must be " . ($type === 'int' ? 'an integer' : 'a non-empty string'),
                );
            }
        }
    }
}
