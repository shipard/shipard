<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Dataset;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Module\ModuleClassRules;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleResolver;

/**
 * Registr sekcí datové sady z modulů (`datasetSections`, #224 U3).
 *
 * Čte se **vždy z definic modulů**, ne ze zkompilované konfigurace: kontrola
 * sady před nahráním potřebuje znát sekci doplňku, který zdroj dat ještě
 * zapnutý nemá. Jedna cesta pro kontrolu, nahrání i export:
 *  - {@see forTree()} — sekce všech modulů ve všech kořenech (kontrola
 *    před nahráním, úklid složky při exportu),
 *  - {@see forDataSource()} — sekce modulů aktivních ve zdroji dat v pořadí
 *    resolveru, závislost před závislým (nahrání a export).
 *
 * Pořadí položek = pořadí modulů, uvnitř modulu pořadí deklarace.
 */
final class DatasetSections
{
    /**
     * @param list<array{id: string, module: string, class: string}> $entries
     */
    private function __construct(
        private readonly array $entries,
    ) {}

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * @param iterable<ModuleDefinition> $definitions
     * @throws DatasetException dva moduly deklarují stejné id sekce
     */
    public static function fromDefinitions(iterable $definitions): self
    {
        $entries = [];
        $owners = [];
        foreach ($definitions as $definition) {
            foreach ($definition->datasetSections as $section) {
                $id = $section['id'];
                if (isset($owners[$id])) {
                    throw new DatasetException(
                        "Dataset section '{$id}' is declared by two modules: {$owners[$id]} and {$definition->id}",
                    );
                }
                $owners[$id] = $definition->id;
                $entries[] = ['id' => $id, 'module' => $definition->id, 'class' => $section['class']];
            }
        }
        return new self($entries);
    }

    /** Sekce všech modulů ve všech kořenech, moduly podle id. */
    public static function forTree(ModulePathResolver $resolver): self
    {
        $definitions = ModuleLoader::loadAllModules($resolver);
        usort($definitions, static fn (ModuleDefinition $a, ModuleDefinition $b): int => strcmp($a->id, $b->id));
        return self::fromDefinitions($definitions);
    }

    /** Sekce modulů aktivních ve zdroji dat, v pořadí resolveru. */
    public static function forDataSource(DataSourceConfig $dsConfig, ModulePathResolver $resolver): self
    {
        $errors = [];
        return self::fromDefinitions(
            ModuleResolver::resolve(ModuleLoader::loadAllModules($resolver), $dsConfig->getModules(), $errors),
        );
    }

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }

    /** @return list<string> id sekcí (= složky v sadě) */
    public function ids(): array
    {
        return array_column($this->entries, 'id');
    }

    /** Modul, který sekci deklaruje; `null` = sekci registr nezná. */
    public function moduleOf(string $id): ?string
    {
        foreach ($this->entries as $entry) {
            if ($entry['id'] === $id) {
                return $entry['module'];
            }
        }
        return null;
    }

    /**
     * Instance třídy sekce. Deklarace mimo pravidla (třída chybí, není
     * `DatasetSection`) je výjimka s důvodem — ne tiše přeskočená sekce.
     *
     * @throws DatasetException
     */
    public function section(string $id): DatasetSection
    {
        foreach ($this->entries as $entry) {
            if ($entry['id'] !== $id) {
                continue;
            }
            $problem = ModuleClassRules::problemOf($entry['module'], $entry['class'], DatasetSection::class);
            if ($problem !== null) {
                throw new DatasetException(
                    "Module '{$entry['module']}': datasetSections class '{$entry['class']}' {$problem}",
                );
            }
            return new $entry['class']();
        }
        throw new DatasetException("Dataset section '{$id}' is not declared by any module");
    }

    /**
     * Exportér sekce; hlídá, že hlásí id z deklarace (jinak by zapsal do
     * cizí složky).
     *
     * @throws DatasetException
     */
    public function exporter(string $id, SectionExportContext $context): RecordExporter
    {
        $exporter = $this->section($id)->exporter($context);
        if ($exporter->section() !== $id) {
            throw new DatasetException(
                "Dataset section '{$id}': the exporter reports section '{$exporter->section()}'",
            );
        }
        return $exporter;
    }

    /** @throws DatasetException */
    public function seeder(string $id, SeedContext $context): SectionSeeder
    {
        $seeder = $this->section($id)->seeder($context);
        if ($seeder->section() !== $id) {
            throw new DatasetException(
                "Dataset section '{$id}': the seeder reports section '{$seeder->section()}'",
            );
        }
        return $seeder;
    }
}
