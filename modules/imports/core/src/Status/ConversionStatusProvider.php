<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Status;

use Shipard\Core\Status\StatusContext;
use Shipard\Core\Status\StatusItem;
use Shipard\Core\Status\StatusItemProvider;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Položka stavového řádku „Převod dat“ (#185 D36, D42): dokud ve zdroji dat
 * probíhá převod z jiného systému, vidí každý přihlášený, že data zdroje
 * dat nejsou trvalá (D71) — a v režimu převodu, že je správce smí
 * přestavět z rozhodnutí, nebo začít od začátku (D72, #196 D146).
 *
 * Převod probíhá, když má zdroj dat otevřený zdroj převodu s aktivním
 * snímkem ({@see RawRegistry::convertingSources()}); zamčený zdroj převod
 * ukončil. Položka je jedna i při více zdrojích a je to **stav** — počty
 * položek map k rozhodnutí do ní nepatří, ty ukazuje přehled převodu.
 * Akci na stránku Převod dat dostane jen správce: sekce Import dat je jen jeho.
 */
final class ConversionStatusProvider implements StatusItemProvider
{
    public const ITEM_ID = 'imports.core.conversion';
    public const TEXTS_ITEM = 'imports.core.statusTexts';
    /** Stránka Převod dat (`pages` doplňku) — cíl akce. */
    public const PAGE = 'imports.core.conversion';
    /** Viewer zdrojů převodu — vede na něj položka běžící úlohy. */
    public const SOURCES_VIEWER = 'imports.core.sources';

    /** Za stavy jádra ve skupině zdroje dat (jen ke čtení 10, cron 20). */
    private const ORDER = 30;

    public function collect(StatusContext $context): array
    {
        if (!$context->hasTable(RawRegistry::SOURCES) || !$context->hasTable(RawRegistry::SNAPSHOTS)) {
            return [];
        }
        $sources = (new RawRegistry($context->db))->convertingSources();
        if ($sources === []) {
            return [];
        }

        $texts = $context->texts(self::TEXTS_ITEM);
        $single = count($sources) === 1 ? $sources[0] : null;

        // D71: přežití přestavby je vlastnost řádku, ne druhu dat — text
        // proto neslibuje, že „nastavení zůstává“.
        $text = $single !== null
            ? $texts->t('conversion.text.one', 'Data is being converted into this data source from another system (source {code}). The data of the data source is rebuilt during the conversion — manual changes to it are lost.', ['code' => (string) $single['code']])
            : $texts->t('conversion.text.many', 'Data is being converted into this data source from other systems (sources: {count}). The data of the data source is rebuilt during the conversion — manual changes to it are lost.', ['count' => count($sources)]);
        // Režim převodu (D72, #196 D146): správce smí převod přestavět z rozhodnutí, nebo začít od začátku.
        if ($context->dsConfig->isConversion()) {
            $text .= ' ' . $texts->t('conversion.text.rebuild', 'The administrator can rebuild the conversion from the decisions, or start from the beginning — the data of the data source is deleted either way.');
        }

        // Správce vede akce na stránku Převod dat (D95) — u jednoho i více zdrojů.
        $actions = [];
        if ($context->isAdmin) {
            $actions[] = [
                'id' => 'openConversion',
                'label' => $texts->t('conversion.action.page', 'Open Data conversion'),
                'kind' => 'open_page',
                'target' => ['pageId' => self::PAGE],
            ];
        }

        return [new StatusItem(
            self::ITEM_ID,
            StatusItem::GROUP_DATA_SOURCE,
            StatusItem::TONE_INFO,
            'cloud-download',
            $texts->t('conversion.label', 'Data conversion'),
            $text,
            self::ORDER,
            $actions,
        )];
    }
}
