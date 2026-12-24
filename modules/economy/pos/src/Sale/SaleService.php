<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\Texts;

/**
 * Uložení a zrušení rozpracovaného prodeje (#222 D6, D7, U13–U16, U21).
 *
 * Ukládá se **vždy celý prodej** s revizí, ze které okno vychází. Výsledek
 * není chyba, ale stav, podle kterého se obrazovka zařídí:
 *
 *  - `saved` — uloženo, v `sale` je potvrzený stav s novou revizí
 *    a částkami k úhradě podle způsobu (`payables`, U30);
 *  - `conflict` — na serveru je jiná revize s jinými řádky; nic se
 *    nepřepsalo a v `sale` je stav ze serveru (U15);
 *  - `missing` — prodej, který okno zná, na serveru není (zrušilo ho jiné
 *    okno nebo ho smazal úklid);
 *  - `done` — prodej je dokončený, uložit ani zrušit nejde.
 *
 * Uložení řádků, které na serveru už jsou (opakované odeslání po ztracené
 * odpovědi), je `saved` bez zápisu — ať je revize jakákoli (U14).
 *
 * Chyba vstupu (neplatný řádek, cena, kterou obsluha zadat nesmí, kasa, na
 * které nejde prodávat, prodej jiné kasy) je {@see MiniAppInputException}.
 */
final class SaleService
{
    public const string SAVED = 'saved';
    public const string CONFLICT = 'conflict';
    public const string MISSING = 'missing';
    public const string DONE = 'done';
    public const string CANCELLED = 'cancelled';

    public function __construct(
        private readonly SaleStore $store,
        private readonly Registers $registers,
        private readonly ButtonAvailability $availability,
        private readonly Texts $texts,
        private readonly Payables $payables,
    ) {}

    /**
     * @param mixed $rows řádky z prodejní obrazovky ({@see SaleRows::confirm()})
     * @return array{status: string, sale?: array<string, mixed>}
     */
    public function save(string $uuid, int $registerId, int $baseRevision, mixed $rows, ?int $userId, \DateTimeImmutable $now): array
    {
        $register = $this->register($registerId);
        $stored = $this->store->find($uuid);

        if ($stored === null) {
            if ($baseRevision > 0) {
                return ['status' => self::MISSING];
            }
            $confirmed = $this->confirm($register, $rows, []);
            if ($this->store->insert($uuid, $registerId, $userId, $confirmed->rows, $confirmed->total, $now)) {
                return $this->saved($register, new StoredSale($uuid, $registerId, SaleState::OPEN, $confirmed->rows, 1, $confirmed->total));
            }
            // Souběžné první uložení dvou oken: prohrálo tohle, rozhodne stav na serveru.
            $stored = $this->store->find($uuid);
            if ($stored === null) {
                return ['status' => self::MISSING];
            }
            return $this->settle($register, $registerId, $rows, $stored);
        }

        $this->guardRegister($stored, $registerId);
        if (!$stored->isOpen()) {
            return ['status' => self::DONE];
        }
        if ($stored->revision !== $baseRevision) {
            return $this->settle($register, $registerId, $rows, $stored);
        }

        $confirmed = $this->confirm($register, $rows, $stored->rows);
        if ($this->store->update($uuid, $baseRevision, $confirmed->rows, $confirmed->total, $now)) {
            return $this->saved($register, new StoredSale($uuid, $registerId, SaleState::OPEN, $confirmed->rows, $baseRevision + 1, $confirmed->total));
        }

        // Mezi čtením a zápisem uložilo jiné okno.
        $stored = $this->store->find($uuid);
        if ($stored === null) {
            return ['status' => self::MISSING];
        }
        return $this->settle($register, $registerId, $rows, $stored);
    }

    /**
     * Zrušení rozpracovaného prodeje — záznam zmizí. Opakované zrušení
     * a zrušení prodeje, který server nezná, je také `cancelled`.
     *
     * @return array{status: string}
     */
    public function cancel(string $uuid, int $registerId): array
    {
        $stored = $this->store->find($uuid);
        if ($stored === null) {
            return ['status' => self::CANCELLED];
        }
        $this->guardRegister($stored, $registerId);
        if (!$stored->isOpen()) {
            return ['status' => self::DONE];
        }
        if ($this->store->delete($uuid)) {
            return ['status' => self::CANCELLED];
        }
        // Mezi čtením a smazáním prodej zmizel, nebo ho někdo dokončil.
        return ['status' => $this->store->find($uuid) === null ? self::CANCELLED : self::DONE];
    }

    /**
     * Na serveru je jiná revize, než ze které okno vychází: stejné řádky =
     * uloženo, jiné = konflikt se stavem ze serveru.
     *
     * @param array<string, mixed> $register
     * @return array{status: string, sale?: array<string, mixed>}
     */
    private function settle(array $register, int $registerId, mixed $rows, StoredSale $stored): array
    {
        $this->guardRegister($stored, $registerId);
        if (!$stored->isOpen()) {
            return ['status' => self::DONE];
        }
        $confirmed = $this->rows($register)->confirm($rows, $stored->rows);
        $status = $confirmed->isValid() && SaleRows::same($confirmed->rows, $stored->rows) ? self::SAVED : self::CONFLICT;

        return ['status' => $status, 'sale' => $this->sale($register, $stored)];
    }

    /**
     * @param array<string, mixed> $register
     * @param list<array<string, mixed>> $stored
     */
    private function confirm(array $register, mixed $rows, array $stored): SaleRowsResult
    {
        $confirmed = $this->rows($register)->confirm($rows, $stored);
        if (!$confirmed->isValid()) {
            throw new MiniAppInputException($confirmed->errors);
        }
        return $confirmed;
    }

    /** @param array<string, mixed> $register */
    private function rows(array $register): SaleRows
    {
        $buttons = [];
        foreach ($this->registers->buttons((int) $register['id']) as $button) {
            $buttons[(int) $button['id']] = [
                'item'  => (int) $button['item'],
                'label' => (string) ($button['label'] ?? ''),
                'ask'   => (string) ($button['ask'] ?? 'none'),
            ];
        }
        return new SaleRows(
            $this->availability,
            $buttons,
            !empty($register['allow_price_change']),
            $this->texts,
            !empty($register['allow_item_search']),
        );
    }

    /** @return array<string, mixed> */
    private function register(int $registerId): array
    {
        return $this->registers->sellable($registerId)
            ?? throw MiniAppInputException::field('register', 'register_unavailable', $this->texts->t(
                'sale.registerUnavailable',
                'This register cannot be used for selling right now.',
            ));
    }

    /** Prodej patří kase, kterou vznikl. */
    private function guardRegister(StoredSale $stored, int $registerId): void
    {
        if ($stored->register !== $registerId) {
            throw MiniAppInputException::field('sale', 'sale_register_mismatch', $this->texts->t(
                'sale.registerMismatch',
                'The sale belongs to another register.',
            ));
        }
    }

    /**
     * @param array<string, mixed> $register
     * @return array{status: string, sale: array<string, mixed>}
     */
    private function saved(array $register, StoredSale $sale): array
    {
        return ['status' => self::SAVED, 'sale' => $this->sale($register, $sale)];
    }

    /**
     * Stav prodeje pro obrazovku — s částkami k úhradě (U30).
     *
     * @param array<string, mixed> $register
     * @return array<string, mixed>
     */
    private function sale(array $register, StoredSale $sale): array
    {
        return $sale->toArray() + ['payables' => $this->payables->of($register, $sale->total)];
    }
}
