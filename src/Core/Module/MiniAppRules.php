<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

use Shipard\Core\MiniApp\MiniAppApi;
use Shipard\Core\MiniApp\MiniAppDeclaration;

/**
 * Pravidla pro miniaplikace deklarované v `module.jsonc` (`miniApps`,
 * #184 U2, U3) jako čistá funkce nad definicemi — test je pouští nad
 * skutečným stromem `modules/` i nad syntetickými moduly. Strukturu
 * deklarace hlídá už `ModuleDefinition::fromArray`; tady je to, co potřebuje
 * vidět víc modulů najednou nebo načíst třídy:
 *
 *  1. Id je jedno slovo `[a-z][a-zA-Z0-9]*` a není rezervované
 *     ({@see MiniAppDeclaration::RESERVED_IDS}) — je v adrese `/app/<id>/`.
 *  2. Id je jedinečné napříč moduly (kompilace konfigurace zdroje dat
 *     shodu odmítne až u modulů zapnutých spolu; tady platí pro celý strom).
 *  3. `navSection` je sekce hlavní navigace, kterou strom zná, nebo `_top`.
 *  4. Třída `api` leží v namespace svého modulu, existuje, implementuje
 *     {@see MiniAppApi} a jde vytvořit bez argumentů konstruktoru.
 */
final class MiniAppRules
{
    /** Sekce nad sekcemi hlavní navigace — není v `navSections`, existuje vždy. */
    public const string TOP_SECTION = '_top';

    private function __construct()
    {
    }

    /**
     * @param list<ModuleDefinition> $definitions
     * @param list<string> $navSectionIds id sekcí hlavní navigace mimo `navSections`
     *        modulů (sekce instalačního modulu z `config/navSections.jsonc`)
     * @return list<string> porušení pravidel, anglicky; prázdné = v pořádku
     */
    public static function violations(array $definitions, array $navSectionIds = []): array
    {
        $byId = [];
        foreach ($definitions as $definition) {
            $byId[$definition->id] = $definition;
        }
        ksort($byId, SORT_STRING);

        $sections = array_fill_keys($navSectionIds, true) + [self::TOP_SECTION => true];
        foreach ($byId as $definition) {
            foreach ($definition->navSections as $section) {
                if (is_array($section) && isset($section['id'])) {
                    $sections[(string) $section['id']] = true;
                }
            }
        }

        $violations = [];
        $owners = [];
        foreach ($byId as $moduleId => $definition) {
            foreach ($definition->miniApps as $idx => $app) {
                $where = "Module '{$moduleId}': miniApps[{$idx}]";
                $appId = (string) $app['id'];

                if (preg_match(MiniAppDeclaration::ID_PATTERN, $appId) !== 1) {
                    $violations[] = "{$where} id '{$appId}' must match [a-z][a-zA-Z0-9]*";
                } elseif (in_array($appId, MiniAppDeclaration::RESERVED_IDS, true)) {
                    $violations[] = "{$where} id '{$appId}' is reserved";
                }

                if (isset($owners[$appId])) {
                    $violations[] = "{$where} id '{$appId}' is already declared by module '{$owners[$appId]}'";
                } else {
                    $owners[$appId] = $moduleId;
                }

                if (isset($app['navSection']) && !isset($sections[$app['navSection']])) {
                    $violations[] = "{$where} navSection '{$app['navSection']}' is not a navigation section";
                }

                if (isset($app['api'])) {
                    $problem = ModuleClassRules::problemOf($moduleId, $app['api'], MiniAppApi::class);
                    if ($problem !== null) {
                        $violations[] = "{$where} api class '{$app['api']}' {$problem}";
                    }
                }
            }
        }
        return $violations;
    }
}
