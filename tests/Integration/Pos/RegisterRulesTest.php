<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Pos;

use Shipard\Api\AuthContext;
use Shipard\Api\Controller\FormController;
use Shipard\Api\DocumentEventHandlerLoader;
use Shipard\Api\DocumentLoader;
use Shipard\Api\FormLoader;
use Shipard\Api\Request;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Pravidla kasy nad skutečným zdrojem dat se zapnutým doplňkem (#222 U8,
 * U12): skupiny a tlačítka jdou měnit jen u kasy v Konceptu a V opravě —
 * uložení, smazání i přesun řádku; název kasy je jedinečný a nové řádky
 * jdou na konec svého rodiče.
 */
class RegisterRulesTest extends IntegrationTestCase
{
    private const PREFIX = 'IT-POS';
    private const REGISTERS = 'economy_pos_registers';
    private const GROUPS = 'economy_pos_groups';
    private const BUTTONS = 'economy_pos_buttons';

    private DocumentRegistry $documents;
    private ConfigRuntime $config;
    private ModulePathResolver $resolver;
    private int $cashDesk;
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
        $this->resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');
        $this->documents = DocumentLoader::load($this->dsConfig, $this->resolver);

        $homeCurrency = (string) ((new SettingsStore($this->db))->get('economy.homeCurrency') ?? 'czk');
        $cashDesk = $this->db->fetchSingle(
            'SELECT [id] FROM [economy_codebooks_cash_desks] WHERE [docState] = 40 AND LOWER([currency]) = %s ORDER BY [id] LIMIT 1',
            strtolower($homeCurrency),
        );
        if ($cashDesk === null) {
            $this->markTestSkipped('Zdroj dat nemá pokladnu V pořádku v domácí měně.');
        }
        $this->cashDesk = (int) $cashDesk;

        $this->purge();

        // Vlastní položka testu: základní daňová skupina a cena s DPH. Jestli ji
        // jde dát na tlačítko, říká stejná třída jako při uložení.
        $template = $this->db->fetchRow('SELECT [item_kind], [unit] FROM [economy_items] WHERE [docState] = 40 ORDER BY [id] LIMIT 1');
        $group = $this->db->fetchSingle('SELECT [id] FROM [economy_items_vat_groups] WHERE [system_code] = %s', 'standard');
        if ($template === null || $group === null) {
            $this->markTestSkipped('Zdroj dat nemá položku V pořádku a základní daňovou skupinu.');
        }
        $this->itemId = $this->db->insertRow('economy_items', [
            'code' => self::PREFIX . '-1', 'name' => self::PREFIX . ' káva', 'item_kind' => (int) $template['item_kind'],
            'item_type' => 0, 'unit' => (int) $template['unit'], 'vat_group' => (int) $group,
            'sales_price_with_vat' => 45, 'docState' => 40, 'docStateMain' => 2,
        ]);
        $state = ButtonAvailability::create($this->db, $this->config, $this->dsConfig, new SettingsStore($this->db), date('Y-m-d'))
            ->of($this->itemId);
        if (!$state->isAvailable()) {
            $this->markTestSkipped("Položku testu tu prodat nejde ({$state->reason}).");
        }
    }

    protected function onTearDown(): void
    {
        if (isset($this->tables[self::GROUPS]) && $this->dsConfig->isFree()) {
            $this->purge();
        }
    }

    public function testRegisterInDraftTakesGroupsAndButtonsAtTheEnd(): void
    {
        $register = $this->register('Bar', 10);

        $first = $this->saved(self::GROUPS, ['register' => $register, 'name' => 'Nápoje']);
        $second = $this->saved(self::GROUPS, ['register' => $register, 'name' => 'Jídlo']);
        $this->assertSame([1, 2], [$this->orderOf(self::GROUPS, $first), $this->orderOf(self::GROUPS, $second)]);

        $coffee = $this->saved(self::BUTTONS, ['button_group' => $first, 'item' => $this->itemId, 'label' => 'Káva']);
        $tea = $this->saved(self::BUTTONS, ['button_group' => $first, 'item' => $this->itemId]);
        $this->assertSame([1, 2], [$this->orderOf(self::BUTTONS, $coffee), $this->orderOf(self::BUTTONS, $tea)]);
        $this->assertSame(1, $this->orderOf(self::BUTTONS, $this->saved(self::BUTTONS, ['button_group' => $second, 'item' => $this->itemId])));

        // Přesun tlačítka a skupiny.
        $this->assertSame(200, $this->move(self::GROUPS, 'buttons', $first, $tea, 'up')->getStatus());
        $this->assertSame([2, 1], [$this->orderOf(self::BUTTONS, $coffee), $this->orderOf(self::BUTTONS, $tea)]);
        $this->assertSame(200, $this->move(self::REGISTERS, 'groups', $register, $second, 'up')->getStatus());
        $this->assertSame([2, 1], [$this->orderOf(self::GROUPS, $first), $this->orderOf(self::GROUPS, $second)]);
    }

    public function testConfirmedRegisterRefusesSaveDeleteAndMove(): void
    {
        $register = $this->register('Bar', 80);
        $group = $this->saved(self::GROUPS, ['register' => $register, 'name' => 'Nápoje']);
        $other = $this->saved(self::GROUPS, ['register' => $register, 'name' => 'Jídlo']);
        $button = $this->saved(self::BUTTONS, ['button_group' => $group, 'item' => $this->itemId]);
        $second = $this->saved(self::BUTTONS, ['button_group' => $group, 'item' => $this->itemId, 'label' => 'Druhé']);

        // Kasa přes dokument do V pořádku — jen hotově, terminál není potřeba.
        $confirmed = $this->gateway(self::REGISTERS)->saveDocument(['id' => $register, 'docState' => 40]);
        $this->assertTrue($confirmed->isSuccess(), (string) $confirmed->getErrorMessage());

        foreach ([
            [self::GROUPS, ['register' => $register, 'name' => 'Nová']],
            [self::GROUPS, ['id' => $group, 'name' => 'Pití']],
            [self::BUTTONS, ['button_group' => $group, 'item' => $this->itemId]],
            [self::BUTTONS, ['id' => $button, 'label' => 'Káva']],
        ] as [$table, $data]) {
            $result = $this->gateway($table)->saveDocument($this->prefixed($data));
            $this->assertFalse($result->isSuccess(), $table . ' ' . json_encode($data));
            $this->assertSame(['locked'], array_column($result->getValidation()?->toArray() ?? [], 'code'), $table);
        }

        $this->assertFalse($this->gateway(self::BUTTONS)->deleteDocument($button)->isSuccess());
        $this->assertFalse($this->gateway(self::GROUPS)->deleteDocument($group)->isSuccess());
        $this->assertSame($button, (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [id] = %i', self::BUTTONS, $button));

        $moved = $this->move(self::GROUPS, 'buttons', $group, $second, 'up');
        $this->assertSame(422, $moved->getStatus(), (string) json_encode($moved->getPayload()));
        $this->assertSame('DOCUMENT_LOCKED', $moved->getPayload()['error']['code']);
        $this->assertNotSame(200, $this->move(self::REGISTERS, 'groups', $register, $other, 'up')->getStatus());
        $this->assertSame([1, 2], [$this->orderOf(self::BUTTONS, $button), $this->orderOf(self::BUTTONS, $second)]);
        $this->assertSame([1, 2], [$this->orderOf(self::GROUPS, $group), $this->orderOf(self::GROUPS, $other)]);

        // Přes V opravě to zase jde.
        $this->assertTrue($this->gateway(self::REGISTERS)->saveDocument(['id' => $register, 'docState' => 80])->isSuccess());
        $this->saved(self::BUTTONS, ['id' => $button, 'label' => 'Káva']);
        $this->assertTrue($this->gateway(self::GROUPS)->deleteDocument($group)->isSuccess());
        $this->assertSame(0, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [button_group] = %i', self::BUTTONS, $group));
    }

    public function testRegisterNameIsUniqueAndCardNeedsATerminal(): void
    {
        $this->register('Bar', 10);

        $duplicate = $this->gateway(self::REGISTERS)->saveDocument([
            'name' => self::PREFIX . ' bar', 'cash_desk' => $this->cashDesk, 'pay_cash' => 1,
        ]);
        $this->assertSame(['duplicate'], array_column($duplicate->getValidation()?->toArray() ?? [], 'code'));

        $none = $this->gateway(self::REGISTERS)->saveDocument([
            'name' => self::PREFIX . ' Terasa', 'cash_desk' => $this->cashDesk, 'pay_cash' => 0, 'pay_card' => 0,
        ]);
        $this->assertSame(['no_payment'], array_column($none->getValidation()?->toArray() ?? [], 'code'));

        $hasTerminal = $this->db->fetchSingle(
            'SELECT COUNT(*) FROM [economy_codebooks_payment_terminals] WHERE [cash_desk] = %i AND [docState] = 40',
            $this->cashDesk,
        );
        if ((int) $hasTerminal > 0) {
            $this->markTestIncomplete('Pokladna má platební terminál — pravidlo karty bez terminálu tu ověřit nejde.');
        }
        $card = $this->gateway(self::REGISTERS)->saveDocument([
            'name' => self::PREFIX . ' Terasa', 'cash_desk' => $this->cashDesk, 'pay_cash' => 1, 'pay_card' => 1,
        ]);
        $this->assertTrue($card->isSuccess(), 'koncept terminál nehlídá: ' . $card->getErrorMessage());
        $confirm = $this->gateway(self::REGISTERS)->saveDocument(['id' => (int) $card->getData()['id'], 'docState' => 40]);
        $this->assertSame(['card_terminal_missing'], array_column($confirm->getValidation()?->toArray() ?? [], 'code'));
    }

    /** Kód kasy (#224 U1): z názvu při založení, přejmenování ho nemění. */
    public function testRegisterGetsACodeThatSurvivesRenaming(): void
    {
        $first = $this->register('Bar', 10);
        $code = (string) $this->db->fetchSingle('SELECT [code] FROM %n WHERE [id] = %i', self::REGISTERS, $first);
        $this->assertSame('it-pos-bar', $code);

        // Přejmenování kód nechává; uvolněný název dostane nová kasa s dalším kódem.
        $rename = $this->gateway(self::REGISTERS)->saveDocument(['id' => $first, 'name' => self::PREFIX . ' Výčep']);
        $this->assertTrue($rename->isSuccess(), (string) $rename->getErrorMessage());
        $this->assertSame($code, $this->db->fetchSingle('SELECT [code] FROM %n WHERE [id] = %i', self::REGISTERS, $first));
        $second = $this->register('Bar', 10);
        $this->assertSame('it-pos-bar-2', $this->db->fetchSingle('SELECT [code] FROM %n WHERE [id] = %i', self::REGISTERS, $second));

        // Kód jiné kasy, vymazání a tvar mimo pravidlo kódu.
        $codes = fn (array $data): array => array_map(
            static fn (array $e): string => $e['column'] . ':' . $e['code'],
            $this->gateway(self::REGISTERS)->saveDocument($data)->getValidation()?->toArray() ?? [],
        );
        $this->assertSame(['code:duplicate'], $codes(['id' => $second, 'code' => 'IT-POS-BAR']));
        $this->assertSame(['code:required'], $codes(['id' => $second, 'code' => '']));
        $this->assertSame(['code:invalid_value'], $codes(['id' => $second, 'code' => 'bar 2']));

        // Kód drží i kasa v koši.
        $trash = $this->gateway(self::REGISTERS)->saveDocument(['id' => $first, 'docState' => 90]);
        $this->assertTrue($trash->isSuccess(), (string) $trash->getErrorMessage());
        $this->assertSame(['code:duplicate'], $codes(['id' => $second, 'code' => $code]));
    }

    private function gateway(string $table): TableGateway
    {
        $dibi = $this->db->getDibiConnection();
        $def = $this->tables[$table];
        return new TableGateway(
            $table,
            $dibi,
            $this->documents,
            $def->childTables,
            $this->config,
            $this->dsConfig,
            DocumentEventHandlerLoader::load($this->dsConfig, $this->resolver, $dibi, $this->config),
            $def->docStates,
            $def,
        );
    }

    /** @param array<string, mixed> $data */
    private function prefixed(array $data): array
    {
        if (isset($data['name'])) {
            $data['name'] = self::PREFIX . ' ' . $data['name'];
        }
        return $data;
    }

    /** @param array<string, mixed> $data */
    private function saved(string $table, array $data): int
    {
        $result = $this->gateway($table)->saveDocument($this->prefixed($data));
        $this->assertTrue($result->isSuccess(), $table . ': ' . json_encode($result->getValidation()?->toArray()));
        return (int) $result->getData()['id'];
    }

    /** Kasu zakládá dokument; do stavu mimo Koncept ji test posune zvlášť. */
    private function register(string $name, int $docState): int
    {
        $id = $this->saved(self::REGISTERS, ['name' => $name, 'cash_desk' => $this->cashDesk, 'pay_cash' => 1, 'pay_card' => 0]);
        if ($docState !== 10) {
            $result = $this->gateway(self::REGISTERS)->saveDocument(['id' => $id, 'docState' => $docState]);
            $this->assertTrue($result->isSuccess(), (string) $result->getErrorMessage());
        }
        return $id;
    }

    private function orderOf(string $table, int $id): int
    {
        return (int) $this->db->fetchSingle('SELECT [order_pos] FROM %n WHERE [id] = %i', $table, $id);
    }

    private function move(string $parentTable, string $tabId, int $parentId, int $rowId, string $direction): \Shipard\Api\Response
    {
        $request = Request::fromArray(
            'POST', "/_ui/form/{$parentTable}/subtable/{$tabId}/{$parentId}/move", [],
            (string) json_encode(['id' => $rowId, 'direction' => $direction]), ['Content-Type' => 'application/json'],
        );
        return (new FormController())->subtableMove(
            $parentTable, $tabId, $parentId, $request, $this->tables, $this->db,
            FormLoader::load($this->dsConfig, $this->resolver), $this->config,
            new AuthContext(true, 1, 'session', null, true), $this->documents,
        );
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
