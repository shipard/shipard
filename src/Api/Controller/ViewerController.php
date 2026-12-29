<?php
declare(strict_types=1);

namespace Shipard\Api\Controller;

use Shipard\Api\AuthContext;
use Shipard\Api\Request;
use Shipard\Api\Response;
use Shipard\Api\TableAccessGuard;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\DocumentLockRegistry;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Form\SubtableCellFormatter;
use Shipard\Core\Mail\AddressList;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Module\ModuleUiExtensions;
use Shipard\Core\Prints\PrintDefinition;
use Shipard\Core\Prints\PrintLanguageResolver;
use Shipard\Core\Prints\PrintRegistry;
use Shipard\Core\Viewer\RowDecorations;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Core\Viewer\TreeRowsBuilder;
use Shipard\Core\Viewer\ViewerFilter;
use Shipard\Core\Viewer\ViewerRegistry;
use Shipard\Core\Viewer\ViewerTabs;
use Shipard\Module\Core\Mail\Sent\SentMessageStore;
use Shipard\Module\Core\Mail\Sent\SentMessageTransportInfo;
use Shipard\Core\Viewer\ChoiceCell;
use Shipard\Core\Viewer\Detail\DetailContent;

class ViewerController
{
	public function meta(string $viewerId, AuthContext $auth, ViewerRegistry $registry, array $tables, DataSourceConnection $db, ?ConfigRuntime $config = null, ?string $language = null): Response
	{
		$def = $registry->get($viewerId);
		if ($def === null) {
			return Response::error('VIEWER_NOT_FOUND', "Viewer '{$viewerId}' not found", 404);
		}

		if ($def->table !== null) {
			$guardErr = TableAccessGuard::guardTable($def->table, $auth, $tables[$def->table] ?? null);
			if ($guardErr !== null) {
				return $guardErr;
			}
		}

		$viewer = $registry->createViewer($viewerId, $db, $config, $language);
		if ($viewer === null) {
			return Response::error('VIEWER_CLASS_NOT_FOUND', "Viewer class for '{$viewerId}' not found", 500);
		}

		// Layouty jsou odvozené: list vždy, grid když viewer deklaruje sloupce,
		// tree když deklaruje strom (docs/viewer-tree.md). defaultLayout se
		// validuje proti layouts — nepodporovaná hodnota (např. 'grid' na
		// list-only vieweru) padá na 'list'.
		$gridColumns = $viewer->getGridColumns();
		$treeOptions = $viewer->getTreeOptions();
		$layouts     = ['list'];
		if ($gridColumns !== null) {
			$layouts[] = 'grid';
		}
		if ($treeOptions !== null) {
			$layouts[] = 'tree';
		}
		$defaultLayout = $viewer->getDefaultLayout();
		if (!in_array($defaultLayout, $layouts, true)) {
			$defaultLayout = 'list';
		}

		$meta = [
			'id'                 => $def->id,
			'name'               => $def->name,
			'table'              => $def->table,
			// Klíče filtrů pro pole hledání (#214 U1): `keyword` → `keywords`
			// z katalogu modulu vieweru, pak ze sdíleného.
			'filters'            => ViewerFilter::withKeywords(
				$viewer->getFilters(),
				$config?->cfgItem(ViewerFilter::moduleKeywordsCatalog($def->moduleId)),
				$config?->cfgItem(ViewerFilter::KEYWORDS_CATALOG),
			),
			'toolbar'            => $viewer->getToolbarActions(null),
			'viewGroups'         => $viewer->getViewGroups(),
			'defaultViewGroup'   => $viewer->getDefaultViewGroup(),
			'bottomTabs'         => [
				'tabs'      => $viewer->getBottomTabs(),
				'default'   => $viewer->getDefaultBottomTab(),
				// Umístění lišty a způsob otevření (#225 D10); počty jdou
				// s řádky, ne s meta.
				'placement' => ViewerTabs::placement($viewer->getBottomTabsPlacement()),
				'open'      => $viewer->opensOnFirstNonEmptyTab() ? ViewerTabs::OPEN_FIRST_NON_EMPTY : ViewerTabs::OPEN_DEFAULT,
			],
			'newRecordDefaults'  => $viewer->getNewRecordDefaults(),
			'layouts'            => $layouts,
			'defaultLayout'      => $defaultLayout,
		];

		if ($gridColumns !== null) {
			$meta['grid'] = [
				'columns'   => $gridColumns,
				'showIndex' => (bool) ($viewer->getGridOptions()['showIndex'] ?? true),
			];
		}

		if ($treeOptions !== null) {
			$meta['tree'] = [
				'columns'      => $treeOptions['columns'] ?? [],
				'parentColumn' => (string) ($treeOptions['parentColumn'] ?? ''),
			];
		}

		return Response::success($meta);
	}

	public function rows(string $viewerId, Request $request, AuthContext $auth, ViewerRegistry $registry, array $tables, DataSourceConnection $db, ?ConfigRuntime $config = null, ?string $language = null, bool $readOnly = false): Response
	{
		$def = $registry->get($viewerId);
		if ($def === null) {
			return Response::error('VIEWER_NOT_FOUND', "Viewer '{$viewerId}' not found", 404);
		}

		if ($def->table !== null) {
			$guardErr = TableAccessGuard::guardTable($def->table, $auth, $tables[$def->table] ?? null);
			if ($guardErr !== null) {
				return $guardErr;
			}
		}

		$viewer = $registry->createViewer($viewerId, $db, $config, $language);
		if ($viewer === null) {
			return Response::error('VIEWER_CLASS_NOT_FOUND', "Viewer class for '{$viewerId}' not found", 500);
		}

		self::tellViewerWhoAsks($viewer, $auth, $readOnly);

		$params = $request->getQueryParams();
		$search = isset($params['search']) && is_string($params['search']) ? $params['search'] : null;
		$page   = max(0, (int) ($params['page'] ?? 0));
		$layout = isset($params['layout']) && is_string($params['layout']) ? $params['layout'] : 'list';

		// Guard — meta-driven frontend layout=grid na list-only viewer nikdy
		// nepošle, ručně sestavený request dostane jasnou chybu.
		if ($layout === 'grid' && $viewer->getGridColumns() === null) {
			return Response::error('LAYOUT_NOT_SUPPORTED', "Viewer '{$viewerId}' does not support the grid layout", 400);
		}
		$treeOptions = $layout === 'tree' ? $viewer->getTreeOptions() : null;
		if ($layout === 'tree' && $treeOptions === null) {
			return Response::error('LAYOUT_NOT_SUPPORTED', "Viewer '{$viewerId}' does not support the tree layout", 400);
		}

		// Sort (jen grid layout): `sort=<colId>:<asc|desc>`, colId musí být
		// sortable sloupec gridu. Nevalidní hodnota se tiše ignoruje — padá
		// na výchozí řazení vieweru, žádná chyba (D9).
		if ($layout === 'grid') {
			$sortParam = $params['sort'] ?? null;
			if (is_string($sortParam) && $sortParam !== '') {
				[$sortCol, $sortDir] = array_pad(explode(':', $sortParam, 2), 2, '');
				$sortable = array_column(
					array_filter($viewer->getGridColumns(), static fn (array $c): bool => ($c['sortable'] ?? false) === true),
					'id',
				);
				if (in_array($sortDir, ['asc', 'desc'], true) && in_array($sortCol, $sortable, true)) {
					$viewer->setSort(['column' => $sortCol, 'dir' => $sortDir]);
				}
			}
		}

		$filters = self::filtersOf($params);

		// Záložky s počty (#225 D10): počty jen s první stránkou; požadavek
		// bez záložky u vieweru, který otevírá na první neprázdné, ji tady
		// dostane — řádky i počty jsou pak z jedné odpovědi.
		[$filters, $tabState] = self::tabState($viewer, $search, $filters, $page === 0 || $layout === 'tree');

		// Štítky řádku z modulů (rowDecorators, #172 D18, #187): kontext
		// poskytovatelů pro seznam i strom; viewer bez tabulky štítky nemá.
		$decorators = $def->table !== null
			? new ModuleExtensionContext(
				$def->table, $db, $config, $registry->getDsConfig(), $language ?? 'en', $tables[$def->table] ?? null,
			)
			: null;

		// Popisky hodnot aktivních filtrů pro tlačítka lišty (#213 U6) — jen
		// s první stránkou, další stránky filtry nemění.
		$filterLabels = $page === 0 || $treeOptions !== null ? self::filterLabels($viewer, $filters) : [];

		// Strom jde vlastní cestou: celý v jedné odpovědi, bez stránkování
		// a řazení (parametry `page` a `sort` se nečtou).
		if ($treeOptions !== null) {
			$tree = self::treeRows(
				$viewer, $treeOptions, $search, $filters, $def->icon, $registry->uiExtensions(), $decorators,
			);
			if ($filterLabels !== []) {
				$tree['filterLabels'] = $filterLabels;
			}
			if ($tabState !== null) {
				$tree['bottomTabs'] = $tabState;
			}
			return Response::success($tree);
		}

		$rawRows  = $viewer->selectRows($search, $filters, $page);
		$pageSize = $viewer->getPageSize();
		$hasMore  = count($rawRows) > $pageSize;

		if ($hasMore) {
			$rawRows = array_slice($rawRows, 0, $pageSize);
		}

		$rows = [];
		if ($layout === 'grid') {
			// Grid řádky ikonu nemají — default icon se nedoplňuje.
			foreach ($rawRows as $row) {
				$rows[] = self::checkedGridRow($viewerId, $viewer->renderGridRow($row));
			}
		} else {
			$defaultIcon = $def->icon;
			foreach ($rawRows as $row) {
				$rendered = $viewer->renderRow($row);
				if (!isset($rendered['icon']) && $defaultIcon !== null) {
					$rendered['icon'] = $defaultIcon;
				}
				$rows[] = $rendered;
			}

			// Jedno volání dekorátoru na stránku, spany na konec `t2`.
			// Grid štítky nemá; strom je dostává do stromové buňky
			// (treeRows()).
			if ($decorators !== null) {
				$rows = RowDecorations::apply($registry->uiExtensions(), $decorators, $rawRows, $rows);
			}
		}

		$result = [
			'rows'    => $rows,
			'hasMore' => $hasMore,
		];

		if ($filterLabels !== []) {
			$result['filterLabels'] = $filterLabels;
		}

		if ($tabState !== null) {
			$result['bottomTabs'] = $tabState;
		}

		// Součtový footer jen na první stránce — frontend si ho drží
		// z page 0, další stránky klíč neposílají (D7).
		if ($layout === 'grid' && $page === 0) {
			$footer = $viewer->renderGridFooter($search, $filters);
			if ($footer !== null) {
				$result['footer'] = $footer;
			}
			// Sloupce podle filtrů (#225 D10) — jen když je viewer dává.
			$columns = $viewer->getGridColumnsFor($filters);
			if ($columns !== null) {
				$result['columns'] = $columns;
			}
		}

		// Obsah nad seznamem (#225 D10) — s první stránkou, pro filtry
		// včetně záložky, kterou vybral server.
		if ($page === 0) {
			$header = self::listHeader($viewerId, $viewer, $search, $filters);
			if ($header !== null) {
				$result['header'] = $header;
			}
		}

		return Response::success($result);
	}

	/**
	 * `GET /_ui/viewer/{id}/rows/{recordId}?layout=grid` — jeden řádek gridu
	 * (#225 D9): po výběru v buňce se řádek překreslí na místě. Vrací ho
	 * bez ohledu na filtry a hledání seznamu; viewer ho dává metodou
	 * `gridRecord()`, bez ní je odpověď 404. Odpověď `{row}`.
	 *
	 * Hledání a filtry seznamu (`search`, `filter[…]`) se čtou jen kvůli
	 * počtům záložek (#225 D10): řádek zůstává na místě, počty se změní —
	 * `{row, bottomTabs: {counts}}` u vieweru, který počty dává.
	 */
	public function row(string $viewerId, int $recordId, Request $request, AuthContext $auth, ViewerRegistry $registry, array $tables, DataSourceConnection $db, ?ConfigRuntime $config = null, ?string $language = null, bool $readOnly = false): Response
	{
		$def = $registry->get($viewerId);
		if ($def === null) {
			return Response::error('VIEWER_NOT_FOUND', "Viewer '{$viewerId}' not found", 404);
		}

		if ($def->table !== null) {
			$guardErr = TableAccessGuard::guardTable($def->table, $auth, $tables[$def->table] ?? null);
			if ($guardErr !== null) {
				return $guardErr;
			}
		}

		$viewer = $registry->createViewer($viewerId, $db, $config, $language);
		if ($viewer === null) {
			return Response::error('VIEWER_CLASS_NOT_FOUND', "Viewer class for '{$viewerId}' not found", 500);
		}

		$layout = $request->getQueryParams()['layout'] ?? null;
		if ($layout !== 'grid' || $viewer->getGridColumns() === null) {
			return Response::error('LAYOUT_NOT_SUPPORTED', "Viewer '{$viewerId}' gives single rows only for the grid layout", 400);
		}

		self::tellViewerWhoAsks($viewer, $auth, $readOnly);

		$record = $viewer->gridRecord($recordId);
		if ($record === null) {
			return Response::error('RECORD_NOT_FOUND', "Record {$recordId} not found", 404);
		}

		$result = ['row' => self::checkedGridRow($viewerId, $viewer->renderGridRow($record))];

		$params = $request->getQueryParams();
		$search = isset($params['search']) && is_string($params['search']) ? $params['search'] : null;
		$filters = self::filtersOf($params);
		$counts = self::tabCounts($viewer, $search, $filters);
		if ($counts !== null) {
			$result['bottomTabs'] = ['counts' => $counts['list']];
		}
		// Obsah nad seznamem se po výběru mění s počty (#225 D11).
		$header = self::listHeader($viewerId, $viewer, $search, $filters);
		if ($header !== null) {
			$result['header'] = $header;
		}

		return Response::success($result);
	}

	/**
	 * Obsah nad seznamem po kontrole kontraktu (#225 D10): jen sdílené typy
	 * obsahu v platném tvaru — porušení je chyba vieweru, ne tiše rozbitý
	 * blok.
	 *
	 * @param list<array{id: mixed, value: mixed}> $filters
	 * @return array<string, mixed>|null
	 */
	private static function listHeader(string $viewerId, TableViewer $viewer, ?string $search, array $filters): ?array
	{
		$header = $viewer->getListHeader($search, $filters);
		if ($header === null) {
			return null;
		}
		$unshared = DetailContent::unsharedTypes($header);
		if ($unshared !== []) {
			throw new \UnexpectedValueException("Viewer '{$viewerId}' list header uses content types that are not shared: " . implode(', ', $unshared));
		}
		$problems = DetailContent::blockProblems($header);
		if ($problems !== []) {
			throw new \UnexpectedValueException("Viewer '{$viewerId}' list header: " . $problems[0]);
		}
		return $header;
	}

	/**
	 * Filtry požadavku `filter[<id>]=<hodnota>` jako seznam pro viewer.
	 *
	 * @param array<string, mixed> $params
	 * @return list<array{id: int|string, value: mixed}>
	 */
	private static function filtersOf(array $params): array
	{
		$filters = [];
		if (isset($params['filter']) && is_array($params['filter'])) {
			foreach ($params['filter'] as $filterId => $value) {
				$filters[] = ['id' => $filterId, 'value' => $value];
			}
		}
		return $filters;
	}

	/**
	 * Počty záložek pro hledání a filtry (#225 D10): `raw` id → počet, jak
	 * je dal viewer, a `list` pro odpověď. `null` = viewer počty nedává;
	 * záložky se pak vůbec nečtou (dosavadní viewery beze změny).
	 *
	 * @param list<array{id: mixed, value: mixed}> $filters
	 * @return array{tabs: list<array<string, mixed>>, raw: array<string|int, mixed>, list: list<array{id: string|int, count: int}>}|null
	 */
	private static function tabCounts(TableViewer $viewer, ?string $search, array $filters): ?array
	{
		$raw = $viewer->getBottomTabCounts($search, ViewerTabs::withoutTab($filters));
		if ($raw === null) {
			return null;
		}
		$tabs = $viewer->getBottomTabs();
		return ['tabs' => $tabs, 'raw' => $raw, 'list' => ViewerTabs::counts($tabs, $raw)];
	}

	/**
	 * Stav záložek pro odpověď `rows` (#225 D10) a filtry, se kterými se
	 * řádky vyberou. Požadavek bez záložky u vieweru, který otevírá na
	 * první neprázdné, záložku dostane tady (`active` v odpovědi); počty
	 * jdou jen s první stránkou. `null` = odpověď o záložkách nic neříká.
	 *
	 * @param list<array{id: mixed, value: mixed}> $filters
	 * @return array{0: list<array{id: mixed, value: mixed}>, 1: array{counts: list<array{id: string|int, count: int}>, active?: string|int}|null}
	 */
	private static function tabState(TableViewer $viewer, ?string $search, array $filters, bool $firstPage): array
	{
		$pick = !ViewerTabs::requested($filters) && $viewer->opensOnFirstNonEmptyTab();
		if (!$firstPage && !$pick) {
			return [$filters, null];
		}

		$counts = self::tabCounts($viewer, $search, $filters);
		if ($counts === null) {
			return [$filters, null];
		}

		$state = ['counts' => $counts['list']];
		if ($pick) {
			$active = ViewerTabs::firstNonEmpty($counts['tabs'], $counts['raw']);
			if ($active !== null) {
				$filters = ViewerTabs::withTab($filters, $active);
				$state['active'] = $active;
			}
		}

		return [$filters, $state];
	}

	/**
	 * Řádky kreslí viewer pro konkrétního uživatele (#225 D9): výběr
	 * v buňce se nabízí jen tomu, kdo smí akci spustit, a ne ve zdroji dat
	 * jen ke čtení.
	 */
	private static function tellViewerWhoAsks(TableViewer $viewer, AuthContext $auth, bool $readOnly): void
	{
		$viewer->setReadOnly($readOnly);
		if ($auth->isAuthenticated) {
			$viewer->setRecordActionUser($auth->userId, $auth->isAdmin);
		}
	}

	/**
	 * Řádek gridu po kontrole výběrů v buňkách: výběr bez akce, pole nebo
	 * lookupu je chyba vieweru, ne tiše rozbitá buňka.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function checkedGridRow(string $viewerId, array $row): array
	{
		$cells = is_array($row['cells'] ?? null) ? $row['cells'] : [];
		$problems = ChoiceCell::problemsIn($cells, "Viewer '{$viewerId}' grid row cells");
		if ($problems !== []) {
			throw new \UnexpectedValueException($problems[0]);
		}
		return $row;
	}

	/**
	 * Popisky hodnot aktivních filtrů (`TableViewer::filterValueLabels()`):
	 * jen neprázdné skalární hodnoty, bez stavu seznamu (`viewGroup`,
	 * `bottomTab`).
	 *
	 * @param list<array{id: mixed, value: mixed}> $filters
	 * @return array<string, string>
	 */
	private static function filterLabels(TableViewer $viewer, array $filters): array
	{
		$active = [];
		foreach ($filters as $filter) {
			$id = $filter['id'];
			$value = $filter['value'];
			if (!is_string($id) || in_array($id, ViewerFilter::RESERVED_IDS, true)) {
				continue;
			}
			if (!is_scalar($value) || (string) $value === '') {
				continue;
			}
			$active[$id] = (string) $value;
		}
		if ($active === []) {
			return [];
		}

		$labels = [];
		foreach ($viewer->filterValueLabels($active) as $id => $label) {
			if (isset($active[$id]) && is_string($label) && $label !== '') {
				$labels[$id] = $label;
			}
		}
		return $labels;
	}

	/**
	 * Řádky stromového layoutu (#169 D20, D21, D25; docs/viewer-tree.md):
	 * vybrané uzly + jejich předci jako kontext, v pořadí průchodu do
	 * hloubky. Víc vybraných uzlů než strop → `tooMany` a žádné řádky —
	 * strom se nikdy neořezává napůl.
	 *
	 * Štítky řádku z modulů (rowDecorators, #187): po vykreslení uzlů jedno
	 * volání dekorátoru pro celý strom — dostane řádky všech uzlů včetně
	 * předků v kontextu — a spany jdou na konec stromové buňky (první
	 * sloupec stromu). Nad stropem (`tooMany`) se dekorátory nevolají.
	 *
	 * @param array<string, mixed> $options getTreeOptions()
	 * @param list<array{id: string, value: mixed}> $filters
	 * @param ?ModuleExtensionContext $decorators kontext dekorátorů, null = viewer bez tabulky
	 * @return array<string, mixed>
	 */
	private static function treeRows(
		TableViewer $viewer,
		array $options,
		?string $search,
		array $filters,
		?string $defaultIcon,
		ModuleUiExtensions $extensions,
		?ModuleExtensionContext $decorators,
	): array {
		$maxNodes = (int) ($options['maxNodes'] ?? TableViewer::TREE_MAX_NODES);
		$selected = $viewer->selectTreeRows($search, $filters);

		if (count($selected) > $maxNodes) {
			return ['rows' => [], 'hasMore' => false, 'tooMany' => true];
		}

		$nodes = TreeRowsBuilder::build(
			$selected,
			static fn (array $ids): array => $viewer->selectTreeRowsByIds($ids),
			(string) ($options['parentColumn'] ?? ''),
			static fn (array $a, array $b): int => $viewer->compareTreeRows($a, $b),
		);

		$rows = [];
		foreach ($nodes as $node) {
			$rendered = $viewer->renderTreeRow($node['row']);
			if (!isset($rendered['icon']) && $defaultIcon !== null) {
				$rendered['icon'] = $defaultIcon;
			}
			$rendered['parent']     = $node['parent'];
			$rendered['depth']      = $node['depth'];
			$rendered['childCount'] = $node['childCount'];
			$rendered['match']      = $node['match'];
			$rows[] = $rendered;
		}

		$treeCell = $options['columns'][0]['id'] ?? null;
		if ($decorators !== null && is_string($treeCell) && $treeCell !== '') {
			$rows = RowDecorations::applyToTreeCell(
				$extensions,
				$decorators,
				array_column($nodes, 'row'),
				$rows,
				$treeCell,
			);
		}

		return ['rows' => $rows, 'hasMore' => false];
	}

	public function detail(
		string $viewerId,
		int $recordId,
		AuthContext $auth,
		ViewerRegistry $registry,
		array $tables,
		DataSourceConnection $db,
		?ConfigRuntime $config = null,
		?string $language = null,
		?DocumentRegistry $documents = null,
		?DataSourceConfig $dsConfig = null,
		?PrintRegistry $prints = null,
		?ServerConfig $serverConfig = null,
	): Response {
		$def = $registry->get($viewerId);
		if ($def === null) {
			return Response::error('VIEWER_NOT_FOUND', "Viewer '{$viewerId}' not found", 404);
		}

		if ($def->table !== null) {
			$guardErr = TableAccessGuard::guardTable($def->table, $auth, $tables[$def->table] ?? null);
			if ($guardErr !== null) {
				return $guardErr;
			}
		}

		$viewer = $registry->createViewer($viewerId, $db, $config, $language);
		if ($viewer === null) {
			return Response::error('VIEWER_CLASS_NOT_FOUND', "Viewer class for '{$viewerId}' not found", 500);
		}

		$record = $viewer->loadRecord($recordId);
		if ($record === null) {
			return Response::error('RECORD_NOT_FOUND', "Record {$recordId} not found", 404);
		}

		// Akce záznamu z modulů (#172 D12, D15): viewer musí vědět, komu
		// detail kreslí — akce `admin: true` vidí jen správce.
		if ($auth->isAuthenticated) {
			$viewer->setRecordActionUser($auth->userId, $auth->isAdmin, $serverConfig);
		}

		$toolbar = $viewer->getToolbarActions($record);
		$detail  = $viewer->renderDetail($recordId);

		// Viewer bez tabulky (konfigurační přehled, ViewerDefinition): zámky,
		// tisky i Odeslaná pošta jsou vázané na tabulku záznamu — nic z toho.
		if ($def->table === null) {
			return Response::success([
				'toolbar' => $toolbar,
				'detail'  => $detail,
			]);
		}

		// Zámek záznamu (documentLockProviders, #55 D24): banner v detailu
		// a bez toolbar akce Otevřít — formulář by byl jen read-only.
		if ($documents !== null && $documents->hasLockProviders($def->table)) {
			$lock = DocumentLockRegistry::forDocuments($documents, $db->getDibiConnection(), $config, $dsConfig)
				->describe($def->table, $record);
			$detail['lock'] = $lock;
			if ($lock['locked']) {
				$toolbar = array_values(array_filter(
					$toolbar,
					static fn(array $a): bool => ($a['id'] ?? '') !== 'edit',
				));
			}
		}

		// Tisk (#90 D19): generický háček nad registrem tisků — viewer o něm
		// neví, takže tisky dalších tabulek fungují bez zásahu do něj.
		// Tisky pro účtenkovou tiskárnu (`output: escpos`, #177 U35) sem
		// nepatří — PDF z nich nevznikne; mají vlastní akci `printPos`.
		$allPrints    = $prints?->forRecord($def->table, $record) ?? [];
		$recordPrints = array_values(array_filter(
			$allPrints,
			static fn (PrintDefinition $d): bool => !$d->isEscPos(),
		));
		$printAction  = self::recordPrintAction('print', $recordPrints, $config);
		if ($printAction !== null) {
			$detail['actions'] = [...($detail['actions'] ?? []), $printAction];
		}

		// Tisk na účtenkovou tiskárnu (#177 U40): akce jde vždy, když záznam
		// takový tisk má. Jestli ji ukázat, rozhoduje až frontend — server
		// neví, jestli požadavek přišel ze zařízení s mostem a tiskárnou.
		$posAction = self::recordPrintAction('printPos', array_values(array_filter(
			$allPrints,
			static fn (PrintDefinition $d): bool => $d->isEscPos(),
		)), $config);
		if ($posAction !== null) {
			$detail['actions'] = [...($detail['actions'] ?? []), $posAction];
		}

		// Odeslání e-mailem a Odeslaná pošta u záznamu (#90 D38, D45) —
		// stejně generické jako tisk, jen na zdroji dat s Odeslanou poštou.
		if (isset($tables[SentMessageStore::TABLE])) {
			$sendAction = self::recordPrintAction(
				'send',
				array_values(array_filter($recordPrints, static fn (PrintDefinition $d): bool => $d->isSendable())),
				$config,
			);
			if ($sendAction !== null) {
				$detail['actions'] = [...($detail['actions'] ?? []), $sendAction];
			}

			$sentMessages = self::sentMessages($def->table, $recordId, $db, $config, $language ?? 'en');
			if ($sentMessages !== []) {
				$detail['sentMessages'] = $sentMessages;
			}
		}

		return Response::success([
			'toolbar' => $toolbar,
			'detail'  => $detail,
		]);
	}

	/**
	 * Akce Tisk (`print`) nebo Odeslat (`send`) pro `detail.actions`: jeden
	 * dostupný tisk = tlačítko s `target.printId`, víc tisků = dropdown
	 * (`value` položky = id tisku). Popisek z
	 * `core.system.viewerDefaults.detailActions.<id>`.
	 * `target.languages` nese jazyky tisku pro přepínač v náhledu a v dialogu
	 * odeslání (#90 D33) — jeden seznam pro všechny tisky.
	 *
	 * @param 'print'|'printPos'|'send' $actionId
	 * @param PrintDefinition[] $definitions Tisky dostupné pro záznam, už seřazené.
	 * @return array<string, mixed>|null
	 */
	/** Popisky akcí bez zkompilované konfigurace — anglicky, jako holé `name` cfgItem. */
	private const array PRINT_ACTION_FALLBACK_LABELS = [
		'printPos' => 'Print on receipt printer',
	];

	private static function recordPrintAction(string $actionId, array $definitions, ?ConfigRuntime $config): ?array
	{
		if ($definitions === []) {
			return null;
		}

		$def    = ($config?->cfgItem('core.system.viewerDefaults') ?? [])['detailActions'][$actionId] ?? [];
		$action = [
			'id'      => $actionId,
			'label'   => $def['name'] ?? self::PRINT_ACTION_FALLBACK_LABELS[$actionId] ?? ucfirst($actionId),
			'variant' => $def['variant'] ?? 'secondary',
		];

		$languages = self::printLanguages($config);

		if (count($definitions) === 1) {
			return $action + [
				'kind'   => 'button',
				'target' => ['printId' => $definitions[0]->id, 'languages' => $languages],
			];
		}

		return $action + [
			'kind'   => 'dropdown',
			'items'  => array_map(
				static fn (PrintDefinition $d): array => ['label' => $d->name, 'value' => $d->id],
				$definitions,
			),
			'target' => ['languages' => $languages],
		];
	}

	/**
	 * Zprávy ve stavu Odeslaná, které ukazují na záznam (#90 D45) — hlavička
	 * (kdy, komu, stav transportu) a přílohy pro náhled. Archivované
	 * a smazané se u záznamu neukazují. Klik na hlavičku otevírá formulář
	 * zprávy (Odeslat znovu, Archivovat, Smazat).
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function sentMessages(string $table, int $recordId, DataSourceConnection $db, ?ConfigRuntime $config, string $language): array
	{
		$store = new SentMessageStore($db);
		$info  = new SentMessageTransportInfo($db, $config, $language);

		try {
			$messages = $store->forTarget($table, $recordId);
		} catch (\Dibi\Exception) {
			// Zdroj dat před `ds-upgrade` tabulku Odeslané pošty ještě nemá —
			// detail záznamu kvůli tomu nesmí spadnout.
			return [];
		}

		$out = [];
		foreach ($messages as $message) {
			$attachments = $db->fetchAll(
				'SELECT [id], [name], [file_name], [file_size], [mime_type] FROM [core_attachments_files]'
				. ' WHERE [table_id] = %i AND [record_id] = %i AND [is_deleted] = 0 ORDER BY [id]',
				SentMessageStore::TABLE_ID,
				(int) $message['id'],
			);

			$out[] = [
				'id'          => (int) $message['id'],
				'createdAt'   => SubtableCellFormatter::dateTime($message['created'] ?? null, $language),
				'to'          => AddressList::parse($message['email_to'] ?? null),
				'subject'     => (string) ($message['subject'] ?? ''),
				'transport'   => $info->state($message),
				'attachments' => array_map(static fn (array $a): array => [
					'id'        => (int) $a['id'],
					'name'      => (string) ($a['name'] ?? $a['file_name']),
					'mime_type' => (string) ($a['mime_type'] ?? ''),
					'file_size' => (int) ($a['file_size'] ?? 0),
				], $attachments),
			];
		}
		return $out;
	}

	/**
	 * Jazyky tisku s popiskem z `world.base.documentLanguages` v jazyce
	 * rozhraní; bez cfgItemu (zdroj dat před `ds-upgrade`) je popiskem kód.
	 *
	 * @return list<array{id: string, label: string}>
	 */
	public static function printLanguages(?ConfigRuntime $config): array
	{
		$names = $config?->cfgItem('world.base.documentLanguages');

		return array_map(
			static function (string $language) use ($names): array {
				$label = is_array($names) ? ($names[$language]['name'] ?? null) : null;
				return ['id' => $language, 'label' => is_string($label) && $label !== '' ? $label : $language];
			},
			PrintLanguageResolver::LANGUAGES,
		);
	}
}
