<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Server;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Server\ConversionRequest;
use Shipard\Core\Server\ConversionRequestException;
use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * Tvar sekce `conversion` požadavku na zdroj dat (#191 D36, U1).
 */
class ConversionRequestTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function valid(): array
    {
        return [
            'source' => 'testSystem-cy90-9od0',
            'transport' => 'sshGateway',
            'settings' => ['remote' => 'old-1.example.test'],
            'modules' => ['imports.testSystem'],
        ];
    }

    public function testValidSectionRoundTrips(): void
    {
        $request = ConversionRequest::fromArray(self::valid());

        $this->assertSame('testSystem-cy90-9od0', $request->source);
        $this->assertSame('sshGateway', $request->transport);
        $this->assertSame(['remote' => 'old-1.example.test'], $request->settings);
        $this->assertSame(['imports.testSystem'], $request->modules);
        $this->assertSame(self::valid(), $request->toArray());
        $this->assertTrue($request->equals(ConversionRequest::fromArray($request->toArray())));
    }

    public function testCanonicalFormSortsSettingsAndKeepsModuleOrder(): void
    {
        $data = self::valid();
        $data['settings'] = ['zone' => 'b', 'remote' => 'a'];
        $data['modules'] = ['zeta.second', 'alfa.first'];

        $request = ConversionRequest::fromArray($data);

        $this->assertSame(['remote', 'zone'], array_keys($request->settings));
        $this->assertSame(['zeta.second', 'alfa.first'], $request->modules);
        $this->assertSame(
            '{"source":"testSystem-cy90-9od0","transport":"sshGateway","settings":{"remote":"a","zone":"b"},"modules":["zeta.second","alfa.first"]}',
            $request->toJson(),
        );
    }

    public function testSettingsAreOptionalAndEmptySettingsStayAnObjectInJson(): void
    {
        $data = self::valid();
        unset($data['settings']);

        $request = ConversionRequest::fromArray($data);

        $this->assertSame([], $request->settings);
        $this->assertStringContainsString('"settings":{}', $request->toJson());
        $this->assertTrue($request->equals(ConversionRequest::fromStored($request->toJson())));
    }

    public function testFromStoredReadsJsonTextAndArray(): void
    {
        $request = ConversionRequest::fromArray(self::valid());

        $this->assertTrue($request->equals(ConversionRequest::fromStored($request->toJson())));
        $this->assertTrue($request->equals(ConversionRequest::fromStored(self::valid())));
    }

    public function testFromStoredRefusesBrokenJson(): void
    {
        $this->expectException(ConversionRequestException::class);
        ConversionRequest::fromStored('{"source":');
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function invalidSections(): iterable
    {
        $with = static function (string $key, mixed $value): array {
            $data = self::valid();
            $data[$key] = $value;
            return $data;
        };
        $without = static function (string $key): array {
            $data = self::valid();
            unset($data[$key]);
            return $data;
        };

        yield 'not an object' => ['text', 'conversion'];
        yield 'a list' => [['a', 'b'], 'conversion'];
        yield 'unknown key' => [$with('cron', true), 'conversion.cron'];

        yield 'source missing' => [$without('source'), 'conversion.source'];
        yield 'source without dash' => [$with('source', 'testSystem'), 'conversion.source'];
        yield 'source kind with dash' => [$with('source', '-123'), 'conversion.source'];
        yield 'source kind uppercase' => [$with('source', 'TestSystem-1'), 'conversion.source'];
        yield 'source id with slash' => [$with('source', 'testSystem-../etc'), 'conversion.source'];
        yield 'source id too long' => [$with('source', 'testSystem-' . str_repeat('a', 41)), 'conversion.source'];
        yield 'source with newline' => [$with('source', "testSystem-1\n"), 'conversion.source'];
        yield 'source starting with option' => [$with('source', '--help-1'), 'conversion.source'];

        yield 'transport missing' => [$without('transport'), 'conversion.transport'];
        yield 'transport with dash' => [$with('transport', 'ssh-gateway'), 'conversion.transport'];
        yield 'transport not a text' => [$with('transport', 5), 'conversion.transport'];

        yield 'settings a list' => [$with('settings', ['a']), 'conversion.settings'];
        yield 'settings a text' => [$with('settings', 'remote=a'), 'conversion.settings'];
        yield 'too many settings' => [
            $with('settings', array_combine(
                array_map(static fn (int $i): string => 'key' . $i, range(1, 11)),
                array_fill(0, 11, 'v'),
            )),
            'conversion.settings',
        ];
        yield 'setting name uppercase' => [$with('settings', ['Remote' => 'a']), 'conversion.settings.Remote'];
        yield 'setting name with equals' => [$with('settings', ['a=b' => 'a']), 'conversion.settings.a=b'];
        yield 'setting empty' => [$with('settings', ['remote' => '']), 'conversion.settings.remote'];
        yield 'setting not a text' => [$with('settings', ['remote' => 5]), 'conversion.settings.remote'];
        yield 'setting too long' => [$with('settings', ['remote' => str_repeat('a', 201)]), 'conversion.settings.remote'];
        yield 'setting with newline' => [$with('settings', ['remote' => "a\nb"]), 'conversion.settings.remote'];
        yield 'setting with tab' => [$with('settings', ['remote' => "a\tb"]), 'conversion.settings.remote'];

        yield 'modules missing' => [$without('modules'), 'conversion.modules'];
        yield 'modules empty' => [$with('modules', []), 'conversion.modules'];
        yield 'modules an object' => [$with('modules', ['a' => 'imports.testSystem']), 'conversion.modules'];
        yield 'too many modules' => [
            $with('modules', ['a.a', 'a.b', 'a.c', 'a.d', 'a.e', 'a.f']),
            'conversion.modules',
        ];
        yield 'module without dot' => [$with('modules', ['imports']), 'conversion.modules.0'];
        yield 'module with option shape' => [$with('modules', ['a.b', '--force']), 'conversion.modules.1'];
        yield 'module with newline' => [$with('modules', ["a.b\n"]), 'conversion.modules.0'];
        yield 'module twice' => [$with('modules', ['a.b', 'a.b']), 'conversion.modules.1'];
    }

    #[DataProvider('invalidSections')]
    public function testInvalidSectionNamesThePath(mixed $data, string $path): void
    {
        try {
            ConversionRequest::fromArray($data);
            $this->fail('The section should have been refused');
        } catch (ConversionRequestException $e) {
            $this->assertSame($path, $e->path);
            $this->assertStringStartsWith($path . ' ', $e->getMessage());
        }
    }

    public function testLimitsAreAccepted(): void
    {
        $data = self::valid();
        $data['source'] = 'ab-' . str_repeat('a', 40);
        $data['settings'] = array_combine(
            array_map(static fn (int $i): string => 'key' . $i, range(1, 10)),
            array_fill(0, 10, str_repeat('é', 200)),
        );
        $data['modules'] = ['a.a', 'a.b', 'a.c', 'a.d', 'a.e'];

        $request = ConversionRequest::fromArray($data);

        $this->assertCount(10, $request->settings);
        $this->assertCount(5, $request->modules);
    }

    public function testEqualsComparesTheCanonicalForm(): void
    {
        $a = ConversionRequest::fromArray(self::valid());
        $other = self::valid();
        $other['settings'] = ['remote' => 'old-2.example.test'];

        $this->assertFalse($a->equals(ConversionRequest::fromArray($other)));
    }

    /**
     * Vzory jsou vlastní konstanty (jádro na doplňku importu nezávisí) —
     * s tvarem kódu zdroje převodu a id modulu se nesmí rozejít.
     */
    public function testPatternsMatchTheSourceCodeAndModuleId(): void
    {
        $this->assertSame(SourceCode::KIND_PATTERN, ConversionRequest::KIND_PATTERN);
        $this->assertSame(SourceCode::ID_PATTERN, ConversionRequest::ID_PATTERN);
        $this->assertSame(
            substr(ModuleDefinition::ID_PATTERN, 0, -2),
            substr(ConversionRequest::MODULE_PATTERN, 0, -3),
        );

        foreach (['testSystem-cy90-9od0-6is9-70j1', 'oldShipard-11111111111111'] as $code) {
            $this->assertTrue(ConversionRequest::isSourceCode($code));
            $this->assertSame($code, SourceCode::parse($code)->code());
        }
        foreach (['testSystem', 'a-1', 'Test-1', 'testSystem-a_b'] as $code) {
            $this->assertFalse(ConversionRequest::isSourceCode($code), $code);
            try {
                SourceCode::parse($code);
                $this->fail("SourceCode accepts '{$code}'");
            } catch (\InvalidArgumentException) {
            }
        }
    }
}
