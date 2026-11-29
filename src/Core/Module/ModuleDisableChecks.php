<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

use Shipard\Core\I18n\CatalogText;
use Shipard\Core\Logging\ErrorLogger;

/**
 * Běh kontrol před vypnutím modulu (#178 D10, U4) — jedno místo pro stránku
 * Doplňky i `shpd-ds ds-module disable`.
 *
 * Kontroly běží pro **každý modul, který vypnutím přestane být aktivní**
 * ({@see AddonPlan::$deactivated}), v pořadí resolveru (závislost před
 * závislým) a `order` v modulu. Výjimka z kontroly i výsledek mimo kontrakt
 * je **blokující nález** „kontrolu nešlo provést“ a záznam v logu
 * (fail-closed): neznámý stav není důvod modul vypnout.
 */
final class ModuleDisableChecks
{
    /** Katalog textů jádra pro změny doplňků (sekce `texts`). */
    public const string TEXTS_CFG_ITEM = 'core.system.addonTexts';

    private function __construct()
    {
    }

    /**
     * @param list<ModuleDefinition> $modules moduly, které přestanou být aktivní
     * @return list<ModuleDisableFinding> nálezy s vyplněným modulem
     */
    public static function run(array $modules, ModuleDisableCheckContext $context): array
    {
        $findings = [];
        foreach ($modules as $module) {
            $checks = $module->disableChecks;
            usort($checks, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

            foreach ($checks as $check) {
                $class = $check['class'];
                try {
                    if (!is_subclass_of($class, ModuleDisableCheck::class)) {
                        throw new \RuntimeException("class '{$class}' does not implement " . ModuleDisableCheck::class);
                    }
                    $result = new $class()->check($context);
                    if (!is_array($result)) {
                        throw new \RuntimeException("check '{$class}' did not return a list of findings");
                    }
                    foreach ($result as $finding) {
                        if (!$finding instanceof ModuleDisableFinding) {
                            throw new \RuntimeException("check '{$class}' returned something else than " . ModuleDisableFinding::class);
                        }
                    }
                } catch (\Throwable $e) {
                    ErrorLogger::error('module disable check failed — treated as a blocking finding', [
                        'module' => $module->id,
                        'class' => $class,
                        'error' => $e->getMessage(),
                    ]);
                    $findings[] = ModuleDisableFinding::block(self::failedText($module, $context))->forModule($module->id);
                    continue;
                }

                foreach ($result as $finding) {
                    $findings[] = $finding->forModule($module->id);
                }
            }
        }
        return $findings;
    }

    /** @param list<ModuleDisableFinding> $findings */
    public static function hasBlock(array $findings): bool
    {
        foreach ($findings as $finding) {
            if ($finding->isBlock()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<ModuleDisableFinding> $findings
     * @return list<array{severity: string, message: string, count: ?int, module: ?string}>
     */
    public static function toArrays(array $findings): array
    {
        return array_map(static fn (ModuleDisableFinding $finding): array => $finding->toArray(), $findings);
    }

    /**
     * Otisk nálezů — podle něj stránka Doplňky pozná, že se nálezy od
     * potvrzení v dialogu změnily (jiný počet, jiný nález). Otisk zahrnuje
     * i text nálezu, platí tedy pro jazyk, ve kterém kontroly běžely —
     * dialog i potvrzení jdou stejným jazykem požadavku.
     *
     * @param list<ModuleDisableFinding> $findings
     */
    public static function fingerprint(array $findings): string
    {
        $parts = [];
        foreach ($findings as $index => $finding) {
            $parts[] = [$index, $finding->module, $finding->severity, $finding->count, hash('sha256', $finding->message)];
        }
        return hash('sha256', (string) json_encode($parts));
    }

    private static function failedText(ModuleDefinition $module, ModuleDisableCheckContext $context): string
    {
        $catalog = $context->config?->cfgItem(self::TEXTS_CFG_ITEM);
        return CatalogText::resolve(
            is_array($catalog) ? ($catalog['texts'] ?? null) : null,
            'disableCheck.failed',
            'The check of add-on {name} could not be run.',
            ['name' => $module->localizedName($context->language)],
        );
    }
}
