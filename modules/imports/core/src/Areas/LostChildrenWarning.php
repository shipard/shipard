<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Vlastnost oblasti plánu **upozornění na ztracené závislé záznamy**
 * (`warnLostChildren`, #225 D20): schválí-li člověk návrh „zmapovat“
 * hodnotě, která ve zdroji nese závislé záznamy (pravidla účtování druhu
 * položek), ty se nepřevedou — závislé záznamy vznikají jen se záznamem,
 * který převod zakládá. Potvrzení akce Schválit návrhy to řekne dřív,
 * než se to stane.
 *
 * Zapisuje se objektem `{notice}` s větou ve tvaru ICU MessageFormat:
 * `{count}` = kolika schvalovaných položek se to týká (v plurálu vždy
 * `#`), `{mode}` = název volby „ze zdroje“ v průvodci Co chci převést,
 * `{wizard}` = název průvodce. Větu zná jen plán — doplněk neví, které
 * závislé záznamy oblast má.
 */
final readonly class LostChildrenWarning
{
    /** @param string $notice věta upozornění (ICU, `{count}`, `{mode}`, `{wizard}`) */
    public function __construct(public string $notice)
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
        $where = "Conversion plan: area '{$areaId}': 'warnLostChildren'";
        if (!is_array($value) || array_is_list($value)) {
            throw new \InvalidArgumentException("{$where} must be an object with 'notice'");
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
     * Věta upozornění; `null`, když se netýká žádné položky nebo větu
     * nejde složit (chyba ve vzoru nesmí shodit potvrzení akce).
     */
    public function sentence(int $count, string $mode, string $wizard, string $language): ?string
    {
        if ($count <= 0) {
            return null;
        }
        $text = \MessageFormatter::formatMessage($language, $this->notice, ['count' => $count, 'mode' => $mode, 'wizard' => $wizard]);
        return is_string($text) && $text !== '' ? $text : null;
    }
}
