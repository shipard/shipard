<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Dataset;

use Shipard\Core\Module\AddonChannel;
use Shipard\Core\Module\AddonPlan;
use Shipard\Core\Module\AddonRuleException;
use Shipard\Core\Module\AddonRuleMessages;
use Shipard\Core\Module\DataSourceAddons;

/**
 * Doplňky, které sada potřebuje (`addons` v manifestu, #224 U2), proti
 * zdroji dat — část kontroly před nahráním, nic nezapisuje.
 *
 * Pravidla zapnutí si nepočítá: ptá se služby doplňků ({@see DataSourceAddons},
 * kanál konzole — stejně jako `shpd-ds ds-module enable`). Víc doplňků
 * plánuje po sobě, seznam po jednom je výchozí stav dalšího.
 *
 *  - doplněk už aktivní → nic,
 *  - doplněk, který zapnout nejde (neznámé id, politika serveru, chybějící
 *    předpoklad, modul jádra) → chyba s větou `ds-module`,
 *  - chybějící doplněk, který zapnout jde: zdroji dat s třídou `free` ho
 *    nahrání zapne ({@see DatasetAddonsCheck::$enable}), u ostatních je to
 *    chyba s příkazem, kterým ho zapne člověk,
 *  - sekce v sadě, jejíž modul manifest neuvádí a zdroj dat ho aktivní
 *    nemá → chyba (U3).
 *
 * Nahrání sady doplněk nikdy nevypíná.
 */
final class DatasetAddons
{
    /**
     * @param DatasetSections $sections sekce všech modulů stromu
     * @param bool $free zdroj dat má třídu `free`
     * @param string|null $enableBlocker proč tu nahrání doplněk zapnout nesmí,
     *        i když je zdroj dat `free` (reset, který by následoval, server
     *        odmítne) — věta pro výpis; `null` = smí
     */
    public function __construct(
        private readonly DataSourceAddons $addons,
        private readonly DatasetSections $sections,
        private readonly bool $free,
        private readonly ?string $enableBlocker = null,
    ) {}

    /**
     * @param list<string> $sectionsInSet id sekcí modulů, které mají v sadě
     *        aspoň jeden soubor
     */
    public function check(DatasetManifest $manifest, array $sectionsInSet): DatasetAddonsCheck
    {
        $errors = [];
        $missing = [];
        $refused = [];
        $service = $this->addons;

        foreach ($manifest->addons as $id) {
            if (in_array($id, $service->activeIds(), true)) {
                continue;
            }
            try {
                $plan = $service->planEnable($id, AddonChannel::Console);
            } catch (AddonRuleException $e) {
                if ($e->rule !== AddonRuleException::ALREADY_ACTIVE) {
                    $errors[] = 'manifest addons: ' . AddonRuleMessages::of(AddonPlan::ENABLE, $e);
                    $refused[] = $id;
                }
                continue;
            }
            $missing[] = $id;
            $service = $service->withDirect($plan->modules);
        }

        $enable = [];
        if ($missing !== []) {
            $commands = implode(' && ', array_map(
                static fn (string $id): string => "shpd-ds ds-module enable {$id}",
                $missing,
            ));
            if (!$this->free) {
                $errors[] = 'sada potřebuje doplňky, které zdroj dat nemá zapnuté: ' . implode(', ', $missing)
                    . ' — nahrání sady je zapíná jen zdroji dat s třídou free; zapni je: ' . $commands;
            } elseif ($this->enableBlocker !== null) {
                $errors[] = 'sada potřebuje doplňky, které zdroj dat nemá zapnuté: ' . implode(', ', $missing)
                    . ' — ' . $this->enableBlocker;
            } elseif ($errors === []) {
                $enable = $missing;
            }
        }

        // Sekce bez doplňku: po plánovaném zapnutí musí být modul sekce aktivní.
        $active = $service->activeIds();
        foreach ($sectionsInSet as $sectionId) {
            $module = $this->sections->moduleOf($sectionId);
            if ($module === null || in_array($module, $active, true) || in_array($module, $refused, true)) {
                continue;
            }
            $errors[] = "sekce '{$sectionId}/' patří modulu {$module}, který manifest neuvádí v addons"
                . ' a zdroj dat ho nemá zapnutý';
        }

        return new DatasetAddonsCheck($errors, $enable);
    }
}
