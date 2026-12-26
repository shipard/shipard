<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\FormElement;
use Shipard\Core\Form\TableForm;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\ButtonsForm;
use Shipard\Module\Economy\Pos\GroupsForm;
use Shipard\Module\Economy\Pos\RegistersForm;
use Shipard\Tests\Fixtures\Core\Database\RecordCodeDb;

/**
 * Formuláře kasy (#222 D2, D3): kasa se záložkou Tlačítka = sub-tabulka
 * skupin s pořadím, skupina se sub-tabulkou tlačítek s pořadím, řádek
 * tlačítka s cenou a štítkem neprodejné položky (U9), formulář tlačítka.
 */
class FormsTest extends TestCase
{
    use PosTestSupport;
    use RecordCodeDb;

    /**
     * @template T of TableForm
     * @param T $form
     * @return T
     */
    private function prepared(TableForm $form, string $table): TableForm
    {
        $tables = [];
        foreach (['economy_pos_registers', 'economy_pos_groups', 'economy_pos_buttons'] as $table) {
            $tables[$table] = TableDefinition::fromArray(self::posJsonc('modules/economy/pos/tables/' . $table . '.jsonc'));
        }
        $form->setConfig($this->posConfig());
        $form->setTableDef($tables[$table]);
        $form->setTables($tables);
        $form->setLanguage('cs');
        return $form;
    }

    /** @return list<FormElement> prvky prvního tabu, i uvnitř skupiny `inline` */
    private function elements(FormDefinition $def): array
    {
        $out = [];
        foreach ($def->tabs[0]->sections as $section) {
            foreach ($section->columns as $col) {
                foreach ($col->elements as $el) {
                    array_push($out, ...($el->type === 'inline' ? ($el->elements ?? []) : [$el]));
                }
            }
        }
        return $out;
    }

    private function element(FormDefinition $def, string $column): FormElement
    {
        foreach ($this->elements($def) as $el) {
            if ($el->column === $column) {
                return $el;
            }
        }
        $this->fail("prvek {$column} ve formuláři není");
    }

    public function testRegisterFormHasBasicTabAndGroupsSubtable(): void
    {
        $form = $this->prepared(new RegistersForm('economy_pos_registers'), 'economy_pos_registers');
        $def = $form->buildFormDefinition([], true);

        $this->assertSame(['basic', 'groups'], array_column($def->tabs, 'id'));
        $this->assertSame(
            ['name', 'code', 'cash_desk', 'notice', 'sort_order', 'pay_cash', 'pay_card', 'show_payment_buttons', 'allow_item_search', 'allow_price_change', 'receipt_print', 'receipt_width', 'open_drawer'],
            array_values(array_filter(array_map(static fn(FormElement $el): ?string => $el->column, $this->elements($def)))),
        );
        $hints = array_values(array_filter($this->elements($def), static fn(FormElement $el): bool => $el->type === 'content'));
        $this->assertSame(
            'Úhrada kartou chce výchozí platební terminál pokladny — ve stavu V pořádku a s osobou pro saldokonto.',
            $hints[0]->toArray()['blocks'][0]['text'],
        );
        // Kód kasy (#224 U1): u nové kasy se navrhuje z názvu, proto název přepočítává.
        $this->assertSame(
            'Jedinečný kód kasy — odkazují jím na kasu datové sady. Prázdné pole se při uložení doplní z názvu; přejmenování kasy kód nemění.',
            $this->element($def, 'code')->toArray()['hint'],
        );
        $this->assertSame('reload', $this->element($def, 'name')->toArray()['triggers']);
        $this->assertArrayNotHasKey(
            'triggers',
            array_filter($this->element($form->buildFormDefinition(['id' => 4], false), 'name')->toArray(), static fn(mixed $v): bool => $v !== null),
            'přejmenování existující kasy kód nenavrhuje',
        );
        $cashDesk = $this->element($def, 'cash_desk')->toArray();
        $this->assertSame('lookup', $cashDesk['type']);
        $this->assertSame('economy_codebooks_cash_desks', $cashDesk['lookup']['table'] ?? $cashDesk['table'] ?? null);
        $this->assertSame(
            ['always', 'onRequest'],
            array_column($this->element($def, 'receipt_print')->toArray()['options'], 'value'),
        );
        // Šířka účtenky (U49): čísla v milimetrech, ne texty.
        $width = $this->element($def, 'receipt_width')->toArray();
        $this->assertSame([80, 58], array_column($width['options'], 'value'));
        $this->assertSame(['80 mm', '58 mm'], array_column($width['options'], 'label'));
        $this->assertSame(
            'Šířka účtenky zobrazené na kase a tištěné z prohlížeče. Tiskárna v aplikaci Shipard se řídí svým profilem.',
            $width['hint'],
        );

        $groups = $def->tabs[1]->toArray();
        $this->assertSame('subtable', $groups['type']);
        $this->assertSame('Tlačítka', $groups['label']);
        $this->assertSame('economy_pos_groups', $groups['subtable']['table']);
        $this->assertSame('register', $groups['subtable']['foreign_key']);
        $this->assertSame('economy.pos.groups', $groups['subtable']['form_id']);
        $this->assertSame('order_pos', $groups['subtable']['order_column']);
    }

    public function testNewRegisterGetsTheCodeSuggestedFromTheName(): void
    {
        $store = new \ArrayObject(['rows' => [['id' => 1, 'name' => 'Bar', 'code' => 'bar', 'docState' => 40]]]);
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('getDibiConnection')->willReturn($this->recordCodeDb($store, 'cash_desk'));
        $form = $this->prepared(new RegistersForm('economy_pos_registers'), 'economy_pos_registers');
        $form->setDb($db);

        $this->assertSame('bar-2', $form->recalculate('name', ['name' => 'Bar'])->data['code']);
        // Vyplněný kód se nepřepisuje, jiné pole kód nenavrhuje, existující kasa taky ne.
        $this->assertSame('k1', $form->recalculate('name', ['name' => 'Bar', 'code' => 'k1'])->data['code']);
        $this->assertArrayNotHasKey('code', $form->recalculate('notice', ['name' => 'Bar'])->data);
        $this->assertArrayNotHasKey('code', $form->recalculate('name', ['id' => 4, 'name' => 'Bar'])->data);
    }

    public function testGroupsSubtableShowsButtonCountsFromOneQuery(): void
    {
        $form = new class('economy_pos_registers') extends RegistersForm {
            /** @var list<list<int>> */
            public array $queries = [];

            protected function buttonCounts(array $groupIds): array
            {
                $this->queries[] = $groupIds;
                return [11 => 3];
            }
        };
        $this->prepared($form, 'economy_pos_registers');
        $tab = $form->buildFormDefinition(['id' => 4], false)->tabs[1];

        $out = $form->renderSubtable($tab, [['id' => 11, 'name' => 'Nápoje'], ['id' => 12, 'name' => 'Jídlo']], ['id' => 4]);

        $this->assertSame(['Název', 'Tlačítek'], array_column($out['columns'], 'label'));
        $this->assertSame(
            [
                ['id' => 11, 'cells' => ['name' => 'Nápoje', 'buttons' => '3']],
                ['id' => 12, 'cells' => ['name' => 'Jídlo', 'buttons' => '0']],
            ],
            $out['rows'],
        );
        $this->assertSame('order_pos', $out['order_column']);
        $this->assertSame([[11, 12]], $form->queries);
    }

    /** @param array<int, array<string, mixed>> $items */
    private function groupsForm(array $items, bool $vatPayer = true): GroupsForm
    {
        $form = new class('economy_pos_groups') extends GroupsForm {
            public ?ButtonAvailability $testAvailability = null;

            protected function availability(): ?ButtonAvailability
            {
                return $this->testAvailability;
            }
        };
        $form->testAvailability = $this->availability($items, $vatPayer);
        return $this->prepared($form, 'economy_pos_groups');
    }

    public function testGroupFormHasButtonsSubtableWithOrder(): void
    {
        $form = $this->groupsForm([]);
        $new = $form->buildFormDefinition(['register' => 4], true);

        $this->assertSame(['basic', 'buttons'], array_column($new->tabs, 'id'));
        $this->assertNotNull($this->element($new, 'name')->toArray()['hint'] ?? null, 'nová skupina říká, kde se zakládají tlačítka');
        $this->assertNull($this->element($form->buildFormDefinition(['id' => 11], false), 'name')->toArray()['hint'] ?? null);

        $buttons = $new->tabs[1]->toArray();
        $this->assertSame('economy_pos_buttons', $buttons['subtable']['table']);
        $this->assertSame('button_group', $buttons['subtable']['foreign_key']);
        $this->assertSame('economy.pos.buttons', $buttons['subtable']['form_id']);
        $this->assertSame('order_pos', $buttons['subtable']['order_column']);
    }

    public function testButtonRowsShowTextItemPriceAskColorAndReason(): void
    {
        $form = $this->groupsForm([
            7 => self::item(),
            8 => self::item(['code' => 'CAJ', 'name' => 'Čaj', 'docState' => 70]),
            9 => self::item(['code' => '', 'name' => 'Různé', 'sales_price_with_vat' => null]),
        ]);
        $tab = $form->buildFormDefinition(['id' => 11], false)->tabs[1];

        $out = $form->renderSubtable($tab, [
            ['id' => 1, 'item' => 7, 'label' => null, 'ask' => 'none', 'color' => 'gray'],
            ['id' => 2, 'item' => 8, 'label' => 'Čaj velký', 'ask' => 'quantity', 'color' => 'green'],
            ['id' => 3, 'item' => 9, 'label' => '', 'ask' => 'price', 'color' => 'red'],
            ['id' => 4, 'item' => 404, 'label' => null, 'ask' => 'none', 'color' => 'gray'],
        ], ['id' => 11]);

        $this->assertSame(
            ['Kód', 'Text tlačítka', 'Položka', 'Cena s DPH', 'Dotaz', 'Barva', 'Nejde prodat'],
            array_column($out['columns'], 'label'),
        );
        $this->assertSame('label', $out['title_column']);
        $this->assertSame('order_pos', $out['order_column']);

        $this->assertSame(
            [
                'code'  => 'KAVA',
                'label' => ['text' => 'Káva', 'class' => 'muted'],
                'item'  => '',
                'price' => '45,00',
                'ask'   => '',
                'color' => 'Šedá',
            ],
            $out['rows'][0]['cells'],
            'tlačítko bez vlastního textu ukazuje název položky tlumeně; prodejné nemá štítek',
        );
        $this->assertSame('Čaj velký', $out['rows'][1]['cells']['label']);
        $this->assertSame(['CAJ', 'Čaj'], [$out['rows'][1]['cells']['code'], $out['rows'][1]['cells']['item']], 'název položky jen vedle vlastního textu');
        $this->assertSame('Množství', $out['rows'][1]['cells']['ask']);
        $this->assertSame(['text' => 'položka je v archivu', 'badge' => 'warning'], $out['rows'][1]['cells']['state']);
        $this->assertSame(['text' => 'Různé', 'class' => 'muted'], $out['rows'][2]['cells']['label']);
        $this->assertSame('', $out['rows'][2]['cells']['price']);
        $this->assertArrayNotHasKey('state', $out['rows'][2]['cells'], 'položka bez ceny s dotazem na cenu je v pořádku');
        $this->assertSame(['text' => 'položka neexistuje', 'badge' => 'warning'], $out['rows'][3]['cells']['state']);
    }

    public function testNonPayerSeesASinglePrice(): void
    {
        $form = $this->groupsForm([7 => self::item(['vat_group' => null])], vatPayer: false);
        $tab = $form->buildFormDefinition(['id' => 11], false)->tabs[1];

        $out = $form->renderSubtable($tab, [['id' => 1, 'item' => 7, 'ask' => 'none', 'color' => 'gray']], ['id' => 11]);

        $this->assertSame('Cena', $out['columns'][3]['label']);
        $this->assertArrayNotHasKey('state', $out['rows'][0]['cells']);
    }

    /** @param array<int, array<string, mixed>> $items */
    private function buttonsForm(array $items, bool $vatPayer = true): ButtonsForm
    {
        $form = new class('economy_pos_buttons') extends ButtonsForm {
            public ?ButtonAvailability $testAvailability = null;

            protected function availability(): ?ButtonAvailability
            {
                return $this->testAvailability;
            }
        };
        $form->testAvailability = $this->availability($items, $vatPayer);
        return $this->prepared($form, 'economy_pos_buttons');
    }

    /** @return list<array<string, mixed>> bloky prvku `content` formuláře tlačítka */
    private function contentBlocks(FormDefinition $def): array
    {
        foreach ($this->elements($def) as $el) {
            if ($el->type === 'content') {
                return $el->toArray()['blocks'];
            }
        }
        return [];
    }

    public function testButtonFormOffersItemLabelAskAndColor(): void
    {
        $form = $this->buttonsForm([]);
        $def = $form->buildFormDefinition(['button_group' => 11], true);

        $this->assertSame(
            ['item', 'label', 'ask', 'color'],
            array_values(array_filter(array_map(static fn(FormElement $el): ?string => $el->column, $this->elements($def)))),
        );
        $item = $this->element($def, 'item')->toArray();
        $this->assertSame('lookup', $item['type']);
        $this->assertSame(['none', 'quantity', 'price'], array_column($this->element($def, 'ask')->toArray()['options'], 'value'));
        $this->assertContains('gray', array_column($this->element($def, 'color')->toArray()['options'], 'value'));
        $this->assertSame([], $this->contentBlocks($def), 'bez položky formulář o ceně nic neříká');

        $data = ['button_group' => 11];
        $form->applyNewRecordDefaults($data);
        $this->assertSame(['button_group' => 11, 'color' => 'gray', 'ask' => 'none'], $data);
    }

    public function testButtonFormTellsThePriceOrWhyTheItemCannotBeSold(): void
    {
        $form = $this->buttonsForm([
            7 => self::item(),
            8 => self::item(['sales_price_with_vat' => null]),
            9 => self::item(['vat_group' => null]),
        ]);

        $this->assertSame(
            [['type' => 'hint', 'text' => 'Dnešní cena: 45,00 s DPH.']],
            $this->contentBlocks($form->buildFormDefinition(['item' => 7, 'ask' => 'none'], true)),
        );
        $this->assertSame(
            [['type' => 'notice', 'tone' => 'warning', 'text' => 'Položka nemá cenu — takové tlačítko se musí ptát na cenu.']],
            $this->contentBlocks($form->buildFormDefinition(['item' => 8, 'ask' => 'none'], true)),
        );
        $this->assertSame(
            [['type' => 'hint', 'text' => 'Položka nemá cenu — tlačítko se na ni zeptá.']],
            $this->contentBlocks($form->buildFormDefinition(['item' => 8, 'ask' => 'price'], true)),
        );
        $this->assertSame(
            'warning',
            $this->contentBlocks($form->buildFormDefinition(['item' => 9, 'ask' => 'none'], true))[0]['tone'],
        );

        $nonPayer = $this->buttonsForm([7 => self::item(['vat_group' => null])], vatPayer: false);
        $this->assertSame(
            [['type' => 'hint', 'text' => 'Dnešní cena: 45,00.']],
            $this->contentBlocks($nonPayer->buildFormDefinition(['item' => 7], true)),
        );
    }
}
