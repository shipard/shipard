<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

use Shipard\Core\MiniApp\MiniAppApi;
use Shipard\Core\MiniApp\MiniAppContext;
use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Economy\Pos\Device\DeviceSettings;
use Shipard\Module\Core\Exchange\Document\DocumentApplier;
use Shipard\Module\Economy\Pos\Sale\ApplierSaleDocuments;
use Shipard\Module\Economy\Pos\Sale\ItemSearch;
use Shipard\Module\Economy\Pos\Sale\Payables;
use Shipard\Module\Economy\Pos\Sale\Registers;
use Shipard\Module\Economy\Pos\Sale\RegisterScreen;
use Shipard\Module\Economy\Pos\Sale\SalePayment;
use Shipard\Module\Economy\Pos\Sale\SaleService;
use Shipard\Module\Economy\Pos\Sale\SaleStore;
use Shipard\Module\Economy\Pos\Sale\TodaySales;

/**
 * Operace miniaplikace `pos` — prodejní obrazovky kasy (#222 D1, D6).
 *
 * Třída jen **rozděluje operace** a čte tvar vstupu; pravidla jsou ve
 * službách bez HTTP (`Sale\`). Co zapisuje, je `POST` — ve zdroji dat jen
 * ke čtení ho odmítne už `ReadOnlyPolicy`. Čas bere z kontextu.
 *
 * | Operace | Metoda | Co dělá |
 * |---|---|---|
 * | `registers` | GET | kasy k výběru podle zařízení (`deviceId` z mostu, nepovinné) |
 * | `open` | GET | kasa, skupiny s prodejnými tlačítky, rychlé bankovky a rozpracovaný prodej podle UUID |
 * | `save` | POST | celý prodej s revizí → potvrzený stav s částkami k úhradě, nebo stav ze serveru |
 * | `cancel` | POST | zrušení rozpracovaného prodeje |
 * | `pay` | POST | úhrada: prodejka V pořádku a dokončení prodeje v jedné transakci |
 * | `search` | GET | hledání položek textem; `exact=1` = přesná shoda EAN, kódu nebo SKU (čtečka) |
 * | `sales` | GET | dnešní dokončené prodeje kasy se stavem prodejky |
 */
class PosApi implements MiniAppApi
{
    /** Největší tělo operace zápisu — prodej má nejvýš 100 krátkých řádků. */
    public const int MAX_BODY_BYTES = 65536;

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function operations(): array
    {
        return [
            'registers' => 'GET',
            'open'      => 'GET',
            'save'      => 'POST',
            'cancel'    => 'POST',
            'pay'       => 'POST',
            'search'    => 'GET',
            'sales'     => 'GET',
        ];
    }

    public function run(string $operation, array $input, MiniAppContext $ctx): array
    {
        return match ($operation) {
            'registers' => $this->screen($ctx)->registers($input['deviceId'] ?? null),
            'open'      => $this->screen($ctx)->open(
                self::id($input, 'register'),
                self::uuid($input, 'sale', required: false),
                $this->currency($ctx),
                $ctx->now->format('Y-m-d'),
                $this->quickCash($ctx),
            ),
            'save'      => $this->save($input, $ctx),
            'cancel'    => $this->cancel($input, $ctx),
            'pay'       => $this->pay($input, $ctx),
            'search'    => $this->search($ctx)->search(
                self::id($input, 'register'),
                $input['q'] ?? null,
                self::flag($input, 'exact'),
            ),
            'sales'     => $this->todaySales($ctx)->of(self::id($input, 'register'), $ctx->now),
        };
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function save(array $input, MiniAppContext $ctx): array
    {
        self::guardBody($ctx);

        return $this->sales($ctx)->save(
            (string) self::uuid($input, 'sale', required: true),
            self::id($input, 'register'),
            self::revision($input),
            $input['rows'] ?? null,
            $ctx->userId,
            $ctx->now,
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function cancel(array $input, MiniAppContext $ctx): array
    {
        self::guardBody($ctx);

        return $this->sales($ctx)->cancel(
            (string) self::uuid($input, 'sale', required: true),
            self::id($input, 'register'),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function pay(array $input, MiniAppContext $ctx): array
    {
        self::guardBody($ctx);

        $method = $input['method'] ?? null;
        if (!is_string($method) || !isset(Payables::METHOD_CODES[$method])) {
            throw MiniAppInputException::field('method', 'invalid', 'The field method must be cash or card.');
        }

        // Tvar vstupu dřív než služba — špatný vstup je 422, i kdyby úhrada nešla sestavit.
        $uuid = (string) self::uuid($input, 'sale', required: true);
        $register = self::id($input, 'register');
        $revision = self::revision($input);
        $amount = self::amount($input);

        return $this->payment($ctx)->pay($uuid, $register, $revision, $method, $amount, $ctx->now);
    }

    // ── Služby (přepsatelné v testech) ──────────────────────────────────────

    protected function screen(MiniAppContext $ctx): RegisterScreen
    {
        return new RegisterScreen(
            new Registers($ctx->db),
            new SaleStore($ctx->db),
            $this->availability($ctx),
            Texts::of($ctx->config),
            $this->payables($ctx),
            new DeviceSettings($ctx->db),
        );
    }

    protected function sales(MiniAppContext $ctx): SaleService
    {
        return new SaleService(
            new SaleStore($ctx->db),
            new Registers($ctx->db),
            $this->availability($ctx),
            Texts::of($ctx->config),
            $this->payables($ctx),
        );
    }

    /**
     * Úhrada zakládá prodejku — bez registru dokumentů, tabulek a dispečera
     * událostí by vznikla nezaúčtovaná a mimo evidenci tržeb, proto je jejich
     * chybění chyba, ne tichý zápis.
     */
    protected function payment(MiniAppContext $ctx): SalePayment
    {
        if ($ctx->config === null || $ctx->dsConfig === null || $ctx->documents === null || $ctx->dispatcher === null || $ctx->tables === []) {
            throw new \LogicException('Paying a sale needs the document registry, table definitions and the event dispatcher of the data source.');
        }
        $db = $ctx->db->getDibiConnection();

        return new SalePayment(
            new SaleStore($ctx->db),
            new Registers($ctx->db),
            $this->availability($ctx),
            $this->payables($ctx),
            new ApplierSaleDocuments(
                $db,
                DocumentApplier::create($db, $ctx->config, $ctx->dsConfig, $ctx->documents, $ctx->tables, $ctx->dispatcher),
            ),
            Texts::of($ctx->config),
        );
    }

    protected function search(MiniAppContext $ctx): ItemSearch
    {
        return new ItemSearch($ctx->db, new Registers($ctx->db), $this->availability($ctx), Texts::of($ctx->config));
    }

    protected function todaySales(MiniAppContext $ctx): TodaySales
    {
        return new TodaySales($ctx->db, new Registers($ctx->db), Texts::of($ctx->config));
    }

    /** Prodejnost položek k dnešku zdroje dat — dnešek dává kontext, ne hodiny procesu. */
    protected function availability(MiniAppContext $ctx): ButtonAvailability
    {
        if ($ctx->config === null) {
            throw new \LogicException('The point of sale needs the compiled configuration of the data source.');
        }
        return ButtonAvailability::create($ctx->db, $ctx->config, $ctx->dsConfig, new SettingsStore($ctx->db), $ctx->now->format('Y-m-d'));
    }

    /** Částky k úhradě podle pravidel dokladu a dostupnost karty (U30, U32). */
    protected function payables(MiniAppContext $ctx): Payables
    {
        return Payables::create($ctx->db, $ctx->config, $ctx->dsConfig, $this->currency($ctx), Texts::of($ctx->config));
    }

    /**
     * Rychlé bankovky měny kasy (U31) — měna bez záznamu v konfiguraci je nemá.
     *
     * @return list<int|float>
     */
    protected function quickCash(MiniAppContext $ctx): array
    {
        $notes = $ctx->config?->cfgItem('economy.pos.quickCash');
        $notes = is_array($notes) ? ($notes[strtolower($this->currency($ctx))] ?? null) : null;

        return is_array($notes) ? array_values(array_filter($notes, 'is_numeric')) : [];
    }

    /** Domácí měna zdroje dat — v ní jsou ceny položek i pokladna kasy (U3). */
    protected function currency(MiniAppContext $ctx): string
    {
        return strtoupper((string) ((new SettingsStore($ctx->db))->get('economy.homeCurrency') ?? 'CZK'));
    }

    // ── Tvar vstupu ─────────────────────────────────────────────────────────

    private static function guardBody(MiniAppContext $ctx): void
    {
        if ($ctx->bodyLength > self::MAX_BODY_BYTES) {
            throw MiniAppInputException::field(
                '_form',
                'too_large',
                sprintf('The request body is larger than %d bytes', self::MAX_BODY_BYTES),
            );
        }
    }

    /**
     * Id záznamu — z těla číslo, z adresy číselný řetězec.
     *
     * @param array<string, mixed> $input
     */
    private static function id(array $input, string $field): int
    {
        $value = $input[$field] ?? null;
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/D', $value) === 1) {
            return (int) $value;
        }
        throw MiniAppInputException::field($field, 'invalid', sprintf('The field %s must be a record id.', $field));
    }

    /**
     * Přepínač z adresy: `1` / `true` zapnuto, chybějící a `0` / `false` vypnuto.
     *
     * @param array<string, mixed> $input
     */
    private static function flag(array $input, string $field): bool
    {
        $value = $input[$field] ?? null;
        return match (true) {
            $value === null, $value === '', $value === '0', $value === 'false', $value === false, $value === 0 => false,
            $value === '1', $value === 'true', $value === true, $value === 1 => true,
            default => throw MiniAppInputException::field($field, 'invalid', sprintf('The field %s must be 0 or 1.', $field)),
        };
    }

    /**
     * UUID prodeje malými písmeny — sloupec ho porovnává přesně.
     *
     * @param array<string, mixed> $input
     */
    private static function uuid(array $input, string $field, bool $required): ?string
    {
        $value = $input[$field] ?? null;
        if (!$required && ($value === null || $value === '')) {
            return null;
        }
        $value = is_string($value) ? strtolower($value) : '';
        if (preg_match(self::UUID_PATTERN, $value) !== 1) {
            throw MiniAppInputException::field($field, 'invalid', sprintf('The field %s must be a UUID.', $field));
        }
        return $value;
    }

    /**
     * Částka, kterou obsluha viděla — nezáporné číslo s nejvýš dvěma desetinnými místy.
     *
     * @param array<string, mixed> $input
     */
    private static function amount(array $input): float
    {
        $value = $input['amount'] ?? null;
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < 0
            || $value > 9999999999.99 || abs(round((float) $value, 2) - (float) $value) > 1e-9) {
            throw MiniAppInputException::field('amount', 'invalid', 'The field amount must be a non-negative amount with at most 2 decimal places.');
        }
        return round((float) $value, 2);
    }

    /**
     * Revize, ze které uložení vychází; 0 = prodej, který server ještě nezná.
     *
     * @param array<string, mixed> $input
     */
    private static function revision(array $input): int
    {
        $value = $input['revision'] ?? null;
        if (!is_int($value) || $value < 0) {
            throw MiniAppInputException::field('revision', 'invalid', 'The field revision must be a non-negative integer.');
        }
        return $value;
    }
}
