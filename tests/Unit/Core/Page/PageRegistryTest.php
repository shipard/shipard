<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Page;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Page\PageDeclaration;
use Shipard\Core\Page\PageRegistry;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;
use Shipard\Tests\Fixtures\Core\Page\NeedsArgumentsPage;
use Shipard\Tests\Fixtures\Core\Page\StaticPage;

/**
 * Registr stránek modulů z cfgItemu `core.pages` (#194 D1): deklarace pod
 * globálním id, neznámá stránka `null`, třída až na vyžádání — chybějící,
 * cizí nebo nevytvořitelná je výjimka pro izolaci endpointu.
 */
final class PageRegistryTest extends TestCase
{
    public function testCfgItemIsTheCompiledOne(): void
    {
        $this->assertSame(ConfigCompiler::PAGES_ITEM, PageRegistry::CFG_ITEM);
        $this->assertSame('core.pages', PageRegistry::CFG_ITEM);
    }

    public function testDeclarationsComeFromConfig(): void
    {
        $registry = PageRegistry::fromConfig(ConfigRuntimeFactory::fromItems([PageRegistry::CFG_ITEM => [
            'imports.core.conversion' => [
                'name' => 'Převod dat', 'icon' => 'cloud-download', 'navSection' => 'imports', 'navOrder' => 5,
                'adminOnly' => true, 'class' => StaticPage::class, 'module' => 'imports.core',
            ],
            'test.pages.plain' => ['name' => 'Plain', 'navSection' => '_top', 'navOrder' => 1000, 'class' => StaticPage::class],
        ]]));

        $this->assertEquals(
            new PageDeclaration(
                id: 'imports.core.conversion',
                class: StaticPage::class,
                name: 'Převod dat',
                module: 'imports.core',
                icon: 'cloud-download',
                adminOnly: true,
            ),
            $registry->get('imports.core.conversion'),
        );
        $plain = $registry->get('test.pages.plain');
        $this->assertNotNull($plain);
        $this->assertNull($plain->icon);
        $this->assertFalse($plain->adminOnly);
        $this->assertSame(['imports.core.conversion', 'test.pages.plain'], array_keys($registry->all()));
    }

    public function testUnknownPageIsNull(): void
    {
        $registry = PageRegistry::fromConfig(ConfigRuntimeFactory::fromItems([PageRegistry::CFG_ITEM => [
            'test.pages.plain' => ['name' => 'Plain', 'class' => StaticPage::class],
        ]]));

        $this->assertNull($registry->get('test.pages.other'));
        $this->assertNull($registry->get(''));
    }

    public function testWithoutCompiledConfigThereAreNoPages(): void
    {
        $this->assertSame([], PageRegistry::fromConfig(null)->all());
        $this->assertSame([], PageRegistry::fromConfig(ConfigRuntimeFactory::fromItems([]))->all());
    }

    public function testDeclarationWithoutClassIsLeftOutAndNameFallsBackToId(): void
    {
        $registry = PageRegistry::fromConfig(ConfigRuntimeFactory::fromItems([PageRegistry::CFG_ITEM => [
            'test.pages.broken'  => ['name' => 'Broken'],
            'test.pages.unnamed' => ['class' => StaticPage::class],
        ]]));

        $this->assertNull($registry->get('test.pages.broken'));
        $this->assertSame('test.pages.unnamed', $registry->get('test.pages.unnamed')?->name);
    }

    public function testCreateGivesThePageInstance(): void
    {
        $registry = PageRegistry::fromConfig(null);

        $page = $registry->create(new PageDeclaration('test.pages.static', StaticPage::class, 'Static'));

        $this->assertInstanceOf(StaticPage::class, $page);
    }

    public function testMissingClassIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Page 'test.pages.gone': class Shipard\\Nope\\Missing not found");

        PageRegistry::fromConfig(null)->create(new PageDeclaration('test.pages.gone', 'Shipard\\Nope\\Missing', 'Gone'));
    }

    public function testClassThatIsNotAPageIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('does not implement ContentPage');

        PageRegistry::fromConfig(null)->create(new PageDeclaration('test.pages.foreign', \stdClass::class, 'Foreign'));
    }

    public function testClassThatNeedsConstructorArgumentsIsAnError(): void
    {
        $this->expectException(\ArgumentCountError::class);

        PageRegistry::fromConfig(null)->create(new PageDeclaration('test.pages.args', NeedsArgumentsPage::class, 'Args'));
    }
}
