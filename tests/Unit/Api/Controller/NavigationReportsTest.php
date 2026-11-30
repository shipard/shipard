<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Api\Controller;

use PHPUnit\Framework\TestCase;
use Shipard\Api\AuthContext;
use Shipard\Api\Controller\NavigationController;
use Shipard\Api\ReportDefinitionLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Utils\JsoncParser;

/**
 * Skupina Reporty v hlavní navigaci (Fáze 3, docs/reports.md D10) — report
 * deklarace s navSection se seskupí do `{id: 'reports:<sekce>', children:
 * [...]}` v cílové sekci; child je panel leaf s panelParams.reportId. Id
 * skupiny nese sekci, protože reporty žijí ve víc sekcích. Reálné moduly
 * z modules/, cfgItem mockovaný (vzor NavigationControllerTest).
 */
class NavigationReportsTest extends TestCase
{
    private string $dsDir;
    private ModulePathResolver $resolver;
    private NavigationController $ctrl;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shpd_navrep_' . uniqid('', true);
        mkdir($this->dsDir . '/config', 0755, true);
        $this->resolver = new ModulePathResolver([dirname(__DIR__, 4) . '/modules']);
        $this->ctrl     = new NavigationController();
        ErrorLogger::resetForTesting();
        ErrorLogger::setLogPath($this->dsDir . '/test.log');
    }

    protected function tearDown(): void
    {
        ErrorLogger::resetForTesting();
        @unlink($this->dsDir . '/test.log');
        @unlink($this->dsDir . '/config/main.json');
        @rmdir($this->dsDir . '/config');
        @rmdir($this->dsDir);
    }

    // --- helpers ---

    /** @param list<string> $modules */
    private function config(array $modules = ['install.base']): DataSourceConfig
    {
        file_put_contents($this->dsDir . '/config/main.json', json_encode([
            'id'            => 'test-test-test-test',
            'name'          => 'Testovací firma',
            'database_name' => 'x',
            'database_user' => 'x',
            'created'       => '2026-01-01T00:00:00+00:00',
            'modules'       => $modules,
        ]));
        return new DataSourceConfig($this->dsDir);
    }

    private function configRuntime(string $language): ConfigRuntime
    {
        $raw       = JsoncParser::parseFile(dirname(__DIR__, 4) . '/modules/install/base/config/navSections.jsonc');
        $localized = ConfigLocalizer::localize($raw, $language);

        $cfg = $this->createMock(ConfigRuntime::class);
        $cfg->method('cfgItem')->willReturnCallback(
            fn(string $id) => $id === 'global.navSections' ? $localized : null,
        );
        return $cfg;
    }

    /**
     * @param list<string> $modules
     * @return array<int, array> the navigation tree
     */
    private function tree(string $language = 'cs', ?AuthContext $auth = null, array $modules = ['install.base']): array
    {
        $resp = $this->ctrl->navigation(
            $this->config($modules),
            $this->resolver,
            $language,
            $this->configRuntime($language),
            null,
            $auth ?? new AuthContext(isAuthenticated: true, userId: 1, isAdmin: true),
            [],
        );
        return $resp->getPayload()['data'];
    }

    private function reportsGroup(array $tree, string $section = 'accounting'): ?array
    {
        foreach ($tree as $node) {
            if (($node['id'] ?? null) !== $section) {
                continue;
            }
            foreach ($node['children'] as $child) {
                if (($child['id'] ?? null) === 'reports:' . $section) {
                    return $child;
                }
            }
        }
        return null;
    }

    /** Uzel stromu podle id, kdekoli v něm. */
    private function findNode(array $nodes, string $id): ?array
    {
        foreach ($nodes as $node) {
            if (($node['id'] ?? null) === $id) {
                return $node;
            }
            $found = $this->findNode($node['children'] ?? [], $id);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    // --- tests ---

    /**
     * Převodní můstek účtů (#185 D43): report doplňku `imports.core` jen se
     * zapnutým doplňkem a — protože je `adminOnly` — jen správci.
     */
    public function testAccountBridgeReportNeedsTheAddonAndAnAdministrator(): void
    {
        $withAddon = ['install.base', 'imports.core'];
        $user = new AuthContext(isAuthenticated: true, userId: 2, isAdmin: false);

        // Katalog deklarací: bez doplňku report neexistuje.
        $bridge = 'imports.core.accountBridge';
        $this->assertNull(ReportDefinitionLoader::load($this->config(), $this->resolver, 'cs')->get($bridge));
        $definition = ReportDefinitionLoader::load($this->config($withAddon), $this->resolver, 'cs')->get($bridge);
        $this->assertNotNull($definition);
        $this->assertSame('Převodní můstek účtů', $definition->name);
        $this->assertTrue($definition->adminOnly);

        // Navigace: správce se zapnutým doplňkem ho má ve skupině Reporty sekce Import dat.
        $this->assertNull($this->findNode($this->tree(), 'reports:imports'));
        $group = $this->findNode($this->tree('cs', null, $withAddon), 'reports:imports');
        $this->assertNotNull($group);
        $this->assertSame(['report:' . $bridge], array_column($group['children'], 'id'));
        $this->assertSame(['Převodní můstek účtů'], array_column($group['children'], 'label'));

        // Ne-správce skupinu nevidí vůbec; ostatní reporty mu zůstávají.
        $tree = $this->tree('cs', $user, $withAddon);
        $this->assertNull($this->findNode($tree, 'reports:imports'));
        $this->assertNull($this->findNode($tree, 'report:' . $bridge));
        $this->assertNotNull($this->findNode($tree, 'reports:accounting'));
    }

    public function testAccountingSectionContainsReportsGroup(): void
    {
        $group = $this->reportsGroup($this->tree());

        $this->assertNotNull($group, 'accounting section must contain the reports group');
        $this->assertSame('Reporty', $group['label']);
        $this->assertArrayNotHasKey('_section', $group);
        $this->assertArrayNotHasKey('_order', $group);

        // Reporty v pořadí dle navOrder (účetní 60–62, DPH 70–72).
        $this->assertSame(
            [
                'report:economy.accounting.generalLedger',
                'report:economy.accounting.profitLoss',
                'report:economy.accounting.balanceSheet',
                'report:economy.vat.returnLive',
                'report:economy.vat.controlStatementLive',
                'report:economy.vat.recapitulativeStatementLive',
            ],
            array_column($group['children'], 'id'),
        );
        $this->assertSame(
            [
                'Hlavní kniha', 'Výsledovka', 'Rozvaha',
                'Přiznání k DPH — živě', 'Kontrolní hlášení — živě', 'Souhrnné hlášení — živě',
            ],
            array_column($group['children'], 'label'),
        );

        foreach ($group['children'] as $child) {
            $this->assertSame('panel', $child['type']);
            $this->assertSame('reports', $child['panelId']);
            $this->assertSame('chart', $child['icon']);
            $this->assertSame(
                str_replace('report:', '', $child['id']),
                $child['panelParams']['reportId'],
            );
        }
    }

    public function testReportsGroupLocalizedEn(): void
    {
        $group = $this->reportsGroup($this->tree('en'));

        $this->assertNotNull($group);
        $this->assertSame('Reports', $group['label']);
        $this->assertSame(
            [
                'General ledger', 'Profit and loss', 'Balance sheet',
                'VAT return (live)', 'VAT control statement (live)', 'Recapitulative statement (live)',
            ],
            array_column($group['children'], 'label'),
        );
    }

    public function testReportsGroupVisibleToNonAdmin(): void
    {
        // Reporty čtou deník — žádné adminOnly, ne-admin je vidět musí.
        $group = $this->reportsGroup($this->tree('cs', new AuthContext(isAuthenticated: true, userId: 2, isAdmin: false)));

        $this->assertNotNull($group);
        $this->assertCount(6, $group['children']);
    }

    public function testReportsGroupOrderedAfterAccountingViewers(): void
    {
        $tree = $this->tree();
        foreach ($tree as $node) {
            if (($node['id'] ?? null) !== 'accounting') {
                continue;
            }
            $ids = array_column($node['children'], 'id');
            // navOrder 60 řadí skupinu za deník (10) a účtový rozvrh (20).
            $this->assertSame('reports:accounting', end($ids));
            return;
        }
        $this->fail('accounting section not found');
    }

    public function testEachSectionHasItsOwnReportsGroup(): void
    {
        // Reporty žijí ve dvou sekcích — skupiny se stejným id by ve
        // frontendu sdílely stav rozbalení (#133).
        $tree       = $this->tree();
        $accounting = $this->reportsGroup($tree, 'accounting');
        $assets     = $this->reportsGroup($tree, 'assets');

        $this->assertNotNull($accounting, 'accounting section must contain its reports group');
        $this->assertNotNull($assets, 'assets section must contain its reports group');
        $this->assertSame('reports:accounting', $accounting['id']);
        $this->assertSame('reports:assets', $assets['id']);
        $this->assertSame('Reporty', $assets['label']);

        // Reporty majetku v pořadí dle navOrder (50–54), jen ve své sekci.
        $this->assertSame(
            [
                'report:economy.assets.depreciationSchedule',
                'report:economy.assets.movements',
                'report:economy.assets.taxDepreciationReturn',
                'report:economy.assets.journalCheck',
                'report:economy.assets.register',
            ],
            array_column($assets['children'], 'id'),
        );
        $this->assertSame(
            [],
            array_intersect(
                array_column($accounting['children'], 'id'),
                array_column($assets['children'], 'id'),
            ),
        );
    }
}
