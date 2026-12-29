<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Vlastnost oblasti plánu **upozornění na sloučení** (`warnMerge`, #225
 * D13): míří-li na jeden cíl dvě a víc položek mapy, seznam Položky map
 * na to upozorní — v cíli je pak nejde rozlišit (účty v účetnictví).
 *
 * Zapisuje se `true`, nebo objektem `{notice}` s větou upozornění ve
 * tvaru ICU MessageFormat s parametry `{count}` a `{target}` — v plurálu
 * vždy `#`. Bez věty platí obecná věta doplňku.
 */
final readonly class MergeWarning
{
    /** @param string|null $notice věta upozornění (ICU, `{count}`, `{target}`); `null` = obecná věta */
    public function __construct(public ?string $notice = null)
    {
    }

    /**
     * @throws \InvalidArgumentException vlastnost nemá platný tvar
     */
    public static function fromArray(mixed $value, string $areaId): ?self
    {
        if ($value === null || $value === false) {
            return null;
        }
        if ($value === true) {
            return new self();
        }
        $where = "Conversion plan: area '{$areaId}': 'warnMerge'";
        if (!is_array($value) || array_is_list($value)) {
            throw new \InvalidArgumentException("{$where} must be true or an object with 'notice'");
        }
        $unknown = array_diff(array_keys($value), ['notice']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException("{$where} has unknown keys: " . implode(', ', $unknown));
        }
        $notice = $value['notice'] ?? null;
        if (!is_string($notice) || trim($notice) === '') {
            throw new \InvalidArgumentException("{$where} needs a non-empty 'notice'");
        }
        return new self(trim($notice));
    }

    /**
     * Věta upozornění pro skupinu.
     *
     * @param string $fallback obecná věta doplňku s `{count}` a `{target}` (bez ICU)
     */
    public function sentence(int $count, string $target, string $language, string $fallback): string
    {
        if ($this->notice !== null) {
            $text = \MessageFormatter::formatMessage($language, $this->notice, ['count' => $count, 'target' => $target]);
            if (is_string($text) && $text !== '') {
                return $text;
            }
        }
        return strtr($fallback, ['{count}' => (string) $count, '{target}' => $target]);
    }
}
