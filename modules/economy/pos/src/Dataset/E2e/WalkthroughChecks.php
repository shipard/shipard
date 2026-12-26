<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Dataset\E2e;

use Shipard\Module\Core\Exchange\Dataset\Verify\CheckResult;
use Shipard\Module\Economy\Pos\Sale\Payables;
use Shipard\Module\Economy\Pos\Sale\SaleState;

/**
 * Ověření průchodu kasy na serveru (#224 U19): porovná, co scénář zapsal,
 * že prodal ({@see PerformedSales}), s tím, co drží zdroj dat
 * ({@see SalesSnapshot}). Čistá funkce — nic nečte ani nezapisuje.
 *
 * Kontroly: prodejky scénáře souhlasí přesně a žádná není navíc; částka,
 * úhrada, pokladna a řádky; stav V pořádku a zaúčtováno; deník bez chybového
 * řádku a vyrovnaný; úhrada kartou s osobou terminálu; žádný rozepsaný
 * prodej. Prodej bez prodejky a prodejku navíc hlásí jen první kontrola —
 * ostatní je přeskočí, aby jeden nález nebyl v reportu šestkrát.
 */
final class WalkthroughChecks
{
    public const string RECEIPTS = 'pos.receipts';
    public const string CONTENT = 'pos.content';
    public const string STATE = 'pos.state';
    public const string JOURNAL = 'pos.journal';
    public const string CARD = 'pos.card';
    public const string SALES = 'pos.sales';

    private const int STATE_CONFIRMED = 40;
    private const int ACCOUNTED = 1;

    /** @return list<CheckResult> */
    public static function run(PerformedSales $performed, SalesSnapshot $snapshot): array
    {
        [$matched, $receipts] = self::receipts($performed, $snapshot);

        return [
            $receipts,
            self::content($matched, $snapshot),
            self::state($matched),
            self::journal($matched, $snapshot),
            self::card($matched, $snapshot),
            self::sales($performed, $matched, $snapshot),
        ];
    }

    /**
     * Prodejky scénáře: každý prodej má svou prodejku, žádná není navíc.
     *
     * @return array{0: list<array{sale: PerformedSale, receipt: array<string, mixed>}>, 1: CheckResult}
     */
    private static function receipts(PerformedSales $performed, SalesSnapshot $snapshot): array
    {
        $label = 'Prodejky scénáře';
        $differences = [];
        $matched = [];
        $used = [];

        if ($performed->sales === []) {
            $differences[] = 'scénář nezapsal žádný zaplacený prodej — není s čím prodejky porovnat';
        }
        $byNumber = [];
        foreach ($snapshot->receipts as $receipt) {
            $byNumber[$receipt['number']][] = $receipt['id'];
        }

        foreach ($performed->sales as $sale) {
            $receipt = null;
            if ($sale->docId !== null) {
                $receipt = $snapshot->receipts[$sale->docId] ?? null;
                if ($receipt === null) {
                    $differences[] = "prodej {$sale->label()}: prodejka s id {$sale->docId} v databázi není";
                    continue;
                }
                if ($receipt['number'] !== $sale->number) {
                    $differences[] = "prodej {$sale->label()}: prodejka s id {$sale->docId} má v databázi číslo {$receipt['number']}";
                }
            } else {
                $ids = $byNumber[$sale->number] ?? [];
                if (count($ids) !== 1) {
                    $differences[] = $ids === []
                        ? "prodej {$sale->label()}: prodejka s tímto číslem v databázi není"
                        : "prodej {$sale->label()}: číslo nese víc prodejek (" . count($ids) . ')';
                    continue;
                }
                $receipt = $snapshot->receipts[$ids[0]];
            }
            if (isset($used[$receipt['id']])) {
                $differences[] = "prodej {$sale->label()}: prodejka {$receipt['number']} už patří prodeji {$used[$receipt['id']]}";
                continue;
            }
            $used[$receipt['id']] = $sale->label();
            $matched[] = ['sale' => $sale, 'receipt' => $receipt];
        }

        foreach ($snapshot->receipts as $receipt) {
            if (!isset($used[$receipt['id']])) {
                $differences[] = "prodejka {$receipt['number']} (id {$receipt['id']}) není mezi prodeji scénáře — prodejka navíc,"
                    . ' nebo zůstala z dřívějšího běhu bez přeseedování';
            }
        }

        $notes = [sprintf('prodejů scénáře %d, prodejek z kasy v databázi %d', count($performed->sales), count($snapshot->receipts))];
        return [$matched, CheckResult::fromDifferences(self::RECEIPTS, $label, $differences, $notes)];
    }

    /**
     * Částka, způsob úhrady, pokladna kasy a řádky prodejky.
     *
     * @param list<array{sale: PerformedSale, receipt: array<string, mixed>}> $matched
     */
    private static function content(array $matched, SalesSnapshot $snapshot): CheckResult
    {
        $differences = [];
        foreach ($matched as ['sale' => $sale, 'receipt' => $receipt]) {
            $at = "prodej {$sale->label()}";
            if (self::cents($receipt['total']) !== self::cents($sale->amount)) {
                $differences[] = sprintf('%s: zaplaceno %s, prodejka je na %s', $at, self::money($sale->amount), self::money($receipt['total']));
            }
            if ($receipt['method'] !== Payables::METHOD_CODES[$sale->method]) {
                $differences[] = sprintf('%s: úhrada %s, prodejka má způsob úhrady %d', $at, self::methodName($sale->method), $receipt['method']);
            }
            $cashDesk = $snapshot->registers[$sale->register] ?? null;
            if ($cashDesk === null) {
                $differences[] = "{$at}: kasa {$sale->register} v databázi není";
            } elseif ($receipt['cashDesk'] !== $cashDesk) {
                $differences[] = "{$at}: prodejka není na pokladně kasy {$sale->register}";
            }
            foreach (self::rowDifferences($sale->rows, $snapshot->rows[$receipt['id']] ?? []) as $difference) {
                $differences[] = "{$at}: {$difference}";
            }
        }
        return CheckResult::fromDifferences(self::CONTENT, 'Částka, úhrada a řádky prodejek', $differences);
    }

    /**
     * @param list<array{item: string, quantity: float, price: float}> $sold
     * @param list<array{item: ?string, quantity: float, price: float}> $stored
     * @return list<string>
     */
    private static function rowDifferences(array $sold, array $stored): array
    {
        if (count($sold) !== count($stored)) {
            return [sprintf('prodáno řádků %d, prodejka jich má %d', count($sold), count($stored))];
        }
        $differences = [];
        foreach ($sold as $index => $row) {
            $other = $stored[$index];
            $position = $index + 1;
            if ($other['item'] !== $row['item']) {
                $differences[] = sprintf('řádek %d: prodána položka %s, prodejka má %s', $position, $row['item'], $other['item'] ?? 'řádek bez položky');
                continue;
            }
            if (self::units($other['quantity']) !== self::units($row['quantity'])) {
                $differences[] = sprintf('řádek %d (%s): prodáno množství %s, prodejka má %s', $position, $row['item'], self::plain($row['quantity']), self::plain($other['quantity']));
            }
            if (self::units($other['price']) !== self::units($row['price'])) {
                $differences[] = sprintf('řádek %d (%s): prodáno za %s, prodejka má cenu %s', $position, $row['item'], self::plain($row['price']), self::plain($other['price']));
            }
        }
        return $differences;
    }

    /**
     * Prodejka je V pořádku a zaúčtovaná.
     *
     * @param list<array{sale: PerformedSale, receipt: array<string, mixed>}> $matched
     */
    private static function state(array $matched): CheckResult
    {
        $differences = [];
        foreach ($matched as ['sale' => $sale, 'receipt' => $receipt]) {
            if ($receipt['docState'] !== self::STATE_CONFIRMED) {
                $differences[] = "prodej {$sale->label()}: prodejka není ve stavu V pořádku (stav {$receipt['docState']})";
            }
            if ($receipt['accountingState'] !== self::ACCOUNTED) {
                $differences[] = "prodej {$sale->label()}: prodejka není zaúčtovaná (stav účtování {$receipt['accountingState']})";
            }
        }
        return CheckResult::fromDifferences(self::STATE, 'Stav a zaúčtování prodejek', $differences);
    }

    /**
     * Deník prodejky: má řádky, žádný chybový a strany se rovnají.
     *
     * @param list<array{sale: PerformedSale, receipt: array<string, mixed>}> $matched
     */
    private static function journal(array $matched, SalesSnapshot $snapshot): CheckResult
    {
        $differences = [];
        foreach ($matched as ['sale' => $sale, 'receipt' => $receipt]) {
            $journal = $snapshot->journal[$receipt['id']] ?? null;
            if ($journal === null || $journal['rows'] === 0) {
                $differences[] = "prodej {$sale->label()}: prodejka nemá v deníku žádný řádek";
                continue;
            }
            if ($journal['errors'] > 0) {
                $differences[] = "prodej {$sale->label()}: deník má chybové řádky ({$journal['errors']})";
            }
            if (self::cents($journal['debit']) !== self::cents($journal['credit'])) {
                $differences[] = sprintf('prodej %s: deník není vyrovnaný — MD %s, Dal %s', $sale->label(), self::money($journal['debit']), self::money($journal['credit']));
            }
        }
        return CheckResult::fromDifferences(self::JOURNAL, 'Deník prodejek', $differences);
    }

    /**
     * Prodejka placená kartou nese terminál a jeho osobu jako osobu pro saldokonto.
     *
     * @param list<array{sale: PerformedSale, receipt: array<string, mixed>}> $matched
     */
    private static function card(array $matched, SalesSnapshot $snapshot): CheckResult
    {
        $differences = [];
        $cards = 0;
        foreach ($matched as ['sale' => $sale, 'receipt' => $receipt]) {
            if ($sale->method !== Payables::CARD) {
                continue;
            }
            $cards++;
            $at = "prodej {$sale->label()}";
            if ($receipt['terminal'] === null) {
                $differences[] = "{$at}: prodejka placená kartou nemá platební terminál";
                continue;
            }
            if (!array_key_exists($receipt['terminal'], $snapshot->terminals)) {
                $differences[] = "{$at}: platební terminál prodejky v databázi není";
                continue;
            }
            $person = $snapshot->terminals[$receipt['terminal']];
            if ($person === null) {
                $differences[] = "{$at}: platební terminál prodejky nemá osobu";
            } elseif ($receipt['balancePartner'] !== $person) {
                $differences[] = "{$at}: osoba pro saldokonto není osoba platebního terminálu";
            }
        }
        return CheckResult::fromDifferences(self::CARD, 'Úhrada kartou s osobou terminálu', $differences, ["prodejů kartou {$cards}"]);
    }

    /**
     * Prodeje kasy: žádný rozepsaný nezůstal a každá prodejka scénáře má
     * právě jeden dokončený prodej se stejnou kasou, úhradou a částkou.
     *
     * @param list<array{sale: PerformedSale, receipt: array<string, mixed>}> $matched
     */
    private static function sales(PerformedSales $performed, array $matched, SalesSnapshot $snapshot): CheckResult
    {
        $differences = [];
        $done = [];
        $open = 0;
        foreach ($snapshot->sales as $stored) {
            if ($stored['state'] !== SaleState::DONE) {
                $open++;
                $differences[] = sprintf('na kase %s zůstal rozepsaný prodej %s', $stored['register'] ?? '?', $stored['uuid']);
                continue;
            }
            $done[$stored['doc'] ?? 0][] = $stored;
        }

        foreach ($matched as ['sale' => $sale, 'receipt' => $receipt]) {
            $at = "prodej {$sale->label()}";
            $stored = $done[$receipt['id']] ?? [];
            unset($done[$receipt['id']]);
            if (count($stored) !== 1) {
                $differences[] = $stored === []
                    ? "{$at}: k prodejce není dokončený prodej kasy"
                    : "{$at}: prodejku nese víc dokončených prodejů kasy (" . count($stored) . ')';
                continue;
            }
            $one = $stored[0];
            if ($one['register'] !== $sale->register) {
                $differences[] = sprintf('%s: dokončený prodej je na kase %s', $at, $one['register'] ?? '?');
            }
            if ($one['method'] !== $sale->method) {
                $differences[] = sprintf('%s: dokončený prodej má úhradu %s', $at, $one['method'] ?? 'bez úhrady');
            }
            if ($one['paid'] === null || self::cents($one['paid']) !== self::cents($sale->amount)) {
                $differences[] = sprintf('%s: dokončený prodej má zaplaceno %s', $at, $one['paid'] === null ? 'nic' : self::money($one['paid']));
            }
            if ($receipt['sourceRef'] !== $one['uuid']) {
                $differences[] = "{$at}: prodejka nevznikla z dokončeného prodeje, který na ni ukazuje";
            }
        }
        foreach ($done as $docId => $stored) {
            if (isset($snapshot->receipts[$docId])) {
                // Prodejka mimo scénář — tu už hlásí kontrola prodejek.
                continue;
            }
            foreach ($stored as $one) {
                $differences[] = sprintf(
                    'dokončený prodej %s kasy %s ukazuje na doklad %s, který není prodejkou z kasy',
                    $one['uuid'],
                    $one['register'] ?? '?',
                    $docId === 0 ? 'bez id' : (string) $docId,
                );
            }
        }

        $notes = [sprintf('zrušených prodejů scénáře %d, rozepsaných prodejů v databázi %d', $performed->cancelled, $open)];
        return CheckResult::fromDifferences(self::SALES, 'Prodeje kasy', $differences, $notes);
    }

    private static function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }

    /** Množství a jednotková cena se porovnávají na čtyři desetinná místa — tolik jich nese řádek dokladu. */
    private static function units(float $value): int
    {
        return (int) round($value * 10000);
    }

    private static function money(float $amount): string
    {
        return number_format($amount, 2, ',', ' ');
    }

    private static function plain(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, ',', ''), '0'), ',');
    }

    private static function methodName(string $method): string
    {
        return $method === Payables::CARD ? 'kartou' : 'hotově';
    }
}
