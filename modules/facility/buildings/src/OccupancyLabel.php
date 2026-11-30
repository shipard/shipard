<?php

declare(strict_types=1);

namespace Shipard\Module\Facility\Buildings;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\I18n\CatalogText;
use Shipard\Core\I18n\DisplayDate;

/**
 * Štítek obsazenosti místa (#174 D42) — text a vzhled pro řádek stromu
 * a seznamu míst (span) i pro hlavičku detailu místa (štítek), z jednoho
 * stavu {@see PlaceOccupancy::states()}:
 *
 *   - jedna platná smlouva → „Pronajato“ (span `primary`, štítek `primary`);
 *   - dvě a víc platných → „Pronajato 2×“ (varovně — místo je ve dvou
 *     smlouvách najednou);
 *   - žádná platná, jen budoucí → „Pronajato od 01.03.2027“ (tlumeně).
 *
 * Volné místo štítek nemá ({@see of()} vrací null). Texty jsou v katalogu
 * `facility.buildings.viewerLabels` (`occupancy.*`), datum v jazyce
 * požadavku přes {@see DisplayDate}.
 */
final class OccupancyLabel
{
    private function __construct(
        public readonly string $text,
        /** Třída spanu řádku (`primary` / `muted` / `warning`). */
        public readonly string $spanClass,
        /** Styl štítku hlavičky detailu (`primary` / `neutral` / `warning`). */
        public readonly string $badgeStyle,
    ) {
    }

    /**
     * @param array{current: int, nextStart: ?string}|null $state stav místa, null = volné
     */
    public static function of(?array $state, ?ConfigRuntime $config, string $language): ?self
    {
        $current = (int) ($state['current'] ?? 0);
        $nextStart = $state['nextStart'] ?? null;
        $catalog = $config?->cfgItem(BuildingsViewerBase::LABELS_CFG_ITEM);

        if ($current >= 2) {
            return new self(
                CatalogText::resolve($catalog, 'occupancy.rentedTimes', 'Rented {count}×', ['count' => $current]),
                'warning',
                'warning',
            );
        }
        if ($current === 1) {
            return new self(CatalogText::resolve($catalog, 'occupancy.rented', 'Rented'), 'primary', 'primary');
        }
        if (is_string($nextStart) && $nextStart !== '') {
            return new self(
                CatalogText::resolve(
                    $catalog,
                    'occupancy.rentedFrom',
                    'Rented from {date}',
                    ['date' => DisplayDate::date($nextStart, $language) ?? $nextStart],
                ),
                'muted',
                'neutral',
            );
        }
        return null;
    }

    /** @return array{text: string, class: string} span řádku seznamu a stromu */
    public function span(): array
    {
        return ['text' => $this->text, 'class' => $this->spanClass];
    }

    /** @return array{label: string, style: string} štítek hlavičky detailu */
    public function badge(): array
    {
        return ['label' => $this->text, 'style' => $this->badgeStyle];
    }
}
