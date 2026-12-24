<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

use Shipard\Core\MiniApp\MiniAppApi;
use Shipard\Core\MiniApp\MiniAppContext;
use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Economy\Pos\Sale\Registers;
use Shipard\Module\Economy\Pos\Sale\RegisterScreen;
use Shipard\Module\Economy\Pos\Sale\SaleService;
use Shipard\Module\Economy\Pos\Sale\SaleStore;

/**
 * Operace miniaplikace `pos` — prodejní obrazovky kasy (#222 D1, D6).
 *
 * Třída jen **rozděluje operace** a čte tvar vstupu; pravidla jsou ve
 * službách bez HTTP (`Sale\`). Co zapisuje, je `POST` — ve zdroji dat jen
 * ke čtení ho odmítne už `ReadOnlyPolicy`. Čas bere z kontextu.
 *
 * | Operace | Metoda | Co dělá |
 * |---|---|---|
 * | `registers` | GET | kasy k výběru |
 * | `open` | GET | kasa, skupiny s prodejnými tlačítky a rozpracovaný prodej podle UUID |
 * | `save` | POST | celý prodej s revizí → potvrzený stav, nebo stav ze serveru |
 * | `cancel` | POST | zrušení rozpracovaného prodeje |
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
        ];
    }

    public function run(string $operation, array $input, MiniAppContext $ctx): array
    {
        return match ($operation) {
            'registers' => $this->screen($ctx)->registers(),
            'open'      => $this->screen($ctx)->open(
                self::id($input, 'register'),
                self::uuid($input, 'sale', required: false),
                $this->currency($ctx),
                $ctx->now->format('Y-m-d'),
            ),
            'save'      => $this->save($input, $ctx),
            'cancel'    => $this->cancel($input, $ctx),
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

    // ── Služby (přepsatelné v testech) ──────────────────────────────────────

    protected function screen(MiniAppContext $ctx): RegisterScreen
    {
        return new RegisterScreen(new Registers($ctx->db), new SaleStore($ctx->db), $this->availability($ctx), Texts::of($ctx->config));
    }

    protected function sales(MiniAppContext $ctx): SaleService
    {
        return new SaleService(new SaleStore($ctx->db), new Registers($ctx->db), $this->availability($ctx), Texts::of($ctx->config));
    }

    /** Prodejnost položek k dnešku zdroje dat — dnešek dává kontext, ne hodiny procesu. */
    protected function availability(MiniAppContext $ctx): ButtonAvailability
    {
        if ($ctx->config === null) {
            throw new \LogicException('The point of sale needs the compiled configuration of the data source.');
        }
        return ButtonAvailability::create($ctx->db, $ctx->config, $ctx->dsConfig, new SettingsStore($ctx->db), $ctx->now->format('Y-m-d'));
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
