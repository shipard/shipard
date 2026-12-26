<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

use Shipard\Core\Config\DataSourceConfig;

/**
 * Moduly zdroje dat a pravidla zapnutí a vypnutí doplňku — **jediné místo**
 * těchto pravidel (#178 D3). Volá ho `shpd-ds ds-module` i stránka Doplňky
 * v Nastavení; o tom, zda doplněk zapnout nebo vypnout jde, nerozhoduje
 * nikdo jiný (D12).
 *
 * Pravidla (#170 D5, U2):
 *  - zapnout jde jen doplněk (`kind: addon`) nebo modul z dalšího kořene;
 *    jádro přichází s instalačním modulem a ten se nemění;
 *  - modul, který podléhá politice serveru ({@see ModulePolicy}, #201),
 *    jen s jejím povolením — jinak se ani nenabízí. Posuzuje se jen
 *    zapínaný modul, ne jeho závislosti (D5). Zapnutý modul, který povolení
 *    nemá, zůstává vidět a vypnout jde (D6);
 *  - nový seznam musí projít resolverem — chybou jsou jen hlášky, které
 *    přidáním modulu **přibyly**; co resolver hlásí už nad současným
 *    seznamem, je varování;
 *  - zapnutím smí nově přibýt jen zapínaný modul, doplňky a moduly
 *    z dalších kořenů. Modul hlavního repozitáře, který doplněk není, musí
 *    být ve zdroji dat aktivní už předtím — přichází s instalačním modulem
 *    (**předpoklad**, #216 D1). Bez splněného předpokladu se modul nenabízí
 *    a zapnout nejde (D2); zapnutý zůstává vidět a vypnout jde (D3);
 *  - modul s `offer: none` ({@see AddonOffer}, #216 D5) spravuje jen konzole:
 *    v kanálu aplikace ({@see AddonChannel::App}) se vypnutý nenabízí
 *    a zapnout, vypnout ani dokončit ho nejde (`notOffered`); zapnutý je
 *    vidět jako spravovaný. Posuzuje se jen měněný modul, ne jeho
 *    závislosti. Kanál konzole pole neomezuje;
 *  - vypnout jde jen modul uvedený přímo v `modules`, mimo `install.*`,
 *    který žádný jiný aktivní modul nepotřebuje.
 *
 * Třída jen počítá: `config/main.json` nečte opakovaně ani nezapisuje.
 */
final class DataSourceAddons
{
    public const string STATE_DISABLED = 'disabled';
    public const string STATE_ENABLED = 'enabled';
    public const string STATE_DEPENDENCY = 'dependency';

    /** @var array<string, ModuleDefinition> */
    private readonly array $definitions;

    /** @var list<string> */
    private readonly array $direct;

    /**
     * Aktivní moduly a hlášky resolveru nad současným seznamem — počítají se
     * jednou, přehled i pravidla se na ně ptají opakovaně.
     *
     * @var array{0: array<string, ModuleDefinition>, 1: list<string>}|null
     */
    private ?array $current = null;

    /**
     * @param iterable<ModuleDefinition> $definitions všechny dostupné moduly (všechny kořeny)
     * @param iterable<mixed> $direct                 `modules` z `config/main.json`
     * @param ModulePolicy $policy                    politika modulů serveru
     * @param string $dsId                            ID zdroje dat, pro který politika platí
     */
    public function __construct(
        iterable $definitions,
        iterable $direct,
        private readonly ModulePathResolver $resolver,
        private readonly ModulePolicy $policy,
        private readonly string $dsId,
    ) {
        $byId = [];
        foreach ($definitions as $definition) {
            $byId[$definition->id] = $definition;
        }
        $this->definitions = $byId;

        $ids = [];
        foreach ($direct as $moduleId) {
            if (is_string($moduleId) && !in_array($moduleId, $ids, true)) {
                $ids[] = $moduleId;
            }
        }
        $this->direct = $ids;
    }

    /**
     * @throws \RuntimeException nečitelný `main.json`
     * @throws \Throwable        definice modulů nejdou načíst
     */
    public static function forDataSource(string $dsDir, ModulePathResolver $resolver, ModulePolicy $policy): self
    {
        $config = new DataSourceConfig($dsDir);
        return new self(
            ModuleLoader::loadAllModules($resolver),
            $config->getModules(),
            $resolver,
            $policy,
            $config->getId(),
        );
    }

    /**
     * Tatáž služba nad jiným seznamem přímých modulů — plán několika zapnutí
     * po sobě ({@see AddonPlan::$modules} jednoho je výchozí stav dalšího;
     * kontrola doplňků datové sady, #224 U2). Nic nezapisuje.
     *
     * @param list<string> $direct
     */
    public function withDirect(array $direct): self
    {
        return new self(array_values($this->definitions), $direct, $this->resolver, $this->policy, $this->dsId);
    }

    /** @return list<string> ID aktivních modulů v pořadí resolveru (závislost před závislým) */
    public function activeIds(): array
    {
        return array_keys($this->current()[0]);
    }

    /** @return list<string> přímé moduly zdroje dat, bez opakování */
    public function direct(): array
    {
        return $this->direct;
    }

    public function definition(string $id): ?ModuleDefinition
    {
        return $this->definitions[$id] ?? null;
    }

    /**
     * Přehled modulů zdroje dat: klíče `direct`, `active`, `availableAddons`,
     * `availableExtraModules` a `errors` jsou kontrakt `ds-module list --json`
     * (docs/cli.md); `addons` je navíc pro stránku Doplňky — doplňky ze všech
     * kořenů se stavem. Neaktivní modul, který zdroj dat podle politiky
     * serveru zapnout nesmí (#201 D4) nebo kterému chybí předpoklad
     * (#216 D2), v dostupných ani v `addons` není; v kanálu aplikace ani
     * neaktivní modul s `offer: none` (#216 D5). `managed` = modul spravuje
     * správce serveru z konzole (`offer: none`).
     *
     * @return array{
     *     direct: list<string>,
     *     active: list<array{id: string, name: string, kind: string, direct: bool, extraRoot: bool}>,
     *     availableAddons: list<array{id: string, name: string, description: ?string, offer: string, extraRoot: bool}>,
     *     availableExtraModules: list<array{id: string, name: string, description: ?string, offer: string}>,
     *     errors: list<string>,
     *     addons: list<array{id: string, definition: ModuleDefinition, state: string, requiredBy: list<string>, extraRoot: bool, managed: bool}>,
     * }
     */
    public function snapshot(AddonChannel $channel): array
    {
        [$active, $errors] = $this->current();

        $activeRows = [];
        foreach ($active as $module) {
            $activeRows[] = [
                'id' => $module->id,
                'name' => $module->name,
                'kind' => $module->kind->value,
                'direct' => in_array($module->id, $this->direct, true),
                'extraRoot' => !$this->resolver->isInMainRoot($module->id),
            ];
        }
        usort($activeRows, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

        // Dostupné = neaktivní a zapnutelné: doplňky, a moduly z dalších
        // kořenů (doplněk z dalšího kořene je jen mezi doplňky; instalační
        // modul zapnout nejde).
        $definitions = $this->definitions;
        ksort($definitions, SORT_STRING);

        $availableAddons = [];
        $availableExtra = [];
        $addons = [];
        foreach ($definitions as $id => $module) {
            $extraRoot = !$this->resolver->isInMainRoot($id);
            if (!isset($active[$id]) && !$this->permitted($module)) {
                continue;
            }
            if (!isset($active[$id]) && !self::offered($module, $channel)) {
                continue;
            }
            // Předpoklad se počítá jen modulu, který by se jinak nabídl.
            if (
                !isset($active[$id])
                && $module->kind !== ModuleKind::Install
                && ($module->kind === ModuleKind::Addon || $extraRoot)
                && $this->missingPrerequisites($id) !== []
            ) {
                continue;
            }

            if ($module->kind === ModuleKind::Addon) {
                $isActive = isset($active[$id]);
                $isDirect = in_array($id, $this->direct, true);
                $addons[] = [
                    'id' => $id,
                    'definition' => $module,
                    'state' => !$isActive
                        ? self::STATE_DISABLED
                        : ($isDirect ? self::STATE_ENABLED : self::STATE_DEPENDENCY),
                    'requiredBy' => $isActive ? self::dependentsOf($id, $active) : [],
                    'extraRoot' => $extraRoot,
                    'managed' => $module->offer === AddonOffer::None,
                ];
            }

            if (isset($active[$id]) || $module->kind === ModuleKind::Install) {
                continue;
            }
            $row = [
                'id' => $id,
                'name' => $module->name,
                'description' => $module->description,
                'offer' => $module->offer->value,
            ];
            if ($module->kind === ModuleKind::Addon) {
                $availableAddons[] = $row + ['extraRoot' => $extraRoot];
            } elseif ($extraRoot) {
                $availableExtra[] = $row;
            }
        }

        return [
            'direct' => $this->direct,
            'active' => $activeRows,
            'availableAddons' => $availableAddons,
            'availableExtraModules' => $availableExtra,
            'errors' => $errors,
            'addons' => $addons,
        ];
    }

    /**
     * Smí se modul zapnout a jak bude seznam vypadat.
     *
     * @throws AddonRuleException `notFound`, `notOffered`, `installModule`,
     *     `coreModule`, `notAllowed`, `alreadyActive`, `wouldNotResolve`,
     *     `missingPrerequisite`
     */
    public function planEnable(string $id, AddonChannel $channel): AddonPlan
    {
        $module = $this->definitions[$id] ?? null;
        if ($module === null) {
            throw new AddonRuleException(AddonRuleException::NOT_FOUND, $id);
        }
        $this->guardOffered($id, $channel);
        if ($module->kind === ModuleKind::Install) {
            throw new AddonRuleException(AddonRuleException::INSTALL_MODULE, $id);
        }
        if ($module->kind === ModuleKind::Core && $this->resolver->isInMainRoot($id)) {
            throw new AddonRuleException(AddonRuleException::CORE_MODULE, $id);
        }
        if (!$this->permitted($module)) {
            throw new AddonRuleException(AddonRuleException::NOT_ALLOWED, $id);
        }

        [$active, $currentErrors] = $this->current();
        if (isset($active[$id])) {
            throw new AddonRuleException(
                AddonRuleException::ALREADY_ACTIVE,
                $id,
                direct: in_array($id, $this->direct, true),
            );
        }

        // Nový seznam musí projít resolverem — chybějící závislost nebo
        // cyklus = chyba. Chybou jsou jen hlášky, které přidáním modulu
        // přibyly: co resolver hlásí už nad současným seznamem (přímo
        // uvedený modul, který v žádném kořeni není), zapnutí nebrání.
        $modules = [...$this->direct, $id];
        $errors = [];
        $this->resolve($modules, $errors);
        $added = self::addedErrors($errors, $currentErrors);
        if ($added !== []) {
            throw new AddonRuleException(AddonRuleException::WOULD_NOT_RESOLVE, $id, messages: $added);
        }

        // Doplněk jádro do zdroje dat nepřináší (#216 D1, D2).
        $prerequisites = $this->missingPrerequisites($id);
        if ($prerequisites !== []) {
            throw new AddonRuleException(AddonRuleException::MISSING_PREREQUISITE, $id, prerequisites: $prerequisites);
        }

        return new AddonPlan(AddonPlan::ENABLE, $id, $modules, warnings: $currentErrors);
    }

    /**
     * Smí se modul vypnout, jak bude seznam vypadat a které moduly tím
     * přestanou být aktivní (pro kontroly před vypnutím, #178 D10).
     *
     * @throws AddonRuleException `notOffered`, `installModule`, `notEnabled`,
     *     `notDirect`, `requiredBy`
     */
    public function planDisable(string $id, AddonChannel $channel): AddonPlan
    {
        $this->guardOffered($id, $channel);
        if (str_starts_with($id, 'install.')) {
            throw new AddonRuleException(AddonRuleException::INSTALL_MODULE, $id);
        }

        [$active] = $this->current();

        if (!in_array($id, $this->direct, true)) {
            if (isset($active[$id])) {
                throw new AddonRuleException(
                    AddonRuleException::NOT_DIRECT,
                    $id,
                    requiredBy: self::dependentsOf($id, $active),
                );
            }
            throw new AddonRuleException(AddonRuleException::NOT_ENABLED, $id);
        }

        $remaining = array_values(array_filter($this->direct, static fn (string $m): bool => $m !== $id));
        $remainingErrors = [];
        $stillActive = $this->resolve($remaining, $remainingErrors);
        if (isset($stillActive[$id])) {
            throw new AddonRuleException(
                AddonRuleException::REQUIRED_BY,
                $id,
                requiredBy: self::dependentsOf($id, $stillActive),
            );
        }

        $deactivated = [];
        foreach ($active as $activeId => $module) {
            if (!isset($stillActive[$activeId])) {
                $deactivated[] = $module;
            }
        }

        return new AddonPlan(AddonPlan::DISABLE, $id, $remaining, deactivated: $deactivated);
    }

    /**
     * Smí se dokončit nedokončená změna modulu (`ds-module finish`, tlačítko
     * Dokončit). Dokončení pravidla nemá — hlídá se jen kanál: změnu modulu
     * s `offer: none` dokončí konzole nebo další `ds-upgrade` (#216 D5).
     * Modul, jehož definice zmizela, dokončit jde.
     *
     * @throws AddonRuleException `notOffered`
     */
    public function planFinish(string $id, AddonChannel $channel): AddonPlan
    {
        $this->guardOffered($id, $channel);
        return new AddonPlan(AddonPlan::FINISH, $id, $this->direct);
    }

    /** @throws AddonRuleException `notOffered` — modul z aplikace měnit nejde (#216 D5) */
    private function guardOffered(string $id, AddonChannel $channel): void
    {
        $module = $this->definitions[$id] ?? null;
        if ($module !== null && !self::offered($module, $channel)) {
            throw new AddonRuleException(AddonRuleException::NOT_OFFERED, $id);
        }
    }

    /** Smí kanál modul měnit a nabízet (#216 D5)? Konzole vždy. */
    private static function offered(ModuleDefinition $module, AddonChannel $channel): bool
    {
        return $channel === AddonChannel::Console || $module->offer !== AddonOffer::None;
    }

    /** Smí zdroj dat modul podle politiky serveru zapnout (#201 D4)? */
    private function permitted(ModuleDefinition $module): bool
    {
        return $this->policy->permits($module, $this->resolver->isInMainRoot($module->id), $this->dsId);
    }

    /**
     * Chybějící předpoklady modulu (#216 D1, D2): moduly, které by jeho
     * zapnutím nově přibyly, přibýt nesmějí a **přímo** na nich závisí modul,
     * který přibýt smí — hranice, ne celý uzávěr (Evidence tržeb na hostingu
     * → jen `docs.core`, ne jedenáct modulů pod ním).
     *
     * Přibýt smí zapínaný modul, doplněk a modul z dalšího kořene; modul
     * hlavního repozitáře, který doplněk není, musí být aktivní už předtím.
     *
     * @return list<string> seřazená ID, prázdné = předpoklady splněné
     */
    private function missingPrerequisites(string $id): array
    {
        [$active] = $this->current();
        $errors = [];
        $added = array_diff_key($this->resolve([...$this->direct, $id], $errors), $active);

        $missing = [];
        foreach ($added as $module) {
            if (!$this->mayBeAdded($module, $id)) {
                continue;
            }
            foreach ($module->dependencies as $dependencyId) {
                if (isset($added[$dependencyId]) && !$this->mayBeAdded($added[$dependencyId], $id)) {
                    $missing[$dependencyId] = true;
                }
            }
        }

        $ids = array_keys($missing);
        sort($ids, SORT_STRING);
        return $ids;
    }

    /** Smí modul zapnutím modulu `$enabledId` nově přibýt mezi aktivní (#216 D1)? */
    private function mayBeAdded(ModuleDefinition $module, string $enabledId): bool
    {
        return $module->id === $enabledId
            || $module->kind === ModuleKind::Addon
            || !$this->resolver->isInMainRoot($module->id);
    }

    /**
     * Aktivní moduly a hlášky resolveru nad současným seznamem.
     *
     * @return array{0: array<string, ModuleDefinition>, 1: list<string>}
     */
    private function current(): array
    {
        if ($this->current === null) {
            $errors = [];
            $this->current = [$this->resolve($this->direct, $errors), $errors];
        }
        return $this->current;
    }

    /**
     * Hlášky resolveru, které v novém seznamu přibyly proti současnému.
     * Počítá výskyty: stejná hláška podruhé (nový modul závisí na modulu,
     * který chybí už dnes) je nová chyba.
     *
     * @param list<string> $errors hlášky nad novým seznamem
     * @param list<string> $known  hlášky nad současným seznamem
     * @return list<string>
     */
    private static function addedErrors(array $errors, array $known): array
    {
        foreach ($known as $error) {
            $index = array_search($error, $errors, true);
            if ($index !== false) {
                unset($errors[$index]);
            }
        }
        return array_values($errors);
    }

    /**
     * Aktivní moduly pro daný seznam přímých modulů v pořadí resolveru
     * (závislost před závislým), klíč = ID.
     *
     * @param list<string> $direct
     * @param list<string> $errors chyby resolveru (neznámý modul, cyklus)
     * @return array<string, ModuleDefinition>
     */
    private function resolve(array $direct, array &$errors): array
    {
        $active = [];
        foreach (ModuleResolver::resolve(array_values($this->definitions), $direct, $errors) as $module) {
            $active[$module->id] = $module;
        }
        return $active;
    }

    /**
     * Aktivní moduly, které modul přímo potřebují.
     *
     * @param array<string, ModuleDefinition> $active
     * @return list<string>
     */
    private static function dependentsOf(string $id, array $active): array
    {
        $dependents = [];
        foreach ($active as $module) {
            if (in_array($id, $module->dependencies, true)) {
                $dependents[] = $module->id;
            }
        }
        sort($dependents, SORT_STRING);
        return $dependents;
    }
}
