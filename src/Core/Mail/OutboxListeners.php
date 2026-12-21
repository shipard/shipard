<?php

declare(strict_types=1);

namespace Shipard\Core\Mail;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleClassRules;
use Shipard\Core\Module\ModuleDefinition;

/**
 * Posluchači výsledku transportu deklarovaní moduly (`mailOutboxListeners`
 * v `module.jsonc`: `{prefix, class}`). Fronta odchozí pošty patří jádru
 * a o původcích zpráv neví — kdo chce znát výsledek svých zpráv, deklaruje
 * třídu s rozhraním {@see OutboxOriginListener} pro prefix `origin_ref`.
 *
 * Kontrakt třídy: leží v namespace svého modulu a vytváří se
 * `new $class($db)` — jediný povinný argument konstruktoru je
 * {@see DataSourceConnection}. Totéž pravidlo hlídá test nad stromem
 * modulů ({@see self::violations()}) i skládání služby
 * ({@see self::register()}); chyba konfigurace je výjimka, posluchač se
 * nikdy tiše nevynechá.
 */
final class OutboxListeners
{
    private function __construct()
    {
    }

    /**
     * Posluchači aktivních modulů zdroje dat.
     *
     * @param list<ModuleDefinition> $modules resolvované moduly zdroje dat
     * @return array<string, array{module: string, class: string}> prefix → deklarace
     */
    public static function declared(array $modules): array
    {
        $byPrefix = [];
        foreach ($modules as $module) {
            foreach ($module->mailOutboxListeners as $listener) {
                $prefix = $listener['prefix'];
                if (isset($byPrefix[$prefix])) {
                    throw new \RuntimeException(
                        "Mail outbox listener for prefix '{$prefix}' is declared by more than one module"
                        . " ('{$byPrefix[$prefix]['module']}' and '{$module->id}')",
                    );
                }
                $byPrefix[$prefix] = ['module' => $module->id, 'class' => $listener['class']];
            }
        }
        return $byPrefix;
    }

    /**
     * Vytvoří posluchače aktivních modulů a zaregistruje je do služby.
     *
     * @param list<ModuleDefinition> $modules resolvované moduly zdroje dat
     */
    public static function register(MailOutboxService $service, array $modules, DataSourceConnection $db): void
    {
        foreach (self::declared($modules) as $prefix => $listener) {
            $problem = self::problemOf($listener['module'], $listener['class']);
            if ($problem !== null) {
                throw new \RuntimeException(
                    "Module '{$listener['module']}': mailOutboxListeners class '{$listener['class']}' {$problem}",
                );
            }
            $service->addOriginListener($prefix, new ($listener['class'])($db));
        }
    }

    /**
     * Pravidla nad definicemi modulů — test je pouští nad skutečným stromem
     * `modules/`. Shodný prefix dvou modulů je porušení, i když by spolu
     * v jednom zdroji dat aktivní být nemusely.
     *
     * @param list<ModuleDefinition> $definitions
     * @return list<string> porušení pravidel, anglicky; prázdné = v pořádku
     */
    public static function violations(array $definitions): array
    {
        $byId = [];
        foreach ($definitions as $definition) {
            $byId[$definition->id] = $definition;
        }
        ksort($byId, SORT_STRING);

        $violations = [];
        $owners     = [];
        foreach ($byId as $id => $definition) {
            foreach ($definition->mailOutboxListeners as $listener) {
                $problem = self::problemOf($id, $listener['class']);
                if ($problem !== null) {
                    $violations[] = "Module '{$id}': mailOutboxListeners class '{$listener['class']}' {$problem}";
                }
                $prefix = $listener['prefix'];
                if (isset($owners[$prefix])) {
                    $violations[] = "Module '{$id}': mailOutboxListeners prefix '{$prefix}' is already declared"
                        . " by module '{$owners[$prefix]}'";
                }
                $owners[$prefix] ??= $id;
            }
        }
        return $violations;
    }

    /** @return string|null co je s třídou špatně (anglicky, pokračování věty), nebo `null` */
    public static function problemOf(string $moduleId, string $class): ?string
    {
        $namespace = ModuleClassRules::moduleNamespace($moduleId);
        if (!str_starts_with($class, $namespace)) {
            return "is outside the module namespace {$namespace}";
        }
        if (!class_exists($class)) {
            return 'does not exist';
        }
        if (!is_subclass_of($class, OutboxOriginListener::class)) {
            return 'does not implement ' . OutboxOriginListener::class;
        }

        $reflection = new \ReflectionClass($class);
        if (!$reflection->isInstantiable()) {
            return 'cannot be instantiated';
        }
        $parameters = $reflection->getConstructor()?->getParameters() ?? [];
        $first      = $parameters[0] ?? null;
        $firstType  = $first?->getType();
        if (
            $first === null
            || !$firstType instanceof \ReflectionNamedType
            || $firstType->getName() !== DataSourceConnection::class
        ) {
            return 'must take ' . DataSourceConnection::class . ' as the first constructor argument';
        }
        foreach (array_slice($parameters, 1) as $parameter) {
            if (!$parameter->isOptional()) {
                return 'has a constructor with required arguments other than the connection';
            }
        }
        return null;
    }
}
