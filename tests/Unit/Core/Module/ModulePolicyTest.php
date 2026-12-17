<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Module;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModulePolicy;

/** Politika modulů serveru (#201 D1, D2, D5) — výklad sekce `modulePolicy`. */
class ModulePolicyTest extends TestCase
{
    private const string DS_A = 'aaaa-aaaa-aaaa-aaaa';
    private const string DS_B = 'bbbb-bbbb-bbbb-bbbb';

    /** @param array<string, mixed> $extra */
    private static function module(string $id, array $extra = []): ModuleDefinition
    {
        return ModuleDefinition::fromArray(['id' => $id, 'name' => $id] + $extra);
    }

    // ── sekce ───────────────────────────────────────────────────────────────

    #[DataProvider('emptySections')]
    public function testMissingOrEmptySectionAllowsNothing(mixed $section): void
    {
        $policy = ModulePolicy::fromArray($section);

        $this->assertSame([], $policy->allowed());
        $this->assertSame([], $policy->problems());
        $this->assertFalse($policy->allows('custacme.reporting', self::DS_A));
    }

    /** @return array<string, array{mixed}> */
    public static function emptySections(): array
    {
        return [
            'chybí'         => [null],
            'prázdná'       => [[]],
            'prázdné allow' => [['allow' => []]],
        ];
    }

    public function testAllowsOnlyTheListedDataSource(): void
    {
        $policy = ModulePolicy::fromArray(['allow' => [
            'imports.other' => ['*'],
            'custacme.reporting' => [self::DS_A, self::DS_A],
        ]]);

        $this->assertTrue($policy->allows('custacme.reporting', self::DS_A));
        $this->assertFalse($policy->allows('custacme.reporting', self::DS_B));
        $this->assertFalse($policy->allows('custacme.addon', self::DS_A));
        $this->assertSame(['custacme.reporting' => [self::DS_A], 'imports.other' => ['*']], $policy->allowed());
    }

    public function testAsteriskAllowsEveryDataSource(): void
    {
        $policy = ModulePolicy::fromArray(['allow' => ['custacme.reporting' => ['*']]]);

        $this->assertTrue($policy->allows('custacme.reporting', self::DS_A));
        $this->assertTrue($policy->allows('custacme.reporting', self::DS_B));
        $this->assertFalse($policy->allows('custacme.addon', self::DS_A));
    }

    public function testModuleWithAnEmptyListIsValidAndAllowsNobody(): void
    {
        $policy = ModulePolicy::fromArray(['allow' => ['custacme.reporting' => []]]);

        $this->assertSame([], $policy->problems());
        $this->assertFalse($policy->allows('custacme.reporting', self::DS_A));
    }

    /** Neplatná sekce = nic povoleno, ani její platná část (D2). */
    #[DataProvider('invalidSections')]
    public function testInvalidSectionAllowsNothingAndReportsWhy(mixed $section, string $problem): void
    {
        $policy = ModulePolicy::fromArray($section);

        $this->assertSame([], $policy->allowed());
        $this->assertFalse($policy->allows('custacme.valid', self::DS_A));
        $this->assertCount(1, $policy->problems());
        $this->assertStringContainsString($problem, $policy->problems()[0]);
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidSections(): array
    {
        $valid = ['custacme.valid' => ['*']];
        return [
            'řetězec'            => ['all', 'modulePolicy must be an object'],
            'true'               => [true, 'modulePolicy must be an object'],
            'neznámý klíč'       => [['allow' => $valid, 'deny' => []], "unknown key 'deny'"],
            'allow není objekt'  => [['allow' => '*'], 'modulePolicy.allow must be an object'],
            'allow je null'      => [['allow' => null], 'modulePolicy.allow must be an object'],
            'allow je seznam'    => [['allow' => ['custacme.valid']], "'0' is not a module id"],
            'id modulu'          => [['allow' => $valid + ['cust_acme.x' => ['*']]], "'cust_acme.x' is not a module id"],
            'DS není seznam'     => [['allow' => $valid + ['a.b' => '*']], 'modulePolicy.allow.a.b: must be a list'],
            'DS je objekt'       => [['allow' => $valid + ['a.b' => ['x' => '*']]], 'modulePolicy.allow.a.b: must be a list'],
            'prefix ID'          => [['allow' => $valid + ['a.b' => ['aaaa-a']]], '"aaaa-a" is not a data source id'],
            'ID není řetězec'    => [['allow' => $valid + ['a.b' => [12]]], '12 is not a data source id'],
            'hvězdička s ID'     => [['allow' => $valid + ['a.b' => ['*', self::DS_A]]], '"*" cannot be combined'],
        ];
    }

    public function testReadsTheSectionFromServerConfig(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'shpd-policy-');
        try {
            file_put_contents($path, json_encode([
                'host' => 'h', 'port' => 3306, 'admin_user' => 'u', 'admin_password' => 'p', 'mode' => 'production',
                'modulePolicy' => ['allow' => ['custacme.reporting' => [self::DS_A]]],
            ]));
            $config = new ServerConfig($path);
            $config->load();
            $this->assertTrue(ModulePolicy::fromServerConfig($config)->allows('custacme.reporting', self::DS_A));
        } finally {
            unlink($path);
        }
    }

    // ── governs / permits ───────────────────────────────────────────────────

    /** @param array<string, mixed> $extra */
    #[DataProvider('governedModules')]
    public function testGoverns(string $id, array $extra, bool $inMainRoot, bool $expected): void
    {
        $this->assertSame($expected, ModulePolicy::none()->governs(self::module($id, $extra), $inMainRoot));
    }

    /** @return array<string, array{string, array<string, mixed>, bool, bool}> */
    public static function governedModules(): array
    {
        return [
            'jádro'                               => ['core.mail', [], true, false],
            'doplněk'                             => ['facility.core', ['kind' => 'addon'], true, false],
            'restricted doplněk'                  => ['hosting.legacy', ['kind' => 'addon', 'restricted' => true], true, true],
            'modul z dalšího kořene'              => ['custacme.reporting', [], false, true],
            'doplněk z dalšího kořene'            => ['custacme.addon', ['kind' => 'addon'], false, true],
            'instalační modul'                    => ['install.base', [], true, false],
            'instalační modul z dalšího kořene'   => ['install.acme', [], false, false],
        ];
    }

    public function testPermitsUngovernedOrAllowedModule(): void
    {
        $policy = ModulePolicy::fromArray(['allow' => ['custacme.reporting' => [self::DS_A]]]);
        $private = self::module('custacme.reporting');

        $this->assertTrue($policy->permits(self::module('facility.core', ['kind' => 'addon']), true, self::DS_B));
        $this->assertTrue($policy->permits($private, false, self::DS_A));
        $this->assertFalse($policy->permits($private, false, self::DS_B));
    }
}
