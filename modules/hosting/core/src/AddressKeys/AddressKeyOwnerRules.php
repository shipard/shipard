<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\AddressKeys;

use Shipard\Core\Module\ModuleClassRules;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Module\Hosting\Core\MailRouter\MailLookupSource;

/**
 * Pravidla deklarací `hostingAddressKeyOwners` a `hostingMailLookupSources`
 * (#191 D29, D30) jako čistá funkce nad definicemi modulů — test je pouští
 * nad skutečným stromem `modules/`. Tvar deklarace hlídá
 * `ModuleDefinition::fromArray`; tady: třída leží v namespace svého
 * modulu, existuje, implementuje rozhraní, jde vytvořit bez argumentů
 * ({@see ModuleClassRules}) a hlásí deklarované id.
 */
final class AddressKeyOwnerRules
{
    private function __construct()
    {
    }

    /**
     * @param list<ModuleDefinition> $definitions
     * @return list<string> porušení, anglicky; prázdné = v pořádku
     */
    public static function violations(array $definitions): array
    {
        $byId = [];
        foreach ($definitions as $definition) {
            $byId[$definition->id] = $definition;
        }
        ksort($byId, SORT_STRING);

        $violations = [];
        foreach ($byId as $moduleId => $definition) {
            foreach ($definition->hostingAddressKeyOwners as $entry) {
                $violations = [...$violations, ...self::check($moduleId, 'hostingAddressKeyOwners', $entry, AddressKeyOwner::class)];
            }
            foreach ($definition->hostingMailLookupSources as $entry) {
                $violations = [...$violations, ...self::check($moduleId, 'hostingMailLookupSources', $entry, MailLookupSource::class)];
            }
        }
        return $violations;
    }

    /**
     * @param array{id: string, class: string} $entry
     * @param class-string $interface
     * @return list<string>
     */
    private static function check(string $moduleId, string $field, array $entry, string $interface): array
    {
        $problem = ModuleClassRules::problemOf($moduleId, $entry['class'], $interface);
        if ($problem !== null) {
            return ["Module '{$moduleId}': {$field} class '{$entry['class']}' {$problem}"];
        }
        $instance = new $entry['class']();
        $reported = $instance->id();
        if ($reported !== $entry['id']) {
            return ["Module '{$moduleId}': {$field} class '{$entry['class']}' reports id '{$reported}', declared '{$entry['id']}'"];
        }
        return [];
    }
}
