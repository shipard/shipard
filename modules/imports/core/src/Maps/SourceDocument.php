<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Document\ValidationResult;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Imports\Core\Areas\AreaLocks;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Zdroj převodu uložený z formuláře (#185 D33, task U4): člověk tu volí
 * jediné — **první převáděný rok**, a jen když se převádějí doklady
 * (#225 D6; rozsah a používané období nastavuje `Areas\Scope`). Dokument ho ověří proti rokům konektoru,
 * dopočte začátek období (`convert_from`) a po uložení spustí obnovu map,
 * aby statistika i rozhodnutí odvozená z roku odpovídaly novému období.
 * Dokud je zamčená oblast, o jejíchž položkách rok rozhoduje, změnu odmítne.
 *
 * Řádky zakládá a stav mění jen `Raw\RawRegistry` (načtení snímku, zámek).
 */
class SourceDocument extends Document
{
    private bool $periodChanged = false;
    private ?string $sourceCode = null;

    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();
        $stored = $this->stored($data);
        if ($stored === null) {
            $result->addError(ValidationError::FIELD_FORM, 'Zdroje převodu zakládá jen načtení snímku (shpd-ds raw-load).', 'system_managed');
            return $result;
        }
        if (!array_key_exists('first_fiscal_year', $data)) {
            return $result;
        }
        $year = trim((string) ($data['first_fiscal_year'] ?? ''));
        $data['first_fiscal_year'] = $year === '' ? null : $year;
        if ($year === (string) ($stored['first_fiscal_year'] ?? '')) {
            return $result;
        }
        // První rok patří dokladům (#225 D6) — bez nich v rozsahu ho zdroj nemá.
        if ($year !== '' && !SourceScope::ofSource($stored)->hasDocuments()) {
            $result->addError('first_fiscal_year', 'První převáděný rok se volí jen s Doklady v rozsahu převodu.', 'scope_without_documents');
            return $result;
        }
        // Rok rozhoduje o položkách oblasti fiskálních roků (etapa 3b) —
        // dokud je zamčená, nejde změnit ani zrušit.
        $locked = $this->firstYearLock();
        if ($locked !== null) {
            $result->addError('first_fiscal_year', $locked, 'area_locked');
            return $result;
        }
        if ($year === '') {
            return $result;
        }

        $years = $this->years($stored);
        if ($years === null || !$years->available()) {
            $result->addError(
                'first_fiscal_year',
                $years?->status === SourceYears::NO_CONNECTOR
                    ? 'Rok nejde ověřit — druh zdroje nemá ve zdroji dat konektor.'
                    : 'Rok nejde ověřit — zdroj nemá aktivní snímek.',
                'year_unverified',
            );
        } elseif ($years->find($year) === null) {
            $result->addError('first_fiscal_year', "Zdroj fiskální rok {$year} nemá.", 'year_unknown');
        }
        return $result;
    }

    public function beforeSave(array &$data, ?array $originalData = null): void
    {
        if ($originalData === null || !array_key_exists('first_fiscal_year', $data)) {
            return;
        }
        $year = $data['first_fiscal_year'];
        if ((string) ($year ?? '') === (string) ($originalData['first_fiscal_year'] ?? '')) {
            return;
        }
        $data['convert_from'] = $year === null ? null : $this->years($originalData)?->find((string) $year)?->dateBegin;
        // Používané období nesmí začínat později než období dokladů (#225 D6)
        // — pozdější začátek se posouvá s prvním rokem.
        $scope = SourceScope::ofSource($originalData);
        if ($scope->isChosen() && SourceScope::usageStartsTooLate($scope->usageFrom, $data['convert_from'])) {
            $data['usage_from'] = $data['convert_from'];
        }
        $data['updated'] = date('Y-m-d H:i:s');
        $this->periodChanged = true;
        $this->sourceCode = (string) $originalData['code'];
    }

    /**
     * Změna roku mění převáděné období — statistika a návrhy map se
     * přepočítají obnovou. Běží po commitu; když obnova neprojde (zdroj bez
     * snímku), uložení platí a detail zdroje na rozdíl období upozorní.
     */
    public function afterSave(array $data): void
    {
        if (!$this->periodChanged || $this->sourceCode === null || $this->db === null || $this->dsConfig === null) {
            return;
        }
        $this->periodChanged = false;
        try {
            $db = new DataSourceConnection($this->db);
            (new MapRefresher($db, $this->dsConfig, $this->connectors(), TargetTables::forDataSource($db, $this->dsConfig), $this->plan()))
                ->refresh($this->sourceCode);
        } catch (\Throwable $e) {
            ErrorLogger::logException($e, 'Import maps refresh after the first converted year changed');
        }
    }

    /** Věta, proč první rok teď změnit nejde, nebo `null`. */
    private function firstYearLock(): ?string
    {
        if ($this->db === null || $this->dsConfig === null) {
            return null;
        }
        try {
            (new AreaLocks(new DataSourceConnection($this->db), $this->plan()))->guardFirstYearChange();
        } catch (AreaRuleException $e) {
            return AreaRuleTexts::ofException($this->config, $e);
        }
        return null;
    }

    private function plan(): ConversionPlan
    {
        return ConversionPlan::forDataSource($this->config, $this->dsConfig);
    }

    /** Konektory zdroje dat (přepsatelné v testech). */
    protected function connectors(): ImportConnectors
    {
        return ImportConnectors::fromConfig($this->config);
    }

    /** @param array<string, mixed> $source řádek zdroje */
    private function years(array $source): ?SourceYears
    {
        if ($this->db === null || $this->dsConfig === null) {
            return null;
        }
        return SourceYears::load(
            new DataSourceConnection($this->db),
            $this->dsConfig,
            $this->connectors(),
            (string) $source['code'],
            (string) $source['source_kind'],
        );
    }

    /** @return array<string, mixed>|null */
    private function stored(array $data): ?array
    {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0 || $this->db === null) {
            return null;
        }
        $row = $this->db->fetch('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, $id);
        return $row === null ? null : $row->toArray();
    }
}
