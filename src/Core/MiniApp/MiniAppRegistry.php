<?php

declare(strict_types=1);

namespace Shipard\Core\MiniApp;

use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Config\ConfigRuntime;

/**
 * Miniaplikace zdroje dat z cfgItemu `core.miniApps` (`miniApps` aktivních
 * modulů složené v `ConfigCompiler`, #184 U3). Miniaplikaci vypnutého
 * modulu registr nezná — endpoint na ni odpoví 404.
 *
 * Registr drží jen deklarace; třídu vlastních endpointů vytváří až
 * {@see createApi()} pro miniaplikaci, o kterou jde. Chybějící nebo cizí
 * třída je tam výjimka — {@see MiniAppRunner} ji zaloguje jako každé jiné
 * selhání třídy.
 */
final class MiniAppRegistry
{
    public const string CFG_ITEM = ConfigCompiler::MINI_APPS_ITEM;

    /** @param array<string, MiniAppDeclaration> $apps id → deklarace */
    private function __construct(private readonly array $apps)
    {
    }

    public static function fromConfig(?ConfigRuntime $config): self
    {
        $items = $config?->cfgItem(self::CFG_ITEM);
        if (!is_array($items)) {
            return new self([]); // zdroj dat před `ds-upgrade` — žádné miniaplikace, ne chyba
        }

        $apps = [];
        foreach ($items as $id => $decl) {
            $declaration = is_array($decl) ? MiniAppDeclaration::fromArray((string) $id, $decl) : null;
            if ($declaration !== null) {
                $apps[$declaration->id] = $declaration;
            }
        }
        return new self($apps);
    }

    public function get(string $id): ?MiniAppDeclaration
    {
        return $this->apps[$id] ?? null;
    }

    /** @return array<string, MiniAppDeclaration> */
    public function all(): array
    {
        return $this->apps;
    }

    /**
     * Miniaplikace dostupné uživateli — `adminOnly` jen správci. Řazeno
     * podle názvu (pořadí v přepínači hostitele), při shodě podle id.
     *
     * @return list<MiniAppDeclaration>
     */
    public function availableTo(bool $isAdmin): array
    {
        $apps = array_values(array_filter(
            $this->apps,
            static fn (MiniAppDeclaration $app): bool => $isAdmin || !$app->adminOnly,
        ));
        usort($apps, static fn (MiniAppDeclaration $a, MiniAppDeclaration $b): int
            => [mb_strtolower($a->name), $a->id] <=> [mb_strtolower($b->name), $b->id]);

        return $apps;
    }

    /**
     * Instance třídy vlastních endpointů; `null` = miniaplikace žádnou nemá.
     *
     * @throws \RuntimeException třída neexistuje nebo nemá rozhraní
     * @throws \Throwable chyba konstruktoru (i chybějící argumenty) projde beze změny
     */
    public function createApi(MiniAppDeclaration $declaration): ?MiniAppApi
    {
        if ($declaration->api === null) {
            return null;
        }
        if (!class_exists($declaration->api)) {
            throw new \RuntimeException("Mini app '{$declaration->id}': class {$declaration->api} not found");
        }
        $api = new ($declaration->api)();
        if (!$api instanceof MiniAppApi) {
            throw new \RuntimeException(
                "Mini app '{$declaration->id}': class {$declaration->api} does not implement MiniAppApi",
            );
        }
        return $api;
    }
}
