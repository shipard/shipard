<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\PeriodicInvoicing\Rows;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Core\Exchange\Resolve\UnitResolver;
use Shipard\Module\Docs\Core\DocDocument;
use Shipard\Module\Docs\Core\DocRowOperationRules;
use Shipard\Module\World\Vat\VatRateResolver;

/**
 * Kódy řádku předpisu při importu — co musí o řádku ověřit každý výměnný
 * formát se zdrojem periodické fakturace (zakázky, smlouvy doplňků), než
 * řádek uloží: jednotka, kód DPH a pohyb cílového dokladu. Pravidlo je tu
 * jednou; nálezy, jejich kódy a cesty v pokynu skládá kontrola formátu.
 *
 * Nic nezapisuje. Bez databáze nebo zkompilované konfigurace vrací
 * „nevím“ (jednotka `null`, kódy DPH prázdné) — volající pravidlo přeskočí,
 * degradace místo pádu.
 */
final class PrescriptionRowImportChecks
{
    public const ROW_OPERATIONS_CFG_ITEM = 'docs.core.rowOperations';

    public function __construct(
        private readonly ?\Dibi\Connection $db,
        private readonly ?ConfigRuntime $config,
    ) {
    }

    /**
     * Id jednotky řádku: text = kód jednotky (system_code, zkratka, název —
     * `UnitResolver::resolve()`), celé číslo = id aktivní jednotky
     * (`resolveId()` — jednotka bez systémového kódu, typicky z mapy
     * jednotek převodu, #185 D139). Null = nenalezena.
     */
    public function resolveUnit(string|int $unit): ?int
    {
        if ($this->db === null) {
            return null;
        }
        $resolver = new UnitResolver($this->db);
        return is_int($unit) ? $resolver->resolveId($unit)->matchedId : $resolver->resolve($unit)->matchedId;
    }

    /**
     * Jednotka řádku pokynu, jak ji formát nese: celé číslo (id), neprázdný
     * text (kód), nebo `null` = řádek jednotku nemá. Jiný typ hodnoty
     * schéma formátu nepustí.
     */
    public static function unitOf(mixed $value): string|int|null
    {
        if (is_int($value)) {
            return $value;
        }
        $text = trim((string) ($value ?? ''));
        return $text === '' ? null : $text;
    }

    /** Text nálezu `unit_not_found` — jedno znění pro všechny formáty s řádky předpisu. */
    public static function unitNotFoundMessage(string|int $unit): string
    {
        return is_int($unit)
            ? "Jednotka #{$unit} v tomto zdroji dat neexistuje nebo není aktivní."
            : "Jednotka „{$unit}“ v tomto zdroji dat neexistuje (system_code, zkratka ani název).";
    }

    /**
     * Kódy DPH země výchozí registrace pro směr cílového dokladu — všech
     * míst plnění (předpis zahraničního odběratele nese kód EU služeb, jako
     * formulář řádků podle zákazníka) a včetně skrytých (import nenabízí,
     * ověřuje). Prázdné = kontext neznámý (bez registrace, bez typu
     * dokladu), kontrola se přeskočí.
     *
     * @return list<string>
     */
    public function vatCodes(?string $docType): array
    {
        if ($this->db === null || $this->config === null || $docType === null) {
            return [];
        }
        $direction = match (DocDocument::resolveTradeDir(['doc_type' => $docType], $this->config)) {
            1 => 'output',
            2 => 'input',
            default => null,
        };
        $country = $this->db->fetchSingle(
            'SELECT [country] FROM [economy_codebooks_vat_registrations]'
            . ' WHERE [docState] IN (10, 40, 80) ORDER BY [country] ASC, [id] ASC LIMIT 1',
        );
        if ($direction === null || !is_string($country) || $country === '') {
            return [];
        }
        try {
            $codes = (new VatRateResolver($this->config))->getVatCodes($country, $direction, null, includeHidden: true);
        } catch (\LogicException) {
            return [];
        }
        return array_map('strval', array_keys($codes));
    }

    /**
     * Pohyby dokladů z konfigurace (`docs.core.rowOperations`); prázdné =
     * konfigurace chybí a pohyb se neověřuje.
     *
     * @return array<string, mixed>
     */
    public function operations(): array
    {
        $operations = $this->config?->cfgItem(self::ROW_OPERATIONS_CFG_ITEM);
        return is_array($operations) ? $operations : [];
    }

    /**
     * Je pohyb pohybem cílového dokladu a ne systémový (vzor nabídky pohybů
     * formuláře řádků předpisu)?
     *
     * @param array<string, mixed> $operations cfgItem docs.core.rowOperations
     */
    public static function operationAllowed(string $operation, string $docType, array $operations): bool
    {
        $entry = $operations[$operation] ?? null;
        if (!is_array($entry) || !is_array($entry['docTypes'][$docType] ?? null)) {
            return false;
        }
        return !DocRowOperationRules::isSystem($operation, $operations);
    }
}
