<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Auth\CurrentUser;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\ValidationResult;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;

/**
 * Položka mapy uložená z formuláře (#185 D23, task U7): **ruční rozhodnutí
 * člověka**. Změna akce nebo cíle položku rovnou schválí
 * (`proposed_by = user`, `state = approved`) — i akci „založit“: rozhodnutí
 * do cíle nezapisuje, záznam vznikne až akcí Převést (D68).
 * Uložení beze změny akce i cíle rozhodnutí nemění.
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
            if (!$this->createsFromMap((int) $stored['map'])) {
                // Oblast plněná ručně nebo výchozími daty Shipardu (#185 D86).
                $result->addError(
                    'action',
                    'V oblasti, kterou plní ručně nebo výchozí data, se nezakládá — zmapuj na existující záznam, nebo nepřeváděj.',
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
            }
        }
        return $result;
    }

    public function beforeSave(array &$data, ?array $originalData = null): void
    {
        if ($originalData === null) {
            return;
        }
        $data['updated'] = self::now();
        if (!self::decides($data, $originalData)) {
            return;
        }

        $action = EntryAction::from((string) self::effective($data, $originalData, 'action'));
        $data['action'] = $action->value;
        $data['target_ref'] = $action === EntryAction::Map ? self::effective($data, $originalData, 'target_ref') : null;
        $data['proposed_by'] = EntryProposer::User->value;
        $data['reason'] = null;
        $data['state'] = EntryState::Approved->value;
        $data['approved_by'] = CurrentUser::id();
        $data['approved_at'] = self::now();
    }

    /** Staví cíl mapy převod z jejích položek ({@see MapStore::createsFromMap()})? */
    private function createsFromMap(int $mapId): bool
    {
        return $this->db === null
            || (new MapStore(new DataSourceConnection($this->db)))->createsFromMap($mapId, ConversionPlan::fromConfig(null));
    }

    /** Mění uložení akci nebo cíl položky? */
    private static function decides(array $data, array $stored): bool
    {
        foreach (['action', 'target_ref'] as $column) {
            if (array_key_exists($column, $data) && self::effective($data, $stored, $column) !== self::effective([], $stored, $column)) {
                return true;
            }
        }
        return false;
    }
}
