<?php
declare(strict_types=1);

namespace Shipard\Tests\Unit\Api\Controller;

use PHPUnit\Framework\TestCase;
use Shipard\Api\AuthContext;
use Shipard\Api\Controller\ViewerController;
use Shipard\Api\Request;
use Shipard\Api\Response;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleUiExtensions;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Core\Viewer\ViewerDefinition;
use Shipard\Core\Viewer\ViewerRegistry;

/**
 * Stub list-only vieweru — grid metody nechává na defaultech TableVieweru.
 */
class ListOnlyStubViewer extends TableViewer
{
	public function selectRows(?string $search, array $filters, int $pageNumber): array
	{
		return [['id' => 1], ['id' => 2]];
	}

	public function renderRow(array $rowData): array
	{
		return ['id' => (int) $rowData['id'], 't1' => 'row ' . $rowData['id']];
	}
}

/**
 * Stub grid vieweru — deklaruje sloupce (amount sortable), grid render
 * i footer. Injektovaný sort zachytává do static $lastSort (controller
 * instanci vieweru neexponuje).
 */
class GridStubViewer extends TableViewer
{
	public static ?array $lastSort = null;

	public function selectRows(?string $search, array $filters, int $pageNumber): array
	{
		self::$lastSort = $this->sort;
		return [['id' => 1, 'amount' => 10], ['id' => 2, 'amount' => 20]];
	}

	public function renderRow(array $rowData): array
	{
		return ['id' => (int) $rowData['id'], 't1' => 'row ' . $rowData['id']];
	}

	public function getGridColumns(): ?array
	{
		return [
			['id' => 'name', 'label' => 'Name', 'grow' => true],
			['id' => 'amount', 'label' => 'Amount', 'width' => 110, 'align' => 'right', 'sortable' => true],
		];
	}

	public function getGridOptions(): array
	{
		return ['showIndex' => false];
	}

	public function getDefaultLayout(): string
	{
		return 'grid';
	}

	public function renderGridRow(array $rowData): array
	{
		return [
			'id'    => (int) $rowData['id'],
			'cells' => ['name' => 'row ' . $rowData['id'], 'amount' => (string) $rowData['amount']],
		];
	}

	public function renderGridFooter(?string $search, array $filters): ?array
	{
		return ['amount' => ['text' => '30', 'class' => 'amount']];
	}
}

/**
 * Stub gridu s výběrem v buňce (#225 D9): řádek 2 má rozbitý výběr,
 * řádek 9 neexistuje.
 */
class ChoiceGridStubViewer extends GridStubViewer
{
	public const string ACTION = 'test.choice.choose';

	public function gridRecord(int $id): ?array
	{
		return $id === 9 ? null : ['id' => $id, 'amount' => 10 * $id];
	}

	public function renderGridRow(array $rowData): array
	{
		$id = (int) $rowData['id'];
		$choice = $id === 2
			? ['choice' => ['field' => 'target']]
			: $this->choiceCell($id, self::ACTION, 'target', ['table' => 'test_targets'], null, null, 'Choose');

		return ['id' => $id, 'cells' => ['name' => 'row ' . $id, 'amount' => $choice ?? 'plain']];
	}
}

/**
 * Stub vieweru s nevalidním defaultLayout — grid nepodporuje, ale hlásí ho.
 */
class BadDefaultLayoutStubViewer extends ListOnlyStubViewer
{
	public function getDefaultLayout(): string
	{
		return 'grid';
	}
}

/**
 * Layout větev ViewerControlleru (docs/viewer-grid.md §3.5): meta klíče
 * layouts/defaultLayout/grid, rows s layout=grid (cells tvar, bez ikon),
 * guard LAYOUT_NOT_SUPPORTED, footer jen na page 0.
 */
class ViewerControllerLayoutTest extends TestCase
{
	private DataSourceConnection $db;
	private ViewerRegistry $registry;
	private ViewerController $ctrl;

	protected function setUp(): void
	{
		$ref = new \ReflectionClass(DataSourceConnection::class);
		$this->db = $ref->newInstanceWithoutConstructor();

		$this->registry = new ViewerRegistry();
		$this->registry->register(new ViewerDefinition(
			id: 'test.listOnly',
			name: 'List only',
			table: 'test_list_rows',
			class: ListOnlyStubViewer::class,
			moduleId: 'test',
			icon: 'table',
		));
		$this->registry->register(new ViewerDefinition(
			id: 'test.grid',
			name: 'Grid',
			table: 'test_grid_rows',
			class: GridStubViewer::class,
			moduleId: 'test',
			icon: 'table',
		));
		$this->registry->register(new ViewerDefinition(
			id: 'test.badDefault',
			name: 'Bad default',
			table: 'test_list_rows',
			class: BadDefaultLayoutStubViewer::class,
			moduleId: 'test',
			icon: null,
		));

		$this->registry->register(new ViewerDefinition(
			id: 'test.choice',
			name: 'Choice',
			table: 'test_choice_rows',
			class: ChoiceGridStubViewer::class,
			moduleId: 'test',
			icon: 'table',
		));
		$this->registry->setUiExtensions(ModuleUiExtensions::fromModules([ModuleDefinition::fromArray([
			'id' => 'test.choice',
			'name' => 'addon',
			'recordActions' => [
				['id' => 'choose', 'table' => 'test_choice_rows', 'class' => 'Shipard\\Module\\Test\\UiExtensions\\FixtureChoiceAction'],
			],
		])]));

		$this->ctrl = new ViewerController();
		GridStubViewer::$lastSort = null;
	}

	private function rowRequest(array $query = ['layout' => 'grid']): Request
	{
		return Request::fromArray('GET', '/_ui/viewer/x/rows/1', $query, '', []);
	}

	// ── jeden řádek gridu a výběr v buňce (#225 D9) ─────────────────────────

	public function testRowGivesOneGridRowWithItsChoice(): void
	{
		$response = $this->ctrl->row('test.choice', 1, $this->rowRequest(), $this->auth(), $this->registry, [], $this->db);

		$this->assertSame(200, $this->getStatus($response));
		$row = $response->getPayload()['data']['row'];
		$this->assertSame(1, $row['id']);
		$this->assertSame('row 1', $row['cells']['name']);
		$this->assertSame([
			'action' => ['id' => ChoiceGridStubViewer::ACTION, 'target' => ['table' => 'test_choice_rows', 'recordId' => 1]],
			'field' => 'target',
			'lookup' => ['table' => 'test_targets'],
			'value' => null,
			'resolved' => null,
			'placeholder' => 'Choose',
		], $row['cells']['amount']['choice']);
	}

	public function testRowsCarryTheChoiceToo(): void
	{
		$response = $this->ctrl->rows('test.grid', $this->rowsRequest(['layout' => 'grid']), $this->auth(), $this->registry, [], $this->db);
		$this->assertSame(200, $this->getStatus($response));

		$this->expectException(\UnexpectedValueException::class);
		$this->expectExceptionMessage("Viewer 'test.choice' grid row cells.amount: choice needs an action with an id");
		$this->ctrl->rows('test.choice', $this->rowsRequest(['layout' => 'grid']), $this->auth(), $this->registry, [], $this->db);
	}

	public function testReadOnlyDataSourceGetsPlainTextInsteadOfTheChoice(): void
	{
		$response = $this->ctrl->row('test.choice', 1, $this->rowRequest(), $this->auth(), $this->registry, [], $this->db, readOnly: true);

		$this->assertSame('plain', $response->getPayload()['data']['row']['cells']['amount']);
	}

	public function testRowOfAMissingRecordIs404(): void
	{
		$response = $this->ctrl->row('test.choice', 9, $this->rowRequest(), $this->auth(), $this->registry, [], $this->db);

		$this->assertSame(404, $this->getStatus($response));
		$this->assertSame('RECORD_NOT_FOUND', $response->getPayload()['error']['code']);
	}

	public function testRowOfAViewerWithoutGridRecordIs404(): void
	{
		$response = $this->ctrl->row('test.grid', 1, $this->rowRequest(), $this->auth(), $this->registry, [], $this->db);

		$this->assertSame(404, $this->getStatus($response));
	}

	public function testRowIsOnlyForTheGridLayout(): void
	{
		foreach ([
			['test.choice', []],
			['test.choice', ['layout' => 'list']],
			['test.listOnly', ['layout' => 'grid']],
		] as [$viewerId, $query]) {
			$response = $this->ctrl->row($viewerId, 1, $this->rowRequest($query), $this->auth(), $this->registry, [], $this->db);
			$this->assertSame(400, $this->getStatus($response));
			$this->assertSame('LAYOUT_NOT_SUPPORTED', $response->getPayload()['error']['code']);
		}

		$unknown = $this->ctrl->row('test.nope', 1, $this->rowRequest(), $this->auth(), $this->registry, [], $this->db);
		$this->assertSame(404, $this->getStatus($unknown));
	}

	public function testRowWithABrokenChoiceIsAnError(): void
	{
		$this->expectException(\UnexpectedValueException::class);
		$this->ctrl->row('test.choice', 2, $this->rowRequest(), $this->auth(), $this->registry, [], $this->db);
	}

	private function auth(): AuthContext
	{
		return new AuthContext(true, 2, 'session', 'shpd_st_x');
	}

	private function rowsRequest(array $query): Request
	{
		return Request::fromArray('GET', '/_ui/viewer/x/rows', $query, '', []);
	}

	private function getStatus(Response $response): int
	{
		$ref  = new \ReflectionClass($response);
		$prop = $ref->getProperty('status');
		return $prop->getValue($response);
	}

	// ── meta ────────────────────────────────────────────────────────────────

	public function testMetaListOnlyViewerHasOnlyListLayoutAndNoGridKey(): void
	{
		$response = $this->ctrl->meta('test.listOnly', $this->auth(), $this->registry, [], $this->db);
		$data     = $response->getPayload()['data'];

		$this->assertSame(['list'], $data['layouts']);
		$this->assertSame('list', $data['defaultLayout']);
		$this->assertArrayNotHasKey('grid', $data);
	}

	public function testMetaGridViewerHasBothLayoutsColumnsAndShowIndex(): void
	{
		$response = $this->ctrl->meta('test.grid', $this->auth(), $this->registry, [], $this->db);
		$data     = $response->getPayload()['data'];

		$this->assertSame(['list', 'grid'], $data['layouts']);
		$this->assertSame('grid', $data['defaultLayout']);
		$this->assertSame(['name', 'amount'], array_column($data['grid']['columns'], 'id'));
		$this->assertFalse($data['grid']['showIndex']);
	}

	public function testMetaInvalidDefaultLayoutFallsBackToList(): void
	{
		$response = $this->ctrl->meta('test.badDefault', $this->auth(), $this->registry, [], $this->db);
		$data     = $response->getPayload()['data'];

		$this->assertSame(['list'], $data['layouts']);
		$this->assertSame('list', $data['defaultLayout']);
	}

	// ── rows ────────────────────────────────────────────────────────────────

	public function testRowsGridLayoutReturnsCellsShapeWithoutIconAndFooter(): void
	{
		$response = $this->ctrl->rows('test.grid', $this->rowsRequest(['layout' => 'grid']), $this->auth(), $this->registry, [], $this->db);
		$data     = $response->getPayload()['data'];

		$this->assertSame(200, $this->getStatus($response));
		$this->assertCount(2, $data['rows']);
		$this->assertSame(['name' => 'row 1', 'amount' => '10'], $data['rows'][0]['cells']);
		$this->assertArrayNotHasKey('icon', $data['rows'][0], 'grid řádky default ikonu nedostávají');
		$this->assertSame(['text' => '30', 'class' => 'amount'], $data['footer']['amount']);
	}

	public function testRowsGridFooterOnlyOnPageZero(): void
	{
		$response = $this->ctrl->rows('test.grid', $this->rowsRequest(['layout' => 'grid', 'page' => '1']), $this->auth(), $this->registry, [], $this->db);
		$data     = $response->getPayload()['data'];

		$this->assertArrayNotHasKey('footer', $data);
	}

	public function testRowsWithoutLayoutParamKeepsListShapeAndDefaultIcon(): void
	{
		$response = $this->ctrl->rows('test.grid', $this->rowsRequest([]), $this->auth(), $this->registry, [], $this->db);
		$data     = $response->getPayload()['data'];

		$this->assertSame('row 1', $data['rows'][0]['t1']);
		$this->assertSame('table', $data['rows'][0]['icon']);
		$this->assertArrayNotHasKey('footer', $data);
	}

	// ── sort ────────────────────────────────────────────────────────────────

	public function testValidSortIsInjectedBeforeSelectRows(): void
	{
		$this->ctrl->rows('test.grid', $this->rowsRequest(['layout' => 'grid', 'sort' => 'amount:desc']), $this->auth(), $this->registry, [], $this->db);

		$this->assertSame(['column' => 'amount', 'dir' => 'desc'], GridStubViewer::$lastSort);
	}

	public function testInvalidSortValuesAreSilentlyIgnored(): void
	{
		// Neexistující sloupec, nevalidní směr, non-sortable sloupec, chybějící
		// směr — všechno padá na výchozí řazení, žádná chyba (D9).
		foreach (['foo:asc', 'amount:sideways', 'name:asc', 'amount'] as $sort) {
			GridStubViewer::$lastSort = null;
			$response = $this->ctrl->rows('test.grid', $this->rowsRequest(['layout' => 'grid', 'sort' => $sort]), $this->auth(), $this->registry, [], $this->db);

			$this->assertSame(200, $this->getStatus($response), "sort={$sort}");
			$this->assertNull(GridStubViewer::$lastSort, "sort={$sort} se nesmí injektovat");
		}
	}

	public function testSortIsIgnoredForListLayout(): void
	{
		$this->ctrl->rows('test.grid', $this->rowsRequest(['sort' => 'amount:desc']), $this->auth(), $this->registry, [], $this->db);

		$this->assertNull(GridStubViewer::$lastSort);
	}

	public function testRowsGridLayoutOnListOnlyViewerIsRejected(): void
	{
		$response = $this->ctrl->rows('test.listOnly', $this->rowsRequest(['layout' => 'grid']), $this->auth(), $this->registry, [], $this->db);

		$this->assertSame(400, $this->getStatus($response));
		$this->assertSame('LAYOUT_NOT_SUPPORTED', $response->getPayload()['error']['code']);
	}
}
