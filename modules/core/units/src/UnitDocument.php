<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Units;

use Shipard\Core\Database\RecordCode;
use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationResult;

class UnitDocument extends Document
{
    /**
     * Povolené veličiny musí odpovídat klíčům v cfgItem `core.units.quantities`.
     * Držíme je zde lokálně, aby validate() nemusela načítat config — testy jsou
     * jednodušší a runtime se neběhá při každém ukládání proti compiled configu.
     */
    private const QUANTITIES = [
        'weight', 'volume', 'length', 'area', 'time', 'energy', 'count', 'other',
    ];

    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();

        if (empty($data['name'])) {
            $result->addError('name', 'Název je povinný', 'required');
        }

        if (empty($data['shortcut'])) {
            $result->addError('shortcut', 'Zkratka je povinná', 'required');
        }

        $quantity = $data['quantity'] ?? null;
        if ($quantity === null || $quantity === '') {
            $result->addError('quantity', 'Veličina je povinná', 'required');
        } elseif (!in_array($quantity, self::QUANTITIES, true)) {
            $result->addError('quantity', 'Neznámá veličina', 'invalid');
        }

        if (array_key_exists('coefficient', $data) && $data['coefficient'] !== null && $data['coefficient'] !== '') {
            $coef = (float) $data['coefficient'];
            if ($coef <= 0) {
                $result->addError('coefficient', 'Koeficient musí být kladný', 'invalid');
            }
        }

        $this->validateCode($data, $result);

        return $result;
    }

    /**
     * Jednotka bez kódu ho dostane z generátoru (#185 D138): nová vždy,
     * existující jen když ho ještě nemá (založená mimo Document, před
     * doplněním při `ds-upgrade`). Vyplněný kód se nikdy nepřepisuje.
     */
    public function beforeSave(array &$data, ?array $originalData = null): void
    {
        $effective = array_merge($originalData ?? [], $data);
        if (trim((string) ($effective['code'] ?? '')) !== '') {
            return;
        }
        $generator = $this->codeGenerator();
        if ($generator !== null) {
            $data['code'] = $generator->generate($effective);
        }
    }

    /**
     * Kód jednotky (#185 D138) — přirozený klíč záznamu. Prázdný kód není
     * chyba: doplní ho `beforeSave`. Chyba je tvar mimo {@see RecordCode},
     * kód, který už má jiná jednotka (i v koši — unikátní index platí pro
     * všechny řádky) nebo který je systémovým kódem jiné jednotky, vymazání
     * kódu, který jednotka už má, a u systémové jednotky jiný kód než její
     * systémový.
     *
     * @param array<string, mixed> $data
     */
    private function validateCode(array &$data, ValidationResult $result): void
    {
        if (!array_key_exists('code', $data)) {
            return;
        }
        $code = trim((string) ($data['code'] ?? ''));
        // Prázdný řetězec do sloupce nesmí — druhý by porušil unikátní index.
        $data['code'] = $code === '' ? null : $code;

        $id = (int) ($data['id'] ?? 0);
        $current = $id > 0 ? $this->loadCurrent($id) : null;

        if ($code === '') {
            if ($current !== null && trim((string) ($current['code'] ?? '')) !== '') {
                $result->addError('code', 'Kód jednotky nejde vymazat', 'required');
            }
            return;
        }

        $systemCode = UnitCodeGenerator::systemCode(array_merge($current ?? [], $data));
        if ($systemCode !== null && $code !== $systemCode) {
            $result->addError('code', "Systémová jednotka má kód „{$systemCode}“ a změnit ho nejde", 'invalid_value');
            return;
        }
        if (!RecordCode::isValid($code)) {
            $result->addError('code', 'Kód jednotky ' . RecordCode::SHAPE_HINT, 'invalid_value');
            return;
        }
        if (strlen($code) > UnitCodeGenerator::MAX_LENGTH) {
            $result->addError(
                'code',
                'Kód jednotky smí mít nejvýš ' . UnitCodeGenerator::MAX_LENGTH . ' znaků',
                'invalid_value',
            );
            return;
        }

        $generator = $this->codeGenerator();
        $holder = $generator?->holder($code, $id);
        if ($holder !== null) {
            $result->addError(
                'code',
                "Kód „{$code}“ už má jednotka „{$holder['name']}“" . ($holder['deleted'] ? ' (v koši)' : ''),
                'duplicate',
            );
            return;
        }
        $system = $systemCode === null ? $generator?->systemHolder($code, $id) : null;
        if ($system !== null) {
            $result->addError(
                'code',
                "Kód „{$code}“ patří systémové jednotce „{$system['name']}“",
                'duplicate',
            );
        }
    }

    // ── DB přístup (přepsatelné v testech) ──────────────────────────────────

    /** @return ?array<string, mixed> */
    protected function loadCurrent(int $id): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $row = $this->db->fetch('SELECT * FROM %n WHERE [id] = %i', UnitCodeGenerator::TABLE, $id);
        return $row !== null && $row !== false ? $row->toArray() : null;
    }

    /** Bez DB (unit test bez seamu) se kód negeneruje ani nehlídá unikátnost. */
    protected function codeGenerator(): ?UnitCodeGenerator
    {
        return $this->db !== null ? new UnitCodeGenerator($this->db) : null;
    }
}
