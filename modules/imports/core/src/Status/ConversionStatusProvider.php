<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Status;

use Shipard\Core\Status\StatusContext;
use Shipard\Core\Status\StatusItem;
use Shipard\Core\Status\StatusItemProvider;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Položka stavového řádku „Převod dat“ (#185 D36, D42): dokud ve zdroji dat
 * probíhá převod z jiného systému, vidí každý přihlášený, že převedená data
 * nejsou trvalá a nastavení ano.
 *
 * Převod probíhá, když má zdroj dat otevřený zdroj převodu s aktivním
 * snímkem ({@see RawRegistry::convertingSources()}); zamčený zdroj převod
 * ukončil. Položka je jedna i při více zdrojích a je to **stav** — počty
 * položek map k rozhodnutí do ní nepatří, ty ukazuje přehled převodu.
 * Akci do přehledu dostane jen správce: sekce Import dat je jen jeho.
 */
final class ConversionStatusProvider implements StatusItemProvider
{
    public const ITEM_ID = 'imports.core.conversion';
    public const TEXTS_ITEM = 'imports.core.statusTexts';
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

        $text = $single !== null
            ? $texts->t('conversion.text.one', 'Data is being converted into this data source from another system (source {code}). Data taken over from the source is rebuilt with every conversion — manual changes to it are lost with the next rebuild. Settings (chart of accounts, cost centers, bank accounts, fiscal years) stay.', ['code' => (string) $single['code']])
            : $texts->t('conversion.text.many', 'Data is being converted into this data source from other systems (sources: {count}). Data taken over from the sources is rebuilt with every conversion — manual changes to it are lost with the next rebuild. Settings (chart of accounts, cost centers, bank accounts, fiscal years) stay.', ['count' => count($sources)]);

        $actions = [];
        if ($context->isAdmin) {
            $actions[] = $single !== null
                ? [
                    'id' => 'openOverview',
                    'label' => $texts->t('conversion.action.overview', 'Open conversion overview'),
                    'kind' => 'open_viewer',
                    'target' => ['viewerId' => self::SOURCES_VIEWER, 'recordId' => (int) $single['id']],
                ]
                : [
                    'id' => 'openSources',
                    'label' => $texts->t('conversion.action.sources', 'Open import sources'),
                    'kind' => 'open_viewer',
                    'target' => ['viewerId' => self::SOURCES_VIEWER],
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
