<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

/**
 * Pokyn prodejky z prodeje kasy (#222 D7, U36) — čistá funkce.
 *
 * Pokyn říká jen to, co ví kasa: pokladnu, způsob úhrady, datum, režim DPH
 * a z každého řádku položku, text, množství a cenu. **Kód DPH, jednotku
 * a pohyb řádku doplní pokyn sám** jako u každého dokladu (kód z daňové
 * skupiny položky), číslo dá řada pokladny a autora přihlášený uživatel.
 *
 * - `source.ref` je UUID prodeje: opakovaná úhrada téhož prodeje vrátí
 *   tutéž prodejku (idempotence pokynu).
 * - Ceny jsou u plátce **s DPH** (`vat.mode: fromTotal`), u neplátce je
 *   doklad bez DPH.
 * - `totals.totalAmount` je částka, kterou obsluha viděla — **kontrolní
 *   součet**: spočítá-li doklad jinou, nevznikne (U35).
 */
final class SaleDocumentBuilder
{
    /** Druh původu dokladu — klíč číselníku druhů původu dokladů. */
    public const string SOURCE_KIND = 'pos';

    private const string DOC_TYPE = 'cashRegisterDocument';
    private const int STATE_CONFIRMED = 40;

    /**
     * @param string $method `Payables::CASH` | `Payables::CARD` — shodné s názvy způsobu úhrady formátu
     * @param float $amount částka k úhradě, kterou obsluha viděla
     * @param string $today dnešek zdroje dat v okamžiku úhrady (`Y-m-d`)
     * @return array<string, mixed>
     */
    public static function build(StoredSale $sale, int $cashDesk, string $method, float $amount, bool $vatPayer, string $today): array
    {
        $rows = [];
        foreach ($sale->rows as $row) {
            $rows[] = [
                'item'        => (int) $row['item'],
                'description' => (string) $row['text'],
                'quantity'    => (float) $row['quantity'],
                'unitPrice'   => (float) $row['unitPrice'],
            ];
        }

        return [
            'format'        => 'shpd.docs.document',
            'formatVersion' => '1.0',
            'source'        => ['kind' => self::SOURCE_KIND, 'ref' => $sale->uuid],
            'docType'       => self::DOC_TYPE,
            'cashDesk'      => $cashDesk,
            'dates'         => ['issueDate' => $today],
            'payment'       => ['method' => $method],
            'vat'           => ['mode' => $vatPayer ? 'fromTotal' : 'none'],
            'rows'          => $rows,
            'totals'        => ['totalAmount' => round($amount, 2)],
            'applyOptions'  => ['targetDocState' => self::STATE_CONFIRMED],
        ];
    }
}
