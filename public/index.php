<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Shipard\Api\AlertCheckLoader;
use Shipard\Api\AuthContext;
use Shipard\Core\Auth\CurrentUser;
use Shipard\Api\Controller\AlertsController;
use Shipard\Api\Controller\AuthController;
use Shipard\Api\Controller\CrudController;
use Shipard\Api\Controller\DashboardController;
use Shipard\Api\Controller\ExchangeController;
use Shipard\Api\Controller\MetaController;
use Shipard\Api\Controller\NavigationController;
use Shipard\Api\Controller\SettingsController;
use Shipard\Api\Controller\OpenApiController;
use Shipard\Api\Controller\FormController;
use Shipard\Api\Controller\ViewerController;
use Shipard\Api\Controller\AttachmentController;
use Shipard\Api\Controller\ChatController;
use Shipard\Core\Ai\AnthropicLlmClient;
use Shipard\Api\Controller\MailController;
use Shipard\Api\Controller\AnalysisController;
use Shipard\Api\Controller\PersonsRegistryController;
use Shipard\Api\DataSourceResolver;
use Shipard\Api\DocumentLoader;
use Shipard\Api\FormLoader;
use Shipard\Api\LookupLoader;
use Shipard\Api\Exception\UnknownDataSourceException;
use Shipard\Api\Exception\DataSourceUnavailableException;
use Shipard\Api\Exception\UnknownHostException;
use Shipard\Api\Middleware\AuthMiddleware;
use Shipard\Api\Middleware\CorsMiddleware;
use Shipard\Api\Middleware\RateLimitMiddleware;
use Shipard\Api\ReadOnlyPolicy;
use Shipard\Api\ReadOnlyVerdict;
use Shipard\Api\Request;
use Shipard\Api\Response;
use Shipard\Api\Route;
use Shipard\Api\Router;
use Shipard\Api\TableLoader;
use Shipard\Api\ViewerLoader;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Form\FormRegistry;
use Shipard\Core\Form\Lookup\LookupRegistry;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Viewer\ViewerRegistry;

// Proces běží v UTC, dokud není znám zdroj dat (#179 D3) — php.ini nerozhoduje.
\Shipard\Core\Time\DataSourceTimeZone::server();

$request        = Request::fromGlobals();

// Set request context immediately so even early errors carry it
ErrorLogger::setRequestContext($request->getMethod() . ' ' . $request->getPath());

$corsMiddleware = new CorsMiddleware();

// ── 1. CORS preflight ────────────────────────────────────────────────────────
$corsResult = $corsMiddleware->handle($request);
if ($corsResult !== null) {
	$corsResult->send();
	exit;
}

$serverConfig = null;

try {
	// ── 2. Server config ─────────────────────────────────────────────────────
	$serverConfig = new ServerConfig();
	$serverConfig->load();

	// Configure logger from server config — must happen as early as possible
	ErrorLogger::setLogPath($serverConfig->getLogFile());
	ErrorLogger::setLogLevel($serverConfig->getLogLevel());

	// ── 2a. Module path resolver + class autoloader ──────────────────────────
	$modulePathResolver = ModulePathResolver::fromServerConfig(
		$serverConfig, dirname(__DIR__) . '/modules',
	);
	ModuleClassLoader::register($modulePathResolver);

	// ── 2.5. Dev dashboard ───────────────────────────────────────────────────
	if ($serverConfig->getMode() === 'development') {
		$path = $request->getPath();
		if ($path === '/' || $path === '/_dev' || str_starts_with($path, '/_dev/')) {
			$response = (new \Shipard\Api\Controller\DevDashboardController(
				'/opt/shipard/data-sources',
				$serverConfig->getLogFile(),
				$modulePathResolver,
				serverMode: $serverConfig->getMode(),
				devAccessSection: $serverConfig->getDevAccess(),
			))->dispatch($request);
			$corsMiddleware->applyTo($response)->send();
			exit;
		}
	}

	// ── 3. Resolve data source ────────────────────────────────────────────────
	// Adresování cestou (/<ID>/…) řídí režim serveru, ne host (#183 D1).
	$resolver = new DataSourceResolver($serverConfig->getDomainsFile(), $serverConfig->getDataSourcesDir(), $serverConfig->getMode());
	$resolved = $resolver->resolve($request->getHost(), $request->getPath());

	// DS is now known — propagate to logger
	ErrorLogger::setDsId($resolved->config->getId());

	// Časová zóna zdroje dat (#179 D3) — od teď date() i DateTime vracejí
	// místní čas zdroje dat. Neurčitelná zóna = 503 (fail-closed).
	DataSourceResolver::applyTimeZone($resolved->config, $modulePathResolver);

	// ── 4. Load table definitions (localized) ─────────────────────────────────
	$language = resolveLanguage($request, $resolved->config);
	$tables   = TableLoader::load($resolved->config, $modulePathResolver, $language);

	// ── 4b. Build viewer registry ─────────────────────────────────────────────
	$viewerRegistry = ViewerLoader::load($resolved->config, $modulePathResolver, $language);
	$viewerRegistry->setTables($tables);

	// ── 4c. Build form registry ───────────────────────────────────────────────
	$formRegistry = FormLoader::load($resolved->config, $modulePathResolver);
	$formRegistry->setLanguage($language);

	// ── 4c2. Build lookup registry ───────────────────────────────────────────
	$lookupRegistry = LookupLoader::load($resolved->config, $modulePathResolver);
	$lookupRegistry->setLanguage($language);

	// ── 4d. Build document registry ───────────────────────────────────────────
	$documentRegistry = DocumentLoader::load($resolved->config, $modulePathResolver);

	// ── 4e. Build alert check registry ────────────────────────────────────────
	$alertCheckRegistry = AlertCheckLoader::load($resolved->config, $modulePathResolver, $language);

	// ── 5. Route ──────────────────────────────────────────────────────────────
	$router      = new Router();
	$routeResult = $router->resolve($resolved->normalizedPath, $request->getMethod());
	if ($routeResult instanceof Response) {
		$corsMiddleware->applyTo($routeResult)->send();
		exit;
	}
	/** @var Route $route */
	$route = $routeResult;

	// ── 6. Auth ───────────────────────────────────────────────────────────────
	// Fail-closed: požadavek bez přihlášení projde jen na routu vyjmenovanou
	// v AuthMiddleware (anonymní kontext), jinak tady končí 401.
	$openApiPublic  = (bool) ($resolved->config->getModules()['api']['openApiPublic'] ?? true);
	$authMiddleware = new AuthMiddleware();
	$authResult     = $authMiddleware->handle($request, $route, $resolved->connection, $openApiPublic);
	if ($authResult instanceof Response) {
		$corsMiddleware->applyTo($authResult)->send();
		exit;
	}
	/** @var AuthContext $auth */
	$auth = $authResult;
	// Aktuální uživatel pro Document hooky (locked_by zámků, #55 D25/D27).
	CurrentUser::set($auth->userId);

	// ── 6.5. Read-only vynucení (#56 fáze 2) ─────────────────────────────────
	// Za auth (požadavek bez přihlášení dostane 401 dřív než informaci
	// o stavu DS; anonymní kontext sem dojde jen u výjimek), před rate
	// limitem. `active` politiku vůbec nevolá. Verdikt per routa (D7),
	// neznámá routa fail-closed 403 — viz ReadOnlyPolicy.
	if ($resolved->isReadOnly()) {
		$verdict = (new ReadOnlyPolicy())->verdict($route);
		if ($verdict === ReadOnlyVerdict::Deny503) {
			// Strojový ingest (D4): stejná odpověď jako zavřený DS, volající
			// frontuje. Info do logu — ops vidí, že mail-router čeká.
			ErrorLogger::info('request refused — data source read-only', [
				'controller' => $route->controller,
				'action' => $route->action,
			]);
			$corsMiddleware->applyTo(unavailableResponse($resolved->state->getEffectiveState()))->send();
			exit;
		}
		if ($verdict === ReadOnlyVerdict::Deny403) {
			$corsMiddleware->applyTo(
				Response::error('DS_READ_ONLY', 'Data source is read-only', 403),
			)->send();
			exit;
		}
	}

	// ── 7. Rate limiting ──────────────────────────────────────────────────────
	$rateLimiter = new RateLimitMiddleware();
	$rateResult  = $rateLimiter->handle($request, $auth, $route, $resolved->connection);
	if ($rateResult instanceof Response) {
		applyAllHeaders($corsMiddleware, $rateLimiter, $rateResult)->send();
		exit;
	}

	// ── 8. Load compiled config (best-effort) ────────────────────────────────
	$configRuntime = null;
	try {
		$configRuntime = \Shipard\Core\Config\ConfigRuntime::load(
			$resolved->config->getDataSourceDir(),
			$language,
		);
	} catch (\Throwable) {
		// Config may not be compiled yet — doc state and enum features degrade gracefully
	}

	// ── 8b. Build journal + document event dispatchers ───────────────────────
	// Contributoři deníku (#79 D3b) — jedna sada pro handlery obou
	// dispatcherů i controllery, které staví účtovací engine.
	$journalContributors = \Shipard\Api\JournalContributorLoader::load(
		$resolved->config,
		$modulePathResolver,
		$resolved->connection->getDibiConnection(),
		$configRuntime,
	);
	// Journal dispatcher (journalEventHandlers) se vkládá do document dispatcheru,
	// aby ho ten injektoval do handlerů konstruujících účtovací engine.
	$journalEventDispatcher = \Shipard\Api\JournalEventHandlerLoader::load(
		$resolved->config,
		$modulePathResolver,
		$resolved->connection->getDibiConnection(),
		$configRuntime,
		$journalContributors,
	);
	// Dohledání otevřeného předpisu pro bankovní engine (#69 D3) — jedna
	// instance pro handlery (přes document dispatcher) i controllery.
	$openItemLookup = \Shipard\Api\OpenItemLookupLoader::load(
		$resolved->config,
		$modulePathResolver,
		$resolved->connection->getDibiConnection(),
		$configRuntime,
	);
	$documentEventDispatcher = \Shipard\Api\DocumentEventHandlerLoader::load(
		$resolved->config,
		$modulePathResolver,
		$resolved->connection->getDibiConnection(),
		$configRuntime,
		$journalEventDispatcher,
		$openItemLookup,
		$journalContributors,
	);

	// ── 9. Dispatch to controller ─────────────────────────────────────────────
	$response = dispatch(
		$route, $request, $auth, $tables,
		$resolved->connection, $openApiPublic,
		$resolved, $modulePathResolver,
		$viewerRegistry, $configRuntime, $formRegistry, $documentRegistry,
		$lookupRegistry, $alertCheckRegistry, $serverConfig,
		$documentEventDispatcher, $journalEventDispatcher, $openItemLookup, $journalContributors,
	);

	// ── 10. Apply headers and send ────────────────────────────────────────────
	applyAllHeaders($corsMiddleware, $rateLimiter, $response)->send();

} catch (DataSourceUnavailableException $e) {
	// DS zavřený stavem (suspended / maintenance / pending_deletion) — 503,
	// aby mail-router a monitoring frontovaly místo zahazování (#56 D3).
	// Zavřený DS není chyba → info. Reason maintenance je interní, jen do logu.
	ErrorLogger::setDsId($e->dsId);
	ErrorLogger::info('request refused — data source unavailable', [
		'state' => $e->effectiveState,
		'maintenanceReason' => $e->maintenanceReason,
	]);
	$corsMiddleware->applyTo(unavailableResponse($e->effectiveState))->send();
} catch (UnknownDataSourceException $e) {
	$corsMiddleware->applyTo(
		Response::error('UNKNOWN_DATASOURCE', "Unknown data source: {$e->dsId}", 404),
	)->send();
} catch (UnknownHostException) {
	$corsMiddleware->applyTo(
		Response::error('UNKNOWN_HOST', 'Unknown host', 404),
	)->send();
} catch (\Throwable $e) {
	// Always log — request context and ds id were set on the logger earlier
	// (see bootstrap), so the JSON entry carries everything needed for triage.
	ErrorLogger::logException($e);

	$isDev = $serverConfig !== null && $serverConfig->getMode() === 'development';
	$details = $isDev
		? [
			[
				'field'   => '_exception',
				'code'    => get_class($e),
				'message' => $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine(),
				// Trim trace to keep the response readable; full trace is in the log file
				'trace'   => array_slice(
					preg_split('/\r?\n/', $e->getTraceAsString()) ?: [],
					0,
					10,
				),
			],
		]
		: [];
	$corsMiddleware->applyTo(
		Response::error('INTERNAL_ERROR', 'Internal server error', 500, $details),
	)->send();
}

// ── Helpers ──────────────────────────────────────────────────────────────────

function resolveLanguage(Request $request, ?\Shipard\Core\Config\DataSourceConfig $config = null): string
{
	$fallback = $config?->getDefaultLanguage() ?? 'en';

	$header = $request->getHeader('Accept-Language');
	if ($header === null) {
		return $fallback;
	}
	// Parse first language tag: "cs-CZ,cs;q=0.9,en;q=0.8" → "cs"
	$first = explode(',', $header)[0];
	$first = explode(';', $first)[0];
	$first = explode('-', trim($first))[0];
	return $first !== '' ? strtolower($first) : $fallback;
}

/**
 * 503 pro DS, který teď nepřijímá požadavek (zavřený stav, nebo read-only
 * pro strojový ingest). Retry-After — mail-router frontuje.
 */
function unavailableResponse(string $effectiveState): Response
{
	return Response::error('DS_UNAVAILABLE', 'Data source is temporarily unavailable', 503, [
		['field' => '_state', 'code' => $effectiveState, 'message' => 'Data source state: ' . $effectiveState],
	])->withHeader('Retry-After', '300');
}

function applyAllHeaders(CorsMiddleware $cors, RateLimitMiddleware $rateLimit, Response $response): Response
{
	$response = $cors->applyTo($response);
	foreach ($rateLimit->getHeaders() as $name => $value) {
		$response = $response->withHeader($name, $value);
	}
	return $response;
}

function dispatch(
	Route $route,
	Request $request,
	AuthContext $auth,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	bool $openApiPublic,
	\Shipard\Api\ResolvedDataSource $resolved,
	ModulePathResolver $modulePathResolver,
	ViewerRegistry $viewerRegistry,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime = null,
	?FormRegistry $formRegistry = null,
	?\Shipard\Core\Document\DocumentRegistry $documentRegistry = null,
	?LookupRegistry $lookupRegistry = null,
	?\Shipard\Core\Alerts\AlertCheckRegistry $alertCheckRegistry = null,
	?ServerConfig $serverConfig = null,
	?\Shipard\Core\Document\DocumentEventDispatcher $documentEventDispatcher = null,
	?\Shipard\Core\Document\JournalEventDispatcher $journalEventDispatcher = null,
	?\Shipard\Core\Accounting\OpenItemLookup $openItemLookup = null,
	?\Shipard\Core\Accounting\JournalContributorSet $journalContributors = null,
): Response {
	$baseUrl = \Shipard\Api\RequestBaseUrl::for($request, $resolved);

	return match ($route->controller) {
		'auth'    => dispatchAuth($route->action, $request, $auth, $db, $resolved),
		'password' => dispatchPassword($route, $request, $auth, $db, $resolved),
		'crud'       => dispatchCrud($route, $request, $auth, $tables, $db, $configRuntime, $documentRegistry ?? new \Shipard\Core\Document\DocumentRegistry()),
		'attachment'  => dispatchAttachment($route, $request, $auth, $tables, $db, $resolved, $modulePathResolver),
		'chat'    => dispatchChat($route, $request, $auth, $db, $tables, $configRuntime, $resolved, $documentRegistry ?? new \Shipard\Core\Document\DocumentRegistry(), resolveLanguage($request, $resolved->config), $alertCheckRegistry, $modulePathResolver),
		'meta'    => dispatchMeta($route->action, $route->table, $tables, resolveLanguage($request, $resolved->config)),
		'ui'      => dispatchUi($route->action, $resolved->config, $modulePathResolver, resolveLanguage($request, $resolved->config), $configRuntime, $db, $auth, $tables, $resolved->isReadOnly()),
		'dashboard' => dispatchDashboard($route, $db, $configRuntime, resolveLanguage($request, $resolved->config), $resolved->config, $alertCheckRegistry, $tables, $auth, $request, $resolved->isReadOnly()),
		'settings' => dispatchSettings($route, $request, $auth, $resolved->config, $modulePathResolver, resolveLanguage($request, $resolved->config), $configRuntime, $db, $tables),
		'app'     => dispatchApp($route, $auth, $db, $resolved->config, $tables, $resolved->isPathAddressed(), $resolved->state->getEffectiveState(), $serverConfig, $resolved->state->isCronEnabled()),
		'form'    => dispatchForm($route, $request, $auth, $tables, $db, $formRegistry ?? new FormRegistry(), $configRuntime, $modulePathResolver, $documentRegistry ?? new \Shipard\Core\Document\DocumentRegistry(), resolveLanguage($request, $resolved->config), $resolved->config, $lookupRegistry ?? new LookupRegistry(), $documentEventDispatcher),
		'lookup'  => dispatchLookup($route, $request, $auth, $tables, $db, $lookupRegistry ?? new LookupRegistry(), $configRuntime),
		'viewer'  => dispatchViewer($route, $request, $auth, $viewerRegistry, $tables, $db, $configRuntime, resolveLanguage($request, $resolved->config), $documentRegistry, $resolved->config, $modulePathResolver, $serverConfig, $resolved->isReadOnly()),
		'mail'    => dispatchMail($route, $request, $auth, $tables, $db, $resolved, $documentRegistry ?? new \Shipard\Core\Document\DocumentRegistry(), $configRuntime, $documentEventDispatcher),
		'senderRules' => dispatchSenderRules($route, $request, $auth, $tables, $db, $resolved, $documentRegistry ?? new \Shipard\Core\Document\DocumentRegistry(), $configRuntime, $documentEventDispatcher),
		'registry' => dispatchRegistry($route, $request, $auth, $tables, $db, $resolved, $documentRegistry ?? new \Shipard\Core\Document\DocumentRegistry(), $configRuntime),
		'analysis' => dispatchAnalysis($route, $request, $auth, $tables, $db, $configRuntime, $resolved, $documentRegistry ?? new \Shipard\Core\Document\DocumentRegistry(), $documentEventDispatcher),
		'exchange' => dispatchExchange($route, $request, $tables, $db, $configRuntime, $resolved, $documentRegistry ?? new \Shipard\Core\Document\DocumentRegistry(), $documentEventDispatcher, $auth, $journalEventDispatcher, $journalContributors),
		'contentTags' => dispatchContentTags($route, $request, $auth, $db, $configRuntime, resolveLanguage($request, $resolved->config), $tables, $resolved->config, $documentRegistry ?? new \Shipard\Core\Document\DocumentRegistry(), $documentEventDispatcher),
		'alerts' => dispatchAlerts($route, $request, $db, $alertCheckRegistry, $configRuntime, resolveLanguage($request, $resolved->config), $resolved->config),
		'reports' => dispatchReports($route, $request, $db, $configRuntime, $modulePathResolver, $resolved, resolveLanguage($request, $resolved->config), $auth),
		'prints' => dispatchPrints($route, $request, $auth, $tables, $db, $modulePathResolver, $resolved, resolveLanguage($request, $resolved->config), $serverConfig, $configRuntime),
		'sentMessages' => dispatchSentMessages($route, $auth, $tables, $db, $resolved, $configRuntime, $serverConfig, $modulePathResolver),
		'setup' => dispatchSetup($route, $request, $auth, $db, $alertCheckRegistry, $configRuntime, $modulePathResolver, resolveLanguage($request, $resolved->config), $tables, $resolved->config, $documentRegistry ?? new \Shipard\Core\Document\DocumentRegistry(), $documentEventDispatcher),
		'dsAbout' => dispatchDsAbout($route, $auth, $db, $configRuntime, $resolved->config, resolveLanguage($request, $resolved->config), $tables),
		'addons' => dispatchAddons($route, $request, $auth, $db, $configRuntime, $resolved->config, $modulePathResolver, $serverConfig, resolveLanguage($request, $resolved->config)),
		'overview' => dispatchOverview($route, $auth, $db, $configRuntime, $resolved->config, $modulePathResolver, resolveLanguage($request, $resolved->config), $tables),
		'statusItems' => dispatchStatusItems($route, $auth, $db, $configRuntime, $resolved->config, $serverConfig, resolveLanguage($request, $resolved->config), $tables, $resolved->state->getEffectiveState(), $resolved->state->isCronEnabled()),
		'accbal'  => dispatchAccbal($route, $request, $db, $configRuntime, $journalEventDispatcher, $openItemLookup, $journalContributors),
		'accounting' => dispatchAccounting($route, $request, $db, $configRuntime, $journalEventDispatcher, $documentRegistry, $resolved->config, $journalContributors),
		'tasks' => dispatchTasks($route, $request, $auth, $db, $tables, $configRuntime, $resolved->config, $documentRegistry, $documentEventDispatcher),
		'vat' => dispatchVat($route, $request, $db, $configRuntime, $resolved, $auth, $documentRegistry, $tables, $documentEventDispatcher),
		'assets' => dispatchAssets($route, $request, $db, $configRuntime, $resolved, $documentRegistry, $tables, $documentEventDispatcher),
		'docs'    => dispatchDocs($route, $request, $db, $configRuntime, $resolved, $documentRegistry, $tables, $documentEventDispatcher),
		'miniApps' => dispatchMiniApps($route, $request, $auth, $db, $configRuntime, $resolved->config, resolveLanguage($request, $resolved->config), $documentRegistry, $tables, $documentEventDispatcher),
		'pages' => dispatchPages($route, $auth, $db, $viewerRegistry, $configRuntime, $resolved->config, $serverConfig, resolveLanguage($request, $resolved->config), $tables, $resolved->isReadOnly()),
		'recordAction' => dispatchRecordAction($route, $request, $auth, $tables, $db, $viewerRegistry, $configRuntime, $resolved->config, $serverConfig, resolveLanguage($request, $resolved->config), $documentRegistry, $documentEventDispatcher, $resolved->isPathAddressed()),
		'bank'    => dispatchBank($route, $request, $auth, $tables, $db, $resolved, $configRuntime, $documentRegistry ?? new \Shipard\Core\Document\DocumentRegistry(), $documentEventDispatcher, $journalEventDispatcher, $openItemLookup, $journalContributors),
		'personsRegistry' => dispatchPersonsRegistry($route, $request, $tables, $db, $configRuntime, $resolved, $documentRegistry ?? new \Shipard\Core\Document\DocumentRegistry(), $serverConfig),
		'hostingPortal' => dispatchHostingPortal($route, $request, $auth, $db, $tables, $resolved, $modulePathResolver, $configRuntime, $documentRegistry ?? new \Shipard\Core\Document\DocumentRegistry()),
		'hostingOidc' => dispatchHostingOidc($route, $request, $auth, $db, $tables, $resolved),
		'devices' => dispatchDevices($route, $request, $auth, $db, $tables, $resolved, $configRuntime),
		'printJobs' => dispatchPrintJobs($route, $request, $auth, $tables, $db, $modulePathResolver, $resolved, resolveLanguage($request, $resolved->config), $configRuntime),
		'hostingServer' => dispatchHostingServer($route, $request, $db, $tables, $resolved),
		'hostingMail' => dispatchHostingMail($route, $request, $db, $tables, $resolved, $configRuntime),
		'hostingAiGateway' => dispatchHostingAiGateway($route, $request, $db, $tables, $resolved),
		'mcp'     => dispatchMcp($request, $auth, $resolved->connection, $tables, $configRuntime, $resolved, $documentRegistry ?? new \Shipard\Core\Document\DocumentRegistry(), resolveLanguage($request, $resolved->config), $alertCheckRegistry, $modulePathResolver),
		'openapi' => (new OpenApiController())->spec($auth, $openApiPublic, $tables, $baseUrl),
		default   => Response::error('INTERNAL_ERROR', "Unknown controller: {$route->controller}", 500),
	};
}

function dispatchMcp(
	Request $request,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	array $tables,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Api\ResolvedDataSource $resolved,
	\Shipard\Core\Document\DocumentRegistry $documentRegistry,
	?string $language = null,
	?\Shipard\Core\Alerts\AlertCheckRegistry $alertCheckRegistry = null,
	?ModulePathResolver $modulePathResolver = null,
): Response {
	$registry = buildMcpRegistry($db, $tables, $configRuntime, $resolved, $documentRegistry, $language, $alertCheckRegistry, $modulePathResolver);
	$ctrl = new \Shipard\Api\Controller\McpController($registry, $resolved->isReadOnly());
	return $ctrl->rpc($request, $auth, $db, $tables, $configRuntime);
}

/**
 * Builds the in-process MCP tool registry shared by /_mcp (dispatchMcp) and the
 * chat tool-use loop (dispatchChat). Every tool is registered here; the chat
 * loop filters to read-only tools itself via McpTool::isReadOnly().
 *
 * @param array<string, \Shipard\Core\Database\TableDefinition> $tables
 */
function buildMcpRegistry(
	\Shipard\Core\Database\DataSourceConnection $db,
	array $tables,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Api\ResolvedDataSource $resolved,
	\Shipard\Core\Document\DocumentRegistry $documentRegistry,
	?string $language = null,
	?\Shipard\Core\Alerts\AlertCheckRegistry $alertCheckRegistry = null,
	?ModulePathResolver $modulePathResolver = null,
): \Shipard\Api\Mcp\McpToolRegistry {
	$registry = new \Shipard\Api\Mcp\McpToolRegistry();
	$registry->register(new \Shipard\Module\Base\Persons\Mcp\PersonsSearchTool());
	// Feed karet (UI shells Fáze 5) — jazyk a alert registry nejsou
	// v McpInvocationContext, injektují se konstruktorem (vzor
	// ReportToolSupport). Zdroje feedu se gatují samy dle $tables.
	$registry->register(new \Shipard\Api\Mcp\FeedCardsTool($language, $alertCheckRegistry));
	$registry->register(new \Shipard\Module\Base\Persons\Mcp\PersonsGetTool());
	$registry->register(new \Shipard\Module\Docs\Core\Mcp\DocumentsSearchTool());
	$registry->register(new \Shipard\Module\Docs\Core\Mcp\DocumentsAggregateTool());
	$registry->register(new \Shipard\Module\Core\Mail\Mcp\MailListPendingTool());
	// Uživatelská dokumentace z help/ — čte soubory aplikace, ne DB. Stránky
	// se podle modulů DS neskrývají; stránku modulu, který tu aktivní není,
	// nástroje jen označí poznámkou (#178 D13). Moduly, které nejde určit,
	// dají null (varování je v logu) a nástroje neoznačují nic (U11).
	$helpModules = $modulePathResolver !== null
		? \Shipard\Module\Core\Help\HelpModuleScope::forDataSource(
			new \Shipard\Core\Server\DataSourceModules($modulePathResolver),
			$resolved->config->getDataSourceDir(),
		)
		: null;
	$registry->register(new \Shipard\Module\Core\Help\Mcp\HelpSearchTool(null, $helpModules));
	$registry->register(new \Shipard\Module\Core\Help\Mcp\HelpGetPageTool(null, $helpModules));
	// Spisovna — jen s aktivním modulem base.registry.
	if (isset($tables['base_registry_documents'])) {
		$registry->register(new \Shipard\Module\Base\Registry\Mcp\RegistrySearchTool());
	}
	// Reporty (D11) — jen s aktivní účetní doménou; DataSourceConfig + jazyk
	// nese sdílený support (ctx je nemá), report registry se staví lazily.
	if (isset($tables['economy_accounting_journal'])) {
		$reportToolSupport = new \Shipard\Module\Economy\Accounting\Mcp\ReportToolSupport($resolved->config);
		$registry->register(new \Shipard\Module\Economy\Accounting\Mcp\ReportListTool($reportToolSupport));
		$registry->register(new \Shipard\Module\Economy\Accounting\Mcp\ReportRunTool($reportToolSupport));
	}

	// Zápisový nástroj mail_draft_document nad sdílenou apply službou.
	// DocumentApplier vyžaduje ConfigRuntime (jako dispatchExchange/Analysis);
	// bez něj injektujeme null → nástroj degraduje na graceful obálku.
	// Bez event dispatcheru záměrně: draft tool zakládá vždy jen Koncept
	// (targetDocState=10), nikdy stav 40 → účtování se ho netýká.
	// Registry target (Spisovna) — jen s aktivním modulem base.registry.
	$mcpTargetAppliers = [];
	if ($configRuntime !== null && isset($tables['base_registry_documents'])) {
		$mcpTargetAppliers['registry'] = new \Shipard\Module\Base\Registry\RegistryApplier(
			$db,
			$documentRegistry,
			new \Shipard\Module\Core\Attachments\AttachmentService(
				$db,
				$resolved->config->getDataSourceDir(),
				$tables,
			),
			$configRuntime,
			new \Shipard\Module\Core\Exchange\Resolve\PartyResolver(
				$db->getDibiConnection(),
				new \Shipard\Module\Docs\Core\OwnCompanyResolver($db->getDibiConnection()),
			),
		);
	}
	$draftApplier = $configRuntime !== null
		? new \Shipard\Module\Core\Mail\MessageProposalApplier(
			$db,
			\Shipard\Module\Core\Exchange\Document\Interpret\DocumentProposal::create(
				$db->getDibiConnection(),
				$configRuntime,
				$resolved->config,
				$documentRegistry,
				$tables,
			),
			\Shipard\Module\Core\Exchange\Enrich\RowEnrichmentPipeline::create($db, $configRuntime, $resolved->config),
			$configRuntime,
			$mcpTargetAppliers,
		)
		: null;
	$registry->register(new \Shipard\Module\Core\Mail\Mcp\MailDraftDocumentTool($draftApplier));

	return $registry;
}

function dispatchAccounting(
	Route $route,
	Request $request,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	?\Shipard\Core\Document\JournalEventDispatcher $journalEventDispatcher = null,
	?\Shipard\Core\Document\DocumentRegistry $documentRegistry = null,
	?\Shipard\Core\Config\DataSourceConfig $dsConfig = null,
	?\Shipard\Core\Accounting\JournalContributorSet $journalContributors = null,
): Response {
	$ctrl = new \Shipard\Module\Economy\Accounting\AccountingController(
		$db, $configRuntime, $journalEventDispatcher, $documentRegistry, $dsConfig, $journalContributors,
	);
	return match ($route->action) {
		'reaccount' => $ctrl->reaccount($request),
		default     => Response::error('INTERNAL_ERROR', "Unknown accounting action: {$route->action}", 500),
	};
}

function dispatchTasks(
	Route $route,
	Request $request,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	array $tables,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Core\Config\DataSourceConfig $dsConfig,
	?\Shipard\Core\Document\DocumentRegistry $documentRegistry = null,
	?\Shipard\Core\Document\DocumentEventDispatcher $documentEventDispatcher = null,
): Response {
	$ctrl = new \Shipard\Api\Controller\TasksController($db, $tables, $configRuntime, $dsConfig, $documentRegistry, $documentEventDispatcher);
	return match ($route->action) {
		'addComment'  => $ctrl->addComment((int) $route->id, $request, $auth),
		'editComment' => $ctrl->editComment((int) $route->id, $request, $auth),
		default       => Response::error('INTERNAL_ERROR', "Unknown tasks action: {$route->action}", 500),
	};
}

function dispatchVat(
	Route $route,
	Request $request,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Api\ResolvedDataSource $resolved,
	AuthContext $auth,
	?\Shipard\Core\Document\DocumentRegistry $documentRegistry = null,
	array $tables = [],
	?\Shipard\Core\Document\DocumentEventDispatcher $documentEventDispatcher = null,
): Response {
	$ctrl = new \Shipard\Module\Economy\Vat\VatFilingController(
		$db,
		$configRuntime,
		$resolved->config,
		$auth->userId,
		$documentRegistry,
		$tables['economy_vat_report_periods'] ?? null,
		$tables['economy_codebooks_vat_registrations'] ?? null,
		$tables,
		$documentEventDispatcher,
	);
	return match ($route->action) {
		'filingCompose'           => $ctrl->compose($request),
		'filingFiles'             => $ctrl->files($request),
		'filingHeaderFromProfile' => $ctrl->headerFromProfile($request),
		'reportPeriodLock'        => $ctrl->lockPeriod($request),
		'registrationTaxOffice'   => $ctrl->registrationTaxOffice($request),
		'filingAccount'           => $ctrl->account($request),
		'filingImport'            => $ctrl->import($request),
		'filingImportFinish'      => $ctrl->importFinish($request),
		default                   => Response::error('INTERNAL_ERROR', "Unknown vat action: {$route->action}", 500),
	};
}

function dispatchAssets(
	Route $route,
	Request $request,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Api\ResolvedDataSource $resolved,
	?\Shipard\Core\Document\DocumentRegistry $documentRegistry = null,
	array $tables = [],
	?\Shipard\Core\Document\DocumentEventDispatcher $documentEventDispatcher = null,
): Response {
	$ctrl = new \Shipard\Module\Economy\Assets\AssetsDepreciationController(
		$db,
		$configRuntime,
		$resolved->config,
		$documentRegistry,
		$tables,
		$documentEventDispatcher,
		resolveLanguage($request, $resolved->config),
	);
	return match ($route->action) {
		'depreciationRunOptions' => $ctrl->options($request),
		'depreciationRunPreview' => $ctrl->preview($request),
		'depreciationRun'        => $ctrl->run($request),
		'postingPreview'         => $ctrl->postingPreview($request),
		'posting'                => $ctrl->posting($request),
		'postingCancel'          => $ctrl->postingCancel($request),
		default                  => Response::error('INTERNAL_ERROR', "Unknown assets action: {$route->action}", 500),
	};
}

function dispatchDocs(
	Route $route,
	Request $request,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Api\ResolvedDataSource $resolved,
	?\Shipard\Core\Document\DocumentRegistry $documentRegistry = null,
	array $tables = [],
	?\Shipard\Core\Document\DocumentEventDispatcher $documentEventDispatcher = null,
): Response {
	// Akce nad doklady mimo CRUD a formulář (#92 D6): Vystavit opravný doklad.
	$ctrl = new \Shipard\Module\Docs\Core\Corrective\CorrectiveDocController(
		$db,
		$configRuntime,
		$resolved->config,
		$documentRegistry,
		$tables,
		$documentEventDispatcher,
	);
	return match ($route->action) {
		'corrective' => $ctrl->create($request),
		default      => Response::error('INTERNAL_ERROR', "Unknown docs action: {$route->action}", 500),
	};
}

function dispatchRecordAction(
	Route $route,
	Request $request,
	AuthContext $auth,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	ViewerRegistry $viewerRegistry,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Core\Config\DataSourceConfig $dsConfig,
	?ServerConfig $serverConfig,
	string $language,
	?\Shipard\Core\Document\DocumentRegistry $documentRegistry = null,
	?\Shipard\Core\Document\DocumentEventDispatcher $documentEventDispatcher = null,
	bool $pathAddressed = false,
): Response {
	// Akce záznamu s obsluhou v modulu (#172 D12–D15). Registr rozšíření je
	// týž, ze kterého detail vieweru akce vypisuje — jen aktivní moduly.
	// Registr dokumentů a dispatcher událostí jdou do kontextu akce pro
	// akce, které zakládají doklady (#175 U3).
	$ctrl = new \Shipard\Api\Controller\RecordActionController(
		$viewerRegistry->uiExtensions(),
		$db,
		$tables,
		$configRuntime,
		$dsConfig,
		$serverConfig,
		$language,
		$documentRegistry,
		$documentEventDispatcher,
		// Základní adresa zdroje dat do kontextu akce (#220 D7).
		$pathAddressed,
	);
	return match ($route->action) {
		'run'      => $ctrl->run((string) $route->table, (int) $route->id, (string) $route->key, $auth, $request),
		'describe' => $ctrl->describe((string) $route->table, (int) $route->id, (string) $route->key, $auth, $request),
		default    => Response::error('INTERNAL_ERROR', "Unknown recordAction action: {$route->action}", 500),
	};
}

function dispatchBank(
	Route $route,
	Request $request,
	AuthContext $auth,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	\Shipard\Api\ResolvedDataSource $resolved,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Core\Document\DocumentRegistry $documentRegistry,
	?\Shipard\Core\Document\DocumentEventDispatcher $documentEventDispatcher = null,
	?\Shipard\Core\Document\JournalEventDispatcher $journalEventDispatcher = null,
	?\Shipard\Core\Accounting\OpenItemLookup $openItemLookup = null,
	?\Shipard\Core\Accounting\JournalContributorSet $journalContributors = null,
): Response {
	$dsPath = $resolved->config->getDataSourceDir();
	$ctrl = new \Shipard\Module\Economy\Bank\BankController(
		$db,
		$configRuntime,
		$dsPath,
		$tables,
		$resolved->config,
		$documentRegistry,
		$documentEventDispatcher,
		$journalEventDispatcher,
		$openItemLookup,
		$journalContributors,
	);
	return match ($route->action) {
		'importStatement' => $ctrl->importStatement($auth),
		'reaccount'       => $ctrl->reaccount($request),
		default           => Response::error('INTERNAL_ERROR', "Unknown bank action: {$route->action}", 500),
	};
}

/**
 * @param array<string, \Shipard\Core\Database\TableDefinition> $tables
 */
function dispatchHostingPortal(
	Route $route,
	Request $request,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	array $tables,
	\Shipard\Api\ResolvedDataSource $resolved,
	ModulePathResolver $modulePathResolver,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Core\Document\DocumentRegistry $documentRegistry,
): Response {
	$ctrl = new \Shipard\Api\Controller\HostingPortalController();
	$installModules = new \Shipard\Core\Module\InstallModuleRegistry($modulePathResolver);
	return match ($route->action) {
		'myDatasources' => $ctrl->myDatasources($auth, $db, $tables),
		'createMeta'    => $ctrl->createMeta($auth, $db, $tables, $installModules, $configRuntime, resolveLanguage($request, $resolved->config)),
		'checkWebId'    => $ctrl->checkWebId($request, $auth, $db, $tables),
		'createDatasource' => $ctrl->createDatasource($request, $auth, $db, $tables, $installModules, $configRuntime, $resolved->config, $documentRegistry),
		'leaveDatasource' => $ctrl->leaveDatasource($request, $auth, $db, $tables),
		default         => Response::error('INTERNAL_ERROR', "Unknown hostingPortal action: {$route->action}", 500),
	};
}

/**
 * @param array<string, \Shipard\Core\Database\TableDefinition> $tables
 */
function dispatchHostingOidc(
	Route $route,
	Request $request,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	array $tables,
	\Shipard\Api\ResolvedDataSource $resolved,
): Response {
	$ctrl = new \Shipard\Api\Controller\HostingOidcController($resolved->config, $resolved->isPathAddressed());
	return match ($route->action) {
		'discovery' => $ctrl->discovery($request, $db, $tables),
		'jwks'      => $ctrl->jwks($db, $tables),
		'authorize' => $ctrl->authorize($request, $db, $tables),
		'approve'   => $ctrl->approve($request, $auth, $db, $tables),
		// Token endpoint je form-encoded — Request::getBody() umí jen JSON,
		// $_POST plní PHP samo.
		'token'     => $ctrl->token($request, $_POST, $db, $tables),
		default     => Response::error('INTERNAL_ERROR', "Unknown hostingOidc action: {$route->action}", 500),
	};
}

/**
 * @param array<string, \Shipard\Core\Database\TableDefinition> $tables
 */
function dispatchHostingServer(
	Route $route,
	Request $request,
	\Shipard\Core\Database\DataSourceConnection $db,
	array $tables,
	\Shipard\Api\ResolvedDataSource $resolved,
): Response {
	// Endpointy jsou exempt (auth dělá kontroler) — velikost body omezit
	// už tady; rekonciliační inventura se do limitu vejde s velkou rezervou.
	$contentLength = (int) ($request->getHeader('content-length') ?? '0');
	if ($contentLength > 524288) {
		return Response::error('PAYLOAD_TOO_LARGE', 'Request body too large', 413);
	}
	$ctrl = new \Shipard\Api\Controller\HostingServerController($resolved->config);
	return match ($route->action) {
		'reconcile' => $ctrl->reconcile($request, $db, $tables),
		'queue'     => $ctrl->queue($request, $db, $tables),
		'confirm'   => $ctrl->confirm($request, $db, $tables),
		'stats'     => $ctrl->stats($request, $db, $tables),
		'dsUsers'   => $ctrl->dsUsers($request, $db, $tables),
		default     => Response::error('INTERNAL_ERROR', "Unknown hostingServer action: {$route->action}", 500),
	};
}

/**
 * Zařízení ↔ server (#177). `self` a `peripherals` jsou exempt (ověřuje je
 * kontroler podpisem zařízení), `challenge` volá zařízení bez session —
 * velikost těla proto omezit už tady; hlášení periferií má strop 64 položek.
 *
 * @param array<string, \Shipard\Core\Database\TableDefinition> $tables
 */
function dispatchDevices(
	Route $route,
	Request $request,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	array $tables,
	\Shipard\Api\ResolvedDataSource $resolved,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
): Response {
	$contentLength = (int) ($request->getHeader('content-length') ?? '0');
	if ($contentLength > 65536) {
		return Response::error('PAYLOAD_TOO_LARGE', 'Request body too large', 413);
	}
	$ctrl = new \Shipard\Api\Controller\DevicesController($resolved->config, $configRuntime);
	return match ($route->action) {
		'challenge'   => $ctrl->challenge($request, $auth, $db, $tables),
		'register'    => $ctrl->register($request, $auth, $db, $tables),
		'self'        => $ctrl->selfState($request, $db, $tables),
		'peripherals' => $ctrl->peripherals($request, $db, $tables),
		'printerProfiles' => $ctrl->printerProfiles($request, $db, $tables),
		default       => Response::error('INTERNAL_ERROR', "Unknown devices action: {$route->action}", 500),
	};
}

/**
 * Tiskové úlohy pro účtenkové tiskárny (#177 task 4b). Těla požadavků jsou
 * pár polí — velká jsou jen data v odpovědi.
 *
 * @param array<string, \Shipard\Core\Database\TableDefinition> $tables
 */
function dispatchPrintJobs(
	Route $route,
	Request $request,
	AuthContext $auth,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	ModulePathResolver $modulePathResolver,
	\Shipard\Api\ResolvedDataSource $resolved,
	string $language,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
): Response {
	if (!\Shipard\Api\Controller\PrintJobsController::available($tables)) {
		return Response::error('NOT_FOUND', 'Not found', 404);
	}
	$contentLength = (int) ($request->getHeader('content-length') ?? '0');
	if ($contentLength > 65536) {
		return Response::error('PAYLOAD_TOO_LARGE', 'Request body too large', 413);
	}

	$registry = \Shipard\Api\PrintDefinitionLoader::load($resolved->config, $modulePathResolver, $language);
	// Runner se staví až pro tisk záznamu — zkušební účtenka a šuplík ho
	// nepotřebují. Bez klienta render služby: úloha je ESC/POS, ne PDF.
	$renderPrint = static function (
		string $printId,
		int $recordId,
		\Shipard\Core\Prints\EscPos\PrinterProfile $profile,
	) use ($registry, $resolved, $db, $modulePathResolver): \Shipard\Core\Prints\PrintOutput {
		return \Shipard\Core\Prints\PrintRunnerFactory::create($registry, $resolved->config, $db, $modulePathResolver)
			->run($printId, $recordId, \Shipard\Core\Prints\PrintFormat::Escpos, null, $profile);
	};

	$ctrl = new \Shipard\Api\Controller\PrintJobsController(
		$registry,
		new \Shipard\Module\Core\Prints\Jobs\PrintJobService(
			$db,
			new \Shipard\Module\Core\Prints\Jobs\PrintJobRouter($db, $configRuntime),
			$registry,
			$renderPrint,
			$configRuntime,
		),
	);
	return match ($route->action) {
		'create' => $ctrl->create($request->getBody(), $auth, $tables),
		'get'    => $ctrl->get((string) $route->key, $auth),
		'result' => $ctrl->result((string) $route->key, $request->getBody(), $auth),
		default  => Response::error('INTERNAL_ERROR', "Unknown print jobs action: {$route->action}", 500),
	};
}

function dispatchHostingMail(
	Route $route,
	Request $request,
	\Shipard\Core\Database\DataSourceConnection $db,
	array $tables,
	\Shipard\Api\ResolvedDataSource $resolved,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
): Response {
	// Endpoint je exempt (auth klíčem routeru dělá kontroler); config kvůli
	// DsSecretCipher — api_token se dešifruje až do lookup odpovědi. Zdroje
	// záznamů lookupu z aktivních modulů (#191 D30).
	$ctrl = new \Shipard\Api\Controller\HostingMailController(
		$resolved->config,
		sources: \Shipard\Module\Hosting\Core\MailRouter\MailLookupSources::fromConfig($configRuntime),
	);
	return match ($route->action) {
		'lookup' => $ctrl->lookup($request, $db, $tables),
		'report' => $ctrl->report($request, $db, $tables),
		default  => Response::error('INTERNAL_ERROR', "Unknown hostingMail action: {$route->action}", 500),
	};
}

function dispatchHostingAiGateway(
	Route $route,
	Request $request,
	\Shipard\Core\Database\DataSourceConnection $db,
	array $tables,
	\Shipard\Api\ResolvedDataSource $resolved,
): Response {
	// Endpoint je exempt (auth gateway tokenem dělá kontroler) — velikost
	// body omezit už tady; limit dle kontraktu Anthropic Messages (D5).
	// Chybová odpověď v Anthropic formátu — klienti jí rozumí.
	$contentLength = (int) ($request->getHeader('content-length') ?? '0');
	if ($contentLength > 33554432) { // 32 MiB
		return \Shipard\Api\HostingAiGatewayTokenAuthenticator::anthropicError(
			'request_too_large', 'Request body too large', 413,
		);
	}
	$ctrl = new \Shipard\Api\Controller\HostingAiGatewayController($resolved->config);
	return match ($route->action) {
		'messages' => $ctrl->messages($request, $db, $tables),
		default    => Response::error('INTERNAL_ERROR', "Unknown hostingAiGateway action: {$route->action}", 500),
	};
}

function dispatchAlerts(
	Route $route,
	Request $request,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Alerts\AlertCheckRegistry $registry,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	string $language,
	?\Shipard\Core\Config\DataSourceConfig $dsConfig = null,
): Response {
	if ($registry === null) {
		return Response::error('INTERNAL_ERROR', 'AlertCheckRegistry is required for /_alerts endpoints', 500);
	}
	if ($configRuntime === null) {
		return Response::error('INTERNAL_ERROR', 'ConfigRuntime is required for /_alerts endpoints', 500);
	}

	$ctrl = new AlertsController($db, $registry, $configRuntime, $language, $dsConfig);
	return match ($route->action) {
		'registry'  => $ctrl->registry(),
		'runDue'    => $ctrl->runDue(),
		'runCheck'  => $ctrl->runCheck($route->table ?? ''),
		'snooze'    => $ctrl->snooze((int) $route->id, $request),
		'dismiss'   => $ctrl->dismiss((int) $route->id),
		'unsnooze'  => $ctrl->unsnooze((int) $route->id),
		default     => Response::error('INTERNAL_ERROR', "Unknown alerts action: {$route->action}", 500),
	};
}

function dispatchReports(
	Route $route,
	Request $request,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	ModulePathResolver $modulePathResolver,
	\Shipard\Api\ResolvedDataSource $resolved,
	string $language,
	?AuthContext $auth = null,
): Response {
	// Registry se staví lazily až tady — /_reports je jediný konzument,
	// bootstrap ostatních requestů modul scan navíc neplatí.
	$registry = \Shipard\Api\ReportDefinitionLoader::load($resolved->config, $modulePathResolver, $language);
	$runner   = new \Shipard\Core\Reports\ReportRunner(
		$registry,
		$db,
		$configRuntime,
		$resolved->config->getId(),
		$language,
		country: $resolved->config->getCountry(),
		dsConfig: $resolved->config,
	);

	$periods = new \Shipard\Core\Reports\DbFiscalPeriodProvider($db);

	// Kontext exportu (format=xlsx|csv) se staví jen pro export — katalog
	// ani JSON běh dotaz na název firmy neplatí.
	$exportContextFactory = null;
	if (($request->getQueryParams()['format'] ?? 'json') !== 'json') {
		$exportContextFactory = new \Shipard\Core\Reports\Export\ReportExportContextFactory(
			\Shipard\Core\Reports\Export\ReportExportContextFactory::resolveDataSourceName($db, $resolved->config),
			$configRuntime,
			$language,
			$periods,
		);
	}

	$ctrl = new \Shipard\Api\Controller\ReportsController(
		$registry,
		$runner,
		$periods,
		// Konstrukce bez dotazu — catalog() se na registrace ptá jen když je
		// registrovaný nějaký vatPeriod report (ten garantuje tabulky).
		new \Shipard\Core\Reports\DbReportPeriodProvider($db),
		$exportContextFactory,
		// Reporty s `adminOnly` jen správci; bez přihlášení fail-closed.
		isAdmin: $auth?->isAdmin ?? false,
	);
	return match ($route->action) {
		'catalog' => $ctrl->catalog(),
		'run'     => $ctrl->run($route->table ?? '', $request->getQueryParams()),
		default   => Response::error('INTERNAL_ERROR', "Unknown reports action: {$route->action}", 500),
	};
}

function dispatchPrints(
	Route $route,
	Request $request,
	AuthContext $auth,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	ModulePathResolver $modulePathResolver,
	\Shipard\Api\ResolvedDataSource $resolved,
	string $language,
	?ServerConfig $serverConfig,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime = null,
): Response {
	// Registry se staví lazily až tady — jazyk requestu je jen jazyk názvů
	// tisků, jazyk tisku samotného určuje runner.
	$registry = \Shipard\Api\PrintDefinitionLoader::load($resolved->config, $modulePathResolver, $language);
	$runner   = \Shipard\Core\Prints\PrintRunnerFactory::create(
		$registry,
		$resolved->config,
		$db,
		$modulePathResolver,
		$serverConfig !== null ? \Shipard\Core\Render\RenderClient::fromServerConfig($serverConfig) : null,
	);

	// Odeslání e-mailem (#90 D38) jen na zdroji dat s Odeslanou poštou;
	// služba se staví až při návrhu / odeslání, tisk ji nepotřebuje.
	$sendService = isset($tables[\Shipard\Module\Core\Mail\Sent\SentMessageStore::TABLE])
		? static fn(): \Shipard\Module\Core\Mail\Sent\RecordSendService
			=> \Shipard\Module\Core\Mail\Sent\RecordSendServiceFactory::create(
				$resolved->config, $db, $modulePathResolver, $language, $serverConfig, $tables, $registry,
			)
		: null;

	$ctrl = new \Shipard\Api\Controller\PrintsController(
		$registry,
		$runner,
		$sendService,
		\Shipard\Api\Controller\ViewerController::printLanguages($configRuntime),
	);
	return match ($route->action) {
		'run'       => $ctrl->run($route->table ?? '', (int) $route->id, $request->getQueryParams(), $auth, $tables),
		'sendDraft' => $ctrl->sendDraft($route->table ?? '', (int) $route->id, $request->getQueryParams(), $auth, $tables),
		'send'      => $ctrl->send($route->table ?? '', (int) $route->id, $request->getBody(), $auth, $tables),
		'textVariables' => $ctrl->textVariables(
			$request->getQueryParams(),
			$auth,
			$tables,
			new \Shipard\Core\Prints\Texts\PrintTextVariables(new \Shipard\Core\Prints\PrintTemplatePaths($modulePathResolver)),
			new \Shipard\Core\Prints\PrintCatalogLoader(new \Shipard\Core\Prints\PrintTemplatePaths($modulePathResolver)),
			$language,
		),
		default     => Response::error('INTERNAL_ERROR', "Unknown prints action: {$route->action}", 500),
	};
}

function dispatchSentMessages(
	Route $route,
	AuthContext $auth,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	\Shipard\Api\ResolvedDataSource $resolved,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	?ServerConfig $serverConfig,
	?ModulePathResolver $modulePathResolver = null,
): Response {
	$store = new \Shipard\Module\Core\Mail\Sent\SentMessageStore($db);
	$ctrl  = new \Shipard\Api\Controller\SentMessagesController(
		$store,
		new \Shipard\Module\Core\Mail\Sent\SentMessageTransport(
			$store,
			\Shipard\Core\Mail\MailServiceFactory::create($resolved->config, $db, $serverConfig, $modulePathResolver),
		),
		new \Shipard\Module\Core\Mail\Sent\SentMessageTransportInfo($db, $configRuntime),
		// Import ze starého systému (#104): přílohy zprávy zakládá
		// AttachmentService bez guardů — pro ostatní jsou zamčené.
		new \Shipard\Module\Core\Mail\Sent\SentMessageImportService(
			$db,
			$store,
			new \Shipard\Module\Core\Attachments\AttachmentService($db, $resolved->config->getDataSourceDir(), $tables),
			$tables,
			$configRuntime,
		),
	);
	return match ($route->action) {
		'resend' => $ctrl->resend((int) $route->id, $auth, $tables),
		'import' => $ctrl->import($auth, $_POST, \Shipard\Api\MultipartFiles::collect('attachments')),
		default  => Response::error('INTERNAL_ERROR', "Unknown sent messages action: {$route->action}", 500),
	};
}

function dispatchContentTags(
	Route $route,
	Request $request,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	string $language,
	array $tables = [],
	?\Shipard\Core\Config\DataSourceConfig $dsConfig = null,
	?\Shipard\Core\Document\DocumentRegistry $documentRegistry = null,
	?\Shipard\Core\Document\DocumentEventDispatcher $eventDispatcher = null,
): Response {
	if ($configRuntime === null) {
		return Response::error('INTERNAL_ERROR', 'ConfigRuntime is required for /_exchange/content-tags endpoints', 500);
	}

	$ctrl = new \Shipard\Api\Controller\ContentTagsController(
		$db,
		$configRuntime,
		$language,
		$dsConfig,
		$tables,
		$documentRegistry,
		$eventDispatcher,
	);
	return match ($route->action) {
		'materialize' => $ctrl->materialize($request, $auth),
		'overview'    => $ctrl->overview($auth),
		'tagItems'    => $ctrl->tagItems($request, $auth),
		default       => Response::error('INTERNAL_ERROR', "Unknown content-tags action: {$route->action}", 500),
	};
}

function dispatchSetup(
	Route $route,
	Request $request,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Alerts\AlertCheckRegistry $registry,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	ModulePathResolver $modulePathResolver,
	string $language,
	array $tables = [],
	?\Shipard\Core\Config\DataSourceConfig $dsConfig = null,
	?\Shipard\Core\Document\DocumentRegistry $documentRegistry = null,
	?\Shipard\Core\Document\DocumentEventDispatcher $eventDispatcher = null,
): Response {
	if ($registry === null) {
		return Response::error('INTERNAL_ERROR', 'AlertCheckRegistry is required for /_setup endpoints', 500);
	}
	if ($configRuntime === null) {
		return Response::error('INTERNAL_ERROR', 'ConfigRuntime is required for /_setup endpoints', 500);
	}

	$ctrl = new \Shipard\Api\Controller\SetupController(
		$db,
		$registry,
		$configRuntime,
		$language,
		$modulePathResolver,
		$dsConfig,
		$tables,
		$documentRegistry,
		$eventDispatcher,
	);
	return match ($route->action) {
		'checklist'               => $ctrl->checklist($auth),
		'parameters'              => $ctrl->saveParameters($request, $auth),
		'vatRegistrationPrefill'  => $ctrl->vatRegistrationPrefill($auth),
		'bankAccountCandidates'   => $ctrl->bankAccountCandidates($auth),
		'bridgeBankAccounts'      => $ctrl->bridgeBankAccounts($request, $auth),
		'accountingItemsOffer'    => $ctrl->accountingItemsOffer($auth),
		'generateAccountingItems' => $ctrl->generateAccountingItems($request, $auth),
		default                   => Response::error('INTERNAL_ERROR', "Unknown setup action: {$route->action}", 500),
	};
}

/** Panel „O zdroji dat" — GET /_ui/ds-about (tasks/ds-about-panel.md, Issue #41). */
function dispatchDsAbout(
	Route $route,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Core\Config\DataSourceConfig $dsConfig,
	string $language,
	array $tables = [],
): Response {
	if ($configRuntime === null) {
		return Response::error('INTERNAL_ERROR', 'ConfigRuntime is required for /_ui/ds-about', 500);
	}

	$ctrl = new \Shipard\Api\Controller\DsAboutController($db, $configRuntime, $dsConfig, $language, $tables);
	return match ($route->action) {
		'about' => $ctrl->about($auth),
		default => Response::error('INTERNAL_ERROR', "Unknown dsAbout action: {$route->action}", 500),
	};
}

/**
 * Doplňky zdroje dat — /_ui/addons… (tasks/addons-settings-page.md, #178).
 * Moduly a stránky nápovědy se čtou až po kontrole práv v controlleru
 * (closures) — anonym ani ne-admin sken stromu modulů neplatí.
 */
function dispatchAddons(
	Route $route,
	Request $request,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Core\Config\DataSourceConfig $dsConfig,
	ModulePathResolver $modulePathResolver,
	?ServerConfig $serverConfig,
	string $language,
): Response {
	$dsDir = $dsConfig->getDataSourceDir();

	$helpLinks = null;
	$ctrl = new \Shipard\Api\Controller\AddonsController(
		addonsFactory: static fn (): \Shipard\Core\Module\DataSourceAddons
			=> \Shipard\Core\Module\DataSourceAddons::forDataSource(
				$dsDir,
				$modulePathResolver,
				$serverConfig !== null
					? \Shipard\Core\Module\ModulePolicy::fromServerConfig($serverConfig)
					: \Shipard\Core\Module\ModulePolicy::none(),
			),
		changeLog: new \Shipard\Core\Module\ModuleChangeLog($db),
		lock: \Shipard\Core\Server\DataSourceUpgradeLock::forDataSource($dsDir),
		checkContextFactory: static fn (): \Shipard\Core\Module\ModuleDisableCheckContext
			=> new \Shipard\Core\Module\ModuleDisableCheckContext($db, $dsConfig, $configRuntime, $language),
		spawner: static fn (string $action, string $moduleId, int $changeId): bool
			=> (new \Shipard\Core\Module\AddonChangeSpawner($dsDir))->spawn($action, $moduleId, $changeId),
		helpLinks: static function (string $moduleId) use (&$helpLinks): array {
			$helpLinks ??= new \Shipard\Module\Core\Help\HelpLinks(\Shipard\Module\Core\Help\HelpLibrary::default());
			return $helpLinks->forModule($moduleId);
		},
		userNames: static function (array $ids) use ($db): array {
			$names = [];
			foreach ($db->fetchAll('SELECT id, full_name, login FROM core_system_users WHERE id IN %in', $ids) as $row) {
				$fullName = trim((string) ($row['full_name'] ?? ''));
				$names[(int) $row['id']] = $fullName !== '' ? $fullName : (string) $row['login'];
			}
			return $names;
		},
		language: $language,
	);

	$id = (string) $route->key;
	return match ($route->action) {
		'list'         => $ctrl->list($auth),
		'disableCheck' => $ctrl->disableCheck($auth, $id),
		'enable'       => $ctrl->enable($auth, $id),
		'disable'      => $ctrl->disable($auth, $id, $request->getBody()),
		'finish'       => $ctrl->finish($auth, $id),
		default        => Response::error('INTERNAL_ERROR', "Unknown addons action: {$route->action}", 500),
	};
}

/** Přehled firmy — GET /_ui/overview (tasks/company-overview.md, #120). */
function dispatchOverview(
	Route $route,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Core\Config\DataSourceConfig $dsConfig,
	ModulePathResolver $modulePathResolver,
	string $language,
	array $tables = [],
): Response {
	if ($configRuntime === null) {
		return Response::error('INTERNAL_ERROR', 'ConfigRuntime is required for /_ui/overview', 500);
	}

	// Kontext se staví až po kontrole práv v controlleru — ReportRunner
	// skenuje moduly (ReportDefinitionLoader), anonym to platit nemá.
	$contextFactory = static function () use ($db, $configRuntime, $dsConfig, $modulePathResolver, $language, $tables): \Shipard\Core\Overview\OverviewContext {
		$homeCurrency = (new \Shipard\Core\Settings\SettingsStore($db))->get('economy.homeCurrency');
		$registry = \Shipard\Api\ReportDefinitionLoader::load($dsConfig, $modulePathResolver, $language);
		$runner   = new \Shipard\Core\Reports\ReportRunner(
			$registry,
			$db,
			$configRuntime,
			$dsConfig->getId(),
			$language,
			country: $dsConfig->getCountry(),
			dsConfig: $dsConfig,
		);
		return new \Shipard\Core\Overview\OverviewContext(
			$db,
			$configRuntime,
			$language,
			new \DateTimeImmutable('today'),
			$runner,
			$tables,
			$dsConfig->getCountry(),
			is_string($homeCurrency) && $homeCurrency !== '' ? $homeCurrency : 'czk',
		);
	};

	$ctrl = new \Shipard\Api\Controller\OverviewController(
		\Shipard\Core\Overview\OverviewBlockRegistry::fromConfig($configRuntime),
		new \Shipard\Core\Overview\OverviewCollector(),
		$contextFactory,
	);
	return match ($route->action) {
		'index' => $ctrl->index($auth),
		default => Response::error('INTERNAL_ERROR', "Unknown overview action: {$route->action}", 500),
	};
}

/**
 * Stránky modulů skládané serverem — GET /_ui/pages/{id}[/cards/{karta}]
 * (tasks/content-pages.md, #194). Bez kompilované konfigurace registr žádnou
 * stránku nezná a endpoint odpoví 404. Akce záznamu na stránce jdou z téhož
 * registru rozšíření jako v detailu vieweru — jen aktivní moduly.
 */
function dispatchPages(
	Route $route,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	ViewerRegistry $viewerRegistry,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Core\Config\DataSourceConfig $dsConfig,
	?ServerConfig $serverConfig,
	string $language,
	array $tables = [],
	bool $readOnly = false,
): Response {
	// Kontext se staví až po kontrole práv v controlleru.
	$contextFactory = static fn (string $pageId): \Shipard\Core\Page\PageContext => new \Shipard\Core\Page\PageContext(
		$pageId,
		$db,
		$configRuntime,
		$language,
		$tables,
		$dsConfig,
		$auth->userId,
		$auth->isAdmin,
		$serverConfig,
		$viewerRegistry->uiExtensions(),
		$readOnly,
	);

	$registry = \Shipard\Core\Page\PageRegistry::fromConfig($configRuntime);
	$ctrl = new \Shipard\Api\Controller\PagesController(
		$registry,
		new \Shipard\Core\Page\PageRunner($registry),
		$contextFactory,
	);
	return match ($route->action) {
		'show'  => $ctrl->show($auth, (string) $route->key),
		'card'  => $ctrl->card($auth, (string) $route->key, (string) $route->subKey),
		default => Response::error('INTERNAL_ERROR', "Unknown pages action: {$route->action}", 500),
	};
}

/**
 * Miniaplikace — GET /_ui/mini-apps a GET|POST /_ui/mini-apps/{id}/op/{operace}
 * (tasks/mini-apps-core.md, #184 U4, U5). Bez kompilované konfigurace je
 * registr prázdný: seznam je prázdný a operace odpoví 404.
 */
function dispatchMiniApps(
	Route $route,
	Request $request,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Core\Config\DataSourceConfig $dsConfig,
	string $language,
	?\Shipard\Core\Document\DocumentRegistry $documentRegistry = null,
	array $tables = [],
	?\Shipard\Core\Document\DocumentEventDispatcher $documentEventDispatcher = null,
): Response {
	// Okamžik volání v zóně zdroje dat — ta je v API uplatněná od určení
	// zdroje dat (docs/time-zone.md). Registr dokumentů, tabulky a dispečer
	// jsou pro operace, které zakládají doklad.
	$contextFactory = static fn (string $appId): \Shipard\Core\MiniApp\MiniAppContext => new \Shipard\Core\MiniApp\MiniAppContext(
		$appId,
		$db,
		new \DateTimeImmutable(),
		$configRuntime,
		$dsConfig,
		$language,
		$auth->userId,
		$auth->isAdmin,
		$request->getRawBodyLength(),
		$documentRegistry,
		$tables,
		$documentEventDispatcher,
	);

	$registry = \Shipard\Core\MiniApp\MiniAppRegistry::fromConfig($configRuntime);
	$ctrl = new \Shipard\Api\Controller\MiniAppsController(
		$registry,
		new \Shipard\Core\MiniApp\MiniAppRunner($registry),
		$contextFactory,
	);
	return match ($route->action) {
		'index' => $ctrl->index($auth),
		'read'  => $ctrl->read($auth, $request, (string) $route->key, (string) $route->subKey),
		'write' => $ctrl->write($auth, $request, (string) $route->key, (string) $route->subKey),
		default => Response::error('INTERNAL_ERROR', "Unknown miniApps action: {$route->action}", 500),
	};
}

/**
 * Položky stavového řádku — GET /_ui/status-items (tasks/status-bar.md, #128).
 * Stav zdroje dat, přepínač cronu a ServerConfig dostává stejně jako
 * dispatchApp; bez kompilované konfigurace vrací prázdný seznam (zdroj dat
 * před ds-upgrade nesmí při pollingu dávat 500).
 */
function dispatchStatusItems(
	Route $route,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Core\Config\DataSourceConfig $dsConfig,
	?ServerConfig $serverConfig,
	string $language,
	array $tables = [],
	string $dsState = \Shipard\Core\Config\DataSourceState::ACTIVE,
	bool $cronEnabled = true,
): Response {
	// Kontext se staví až po kontrole přihlášení v controlleru.
	$contextFactory = static fn (): \Shipard\Core\Status\StatusContext => new \Shipard\Core\Status\StatusContext(
		$db,
		$configRuntime,
		$dsConfig,
		$serverConfig,
		$language,
		$dsState,
		$cronEnabled,
		$auth->userId,
		$auth->isAdmin,
		$tables,
	);

	$ctrl = new \Shipard\Api\Controller\StatusItemsController(
		\Shipard\Core\Status\StatusItemRegistry::fromConfig($configRuntime),
		new \Shipard\Core\Status\StatusItemCollector(),
		$contextFactory,
	);
	return match ($route->action) {
		'index' => $ctrl->index($auth),
		default => Response::error('INTERNAL_ERROR', "Unknown status items action: {$route->action}", 500),
	};
}

function dispatchAccbal(
	Route $route,
	Request $request,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	?\Shipard\Core\Document\JournalEventDispatcher $journalEventDispatcher,
	?\Shipard\Core\Accounting\OpenItemLookup $openItemLookup = null,
	?\Shipard\Core\Accounting\JournalContributorSet $journalContributors = null,
): Response {
	if ($configRuntime === null) {
		return Response::error('INTERNAL_ERROR', 'ConfigRuntime is required for /_accbal endpoints', 500);
	}
	if ($journalEventDispatcher === null) {
		// Bez journal dispatcheru by se po reaccountu nespustila re-derivace ledgeru.
		return Response::error('INTERNAL_ERROR', 'JournalEventDispatcher is required for /_accbal endpoints', 500);
	}

	$ctrl = new \Shipard\Api\Controller\AccbalController($db, $configRuntime, $journalEventDispatcher, $openItemLookup, $journalContributors);
	return match ($route->action) {
		'match' => $ctrl->match($request),
		default => Response::error('INTERNAL_ERROR', "Unknown accbal action: {$route->action}", 500),
	};
}

function dispatchExchange(
	Route $route,
	Request $request,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Api\ResolvedDataSource $resolved,
	\Shipard\Core\Document\DocumentRegistry $documentRegistry,
	?\Shipard\Core\Document\DocumentEventDispatcher $documentEventDispatcher = null,
	?AuthContext $auth = null,
	?\Shipard\Core\Document\JournalEventDispatcher $journalEventDispatcher = null,
	?\Shipard\Core\Accounting\JournalContributorSet $journalContributors = null,
): Response {
	if ($configRuntime === null) {
		return Response::error('INTERNAL_ERROR', 'ConfigRuntime is required for /_exchange endpoints', 500);
	}

	$applier = \Shipard\Module\Core\Exchange\Document\DocumentApplier::create(
		$db->getDibiConnection(),
		$configRuntime,
		$resolved->config,
		$documentRegistry,
		$tables,
		$documentEventDispatcher,
	);
	$personApplier = \Shipard\Module\Core\Exchange\Person\PersonApplier::create(
		$db->getDibiConnection(),
		$configRuntime,
		$resolved->config,
		$documentRegistry,
		$tables,
	);
	$itemApplier = \Shipard\Module\Core\Exchange\Item\ItemApplier::create(
		$db->getDibiConnection(),
		$configRuntime,
		$resolved->config,
		$documentRegistry,
		$tables,
		$personApplier,
	);
	$bankApplier = \Shipard\Module\Core\Exchange\Bank\BankStatementApplier::create(
		$db->getDibiConnection(),
		$configRuntime,
		$resolved->config,
		$documentRegistry,
		$tables,
		$documentEventDispatcher,
	);
	$userApplier = \Shipard\Module\Core\Exchange\User\UserApplier::create($db->getDibiConnection(), $tables);
	// Import majetku (#83 fáze 6) — jen s aktivním modulem economy.assets.
	$assetApplier = isset($tables['economy_assets_assets'])
		? \Shipard\Module\Economy\Assets\Import\AssetImportApplier::create(
			$db->getDibiConnection(),
			$configRuntime,
			$resolved->config,
			$documentRegistry,
			$tables,
		)
		: null;
	// Doplnění karty na doklady (D80) přegenerovává deník — chce účetní doménu.
	$assetDocLinks = $assetApplier !== null && isset($tables['economy_accounting_journal'])
		? new \Shipard\Module\Economy\Assets\Import\AssetDocLinkService(
			$db->getDibiConnection(),
			$configRuntime,
			$resolved->config,
			$documentRegistry,
			$journalEventDispatcher,
			$journalContributors,
		)
		: null;
	// Import zakázek (#110 D25, D26) — jen s aktivním modulem economy.workOrders.
	$workOrderApplier = isset($tables['economy_work_orders_heads'])
		? \Shipard\Module\Economy\WorkOrders\Import\WorkOrderImportApplier::create(
			$db->getDibiConnection(),
			$configRuntime,
			$resolved->config,
			$documentRegistry,
			$tables,
		)
		: null;
	// Vstup návrhu pro `applyOptions.interpret: true` (#166 D53) — ukládá
	// týmž pokynem jako endpoint bez interpretace.
	$proposal = \Shipard\Module\Core\Exchange\Document\Interpret\DocumentProposal::create(
		$db->getDibiConnection(),
		$configRuntime,
		$resolved->config,
		$documentRegistry,
		$tables,
		$documentEventDispatcher,
		$applier,
	);
	$ctrl = new ExchangeController($applier, $personApplier, $itemApplier, $bankApplier, $userApplier, $assetApplier, $assetDocLinks, $workOrderApplier, $proposal);
	$auth ??= AuthContext::anonymous();

	return match ($route->action) {
		'validate'        => $ctrl->validate($request),
		'preview'         => $ctrl->preview($request),
		'apply'            => $ctrl->apply($request),
		'interpret'       => $ctrl->interpret($request),
		'person:validate' => $ctrl->validatePerson($request),
		'person:preview'  => $ctrl->previewPerson($request),
		'person:apply'    => $ctrl->applyPerson($request),
		'item:validate'   => $ctrl->validateItem($request),
		'item:preview'    => $ctrl->previewItem($request),
		'item:apply'      => $ctrl->applyItem($request),
		'bank:validate'   => $ctrl->validateBankStatement($request),
		'bank:preview'    => $ctrl->previewBankStatement($request),
		'bank:apply'      => $ctrl->applyBankStatement($request),
		'user:validate'   => $ctrl->validateUser($request, $auth),
		'user:apply'      => $ctrl->applyUser($request, $auth),
		'asset:validate'  => $ctrl->validateAsset($request, $auth),
		'asset:apply'     => $ctrl->applyAsset($request, $auth),
		'docLinks:apply'  => $ctrl->applyAssetDocLinks($request, $auth),
		'workOrder:validate' => $ctrl->validateWorkOrder($request, $auth),
		'workOrder:apply'    => $ctrl->applyWorkOrder($request, $auth),
		default           => Response::error('INTERNAL_ERROR', "Unknown exchange action: {$route->action}", 500),
	};
}

function dispatchPersonsRegistry(
	Route $route,
	Request $request,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Api\ResolvedDataSource $resolved,
	\Shipard\Core\Document\DocumentRegistry $documentRegistry,
	?ServerConfig $serverConfig,
): Response {
	if ($configRuntime === null) {
		return Response::error('INTERNAL_ERROR', 'ConfigRuntime is required for /persons/registry endpoints', 500);
	}
	if ($serverConfig === null) {
		return Response::error('INTERNAL_ERROR', 'ServerConfig is required for /persons/registry endpoints', 500);
	}

	$client = \Shipard\Module\Base\Persons\Registry\PersonsRegistryClient::fromServerConfig($serverConfig);

	$personApplier = \Shipard\Module\Core\Exchange\Person\PersonApplier::create(
		$db->getDibiConnection(),
		$configRuntime,
		$resolved->config,
		$documentRegistry,
		$tables,
	);
	$importer = new \Shipard\Module\Base\Persons\Registry\RegistryPersonImporter(
		$client, $personApplier,
	);

	$ctrl = new PersonsRegistryController($client, $importer, $db);

	return match ($route->action) {
		'search'      => $ctrl->search($request),
		'fetchPerson' => (function () use ($ctrl, $route): Response {
			$parts = explode(':', (string) $route->table, 2);
			if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			return $ctrl->fetchPerson($parts[0], $parts[1]);
		})(),
		'import'      => $ctrl->import($request),
		default       => Response::error('INTERNAL_ERROR', "Unknown personsRegistry action: {$route->action}", 500),
	};
}

function dispatchMail(
	Route $route,
	Request $request,
	AuthContext $auth,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	\Shipard\Api\ResolvedDataSource $resolved,
	\Shipard\Core\Document\DocumentRegistry $documentRegistry,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime = null,
	?\Shipard\Core\Document\DocumentEventDispatcher $eventDispatcher = null,
): Response {
	$dsPath = $resolved->config->getDataSourceDir();

	// Lazy wiring **detekce** ISDOC (tasks/mail-isdoc-content-tags.md #81 D4):
	// MailController po commitu volá jen detect() a zprávu s platným ISDOC
	// odloží do runneru předzpracování. Import s obohacením (pipeline vč.
	// LLM eskalace, partner, titulek) staví PreprocessRunnerFactory —
	// detekce enricher ani writery nepotřebuje.
	$isdocImportFactory = static fn(): \Shipard\Module\Core\Mail\IsdocImportService =>
		new \Shipard\Module\Core\Mail\IsdocImportService(
			$db,
			new \Shipard\Module\Core\Exchange\Schema\SchemaValidator(
				\Shipard\Module\Core\Exchange\Schema\SchemaLoader::default(),
			),
			null,
			$dsPath,
		);

	// Spawn runneru AI analýzy po commitu příjmu / nahrání (#85 D14) —
	// wiring jen tady: testy stavějí controller bez něj (žádné placené běhy).
	$analysisSpawner = new \Shipard\Module\Core\Mail\Analysis\AnalysisSpawner($dsPath);
	$ctrl = new MailController(
		$db, $dsPath, $tables, $documentRegistry, $configRuntime, $resolved->config,
		$isdocImportFactory, null, $eventDispatcher,
		static function (int $messageId) use ($analysisSpawner): void {
			$analysisSpawner->spawn($messageId);
		},
	);
	return match ($route->action) {
		'receiveIncoming'   => $ctrl->receiveIncoming($auth, $request),
		'importMessage'     => $ctrl->importMessage($auth, $request),
		'uploadMessages'    => $ctrl->uploadMessages($auth, $request),
		'archiveInformational' => $ctrl->archiveInformational($auth),
		'restoreArchived'   => $ctrl->restoreArchived($auth, $request),
		'setSenderPassword' => $ctrl->setSenderPassword($auth, $request, (int) $route->id),
		'senderAddresses'   => $ctrl->senderAddresses($auth),
		default             => Response::error('INTERNAL_ERROR', "Unknown mail action: {$route->action}", 500),
	};
}

function dispatchSenderRules(
	Route $route,
	Request $request,
	AuthContext $auth,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	\Shipard\Api\ResolvedDataSource $resolved,
	\Shipard\Core\Document\DocumentRegistry $documentRegistry,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime = null,
	?\Shipard\Core\Document\DocumentEventDispatcher $documentEventDispatcher = null,
): Response {
	$ctrl = new \Shipard\Api\Controller\SenderRulesController(
		$db, $tables, $documentRegistry, $configRuntime, $resolved->config, $documentEventDispatcher,
	);
	return match ($route->action) {
		'confirmRule'     => $ctrl->confirmRule($auth, (int) $route->id),
		'rejectRule'      => $ctrl->rejectRule($auth, (int) $route->id),
		'undoAutoArchive' => $ctrl->undoAutoArchive($auth, $request),
		default           => Response::error('INTERNAL_ERROR', "Unknown senderRules action: {$route->action}", 500),
	};
}

function dispatchRegistry(
	Route $route,
	Request $request,
	AuthContext $auth,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	\Shipard\Api\ResolvedDataSource $resolved,
	\Shipard\Core\Document\DocumentRegistry $documentRegistry,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime = null,
): Response {
	$attachments = new \Shipard\Module\Core\Attachments\AttachmentService(
		$db,
		$resolved->config->getDataSourceDir(),
		$tables,
	);
	$service = new \Shipard\Module\Base\Registry\FileFromMessageService(
		$db,
		$documentRegistry,
		$attachments,
		$configRuntime,
	);
	$importService = new \Shipard\Module\Base\Registry\RegistryImportService(
		$db,
		$documentRegistry,
		$tables['base_registry_documents'] ?? null,
		$configRuntime,
	);
	$ctrl = new \Shipard\Api\Controller\RegistryController(
		$service,
		new \Shipard\Module\Base\Registry\ExtractedTextFiller($db, $attachments),
		$db,
		$importService,
	);
	return match ($route->action) {
		'import'      => $ctrl->import($auth, $request),
		'fromMessage' => $ctrl->fromMessage($auth, (int) $route->id),
		'extractText' => $ctrl->extractText($auth, (int) $route->id),
		default       => Response::error('INTERNAL_ERROR', "Unknown registry action: {$route->action}", 500),
	};
}

function dispatchAnalysis(
	Route $route,
	Request $request,
	AuthContext $auth,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Api\ResolvedDataSource $resolved,
	\Shipard\Core\Document\DocumentRegistry $documentRegistry,
	?\Shipard\Core\Document\DocumentEventDispatcher $documentEventDispatcher = null,
): Response {
	$dsPath = $resolved->config->getDataSourceDir();

	// Exchange wiring: SchemaValidator + vstup návrhu (DocumentProposal) pro
	// preview / apply návrhu. Obojí chce ConfigRuntime; bez kompilované konfigurace
	// se degraduje (controller vrátí chybu nastavení místo pádu).
	$schemaValidator = new \Shipard\Module\Core\Exchange\Schema\SchemaValidator(
		\Shipard\Module\Core\Exchange\Schema\SchemaLoader::default(),
	);
	$applier = $configRuntime !== null
		? \Shipard\Module\Core\Exchange\Document\Interpret\DocumentProposal::create(
			$db->getDibiConnection(),
			$configRuntime,
			$resolved->config,
			$documentRegistry,
			$tables,
			$documentEventDispatcher,
		)
		: null;
	// Obohacení řádků — pipeline Vrstvy 0 (historie) + Vrstvy 2 (obsahová
	// eskalace); stejná degradace jako applier (bez ConfigRuntime se
	// enrichment přeskočí).
	$enricher = $configRuntime !== null
		? \Shipard\Module\Core\Exchange\Enrich\RowEnrichmentPipeline::create($db, $configRuntime, $resolved->config)
		: null;

	// Spawn runneru AI analýzy po reanalýze (#85 D14) — wiring jen tady.
	$analysisSpawner = new \Shipard\Module\Core\Mail\Analysis\AnalysisSpawner($dsPath);
	$ctrl = new AnalysisController(
		$db, $resolved->config, $dsPath, $tables, $documentRegistry,
		$schemaValidator, $applier, $configRuntime, $documentEventDispatcher,
		$enricher,
		static function (int $messageId) use ($analysisSpawner): void {
			$analysisSpawner->spawn($messageId);
		},
		resolveLanguage($request, $resolved->config),
	);
	return match ($route->action) {
		'reanalyze'         => $ctrl->reanalyze($auth, $request, (int) $route->id),
		'applyMessage'      => $ctrl->applyMessage($auth, $request, (int) $route->id),
		'unapplyMessage'    => $ctrl->unapplyMessage($auth, $request, (int) $route->id),
		'rejectMessage'     => $ctrl->rejectMessage($auth, $request, (int) $route->id),
		'previewMessage'    => $ctrl->previewMessage($auth, $request, (int) $route->id),
		'saveDecisions'     => $ctrl->saveDecisions($auth, $request, (int) $route->id),
		default             => Response::error('INTERNAL_ERROR', "Unknown analysis action: {$route->action}", 500),
	};
}

function dispatchAuth(
	string $action,
	Request $request,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	\Shipard\Api\ResolvedDataSource $resolved,
): Response {
	if (str_starts_with($action, 'oidc')) {
		$oidc = new \Shipard\Api\Controller\OidcController($resolved->config, $resolved->isPathAddressed());
		return match ($action) {
			'oidcStart'    => $oidc->start($request, $db),
			'oidcCallback' => $oidc->callback($request, $db),
			'oidcExchange' => $oidc->exchange($request, $db),
			'oidcLinkStart' => $oidc->linkStart($request, $db),
			'oidcLinkPending' => $oidc->linkPending($request, $db),
			'oidcLinkConfirm' => $oidc->linkConfirm($request, $db),
			'oidcLinkCancel'  => $oidc->linkCancel($request, $db),
			default        => Response::error('INTERNAL_ERROR', "Unknown auth action: {$action}", 500),
		};
	}

	$ctrl = new AuthController();
	return match ($action) {
		'login'   => $ctrl->login($request, $db, $resolved->config->getAuthPolicy()),
		'refresh' => $ctrl->refresh($request, $auth, $db),
		'logout'  => $ctrl->logout($request, $auth, $db),
		default   => Response::error('INTERNAL_ERROR', "Unknown auth action: {$action}", 500),
	};
}

function dispatchPassword(
	Route $route,
	Request $request,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	\Shipard\Api\ResolvedDataSource $resolved,
): Response {
	$ctrl = new \Shipard\Api\Controller\PasswordController($resolved->config, $resolved->isPathAddressed());
	return match ($route->action) {
		'forgot'               => $ctrl->forgot($request, $db),
		'reset'                => $ctrl->reset($request, $db),
		'tokenInfo'            => $ctrl->tokenInfo($request, $db),
		'change'               => $ctrl->change($request, $auth, $db),
		'invite'               => $ctrl->invite($request, $auth, $db, (int) $route->id),
		'sessions'             => $ctrl->sessions($request, $auth, $db),
		'sessionDelete'        => $ctrl->sessionDelete($request, $auth, $db, (int) $route->id),
		'sessionsRevokeOthers' => $ctrl->sessionsRevokeOthers($request, $auth, $db),
		default                => Response::error('INTERNAL_ERROR', "Unknown password action: {$route->action}", 500),
	};
}

function dispatchAttachment(
	Route $route,
	Request $request,
	AuthContext $auth,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	\Shipard\Api\ResolvedDataSource $resolved,
	ModulePathResolver $modulePathResolver,
): Response {
	$dsPath = $resolved->config->getDataSourceDir();
	// Guardy příloh (#55 X16) — chrání soubory vázané na nevratný stav
	// záznamu (podané tvrzení DPH). Jinde než v API se nenačítají: CLI
	// a seedery s přílohami pracují záměrně bez omezení.
	$guards = \Shipard\Api\AttachmentGuardLoader::load($resolved->config, $modulePathResolver);
	$ctrl   = new AttachmentController($db, $dsPath, $tables, $guards);
	return match ($route->action) {
		'upload'    => $ctrl->upload($auth),
		'download'  => $ctrl->download((int) $route->id, $request),
		'thumbnail' => $ctrl->thumbnail((int) $route->id, $request),
		'list'      => $ctrl->list($request),
		'patch'     => $ctrl->patch((int) $route->id, $request),
		'delete'    => $ctrl->delete((int) $route->id),
		'restore'   => $ctrl->restore((int) $route->id),
		default     => Response::error('INTERNAL_ERROR', "Unknown attachment action: {$route->action}", 500),
	};
}

function dispatchChat(
	Route $route,
	Request $request,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	array $tables = [],
	?\Shipard\Core\Config\ConfigRuntime $configRuntime = null,
	?\Shipard\Api\ResolvedDataSource $resolved = null,
	?\Shipard\Core\Document\DocumentRegistry $documentRegistry = null,
	?string $language = null,
	?\Shipard\Core\Alerts\AlertCheckRegistry $alertCheckRegistry = null,
	?ModulePathResolver $modulePathResolver = null,
): Response {
	$registry = $resolved !== null
		? buildMcpRegistry($db, $tables, $configRuntime, $resolved, $documentRegistry ?? new \Shipard\Core\Document\DocumentRegistry(), $language, $alertCheckRegistry, $modulePathResolver)
		: null;
	$ctrl = new ChatController($db, $configRuntime, $resolved?->config, new AnthropicLlmClient(\Shipard\Core\Ai\ModelCatalog::fromConfig($configRuntime)), $tables, $registry);
	return match ($route->action) {
		'list'        => $ctrl->list($auth, $request),
		'create'      => $ctrl->create($auth, $request),
		'show'        => $ctrl->show($auth, (int) $route->id),
		'rename'      => $ctrl->rename($auth, (int) $route->id, $request),
		'delete'      => $ctrl->delete($auth, (int) $route->id),
		'sendMessage' => $ctrl->sendMessage($auth, (int) $route->id, $request),
		default       => Response::error('INTERNAL_ERROR', "Unknown chat action: {$route->action}", 500),
	};
}

function dispatchCrud(
	Route $route,
	Request $request,
	AuthContext $auth,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime = null,
	?\Shipard\Core\Document\DocumentRegistry $documentRegistry = null,
): Response {
	$ctrl  = new CrudController($db, $tables, $configRuntime, $auth, $documentRegistry);
	$table = $route->table ?? '';
	$id    = $route->id;
	return match ($route->action) {
		'list'            => $ctrl->list($table, $request),
		'show'            => $ctrl->show($table, (int) $id, $request),
		'create'          => $ctrl->create($table, $request),
		'update'          => $ctrl->update($table, (int) $id, $request),
		'patch'           => $ctrl->patch($table, (int) $id, $request),
		'delete'          => $ctrl->delete($table, (int) $id),
		'docStateOptions' => $ctrl->docStateOptions($table, (int) $id),
		default           => Response::error('INTERNAL_ERROR', "Unknown CRUD action: {$route->action}", 500),
	};
}

function dispatchMeta(string $action, ?string $tableName, array $tables, string $language): Response
{
	$ctrl = new MetaController();
	return match ($action) {
		'tables' => $ctrl->tables($tables, $language),
		'table'  => $ctrl->table((string) $tableName, $tables, $language),
		default  => Response::error('INTERNAL_ERROR', "Unknown meta action: {$action}", 500),
	};
}

function dispatchUi(
	string $action,
	\Shipard\Core\Config\DataSourceConfig $config,
	ModulePathResolver $modulePathResolver,
	string $language,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime = null,
	?\Shipard\Core\Database\DataSourceConnection $db = null,
	?AuthContext $auth = null,
	array $tables = [],
	bool $readOnly = false,
): Response {
	$ctrl = new NavigationController();
	return match ($action) {
		// $db jen pro app navigaci — navigation providery (data-driven položky);
		// settings/account navigace jde přes SettingsController bez providerů.
		// $auth + $tables: ne-adminovi se strom ořezává (adminOnly, D4).
		'navigation' => $ctrl->navigation($config, $modulePathResolver, $language, $configRuntime, $db, $auth, $tables, $readOnly),
		default      => Response::error('INTERNAL_ERROR', "Unknown UI action: {$action}", 500),
	};
}

function dispatchDashboard(
	Route $route,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	string $language,
	?\Shipard\Core\Config\DataSourceConfig $dsConfig = null,
	?\Shipard\Core\Alerts\AlertCheckRegistry $alertCheckRegistry = null,
	array $tables = [],
	?AuthContext $auth = null,
	?Request $request = null,
	bool $readOnly = false,
): Response {
	$ctrl = new DashboardController();
	// Sekční filtr karet (?section=, UI shells Fáze 5) — jen akce index.
	$section = $request !== null ? ($request->getQueryParams()['section'] ?? null) : null;
	return match ($route->action) {
		'index'         => $ctrl->dashboard($db, $configRuntime, $language, $alertCheckRegistry, $tables, $auth, $section !== null ? (string) $section : null, $readOnly),
		'sectionBadges' => $ctrl->sectionBadges($db, $configRuntime, $language, $alertCheckRegistry, $tables),
		'summary' => $ctrl->summary(
			$db,
			new \Shipard\Core\Dashboard\DashboardSummaryService(
				$db,
				new AnthropicLlmClient(\Shipard\Core\Ai\ModelCatalog::fromConfig($configRuntime)),
				new \Shipard\Core\Ai\AiFunctionResolver($db, $configRuntime, $dsConfig),
			),
			$configRuntime,
			$language,
			$alertCheckRegistry,
			$tables,
		),
		default   => Response::error('INTERNAL_ERROR', "Unknown dashboard action: {$route->action}", 500),
	};
}

function dispatchSettings(
	Route $route,
	Request $request,
	AuthContext $auth,
	\Shipard\Core\Config\DataSourceConfig $config,
	ModulePathResolver $modulePathResolver,
	string $language,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	\Shipard\Core\Database\DataSourceConnection $db,
	array $tables = [],
): Response {
	$ctrl = new SettingsController();
	return match ($route->action) {
		'navigation'        => $ctrl->navigation($config, $modulePathResolver, $language, $configRuntime, 'settings', $auth, $tables, $db),
		'accountNavigation' => $ctrl->navigation($config, $modulePathResolver, $language, $configRuntime, 'account', $auth, $tables, $db),
		'page'              => $ctrl->page((string) $route->table, $config, $modulePathResolver, $language, $auth, $db),
		'savePage'          => $ctrl->savePage((string) $route->table, $request, $config, $modulePathResolver, $auth, $db),
		default             => Response::error('INTERNAL_ERROR', "Unknown settings action: {$route->action}", 500),
	};
}

/**
 * @param array<string, \Shipard\Core\Database\TableDefinition> $tables
 */
function dispatchApp(
	Route $route,
	AuthContext $auth,
	\Shipard\Core\Database\DataSourceConnection $db,
	\Shipard\Core\Config\DataSourceConfig $config,
	array $tables = [],
	bool $pathAddressed = false,
	string $dsState = \Shipard\Core\Config\DataSourceState::ACTIVE,
	?ServerConfig $serverConfig = null,
	bool $cronEnabled = true,
): Response {
	$ctrl = new \Shipard\Api\Controller\AppController(
		$db, $config, $tables,
		// Výsledná pojistka zdroje dat — server a zpřísnění ze zdroje dat (#191 D32).
		\Shipard\Core\Mail\MailSafetyConfig::forDataSource(
			\Shipard\Core\Mail\MailSafetyConfig::forServer($serverConfig),
			$config,
		),
	);
	// Stav „Kopie reálných dat“ (#126 D12): jen na serveru v režimu
	// development (ServerConfig, ne $pathAddressed — ten je adresování cestou)
	// u třídy realCopy vč. výchozí; v produkci nikdy. Jen boolean (U5).
	// Podmínku sdílí s položkou stavového řádku (#128).
	$realCopy = \Shipard\Core\Config\DataClass::showsRealCopy($serverConfig, $config);
	$slot = (string) $route->table;
	return match ($route->action) {
		'info'           => $ctrl->info($dsState, $cronEnabled, $realCopy),
		'manifest'       => $ctrl->manifest($pathAddressed),
		'brandingGet'    => $ctrl->brandingGet($slot),
		'brandingUpload' => $ctrl->brandingUpload($slot, $auth),
		'brandingDelete' => $ctrl->brandingDelete($slot, $auth),
		'avatarGet'      => $ctrl->avatarGet($auth),
		'avatarUpload'   => $ctrl->avatarUpload($auth),
		'avatarDelete'   => $ctrl->avatarDelete($auth),
		default          => Response::error('INTERNAL_ERROR', "Unknown app action: {$route->action}", 500),
	};
}

function dispatchViewer(
	Route $route,
	Request $request,
	AuthContext $auth,
	ViewerRegistry $registry,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	?\Shipard\Core\Config\ConfigRuntime $config = null,
	string $language = 'en',
	?\Shipard\Core\Document\DocumentRegistry $documentRegistry = null,
	?\Shipard\Core\Config\DataSourceConfig $dsConfig = null,
	?ModulePathResolver $modulePathResolver = null,
	?ServerConfig $serverConfig = null,
	bool $readOnly = false,
): Response {
	$ctrl     = new ViewerController();
	$viewerId = $route->table ?? '';

	// Registr tisků jen pro detail — akce Tisk se nabízí podle deklarací;
	// meta a rows modul scan navíc neplatí.
	$prints = null;
	if ($route->action === 'detail' && $dsConfig !== null && $modulePathResolver !== null) {
		$prints = \Shipard\Api\PrintDefinitionLoader::load($dsConfig, $modulePathResolver, $language);
	}

	return match ($route->action) {
		'meta'   => $ctrl->meta($viewerId, $auth, $registry, $tables, $db, $config, $language),
		'rows'   => $ctrl->rows($viewerId, $request, $auth, $registry, $tables, $db, $config, $language, $readOnly),
		'row'    => $ctrl->row($viewerId, (int) $route->id, $request, $auth, $registry, $tables, $db, $config, $language, $readOnly),
		'detail' => $ctrl->detail($viewerId, (int) $route->id, $auth, $registry, $tables, $db, $config, $language, $documentRegistry, $dsConfig, $prints, $serverConfig),
		default  => Response::error('INTERNAL_ERROR', "Unknown viewer action: {$route->action}", 500),
	};
}

function dispatchForm(
	Route $route,
	Request $request,
	AuthContext $auth,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	FormRegistry $formRegistry,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
	ModulePathResolver $modulePathResolver,
	?\Shipard\Core\Document\DocumentRegistry $documentRegistry = null,
	string $language = 'en',
	?\Shipard\Core\Config\DataSourceConfig $dsConfig = null,
	?LookupRegistry $lookupRegistry = null,
	?\Shipard\Core\Document\DocumentEventDispatcher $eventDispatcher = null,
): Response {
	$ctrl  = new FormController();
	$table = $route->table ?? '';

	// New-record prefill from per-type viewer (e.g. doc_type=invno) arrives
	// as ?defaults[<key>]=<value>. Only forwarded to meta — save/recalculate
	// receive the merged data via JSON body.
	$queryDefaults = [];
	if ($route->action === 'meta' && $route->id === null) {
		$qp = $request->getQueryParams();
		if (isset($qp['defaults']) && is_array($qp['defaults'])) {
			foreach ($qp['defaults'] as $k => $v) {
				if (is_string($k) && $k !== '' && (is_string($v) || is_numeric($v) || is_bool($v))) {
					$queryDefaults[$k] = $v;
				}
			}
		}
	}

	$lookupReg = $lookupRegistry ?? new LookupRegistry();
	return match ($route->action) {
		'meta'        => $ctrl->meta($table, $route->id, $tables, $db, $formRegistry, $configRuntime, $lookupReg, $modulePathResolver, $language, $queryDefaults, $auth, $documentRegistry),
		'attachmentPreview' => $ctrl->attachmentPreview($table, (int) $route->id, $tables, $db, $formRegistry, $configRuntime, $language, $auth),
		'save'        => $ctrl->save($table, $route->id, $request, $tables, $db, $configRuntime, $formRegistry, $modulePathResolver, $lookupReg, $language, $documentRegistry, $dsConfig, $auth, $eventDispatcher),
		'recalculate' => $ctrl->recalculate($table, $request, $tables, $db, $formRegistry, $configRuntime, $lookupReg, $modulePathResolver, $language, $auth, $documentRegistry),
		'subtable'     => $ctrl->subtable($table, $route->key, $route->id, $tables, $db, $formRegistry, $configRuntime, $auth),
		'subtableMove' => $ctrl->subtableMove($table, $route->key, $route->id, $request, $tables, $db, $formRegistry, $configRuntime, $auth, $documentRegistry),
		'subtableDelete' => $ctrl->subtableDelete($table, $route->key, $route->id, $request, $tables, $db, $formRegistry, $configRuntime, $documentRegistry, $dsConfig, $eventDispatcher, $auth),
		default       => Response::error('INTERNAL_ERROR', "Unknown form action: {$route->action}", 500),
	};
}

function dispatchLookup(
	Route $route,
	Request $request,
	AuthContext $auth,
	array $tables,
	\Shipard\Core\Database\DataSourceConnection $db,
	LookupRegistry $lookupRegistry,
	?\Shipard\Core\Config\ConfigRuntime $configRuntime,
): Response {
	$ctrl  = new \Shipard\Api\Controller\LookupController();
	$table = $route->table ?? '';
	return match ($route->action) {
		'search'  => $ctrl->search($table, $request, $auth, $tables, $db, $lookupRegistry, $configRuntime),
		'resolve' => $ctrl->resolve($table, $request, $auth, $tables, $db, $lookupRegistry, $configRuntime),
		'createDefaults' => $ctrl->createDefaults($table, $request, $auth, $tables, $db, $lookupRegistry, $configRuntime),
		default   => Response::error('INTERNAL_ERROR', "Unknown lookup action: {$route->action}", 500),
	};
}
