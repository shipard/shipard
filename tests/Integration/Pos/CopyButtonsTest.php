<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Pos;

use Shipard\Api\DocumentEventHandlerLoader;
use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Economy\Pos\Actions\CopyButtonsAction;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Akce Převzít tlačítka nad skutečným zdrojem dat (#222 U10): skupiny
 * s tlačítky přibudou za stávající v pořadí zdroje, neprodejné tlačítko se
 * nepřevezme, chyba uprostřed nezapíše nic a kasa V pořádku akci nenabízí.
 */
class CopyButtonsTest extends IntegrationTestCase
{
    private const PREFIX = 'IT-POSC';
    private const REGISTERS = 'economy_pos_registers';
    private const GROUPS = 'economy_pos_groups';
    private const BUTTONS = 'economy_pos_buttons';

    private RecordActionContext $context;
    private int $cashDesk;
    private int $sellable;
    private int $noPrice;

    protected function setUp(): void
    {
        parent::setUp();

        if (!isset($this->tables[self::GROUPS])) {
            $this->markTestSkipped('Zdroj dat nemá zapnutý doplněk economy.pos.');
        }
        if (!$this->dsConfig->isFree()) {
            $this->markTestSkipped('Test zapisuje a maže kasy — jen nad zdrojem dat s třídou `free`.');
        }
        $cashDesk = $this->db->fetchSingle('SELECT [id] FROM [economy_codebooks_cash_desks] WHERE [docState] = 40 ORDER BY [id] LIMIT 1');
        $template = $this->db->fetchRow('SELECT [item_kind], [unit] FROM [economy_items] WHERE [docState] = 40 ORDER BY [id] LIMIT 1');
        $group = $this->db->fetchSingle('SELECT [id] FROM [economy_items_vat_groups] WHERE [system_code] = %s', 'standard');
        if ($cashDesk === null || $template === null || $group === null) {
            $this->markTestSkipped('Zdroj dat nemá pokladnu, položku a základní daňovou skupinu.');
        }
        $this->cashDesk = (int) $cashDesk;
        $this->purge();

        $base = [
            'item_kind' => (int) $template['item_kind'], 'item_type' => 0, 'unit' => (int) $template['unit'],
            'vat_group' => (int) $group, 'docState' => 40, 'docStateMain' => 2,
        ];
        $this->sellable = $this->db->insertRow('economy_items', ['code' => self::PREFIX . '-1', 'name' => self::PREFIX . ' káva', 'sales_price_with_vat' => 45] + $base);
        $this->noPrice = $this->db->insertRow('economy_items', ['code' => self::PREFIX . '-2', 'name' => self::PREFIX . ' bez ceny'] + $base);

        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $config = ConfigRuntime::load($this->realDsPath, 'cs');
        $this->context = new RecordActionContext(
            self::REGISTERS,
            $this->db,
            $config,
            $this->dsConfig,
            'cs',
            $this->tables[self::REGISTERS],
            userId: 1,
            isAdmin: true,
            documents: DocumentLoader::load($this->dsConfig, $resolver),
            tables: $this->tables,
            dispatcher: DocumentEventHandlerLoader::load($this->dsConfig, $resolver, $this->db->getDibiConnection(), $config),
        );
    }

    protected function onTearDown(): void
    {
        if (isset($this->tables[self::GROUPS]) && $this->dsConfig->isFree()) {
            $this->purge();
        }
    }

    public function testGroupsAreAddedAfterTheExistingOnesAndUnsellableButtonsLeftOut(): void
    {
        $source = $this->register('zdroj');
        $drinks = $this->group($source, 'Nápoje', 2);
        $food = $this->group($source, 'Jídlo', 1);
        $this->button($drinks, $this->sellable, 2, 'Druhé');
        $this->button($drinks, $this->sellable, 1, 'První', 'green', 'quantity');
        $this->button($food, $this->noPrice, 1, 'Bez ceny');
        $this->button($food, $this->noPrice, 2, 'Na cenu', 'red', 'price');

        $target = $this->register('cíl');
        $this->group($target, 'Původní', 1);
        $record = $this->record($target);
        $action = new CopyButtonsAction();

        $this->assertTrue($action->available(self::REGISTERS, $record, $this->context));
        $dialog = $action->describe(self::REGISTERS, $record, $this->context)->toArray()['dialog'];
        $this->assertSame(
            [['value' => $source, 'label' => self::PREFIX . ' zdroj — skupin: 2, tlačítek: 4']],
            $dialog['fields'][0]['options'],
        );
        $this->assertSame('notice', $dialog['fields'][1]['type'], 'kasa už skupiny má');

        $result = $action->execute(self::REGISTERS, $record, new RecordActionInput(['source' => $source]), $this->context)->toArray();

        $this->assertSame('warning', $result['level']);
        $this->assertSame('Převzato skupin: 2, tlačítek: 3. Nepřevzatých tlačítek: 1 — bez ceny (1×).', $result['message']);
        $this->assertSame(
            [
                ['Původní', 1, []],
                // Pořadí zdroje: Jídlo (1) před Nápoji (2), tlačítka podle svého pořadí.
                ['Jídlo', 2, [['Na cenu', 1, 'red', 'price']]],
                ['Nápoje', 3, [['První', 1, 'green', 'quantity'], ['Druhé', 2, 'gray', 'none']]],
            ],
            $this->layout($target),
        );
        $this->assertCount(2, $this->layout($source), 'zdroj se nemění');

        // Druhé převzetí skupiny zdvojí.
        $action->execute(self::REGISTERS, $record, new RecordActionInput(['source' => $source]), $this->context);
        $this->assertSame(['Původní', 'Jídlo', 'Nápoje', 'Jídlo', 'Nápoje'], array_column($this->layout($target), 0));
    }

    public function testFailureInTheMiddleWritesNothing(): void
    {
        $source = $this->register('zdroj');
        $this->button($this->group($source, 'Nápoje', 1), $this->sellable, 1, 'Dobré');
        // Barva mimo nabídku — dokument tlačítka ji odmítne až při převzetí druhé skupiny.
        $this->button($this->group($source, 'Jídlo', 2), $this->sellable, 1, 'Špatné', 'pink');
        $target = $this->register('cíl');

        try {
            (new CopyButtonsAction())->execute(self::REGISTERS, $this->record($target), new RecordActionInput(['source' => $source]), $this->context);
            $this->fail('převzetí mělo skončit chybou');
        } catch (RecordActionValidationException $e) {
            $this->assertStringStartsWith('Nic se nepřevzalo — skupina Jídlo:', $e->fieldErrors()['_form']);
        }
        $this->assertSame([], $this->layout($target), 'první skupina s tlačítkem se vrátila s transakcí');
    }

    public function testConfirmedRegisterDoesNotOfferTheAction(): void
    {
        $source = $this->register('zdroj');
        $this->group($source, 'Nápoje', 1);
        $target = $this->register('cíl', 40);
        $action = new CopyButtonsAction();

        $this->assertFalse($action->available(self::REGISTERS, $this->record($target), $this->context));
        // Zdroj smí být i potvrzený; kasa bez jiné kasy se skupinami akci nemá.
        $this->assertFalse($action->available(self::REGISTERS, $this->record($source), $this->context));

        // I kdyby se provedení k potvrzené kase dostalo, zámek skupin nic nezapíše.
        try {
            $action->execute(self::REGISTERS, $this->record($target), new RecordActionInput(['source' => $source]), $this->context);
            $this->fail('zámek kasy měl převzetí odmítnout');
        } catch (RecordActionValidationException $e) {
            $this->assertArrayHasKey('_form', $e->fieldErrors());
        }
        $this->assertSame([], $this->layout($target));
    }

    private function register(string $name, int $docState = 10): int
    {
        return $this->db->insertRow(self::REGISTERS, [
            'name' => self::PREFIX . ' ' . $name, 'cash_desk' => $this->cashDesk, 'pay_cash' => 1,
            'docState' => $docState, 'docStateMain' => $docState === 40 ? 2 : 1,
        ]);
    }

    private function group(int $registerId, string $name, int $order): int
    {
        return $this->db->insertRow(self::GROUPS, ['register' => $registerId, 'name' => $name, 'order_pos' => $order]);
    }

    private function button(int $groupId, int $itemId, int $order, string $label, string $color = 'gray', string $ask = 'none'): int
    {
        return $this->db->insertRow(self::BUTTONS, [
            'button_group' => $groupId, 'item' => $itemId, 'label' => $label, 'color' => $color, 'ask' => $ask, 'order_pos' => $order,
        ]);
    }

    /** @return array<string, mixed> holý řádek kasy, jak ho akce dostává */
    private function record(int $registerId): array
    {
        return (array) $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', self::REGISTERS, $registerId);
    }

    /** @return list<array{string, int, list<array{string, int, string, string}>}> skupiny kasy s tlačítky podle pořadí */
    private function layout(int $registerId): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT [id], [name], [order_pos] FROM %n WHERE [register] = %i ORDER BY [order_pos], [id]', self::GROUPS, $registerId) as $group) {
            $out[] = [(string) $group['name'], (int) $group['order_pos'], array_map(
                static fn(array $b): array => [(string) $b['label'], (int) $b['order_pos'], (string) $b['color'], (string) $b['ask']],
                $this->db->fetchAll('SELECT [label], [order_pos], [color], [ask] FROM %n WHERE [button_group] = %i ORDER BY [order_pos], [id]', self::BUTTONS, (int) $group['id']),
            )];
        }
        return $out;
    }

    /** Smaže vše, co test založil (i zbytky po spadlém běhu). */
    private function purge(): void
    {
        $dibi = $this->db->getDibiConnection();
        $dibi->query('DELETE FROM [economy_items] WHERE [code] LIKE %like~', self::PREFIX . '-');
        $registers = $dibi->fetchPairs('SELECT [id], [id] FROM %n WHERE [name] LIKE %like~', self::REGISTERS, self::PREFIX . ' ');
        if ($registers === []) {
            return;
        }
        $groups = $dibi->fetchPairs('SELECT [id], [id] FROM %n WHERE [register] IN %in', self::GROUPS, $registers);
        if ($groups !== []) {
            $dibi->query('DELETE FROM %n WHERE [button_group] IN %in', self::BUTTONS, $groups);
            $dibi->query('DELETE FROM %n WHERE [id] IN %in', self::GROUPS, $groups);
        }
        $dibi->query('DELETE FROM %n WHERE [id] IN %in', self::REGISTERS, $registers);
    }
}
