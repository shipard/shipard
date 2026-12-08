<?php

declare(strict_types=1);

namespace Shipard\Module\Docs\Core;

use Shipard\Core\Database\RecordCode;
use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Document\ValidationResult;

/**
 * Druh dokladu (#197 D7, U3) — uživatelské třídění uvnitř typu dokladu.
 * Druh patří právě jednomu typu; typ druhu, který už nese doklad nebo
 * číselná řada, změnit nejde. Kód je přirozený klíč záznamu.
 *
 * Druh, který nese doklad nebo číselná řada mimo koš, nejde do koše (U8) —
 * doklad ani řada se smazaným druhem by nešly uložit. Do archivu jít smí.
 * Přechody stavu jdou přes dokument (`stateTransitionsRunDocumentHooks`).
 */
class DocKindDocument extends Document
{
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

        $docType = trim((string) ($effective['doc_type'] ?? ''));
        if ($docType === '') {
            $result->addError('doc_type', 'Typ dokladu je povinný', 'required');
        } else {
            $docTypes = $this->config?->cfgItem('docs.core.docTypes');
            if (is_array($docTypes) && !is_array($docTypes[$docType] ?? null)) {
                $result->addError('doc_type', 'Neznámý typ dokladu', 'invalid_value');
            } elseif ($current !== null && (string) ($current['doc_type'] ?? '') !== $docType) {
                $usage = $this->usageCount($id);
                if ($usage > 0) {
                    $result->addError(
                        'doc_type',
                        "Typ dokladu nelze změnit — druh je již použit (dokladů a číselných řad: {$usage}).",
                        'in_use',
                    );
                }
            }
        }

        $this->validateCode($data, $current, $result);

        $newState = (int) ($effective['docState'] ?? 0);
        $oldState = (int) ($current['docState'] ?? 0);
        if ($current !== null && $newState === DocKinds::STATE_DELETED && $oldState !== DocKinds::STATE_DELETED) {
            $usage = $this->liveUsage($id);
            if ($usage['docs'] > 0 || $usage['series'] > 0) {
                $result->addError(
                    ValidationError::FIELD_FORM,
                    "Druh používají doklady ({$usage['docs']}) a číselné řady ({$usage['series']})"
                    . ' — druh jen archivuj.',
                    'in_use',
                );
            }
        }

        return $result;
    }

    /**
     * Druh bez kódu ho dostane z generátoru: nový vždy, existující jen když
     * ho ještě nemá. Vyplněný kód se nikdy nepřepisuje.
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
     * Kód druhu — přirozený klíč záznamu. Prázdný kód není chyba: doplní ho
     * `beforeSave`. Chyba je tvar mimo {@see RecordCode}, kód, který už má
     * jiný druh (i v koši — unikátní index platí pro všechny řádky),
     * a vymazání kódu, který druh už má.
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $current uložený řádek, null = nový druh
     */
    private function validateCode(array &$data, ?array $current, ValidationResult $result): void
    {
        if (!array_key_exists('code', $data)) {
            return;
        }
        $code = trim((string) ($data['code'] ?? ''));
        // Prázdný řetězec do sloupce nesmí — druhý by porušil unikátní index.
        $data['code'] = $code === '' ? null : $code;

        if ($code === '') {
            if ($current !== null && trim((string) ($current['code'] ?? '')) !== '') {
                $result->addError('code', 'Kód druhu nejde vymazat', 'required');
            }
            return;
        }
        if (!RecordCode::isValid($code)) {
            $result->addError('code', 'Kód druhu ' . RecordCode::SHAPE_HINT, 'invalid_value');
            return;
        }
        if (strlen($code) > DocKindCodeGenerator::MAX_LENGTH) {
            $result->addError(
                'code',
                'Kód druhu smí mít nejvýš ' . DocKindCodeGenerator::MAX_LENGTH . ' znaků',
                'invalid_value',
            );
            return;
        }

        $holder = $this->codeGenerator()?->holder($code, (int) ($data['id'] ?? 0));
        if ($holder !== null) {
            $result->addError(
                'code',
                "Kód „{$code}“ už má druh „{$holder['name']}“" . ($holder['deleted'] ? ' (v koši)' : ''),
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
        $row = $this->db->fetch('SELECT * FROM %n WHERE [id] = %i', DocKindCodeGenerator::TABLE, $id);
        return $row !== null ? $row->toArray() : null;
    }

    /**
     * Kolikrát je druh použit — na hlavičkách dokladů a jako výchozí druh
     * číselných řad, v jakémkoli stavu (i doklad v koši druh nese).
     */
    protected function usageCount(int $id): int
    {
        if ($this->db === null) {
            return 0;
        }
        $heads = $this->db->fetch('SELECT COUNT(*) AS [n] FROM [docs_core_heads] WHERE [doc_kind] = %i', $id);
        $series = $this->db->fetch('SELECT COUNT(*) AS [n] FROM [docs_core_number_series] WHERE [doc_kind] = %i', $id);
        return (int) ($heads['n'] ?? 0) + (int) ($series['n'] ?? 0);
    }

    /**
     * Kdo druh nese mimo koš — hlavičky dokladů a číselné řady (U8).
     *
     * @return array{docs: int, series: int}
     */
    protected function liveUsage(int $id): array
    {
        if ($this->db === null) {
            return ['docs' => 0, 'series' => 0];
        }
        $heads = $this->db->fetch(
            'SELECT COUNT(*) AS [n] FROM [docs_core_heads] WHERE [doc_kind] = %i AND [docState] <> %i',
            $id,
            DocKinds::STATE_DELETED,
        );
        $series = $this->db->fetch(
            'SELECT COUNT(*) AS [n] FROM [docs_core_number_series] WHERE [doc_kind] = %i AND [docState] <> %i',
            $id,
            DocKinds::STATE_DELETED,
        );
        return ['docs' => (int) ($heads['n'] ?? 0), 'series' => (int) ($series['n'] ?? 0)];
    }

    /** Bez DB (unit test bez seamu) se kód negeneruje ani nehlídá unikátnost. */
    protected function codeGenerator(): ?DocKindCodeGenerator
    {
        return $this->db !== null ? new DocKindCodeGenerator($this->db) : null;
    }
}
