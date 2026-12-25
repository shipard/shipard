<?php

declare(strict_types=1);

namespace Shipard\Core\Prints\EscPos;

use Shipard\Core\Prints\PrintData;
use Shipard\Core\Prints\PrintMessage;

/**
 * Účtenka jako struktura (#222 U45): přečtené značky šablony `page.escpos.twig`
 * bez sazby a kódové stránky — text je tak, jak ho dala šablona, česky
 * a s typografií. Skládá z ní obraz prohlížeč (zobrazení na displeji, tisk
 * přes dialog systému); tiskárna dostává tytéž značky vysázené podle profilu.
 *
 * Jediné místo, které říká tvar odpovědi formátu `receipt` — čte ho REST,
 * `print-run` i společné vzory (`tests/Fixtures/EscPos/*.receipt.json`).
 */
final class ReceiptStructure
{
    /**
     * @param list<ReceiptElement> $elements
     * @param list<PrintMessage>   $warnings varování skládání; měkká hlášení
     *        builderu (`PrintData::$messages`) se přidávají před ně
     * @return array{printId: string, recordId: int, language: string, title: string, fileName: string, elements: list<array<string, mixed>>, warnings: list<array{severity: string, code: string, text: string}>}
     */
    public static function of(PrintData $data, array $elements, array $warnings = []): array
    {
        return [
            'printId'  => $data->printId,
            'recordId' => $data->recordId,
            'language' => $data->language,
            'title'    => $data->title,
            'fileName' => $data->fileName,
            'elements' => array_map(static fn (ReceiptElement $element): array => $element->toArray(), $elements),
            'warnings' => array_map(
                static fn (PrintMessage $message): array => $message->toArray(),
                [...$data->messages, ...$warnings],
            ),
        ];
    }
}
