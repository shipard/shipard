<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Utils\IdGenerator;

/**
 * Politika modulů serveru (#201 D1–D6): které moduly smí který zdroj dat
 * zapnout. Sekce `modulePolicy` v `server.json`:
 *
 *   {"allow": {"<id modulu>": ["<id zdroje dat>", …] | ["*"]}}
 *
 * Politice podléhá jen modul z dalšího kořene a doplněk hlavního repozitáře
 * s příznakem `restricted` — říká to jen {@see self::governs()}. Takový modul
 * je bez výslovného povolení nedostupný (D1).
 *
 * **Fail-closed** (D2): chybějící sekce i sekce v jiném tvaru znamenají „nic
 * povoleno“. Neplatná sekce nikdy nevyhazuje — popis chyb nese
 * {@see self::problems()} a hlásí ho `doctor`; aplikace ani `ds-upgrade` se
 * kvůli ní nezastaví. Platná část neplatné sekce se nepoužije.
 *
 * Třída jen počítá. Pravidlo zapnutí uplatňuje {@see DataSourceAddons},
 * sekci zapisuje jen `shpd-server module-policy`.
 */
final readonly class ModulePolicy
{
    /** Místo ID zdroje dat: všechny zdroje dat serveru. */
    public const string ANY = '*';

    /**
     * @param array<string, list<string>> $allow id modulu → ID zdrojů dat, nebo [`*`]
     * @param list<string> $problems
     */
    private function __construct(
        private array $allow,
        private array $problems,
    ) {
    }

    /** Politika, která nic nepovoluje (server bez čitelného `server.json`). */
    public static function none(): self
    {
        return new self([], []);
    }

    /** @param ServerConfig $config už načtená konfigurace serveru */
    public static function fromServerConfig(ServerConfig $config): self
    {
        return self::fromArray($config->getModulePolicy());
    }

    /** @param mixed $section surová sekce `modulePolicy`; `null` = chybí */
    public static function fromArray(mixed $section): self
    {
        if ($section === null) {
            return self::none();
        }
        if (!is_array($section)) {
            return new self([], ['modulePolicy must be an object {"allow": {…}}']);
        }

        $problems = [];
        foreach (array_keys($section) as $key) {
            if ($key !== 'allow') {
                $problems[] = "modulePolicy: unknown key '{$key}'";
            }
        }

        $allow = [];
        $raw = array_key_exists('allow', $section) ? $section['allow'] : [];
        if (!is_array($raw)) {
            $problems[] = 'modulePolicy.allow must be an object {"<module id>": ["<data source id>", …]}';
            $raw = [];
        }
        foreach ($raw as $moduleId => $dataSources) {
            if (!is_string($moduleId) || preg_match(ModuleDefinition::ID_PATTERN, $moduleId) !== 1) {
                $problems[] = "modulePolicy.allow: '{$moduleId}' is not a module id (<group>.<module>)";
                continue;
            }
            $problem = self::listProblem($dataSources);
            if ($problem !== null) {
                $problems[] = "modulePolicy.allow.{$moduleId}: {$problem}";
                continue;
            }
            $allow[$moduleId] = array_values(array_unique($dataSources));
        }

        if ($problems !== []) {
            return new self([], $problems);
        }
        ksort($allow, SORT_STRING);
        return new self($allow, []);
    }

    /**
     * Podléhá modul politice? Jediné místo tohoto pravidla (D1). Instalační
     * modul nepodléhá nikdy — volí ho správce serveru v `ds-create` (D5).
     */
    public function governs(ModuleDefinition $module, bool $inMainRoot): bool
    {
        if ($module->kind === ModuleKind::Install) {
            return false;
        }
        return !$inMainRoot || ($module->kind === ModuleKind::Addon && $module->restricted);
    }

    /** Je modul zdroji dat výslovně povolený? Zda politice podléhá, se tu neposuzuje. */
    public function allows(string $moduleId, string $dsId): bool
    {
        $dataSources = $this->allow[$moduleId] ?? [];
        return in_array(self::ANY, $dataSources, true) || in_array($dsId, $dataSources, true);
    }

    /** Smí zdroj dat modul zapnout — politice nepodléhá, nebo ho má povolený. */
    public function permits(ModuleDefinition $module, bool $inMainRoot, string $dsId): bool
    {
        return !$this->governs($module, $inMainRoot) || $this->allows($module->id, $dsId);
    }

    /** @return array<string, list<string>> id modulu → ID zdrojů dat, nebo [`*`]; podle ID modulu */
    public function allowed(): array
    {
        return $this->allow;
    }

    /** @return list<string> co je v sekci špatně, anglicky; prázdné = sekce je platná nebo chybí */
    public function problems(): array
    {
        return $this->problems;
    }

    /** @return string|null popis chyby seznamu zdrojů dat, `null` = v pořádku */
    private static function listProblem(mixed $dataSources): ?string
    {
        if (!is_array($dataSources) || !array_is_list($dataSources)) {
            return 'must be a list of data source ids or ["*"]';
        }
        foreach ($dataSources as $dsId) {
            if (!is_string($dsId) || ($dsId !== self::ANY && preg_match(IdGenerator::ID_PATTERN, $dsId) !== 1)) {
                return json_encode($dsId, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)
                    . ' is not a data source id (xxxx-xxxx-xxxx-xxxx) or "*"';
            }
        }
        if (in_array(self::ANY, $dataSources, true) && count(array_unique($dataSources)) > 1) {
            return '"*" cannot be combined with data source ids';
        }
        return null;
    }
}
