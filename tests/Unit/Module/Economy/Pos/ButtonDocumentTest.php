<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\ButtonDocument;

/**
 * Tlačítko kasy (#222 D13, U5, U6, U9): na tlačítko jde jen položka, kterou
 * jde dnes prodat; položka bez ceny jen s dotazem na cenu; položka, která
 * přestala být prodejná, hotovému tlačítku nebrání.
 */
class ButtonDocumentTest extends TestCase
{
    use PosTestSupport;

    /**
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed>|null $stored
     */
    private function doc(array $items, ?array $stored = null, bool $vatPayer = true, bool $groupExists = true): ButtonDocument
    {
        $doc = new class extends ButtonDocument {
            public ?array $stored = null;
            public bool $groupExists = true;
            public ?ButtonAvailability $testAvailability = null;

            protected function availability(): ?ButtonAvailability
            {
                return $this->testAvailability;
            }

            protected function loadButtonRow(int $id): ?array
            {
                return $this->stored;
            }

            protected function groupExists(int $groupId): bool
            {
                return $this->groupExists;
            }

            protected function nextOrderPosition(string $table, string $parentColumn, int $parentId, string $orderColumn): ?int
            {
                return $table === 'economy_pos_buttons' && $parentColumn === 'button_group' ? 5 : null;
            }

            public function saved(array $data, ?array $original = null): array
            {
                $this->beforeSave($data, $original);
                return $data;
            }
        };
        $doc->stored = $stored;
        $doc->groupExists = $groupExists;
        $doc->testAvailability = $this->availability($items, $vatPayer);
        $doc->setConfig($this->posConfig());
        return $doc;
    }

    /** @return list<string> */
    private function codes(ButtonDocument $doc, array $data): array
    {
        return array_map(static fn(array $e): string => $e['column'] . ':' . $e['code'], $doc->validate($data)->toArray());
    }

    public function testButtonBelongsToAnExistingGroupAndHasAnItem(): void
    {
        $doc = $this->doc([7 => self::item()]);

        $this->assertSame([], $this->codes($doc, ['button_group' => 2, 'item' => 7]));
        $this->assertSame(['button_group:required'], $this->codes($doc, ['item' => 7]));
        $this->assertSame(['item:required'], $this->codes($doc, ['button_group' => 2]));
        $this->assertSame(
            ['button_group:invalid'],
            $this->codes($this->doc([7 => self::item()], groupExists: false), ['button_group' => 2, 'item' => 7]),
        );
    }

    public function testButtonCannotMoveToAnotherGroup(): void
    {
        $stored = ['id' => 3, 'button_group' => 2, 'item' => 7, 'ask' => 'none', 'color' => 'gray'];

        $this->assertSame(['button_group:invalid'], $this->codes($this->doc([7 => self::item()], $stored), ['id' => 3, 'button_group' => 4]));
    }

    public function testPayerCannotUseAnItemWithoutAVatGroup(): void
    {
        $items = [7 => self::item(['vat_group' => null])];

        $this->assertSame(['item:item_noVatGroup'], $this->codes($this->doc($items), ['button_group' => 2, 'item' => 7]));
        $this->assertSame([], $this->codes($this->doc($items, vatPayer: false), ['button_group' => 2, 'item' => 7]), 'neplátce skupinu neřeší');
    }

    public function testItemWithoutPriceNeedsThePriceQuestion(): void
    {
        $doc = $this->doc([7 => self::item(['sales_price_with_vat' => null])]);

        $this->assertSame(['item:item_noPrice'], $this->codes($doc, ['button_group' => 2, 'item' => 7]));
        $this->assertSame(['item:item_noPrice'], $this->codes($doc, ['button_group' => 2, 'item' => 7, 'ask' => 'quantity']));
        $this->assertSame([], $this->codes($doc, ['button_group' => 2, 'item' => 7, 'ask' => 'price']));
    }

    public function testDatasetMayPutAnUnsellableItemOnAButton(): void
    {
        // #224 U8: nahrání datové sady tlačítko založí, i když položku dnes
        // prodat nejde; značka se do databáze nedostane. Ostatní pravidla platí.
        $doc = $this->doc([
            7 => self::item(['vat_group' => null]),
            8 => self::item(['sales_price_with_vat' => null]),
            9 => self::item(['docState' => 70]),
        ]);
        $this->assertSame('_dataset', ButtonDocument::DATASET_KEY);

        foreach ([7, 8, 9, 99] as $item) {
            $this->assertNotSame([], $this->codes($doc, ['button_group' => 2, 'item' => $item]), "položka {$item} ve formuláři neprojde");
            $this->assertSame([], $this->codes($doc, ['button_group' => 2, 'item' => $item, '_dataset' => true]), "položka {$item} ze sady");
        }
        $this->assertSame(['item:item_noVatGroup'], $this->codes($doc, ['button_group' => 2, 'item' => 7, '_dataset' => false]));

        $this->assertSame(['item:required'], $this->codes($doc, ['button_group' => 2, '_dataset' => true]));
        $this->assertSame(['color:invalid'], $this->codes($doc, ['button_group' => 2, 'item' => 7, 'color' => 'neon', '_dataset' => true]));
        $this->assertSame(['ask:invalid'], $this->codes($doc, ['button_group' => 2, 'item' => 7, 'ask' => 'vše', '_dataset' => true]));

        $saved = $doc->saved(['button_group' => 2, 'item' => 7, '_dataset' => true]);
        $this->assertArrayNotHasKey('_dataset', $saved, 'značka není sloupec');
        $this->assertSame(5, $saved['order_pos']);
    }

    public function testNewItemMustBeSellable(): void
    {
        $doc = $this->doc([
            1 => self::item(['docState' => 70]),
            2 => self::item(['valid_to' => '2026-01-31']),
            3 => self::item(['vat_group' => 5]),
        ]);

        $this->assertSame(['item:item_itemArchived'], $this->codes($doc, ['button_group' => 2, 'item' => 1]));
        $this->assertSame(['item:item_expired'], $this->codes($doc, ['button_group' => 2, 'item' => 2]));
        $this->assertSame(['item:item_noVatCode'], $this->codes($doc, ['button_group' => 2, 'item' => 3]));
        $this->assertSame(['item:item_itemMissing'], $this->codes($doc, ['button_group' => 2, 'item' => 404]));

        $data = ['button_group' => 2, 'item' => 1];
        $error = $doc->validate($data)->toArray()[0];
        $this->assertSame('Položka je v archivu — na tlačítko ji dát nejde.', $error['message']);
    }

    public function testItemThatStoppedBeingSellableDoesNotBlockTheButton(): void
    {
        // Položka tlačítka mezitím odešla do archivu a přišla o cenu.
        $items = [7 => self::item(['docState' => 70, 'sales_price_with_vat' => null]), 8 => self::item(['docState' => 70])];
        $stored = ['id' => 3, 'button_group' => 2, 'item' => 7, 'ask' => 'price', 'color' => 'gray', 'label' => null];

        $doc = $this->doc($items, $stored);
        $this->assertSame([], $this->codes($doc, ['id' => 3, 'color' => 'red', 'label' => 'Káva velká']));
        $this->assertSame([], $this->codes($doc, ['id' => 3, 'item' => 7, 'ask' => 'price']), 'stejná položka i dotaz');

        // Změna dotazu hlídá jen cenu; jiná položka musí jít prodat.
        $this->assertSame(['ask:item_noPrice'], $this->codes($doc, ['id' => 3, 'ask' => 'none']));
        $this->assertSame(['item:item_itemArchived'], $this->codes($doc, ['id' => 3, 'item' => 8]));

        // Archivovaná položka s cenou: změna dotazu projde, stav položky tlačítku nebrání.
        $priced = $this->doc($items, ['id' => 4, 'button_group' => 2, 'item' => 8, 'ask' => 'none', 'color' => 'gray']);
        $this->assertSame([], $this->codes($priced, ['id' => 4, 'ask' => 'quantity']));
    }

    public function testLabelColorAndAskAreChecked(): void
    {
        $doc = $this->doc([7 => self::item()]);
        $base = ['button_group' => 2, 'item' => 7];

        $this->assertSame([], $this->codes($doc, ['label' => str_repeat('ž', 40)] + $base));
        $this->assertSame(['label:too_long'], $this->codes($doc, ['label' => str_repeat('ž', 41)] + $base));
        $this->assertSame(['color:invalid'], $this->codes($doc, ['color' => 'pink'] + $base));
        $this->assertSame(['ask:invalid'], $this->codes($doc, ['ask' => 'weight'] + $base));
        $this->assertSame([], $this->codes($doc, ['color' => 'purple', 'ask' => 'quantity'] + $base));
    }

    public function testBeforeSaveClearsAnEmptyLabelAndPutsANewButtonLast(): void
    {
        $doc = $this->doc([7 => self::item()]);

        $saved = $doc->saved(['button_group' => 2, 'item' => 7, 'label' => '  ']);
        $this->assertNull($saved['label']);
        $this->assertSame(5, $saved['order_pos']);

        $kept = $doc->saved(['id' => 3, 'label' => ' Malá '], ['id' => 3, 'button_group' => 2, 'order_pos' => 1]);
        $this->assertSame('Malá', $kept['label']);
        $this->assertArrayNotHasKey('order_pos', $kept);
    }
}
