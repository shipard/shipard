<?php

declare(strict_types=1);

namespace Shipard\Core\DataSource;

use Shipard\Core\I18n\CatalogText;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\ModuleDefinition;

/**
 * Běh handlerů přechodu do ostrého provozu (#56 D13, U12) — jedno místo pro
 * službu přechodu, ať ji volá konzole nebo později aplikace.
 *
 * Handlery běží pro **moduly aktivní ve zdroji dat** v pořadí, v jakém je
 * volající předá (pořadí resolveru: závislost před závislým), a `order`
 * v modulu. Výjimka z handleru i výsledek mimo kontrakt je **blokující
 * nález** a záznam v logu (fail-closed): neznámý stav není důvod zdroj dat
 * pustit do ostrého provozu. Ostatní handlery běží dál — jeden rozbitý modul
 * nesmí zabránit ostatním uzavřít své fronty.
 */
final class GoLiveHandlers
{
    /** Katalog textů jádra pro přechod do ostrého provozu (sekce `texts`). */
    public const string TEXTS_CFG_ITEM = 'core.system.goLiveTexts';

    private const string CHECK = 'check';
    private const string FINISH = 'finishPrevious';

    private function __construct()
    {
    }

    /**
     * @param list<ModuleDefinition> $modules aktivní moduly zdroje dat
     * @return list<GoLiveFinding> nálezy s vyplněným modulem
     */
    public static function check(array $modules, GoLiveContext $context): array
    {
        return self::run(self::CHECK, $modules, $context);
    }

    /**
     * @param list<ModuleDefinition> $modules aktivní moduly zdroje dat
     * @return list<GoLiveFinding> nálezy s vyplněným modulem; blok = něco zůstalo neuzavřené
     */
    public static function finishPrevious(array $modules, GoLiveContext $context): array
    {
        return self::run(self::FINISH, $modules, $context);
    }

    /** @param list<GoLiveFinding> $findings */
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
     * @param list<GoLiveFinding> $findings
     * @return list<array{severity: string, message: string, count: ?int, module: ?string}>
     */
    public static function toArrays(array $findings): array
    {
        return array_map(static fn (GoLiveFinding $finding): array => $finding->toArray(), $findings);
    }

    /**
     * @param list<ModuleDefinition> $modules
     * @return list<GoLiveFinding>
     */
    private static function run(string $phase, array $modules, GoLiveContext $context): array
    {
        $findings = [];
        foreach ($modules as $module) {
            $handlers = $module->goLiveHandlers;
            usort($handlers, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
            foreach ($handlers as $handler) {
                $class = $handler['class'];
                try {
                    if (!is_subclass_of($class, GoLiveHandler::class)) {
                        throw new \RuntimeException("class '{$class}' does not implement " . GoLiveHandler::class);
                    }
                    $instance = new $class();
                    $result = $phase === self::CHECK ? $instance->check($context) : $instance->finishPrevious($context);
                    if (!is_array($result)) {
                        throw new \RuntimeException("handler '{$class}' did not return a list of findings");
                    }
                    foreach ($result as $finding) {
                        if (!$finding instanceof GoLiveFinding) {
                            throw new \RuntimeException("handler '{$class}' returned something else than " . GoLiveFinding::class);
                        }
                    }
                } catch (\Throwable $e) {
                    ErrorLogger::error('go-live handler failed — treated as a blocking finding', [
                        'module' => $module->id,
                        'class' => $class,
                        'phase' => $phase,
                        'error' => $e->getMessage(),
                    ]);
                    $findings[] = GoLiveFinding::block(self::failedText($phase, $module, $context))->forModule($module->id);
                    continue;
                }
                foreach ($result as $finding) {
                    $findings[] = $finding->forModule($module->id);
                }
            }
        }
        return $findings;
    }

    private static function failedText(string $phase, ModuleDefinition $module, GoLiveContext $context): string
    {
        $catalog = $context->config?->cfgItem(self::TEXTS_CFG_ITEM);
        $defs = is_array($catalog) ? ($catalog['texts'] ?? null) : null;
        $params = ['name' => $module->localizedName($context->language)];

        return $phase === self::CHECK
            ? CatalogText::resolve($defs, 'handler.checkFailed', 'The go-live check of module {name} could not be run.', $params)
            : CatalogText::resolve($defs, 'handler.finishFailed', 'Module {name} could not close what belongs to the mode that ends.', $params);
    }
}
