<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\RegistersViewer;

/**
 * Viewer Kasy (Nastavení → Maloobchodní kasa, #222 U2): řádek s pokladnou,
 * úhradami a počtem tlačítek jedním dotazem, detail Přehled + Tlačítka se
 * štítkem neprodejného tlačítka.
 */
class RegistersViewerTest extends TestCase
{
    use PosTestSupport;

    private const string TABLE = 'economy_pos_registers';

    private const array RECORD = [
        'id' => 4, 'name' => 'Bar', 'code' => 'bar', 'notice' => 'u vchodu', 'cash_desk' => 3, 'sort_order' => 2,
        'pay_cash' => 1, 'pay_card' => 1, 'show_payment_buttons' => 1, 'allow_item_search' => 1,
        'allow_price_change' => 0, 'receipt_print' => 'onRequest', 'docState' => 40, 'docStateMain' => 2,
        'cash_desk_code' => 'P1', 'cash_desk_name' => 'Hlavní pokladna', 'button_count' => 12,
    ];

    /**
     * @param list<array> $calls
     * @param list<array<string, mixed>> $buttons
     * @param array<int, array<string, mixed>> $items
     */
    private function viewer(array &$calls, array $buttons = [], array $items = []): RegistersViewer
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(function (...$args) use (&$calls): array {
            $calls[] = $args;
            return [];
        });
        $db->method('fetchRow')->willReturnCallback(function (...$args) use (&$calls): ?array {
            $calls[] = $args;
            return self::RECORD;
        });

        $viewer = new class($db, self::TABLE) extends RegistersViewer {
            public array $buttons = [];
            public ?ButtonAvailability $testAvailability = null;

            protected function loadButtons(int $registerId): array
            {
                return $this->buttons;
            }

            protected function availability(): ?ButtonAvailability
            {
                return $this->testAvailability;
            }
        };
        $viewer->buttons = $buttons;
        $viewer->testAvailability = $this->availability($items);
        $viewer->setConfig($this->posConfig());
        $viewer->setLanguage('cs');
        $tables = [];
        foreach ([self::TABLE, 'economy_pos_groups', 'economy_pos_buttons'] as $table) {
            $tables[$table] = TableDefinition::fromArray(self::posJsonc('modules/economy/pos/tables/' . $table . '.jsonc'));
        }
        $viewer->setTables($tables);
        return $viewer;
    }

    public function testSelectRowsCountsButtonsInTheSameQuery(): void
    {
        $calls = [];
        $this->viewer($calls)->selectRows('bar', [], 1);

        $this->assertCount(1, $calls, 'počty tlačítek nejsou dotaz na řádek');
        $sql = (string) $calls[0][0];
        $this->assertStringContainsString('AS button_count', $sql);
        $this->assertStringContainsString('ORDER BY r.`docStateMain` ASC, r.`sort_order` ASC, r.`name` ASC', $sql);
        $this->assertStringContainsString('utf8mb4_uca1400_ai_ci', $sql, 'hledání bez diakritiky');
        $this->assertStringContainsString('r.`code`', $sql, 'kasu jde najít i kódem (#224 U1)');
    }

    public function testRowShowsCashDeskPaymentsAndButtonCount(): void
    {
        $calls = [];
        $row = $this->viewer($calls)->renderRow(self::RECORD);

        $this->assertSame(4, $row['id']);
        $this->assertSame('Bar', $row['t1']);
        $this->assertSame('bar', $row['i1']);
        $this->assertNull($this->viewer($calls)->renderRow(['code' => null] + self::RECORD)['i1'], 'kasa z doby před kódem');
        $this->assertSame(['P1 — Hlavní pokladna', 'hotově, kartou'], array_column($row['t2'], 'text'), 'stav V pořádku štítek nemá');
        $this->assertSame('Tlačítek: 12', $row['t3']);
        $this->assertSame('done', $row['stateStyle']);

        $draft = $this->viewer($calls)->renderRow(['docState' => 80, 'pay_card' => 0, 'button_count' => 0] + self::RECORD);
        $this->assertSame(['P1 — Hlavní pokladna', 'hotově', 'V opravě'], array_column($draft['t2'], 'text'));
        $this->assertSame('Tlačítek: 0', $draft['t3']);
    }

    public function testDetailOverviewDoesNotRepeatTheName(): void
    {
        $calls = [];
        $detail = $this->viewer($calls)->renderDetail(4);

        $this->assertSame(['overview', 'buttons'], array_column($detail['tabs'], 'id'));
        [$register, $sale] = $detail['tabs'][0]['content']['groups'];
        $this->assertSame('Kasa', $register['title']);
        $this->assertSame(
            [
                ['label' => 'Kód', 'value' => 'bar'],
                ['label' => 'Pokladna', 'value' => 'P1 — Hlavní pokladna'],
                ['label' => 'Poznámka', 'value' => 'u vchodu'],
                ['label' => 'Pořadí', 'value' => '2'],
            ],
            $register['items'],
        );
        $this->assertSame('Prodej', $sale['title']);
        $this->assertSame(['label' => 'Úhrady', 'value' => 'hotově, kartou'], $sale['items'][0]);
        $this->assertSame(['label' => 'Tisk účtenky', 'value' => 'Na požádání'], $sale['items'][4]);
        $this->assertSame(['label' => 'Šířka účtenky', 'value' => '80 mm'], $sale['items'][5], 'kasa bez hodnoty má 80 mm');
        $this->assertSame(['label' => 'Otevřít zásuvku při hotovosti', 'value' => 'Ne'], $sale['items'][6]);

        $this->assertSame('Tlačítka', $detail['tabs'][1]['label']);
        $this->assertSame(['type' => 'empty', 'text' => 'Kasa zatím nemá žádná tlačítka.'], $detail['tabs'][1]['content']);
    }

    public function testButtonsTabListsButtonsWithPriceAndReason(): void
    {
        $calls = [];
        $viewer = $this->viewer(
            $calls,
            [
                ['id' => 1, 'item' => 7, 'label' => null, 'ask' => 'none', 'group_name' => 'Nápoje', 'item_name' => 'Káva'],
                ['id' => 2, 'item' => 8, 'label' => 'Čaj velký', 'ask' => 'quantity', 'group_name' => 'Nápoje', 'item_name' => 'Čaj'],
                ['id' => 3, 'item' => 9, 'label' => null, 'ask' => 'price', 'group_name' => 'Ostatní', 'item_name' => 'Různé'],
            ],
            [
                7 => self::item(),
                8 => self::item(['name' => 'Čaj', 'docState' => 70]),
                9 => self::item(['name' => 'Různé', 'sales_price_with_vat' => null]),
            ],
        );
        $content = $viewer->renderDetail(4)['tabs'][1]['content'];

        $this->assertSame('table', $content['type']);
        $this->assertSame(['Skupina', 'Tlačítko', 'Cena', 'Dotaz', 'Nejde prodat'], array_column($content['columns'], 'label'));
        $this->assertSame(
            [
                ['group' => 'Nápoje', 'button' => 'Káva', 'price' => '45,00', 'ask' => '', 'state' => ''],
                ['group' => 'Nápoje', 'button' => 'Čaj velký', 'price' => '45,00', 'ask' => 'Množství', 'state' => 'položka je v archivu'],
                ['group' => 'Ostatní', 'button' => 'Různé', 'price' => '', 'ask' => 'Cena', 'state' => ''],
            ],
            $content['rows'],
        );
    }
}
