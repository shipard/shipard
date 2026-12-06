<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Api\Controller;

use PHPUnit\Framework\TestCase;
use Shipard\Api\AuthContext;
use Shipard\Api\Controller\FormController;
use Shipard\Api\Request;
use Shipard\Api\Response;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocumentEventDispatcher;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\FormRegistry;
use Shipard\Core\Form\Lookup\LookupRegistry;
use Shipard\Core\Form\TableForm;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Tests\Fixtures\Core\Form\StubFormA;

/**
 * Formulář s virtuálními poli: rozklad JSON sloupce `extras` na `_extra_*`.
 * Vrací i klíče mimo kontrakt (bez podtržítka, shodný se sloupcem) — ty
 * controller zahazuje.
 */
class VirtualFieldsForm extends TableForm
{
    /** @var list<array<string, mixed>> data, se kterými se formuláře controller ptal */
    public static array $asked = [];

    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $tab = $this->tab('basic', 'Basic')
            ->section()
                ->col()
                    ->input('name')
                    ->input('_extra_color', label: 'Color (' . ($data['_extra_color'] ?? 'none') . ')')
                    ->input('_extra_size', label: 'Size')
            ->build();
        return new FormDefinition(table: $this->table, title: 'Record', titleNew: 'New record', tabs: [$tab]);
    }

    public function virtualFields(array $data): array
    {
        self::$asked[] = $data;
        $extras = $data['extras'] ?? null;
        $extras = is_string($extras) ? json_decode($extras, true) : $extras;
        $extras = is_array($extras) ? $extras : [];
        return [
            '_extra_color' => $extras['color'] ?? null,
            '_extra_size' => $extras['size'] ?? null,
            // Mimo kontrakt: bez podtržítka a shodný se sloupcem tabulky.
            'extra_plain' => 'x',
            '_shadow' => 'x',
        ];
    }
}

/** Controller s podstrčenou gateway (Dibi\Connection je final). */
class VirtualFieldsFormController extends FormController
{
    public ?TableGateway $gateway = null;

    protected function buildGateway(
        string $table,
        TableDefinition $def,
        DataSourceConnection $db,
        DocumentRegistry $documentRegistry,
        ?ConfigRuntime $config,
        ?DataSourceConfig $dsConfig,
        ?DocumentEventDispatcher $eventDispatcher,
    ): TableGateway {
        return $this->gateway ?? throw new \LogicException('gateway not set');
    }
}

/** Gateway, která zaznamená ukládaná data. */
class VirtualFieldsGateway extends TableGateway
{
    /** @var list<array<string, mixed>> */
    public array $saved = [];

    public static function create(): self
    {
        return (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
    }

    public function saveDocument(array $data): DocumentResult
    {
        $this->saved[] = $data;
        return DocumentResult::ok(['id' => 7] + $data);
    }
}

/**
 * Virtuální pole formuláře (`TableForm::virtualFields()`,
 * docs/edit-forms.md kap. 28): `meta`, odpověď `save` a `recalculate` je
 * přidávají do `data`, `save` pustí do dat gateway jen klíče, které
 * formulář vyjmenuje. Zápis je věc Document třídy — tady se ověřuje jen,
 * co gateway dostane.
 */
final class FormControllerVirtualFieldsTest extends TestCase
{
    private const TABLE = 'records_tbl';

    private VirtualFieldsFormController $ctrl;
    private VirtualFieldsGateway $gateway;

    protected function setUp(): void
    {
        $this->ctrl = new VirtualFieldsFormController();
        $this->gateway = VirtualFieldsGateway::create();
        $this->ctrl->gateway = $this->gateway;
        VirtualFieldsForm::$asked = [];
    }

    /** @return array<string, TableDefinition> */
    private function tables(): array
    {
        return [self::TABLE => TableDefinition::fromArray([
            'tableId' => 510,
            'name' => 'Records',
            'columns' => [
                ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true],
                ['id' => 'name', 'name' => 'Name', 'type' => 'varchar', 'length' => 100],
                ['id' => 'extras', 'name' => 'Extras', 'type' => 'json', 'nullable' => true, 'system' => true],
                ['id' => '_shadow', 'name' => 'Shadow', 'type' => 'varchar', 'length' => 10, 'nullable' => true, 'system' => true],
            ],
        ])];
    }

    private function forms(string $class = VirtualFieldsForm::class): FormRegistry
    {
        return new FormRegistry([['table' => self::TABLE, 'class' => $class]]);
    }

    private function db(): DataSourceConnection
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturn(['id' => 7, 'name' => 'Record 7', 'extras' => '{"color":"red"}', '_shadow' => null]);
        return $db;
    }

    private function admin(): AuthContext
    {
        return new AuthContext(true, 1, 'session', null, true);
    }

    /** @return array<string, mixed> payload odpovědi */
    private function meta(?int $id, array $defaults = [], ?FormRegistry $forms = null): array
    {
        $response = $this->ctrl->meta(
            self::TABLE, $id, $this->tables(), $this->db(), $forms ?? $this->forms(), null,
            new LookupRegistry(), new ModulePathResolver([]), 'en', $defaults, $this->admin(),
        );
        $this->assertSame(200, $response->getStatus(), (string) json_encode($response->getPayload()));
        return $response->getPayload()['data'];
    }

    private function save(?int $id, array $body, ?FormRegistry $forms = null): Response
    {
        $path = '/_ui/form/' . self::TABLE . '/save' . ($id === null ? '' : '/' . $id);
        $request = Request::fromArray($id === null ? 'POST' : 'PUT', $path, [], (string) json_encode($body), ['Content-Type' => 'application/json']);
        return $this->ctrl->save(
            self::TABLE, $id, $request, $this->tables(), $this->db(), null, $forms ?? $this->forms(),
            new ModulePathResolver([]), new LookupRegistry(), 'en', null, null, $this->admin(), null,
        );
    }

    /** @return array<string, mixed> payload odpovědi */
    private function recalculate(array $data): array
    {
        $request = Request::fromArray(
            'POST',
            '/_ui/form/' . self::TABLE . '/recalculate',
            [],
            (string) json_encode(['changedColumn' => 'name', 'data' => $data]),
            ['Content-Type' => 'application/json'],
        );
        $response = $this->ctrl->recalculate(
            self::TABLE, $request, $this->tables(), $this->db(), $this->forms(), null,
            new LookupRegistry(), new ModulePathResolver([]), 'en', $this->admin(),
        );
        $this->assertSame(200, $response->getStatus(), (string) json_encode($response->getPayload()));
        return $response->getPayload()['data'];
    }

    public function testMetaAddsVirtualFieldsToData(): void
    {
        $payload = $this->meta(7);

        $this->assertSame('red', $payload['data']['_extra_color']);
        // Všechna pole, i nevyplněná.
        $this->assertArrayHasKey('_extra_size', $payload['data']);
        $this->assertNull($payload['data']['_extra_size']);
        // Klíč bez podtržítka a klíč shodný se sloupcem tabulky controller zahodí.
        $this->assertArrayNotHasKey('extra_plain', $payload['data']);
        $this->assertNull($payload['data']['_shadow']);
        // Definice formuláře se staví už s virtuálními poli v datech.
        $this->assertStringContainsString('Color (red)', (string) json_encode($payload['formDefinition']));
    }

    public function testMetaOfANewRecordKeepsPrefillOfTheClient(): void
    {
        $payload = $this->meta(null, ['_extra_color' => 'blue']);

        $this->assertSame('blue', $payload['data']['_extra_color']);
        $this->assertArrayHasKey('_extra_size', $payload['data']);
    }

    public function testFormWithoutVirtualFieldsIsUnchanged(): void
    {
        $forms = $this->forms(StubFormA::class);
        $payload = $this->meta(7, forms: $forms);
        $this->assertSame(['id', 'name', 'extras', '_shadow'], array_keys($payload['data']), 'jen sloupce tabulky');

        // Klíč s podtržítkem, který formulář nezná, do gateway nejde.
        $response = $this->save(7, ['name' => 'Renamed', '_extra_color' => 'blue'], $forms);
        $this->assertSame(200, $response->getStatus());
        $this->assertArrayNotHasKey('_extra_color', $this->gateway->saved[0]);
    }

    public function testSavePassesOnlyFieldsTheFormNames(): void
    {
        $response = $this->save(7, ['name' => 'Renamed', '_extra_color' => 'blue', '_unknown' => 'x', '_shadow' => 'y', 'extras' => '{"color":"hack"}']);

        $this->assertSame(200, $response->getStatus(), (string) json_encode($response->getPayload()));
        $saved = $this->gateway->saved[0];
        $this->assertSame(['_extra_color' => 'blue', 'id' => 7, 'name' => 'Renamed'], self::sorted(array_diff_key($saved, ['modified' => true])));
        // Formulář dostal tělo požadavku s id záznamu.
        $asked = VirtualFieldsForm::$asked[0];
        $this->assertSame([7, 'blue'], [$asked['id'] ?? null, $asked['_extra_color'] ?? null]);
        // Odpověď nese virtuální pole nad uloženým záznamem.
        $this->assertSame('red', $response->getPayload()['data']['data']['_extra_color']);
    }

    public function testSaveOfANewRecordAndWithoutVirtualKeys(): void
    {
        $response = $this->save(null, ['name' => 'New', '_extra_size' => 'L']);
        $this->assertSame(201, $response->getStatus(), (string) json_encode($response->getPayload()));
        $this->assertSame('L', $this->gateway->saved[0]['_extra_size'] ?? null);
        $this->assertArrayNotHasKey('id', VirtualFieldsForm::$asked[0]);

        // Tělo bez klíče s podtržítkem: formuláře se na pole při vstupu nikdo neptá.
        VirtualFieldsForm::$asked = [];
        $this->save(7, ['name' => 'Renamed']);
        $this->assertCount(1, VirtualFieldsForm::$asked, 'jen odpověď uložení');
    }

    public function testRecalculateKeepsValuesOfTheClientAndAddsMissingOnes(): void
    {
        $payload = $this->recalculate(['id' => 7, 'name' => 'Record 7', 'extras' => '{"color":"red","size":"M"}', '_extra_color' => 'green']);

        // Hodnota z klienta má přednost, chybějící pole se doplní.
        $this->assertSame(['green', 'M'], [$payload['data']['_extra_color'], $payload['data']['_extra_size']]);
        $this->assertArrayNotHasKey('extra_plain', $payload['data']);
        $this->assertStringContainsString('Color (green)', (string) json_encode($payload['formDefinition']));
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function sorted(array $values): array
    {
        ksort($values);
        return $values;
    }
}
