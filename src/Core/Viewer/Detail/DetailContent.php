<?php

declare(strict_types=1);

namespace Shipard\Core\Viewer\Detail;

use Shipard\Core\Viewer\ChoiceCell;

/**
 * Typy obsahu detailu záznamu (#137 D30) — jediný seznam, který hlídají
 * unit `DetailContractTest` (žádný zdroj neposílá `html`) a integrační
 * `ViewerDetailContractTest` (obsah každého tabu prvního záznamu je jen
 * ze známých typů). Backend HTML se vzhledem neposílá: hláška je `notice`,
 * štítky `badges`, prázdný stav `empty`, prostý text `text`, nápověda
 * `hint` (#150 D84), strojový výpis `code`, formátovaný text `markdown`
 * (#192 D9 — posílá se zdroj v Markdownu, kreslí ho frontend), strom jen
 * pro čtení `tree` (#194 D6 — skládá ho `TreeContent`), řada tlačítek
 * `actions` (#197 U21 — skládá ho `ActionsContent`); jediné HTML
 * v kontraktu je `untrusted-html` (tělo e-mailu v sandboxu). Časová osa
 * úkolu `task-timeline` (#199 U7) je vázaná na viewer Úkolů. Tvar
 * jednotlivých typů: docs/frontend.md → Formát detail panelu.
 */
final class DetailContent
{
    public const TYPES = [
        'properties', 'table', 'heading', 'composite',
        'notice', 'badges', 'empty', 'text', 'code', 'hint', 'markdown', 'tree', 'actions',
        'untrusted-html', 'attachment-grid', 'attachments',
        'failure', 'proposal', 'document', 'task-timeline',
    ];

    /**
     * Jednoduché bloky, které kreslí sdílená komponenta frontendu
     * (`components/content/ContentBlock.svelte`, #150 D83) — smí je nést
     * detail, prvek formuláře `content` (`FormElement`) i stránka modulu
     * (#194). Ostatní typy jsou vázané na viewer (přílohy, návrh, doklad,
     * tělo e-mailu) a jinam nepatří.
     */
    public const SHARED_TYPES = [
        'properties', 'table', 'heading', 'composite',
        'notice', 'badges', 'empty', 'text', 'code', 'hint', 'markdown', 'tree', 'actions',
    ];

    /**
     * Typy všech bloků obsahu včetně vnořených (`composite.blocks`) v pořadí
     * výskytu; blok bez typu dá prázdný řetězec, ať ho kontrakt nahlásí.
     *
     * @param array<string, mixed> $content
     * @return list<string>
     */
    public static function types(array $content): array
    {
        $type = $content['type'] ?? null;
        $types = [is_string($type) ? $type : ''];
        if ($type === 'composite') {
            foreach ($content['blocks'] ?? [] as $block) {
                if (is_array($block)) {
                    $types = [...$types, ...self::types($block)];
                }
            }
        }
        return $types;
    }

    /**
     * Co na tvaru bloků obsahu (včetně vnořených `composite.blocks`)
     * neodpovídá kontraktu — prázdný seznam = v pořádku. Dnes hlídá blok
     * `code` ({@see CodeContent::problems()}: `copy` je boolean) a výběry
     * v buňkách bloku `table` ({@see ChoiceCell::tableProblems()}); tvary
     * `tree` a `actions` hlídají jejich pomocníci při skládání.
     *
     * @param array<mixed> $content
     * @return list<string>
     */
    public static function blockProblems(array $content): array
    {
        $type = $content['type'] ?? null;
        $problems = match ($type) {
            CodeContent::TYPE => CodeContent::problems($content),
            // Buňka tabulky je skalár, nebo výběr (#225 D9).
            'table' => ChoiceCell::tableProblems($content),
            default => [],
        };
        if ($type === 'composite') {
            foreach ($content['blocks'] ?? [] as $block) {
                if (is_array($block)) {
                    $problems = [...$problems, ...self::blockProblems($block)];
                }
            }
        }
        return $problems;
    }

    /**
     * Typy bloků obsahu (včetně vnořených), které nejsou sdílené — prázdný
     * seznam = obsah smí nést rozšíření detailu, formulář i stránka modulu.
     *
     * @param array<string, mixed> $content
     * @return list<string>
     */
    public static function unsharedTypes(array $content): array
    {
        return array_values(array_filter(
            self::types($content),
            static fn (string $type): bool => !in_array($type, self::SHARED_TYPES, true),
        ));
    }
}
