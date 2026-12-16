<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core\AddressKeys;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyOwnerRules;

/**
 * Pravidla deklarací `hostingAddressKeyOwners` / `hostingMailLookupSources`
 * (#191 D29, D30) nad fixturou `tests/Fixtures/modules/test/hostingKeys`
 * a nad skutečným stromem `modules/`.
 */
class AddressKeyOwnerRulesTest extends TestCase
{
    private const string OWNER = 'Shipard\\Module\\Test\\HostingKeys\\FixtureKeyOwner';
    private const string WRONG_ID = 'Shipard\\Module\\Test\\HostingKeys\\WrongIdKeyOwner';
    private const string NOT_AN_OWNER = 'Shipard\\Module\\Test\\HostingKeys\\NotAnOwner';
    private const string SOURCE = 'Shipard\\Module\\Test\\HostingKeys\\FixtureLookupSource';

    private static function mainModulesPath(): string
    {
        return dirname(__DIR__, 6) . '/modules';
    }

    protected function setUp(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([
            self::mainModulesPath(),
            dirname(__DIR__, 5) . '/Fixtures/modules',
        ]));
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([self::mainModulesPath()]));
    }

    /**
     * @param list<array{id: string, class: string}> $owners
     * @param list<array{id: string, class: string}> $sources
     */
    private function module(string $id, array $owners, array $sources = []): ModuleDefinition
    {
        return ModuleDefinition::fromArray([
            'id' => $id,
            'name' => $id,
            'hostingAddressKeyOwners' => $owners,
            'hostingMailLookupSources' => $sources,
        ]);
    }

    public function testFixtureTreeHasNoViolations(): void
    {
        $definitions = ModuleLoader::loadAllModules(new ModulePathResolver([dirname(__DIR__, 5) . '/Fixtures/modules']));
        $this->assertSame([], AddressKeyOwnerRules::violations($definitions));
    }

    public function testRealModuleTreeHasNoViolations(): void
    {
        $definitions = ModuleLoader::loadAllModules(new ModulePathResolver([self::mainModulesPath()]));
        $hosting = array_values(array_filter($definitions, static fn (ModuleDefinition $d): bool => $d->id === 'hosting.core'));
        $this->assertSame(['dataSources', 'reserved'], array_column($hosting[0]->hostingAddressKeyOwners, 'id'));
        $this->assertSame([], AddressKeyOwnerRules::violations($definitions));
    }

    public function testValidDeclarations(): void
    {
        $this->assertSame([], AddressKeyOwnerRules::violations([
            $this->module('test.hostingKeys', [['id' => 'fixture', 'class' => self::OWNER]], [['id' => 'fixture', 'class' => self::SOURCE]]),
        ]));
    }

    public function testWrongIdIsAViolation(): void
    {
        $this->assertSame(
            ["Module 'test.hostingKeys': hostingAddressKeyOwners class '" . self::WRONG_ID . "' reports id 'somethingElse', declared 'fixture'"],
            AddressKeyOwnerRules::violations([$this->module('test.hostingKeys', [['id' => 'fixture', 'class' => self::WRONG_ID]])]),
        );
    }

    public function testClassThatIsNotAnOwnerIsAViolation(): void
    {
        $violations = AddressKeyOwnerRules::violations([$this->module('test.hostingKeys', [['id' => 'x', 'class' => self::NOT_AN_OWNER]])]);
        $this->assertCount(1, $violations);
        $this->assertStringContainsString('does not implement Shipard\\Module\\Hosting\\Core\\AddressKeys\\AddressKeyOwner', $violations[0]);
    }

    public function testOwnerClassUsedAsLookupSourceIsAViolation(): void
    {
        $violations = AddressKeyOwnerRules::violations([$this->module('test.hostingKeys', [], [['id' => 'fixture', 'class' => self::OWNER]])]);
        $this->assertCount(1, $violations);
        $this->assertStringContainsString('hostingMailLookupSources', $violations[0]);
        $this->assertStringContainsString('does not implement Shipard\\Module\\Hosting\\Core\\MailRouter\\MailLookupSource', $violations[0]);
    }

    public function testClassOfAnotherModuleIsAViolation(): void
    {
        $violations = AddressKeyOwnerRules::violations([$this->module('test.other', [['id' => 'fixture', 'class' => self::OWNER]])]);
        $this->assertCount(1, $violations);
        $this->assertStringContainsString('is outside the module namespace', $violations[0]);
    }

    public function testMissingClassIsAViolation(): void
    {
        $violations = AddressKeyOwnerRules::violations([$this->module('test.hostingKeys', [['id' => 'x', 'class' => 'Shipard\\Module\\Test\\HostingKeys\\Missing']])]);
        $this->assertSame(["Module 'test.hostingKeys': hostingAddressKeyOwners class 'Shipard\\Module\\Test\\HostingKeys\\Missing' does not exist"], $violations);
    }
}
