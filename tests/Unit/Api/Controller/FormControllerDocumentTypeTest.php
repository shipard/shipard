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
use Shipard\Core\Form\FormRegistry;
use Shipard\Core\Form\Lookup\LookupRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Tests\Fixtures\Core\Form\StubSubtableParentForm;

/** Testovací subclass — podstrčí fake gateway (Dibi\Connection je final). */
class TestableDocumentTypeFormController extends FormController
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

/** Fake gateway — zaznamená ukládaná data a vrátí předpřipravený výsledek. */
class DocumentTypeFakeGateway extends TableGateway
{
	/** @var list<array<string, mixed>> */
	public array $saved = [];
	private DocumentResult $result;

	public static function create(DocumentResult $result): self
	{
		$instance = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
		$instance->result = $result;
		return $instance;
	}

	public function saveDocument(array $data): DocumentResult
	{
		$this->saved[] = $data;
		return $this->result;
	}
}

/**
 * Typ nového záznamu polymorfní tabulky (#200 D2): sloupec typu je `system`
 * a běžným uložením neprojde, ale u **insertu** ho `FormController` předá
 * gatewayi, aby vybrala třídu dokumentu typu. U úpravy ne — tam rozhoduje
 * typ uloženého záznamu (`TableGateway`, D1). Tady se ověřuje jen, co
 * gateway dostane.
 */
final class FormControllerDocumentTypeTest extends TestCase
{
	private TestableDocumentTypeFormController $ctrl;
	private DocumentTypeFakeGateway $gateway;

	protected function setUp(): void
	{
		$this->ctrl = new TestableDocumentTypeFormController();
		$this->gateway = DocumentTypeFakeGateway::create(DocumentResult::ok(['id' => 7]));
		$this->ctrl->gateway = $this->gateway;
	}

	/** @return array<string, TableDefinition> */
	private function tables(): array
	{
		return [
			'parent_tbl' => TableDefinition::fromArray([
				'tableId' => 500,
				'name'    => 'Parent',
				'columns' => [
					['id' => 'id',   'name' => 'ID',   'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true],
					['id' => 'name', 'name' => 'Name', 'type' => 'varchar', 'length' => 100],
					['id' => 'kind', 'name' => 'Kind', 'type' => 'varchar', 'length' => 10, 'system' => true],
					['id' => 'lock', 'name' => 'Lock', 'type' => 'varchar', 'length' => 10, 'system' => true],
				],
			]),
		];
	}

	private function typedRegistry(string $typeColumn = 'kind'): DocumentRegistry
	{
		return new DocumentRegistry([
			['table' => 'parent_tbl', 'typeColumn' => $typeColumn, 'classes' => [], 'defaultClass' => null],
		]);
	}

	private function save(?int $id, array $body, ?DocumentRegistry $documents): Response
	{
		$db = $this->createMock(DataSourceConnection::class);
		$db->method('fetchRow')->willReturn(['id' => 7, 'name' => 'Parent 7']);

		$method = $id === null ? 'POST' : 'PUT';
		$path = '/_ui/form/parent_tbl/save' . ($id === null ? '' : '/' . $id);
		$request = Request::fromArray($method, $path, [], json_encode($body), ['Content-Type' => 'application/json']);
		return $this->ctrl->save(
			'parent_tbl', $id, $request, $this->tables(), $db, null,
			new FormRegistry([['table' => 'parent_tbl', 'class' => StubSubtableParentForm::class]]),
			new ModulePathResolver([]), new LookupRegistry(), 'cs', $documents, null,
			new AuthContext(true, 1, 'session', null, true), null,
		);
	}

	private function httpStatus(Response $response): int
	{
		return (new \ReflectionClass($response))->getProperty('status')->getValue($response);
	}

	public function testNewRecordPassesTypeColumnToTheGateway(): void
	{
		$res = $this->save(null, ['name' => 'Acme', 'kind' => 'cash', 'lock' => 'x'], $this->typedRegistry());

		$this->assertSame(201, $this->httpStatus($res), json_encode($res->getPayload()));
		$this->assertSame(
			['name' => 'Acme', 'kind' => 'cash'],
			$this->gateway->saved[0],
			'typ projde, jiný systémový sloupec ne',
		);
	}

	public function testUpdateDoesNotPassTypeColumn(): void
	{
		$res = $this->save(7, ['name' => 'Acme 2', 'kind' => 'cash'], $this->typedRegistry());

		$this->assertSame(200, $this->httpStatus($res), json_encode($res->getPayload()));
		$this->assertSame(['name' => 'Acme 2', 'id' => 7], $this->gateway->saved[0]);
	}

	/** @return iterable<string, array{mixed}> */
	public static function unusableTypes(): iterable
	{
		yield 'prázdný řetězec' => [''];
		yield 'null' => [null];
		yield 'pole' => [['cash']];
		yield 'boolean' => [true];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('unusableTypes')]
	public function testNewRecordWithoutUsableTypeStaysUntouched(mixed $kind): void
	{
		$res = $this->save(null, ['name' => 'Acme', 'kind' => $kind], $this->typedRegistry());

		$this->assertSame(201, $this->httpStatus($res), json_encode($res->getPayload()));
		$this->assertSame(['name' => 'Acme'], $this->gateway->saved[0]);
	}

	public function testNewRecordWithoutTypeInBodyStaysUntouched(): void
	{
		$this->save(null, ['name' => 'Acme'], $this->typedRegistry());

		$this->assertSame(['name' => 'Acme'], $this->gateway->saved[0]);
	}

	public function testTableWithoutTypeColumnRegistrationDropsSystemColumn(): void
	{
		// Registrace `{table, class}`, neregistrovaná tabulka i volání bez
		// registru: `kind` je obyčejný systémový sloupec a z těla se nebere.
		$singleClass = new DocumentRegistry([
			['table' => 'parent_tbl', 'class' => \Shipard\Core\Document\DefaultDocument::class],
		]);
		foreach ([$singleClass, new DocumentRegistry(), null] as $documents) {
			$this->save(null, ['name' => 'Acme', 'kind' => 'cash'], $documents);
		}

		$this->assertSame(
			[['name' => 'Acme'], ['name' => 'Acme'], ['name' => 'Acme']],
			$this->gateway->saved,
		);
	}

	public function testTypeColumnMissingInTableDefinitionIsIgnored(): void
	{
		// Registrace jmenuje sloupec, který tabulka nemá — do SQL nesmí dojít.
		$this->save(null, ['name' => 'Acme', 'ghost' => 'cash'], $this->typedRegistry('ghost'));

		$this->assertSame(['name' => 'Acme'], $this->gateway->saved[0]);
	}
}
