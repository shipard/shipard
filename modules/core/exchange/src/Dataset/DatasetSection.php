<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Dataset;

/**
 * Sekce datové sady, kterou přidává modul (#224 U3) — bod rozšíření
 * `datasetSections` v `module.jsonc` (`{id, class}`). Id deklarace je název
 * složky sekce v sadě; třída dává schéma souborů, exportér a seeder.
 *
 * Jádro sekce doplňků nejmenuje: kontrola před nahráním je čte z definic
 * modulů ({@see DatasetSections}), nahrávají se **za všemi sekcemi jádra**
 * v pořadí modulů a `dataset-dump` je píše za sekce jádra.
 *
 * Třída leží v namespace svého modulu a jde vytvořit bez argumentů
 * (pravidla {@see DatasetSectionRules}). Exportér i seeder hlásí jako
 * `section()` id z deklarace.
 */
interface DatasetSection
{
    /** Adresář se schématy modulu (`<modul>/schemas`). */
    public function schemasDir(): string;

    /**
     * Id formátu souborů sekce bez verze (`shpd.dataset.posRegister`) —
     * kontrola před nahráním validuje každý soubor proti jeho verzi 1.
     */
    public function formatId(): string;

    public function exporter(SectionExportContext $context): RecordExporter;

    public function seeder(SeedContext $context): SectionSeeder;
}
