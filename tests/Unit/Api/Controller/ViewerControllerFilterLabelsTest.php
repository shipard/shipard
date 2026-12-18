<?php
declare(strict_types=1);

namespace Shipard\Tests\Unit\Api\Controller;

use PHPUnit\Framework\TestCase;
use Shipard\Api\AuthContext;
use Shipard\Api\Controller\ViewerController;
use Shipard\Api\Request;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Core\Viewer\ViewerDefinition;
use Shipard\Core\Viewer\ViewerRegistry;

/**
 * Stub vieweru s filtry: select s volbami (popisek dává základ), skrytý
 * filtr bez voleb (popisek dává viewer) a text (bez popisku).
 */
class FilterLabelsStubViewer extends TableViewer
{
	/** @var array<string, string>|null co dostala filterValueLabels() */
	public static ?array $lastActive = null;

	public function selectRows(?string $search, array $filters, int $pageNumber): array
	{
		return [['id' => 1]];
	}

	public function renderRow(array $rowData): array
	{
		return ['id' => (int) $rowData['id'], 't1' => 'row'];
	}

	public function getFilters(): array
	{
		return [
			['id' => 'kind', 'keyword' => 'kind', 'label' => 'Kind', 'type' => 'select', 'placement' => 'bar', 'options' => [
				['value' => 7, 'label' => 'Seven'],
				['value' => 8, 'label' => 'Eight'],
			]],
			['id' => 'asset', 'label' => 'Asset', 'type' => 'text', 'placement' => 'hidden'],
			['id' => 'note', 'keyword' => 'note', 'label' => 'Note', 'type' => 'text'],
		];
	}

	public function filterValueLabels(array $active): array
	{
		self::$lastActive = $active;
		$labels = parent::filterValueLabels($active);
		if (($active['asset'] ?? '') === '#68') {
			$labels['asset'] = 'MA0007 — Lathe';
		}
		// Popisek filtru, který aktivní není, a prázdný popisek controller zahodí.
		$labels['ghost'] = 'Ghost';
		$labels['note'] = '';
		return $labels;
	}
}

/**
 * `filterLabels` v odpovědi `rows` (#213 U6): popisky hodnot aktivních
 * filtrů pro tlačítka lišty — jen s první stránkou, jen neprázdné.
 */
class ViewerControllerFilterLabelsTest extends TestCase
{
	private DataSourceConnection $db;
	private ViewerRegistry $registry;
	private ViewerController $ctrl;

	protected function setUp(): void
	{
		$this->db = (new \ReflectionClass(DataSourceConnection::class))->newInstanceWithoutConstructor();
		$this->registry = new ViewerRegistry();
		$this->registry->register(new ViewerDefinition(
			id: 'test.filters',
			name: 'Filters',
			table: 'test_filter_rows',
			class: FilterLabelsStubViewer::class,
			moduleId: 'test',
			icon: 'table',
		));
		$this->ctrl = new ViewerController();
		FilterLabelsStubViewer::$lastActive = null;
	}

	/** @param array<string, mixed> $query */
	private function rows(array $query): array
	{
		$response = $this->ctrl->rows(
			'test.filters',
			Request::fromArray('GET', '/_ui/viewer/x/rows', $query, '', []),
			new AuthContext(true, 2, 'session', 'shpd_st_x'),
			$this->registry,
			[],
			$this->db,
		);
		return $response->getPayload()['data'];
	}

	public function testLabelsOfActiveFiltersComeWithTheFirstPage(): void
	{
		$data = $this->rows(['filter' => ['kind' => '8', 'asset' => '#68', 'note' => 'abc']]);

		$this->assertSame(
			['kind' => 'Eight', 'asset' => 'MA0007 — Lathe'],
			$data['filterLabels'],
			'select z voleb definice, skrytý filtr od vieweru; text popisek nemá',
		);
	}

	public function testViewerGetsOnlyNonEmptyFiltersWithoutListState(): void
	{
		$this->rows(['filter' => ['viewGroup' => 'active', 'bottomTab' => 'x', 'kind' => '7', 'note' => '', 'asset' => ['a']]]);

		$this->assertSame(['kind' => '7'], FilterLabelsStubViewer::$lastActive);
	}

	public function testNoActiveFilterMeansNoKeyAndNoCall(): void
	{
		$data = $this->rows(['filter' => ['viewGroup' => 'active']]);

		$this->assertArrayNotHasKey('filterLabels', $data);
		$this->assertNull(FilterLabelsStubViewer::$lastActive);
	}

	public function testUnknownValueHasNoLabel(): void
	{
		$data = $this->rows(['filter' => ['kind' => '99']]);

		$this->assertArrayNotHasKey('filterLabels', $data, 'frontend ukáže syrovou hodnotu');
	}

	public function testFurtherPagesCarryNoLabels(): void
	{
		$data = $this->rows(['page' => '1', 'filter' => ['kind' => '8']]);

		$this->assertArrayNotHasKey('filterLabels', $data);
		$this->assertNull(FilterLabelsStubViewer::$lastActive);
	}

	/**
	 * `meta` rozbalí klíč filtru na klíčová slova pole hledání (#214 U1):
	 * slovo jazyka z katalogu modulu vieweru, jinak ze sdíleného katalogu,
	 * a anglický klíč jako alias. Skrytý filtr klíč nemá.
	 */
	public function testMetaCarriesFilterKeywords(): void
	{
		$config = $this->createMock(ConfigRuntime::class);
		$config->method('cfgItem')->willReturnCallback(static fn(string $id): mixed => match ($id) {
			'test.filterKeywords' => ['note' => ['name' => 'poznamka']],
			'core.system.filterKeywords' => ['kind' => ['name' => 'druh'], 'note' => ['name' => 'text']],
			default => null,
		});

		$response = $this->ctrl->meta(
			'test.filters',
			new AuthContext(true, 2, 'session', 'shpd_st_x'),
			$this->registry,
			[],
			$this->db,
			$config,
			'cs',
		);
		$filters = array_column($response->getPayload()['data']['filters'], null, 'id');

		$this->assertSame(['druh', 'kind'], $filters['kind']['keywords']);
		$this->assertSame(['poznamka', 'note'], $filters['note']['keywords'], 'katalog modulu má přednost');
		$this->assertArrayNotHasKey('keywords', $filters['asset'], 'skrytý filtr');
		foreach ($filters as $filter) {
			$this->assertArrayNotHasKey('keyword', $filter);
		}
	}

	public function testMetaWithoutCompiledCatalogKeepsEnglishKeywords(): void
	{
		$response = $this->ctrl->meta(
			'test.filters',
			new AuthContext(true, 2, 'session', 'shpd_st_x'),
			$this->registry,
			[],
			$this->db,
		);
		$filters = array_column($response->getPayload()['data']['filters'], null, 'id');

		$this->assertSame(['kind'], $filters['kind']['keywords']);
	}
}
