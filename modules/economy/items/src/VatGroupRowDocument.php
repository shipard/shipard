<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Document\ValidationResult;
use Shipard\Module\World\Vat\VatRateResolver;

/**
 * Přiřazení kódu DPH vlastní daňové skupině (#223 D1, D3, U5): země,
 * platnost od–do (meze včetně, prázdná = bez omezení) a kód DPH.
 *
 * Řádek patří jedné skupině a nejde přesunout. Základní skupina řádky nemá —
 * její přiřazení je v konfiguraci země (U1). Kód musí být z nabídky
 * {@see VatRateResolver::itemVatCodes()} své země. Dva řádky téže skupiny
 * a země se v platnosti nesmí překrývat; mezera mezi nimi dovolená je
 * (skupina pak k datu kód nemá, D12). Sazbu kódu k datu řádek nehlídá (U13).
 */
class VatGroupRowDocument extends Document
{
    public const TABLE = 'economy_items_vat_group_rows';

    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();

        $id = !empty($data['id']) ? (int) $data['id'] : null;
        $original = $id !== null ? $this->loadRow($id) : null;
        $effective = static fn(string $column): mixed
            => array_key_exists($column, $data) ? $data[$column] : ($original[$column] ?? null);

        $groupId = (int) ($effective('vat_group') ?? 0);
        if ($groupId <= 0) {
            $result->addError('vat_group', 'Řádek musí patřit daňové skupině', 'required');
            return $result;
        }
        if ($original !== null && $groupId !== (int) ($original['vat_group'] ?? 0)) {
            $result->addError('vat_group', 'Řádek nejde přesunout pod jinou skupinu', 'invalid');
            return $result;
        }
        $group = $this->loadGroup($groupId);
        if ($group === null) {
            $result->addError('vat_group', 'Daňová skupina řádku neexistuje', 'invalid');
            return $result;
        }
        if (VatGroupCodeGenerator::systemCode($group) !== null) {
            $result->addError(
                ValidationError::FIELD_FORM,
                'Základní skupina má kódy DPH dané Shipardem — vlastní přiřazení k ní přidat nejde.',
                'system_group',
            );
            return $result;
        }

        $country = strtolower(trim((string) ($effective('country') ?? '')));
        if ($country === '' && $original === null && $this->dsConfig !== null) {
            // Nový řádek bez země (pole formuláře jen ke čtení) = země zdroje dat.
            $country = $this->dsConfig->getCountry();
            $data['country'] = $country;
        }
        if ($country === '') {
            $result->addError('country', 'Země je povinná', 'required');
            return $result;
        }
        $offer = $this->itemVatCodes($country);
        if ($offer === null) {
            // Bez konfigurace (unit test bez seamu) se nabídka nehlídá.
        } elseif ($offer === []) {
            $result->addError('country', 'Pro tuto zemi Shipard kódy DPH nemá', 'invalid_value');
            return $result;
        }

        $code = trim((string) ($effective('vat_code') ?? ''));
        if ($code === '') {
            $result->addError('vat_code', 'Kód DPH je povinný', 'required');
        } elseif ($offer !== null && !in_array($code, $offer, true)) {
            $result->addError(
                'vat_code',
                "Kód DPH „{$code}“ daňová skupina nést nemůže — vyber kód z nabídky.",
                'invalid_value',
            );
        }

        $from = self::dateOrNull($effective('valid_from'));
        $to = self::dateOrNull($effective('valid_to'));
        if ($from !== null && $to !== null && $from > $to) {
            $result->addError('valid_to', 'Platnost do je před platností od', 'invalid_value');
            return $result;
        }

        foreach ($this->siblingRows($groupId, $country, $id ?? 0) as $other) {
            if (self::overlaps($from, $to, self::dateOrNull($other['valid_from'] ?? null), self::dateOrNull($other['valid_to'] ?? null))) {
                $result->addError(
                    'valid_from',
                    'Platnost se překrývá s jiným řádkem skupiny pro stejnou zemi (kód '
                        . (string) ($other['vat_code'] ?? '') . ').',
                    'overlap',
                );
                break;
            }
        }

        return $result;
    }

    public function beforeSave(array &$data, ?array $originalData = null): void
    {
        if (array_key_exists('country', $data) && $data['country'] !== null) {
            $data['country'] = strtolower(trim((string) $data['country']));
        }
        if (array_key_exists('vat_code', $data) && $data['vat_code'] !== null) {
            $data['vat_code'] = trim((string) $data['vat_code']);
        }
        foreach (['valid_from', 'valid_to'] as $column) {
            if (array_key_exists($column, $data)) {
                $data[$column] = self::dateOrNull($data[$column]);
            }
        }
    }

    /**
     * Překrývají se dva intervaly? Meze včetně, `null` = bez omezení.
     * Navazující intervaly (do 31. 12., od 1. 1.) se nepřekrývají.
     */
    public static function overlaps(?string $fromA, ?string $toA, ?string $fromB, ?string $toB): bool
    {
        $startsBeforeOtherEnds = $fromA === null || $toB === null || $fromA <= $toB;
        $otherStartsBeforeEnd = $fromB === null || $toA === null || $fromB <= $toA;
        return $startsBeforeOtherEnds && $otherStartsBeforeEnd;
    }

    /** Datum `YYYY-MM-DD`, prázdná hodnota = `null`. */
    private static function dateOrNull(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $text = trim((string) ($value ?? ''));
        return $text === '' ? null : substr($text, 0, 10);
    }

    // ── DB a konfigurace (přepsatelné v testech) ────────────────────────────

    /** @return ?array<string, mixed> uložený řádek, null = nový */
    protected function loadRow(int $id): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $row = $this->db->fetch('SELECT * FROM %n WHERE [id] = %i', self::TABLE, $id);
        return $row !== null ? $row->toArray() : null;
    }

    /** @return ?array<string, mixed> skupina řádku (`id`, `system_code`), null = neexistuje */
    protected function loadGroup(int $groupId): ?array
    {
        if ($this->db === null) {
            return ['id' => $groupId, 'system_code' => null];
        }
        $row = $this->db->fetch(
            'SELECT [id], [system_code] FROM %n WHERE [id] = %i',
            VatGroupDocument::TABLE,
            $groupId,
        );
        return $row !== null ? $row->toArray() : null;
    }

    /**
     * Ostatní řádky skupiny pro zemi.
     *
     * @return list<array<string, mixed>>
     */
    protected function siblingRows(int $groupId, string $country, int $exceptId): array
    {
        if ($this->db === null) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT [id], [valid_from], [valid_to], [vat_code] FROM %n'
            . ' WHERE [vat_group] = %i AND [country] = %s AND [id] <> %i ORDER BY [valid_from], [id]',
            self::TABLE,
            $groupId,
            $country,
            $exceptId,
        );
        return array_map(static fn($row): array => $row->toArray(), $rows);
    }

    /**
     * Kódy, které skupina v zemi nést smí; `[]` = země nemá konfiguraci DPH,
     * `null` = konfigurace není k dispozici.
     *
     * @return list<string>|null
     */
    protected function itemVatCodes(string $country): ?array
    {
        if ($this->config === null) {
            return null;
        }
        return array_map('strval', array_keys(new VatRateResolver($this->config)->itemVatCodes($country)));
    }
}
