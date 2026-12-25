<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Module\Core\Exchange\Common\ApplyResult;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\Texts;

/**
 * Úhrada prodeje (#222 D7, U33–U38): z rozpracovaného prodeje udělá
 * prodejku V pořádku a prodej dokončí — **v jedné transakci**. Buď vznikne
 * doklad a prodej je dokončený s odkazem na něj, nebo se nestane nic.
 *
 * Výsledek je stav, podle kterého se obrazovka zařídí, ne chyba:
 *
 *  - `paid` — zaplaceno, `sale` nese prodejku. **Dokončený prodej vrací
 *    `paid` s touž prodejkou** — opakovaná úhrada po ztracené odpovědi tak
 *    nic nezaloží podruhé (U33, U34);
 *  - `conflict` — prodej mezitím změnilo jiné okno, nebo server počítá jinou
 *    částku k úhradě, než obsluha viděla; nic nevzniklo a `sale` je stav ze
 *    serveru (U35);
 *  - `missing` — prodej server nezná (zrušilo ho jiné okno nebo úklid);
 *  - `refused` — prodejku nejde vystavit; `details` říkají proč, u řádku
 *    prodeje (`rows.<n>`), kde to jde, jinak `_form`. Prodej zůstává
 *    rozpracovaný a po nápravě jde zaplatit (U37, U38);
 *  - `busy` — tentýž prodej právě platí jiné volání; obrazovka to zkusí znovu.
 *
 * Chyba vstupu (kasa, na které nejde prodávat, prodej jiné kasy, prázdný
 * prodej, úhrada, kterou kasa nepřijímá) je {@see MiniAppInputException}.
 * Stav kasy se ověřuje až po prodeji: **dokončený prodej uvedené kasy vrací
 * `paid` vždy** — i když kasa mezitím přestala prodávat nebo už není (U44).
 *
 * **Souběh.** Zámek podle původu prodejky (UUID prodeje) se bere před
 * transakcí a drží do jejího commitu; uvnitř se prodej přečte znovu se
 * zámkem řádku, takže souběžné uložení téhož prodeje počká a najde ho
 * dokončený. Druhá úhrada po uvolnění zámku najde prodej dokončený a vrátí
 * tutéž prodejku.
 */
final class SalePayment
{
    public const string PAID = 'paid';
    public const string CONFLICT = 'conflict';
    public const string MISSING = 'missing';
    public const string REFUSED = 'refused';
    public const string BUSY = 'busy';

    /** Důvody neprodejnosti, které úhradu zastaví — položka by se prodala se základní sazbou (U37). */
    private const array VAT_REASONS = [
        ButtonAvailability::NO_VAT_GROUP,
        ButtonAvailability::NO_VAT_CODE,
        ButtonAvailability::NO_VAT_RATE,
    ];

    public function __construct(
        private readonly SaleStore $store,
        private readonly Registers $registers,
        private readonly ButtonAvailability $availability,
        private readonly Payables $payables,
        private readonly SaleDocuments $documents,
        private readonly Texts $texts,
    ) {}

    /**
     * @param int $revision revize prodeje, kterou obsluha platí
     * @param string $method `Payables::CASH` | `Payables::CARD`
     * @param float $amount částka k úhradě, kterou obsluha viděla
     * @return array{status: string, sale?: array<string, mixed>, details?: list<array{field: string, code: string, message: string}>}
     */
    public function pay(string $uuid, int $registerId, int $revision, string $method, float $amount, \DateTimeImmutable $now): array
    {
        $sale = $this->store->find($uuid);
        // Nejdřív prodej, potom kasa (U44): dokončený prodej této kasy vrací
        // svou prodejku, ať je kasa v jakémkoli stavu — jinak by opakování
        // po ztracené odpovědi u kasy mezitím daně do archivu skončilo
        // chybou kasy a obrazovka by ukázala prodej jako nezaplacený.
        if ($sale !== null && !$sale->isOpen()) {
            $this->guardRegister($sale, $registerId);
            return ['status' => self::PAID, 'sale' => $sale->toPaidArray()];
        }

        $register = $this->registers->sellable($registerId)
            ?? throw MiniAppInputException::field('register', 'register_unavailable', $this->texts->t(
                'sale.registerUnavailable',
                'This register cannot be used for selling right now.',
            ));

        $early = $this->settle($sale, $register, $revision);
        if ($early !== null) {
            return $early;
        }
        \assert($sale !== null);

        if ($sale->rows === []) {
            throw MiniAppInputException::field('sale', 'sale_empty', $this->texts->t(
                'pay.saleEmpty',
                'An empty sale cannot be paid.',
            ));
        }
        $payable = $this->payable($register, $method, $sale->total);
        if (self::cents($payable) !== self::cents($amount)) {
            // Server počítá jinou částku, než obsluha viděla (U35).
            return $this->conflict($register, $sale);
        }
        $lost = $this->lostVat($sale);
        if ($lost !== []) {
            return ['status' => self::REFUSED, 'details' => $lost];
        }

        $instruction = SaleDocumentBuilder::build(
            $sale,
            (int) $register['cash_desk'],
            $method,
            $payable,
            $this->availability->isVatPayer(),
            $now->format('Y-m-d'),
        );

        if (!$this->documents->lock($instruction)) {
            return ['status' => self::BUSY];
        }
        try {
            return $this->documents->transaction(
                fn (): array => $this->complete($sale, $register, $instruction, $method, $payable, $now),
            );
        } catch (PaymentStopped $stopped) {
            return $stopped->outcome;
        } finally {
            $this->documents->unlock($instruction);
        }
    }

    /**
     * Transakce úhrady: prodej znovu se zámkem řádku → prodejka → dokončení
     * prodeje. Co prodejku zastaví, je {@see PaymentStopped} — transakce se
     * vrátí a po prodejce ani po čísle z řady nic nezůstane.
     *
     * @param array<string, mixed> $register
     * @param array<string, mixed> $instruction
     * @return array{status: string, sale: array<string, mixed>}
     */
    private function complete(StoredSale $seen, array $register, array $instruction, string $method, float $payable, \DateTimeImmutable $now): array
    {
        $sale = $this->store->findForUpdate($seen->uuid);
        $early = $this->settle($sale, $register, $seen->revision);
        if ($early !== null) {
            throw new PaymentStopped($early);
        }
        \assert($sale !== null);

        $applied = $this->documents->apply($instruction);
        if (!$applied->success || $applied->savedId === null) {
            throw new PaymentStopped(['status' => self::REFUSED, 'details' => $this->refusal($applied)]);
        }
        $docId = (int) $applied->savedId;

        // Prodejka musí vyjít přesně na částku, kterou obsluha viděla (U35) —
        // kontrolní součet pokynu má toleranci haléře, úhrada žádnou.
        $head = $this->documents->head($docId)
            ?? throw new \RuntimeException(sprintf('The receipt %d of the sale %s cannot be read back.', $docId, $seen->uuid));
        if (self::cents($head['total']) !== self::cents($payable)) {
            throw new PaymentStopped(['status' => self::REFUSED, 'details' => [[
                'field'   => '_form',
                'code'    => 'amount_mismatch',
                'message' => $this->texts->t(
                    'pay.amountMismatch',
                    'The receipt comes to {receipt}, the amount to pay was {payable} — nothing was created.',
                    ['receipt' => self::money($head['total']), 'payable' => self::money($payable)],
                ),
            ]]]);
        }

        if (!$this->store->complete($sale->uuid, $sale->revision, $docId, $method, $payable, $now)) {
            // Řádek je zamčený a revize ověřená — sem se nejde dostat jinak
            // než chybou; výjimka vrátí i prodejku.
            throw new \RuntimeException(sprintf('The sale %s could not be completed after its receipt was created.', $seen->uuid));
        }

        return [
            'status' => self::PAID,
            'sale'   => $sale->completed($docId, $head['number'], $method, $payable, $now)->toPaidArray(),
        ];
    }

    /**
     * Stavy, které úhradu ukončí dřív, než se začne platit: prodej server
     * nezná, je dokončený, nebo je v jiné revizi. `null` = platit jde.
     *
     * @param array<string, mixed> $register
     * @return array{status: string, sale?: array<string, mixed>}|null
     */
    private function settle(?StoredSale $sale, array $register, int $revision): ?array
    {
        if ($sale === null) {
            return ['status' => self::MISSING];
        }
        $this->guardRegister($sale, (int) $register['id']);
        if (!$sale->isOpen()) {
            return ['status' => self::PAID, 'sale' => $sale->toPaidArray()];
        }
        if ($sale->revision !== $revision) {
            return $this->conflict($register, $sale);
        }
        return null;
    }

    /** Prodej jiné kasy je chyba vstupu — i dokončený (U44). */
    private function guardRegister(StoredSale $sale, int $registerId): void
    {
        if ($sale->register !== $registerId) {
            throw MiniAppInputException::field('sale', 'sale_register_mismatch', $this->texts->t(
                'sale.registerMismatch',
                'The sale belongs to another register.',
            ));
        }
    }

    /**
     * Částka k úhradě způsobem, který kasa právě přijímá.
     *
     * @param array<string, mixed> $register
     */
    private function payable(array $register, string $method, float $total): float
    {
        $payables = $this->payables->of($register, $total);
        $payable = $payables[$method] ?? null;
        if ($payable === null) {
            throw MiniAppInputException::field('method', 'invalid', 'The payment method must be cash or card.');
        }
        if (!$payable['enabled']) {
            throw MiniAppInputException::field('method', 'method_unavailable', $payable['reason'] ?? $this->texts->t(
                'pay.methodUnavailable',
                'This register does not accept this payment.',
            ));
        }
        return (float) $payable['amount'];
    }

    /**
     * Řádky, jejichž položka mezitím přestala mít sazbu DPH (U37). Archiv,
     * konec platnosti ani změna ceny úhradě nebrání — řádek už v prodeji je.
     *
     * @return list<array{field: string, code: string, message: string}>
     */
    private function lostVat(StoredSale $sale): array
    {
        $this->availability->preload(array_column($sale->rows, 'item'));

        $details = [];
        foreach ($sale->rows as $index => $row) {
            $reason = $this->availability->vatReason((int) $row['item']);
            if ($reason !== null && in_array($reason, self::VAT_REASONS, true)) {
                $details[] = [
                    'field'   => 'rows.' . $index,
                    'code'    => 'item_' . $reason,
                    'message' => $this->texts->t(
                        'sale.itemUnavailable',
                        'The item cannot be sold: {reason}.',
                        ['reason' => ButtonAvailability::reasonLabel($this->texts, $reason)],
                    ),
                ];
            }
        }
        return $details;
    }

    /**
     * Proč prodejka nevznikla — nálezy pokynu slovy dokladu (U38). Nález na
     * řádku dokladu patří řádku prodeje (řádky jsou jedna k jedné), ostatní
     * celému prodeji.
     *
     * @return list<array{field: string, code: string, message: string}>
     */
    private function refusal(ApplyResult $applied): array
    {
        if ($applied->statusCode >= 500) {
            // Vnitřní chyba uložení není důvod pro obsluhu — ať ji runner zapíše do logu.
            throw new \RuntimeException('The receipt could not be saved: ' . ($applied->errorMessage ?? 'unknown error'));
        }

        $details = [];
        $issues = $applied->canonical['_resolve']['issues'] ?? [];
        foreach (is_array($issues) ? $issues : [] as $issue) {
            if (!is_array($issue) || ($issue['severity'] ?? null) !== 'error') {
                continue;
            }
            $path = (string) ($issue['path'] ?? '');
            $details[] = [
                'field'   => preg_match('/^rows\.(\d+)(\.|$)/', $path, $m) === 1 ? 'rows.' . $m[1] : '_form',
                'code'    => (string) ($issue['code'] ?? $applied->errorCode ?? 'refused'),
                'message' => (string) ($issue['message'] ?? ''),
            ];
        }
        if ($details === []) {
            $details[] = [
                'field'   => '_form',
                'code'    => (string) ($applied->errorCode ?? 'refused'),
                'message' => (string) ($applied->errorMessage ?? ''),
            ];
        }
        return $details;
    }

    /**
     * @param array<string, mixed> $register
     * @return array{status: string, sale: array<string, mixed>}
     */
    private function conflict(array $register, StoredSale $sale): array
    {
        return [
            'status' => self::CONFLICT,
            'sale'   => $sale->toArray() + ['payables' => $this->payables->of($register, $sale->total)],
        ];
    }

    private static function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }

    private static function money(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}
