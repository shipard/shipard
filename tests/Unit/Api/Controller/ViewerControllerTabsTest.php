<?php
declare(strict_types=1);

namespace Shipard\Tests\Unit\Api\Controller;

use PHPUnit\Framework\TestCase;
use Shipard\Api\AuthContext;
use Shipard\Api\Controller\ViewerController;
use Shipard\Api\Request;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Core\Viewer\ViewerDefinition;
use Shipard\Core\Viewer\ViewerRegistry;
use Shipard\Core\Viewer\ViewerTabs;

/**
 * Stub gridu se záložkami nad seznamem: dává počty a otevírá na první
 * neprázdné. Co dostal, zachytává do statických polí (controller instanci
 * vieweru neexponuje).
 */
class CountedTabsStubViewer extends TableViewer
{
	/** @var array<string|int, mixed> id záložky → počet */
	public static array $counts = [];
	/** @var list<array{search: ?string, filters: array}> volání getBottomTabCounts() */
	public static array $countCalls = [];
	/** @var list<array{id: mixed, value: mixed}>|null filtry posledního selectRows() */
	public static ?array $lastFilters = null;

	public function selectRows(?string $search, array $filters, int $pageNumber): array
	{
		self::$lastFilters = $filters;
		return [['id' => 1]];
	}

	public function renderRow(array $rowData): array
	{
		return ['id' => (int) $rowData['id'], 't1' => 'row'];
	}

	public function getGridColumns(): ?array
	{
		return [['id' => 'name', 'label' => 'Name', 'grow' => true]];
	}

	public function renderGridRow(array $rowData): array
	{
		return ['id' => (int) $rowData['id'], 'cells' => ['name' => 'row ' . $rowData['id']]];
	}

	public function gridRecord(int $id): ?array
	{
		return ['id' => $id];
	}

	public function getBottomTabs(): array
	{
		return [
			['id' => 'conflicts', 'label' => 'Conflicts', 'hideEmpty' => true],
			['id' => 'proposed', 'label' => 'Proposed'],
			['id' => 'toChoose', 'label' => 'To choose'],
		];
	}

	public function getBottomTabsPlacement(): string
	{
		return ViewerTabs::PLACEMENT_TOP;
	}

	public function opensOnFirstNonEmptyTab(): bool
	{
		return true;
	}

	public function getBottomTabCounts(?string $search, array $filters): ?array
	{
		self::$countCalls[] = ['search' => $search, 'filters' => $filters];
		return self::$counts;
	}

	/** @var array<string, mixed>|null obsah nad seznamem; `{tab}` v textu nahradí aktivní záložka */
	public static ?array $header = null;
	/** @var list<array<string, mixed>>|null sloupce gridu pro filtry */
	public static ?array $columnsFor = null;

	public function getListHeader(?string $search, array $filters): ?array
	{
		if (self::$header === null) {
			return null;
		}
		$tab = array_column($filters, 'value', 'id')[ViewerTabs::FILTER_ID] ?? '-';
		return json_decode(str_replace('{tab}', (string) $tab, (string) json_encode(self::$header)), true);
	}

	public function getGridColumnsFor(array $filters): ?array
	{
		return self::$columnsFor;
	}
}

/**
 * Stub dosavadního vieweru: záložky pod seznamem, bez počtů. Počítá, kolikrát
 * se na záložky někdo zeptal.
 */
class PlainTabsStubViewer extends TableViewer
{
	public static int $tabsCalls = 0;

	public function selectRows(?string $search, array $filters, int $pageNumber): array
	{
		return [['id' => 1]];
	}

	public function renderRow(array $rowData): array
	{
		return ['id' => (int) $rowData['id'], 't1' => 'row'];
	}

	public function getBottomTabs(): array
	{
		self::$tabsCalls++;
		return [['id' => 3, 'label' => 'Series A'], ['id' => 4, 'label' => 'Series B']];
	}

	public function getDefaultBottomTab(): string|int|null
	{
		return 4;
	}
}

/**
 * Záložky vieweru nad seznamem s počty (#225 D10): umístění a způsob
 * otevření v meta, počty s první stránkou řádků a s řádkem načteným po
 * výběru v buňce, výběr první neprázdné záložky na serveru. Dosavadní
 * viewery se nemění.
 */
class ViewerControllerTabsTest extends TestCase
{
	private DataSourceConnection $db;
	private ViewerRegistry $registry;
	private ViewerController $ctrl;

	protected function setUp(): void
	{
		$this->db = (new \ReflectionClass(DataSourceConnection::class))->newInstanceWithoutConstructor();
		$this->registry = new ViewerRegistry();
		$this->registry->register(new ViewerDefinition(
			id: 'test.counted',
			name: 'Counted',
			table: 'test_counted_rows',
			class: CountedTabsStubViewer::class,
			moduleId: 'test',
			icon: 'table',
		));
		$this->registry->register(new ViewerDefinition(
			id: 'test.plain',
			name: 'Plain',
			table: 'test_plain_rows',
			class: PlainTabsStubViewer::class,
			moduleId: 'test',
			icon: 'table',
		));
		$this->ctrl = new ViewerController();

		CountedTabsStubViewer::$counts = ['conflicts' => 0, 'proposed' => 0, 'toChoose' => 7];
		CountedTabsStubViewer::$countCalls = [];
		CountedTabsStubViewer::$lastFilters = null;
		CountedTabsStubViewer::$header = null;
		CountedTabsStubViewer::$columnsFor = null;
		PlainTabsStubViewer::$tabsCalls = 0;
	}

	private function auth(): AuthContext
	{
		return new AuthContext(true, 2, 'session', 'shpd_st_x');
	}

	/** @param array<string, mixed> $query */
	private function rows(string $viewerId, array $query = []): array
	{
		$response = $this->ctrl->rows(
			$viewerId,
			Request::fromArray('GET', '/_ui/viewer/x/rows', $query, '', []),
			$this->auth(),
			$this->registry,
			[],
			$this->db,
		);
		return $response->getPayload()['data'];
	}

	private function meta(string $viewerId): array
	{
		return $this->ctrl->meta($viewerId, $this->auth(), $this->registry, [], $this->db)->getPayload()['data'];
	}

	/** @return array<string|int, mixed> id filtru → hodnota */
	private static function filterMap(?array $filters): array
	{
		return array_column($filters ?? [], 'value', 'id');
	}

	public function testMetaSaysWhereTabsSitAndHowTheyOpen(): void
	{
		$counted = $this->meta('test.counted')['bottomTabs'];
		$this->assertSame('top', $counted['placement']);
		$this->assertSame('firstNonEmpty', $counted['open']);
		$this->assertTrue($counted['tabs'][0]['hideEmpty']);
		$this->assertSame([], CountedTabsStubViewer::$countCalls, 'počty jdou s řádky, meta je nepočítá');

		$plain = $this->meta('test.plain')['bottomTabs'];
		$this->assertSame('bottom', $plain['placement']);
		$this->assertSame('default', $plain['open']);
		$this->assertSame(4, $plain['default']);
	}

	public function testRequestWithoutTabOpensTheFirstNonEmptyOne(): void
	{
		$data = $this->rows('test.counted', ['search' => 'abc', 'filter' => ['map' => '7']]);

		$this->assertSame('toChoose', $data['bottomTabs']['active']);
		$this->assertSame([
			['id' => 'conflicts', 'count' => 0],
			['id' => 'proposed', 'count' => 0],
			['id' => 'toChoose', 'count' => 7],
		], $data['bottomTabs']['counts']);
		$this->assertSame(
			['map' => '7', 'bottomTab' => 'toChoose'],
			self::filterMap(CountedTabsStubViewer::$lastFilters),
			'řádky jsou z vybrané záložky — jedna odpověď, jedno pravidlo',
		);
		$this->assertSame(
			[['search' => 'abc', 'filters' => [['id' => 'map', 'value' => '7']]]],
			CountedTabsStubViewer::$countCalls,
			'počty jedním voláním pro hledání a filtry bez záložky',
		);
	}

	public function testRequestedTabIsKeptEvenWhenEmpty(): void
	{
		$data = $this->rows('test.counted', ['filter' => ['bottomTab' => 'proposed', 'map' => '7']]);

		$this->assertArrayNotHasKey('active', $data['bottomTabs'], 'záložku určil požadavek');
		$this->assertCount(3, $data['bottomTabs']['counts']);
		$this->assertSame('proposed', self::filterMap(CountedTabsStubViewer::$lastFilters)['bottomTab']);
		$this->assertSame(
			[['id' => 'map', 'value' => '7']],
			CountedTabsStubViewer::$countCalls[0]['filters'],
			'počty nezávisí na aktivní záložce',
		);
	}

	public function testFurtherPagesCarryNoCounts(): void
	{
		$data = $this->rows('test.counted', ['page' => '1', 'filter' => ['bottomTab' => 'toChoose']]);

		$this->assertArrayNotHasKey('bottomTabs', $data);
		$this->assertSame([], CountedTabsStubViewer::$countCalls);
	}

	public function testAllEmptyOpensTheFirstTabShownEmpty(): void
	{
		CountedTabsStubViewer::$counts = ['conflicts' => 0, 'proposed' => 0, 'toChoose' => 0];

		$data = $this->rows('test.counted');

		$this->assertSame('proposed', $data['bottomTabs']['active'], 'Konflikty se prázdné neukazují');
	}

	public function testViewerWithoutCountsIsUntouched(): void
	{
		$data = $this->rows('test.plain', ['filter' => ['bottomTab' => '4']]);
		$this->assertArrayNotHasKey('bottomTabs', $data);

		$data = $this->rows('test.plain');
		$this->assertArrayNotHasKey('bottomTabs', $data, 'bez záložky v požadavku se nic nevybírá');
		$this->assertSame(0, PlainTabsStubViewer::$tabsCalls, 'řádky se na záložky dosavadního vieweru neptají');
	}

	public function testSingleRowCarriesCountsForTheListFilters(): void
	{
		$response = $this->ctrl->row(
			'test.counted',
			5,
			Request::fromArray('GET', '/_ui/viewer/x/rows/5', [
				'layout' => 'grid',
				'search' => 'abc',
				'filter' => ['map' => '7', 'bottomTab' => 'toChoose'],
			], '', []),
			$this->auth(),
			$this->registry,
			[],
			$this->db,
		);
		$data = $response->getPayload()['data'];

		$this->assertSame(5, $data['row']['id']);
		$this->assertSame(['id' => 'toChoose', 'count' => 7], $data['bottomTabs']['counts'][2]);
		$this->assertArrayNotHasKey('active', $data['bottomTabs'], 'řádek zůstává na místě, záložka se nemění');
		$this->assertSame(
			[['search' => 'abc', 'filters' => [['id' => 'map', 'value' => '7']]]],
			CountedTabsStubViewer::$countCalls,
		);
	}

	/**
	 * Obsah nad seznamem (#225 D10): s první stránkou řádků, pro filtry
	 * včetně záložky, kterou vybral server; další stránky ho nenesou.
	 */
	public function testListHeaderComesWithTheFirstPageForTheActiveTab(): void
	{
		$this->assertArrayNotHasKey('header', $this->rows('test.counted'), 'viewer bez obsahu klíč neposílá');

		CountedTabsStubViewer::$header = ['type' => 'composite', 'blocks' => [
			['type' => 'hint', 'text' => 'Tab {tab}'],
			['type' => 'actions', 'items' => [['id' => 'x.approve', 'label' => 'Approve', 'kind' => 'record_action', 'target' => ['table' => 't', 'recordId' => 1]]]],
		]];
		$data = $this->rows('test.counted', ['filter' => ['map' => '7']]);
		$this->assertSame('Tab toChoose', $data['header']['blocks'][0]['text']);
		$this->assertSame('x.approve', $data['header']['blocks'][1]['items'][0]['id']);

		$this->assertArrayNotHasKey('header', $this->rows('test.counted', ['page' => '1', 'filter' => ['bottomTab' => 'toChoose']]));
	}

	/** Řádek načtený po výběru v buňce nese obsah nad seznamem znovu — mění se s počty. */
	public function testSingleRowCarriesTheListHeader(): void
	{
		CountedTabsStubViewer::$header = ['type' => 'hint', 'text' => 'Tab {tab}'];
		$data = $this->ctrl->row(
			'test.counted',
			5,
			Request::fromArray('GET', '/_ui/viewer/x/rows/5', ['layout' => 'grid', 'filter' => ['bottomTab' => 'proposed']], '', []),
			$this->auth(),
			$this->registry,
			[],
			$this->db,
		)->getPayload()['data'];

		$this->assertSame(['type' => 'hint', 'text' => 'Tab proposed'], $data['header']);
	}

	/** Obsah nad seznamem smí nést jen sdílené typy obsahu — jiný je chyba vieweru. */
	public function testListHeaderOutsideSharedContentIsRefused(): void
	{
		CountedTabsStubViewer::$header = ['type' => 'attachment-grid', 'items' => []];

		$this->expectException(\UnexpectedValueException::class);
		$this->expectExceptionMessage("Viewer 'test.counted' list header uses content types that are not shared");
		$this->rows('test.counted');
	}

	/** Sloupce gridu podle filtrů (#225 D10): jen grid, jen první stránka, jen když je viewer dává. */
	public function testGridColumnsForFiltersComeWithTheFirstGridPage(): void
	{
		$this->assertArrayNotHasKey('columns', $this->rows('test.counted', ['layout' => 'grid']));

		CountedTabsStubViewer::$columnsFor = [['id' => 'name', 'label' => 'Old account', 'grow' => true]];
		$this->assertSame('Old account', $this->rows('test.counted', ['layout' => 'grid'])['columns'][0]['label']);
		$this->assertArrayNotHasKey('columns', $this->rows('test.counted'), 'seznam sloupce nemá');
		$this->assertArrayNotHasKey('columns', $this->rows('test.counted', ['layout' => 'grid', 'page' => '1', 'filter' => ['bottomTab' => 'toChoose']]));
	}
}
