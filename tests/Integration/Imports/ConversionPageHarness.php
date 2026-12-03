<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Core\Module\ModuleUiExtensions;
use Shipard\Core\Page\PageContext;
use Shipard\Core\Page\PageContract;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Transport\ImportTransports;
use Shipard\Module\Imports\Core\Ui\ConversionPage;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\TestTransport;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Stránka Převod dat v testech nad `ImportMapsTestCase` (#185 D95–D100):
 * staví ji nad konfigurací zdroje dat doplněnou o konektor a přenos testu,
 * se skutečnými akcemi záznamu doplňku, a vrací ji po kontrole kontraktu
 * stránek — tak, jak ji dostane klient.
 */
trait ConversionPageHarness
{
    private ?ConfigRuntime $pageConfig = null;
    /** @var iterable<mixed>|null resolvované moduly zdroje dat */
    private static ?iterable $pageModules = null;

    /** Konfigurace zdroje dat s konektorem a přenosem testu — akce záznamu si je berou z ní. */
    private function pageConfig(): ConfigRuntime
    {
        if ($this->pageConfig === null) {
            $compiled = ConfigRuntime::load($this->realDsPath, 'cs');
            $items = (new \ReflectionProperty(ConfigRuntime::class, 'items'))->getValue($compiled);
            $items[ImportConnectors::CFG_ITEM] = [TestSystemConnector::KIND => ['class' => TestSystemConnector::class]]
                + (array) ($items[ImportConnectors::CFG_ITEM] ?? []);
            $items[ImportTransports::CFG_ITEM] = [TestTransport::TYPE => ['class' => TestTransport::class]]
                + (array) ($items[ImportTransports::CFG_ITEM] ?? []);
            $this->pageConfig = ConfigRuntimeFactory::fromItems($items);
        }
        return $this->pageConfig;
    }

    private function pageContext(bool $admin = true, ?DataSourceConfig $dsConfig = null): PageContext
    {
        $errors = [];
        self::$pageModules ??= ModuleResolver::resolve(
            ModuleLoader::loadAllModules(new ModulePathResolver([dirname(__DIR__, 3) . '/modules'])),
            $this->dsConfig->getModules(),
            $errors,
        );
        return new PageContext(
            ConversionPage::PAGE_ID,
            $this->db,
            $this->pageConfig(),
            'cs',
            $this->tables,
            $dsConfig ?? $this->dsConfig,
            7,
            $admin,
            null,
            // Nový registr na každé sestavení jako v požadavku — akce plánu si stav pamatují.
            ModuleUiExtensions::fromModules(self::$pageModules),
        );
    }

    /** Stránka s evidencí úloh, konektory a plniči testu (`null` = jak je má zdroj dat). */
    private function conversionPage(?JobLog $jobs = null, ?ImportConnectors $connectors = null, ?StandardFills $fills = null): ConversionPage
    {
        return new class ($jobs, $connectors, $fills) extends ConversionPage {
            public function __construct(
                private readonly ?JobLog $testJobs,
                private readonly ?ImportConnectors $registry,
                private readonly ?StandardFills $testFills,
            ) {
            }

            protected function jobs(PageContext $ctx): JobLog
            {
                return $this->testJobs ?? parent::jobs($ctx);
            }

            protected function connectors(PageContext $ctx): ImportConnectors
            {
                return $this->registry ?? parent::connectors($ctx);
            }

            protected function fills(PageContext $ctx): ?StandardFills
            {
                return $this->testFills ?? parent::fills($ctx);
            }
        };
    }

    /** @return array<string, mixed> stránka, jak ji dostane klient (po kontrole kontraktu) */
    private function buildPage(
        ?JobLog $jobs = null,
        ?ImportConnectors $connectors = null,
        bool $admin = true,
        ?StandardFills $fills = null,
        ?DataSourceConfig $dsConfig = null,
    ): array {
        return PageContract::result($this->conversionPage($jobs, $connectors, $fills)->build($this->pageContext($admin, $dsConfig)));
    }

    /** @return array<string, mixed> hláška „Další krok“ — první hláška stránky */
    private function pageNextStep(
        ?JobLog $jobs = null,
        ?ImportConnectors $connectors = null,
        ?StandardFills $fills = null,
        ?DataSourceConfig $dsConfig = null,
    ): array {
        return $this->buildPage($jobs, $connectors, true, $fills, $dsConfig)['notices'][0];
    }

    /** @return list<string> texty hlášek stránky za „Dalším krokem“ */
    private function pageNotices(?ImportConnectors $connectors = null, ?StandardFills $fills = null): array
    {
        return array_column(array_slice($this->buildPage(null, $connectors, true, $fills)['notices'], 1), 'text');
    }

    /** @return array<string, array<string, mixed>> položky těla karty kroku podle id oblasti */
    private function pageItems(string $cardId, ?ImportConnectors $connectors = null, ?StandardFills $fills = null): array
    {
        $body = $this->conversionPage(null, $connectors, $fills)->cardBody($this->pageContext(), $cardId);
        $this->assertNotNull($body, "tělo karty {$cardId}");
        return array_column(PageContract::cardBody($body)['items'], null, 'id');
    }
}
