<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Database\RecordCode;
use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Document\ValidationResult;

/**
 * Daňová skupina položky (#223 D1, U1, U7).
 *
 * Kód je přirozený klíč záznamu — vlastní skupina ho dostane z názvu,
 * základní (`system_code`) ho má pevný, rovný systémovému kódu. Základní
 * skupinu zakládá jen `VatGroupsProvisioner`: dokument `system_code`
 * nastavit ani změnit nedovolí.
 *
 * Skupina, kterou nese položka mimo koš, nejde do koše — položka se
 * smazanou skupinou by nešla uložit. Do archivu jít smí: nově se nenabízí,
 * položky ji drží dál. Základní skupina do koše nejde nikdy. Přechody stavu
 * jdou přes dokument (`stateTransitionsRunDocumentHooks`).
 */
class VatGroupDocument extends Document
{
    public const TABLE = VatGroupCodeGenerator::TABLE;
    public const STATE_DELETED = 90;
    /** Stavy živé skupiny (Koncept, V pořádku, V opravě) — nabízí se na položce; archiv a koš ne. */
    public const LIVE_STATES = [10, 40, 80];

    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();

        // Uložení může být částečné (změna stavu) — co payload nenese, drží
        // uložený řádek.
        $id = (int) ($data['id'] ?? 0);
        $current = $id > 0 ? $this->loadCurrent($id) : null;
        $effective = array_merge($current ?? [], $data);

        if (trim((string) ($effective['name'] ?? '')) === '') {
            $result->addError('name', 'Název je povinný', 'required');
        }

        $this->validateSystemCode($data, $current, $result);
        $this->validateCode($data, $current, $result);

        $newState = (int) ($effective['docState'] ?? 0);
        $oldState = (int) ($current['docState'] ?? 0);
        if ($current !== null && $newState === self::STATE_DELETED && $oldState !== self::STATE_DELETED) {
            if (VatGroupCodeGenerator::systemCode($current) !== null) {
                $result->addError(
                    ValidationError::FIELD_FORM,
                    'Základní daňovou skupinu nejde smazat — jen archivovat.',
                    'system_group',
                );
            } else {
                $usage = $this->liveUsage($id);
                if ($usage > 0) {
                    $result->addError(
                        ValidationError::FIELD_FORM,
                        "Skupinu používají položky ({$usage}) — skupinu jen archivuj.",
                        'in_use',
                    );
                }
            }
        }

        return $result;
    }

    /**
     * Skupina bez kódu ho dostane z generátoru: nová vždy, existující jen
     * když ho ještě nemá. Vyplněný kód se nikdy nepřepisuje.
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
     * Systémový kód patří provisioneru (#223 U1): nová skupina ho mít
     * nesmí a u existující se nemění — ani se nepřidá, ani neodebere.
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $current uložený řádek, null = nová skupina
     */
    private function validateSystemCode(array &$data, ?array $current, ValidationResult $result): void
    {
        if (!array_key_exists('system_code', $data)) {
            return;
        }
        $sent = trim((string) ($data['system_code'] ?? ''));
        $data['system_code'] = $sent === '' ? null : $sent;

        $stored = $current !== null ? (string) (VatGroupCodeGenerator::systemCode($current) ?? '') : '';
        if ($sent !== $stored) {
            $result->addError(
                'system_code',
                'Systémový kód základní skupiny nejde nastavit ani změnit',
                'invalid_value',
            );
        }
    }

    /**
     * Kód skupiny. Prázdný kód není chyba: doplní ho `beforeSave`. Chyba je
     * tvar mimo {@see RecordCode}, kód, který už má jiná skupina (i v koši)
     * nebo který je systémovým kódem jiné skupiny, vymazání kódu, který
     * skupina už má, a u základní skupiny jiný kód než její systémový.
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $current uložený řádek, null = nová skupina
     */
    private function validateCode(array &$data, ?array $current, ValidationResult $result): void
    {
        if (!array_key_exists('code', $data)) {
            return;
        }
        $code = trim((string) ($data['code'] ?? ''));
        // Prázdný řetězec do sloupce nesmí — druhý by porušil unikátní index.
        $data['code'] = $code === '' ? null : $code;
        $id = (int) ($data['id'] ?? 0);

        if ($code === '') {
            if ($current !== null && trim((string) ($current['code'] ?? '')) !== '') {
                $result->addError('code', 'Kód skupiny nejde vymazat', 'required');
            }
            return;
        }

        // Systémový kód drží uložený řádek — payload ho změnit nesmí.
        $systemCode = $current !== null ? VatGroupCodeGenerator::systemCode($current) : null;
        if ($systemCode !== null && $code !== $systemCode) {
            $result->addError('code', "Základní skupina má kód „{$systemCode}“ a změnit ho nejde", 'invalid_value');
            return;
        }
        if (!RecordCode::isValid($code)) {
            $result->addError('code', 'Kód skupiny ' . RecordCode::SHAPE_HINT, 'invalid_value');
            return;
        }
        if (strlen($code) > VatGroupCodeGenerator::MAX_LENGTH) {
            $result->addError(
                'code',
                'Kód skupiny smí mít nejvýš ' . VatGroupCodeGenerator::MAX_LENGTH . ' znaků',
                'invalid_value',
            );
            return;
        }

        $generator = $this->codeGenerator();
        $holder = $generator?->holder($code, $id);
        if ($holder !== null) {
            $result->addError(
                'code',
                "Kód „{$code}“ už má skupina „{$holder['name']}“" . ($holder['deleted'] ? ' (v koši)' : ''),
                'duplicate',
            );
            return;
        }
        $system = $systemCode === null ? $generator?->systemHolder($code, $id) : null;
        if ($system !== null) {
            $result->addError(
                'code',
                "Kód „{$code}“ patří základní skupině „{$system['name']}“",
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
        $row = $this->db->fetch('SELECT * FROM %n WHERE [id] = %i', self::TABLE, $id);
        return $row !== null ? $row->toArray() : null;
    }

    /** Kolik položek mimo koš skupinu nese (U7). */
    protected function liveUsage(int $id): int
    {
        if ($this->db === null) {
            return 0;
        }
        $row = $this->db->fetch(
            'SELECT COUNT(*) AS [n] FROM [economy_items] WHERE [vat_group] = %i AND [docState] <> %i',
            $id,
            self::STATE_DELETED,
        );
        return (int) ($row['n'] ?? 0);
    }

    /** Bez DB (unit test bez seamu) se kód negeneruje ani nehlídá unikátnost. */
    protected function codeGenerator(): ?VatGroupCodeGenerator
    {
        return $this->db !== null ? new VatGroupCodeGenerator($this->db) : null;
    }
}
