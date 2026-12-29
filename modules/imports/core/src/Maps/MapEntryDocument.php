<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Auth\CurrentUser;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\ValidationResult;
use Shipard\Module\Core\Exchange\Resolve\ReferenceException;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\MapDefinition;

/**
 * Položka mapy uložená z formuláře (#185 D23, task U7): **ruční rozhodnutí
 * člověka**. Změna akce nebo cíle položku rovnou schválí
 * (`proposed_by = user`, `state = approved`) — i akci „založit“: rozhodnutí
 * do cíle nezapisuje, záznam vznikne až akcí Převést (D68).
 * Uložení beze změny akce i cíle rozhodnutí nemění.
 *
 * **Vstupy založení** (D127) posílá formulář jako virtuální pole
 * `_input_<sloupec>` ({@see CreateInputs}); dokument je u akce „založit“
 * ověří proti definici mapy od konektoru, složí do sloupce `create_inputs`
 * a z ukládaných dat vyjme. Změna vstupu u „založit“ je rozhodnutí; jiná
 * akce vstupy maže.
 *
 * Obnova map a akce záznamu zapisují mimo dokument přes {@see MapStore}.
 */
class MapEntryDocument extends MapsDocument
{
    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();
        $stored = $this->stored(MapStore::ENTRIES, $data);
        if ($stored === null) {
            $this->refuseInsert($result);
            return $result;
        }

        $action = EntryAction::tryFrom((string) self::effective($data, $stored, 'action'));
        $target = self::effective($data, $stored, 'target_ref');
        if (!self::decides($data, $stored)) {
            self::dropInputFields($data);
            return $result;
        }
        if ($action === null) {
            $result->addError('action', 'Vyber, co se s hodnotou stane.', 'required');
            return $result;
        }

        if ($action === EntryAction::Map) {
            if ($target === null) {
                $result->addError('target_ref', 'U akce „Převést na cíl“ je cíl povinný.', 'required');
                return $result;
            }
            $map = $this->stored(MapStore::MAPS, ['id' => $stored['map']]);
            $this->checkTarget($result, 'target_ref', (string) ($map['target_table'] ?? ''), $target);
        } elseif ($action === EntryAction::Create) {
            $problem = EntryDecisions::createProblem($stored);
            if (!$this->allowsCreate((int) $stored['map'])) {
                // Oblast plněná ručně (#185 D86, D91).
                $result->addError(
                    'action',
                    'V oblasti plněné ručně se nezakládá — zmapuj na existující záznam, nebo nepřeváděj.',
                    'create_not_built',
                );
            } elseif ($problem !== null) {
                $result->addError(
                    'action',
                    $problem[0] === 'create.noValues'
                        ? 'Tuhle hodnotu v cíli založit nejde — konektor k ní nedodal údaje.'
                        : 'Tuhle hodnotu v cíli založit nejde — její klíč ve zdroji se nevejde do původu záznamu.',
                    'create_unavailable',
                );
            } else {
                $this->checkInputs($result, $data, $stored);
            }
        }
        return $result;
    }

    /**
     * Vstupy založení proti definici mapy (D127); chyba jde k poli vstupu.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $stored
     */
    private function checkInputs(ValidationResult $result, array $data, array $stored): void
    {
        $map = $this->stored(MapStore::MAPS, ['id' => $stored['map']]);
        $definition = $map === null ? null : $this->definitionOf($map);
        $targets = $this->targets();
        if ($definition === null || $targets === null) {
            // Bez konektoru nejde říct, jaké vstupy mapa chce.
            $result->addError(
                'action',
                'Tuhle hodnotu teď v cíli založit nejde — konektor zdroje není dostupný.',
                'create_unavailable',
            );
            return;
        }
        $inputs = CreateInputs::merged(CreateInputs::stored($stored), CreateInputs::submitted($data));
        foreach (CreateInputs::problems($definition, $inputs, $targets, $this->config) as $column => $code) {
            $name = ConvertTelling::columnName($targets->tables(), $definition->targetTable, $column);
            $result->addError(CreateInputs::field($column), match ($code) {
                CreateInputs::REQUIRED => "Doplň {$name}.",
                CreateInputs::INVALID => "Hodnota pole {$name} není v nabídce.",
                CreateInputs::UNKNOWN => "Vstup {$column} mapa nemá.",
                ReferenceException::NOT_FOUND => "Záznam {$inputs[$column]} v cílové tabulce neexistuje.",
                ReferenceException::AMBIGUOUS => "Záznam {$inputs[$column]} není jednoznačný — v cílové tabulce je víc takových záznamů.",
                default => 'Odkaz se zadává přirozeným klíčem záznamu se zavináčem, například @B1.',
            }, $code);
        }
    }

    /**
     * Definice mapy od konektoru zdroje převodu; `null` = konektor není k dispozici.
     *
     * @param array<string, mixed> $map řádek mapy
     */
    private function definitionOf(array $map): ?MapDefinition
    {
        if ($this->db === null) {
            return null;
        }
        $kind = (new MapStore(new DataSourceConnection($this->db)))->sourceKindOf((int) $map['id']);
        return $kind === null ? null : ImportConnectors::fromConfig($this->config)->map($kind, (string) ($map['map_id'] ?? ''));
    }

    /** @param array<string, mixed> $data */
    private static function dropInputFields(array &$data): void
    {
        foreach (array_keys($data) as $key) {
            if (str_starts_with((string) $key, CreateInputs::FIELD_PREFIX)) {
                unset($data[$key]);
            }
        }
    }

    public function beforeSave(array &$data, ?array $originalData = null): void
    {
        $decides = $originalData !== null && self::decides($data, $originalData);
        $submitted = CreateInputs::submitted($data);
        self::dropInputFields($data);
        if ($originalData === null) {
            return;
        }
        $data['updated'] = self::now();
        if (!$decides) {
            return;
        }

        $action = EntryAction::from((string) self::effective($data, $originalData, 'action'));
        // Vstupy patří jen k „založit“ — jiná akce je maže (D127).
        $inputs = $action === EntryAction::Create ? CreateInputs::merged(CreateInputs::stored($originalData), $submitted) : [];
        $data[CreateInputs::COLUMN] = $inputs === []
            ? null
            : json_encode($inputs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $data['action'] = $action->value;
        if ($action !== EntryAction::Create) {
            // Klíč od člověka patří jen k „založit“ (#225 D12).
            $data[MapStore::CREATE_KEY] = null;
        }
        $data['target_ref'] = $action === EntryAction::Map ? self::effective($data, $originalData, 'target_ref') : null;
        $data['proposed_by'] = EntryProposer::User->value;
        $data['reason'] = null;
        $data['state'] = EntryState::Approved->value;
        $data['approved_by'] = CurrentUser::id();
        $data['approved_at'] = self::now();
    }

    /**
     * Rozhodnutí z formuláře mění, které položky odkazovaných map převod
     * potřebuje (#225 D4) — přepočet v transakci uložení. Mapa oblasti bez
     * odkazů nic nepřepočítává.
     */
    public function afterPersist(array $data): void
    {
        if ($this->db === null || !isset($data['id'])) {
            return;
        }
        $db = new DataSourceConnection($this->db);
        $store = new MapStore($db);
        $entry = $store->entry((int) $data['id']);
        $map = $entry === null ? null : $store->map((int) $entry['map']);
        $plan = ConversionPlan::fromConfig($this->config);
        $area = $map === null ? null : $plan->area((string) ($map['area'] ?? ''));
        if ($area === null || ($area->references === [] && $area->treeColumn === null)) {
            return;
        }
        (new NeededEntries($db, $plan, ImportConnectors::fromConfig($this->config)))->recompute((int) $map['source']);
    }

    /** Smí položka mapy dostat schválené „založit“ ({@see MapStore::allowsCreate()})? */
    private function allowsCreate(int $mapId): bool
    {
        return $this->db === null
            || (new MapStore(new DataSourceConnection($this->db)))->allowsCreate($mapId, ConversionPlan::fromConfig($this->config));
    }

    /** Mění uložení akci, cíl nebo — u „založit“ — vstupy založení položky? */
    private static function decides(array $data, array $stored): bool
    {
        foreach (['action', 'target_ref'] as $column) {
            if (array_key_exists($column, $data) && self::effective($data, $stored, $column) !== self::effective([], $stored, $column)) {
                return true;
            }
        }
        $submitted = CreateInputs::submitted($data);
        if ($submitted === null || self::effective($data, $stored, 'action') !== EntryAction::Create->value) {
            return false;
        }
        $before = CreateInputs::stored($stored);
        return CreateInputs::merged($before, $submitted) !== $before;
    }
}
