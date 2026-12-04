<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Database\RecordCode;
use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationResult;

class ItemKindDocument extends Document
{
    /** Hodnoty musí korespondovat s `economy.items.itemTypes` cfgItem. */
    private const ITEM_TYPES = [0, 1, 2, 3];

    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();

        if (empty($data['name'])) {
            $result->addError('name', 'Název je povinný', 'required');
        }

        $itemType = $data['item_type'] ?? null;
        if ($itemType === null || $itemType === '') {
            $result->addError('item_type', 'Typ položky je povinný', 'required');
        } else {
            $itemTypeInt = (int) $itemType;
            if (!in_array($itemTypeInt, self::ITEM_TYPES, true)) {
                $result->addError('item_type', 'Neznámý typ položky', 'invalid');
            } elseif (!empty($data['id']) && $this->db !== null) {
                // Existující záznam: zákaz změny item_type, pokud je druh už použit
                $existing = $this->db->fetch(
                    'SELECT item_type FROM economy_items_kinds WHERE id = %i',
                    (int) $data['id'],
                );
                $previous = $existing !== null && $existing !== false ? (int) $existing['item_type'] : null;

                if ($previous !== null && $previous !== $itemTypeInt) {
                    $usage = $this->db->fetch(
                        'SELECT COUNT(*) AS n FROM economy_items WHERE item_kind = %i',
                        (int) $data['id'],
                    );
                    $usageCount = $usage !== null && $usage !== false ? (int) $usage['n'] : 0;
                    if ($usageCount > 0) {
                        $result->addError(
                            'item_type',
                            "Typ položky nelze změnit — druh je již použit u {$usageCount} položek.",
                            'in_use',
                        );
                    }
                }
            }
        }

        $this->validateCode($data, $result);

        return $result;
    }

    /**
     * Druh bez kódu ho dostane z generátoru (#185 D105): nový vždy,
     * existující jen když ho ještě nemá (založený mimo Document, před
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
     * Kód druhu (#185 D105) — přirozený klíč záznamu. Prázdný kód není
     * chyba: doplní ho `beforeSave`. Chyba je tvar mimo {@see RecordCode},
     * kód, který už má jiný druh (i v koši — unikátní index platí pro
     * všechny řádky) nebo který je systémovým kódem jiného druhu, vymazání
     * kódu, který druh už má, a u systémového druhu jiný kód než jeho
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
                $result->addError('code', 'Kód druhu nejde vymazat', 'required');
            }
            return;
        }

        $systemCode = ItemKindCodeGenerator::systemCode(array_merge($current ?? [], $data));
        if ($systemCode !== null && $code !== $systemCode) {
            $result->addError('code', "Systémový druh má kód „{$systemCode}“ a změnit ho nejde", 'invalid_value');
            return;
        }
        if (!RecordCode::isValid($code)) {
            $result->addError('code', 'Kód druhu ' . RecordCode::SHAPE_HINT, 'invalid_value');
            return;
        }
        if (strlen($code) > ItemKindCodeGenerator::MAX_LENGTH) {
            $result->addError(
                'code',
                'Kód druhu smí mít nejvýš ' . ItemKindCodeGenerator::MAX_LENGTH . ' znaků',
                'invalid_value',
            );
            return;
        }

        $generator = $this->codeGenerator();
        $holder = $generator?->holder($code, $id);
        if ($holder !== null) {
            $result->addError(
                'code',
                "Kód „{$code}“ už má druh „{$holder['name']}“" . ($holder['deleted'] ? ' (v koši)' : ''),
                'duplicate',
            );
            return;
        }
        $system = $systemCode === null ? $generator?->systemHolder($code, $id) : null;
        if ($system !== null) {
            $result->addError(
                'code',
                "Kód „{$code}“ patří systémovému druhu „{$system['name']}“",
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
        $row = $this->db->fetch('SELECT * FROM %n WHERE [id] = %i', ItemKindCodeGenerator::TABLE, $id);
        return $row !== null && $row !== false ? $row->toArray() : null;
    }

    /** Bez DB (unit test bez seamu) se kód negeneruje ani nehlídá unikátnost. */
    protected function codeGenerator(): ?ItemKindCodeGenerator
    {
        return $this->db !== null ? new ItemKindCodeGenerator($this->db) : null;
    }
}
