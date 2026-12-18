<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleKind;
use Shipard\Core\Module\ModuleKindRules;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyOwner;
use Shipard\Module\Hosting\Core\MailRouter\MailLookupSource;
use Shipard\Module\Hosting\Legacy\LegacyKeyOwner;
use Shipard\Module\Hosting\Legacy\LegacyMailLookupSource;

/**
 * Deklarace doplňku hosting.legacy nad skutečnými soubory (#191 D22, D29,
 * D30): doplněk mimo install.hosting, tabulka s unikátním tableId, napojení
 * jen přes body rozšíření a pravidlo „jádro o doplňku neví“.
 */
class LegacyModuleTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../../..';
    private const MODULES = self::ROOT . '/modules';
    private const MODULE = self::MODULES . '/hosting/legacy';

    /** @return array<string, mixed> */
    private static function module(): array
    {
        return JsoncParser::parseFile(self::MODULE . '/module.jsonc');
    }

    public function testModuleIsAnAddonWithItsTable(): void
    {
        $module = ModuleDefinition::fromArray(self::module());

        $this->assertSame('hosting.legacy', $module->id);
        $this->assertSame(ModuleKind::Addon, $module->kind);
        $this->assertTrue($module->restricted, 'podléhá politice modulů serveru (#201 D1)');
        $this->assertSame(['hosting.core'], $module->dependencies);
        $this->assertSame(['hosting_legacy_data_sources'], $module->tables);

        $table = TableDefinition::fromArray(JsoncParser::parseFile(self::MODULE . '/tables/hosting_legacy_data_sources.jsonc'));
        $this->assertSame(497, $table->tableId);
        $this->assertTrue($table->adminOnly);
        $this->assertTrue($table->stateTransitionsRunDocumentHooks);
        $token = array_values(array_filter($table->columns, static fn ($c): bool => $c->id === 'mail_token'))[0];
        $this->assertSame('encrypted_text', $token->type);
        $this->assertTrue($token->sensitive);
        $unique = array_values(array_filter($table->indexes, static fn ($i): bool => $i->type === 'unique'));
        $this->assertCount(1, $unique);
        $this->assertSame(['system', 'source_id'], array_column($unique[0]->columns, 'column'));
    }

    public function testExtensionPointsAreDeclaredWithTheirClasses(): void
    {
        $module = ModuleDefinition::fromArray(self::module());

        $this->assertSame([['id' => 'legacyDataSources', 'class' => LegacyKeyOwner::class]], $module->hostingAddressKeyOwners);
        $this->assertSame([['id' => 'legacyDataSources', 'class' => LegacyMailLookupSource::class]], $module->hostingMailLookupSources);
        $this->assertInstanceOf(AddressKeyOwner::class, new LegacyKeyOwner());
        $this->assertInstanceOf(MailLookupSource::class, new LegacyMailLookupSource());
        $this->assertSame('legacyDataSources', (new LegacyKeyOwner())->id());
        $this->assertSame('legacyDataSources', (new LegacyMailLookupSource())->id());

        $raw = self::module();
        $this->assertSame(['hosting.legacy.dataSources'], array_column($raw['viewers'], 'id'));
        $this->assertTrue($raw['viewers'][0]['adminOnly']);
        $this->assertSame('other.hosting', $raw['settingsItems'][0]['subsection']);
        $this->assertCount(2, $raw['commands']);
        $this->assertSame(['hosting.legacy.filterKeywords', 'hosting.legacy.systems', 'hosting.legacy.viewerDetailLabels'], array_column($raw['config'], 'id'));
    }

    public function testTableIdsAreUniqueAcrossAllModules(): void
    {
        $seen = [];
        foreach (glob(self::MODULES . '/*/*/tables/*.jsonc') as $file) {
            $id = (int) (JsoncParser::parseFile($file)['tableId'] ?? 0);
            $this->assertArrayNotHasKey($id, $seen, "tableId {$id}: {$file} i " . ($seen[$id] ?? ''));
            $seen[$id] = $file;
        }
    }

    public function testInstallationsDoNotPullTheAddon(): void
    {
        $all = ModuleLoader::loadAllModules(new ModulePathResolver([self::MODULES]));
        $this->assertSame([], ModuleKindRules::violations($all));

        foreach (['install.base', 'install.hosting'] as $install) {
            $errors = [];
            $ids = array_map(static fn (ModuleDefinition $m): string => $m->id, ModuleResolver::resolve($all, [$install], $errors));
            $this->assertSame([], $errors, $install);
            $this->assertNotEmpty($ids);
            $this->assertNotContains('hosting.legacy', $ids, $install);
        }

        // Zapnutý doplněk na hostingu přinese jen sebe.
        $errors = [];
        $hosting = array_map(static fn (ModuleDefinition $m): string => $m->id, ModuleResolver::resolve($all, ['install.hosting'], $errors));
        $withAddon = array_map(
            static fn (ModuleDefinition $m): string => $m->id,
            ModuleResolver::resolve($all, ['install.hosting', 'hosting.legacy'], $errors),
        );
        $this->assertSame([], $errors);
        $this->assertSame(['hosting.legacy'], array_values(array_diff($withAddon, $hosting)));
    }

    public function testCoreDoesNotNameTheAddon(): void
    {
        $roots = [self::ROOT . '/src', self::ROOT . '/frontend/src', self::ROOT . '/bin', self::ROOT . '/public/index.php'];
        foreach (glob(self::MODULES . '/*/*', GLOB_ONLYDIR) as $moduleDir) {
            if (realpath($moduleDir) !== realpath(self::MODULE)) {
                $roots[] = $moduleDir;
            }
        }

        $offenders = [];
        foreach ($roots as $root) {
            $files = is_file($root)
                ? [new \SplFileInfo($root)]
                : new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || !in_array($file->getExtension(), ['php', 'js', 'svelte', 'jsonc', 'json', 'twig', ''], true)) {
                    continue;
                }
                $content = (string) file_get_contents($file->getPathname());
                if (preg_match('/hosting[._]legacy|Hosting\\\\+Legacy/', $content) === 1) {
                    $offenders[] = substr((string) realpath($file->getPathname()), strlen((string) realpath(self::ROOT)) + 1);
                }
            }
        }
        $this->assertSame([], $offenders);
    }
}
