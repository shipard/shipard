<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Imports\Core\Texts;

/**
 * Konektor dodal stejný klíč do dvou map nad jednou cílovou tabulkou
 * (#185 D93) — chyba obnovy map, obnova nic nezapsala. Je to porušené
 * pravidlo konektoru jako ostatní `\LogicException` obnovy; navíc nese
 * kolize, aby je aplikace řekla správci jeho jazykem ({@see describe()}).
 */
final class MapKeyCollision extends \LogicException
{
    /**
     * @param list<array{table: string, maps: array{0: string, 1: string}, keys: list<string>, total: int}> $collisions
     *        výsledek {@see MapKeyCollisions::find()}, neprázdný
     */
    public function __construct(public readonly array $collisions)
    {
        parent::__construct($this->describe(null));
    }

    /** Věta za každou kolizi; bez konfigurace anglicky. */
    public function describe(?ConfigRuntime $config): string
    {
        $sentences = [];
        foreach ($this->collisions as $collision) {
            $more = $collision['total'] - count($collision['keys']);
            $sentences[] = Texts::t(
                $config,
                'refresh.keyCollision',
                'The connector put the value {keys} into both maps {first} and {second} over the same table {table} — that is a connector error.',
                [
                    'keys' => implode(', ', $collision['keys']) . ($more > 0 ? " … (+{$more})" : ''),
                    'first' => $collision['maps'][0],
                    'second' => $collision['maps'][1],
                    'table' => $collision['table'],
                ],
            );
        }
        return implode(' ', $sentences);
    }
}
