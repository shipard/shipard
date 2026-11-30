<?php
declare(strict_types=1);

namespace Shipard\Tests\Unit\Api\Controller;

use PHPUnit\Framework\TestCase;
use Shipard\Api\AuthContext;
use Shipard\Api\Controller\ViewerController;
use Shipard\Api\Request;
use Shipard\Api\Response;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleUiExtensions;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Core\Viewer\ViewerDefinition;
use Shipard\Core\Viewer\ViewerRegistry;
use Shipard\Module\Test\UiExtensions\FixtureRowDecorator;
use Shipard\Tests\Unit\Core\Module\UiExtensionFixtures;

/**
 * Stub stromového vieweru: budova 1 s podlažími 10 a 20, pod nimi místnosti.
 * Hledání vybere jen místnosti s kódem; předci se dotahují přes
 * selectTreeRowsByIds(). Volání zachytává do static polí (controller
 * instanci vieweru neexponuje).
 */
class TreeStubViewer extends TableViewer
{
	/** @var array<int, array<string, mixed>> */
	public const ROWS = [
		1   => ['id' => 1, 'parent' => null, 'pos' => 1, 'name' => 'Budova A', 'code' => 'A'],
		10  => ['id' => 10, 'parent' => 1, 'pos' => 1, 'name' => '1. NP', 'code' => '1'],
		20  => ['id' => 20, 'parent' => 1, 'pos' => 2, 'name' => '2. NP', 'code' => '2'],
		101 => ['id' => 101, 'parent' => 10, 'pos' => 1, 'name' => 'Kancelář', 'code' => '101'],
		201 => ['id' => 201, 'parent' => 20, 'pos' => 1, 'name' => 'Zasedačka', 'code' => '201'],
	];

	public static bool $selectRowsCalled = false;
	/** @var array{0: ?string, 1: array}|null */
	public static ?array $lastTreeSelect = null;
	/** @var list<list<int>> */
	public static array $idRequests = [];
	public static ?int $maxNodes = null;

	public function selectRows(?string $search, array $filters, int $pageNumber): array
	{
		self::$selectRowsCalled = true;
		return array_values(self::ROWS);
	}

	public function renderRow(array $rowData): array
	{
		return ['id' => (int) $rowData['id'], 't1' => (string) $rowData['name']];
	}

	public function getTreeOptions(): ?array
	{
		$options = [
			'parentColumn' => 'parent',
			'columns'      => [
				['id' => 'name', 'label' => 'Name', 'grow' => true],
				['id' => 'code', 'label' => 'Code', 'width' => 96],
			],
		];
		if (self::$maxNodes !== null) {
			$options['maxNodes'] = self::$maxNodes;
		}
		return $options;
	}

	public function getDefaultLayout(): string
	{
		return 'tree';
	}

	public function selectTreeRows(?string $search, array $filters): array
	{
		self::$lastTreeSelect = [$search, $filters];
		$rows = array_values(self::ROWS);
		if ($search === null || $search === '') {
			return $rows;
		}
		return array_values(array_filter($rows, static fn (array $r): bool => str_contains((string) $r['code'], $search)));
	}

	public function selectTreeRowsByIds(array $ids): array
	{
		self::$idRequests[] = $ids;
		return array_values(array_intersect_key(self::ROWS, array_flip($ids)));
	}

	public function compareTreeRows(array $a, array $b): int
	{
		return $a['pos'] <=> $b['pos'];
	}

	public function renderTreeRow(array $rowData): array
	{
		$row = [
			'id'    => (int) $rowData['id'],
			'cells' => ['name' => (string) $rowData['name'], 'code' => (string) $rowData['code']],
		];
		if ((int) $rowData['id'] === 1) {
			$row['icon'] = 'place-building';
			$row['rowAction'] = ['id' => 'addChild', 'label' => 'Add child', 'kind' => 'open_form'];
		}
		return $row;
	}
}

/**
 * Strom nad fixturovou tabulkou s dekorátorem řádků (#187): tatáž budova,
 * stromová buňka `name` v každém tvaru, který buňka smí mít (řetězec,
 * `null`, seznam spanů, objekt), a příznak `contact_payment`, podle kterého
 * fixturový dekorátor štítkuje — zasedačka 201 ho nemá.
 */
class DecoratedTreeStubViewer extends TreeStubViewer
{
	/** @var array<int, array<string, mixed>> */
	public const DECORATED_ROWS = [
		1   => ['id' => 1, 'parent' => null, 'pos' => 1, 'code' => 'A', 'contact_payment' => 1, 'name' => 'Budova A'],
		10  => ['id' => 10, 'parent' => 1, 'pos' => 1, 'code' => '1', 'contact_payment' => 1, 'name' => null],
		20  => ['id' => 20, 'parent' => 1, 'pos' => 2, 'code' => '2', 'contact_payment' => 1, 'name' => [['text' => '2. NP'], ['text' => 'Archiv', 'class' => 'muted']]],
		101 => ['id' => 101, 'parent' => 10, 'pos' => 1, 'code' => '101', 'contact_payment' => 1, 'name' => ['text' => 'Kancelář', 'class' => 'bold']],
		201 => ['id' => 201, 'parent' => 20, 'pos' => 1, 'code' => '201', 'contact_payment' => 0, 'name' => 'Zasedačka'],
	];

	public function selectTreeRows(?string $search, array $filters): array
	{
		$rows = array_values(self::DECORATED_ROWS);
		if ($search === null || $search === '') {
			return $rows;
		}
		return array_values(array_filter($rows, static fn (array $r): bool => str_contains((string) $r['code'], $search)));
	}

	public function selectTreeRowsByIds(array $ids): array
	{
		return array_values(array_intersect_key(self::DECORATED_ROWS, array_flip($ids)));
	}

	public function renderTreeRow(array $rowData): array
	{
		return [
			'id'    => (int) $rowData['id'],
			'cells' => ['name' => $rowData['name'], 'code' => (string) $rowData['code']],
		];
	}
}

/**
 * Stromová větev ViewerControlleru (#169 D20, D21, D25; docs/viewer-tree.md):
 * meta klíče layouts / defaultLayout / tree, rows s layout=tree (tvar řádku,
 * předci jako kontext, výchozí ikona), guard LAYOUT_NOT_SUPPORTED, strop
 * tooMany a ignorované stránkování. Štítky řádků z modulů ve stromu (#187):
 * spany na konci stromové buňky i u předka v kontextu, jedno volání
 * dekorátoru na odpověď, nad stropem žádné, izolace selhání.
 */
class ViewerControllerTreeTest extends TestCase
{
	use UiExtensionFixtures;

	private const TAG = ['text' => 'Fixture tag', 'class' => 'success'];

	private DataSourceConnection $db;
	private ViewerRegistry $registry;
	private ViewerController $ctrl;

	protected function tearDown(): void
	{
		$this->tearDownUiExtensionFixtures();
	}

	protected function setUp(): void
	{
		$this->setUpUiExtensionFixtures();
		FixtureRowDecorator::$calls = 0;

		$ref = new \ReflectionClass(DataSourceConnection::class);
		$this->db = $ref->newInstanceWithoutConstructor();

		$this->registry = new ViewerRegistry();
		$this->registry->register(new ViewerDefinition(
			id: 'test.tree',
			name: 'Tree',
			table: 'test_tree_rows',
			class: TreeStubViewer::class,
			moduleId: 'test',
			icon: 'table',
		));
		$this->registry->register(new ViewerDefinition(
			id: 'test.listOnly',
			name: 'List only',
			table: 'test_list_rows',
			class: ListOnlyStubViewer::class,
			moduleId: 'test',
			icon: 'table',
		));

		$this->ctrl = new ViewerController();
		TreeStubViewer::$selectRowsCalled = false;
		TreeStubViewer::$lastTreeSelect = null;
		TreeStubViewer::$idRequests = [];
		TreeStubViewer::$maxNodes = null;
	}

	private function auth(): AuthContext
	{
		return new AuthContext(true, 2, 'session', 'shpd_st_x');
	}

	/** @return array<string, mixed> */
	private function rows(string $viewerId, array $query): array
	{
		return $this->rowsResponse($viewerId, $query)->getPayload()['data'];
	}

	private function rowsResponse(string $viewerId, array $query): Response
	{
		return $this->ctrl->rows(
			$viewerId,
			Request::fromArray('GET', '/_ui/viewer/x/rows', $query, '', []),
			$this->auth(),
			$this->registry,
			[],
			$this->db,
		);
	}

	private function getStatus(Response $response): int
	{
		$ref  = new \ReflectionClass($response);
		$prop = $ref->getProperty('status');
		return $prop->getValue($response);
	}

	/**
	 * Strom vieweru nad fixturovou tabulkou s rozšířeními UI z modulů.
	 *
	 * @param array<string, mixed> $query
	 * @return array<string, mixed>
	 */
	private function decoratedTree(?ModuleUiExtensions $extensions, array $query = []): array
	{
		$registry = new ViewerRegistry();
		$registry->register(new ViewerDefinition('test.decorated', 'Decorated', self::UI_TABLE, DecoratedTreeStubViewer::class, 'test.uiHost', 'table'));
		if ($extensions !== null) {
			$registry->setUiExtensions($extensions);
		}

		$response = $this->ctrl->rows(
			'test.decorated',
			Request::fromArray('GET', '/_ui/viewer/x/rows', ['layout' => 'tree'] + $query, '', []),
			$this->auth(),
			$registry,
			$this->uiTables(),
			$this->db,
			null,
			'en',
		);
		$this->assertSame(200, $this->getStatus($response), json_encode($response->getPayload()));
		return $response->getPayload()['data'];
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<int, mixed> id uzlu → stromová buňka `name`
	 */
	private function nameCells(array $data): array
	{
		$out = [];
		foreach ($data['rows'] as $row) {
			$out[$row['id']] = $row['cells']['name'];
		}
		return $out;
	}

	// ── meta ────────────────────────────────────────────────────────────────

	public function testMetaTreeViewerOffersTreeLayoutWithColumnsAndParentColumn(): void
	{
		$data = $this->ctrl->meta('test.tree', $this->auth(), $this->registry, [], $this->db)->getPayload()['data'];

		$this->assertSame(['list', 'tree'], $data['layouts']);
		$this->assertSame('tree', $data['defaultLayout']);
		$this->assertSame(['name', 'code'], array_column($data['tree']['columns'], 'id'));
		$this->assertSame('parent', $data['tree']['parentColumn']);
		$this->assertArrayNotHasKey('maxNodes', $data['tree']);
		$this->assertArrayNotHasKey('grid', $data);
	}

	public function testMetaViewerWithoutTreeHasNoTreeKey(): void
	{
		$data = $this->ctrl->meta('test.listOnly', $this->auth(), $this->registry, [], $this->db)->getPayload()['data'];

		$this->assertSame(['list'], $data['layouts']);
		$this->assertArrayNotHasKey('tree', $data);
	}

	// ── rows ────────────────────────────────────────────────────────────────

	public function testRowsTreeLayoutReturnsWholeTreeDepthFirst(): void
	{
		$data = $this->rows('test.tree', ['layout' => 'tree']);

		$this->assertSame([1, 10, 101, 20, 201], array_column($data['rows'], 'id'));
		$this->assertSame([null, 1, 10, 1, 20], array_column($data['rows'], 'parent'));
		$this->assertSame([0, 1, 2, 1, 2], array_column($data['rows'], 'depth'));
		$this->assertSame([2, 1, 0, 1, 0], array_column($data['rows'], 'childCount'));
		$this->assertSame([true, true, true, true, true], array_column($data['rows'], 'match'));
		$this->assertFalse($data['hasMore']);
		$this->assertArrayNotHasKey('tooMany', $data);
		$this->assertArrayNotHasKey('footer', $data);
		$this->assertFalse(TreeStubViewer::$selectRowsCalled, 'strom nejde přes stránkované selectRows()');
	}

	public function testTreeRowKeepsCellsRowActionAndGetsDefaultIcon(): void
	{
		$rows = $this->rows('test.tree', ['layout' => 'tree'])['rows'];

		$this->assertSame(['name' => 'Budova A', 'code' => 'A'], $rows[0]['cells']);
		$this->assertSame('place-building', $rows[0]['icon'], 'ikona vieweru nepřepisuje ikonu řádku');
		$this->assertSame('addChild', $rows[0]['rowAction']['id']);
		$this->assertSame('table', $rows[1]['icon'], 'řádek bez ikony dostane ikonu vieweru');
		$this->assertArrayNotHasKey('rowAction', $rows[1]);
	}

	public function testSearchKeepsAncestorsAsContext(): void
	{
		$data = $this->rows('test.tree', ['layout' => 'tree', 'search' => '01', 'filter' => ['viewGroup' => 'archive']]);

		$this->assertSame([1, 10, 101, 20, 201], array_column($data['rows'], 'id'));
		$this->assertSame([false, false, true, false, true], array_column($data['rows'], 'match'));
		$this->assertSame(['01', [['id' => 'viewGroup', 'value' => 'archive']]], TreeStubViewer::$lastTreeSelect);
		$this->assertSame([[10, 20], [1]], TreeStubViewer::$idRequests);
	}

	public function testPageAndSortAreIgnoredInTreeLayout(): void
	{
		$data = $this->rows('test.tree', ['layout' => 'tree', 'page' => '3', 'sort' => 'name:desc']);

		$this->assertSame([1, 10, 101, 20, 201], array_column($data['rows'], 'id'));
		$this->assertFalse($data['hasMore']);
	}

	public function testMoreSelectedNodesThanTheCapReturnsTooManyAndNoRows(): void
	{
		TreeStubViewer::$maxNodes = 4;
		$data = $this->rows('test.tree', ['layout' => 'tree']);

		$this->assertSame([], $data['rows']);
		$this->assertFalse($data['hasMore']);
		$this->assertTrue($data['tooMany']);
		$this->assertSame([], TreeStubViewer::$idRequests, 'přes strop se strom neskládá');
	}

	public function testExactlyTheCapStillRendersTheTree(): void
	{
		TreeStubViewer::$maxNodes = 5;
		$data = $this->rows('test.tree', ['layout' => 'tree']);

		$this->assertCount(5, $data['rows']);
		$this->assertArrayNotHasKey('tooMany', $data);
	}

	public function testContextAncestorsDoNotCountTowardsTheCap(): void
	{
		// Hledání vybere 2 místnosti, kontext přidá 3 předky — strop 2 stačí.
		TreeStubViewer::$maxNodes = 2;
		$data = $this->rows('test.tree', ['layout' => 'tree', 'search' => '01']);

		$this->assertCount(5, $data['rows']);
		$this->assertArrayNotHasKey('tooMany', $data);
	}

	public function testListLayoutOfTreeViewerIsUnchanged(): void
	{
		$data = $this->rows('test.tree', []);

		$this->assertSame('Budova A', $data['rows'][0]['t1']);
		$this->assertArrayNotHasKey('depth', $data['rows'][0]);
		$this->assertTrue(TreeStubViewer::$selectRowsCalled);
	}

	public function testRowsTreeLayoutOnViewerWithoutTreeIsRejected(): void
	{
		$response = $this->rowsResponse('test.listOnly', ['layout' => 'tree']);

		$this->assertSame(400, $this->getStatus($response));
		$this->assertSame('LAYOUT_NOT_SUPPORTED', $response->getPayload()['error']['code']);
	}

	// ── štítky řádků z modulů (rowDecorators, #187) ─────────────────────────

	public function testTreeWithoutDecoratorsIsUnchanged(): void
	{
		$plain = $this->decoratedTree(null);

		$this->assertSame('Budova A', $this->nameCells($plain)[1]);
		$this->assertNull($this->nameCells($plain)[10]);
		$this->assertSame($plain, $this->decoratedTree($this->uiExtensionsOf(['test.uiHost'])), 'doplněk není ve zdroji dat zapnutý');
		$this->assertSame(0, FixtureRowDecorator::$calls);
	}

	public function testModuleTagsGoToTheEndOfTheTreeCellInEveryShape(): void
	{
		$data = $this->decoratedTree($this->uiExtensionsOf());
		$name = $this->nameCells($data);

		$this->assertSame([['text' => 'Budova A'], self::TAG], $name[1], 'řetězec se převede na pole');
		$this->assertSame([self::TAG], $name[10], 'prázdná buňka dostane jen štítek modulu');
		$this->assertSame(
			[['text' => '2. NP'], ['text' => 'Archiv', 'class' => 'muted'], self::TAG],
			$name[20],
			'seznam spanů: pořadí původních zůstává, štítek modulu je poslední',
		);
		$this->assertSame([['text' => 'Kancelář', 'class' => 'bold'], self::TAG], $name[101], 'objekt se převede na pole');
		$this->assertSame('Zasedačka', $name[201], 'uzel bez štítku se nemění');

		$this->assertSame(['A', '1', '101', '2', '201'], array_column(array_column($data['rows'], 'cells'), 'code'), 'ostatní buňky zůstávají');
		$this->assertSame([0, 1, 2, 1, 2], array_column($data['rows'], 'depth'));
		$this->assertSame([], $this->uiExtensionFailures());
	}

	public function testDecoratorIsCalledOncePerTreeAndTagsContextAncestorsToo(): void
	{
		// Hledání vybere jen místnosti; budova a obě podlaží jsou kontext
		// dotažený po vrstvách — dekorátor je dostane v témže jediném volání.
		$data = $this->decoratedTree($this->uiExtensionsOf(), ['search' => '01']);
		$name = $this->nameCells($data);

		$this->assertSame([false, false, true, false, true], array_column($data['rows'], 'match'));
		$this->assertSame([['text' => 'Budova A'], self::TAG], $name[1]);
		$this->assertSame([self::TAG], $name[10]);
		$this->assertSame(self::TAG, $name[20][2]);
		$this->assertSame(1, FixtureRowDecorator::$calls);
	}

	public function testTooManyNodesDoNotCallDecorators(): void
	{
		TreeStubViewer::$maxNodes = 4;
		$data = $this->decoratedTree($this->uiExtensionsOf());

		$this->assertTrue($data['tooMany']);
		$this->assertSame([], $data['rows']);
		$this->assertSame(0, FixtureRowDecorator::$calls);
	}

	public function testTreeDecoratorsAreOrderedByOrder(): void
	{
		$name = $this->nameCells($this->decoratedTree($this->rowDecorators([['FixtureRowDecorator'], ['SecondRowDecorator', 100]])));

		$second = ['text' => 'Second tag', 'badge' => 'info'];
		$this->assertSame([['text' => 'Budova A'], $second, self::TAG], $name[1]);
		$this->assertSame([['text' => 'Zasedačka'], $second], $name[201]);
	}

	/** @return array<string, array{string, string}> */
	public static function failingDecorators(): array
	{
		return [
			'výjimka dekorátoru' => ['ThrowingRowDecorator', 'row decorator broke'],
			'span bez textu'     => ['BadSpanRowDecorator', 'decorate()[1][0].text must be a non-empty string'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('failingDecorators')]
	public function testFailingDecoratorIsLoggedAndTheTreeIsRenderedWithoutItsTags(string $class, string $message): void
	{
		$data = $this->decoratedTree($this->rowDecorators([[$class, 100], ['FixtureRowDecorator']]));

		$this->assertSame([1, 10, 101, 20, 201], array_column($data['rows'], 'id'));
		$this->assertSame([['text' => 'Budova A'], self::TAG], $this->nameCells($data)[1], 'ostatní dekorátory běží dál');

		$failures = $this->uiExtensionFailures();
		$this->assertCount(1, $failures);
		$this->assertSame(self::UI_NAMESPACE . $class, $failures[0]['class']);
		$this->assertSame(self::UI_TABLE, $failures[0]['table']);
		$this->assertSame(ModuleUiExtensions::ROW_DECORATORS, $failures[0]['kind']);
		$this->assertStringContainsString($message, $failures[0]['message']);
	}
}
