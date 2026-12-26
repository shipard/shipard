<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Exchange\Dataset;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\DataSourceAddons;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModulePolicy;
use Shipard\Module\Core\Exchange\Dataset\DatasetAddons;
use Shipard\Module\Core\Exchange\Dataset\DatasetManifest;
use Shipard\Module\Core\Exchange\Dataset\DatasetReader;
use Shipard\Module\Core\Exchange\Dataset\DatasetSections;

/**
 * Doplňky sady proti zdroji dat (#224 U2, U3): co nahrání zapne, co je
 * chyba kontroly a že pravidla jsou pravidla `ds-module`. Moduly jsou
 * z dočasných kořenů — hlavního a dalšího.
 */
class DatasetAddonsTest extends TestCase
{
    private const string DS_ID = 'abcd-efgh-ijkl-mnop';

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/shpd-dataset-addons-' . bin2hex(random_bytes(4));
        $main = $this->tmp . '/modules';
        $this->makeModule($main, 'install.base', ['core.system']);
        $this->makeModule($main, 'core.system');
        $this->makeModule($main, 'core.extra', ['core.system']);
        $this->makeModule($main, 'shop.core', ['core.system'], ['kind' => 'addon']);
        $this->makeModule($main, 'shop.pos', ['shop.core'], [
            'kind' => 'addon',
            'datasetSections' => [['id' => 'shopRegisters', 'class' => 'Shipard\\Module\\Shop\\Pos\\Section']],
        ]);
        $this->makeModule($main, 'shop.loyalty', ['core.system'], [
            'kind' => 'addon',
            'datasetSections' => [['id' => 'shopCards', 'class' => 'Shipard\\Module\\Shop\\Loyalty\\Section']],
        ]);
        $this->makeModule($main, 'shop.restricted', ['core.system'], ['kind' => 'addon', 'restricted' => true]);
        $this->makeModule($main, 'shop.needsCore', ['core.extra'], ['kind' => 'addon']);
    }

    protected function tearDown(): void
    {
        DatasetReader::removeTree($this->tmp);
    }

    /**
     * @param list<string> $dependencies
     * @param array<string, mixed> $extra
     */
    private function makeModule(string $root, string $id, array $dependencies = [], array $extra = []): void
    {
        [$group, $module] = explode('.', $id);
        $dir = $root . '/' . $group . '/' . $module;
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/module.jsonc', json_encode(
            ['id' => $id, 'name' => $id, 'dependencies' => $dependencies] + $extra,
        ));
    }

    /**
     * @param list<string> $direct přímé moduly zdroje dat
     */
    private function check(array $direct, bool $free, ?string $blocker = null): DatasetAddons
    {
        $resolver = new ModulePathResolver([$this->tmp . '/modules']);
        $definitions = ModuleLoader::loadAllModules($resolver);
        return new DatasetAddons(
            new DataSourceAddons($definitions, $direct, $resolver, ModulePolicy::none(), self::DS_ID),
            DatasetSections::fromDefinitions($definitions),
            $free,
            $blocker,
        );
    }

    /** @param list<string> $addons */
    private function manifest(array $addons): DatasetManifest
    {
        return new DatasetManifest('demo', 'Demo', null, 'fixed', '2026-08-26T10:00:00Z', addons: $addons);
    }

    public function testFreeDataSourceGetsMissingAddonsEnabledInManifestOrder(): void
    {
        $result = $this->check(['install.base'], free: true)
            ->check($this->manifest(['shop.pos', 'shop.loyalty']), ['shopRegisters', 'shopCards']);

        $this->assertSame([], $result->errors);
        $this->assertSame(['shop.pos', 'shop.loyalty'], $result->enable);
    }

    public function testActiveAddonNeedsNothingEvenAsADependency(): void
    {
        // shop.core je aktivní jako závislost shop.pos — zapínat ho netřeba.
        $result = $this->check(['install.base', 'shop.pos'], free: false)
            ->check($this->manifest(['shop.pos', 'shop.core']), ['shopRegisters']);

        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->enable);
    }

    public function testAddonBroughtByAnEarlierOneIsNotEnabledTwice(): void
    {
        $result = $this->check(['install.base'], free: true)
            ->check($this->manifest(['shop.pos', 'shop.core']), []);

        $this->assertSame([], $result->errors);
        $this->assertSame(['shop.pos'], $result->enable, 'shop.core přijde se shop.pos');
    }

    public function testRealCopyIsToldWhatToEnableAndNothingIsPlanned(): void
    {
        $result = $this->check(['install.base'], free: false)
            ->check($this->manifest(['shop.pos', 'shop.loyalty']), ['shopRegisters']);

        $this->assertSame([], $result->enable);
        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('shop.pos, shop.loyalty', $result->errors[0]);
        $this->assertStringContainsString(
            'shpd-ds ds-module enable shop.pos && shpd-ds ds-module enable shop.loyalty',
            $result->errors[0],
        );
    }

    public function testAddonThatCannotBeEnabledIsAnErrorWithTheSentenceOfDsModule(): void
    {
        foreach ([
            'shop.unknown' => "Module 'shop.unknown' not found in any module root.",
            'shop.restricted' => "Module 'shop.restricted' is not allowed for this data source by the server module policy",
            'shop.needsCore' => "Module 'shop.needsCore' requires modules that this data source does not have: core.extra",
            'core.extra' => "'core.extra' is a core module",
        ] as $addon => $sentence) {
            foreach ([true, false] as $free) {
                $result = $this->check(['install.base'], $free)->check($this->manifest([$addon]), []);

                $this->assertSame([], $result->enable, $addon);
                $this->assertCount(1, $result->errors, $addon);
                $this->assertStringStartsWith('manifest addons: ' . $sentence, $result->errors[0], $addon);
            }
        }
    }

    public function testOneRefusedAddonMeansNoAddonIsEnabled(): void
    {
        $result = $this->check(['install.base'], free: true)
            ->check($this->manifest(['shop.pos', 'shop.restricted']), ['shopRegisters']);

        $this->assertSame([], $result->enable, 'nic se nezmění, dokud kontrola neprojde celá');
        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('shop.restricted', $result->errors[0]);
    }

    public function testSectionWithoutItsAddonIsAnError(): void
    {
        // Sada nese shopCards/, manifest ale shop.loyalty neuvádí a zdroj dat ho nemá.
        $result = $this->check(['install.base'], free: true)
            ->check($this->manifest(['shop.pos']), ['shopRegisters', 'shopCards']);

        $this->assertSame(
            ["sekce 'shopCards/' patří modulu shop.loyalty, který manifest neuvádí v addons a zdroj dat ho nemá zapnutý"],
            $result->errors,
        );

        // Zapnutý doplněk manifest uvádět nemusí.
        $active = $this->check(['install.base', 'shop.loyalty'], free: false)->check($this->manifest([]), ['shopCards']);
        $this->assertSame([], $active->errors);

        // Odmítnutý doplněk se nehlásí podruhé jako sekce bez doplňku.
        $this->makeModule($this->tmp . '/modules', 'shop.locked', ['core.system'], [
            'kind' => 'addon', 'restricted' => true,
            'datasetSections' => [['id' => 'shopLocked', 'class' => 'X\\Y']],
        ]);
        $refused = $this->check(['install.base'], free: true)->check($this->manifest(['shop.locked']), ['shopLocked']);
        $this->assertCount(1, $refused->errors);
        $this->assertStringStartsWith('manifest addons: ', $refused->errors[0]);
    }

    public function testEnableBlockerStopsEnablingOnAFreeDataSource(): void
    {
        $blocked = $this->check(['install.base'], free: true, blocker: 'reset server odmítne')
            ->check($this->manifest(['shop.pos']), ['shopRegisters']);

        $this->assertSame([], $blocked->enable);
        $this->assertCount(1, $blocked->errors);
        $this->assertStringContainsString('shop.pos — reset server odmítne', $blocked->errors[0]);

        // Nic k zapnutí = pojistka se neuplatní.
        $nothing = $this->check(['install.base', 'shop.pos'], free: true, blocker: 'reset server odmítne')
            ->check($this->manifest(['shop.pos']), ['shopRegisters']);
        $this->assertSame([], $nothing->errors);
    }

    public function testManifestWithoutAddonsAndSetWithoutModuleSectionsIsFine(): void
    {
        $result = $this->check(['install.base'], free: false)->check($this->manifest([]), []);

        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->enable);
    }
}
