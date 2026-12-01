<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport\Ssh;

/**
 * Řádek průběhu `rsync --info=progress2` (#185 task U3):
 *
 *     1,238,099  43%   11.81MB/s    0:00:02 (xfr#5, to-chk=169/396)
 *
 * `rsync` řádek přepisuje na místě — jednotlivé stavy odděluje `\r`, ne
 * konec řádku ({@see RelayedProcess} dělí obojím). Bajty jsou součet už
 * přenesených dat, oddělovač tisíců závisí na prostředí zdroje. Procenta
 * počítá `rsync` proti velikosti všech souborů přenosu; volající si celek
 * bere odjinud (odpověď `pack`, seznam příloh snímku), přesnost na procenta
 * stačí.
 */
final readonly class RsyncProgress
{
    private const string PATTERN = '/^\s*(\d[\d,.\'\x{a0}\x{202f} ]*?)\s+(\d{1,3})%\s+\S+\/s\s+\d+:\d{2}:\d{2}/u';

    private function __construct(
        public int $bytes,
        public int $percent,
    ) {
    }

    /** Průběh z jednoho řádku výstupu, nebo `null`, když řádek průběh není. */
    public static function parse(string $line): ?self
    {
        if (preg_match(self::PATTERN, $line, $match) !== 1) {
            return null;
        }
        $digits = (string) preg_replace('/\D/', '', $match[1]);
        if ($digits === '' || strlen($digits) > 18) {
            return null;
        }
        return new self((int) $digits, min(100, (int) $match[2]));
    }
}
