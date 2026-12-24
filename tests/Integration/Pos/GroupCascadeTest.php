<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Pos;

use Shipard\Api\DocumentEventHandlerLoader;
use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Skupina kasy a její tlačítka přes skutečný `TableGateway` nad zdrojem dat
 * se zapnutým doplňkem Maloobchodní kasa (#222 D3): smazání skupiny smaže
 * její tlačítka v téže transakci a cizí nechá, uložení skupiny na tlačítka
 * nesahá (formulář jejich klíč neposílá — tlačítka mají vlastní dialog).
 */
class GroupCascadeTest extends IntegrationTestCase
{
    private const PREFIX = 'IT-POS';
    private const REGISTERS = 'economy_pos_registers';
    private const GROUPS = 'economy_pos_groups';
    private const BUTTONS = 'economy_pos_buttons';

    private TableGateway $gateway;
    private int $registerId;
    private int $itemId;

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
        $item = $this->db->fetchSingle('SELECT [id] FROM [economy_items] WHERE [docState] = 40 ORDER BY [id] LIMIT 1');
        if ($cashDesk === null || $item === null) {
            $this->markTestSkipped('Zdroj dat nemá pokladnu a položku V pořádku.');
        }
        $this->itemId = (int) $item;

        $this->purge();

        $this->registerId = $this->db->insertRow(self::REGISTERS, [
            'name' => self::PREFIX . ' kasa', 'cash_desk' => (int) $cashDesk, 'docState' => 10, 'docStateMain' => 1,
        ]);

        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $config = ConfigRuntime::load($this->realDsPath, 'cs');
        $dibi = $this->db->getDibiConnection();
        $def = $this->tables[self::GROUPS];
        $this->gateway = new TableGateway(
            self::GROUPS,
            $dibi,
            DocumentLoader::load($this->dsConfig, $resolver),
            $def->childTables,
            $config,
            $this->dsConfig,
            DocumentEventHandlerLoader::load($this->dsConfig, $resolver, $dibi, $config),
            $def->docStates,
            $def,
        );
    }

    protected function onTearDown(): void
    {
        if (isset($this->tables[self::GROUPS]) && $this->dsConfig->isFree()) {
            $this->purge();
        }
    }

    public function testDeletingAGroupDeletesItsButtonsOnly(): void
    {
        $drinks = $this->group('Nápoje');
        $food = $this->group('Jídlo');
        $this->button($drinks, 'Káva');
        $this->button($drinks, 'Čaj');
        $kept = $this->button($food, 'Polévka');

        $result = $this->gateway->deleteDocument($drinks);

        $this->assertTrue($result->isSuccess(), (string) $result->getErrorMessage());
        $this->assertSame([], $this->buttonIds($drinks));
        $this->assertNull($this->db->fetchSingle('SELECT [id] FROM %n WHERE [id] = %i', self::GROUPS, $drinks));
        $this->assertSame([$kept], $this->buttonIds($food));
        $this->assertSame($food, (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [id] = %i', self::GROUPS, $food));
    }

    public function testSavingAGroupLeavesItsButtonsAlone(): void
    {
        $group = $this->group('Nápoje');
        $buttons = [$this->button($group, 'Káva'), $this->button($group, 'Čaj')];

        $result = $this->gateway->saveDocument(['id' => $group, 'name' => self::PREFIX . ' Teplé nápoje']);

        $this->assertTrue($result->isSuccess(), (string) $result->getErrorMessage());
        $this->assertSame(
            self::PREFIX . ' Teplé nápoje',
            $this->db->fetchSingle('SELECT [name] FROM %n WHERE [id] = %i', self::GROUPS, $group),
        );
        $this->assertSame($buttons, $this->buttonIds($group));
    }

    /** Skupinu zakládá gateway — tak ji zakládá i dialog sub-tabulky. */
    private function group(string $name): int
    {
        $result = $this->gateway->saveDocument(['register' => $this->registerId, 'name' => self::PREFIX . ' ' . $name]);
        $this->assertTrue($result->isSuccess(), (string) $result->getErrorMessage());

        return (int) $result->getData()['id'];
    }

    private function button(int $groupId, string $label): int
    {
        return $this->db->insertRow(self::BUTTONS, [
            'button_group' => $groupId, 'item' => $this->itemId, 'label' => $label,
        ]);
    }

    /** @return list<int> */
    private function buttonIds(int $groupId): array
    {
        $ids = $this->db->getDibiConnection()->fetchPairs(
            'SELECT [id], [id] FROM %n WHERE [button_group] = %i ORDER BY [id]',
            self::BUTTONS,
            $groupId,
        );
        return array_map('intval', array_values($ids));
    }

    /** Smaže vše, co test založil (i zbytky po spadlém běhu). */
    private function purge(): void
    {
        $dibi = $this->db->getDibiConnection();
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
