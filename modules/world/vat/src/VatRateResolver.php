<?php

declare(strict_types=1);

namespace Shipard\Module\World\Vat;

use Shipard\Core\Config\ConfigRuntime;

/**
 * Resolves VAT codes and rates from cfgItem world.vat.{country}.
 */
final class VatRateResolver
{
    /** @var array<string, array> per-country cache of full cfgItem data */
    private array $cache = [];

    /** Povolené hodnoty `vatCodes[].supplyKind` (zboží / služby). */
    public const SUPPLY_KINDS = ['goods', 'services'];

    /**
     * Kategorie kódu „Mimo DPH“ (#164 D1, D6): řádek není plněním, do
     * rekapitulace nepatří, v částce dokladu je. Jediný znak „mimo
     * rekapitulaci“ — žádný druhý příznak na kódu.
     */
    public const CATEGORY_OUT_OF_SCOPE = 'outOfScope';

    /** Vlastnosti, které kód kategorie „Mimo DPH“ nést nesmí (nemá místo, směr ani výkaz). */
    private const OUT_OF_SCOPE_FORBIDDEN = ['place', 'direction', 'vatReturnRow', 'reverseVatCode', 'supplyKind'];

    public function __construct(
        private readonly ConfigRuntime $config,
    ) {}

    /**
     * Resolve VAT percentage for a given code on a given date.
     *
     * @throws \LogicException if code unknown or no rate valid for date
     */
    public function resolveVatPct(string $countryCode, string $vatCode, string $date): float
    {
        $cfg = $this->loadCountryConfig($countryCode);

        if (!isset($cfg['vatCodes'][$vatCode])) {
            throw new \LogicException(
                "Unknown VAT code '{$vatCode}' in country '{$countryCode}'",
            );
        }

        $pct = self::percentAt($cfg, $vatCode, $date);
        if ($pct !== null) {
            return $pct;
        }

        throw new \LogicException(
            "No VAT percentage defined for code '{$vatCode}' on date '{$date}' in country '{$countryCode}'",
        );
    }

    /**
     * Sazba kódu k datu bez výjimky: `null` = země nemá konfiguraci DPH,
     * kód neexistuje nebo k datu sazbu nemá. Pro místa, která sazbu jen
     * ukazují (číselník daňových skupin, #223 U13) — výpočet dokladu dál
     * volá {@see resolveVatPct()}.
     */
    public function vatPctAt(string $countryCode, string $vatCode, string $date): ?float
    {
        $cfg = $this->findCountryConfig($countryCode);
        if ($cfg === null || !isset($cfg['vatCodes'][$vatCode])) {
            return null;
        }
        return self::percentAt($cfg, $vatCode, substr($date, 0, 10));
    }

    /**
     * Get filtered list of VAT codes (for UI dropdown on document row).
     *
     * Kód kategorie „Mimo DPH“ ({@see CATEGORY_OUT_OF_SCOPE}) je univerzální:
     * nemá místo plnění ani směr, filtrem projde vždy a ve výsledku je
     * **poslední** bez ohledu na pořadí v konfiguraci (#164 U2, U4) — první
     * kód nabídky tak nikdy není „Mimo DPH“.
     *
     * @return array<string, array> keyed by VAT code slug
     */
    public function getVatCodes(
        string $countryCode,
        ?string $direction = null,
        ?string $place = null,
        bool $includeHidden = false,
    ): array {
        $cfg = $this->loadCountryConfig($countryCode);

        $result = [];
        $universal = [];
        foreach ($cfg['vatCodes'] ?? [] as $key => $code) {
            if (!$includeHidden && !empty($code['hidden'])) {
                continue;
            }
            if (self::isOutOfScopeDefinition($code)) {
                $universal[$key] = $code;
                continue;
            }
            if ($direction !== null && ($code['direction'] ?? null) !== $direction) {
                continue;
            }
            if ($place !== null && ($code['place'] ?? 'domestic') !== $place) {
                continue;
            }
            $result[$key] = $code;
        }
        return $result + $universal;
    }

    /**
     * Je kód „Mimo DPH“ — mimo rekapitulaci (#164 U1)? Neznámý nebo prázdný
     * kód není.
     */
    public function isOutOfScopeCode(string $countryCode, ?string $vatCode): bool
    {
        if ($vatCode === null || $vatCode === '') {
            return false;
        }
        $cfg = $this->loadCountryConfig($countryCode);
        return self::isOutOfScopeDefinition($cfg['vatCodes'][$vatCode] ?? null);
    }

    /**
     * Totéž nad definicí kódu — pro místa, která už pole definic drží
     * (`getVatCodes()`), aby pravidlo zůstalo jedno.
     */
    public static function isOutOfScopeDefinition(mixed $codeDef): bool
    {
        return is_array($codeDef) && ($codeDef['category'] ?? null) === self::CATEGORY_OUT_OF_SCOPE;
    }

    /** Get details of a single VAT code; null if not found. */
    public function getVatCode(string $countryCode, string $vatCode): ?array
    {
        $cfg = $this->loadCountryConfig($countryCode);
        return $cfg['vatCodes'][$vatCode] ?? null;
    }

    /** @return array<string, array> */
    public function getVatCategories(string $countryCode): array
    {
        $cfg = $this->loadCountryConfig($countryCode);
        return $cfg['vatCategories'] ?? [];
    }

    /** @return array<string, array> */
    public function getVatNotes(string $countryCode): array
    {
        $cfg = $this->loadCountryConfig($countryCode);
        return $cfg['vatNotes'] ?? [];
    }

    // --- Daňové skupiny položek (#223) --------------------------------------

    /**
     * Základní daňové skupiny položek země (`itemVatGroups`, #223 D2, D11)
     * v pořadí konfigurace, klíč = systémový kód skupiny. Země bez
     * konfigurace DPH nemá žádnou — nevyhazuje se, číselník se ptá i pro
     * zemi, kterou Shipard zatím nezná.
     *
     * @return array<string, array{name: string, codes: list<array{code: string, validFrom: ?string, validTo: ?string}>}>
     */
    public function getItemVatGroups(string $countryCode): array
    {
        $cfg = $this->findCountryConfig($countryCode);

        $groups = [];
        foreach ($cfg['itemVatGroups'] ?? [] as $systemCode => $def) {
            if (!is_array($def)) {
                continue;
            }
            $codes = [];
            foreach ($def['codes'] ?? [] as $entry) {
                $code = is_array($entry) ? self::nullIfEmpty($entry['code'] ?? null) : null;
                if ($code === null) {
                    continue;
                }
                $codes[] = [
                    'code'      => $code,
                    'validFrom' => self::nullIfEmpty($entry['validFrom'] ?? null),
                    'validTo'   => self::nullIfEmpty($entry['validTo'] ?? null),
                ];
            }
            $groups[(string) $systemCode] = [
                'name'  => (string) ($def['name'] ?? $systemCode),
                'codes' => $codes,
            ];
        }
        return $groups;
    }

    /**
     * Kód DPH základní skupiny k datu (`YYYY-MM-DD`, meze intervalu včetně).
     * `null` = skupina k datu kód nemá (#223 D12 — nedosazuje se nic jiného),
     * skupina neexistuje nebo země nemá konfiguraci DPH.
     */
    public function itemVatGroupCode(string $countryCode, string $systemCode, string $date): ?string
    {
        $group = $this->getItemVatGroups($countryCode)[$systemCode] ?? null;
        if ($group === null) {
            return null;
        }
        $date = substr($date, 0, 10);
        foreach ($group['codes'] as $entry) {
            if ($entry['validFrom'] !== null && $date < $entry['validFrom']) {
                continue;
            }
            if ($entry['validTo'] !== null && $date > $entry['validTo']) {
                continue;
            }
            return $entry['code'];
        }
        return null;
    }

    /**
     * Kódy DPH, které smí nést daňová skupina položky (#223 U5): tuzemský
     * výstup, ne skryté, ne tuzemské přenesení daňové povinnosti (to závisí
     * na odběrateli a chce předmět plnění). „Mimo DPH“ v nabídce je a je
     * poslední (kauce, vratný obal). Jediné místo pravidla — čte ho řádek
     * vlastní skupiny i kontrola `itemVatGroups`. Země bez konfigurace DPH
     * nemá žádný.
     *
     * @return array<string, array> keyed by VAT code slug
     */
    public function itemVatCodes(string $countryCode): array
    {
        $cfg = $this->findCountryConfig($countryCode);

        $result = [];
        $universal = [];
        foreach ($cfg['vatCodes'] ?? [] as $key => $code) {
            if (!is_array($code) || !empty($code['hidden'])) {
                continue;
            }
            if (self::isOutOfScopeDefinition($code)) {
                $universal[$key] = $code;
            } elseif (self::itemCodeProblem($code) === null) {
                $result[$key] = $code;
            }
        }
        return $result + $universal;
    }

    /**
     * Země, které mají konfiguraci DPH (`world.vat.<země>`), v pořadí
     * číselníku zemí `world.base.countries`.
     *
     * @return list<string> kódy zemí malými písmeny
     */
    public function countries(): array
    {
        $countries = $this->config->cfgItem('world.base.countries');
        if (!is_array($countries)) {
            return [];
        }
        $out = [];
        foreach (array_keys($countries) as $code) {
            $code = strtolower((string) $code);
            if ($this->findCountryConfig($code) !== null) {
                $out[] = $code;
            }
        }
        return $out;
    }

    /**
     * Proč kód nemůže nést daňová skupina položky; `null` = může. Kód
     * „Mimo DPH“ nemá směr ani místo a skupina ho nést smí (#223 D13) —
     * vlastní i základní; skrytý ne.
     */
    private static function itemCodeProblem(array $codeDef): ?string
    {
        if (self::isOutOfScopeDefinition($codeDef)) {
            return !empty($codeDef['hidden']) ? 'is hidden' : null;
        }
        if (($codeDef['direction'] ?? null) !== 'output') {
            return 'is not an output code';
        }
        if (($codeDef['place'] ?? null) !== 'domestic') {
            return 'is not a domestic code';
        }
        if (!empty($codeDef['hidden'])) {
            return 'is hidden';
        }
        if (!empty($codeDef['reverseCharge'])) {
            return 'is a reverse charge code';
        }
        return null;
    }

    // --- Tuzemské přenesení daňové povinnosti (#89 D6, D7) -------------------

    /**
     * Je kód DPH kódem tuzemského přenesení daňové povinnosti (příznak
     * `reverseCharge`, vstup i výstup)? Jen takový kód nese předmět plnění;
     * `reverseVatCode` mají i kódy EU a dovozu, které předmět nemají.
     */
    public function isReverseChargeCode(string $countryCode, ?string $vatCode): bool
    {
        if ($vatCode === null || $vatCode === '') {
            return false;
        }
        $cfg = $this->loadCountryConfig($countryCode);
        return !empty($cfg['vatCodes'][$vatCode]['reverseCharge']);
    }

    /**
     * Číselník předmětů plnění (kontrolní hlášení A.1 / B.1) v pořadí
     * konfigurace.
     *
     * @return list<array{code: string, name: string, legal: ?string, validFrom: ?string, validTo: ?string}>
     */
    public function getReverseChargeSubjects(string $countryCode): array
    {
        $cfg = $this->loadCountryConfig($countryCode);

        $out = [];
        foreach ($cfg['reverseChargeSubjects'] ?? [] as $code => $def) {
            // JSON klíč "4" je v PHP int — kód je vždy řetězec ("4a").
            $out[] = [
                'code'      => (string) $code,
                'name'      => (string) ($def['name'] ?? $code),
                'legal'     => self::nullIfEmpty($def['legal'] ?? null),
                'validFrom' => self::nullIfEmpty($def['validFrom'] ?? null),
                'validTo'   => self::nullIfEmpty($def['validTo'] ?? null),
            ];
        }
        return $out;
    }

    /**
     * Předměty plnění platné k datu (`YYYY-MM-DD`); bez data celý číselník.
     *
     * @return list<array{code: string, name: string, legal: ?string, validFrom: ?string, validTo: ?string}>
     */
    public function getReverseChargeSubjectsValidAt(string $countryCode, ?string $date): array
    {
        return array_values(array_filter(
            $this->getReverseChargeSubjects($countryCode),
            static fn (array $subject): bool => self::subjectValidAt($subject, $date),
        ));
    }

    /**
     * Existuje předmět plnění v číselníku a platí k datu? Bez data se
     * ověřuje jen existence.
     */
    public function isReverseChargeSubjectValid(string $countryCode, ?string $code, ?string $date): bool
    {
        if ($code === null || $code === '') {
            return false;
        }
        foreach ($this->getReverseChargeSubjects($countryCode) as $subject) {
            if ($subject['code'] === $code) {
                return self::subjectValidAt($subject, $date);
            }
        }
        return false;
    }

    /** @param array{validFrom: ?string, validTo: ?string} $subject */
    private static function subjectValidAt(array $subject, ?string $date): bool
    {
        if ($date === null || $date === '') {
            return true;
        }
        $date = substr($date, 0, 10);
        if ($subject['validFrom'] !== null && $date < $subject['validFrom']) {
            return false;
        }
        return $subject['validTo'] === null || $date <= $subject['validTo'];
    }

    private static function isIsoDate(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private static function nullIfEmpty(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }

    /**
     * Validate cfgItem integrity — every reference between sections must
     * resolve. Returns list of error messages (empty array = OK).
     *
     * @return array<string>
     */
    public function validateCountryConfig(string $countryCode): array
    {
        $cfg = $this->loadCountryConfig($countryCode);
        $errors = [];

        $codeKeys = array_keys($cfg['vatCodes'] ?? []);
        $categoryKeys = array_keys($cfg['vatCategories'] ?? []);
        $noteKeys = array_keys($cfg['vatNotes'] ?? []);

        foreach ($cfg['vatPercents'] ?? [] as $i => $entry) {
            $code = $entry['code'] ?? null;
            if (!in_array($code, $codeKeys, true)) {
                $errors[] = "vatPercents[{$i}]: unknown code '{$code}'";
            }
        }

        foreach ($cfg['vatCodes'] ?? [] as $key => $code) {
            if (isset($code['reverseVatCode'])
                && !in_array($code['reverseVatCode'], $codeKeys, true)) {
                $errors[] = "vatCodes['{$key}']: reverseVatCode '{$code['reverseVatCode']}' not found";
            }
            if (isset($code['category'])
                && !in_array($code['category'], $categoryKeys, true)) {
                $errors[] = "vatCodes['{$key}']: unknown category '{$code['category']}'";
            }
            if (isset($code['note'])
                && !in_array($code['note'], $noteKeys, true)) {
                $errors[] = "vatCodes['{$key}']: unknown note '{$code['note']}'";
            }
            // Druh plnění pro odvození kódu z přijatého dokladu
            // (VatCodeDerivation) — jen goods / services.
            if (isset($code['supplyKind'])
                && !in_array($code['supplyKind'], self::SUPPLY_KINDS, true)) {
                $errors[] = "vatCodes['{$key}']: unknown supplyKind '{$code['supplyKind']}'";
            }
            // Kód „Mimo DPH“ je univerzální (#164 U2): bez místa, směru
            // a výkazu. Ostatní kódy místo i směr mít musí — chybějící místo
            // by filtr tiše bral jako tuzemsko.
            if (self::isOutOfScopeDefinition($code)) {
                foreach (self::OUT_OF_SCOPE_FORBIDDEN as $property) {
                    if (array_key_exists($property, $code)) {
                        $errors[] = "vatCodes['{$key}']: out-of-scope code must not have '{$property}'";
                    }
                }
                continue;
            }
            foreach (['place', 'direction'] as $property) {
                if (!isset($code[$property]) || $code[$property] === '') {
                    $errors[] = "vatCodes['{$key}']: missing {$property}";
                }
            }
        }

        // Předměty plnění tuzemského přenesení: název a tvar dat platnosti —
        // překlep v datu by předmět tiše vyřadil (nebo nechal platit navždy).
        foreach ($cfg['reverseChargeSubjects'] ?? [] as $key => $subject) {
            if (!is_array($subject) || trim((string) ($subject['name'] ?? '')) === '') {
                $errors[] = "reverseChargeSubjects['{$key}']: missing name";
                continue;
            }
            foreach (['validFrom', 'validTo'] as $bound) {
                $value = $subject[$bound] ?? null;
                if ($value !== null && $value !== '' && !self::isIsoDate($value)) {
                    $errors[] = "reverseChargeSubjects['{$key}']: invalid {$bound} '"
                        . (is_scalar($value) ? $value : '?') . "'";
                }
            }
            if (!empty($subject['validFrom']) && !empty($subject['validTo'])
                && $subject['validFrom'] > $subject['validTo']) {
                $errors[] = "reverseChargeSubjects['{$key}']: validFrom is after validTo";
            }
        }

        array_push($errors, ...self::itemVatGroupErrors($cfg));

        return $errors;
    }

    /**
     * Kontrola `itemVatGroups` (#223): skupina má název a aspoň jeden kód;
     * kód existuje a smí ho nést skupina položky ({@see itemCodeProblem()} —
     * i „Mimo DPH“, D13); data platnosti mají tvar a pořadí;
     * intervaly jedné skupiny se nepřekrývají; kód má sazbu na začátku
     * intervalu (interval bez začátku k svému konci) a interval bez konce
     * má i sazbu bez konce — jinak by skupina dala kód, ke kterému doklad
     * sazbu nenajde.
     *
     * @return list<string>
     */
    private static function itemVatGroupErrors(array $cfg): array
    {
        $errors = [];
        foreach ($cfg['itemVatGroups'] ?? [] as $key => $group) {
            $where = "itemVatGroups['{$key}']";
            if (!is_array($group) || trim((string) ($group['name'] ?? '')) === '') {
                $errors[] = "{$where}: missing name";
                continue;
            }
            $entries = $group['codes'] ?? null;
            if (!is_array($entries) || $entries === []) {
                $errors[] = "{$where}: missing codes";
                continue;
            }

            /** @var array<int, array{0: string, 1: string}> $intervals index → [od, do] pro kontrolu překryvu */
            $intervals = [];
            foreach (array_values($entries) as $i => $entry) {
                $at = "{$where}.codes[{$i}]";
                $code = is_array($entry) ? self::nullIfEmpty($entry['code'] ?? null) : null;
                if ($code === null) {
                    $errors[] = "{$at}: missing code";
                    continue;
                }
                $codeDef = $cfg['vatCodes'][$code] ?? null;
                if (!is_array($codeDef)) {
                    $errors[] = "{$at}: unknown code '{$code}'";
                } else {
                    $problem = self::itemCodeProblem($codeDef);
                    if ($problem !== null) {
                        $errors[] = "{$at}: code '{$code}' {$problem}";
                    }
                }

                $datesValid = true;
                foreach (['validFrom', 'validTo'] as $bound) {
                    $value = $entry[$bound] ?? null;
                    if ($value !== null && $value !== '' && !self::isIsoDate($value)) {
                        $errors[] = "{$at}: invalid {$bound} '" . (is_scalar($value) ? $value : '?') . "'";
                        $datesValid = false;
                    }
                }
                if (!$datesValid) {
                    continue;
                }
                $from = self::nullIfEmpty($entry['validFrom'] ?? null);
                $to = self::nullIfEmpty($entry['validTo'] ?? null);
                if ($from !== null && $to !== null && $from > $to) {
                    $errors[] = "{$at}: validFrom is after validTo";
                    continue;
                }
                $intervals[$i] = [$from ?? '0000-00-00', $to ?? '9999-12-31'];

                if (!is_array($codeDef)) {
                    continue;
                }
                $checkAt = $from ?? $to;
                if ($checkAt !== null && self::percentAt($cfg, $code, $checkAt) === null) {
                    $errors[] = "{$at}: code '{$code}' has no rate on {$checkAt}";
                }
                if ($to === null && !self::hasOpenEndedPercent($cfg, $code)) {
                    $errors[] = "{$at}: interval has no end but code '{$code}' has no open-ended rate";
                }
            }

            foreach ($intervals as $i => [$fromA, $toA]) {
                foreach ($intervals as $j => [$fromB, $toB]) {
                    if ($j > $i && $fromA <= $toB && $fromB <= $toA) {
                        $errors[] = "{$where}: codes[{$i}] overlaps codes[{$j}]";
                    }
                }
            }
        }
        return $errors;
    }

    /** Sazba kódu k datu z `vatPercents`; `null` = k datu žádná není. */
    private static function percentAt(array $cfg, string $vatCode, string $date): ?float
    {
        foreach ($cfg['vatPercents'] ?? [] as $entry) {
            if (($entry['code'] ?? null) !== $vatCode) {
                continue;
            }
            if ($entry['from'] !== '0000-00-00' && $date < $entry['from']) {
                continue;
            }
            if ($entry['to'] !== '0000-00-00' && $date > $entry['to']) {
                continue;
            }
            return (float) $entry['value'];
        }
        return null;
    }

    /** Má kód sazbu bez konce platnosti? */
    private static function hasOpenEndedPercent(array $cfg, string $vatCode): bool
    {
        foreach ($cfg['vatPercents'] ?? [] as $entry) {
            if (($entry['code'] ?? null) === $vatCode && ($entry['to'] ?? null) === '0000-00-00') {
                return true;
            }
        }
        return false;
    }

    private function loadCountryConfig(string $countryCode): array
    {
        $data = $this->findCountryConfig($countryCode);
        if ($data === null) {
            throw new \LogicException(
                "VAT configuration for country '{$countryCode}' not found",
            );
        }
        return $data;
    }

    /** Konfigurace DPH země; `null` = země ji nemá. */
    private function findCountryConfig(string $countryCode): ?array
    {
        if (isset($this->cache[$countryCode])) {
            return $this->cache[$countryCode];
        }

        $data = $this->config->cfgItem("world.vat.{$countryCode}");
        if (!is_array($data)) {
            return null;
        }

        return $this->cache[$countryCode] = $data;
    }
}
