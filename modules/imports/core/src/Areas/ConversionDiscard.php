<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\NestedTransaction;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SourceState;

/**
 * **Zahození rozhodnutí převodu** (#196 D148, D149) — jediné místo, které
 * ví, co jsou rozhodnutí převodu, a které je maže. Vrátí zdroj převodu do
 * stavu hned po načtení snímku:
 *
 * - mapy zdroje i s položkami — rozhodnutí člověka, návrhy obnovy i AI,
 *   vstupy založení ({@see MapStore::deleteMapsOf()}),
 * - evidence oblastí — způsob plnění, návrh způsobu, Hotovo, čas převodu
 *   a nálezy ({@see AreaStore::resetAll()}; nejvýš jeden otevřený zdroj,
 *   D75, proto všechny řádky),
 * - první převáděný rok zdroje ({@see RawRegistry::clearFirstYear()}),
 * - rozsah převodu a začátek používaného období ({@see RawRegistry::clearScope()},
 *   #225 D6) — zdroj je zase ve stavu „rozsah nikdo nevybral“,
 * - parametry Nastavení, které plán převádí oblastmi `settings` a nastavuje
 *   podle způsobu (`modeParameters`) — jen ty, které mají hodnotu.
 *
 * Snímky a přílohy, párování zdroje, evidence úloh, uživatelé, ostatní
 * nastavení zdroje dat ani AI se nemění. Data zdroje dat tahle třída
 * nemaže — to dělá reset v úloze Začít od začátku. Všechno v jedné
 * transakci: chyba uprostřed vrátí vše.
 */
final class ConversionDiscard
{
    private readonly MapStore $maps;
    private readonly AreaStore $areas;
    private readonly RawRegistry $registry;
    private readonly SettingsStore $settings;

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly ConversionPlan $plan,
        ?SettingsStore $settings = null,
    ) {
        $this->maps = new MapStore($db);
        $this->areas = new AreaStore($db);
        $this->registry = new RawRegistry($db);
        $this->settings = $settings ?? new SettingsStore($db);
    }

    /**
     * Co by se zahodilo — jen čtení.
     *
     * @throws \RuntimeException zdroj v evidenci není
     */
    public function plan(int $sourceId): DiscardPlan
    {
        $source = $this->source($sourceId);
        $maps = $this->maps->discardCounts($sourceId);
        $areas = $this->areas->discardCounts();
        return new DiscardPlan(
            $maps['maps'],
            $maps['entries'],
            $maps['approved'],
            $maps['aiProposals'],
            $areas['decided'],
            $areas['locked'],
            self::firstYearOf($source),
            $this->presentSettings(),
            SourceScope::ofSource($source)->choices,
        );
    }

    /**
     * Zahodí rozhodnutí v jedné transakci. Maže klíče Nastavení, které
     * vyjmenoval plán — ty, o kterých se mluvilo v dialogu nebo výpisu.
     *
     * @throws \RuntimeException zdroj v evidenci není, nebo je zamčený
     */
    public function execute(int $sourceId, DiscardPlan $plan): DiscardResult
    {
        $source = $this->source($sourceId);
        if ((string) ($source['state'] ?? '') === SourceState::Locked->value) {
            throw new \RuntimeException("Import source {$source['code']} is locked — its conversion is closed.");
        }
        return NestedTransaction::run($this->db->getDibiConnection(), function () use ($sourceId, $source, $plan): DiscardResult {
            $counts = $this->maps->discardCounts($sourceId);
            $deleted = $this->maps->deleteMapsOf($sourceId);
            $areas = $this->areas->resetAll();
            $this->registry->clearFirstYear($sourceId);
            // Rozsah převodu a používané období (#225 D6) jsou rozhodnutí také.
            $this->registry->clearScope($sourceId);
            $cleared = 0;
            foreach ($this->settings->getMany($plan->settings) as $key => $value) {
                if ($value !== null) {
                    $cleared++;
                }
                $this->settings->delete((string) $key);
            }
            return new DiscardResult(
                $deleted['maps'],
                $deleted['entries'],
                $counts['aiProposals'],
                $areas,
                self::firstYearOf($source) !== null,
                $cleared,
                SourceScope::ofSource($source)->isChosen(),
            );
        });
    }

    /**
     * Klíče Nastavení, které plán převodu spravuje — parametry oblastí
     * `settings` a parametry podle způsobu všech oblastí — a mají hodnotu.
     *
     * @return list<string>
     */
    private function presentSettings(): array
    {
        $keys = $this->plan->settingKeys();
        foreach ($this->plan->areas() as $area) {
            foreach ($area->modeParameters as $parameters) {
                array_push($keys, ...array_keys($parameters));
            }
        }
        $keys = array_values(array_unique($keys));
        if ($keys === []) {
            return [];
        }
        $present = [];
        foreach ($this->settings->getMany($keys) as $key => $value) {
            if ($value !== null) {
                $present[] = (string) $key;
            }
        }
        return $present;
    }

    /** @return array<string, mixed> */
    private function source(int $sourceId): array
    {
        return $this->registry->source($sourceId)
            ?? throw new \RuntimeException("Import source {$sourceId} is not registered in this data source.");
    }

    /** @param array<string, mixed> $source */
    private static function firstYearOf(array $source): ?string
    {
        $year = $source['first_fiscal_year'] ?? null;
        return is_string($year) && $year !== '' ? $year : null;
    }
}
