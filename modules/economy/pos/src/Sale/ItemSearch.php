<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\SearchCondition;
use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\Texts;

/**
 * Hledání položek na prodejní obrazovce (#222 D9, U25, U26) — jedno hledání
 * pro psaní obsluhy i pro čtečku:
 *
 *  - **text** najde položky, jejichž název, kód, SKU nebo EAN text obsahují
 *    (bez ohledu na diakritiku, {@see SearchCondition}), jen mezi živými
 *    položkami; přesná shoda kódu jde první;
 *  - **přesná shoda** (čtečka) najde položky, jejichž EAN, kód nebo SKU se
 *    načtenému textu rovná — i položku v archivu, aby obrazovka řekla, proč
 *    ji prodat nejde.
 *
 * Účetní položky a položky v koši se nehledají nikdy. Jestli nalezená
 * položka jde dnes prodat a za kolik, říká {@see ButtonAvailability} —
 * neprodejná se vrací s důvodem, ne vynechaná. Položka bez ceny prodat jde:
 * cenu zadá obsluha (U16), proto má `price` `null`.
 *
 * Hledá jen kasa se zapnutým hledáním; kasa bez něj prodává z tlačítek.
 *
 * Dotazy: jeden na nalezená id a hromadné načtení položek a jejich daňových
 * skupin — počet nezávisí na počtu výsledků.
 */
class ItemSearch
{
    /** Nejvíc položek v odpovědi; víc = `more` a obsluha hledání zpřesní. */
    public const int LIMIT = 30;

    /** Nejkratší hledaný text; přesná shoda (čtečka) smí být kratší. */
    public const int MIN_LENGTH = 2;

    public const int MAX_LENGTH = 64;

    /** `economy.items.itemTypes` — účetní položka se na kase neprodává. */
    private const int TYPE_ACCOUNTING = 2;

    private const array LIVE_STATES = [10, 40, 80];
    private const int STATE_ARCHIVE = 70;

    public function __construct(
        private readonly ?DataSourceConnection $db,
        private readonly Registers $registers,
        private readonly ButtonAvailability $availability,
        private readonly Texts $texts,
    ) {}

    /**
     * @param mixed $query hledaný text z adresy
     * @return array{items: list<array<string, mixed>>, more: bool}
     */
    public function search(int $registerId, mixed $query, bool $exact): array
    {
        $register = $this->registers->sellable($registerId)
            ?? throw MiniAppInputException::field('register', 'register_unavailable', $this->texts->t(
                'sale.registerUnavailable',
                'This register cannot be used for selling right now.',
            ));
        if (empty($register['allow_item_search'])) {
            throw MiniAppInputException::field('register', 'search_disabled', $this->texts->t(
                'sale.searchDisabled',
                'Item search is turned off on this register.',
            ));
        }

        $text = self::text($query, $exact);

        $ids = $this->findIds($text, $exact, self::LIMIT + 1);
        $more = count($ids) > self::LIMIT;
        $ids = array_slice($ids, 0, self::LIMIT);

        $this->availability->preload($ids);

        $items = [];
        foreach ($ids as $id) {
            // Dotaz na cenu = položka cenu mít nemusí — bez ceny ji zadá obsluha.
            $state = $this->availability->of($id, ButtonAvailability::ASK_PRICE);
            if (!$state->exists) {
                continue;
            }
            $items[] = [
                'id'        => $state->itemId,
                'code'      => $state->code,
                'name'      => $state->name,
                'unit'      => $state->unit,
                'price'     => $state->price !== null ? round($state->price, SaleRows::PRICE_DECIMALS) : null,
                'available' => $state->isAvailable(),
                'reason'    => $state->reason !== null ? ButtonAvailability::reasonLabel($this->texts, $state->reason) : null,
            ];
        }

        return ['items' => $items, 'more' => $more];
    }

    /** Hledaný text: řetězec bez okrajových mezer a řídicích znaků, v mezích délky. */
    private static function text(mixed $query, bool $exact): string
    {
        $text = is_string($query) ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $query)) : '';
        $length = mb_strlen($text);

        if ($length === 0) {
            throw MiniAppInputException::field('q', 'required', 'The search text is required.');
        }
        if ($length > self::MAX_LENGTH) {
            throw MiniAppInputException::field('q', 'too_long', sprintf('The search text can have at most %d characters.', self::MAX_LENGTH));
        }
        if (!$exact && $length < self::MIN_LENGTH) {
            throw MiniAppInputException::field('q', 'too_short', sprintf('The search text needs at least %d characters.', self::MIN_LENGTH));
        }
        return $text;
    }

    // ── DB přístup (přepsatelné v testech) ──────────────────────────────────

    /**
     * Id nalezených položek v pořadí odpovědi.
     *
     * @return list<int>
     */
    protected function findIds(string $text, bool $exact, int $limit): array
    {
        if ($this->db === null) {
            return [];
        }

        if ($exact) {
            // Přesná shoda v collation sloupce: velikost písmen nerozhoduje, diakritika ano.
            $rows = $this->db->fetchAll(
                'SELECT `id` FROM `economy_items`'
                . ' WHERE `item_type` <> %i AND `docState` IN %in'
                . ' AND (`ean` = %s OR `code` = %s OR `sku` = %s)'
                . ' ORDER BY (`docState` = %i), `name`, `id` LIMIT %i',
                self::TYPE_ACCOUNTING,
                [...self::LIVE_STATES, self::STATE_ARCHIVE],
                $text,
                $text,
                $text,
                self::STATE_ARCHIVE,
                $limit,
            );
        } else {
            [$searchSql, $searchArgs] = SearchCondition::anyContains(['`name`', '`code`', '`sku`', '`ean`'], $text);
            $rows = $this->db->fetchAll(
                'SELECT `id` FROM `economy_items`'
                . ' WHERE `item_type` <> %i AND `docState` IN %in AND ' . $searchSql
                . ' ORDER BY (`code` = %s OR `ean` = %s OR `sku` = %s) DESC, `name`, `id` LIMIT %i',
                self::TYPE_ACCOUNTING,
                self::LIVE_STATES,
                ...$searchArgs,
                ...[$text, $text, $text, $limit],
            );
        }

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }
}
