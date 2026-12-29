<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Scope;

/**
 * Rozsah převodu, jak ho nese řádek zdroje převodu (#225 D2, D6, task U3) —
 * **jediné čtení** sloupců `scope`, `usage_from` a `convert_from` jako
 * celku: co je vybrané, odkud běží používané období a odkud období
 * dokladů.
 *
 * - `scope` = seznam vybraných voleb a doplňků plánu; `NULL` znamená, že
 *   rozsah **nikdo nevybral** (převod rozpracovaný před zavedením rozsahu).
 *   Takový zdroj se chová jako dřív: v rozsahu je celý plán, `usage_from`
 *   se nečte a používané období začíná prvním převáděným rokem.
 * - `convert_from` (první převáděný rok) platí jen pro doklady a fiskální
 *   roky.
 * - `usage_from` říká, od kdy se osoby a položky berou jako používané;
 *   `NULL` = celá historie.
 *
 * Které oblasti z voleb plynou, počítá {@see ScopeResolver}; tady je jen
 * to, co jde říct bez plánu. Zapisuje `Raw\RawRegistry`.
 */
final readonly class SourceScope
{
    /** Volba, ke které patří první převáděný rok. */
    public const string DOCUMENTS = 'documents';

    /**
     * @param list<string>|null $choices vybrané volby a doplňky; `null` = rozsah nikdo nevybral
     * @param string|null $convertFrom začátek prvního převáděného roku `YYYY-MM-DD`
     * @param string|null $usageFrom začátek používaného období `YYYY-MM-DD`; čte se jen s vybraným rozsahem
     * @param list<string> $added oblasti, které přibyly poslední změnou
     *        rozsahu a ještě nejsou hotové (`scope_added`, #225 D14)
     */
    private function __construct(
        public ?array $choices,
        public ?string $convertFrom,
        public ?string $usageFrom,
        public array $added = [],
    ) {
    }

    /** @param array<string, mixed> $source řádek zdroje převodu */
    public static function ofSource(array $source): self
    {
        return new self(
            self::decode($source['scope'] ?? null),
            self::day($source['convert_from'] ?? null),
            self::day($source['usage_from'] ?? null),
            self::decode($source['scope_added'] ?? null) ?? [],
        );
    }

    /**
     * Seznam voleb z uloženého sloupce; cokoli jiného než seznam neprázdných
     * řetězců je „nikdo nevybral“ — zdroj se pak chová jako celý plán.
     *
     * @return list<string>|null
     */
    public static function decode(mixed $stored): ?array
    {
        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }
        if (!is_array($stored) || !array_is_list($stored)) {
            return null;
        }
        foreach ($stored as $id) {
            if (!is_string($id) || $id === '') {
                return null;
            }
        }
        return array_values(array_unique($stored));
    }

    /** @param list<string> $choices */
    public static function encode(array $choices): string
    {
        return json_encode(array_values(array_unique($choices)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** Rozsah někdo vybral (i prázdný). */
    public function isChosen(): bool
    {
        return $this->choices !== null;
    }

    /** Volba nebo doplněk je vybraný; u zdroje bez vybraného rozsahu každý. */
    public function has(string $choice): bool
    {
        return $this->choices === null || in_array($choice, $this->choices, true);
    }

    /** Převádějí se doklady — první převáděný rok má význam. */
    public function hasDocuments(): bool
    {
        return $this->has(self::DOCUMENTS);
    }

    /**
     * Začátek **používaného období** — statistika a návrhy map, návrhy
     * způsobu oblastí: `usage_from`, u zdroje bez vybraného rozsahu první
     * převáděný rok. `null` = celá historie.
     */
    public function usageStart(): ?string
    {
        return $this->choices === null ? $this->convertFrom : $this->usageFrom;
    }

    /**
     * Začátek **období záznamů** — doklady a návrhy parametrů: první
     * převáděný rok; když se doklady nepřevádějí, používané období.
     */
    public function recordsStart(): ?string
    {
        return $this->hasDocuments() ? $this->convertFrom : $this->usageStart();
    }

    /**
     * Úvodní nastavení je hotové: rozsah je vybraný a s doklady i první
     * převáděný rok. U zdroje bez vybraného rozsahu stačí první rok, jako
     * dřív.
     */
    public function isSet(): bool
    {
        if ($this->choices === null) {
            return $this->convertFrom !== null;
        }
        return !$this->hasDocuments() || $this->convertFrom !== null;
    }

    /**
     * Používané období nesmí začínat později než období dokladů — osobě
     * z převáděného dokladu by chyběl návrh. `true` = hodnoty se rozcházejí.
     */
    public static function usageStartsTooLate(?string $usageFrom, ?string $convertFrom): bool
    {
        return $usageFrom !== null && $convertFrom !== null && $usageFrom > $convertFrom;
    }

    private static function day(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        return is_string($value) && $value !== '' ? substr($value, 0, 10) : null;
    }
}
