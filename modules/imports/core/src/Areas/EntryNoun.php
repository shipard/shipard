<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Vlastnost oblasti plánu **jméno toho, co se v oblasti rozhoduje**
 * (`entryNoun`, #225 D21): rady a Další krok stránky Převod dat místo
 * „položky mapy“ řeknou „14 účtů“, „3 druhy položek“, „1 osoba“.
 *
 * Zapisuje se textem ve tvaru ICU MessageFormat s plurálem nad `{count}`
 * — tvar se pojí s počtem (`#`), v češtině první a čtvrtý pád („1 účet“,
 * „3 účty“, „14 účtů“). Oblast bez vlastnosti má obecné „hodnoty“
 * ({@see \Shipard\Module\Imports\Core\Ui\Page\EntryNouns}).
 */
final readonly class EntryNoun
{
    /** @param string $pattern vzor ICU s plurálem nad `{count}` */
    public function __construct(public string $pattern)
    {
    }

    /**
     * @throws \InvalidArgumentException vlastnost nemá platný tvar
     */
    public static function fromArray(mixed $value, string $areaId): ?self
    {
        if ($value === null) {
            return null;
        }
        $where = "Conversion plan: area '{$areaId}': 'entryNoun'";
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException("{$where} must be a non-empty text");
        }
        $pattern = trim($value);
        if (!str_contains($pattern, '{count')) {
            throw new \InvalidArgumentException("{$where} must say the count — an ICU plural over {count}");
        }
        try {
            $formatted = \MessageFormatter::formatMessage('en', $pattern, ['count' => 2]);
        } catch (\Throwable) {
            $formatted = false;
        }
        if (!is_string($formatted) || $formatted === '') {
            throw new \InvalidArgumentException("{$where} is not a valid ICU message");
        }
        return new self($pattern);
    }

    /** „14 účtů“; `null`, když vzor nejde složit — volající řekne obecné jméno. */
    public function withCount(int $count, string $language): ?string
    {
        try {
            $text = \MessageFormatter::formatMessage($language, $this->pattern, ['count' => $count]);
        } catch (\Throwable) {
            return null;
        }
        return is_string($text) && $text !== '' ? $text : null;
    }
}
