<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\SettingsDiff;
use Shipard\Module\Imports\Core\Connector\SettingProposal;

/**
 * Čte, co oblasti chybí mimo mapu ({@see StandardPlan}, #185 D84): ptá se
 * plničů oblasti podle jejího způsobu a porovná `modeParameters` se
 * současným nastavením. Jen čte — volá se při každém čtení stavu plánu,
 * plniče proto odpovídají jedním dotazem na tabulku.
 */
final class StandardReader
{
    private readonly StandardFills $fills;
    private ?StandardContext $context = null;

    /** @param StandardFills|null $fills registr plničů; `null` = výchozí (testy dávají plniče nad vlastním seedem) */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly ?DataSourceConfig $dsConfig,
        ?StandardFills $fills = null,
    ) {
        $this->fills = $fills ?? StandardFills::default();
    }

    public function fills(): StandardFills
    {
        return $this->fills;
    }

    /** Kontext plničů — aktivní moduly se čtou jednou. */
    public function context(): StandardContext
    {
        return $this->context ??= $this->dsConfig === null
            ? new StandardContext($this->db)
            : StandardContext::forDataSource($this->db, $this->dsConfig);
    }

    /**
     * Co oblasti v jejím způsobu chybí; `null` = způsob nedoplňuje výchozí
     * data ani nenastavuje parametry.
     */
    public function read(PlanArea $area, AreaMode $mode): ?StandardPlan
    {
        $ids = $area->fills($mode);
        $parameters = $area->modeParametersOf($mode);
        if ($ids === [] && $parameters === []) {
            return null;
        }
        $fills = [];
        foreach ($ids as $id) {
            $fills[$id] = $this->fills->get($id)->missing($this->context());
        }
        return new StandardPlan($fills, $parameters === [] ? null : $this->parameters($parameters));
    }

    /**
     * Klíče, které mají výchozí data oblasti (#185 D91) — klíče jejího
     * **vlastního plniče**. Plniče `ensure` se neptá: běží až po plánu
     * z mapy, takže „založit“ na jejich klíč konflikt nedá a záznam ze
     * zdroje má přednost. Oblast bez plniče a plnič bez {@see StandardKeys}
     * dávají prázdný seznam.
     *
     * @return list<string>
     */
    public function keysOf(PlanArea $area): array
    {
        $fill = $area->standard === null ? null : $this->fills->get($area->standard);
        return $fill instanceof StandardKeys ? $fill->keys($this->context()) : [];
    }

    /**
     * Parametry způsobu proti současnému nastavení — hodnota plánu je
     * „návrh“, pravidla jsou tatáž jako u oblasti `settings`.
     *
     * @param array<string, string|int|bool> $wanted klíč → hodnota
     */
    private function parameters(array $wanted): SettingsDiff
    {
        $proposals = [];
        foreach ($wanted as $key => $value) {
            $proposals[] = new SettingProposal($key, $value, 'conversion plan');
        }
        // Vždy čerstvě — hodnotu mohl v téže transakci zapsat Převést.
        return SettingsDiff::fromSource(array_keys($wanted), $proposals, (new SettingsStore($this->db))->getMany(array_keys($wanted)));
    }
}
