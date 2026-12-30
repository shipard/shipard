<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Page;

use Shipard\Core\Feed\FeedTexts;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Overview\AreaAdvice;
use Shipard\Module\Imports\Core\Ui\AreaTelling;

/**
 * Akce stránky Převod dat (#185 D96–D98): stránka žádnou akci neprovádí —
 * vybírá z akcí záznamu zdroje převodu a oblasti (`recordActions`, které
 * jí dal kontext stránky) a z navigace. Tady je jediné místo, kde se rada
 * pro oblast ({@see AreaAdvice}) mění na tlačítko.
 */
final class PageActions
{
    public const string FETCH = 'imports.core.fetchSnapshot';
    /** Průvodce „Co chci převést“ (#225 D1) — nahradil Úvodní nastavení. */
    public const string SCOPE = 'imports.core.scope';
    public const string CONVERT_ALL = 'imports.core.convertAll';
    /** Začít od začátku (#196 D146) — jen akce zdroje, žádná rada pro oblast na ni nevede. */
    public const string START_OVER = 'imports.core.startOver';
    /** Odkaz na konflikty oblasti ({@see AreaTelling::conflictEntriesAction()}) — jediný konflikt stránka otevírá rovnou. */
    public const string CONFLICT_ENTRIES = 'conflictEntries';

    /** @param list<array<string, mixed>> $sourceActions akce záznamu zdroje převodu dostupné uživateli */
    public function __construct(
        private readonly array $sourceActions,
        private readonly AreaTelling $telling,
        private readonly FeedTexts $texts,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $actions
     * @return array<string, mixed>|null akce s daným id; nedostupná v seznamu není
     */
    public static function find(array $actions, string $id): ?array
    {
        foreach ($actions as $action) {
            if (($action['id'] ?? null) === $id) {
                return $action;
            }
        }
        return null;
    }

    /**
     * Akce jako hlavní tlačítko; nevratná akce si svou variantu drží.
     *
     * @param array<string, mixed>|null $action
     * @return array<string, mixed>|null
     */
    public static function primary(?array $action): ?array
    {
        if ($action === null) {
            return null;
        }
        return ['variant' => ($action['variant'] ?? null) === 'danger' ? 'danger' : 'primary'] + $action;
    }

    /** @return array<string, mixed>|null akce záznamu zdroje převodu jako hlavní tlačítko */
    public function source(string $id): ?array
    {
        return self::primary(self::find($this->sourceActions, $id));
    }

    /**
     * @param array<string, mixed>|null $main akce, která je už hlavním tlačítkem
     * @return list<array<string, mixed>> ostatní akce záznamu zdroje převodu
     */
    public function sourceMenu(?array $main): array
    {
        $menu = [];
        foreach ($this->sourceActions as $action) {
            if (($action['id'] ?? null) !== ($main['id'] ?? null)) {
                $menu[] = self::plain($action);
            }
        }
        return $menu;
    }

    /**
     * Akce jako položka menu — hlavní variantu nenese, nevratná zůstává nevratnou.
     *
     * @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    public static function plain(array $action): array
    {
        return ['variant' => ($action['variant'] ?? null) === 'danger' ? 'danger' : 'secondary'] + $action;
    }

    /** @return array<string, mixed>|null odkaz do detailu oblasti; oblast bez řádku evidence ho nemá */
    public function openArea(AreaStatus $area): ?array
    {
        if (!isset($area->row['id'])) {
            return null;
        }
        return [
            'id'      => 'openArea',
            'label'   => $this->texts->t('action.openArea', 'Open the area'),
            'kind'    => 'open_viewer',
            'variant' => 'secondary',
            'target'  => ['viewerId' => AreaTelling::AREAS_VIEWER, 'recordId' => (int) $area->row['id']],
        ];
    }

    /**
     * Akce, která provede radu pro oblast: akce záznamu zdroje nebo oblasti,
     * u rozhodování položky mapy, které čekají (D91), u položek bez cíle
     * (#195 D152) ty s filtrem „Cíl neexistuje“, u konfliktů (#225 D12)
     * ty na záložce Konflikty, u nálezů, které nejdou převést (D19), plán
     * převodu oblasti. Oblast `settings` se
     * rozhoduje v Nastavení — rada vede do detailu oblasti. Nálezy oblasti
     * záznamů (D119) ukáže agenda Doklady převodu.
     *
     * @param list<array<string, mixed>> $areaActions akce záznamu oblasti dostupné uživateli
     * @return array<string, mixed>|null `null` = radit není co, nebo akce uživateli dostupná není
     */
    public function forAdvice(?AreaAdvice $advice, AreaStatus $area, array $areaActions): ?array
    {
        if ($advice === null) {
            return null;
        }
        $id = $advice->action();
        return self::primary(match (true) {
            $advice === AreaAdvice::ResolveRecords => $this->telling->recordFindingsAction($area) ?? $this->openArea($area),
            $advice === AreaAdvice::TargetMissing => $this->telling->targetMissingEntriesAction($area) ?? $this->openArea($area),
            $advice === AreaAdvice::ResolveConflicts => $this->resolveConflicts($area) ?? $this->openArea($area),
            $advice === AreaAdvice::ShowFindings => $this->showFindings($area) ?? $this->openArea($area),
            // Položky bez návrhu (#225 D11): záložka „K výběru“.
            $advice === AreaAdvice::Choose => $this->telling->chooseTargetsAction($area) ?? $this->openArea($area),
            $id === null => $this->telling->decideEntriesAction($area) ?? $this->openArea($area),
            $advice->onSource() => self::find($this->sourceActions, $id),
            default => self::find($areaActions, $id),
        });
    }

    /**
     * Vedlejší tlačítko oblasti:
     *
     * | Hlavní rada | Vedlejší tlačítko |
     * |---|---|
     * | Převést a položky mapy mají konflikt kódu (#225 D19) | Vyřešit konflikt (N) — Převést ho nezmění; Ukázat rozdíly zůstává v menu |
     * | Převést změny (D16) | Ukázat rozdíly |
     * | Vyřešit konflikt a oblast má i jiný nález (D19) | Ukázat, co nejde převést (N) |
     * | Ukázat, co nejde převést, a položky mají konflikt kódu (D19) | Vyřešit konflikt (N) |
     * | rozhodovat položky, na které převod nečeká (D11) | Převést, nebo „Hotovo i bez nich“ |
     *
     * @param list<array<string, mixed>> $areaActions akce záznamu oblasti dostupné uživateli
     * @return array<string, mixed>|null
     */
    public function besides(?AreaAdvice $advice, AreaStatus $area, array $areaActions): ?array
    {
        if ($advice === AreaAdvice::Convert && !$area->locked && $area->conflicts() > 0) {
            $conflicts = $this->resolveConflicts($area);
            if ($conflicts !== null) {
                return self::plain($conflicts);
            }
        }
        // Vedle „Převést změny“ jde rozdíly nejdřív ukázat (#225 D16).
        if ($advice === AreaAdvice::Convert && AreaChanges::applies($area)) {
            return $this->showChanges($area);
        }
        if ($advice === AreaAdvice::ResolveConflicts && $area->stuckFindings() > 0) {
            return $this->showFindings($area);
        }
        // Výchozí data nejdou doplnit a vlastní záznamy mají konflikt: oblast stojí na obojím.
        if ($advice === AreaAdvice::ShowFindings && $area->conflicts() > 0) {
            $conflicts = $this->resolveConflicts($area);
            return $conflicts === null ? null : self::plain($conflicts);
        }
        $besides = $advice?->besides($area->state);
        $action = $besides === null ? null : self::find($areaActions, (string) $besides->action());
        if ($action === null) {
            return null;
        }
        return self::plain($besides === AreaAdvice::Lock
            ? ['label' => $this->texts->t('action.lockWithout', 'Done even without them')] + $action
            : $action);
    }

    /**
     * **Vyřešit konflikt (N)** (#225 D12, D19): položky mapy oblasti na
     * záložce Konflikty — hlavní tlačítko oblasti, která na konfliktu
     * stojí, vedlejší vedle Převést. Jediný konflikt otevírá stránka rovnou
     * jeho akcí ({@see \Shipard\Module\Imports\Core\Ui\ConversionPage}).
     *
     * @return array<string, mixed>|null
     */
    public function resolveConflicts(AreaStatus $area): ?array
    {
        $action = $this->telling->conflictEntriesAction($area);
        return $action === null ? null : ['label' => $this->resolveConflictsLabel($area)] + $action;
    }

    /** Popisek tlačítka, které vede na konflikty oblasti. */
    public function resolveConflictsLabel(AreaStatus $area): string
    {
        return $this->texts->t(
            'action.resolveConflicts',
            'Resolve the conflict ({count, number})',
            ['count' => $area->conflicts()],
        );
    }

    /**
     * **Ukázat, co nejde převést (N)** (#225 D19): plán převodu oblasti
     * v náhledu jejího detailu — nálezy, které Převést nezmění, s důvodem
     * a odkazem na položku mapy.
     *
     * @return array<string, mixed>|null oblast bez řádku evidence detail nemá
     */
    public function showFindings(AreaStatus $area): ?array
    {
        if (!isset($area->row['id'])) {
            return null;
        }
        return [
            'id'      => 'showFindings',
            'label'   => $this->texts->t('action.showFindings', 'Show what cannot be converted ({count, number})', ['count' => $area->stuckFindings()]),
            'kind'    => 'open_detail',
            'variant' => 'secondary',
            'target'  => ['viewerId' => AreaTelling::AREAS_VIEWER, 'recordId' => (int) $area->row['id'], 'tabId' => AreaTelling::PLAN_TAB],
        ];
    }

    /**
     * **Ukázat rozdíly** (#225 D16): plán převodu oblasti v náhledu jejího
     * detailu — co přesně „Převést změny“ zapíše.
     *
     * @return array<string, mixed>|null oblast bez řádku evidence detail nemá
     */
    public function showChanges(AreaStatus $area): ?array
    {
        if (!isset($area->row['id'])) {
            return null;
        }
        return [
            'id'      => 'showChanges',
            'label'   => $this->texts->t('action.showChanges', 'Show the differences'),
            'kind'    => 'open_detail',
            'variant' => 'secondary',
            'target'  => ['viewerId' => AreaTelling::AREAS_VIEWER, 'recordId' => (int) $area->row['id'], 'tabId' => AreaTelling::PLAN_TAB],
        ];
    }

    /**
     * **Odemknout a rozhodnout** (#225 D16): hotová oblast, které přibyly
     * hodnoty k rozhodnutí — odemčení i s hotovými oblastmi navazujících
     * kroků (akce Odemknout), po něm řádek nabídne seznam položek.
     *
     * @param list<array<string, mixed>> $areaActions akce záznamu oblasti dostupné uživateli
     * @return array<string, mixed>|null
     */
    public function reopen(AreaStatus $area, array $areaActions): ?array
    {
        $unlock = $area->hasNewValues() ? self::find($areaActions, AreaAdvice::ACTION_UNLOCK) : null;
        return $unlock === null
            ? null
            : self::primary(['label' => $this->texts->t('action.unlockAndDecide', 'Unlock and decide')] + $unlock);
    }

    /**
     * Menu oblasti: ostatní akce jejího záznamu, Rozhodnout položky,
     * odkaz na položky k výběru (Rozhodnout účty, #225 D9), Položky bez cíle, Konflikty, Otevřít položky, u oblasti záznamů Nálezy a Otevřít záznamy,
     * Ukázat rozdíly a Ukázat, co nejde převést (#225 D19 — když nejsou tlačítkem)
     * a Otevřít oblast — bez akce, která je hlavním nebo vedlejším tlačítkem.
     *
     * @param list<array<string, mixed>> $areaActions
     * @param array<string, mixed>|null $main
     * @param array<string, mixed>|null $besides vedlejší tlačítko — v menu se neopakuje
     * @return list<array<string, mixed>>
     */
    public function areaMenu(AreaStatus $area, array $areaActions, ?array $main, ?array $besides = null): array
    {
        $menu = [
            ...$areaActions,
            $this->telling->decideEntriesAction($area),
            $this->telling->chooseTargetsAction($area),
            $this->telling->targetMissingEntriesAction($area),
            $this->telling->conflictEntriesAction($area),
            $this->telling->openEntriesAction($area),
            $this->telling->recordFindingsAction($area),
            $this->telling->openRecordsAction($area),
            AreaChanges::applies($area) ? $this->showChanges($area) : null,
            $area->stuckFindings() > 0 ? $this->showFindings($area) : null,
            $this->openArea($area),
        ];
        $seen = [(string) ($main['id'] ?? '') => true, (string) ($besides['id'] ?? '') => true];
        $out = [];
        foreach ($menu as $action) {
            if ($action === null) {
                continue;
            }
            $id = (string) ($action['id'] ?? '');
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[] = self::plain($action);
        }
        return $out;
    }
}
