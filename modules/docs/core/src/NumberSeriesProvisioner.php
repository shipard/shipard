<?php

declare(strict_types=1);

namespace Shipard\Module\Docs\Core;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;

/**
 * Idempotentní seed číselných řad — zajistí, že existuje alespoň jedna řada
 * pro každý typ dokladu z cfgItem docs.core.docTypes (kromě smazaných).
 *
 * Typy se `series_binding` přeskakuje — jejich řady vznikají per entitu
 * v BoundNumberSeriesProvisioner a nevázaná řada vázaného typu nesmí
 * existovat (NumberSeriesDocument by ji odmítl).
 *
 * Založené řady dostanou kód (`invno`, #166 D17) z NumberSeriesCodeBackfill.
 *
 * Typ, který řadu mimo Smazáno má — i převzatou převodem ze zdroje (#185
 * D110) —, další nedostane: po skončení režimu převodu se tak doplní jen
 * typy bez řady. Volá ho `DsUpgradeCommand` a plnič výchozích dat převodu
 * (`NumberSeriesFill`); co by založil, řekne bez zápisu {@see self::plan()}.
 */
class NumberSeriesProvisioner
{
    private const TABLE = 'docs_core_number_series';
    private const DELETED = 90;

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly ConfigRuntime $config,
    ) {}

    /**
     * Co by {@see self::provision()} založil — jen čte, jedním dotazem
     * (#185 D110).
     *
     * @return list<string> nevázané typy dokladů bez řady mimo Smazáno,
     *         v pořadí konfigurace
     */
    public function plan(): array
    {
        return array_keys($this->toCreate());
    }

    /**
     * Kódy výchozích řad všech nevázaných typů bez ohledu na tabulku — jen
     * čte konfiguraci. Výchozí řada typu má kód typu dokladu
     * ({@see NumberSeriesCodeGenerator::compose()}); převod podle nich pozná
     * „založit“, které by s výchozí řadou kolidovalo (#185 D91).
     *
     * @return list<string> v pořadí konfigurace
     */
    public function codes(): array
    {
        $codes = [];
        foreach (array_keys($this->unboundTypes()) as $docType) {
            $codes[] = NumberSeriesCodeGenerator::compose($docType, null, true, '', []);
        }
        return $codes;
    }

    /**
     * @return array{numberSeries: array{created: int, existing: int}}
     */
    public function provision(): array
    {
        $toCreate = $this->toCreate();

        foreach ($toCreate as $docTypeKey => $docType) {
            $name    = (string) ($docType['name:cs'] ?? $docType['name'] ?? $docTypeKey);
            $pattern = (string) ($docType['doc_number_pattern_default'] ?? '%D%y%4');

            $this->db->insertRow(self::TABLE, [
                'doc_type'           => $docTypeKey,
                'name'               => $name,
                'doc_number_code'    => null,
                'doc_number_pattern' => $pattern,
                'reset_scope'        => 'fiscal_year',
                'docState'           => 40,
                'docStateMain'       => 3,
            ]);
        }

        // Řádky vznikají mimo Document — kód řady (#166 D17) doplní služba
        // hned po vložení: výchozí řada typu má kód typu dokladu.
        if ($toCreate !== []) {
            (new NumberSeriesCodeBackfill($this->db->getDibiConnection()))->run();
        }

        return ['numberSeries' => [
            'created'  => count($toCreate),
            'existing' => count($this->unboundTypes()) - count($toCreate),
        ]];
    }

    /**
     * Typy, kterým se řada zakládá — jediné místo pravidla, `plan()`
     * i `provision()` čtou totéž.
     *
     * @return array<string, array<string, mixed>> typ dokladu → deklarace typu
     */
    private function toCreate(): array
    {
        $types = $this->unboundTypes();
        if ($types === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT DISTINCT doc_type FROM ' . self::TABLE . ' WHERE docState != %i',
            self::DELETED,
        );
        foreach ($rows as $row) {
            unset($types[(string) ($row['doc_type'] ?? '')]);
        }
        return $types;
    }

    /**
     * Typy dokladů z konfigurace, jejichž řada se neváže na entitu.
     *
     * @return array<string, array<string, mixed>> typ dokladu → deklarace typu
     */
    private function unboundTypes(): array
    {
        $docTypes = $this->config->cfgItem('docs.core.docTypes');
        if (!is_array($docTypes)) {
            return [];
        }
        $types = [];
        foreach ($docTypes as $docTypeKey => $docType) {
            if (!is_string($docTypeKey) || !is_array($docType) || !empty($docType['series_binding'])) {
                continue;
            }
            $types[$docTypeKey] = $docType;
        }
        return $types;
    }
}
