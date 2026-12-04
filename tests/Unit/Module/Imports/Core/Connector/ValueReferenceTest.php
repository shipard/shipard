<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Connector;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Connector\ValueReference;

/**
 * Tvar odkazu v hodnotě konektoru (#185 D102,
 * tasks/import-map-references.md U1).
 */
class ValueReferenceTest extends TestCase
{
    public function testScalarIsNotAReference(): void
    {
        foreach ([null, '', 'text', '@221100', 42, 0, 1.5, true, false] as $value) {
            $this->assertNull(ValueReference::parse($value), var_export($value, true));
        }
    }

    public function testReferenceByNaturalKey(): void
    {
        foreach (['@221100', '@number:221100', '@@', '@ '] as $ref) {
            $reference = ValueReference::parse(['ref' => $ref]);

            $this->assertNotNull($reference);
            $this->assertSame(ValueReference::KIND_REF, $reference->kind);
            $this->assertFalse($reference->isMap());
            $this->assertSame($ref, $reference->ref);
            $this->assertNull($reference->map);
            $this->assertNull($reference->key);
            $this->assertSame(['ref' => $ref], $reference->toArray());
            $this->assertSame($ref, $reference->describe());
        }
    }

    public function testReferenceThroughAnotherMap(): void
    {
        // Pořadí klíčů objektu nerozhoduje.
        foreach ([['map' => 'accounts', 'key' => '518100'], ['key' => '518100', 'map' => 'accounts']] as $value) {
            $reference = ValueReference::parse($value);

            $this->assertNotNull($reference);
            $this->assertSame(ValueReference::KIND_MAP, $reference->kind);
            $this->assertTrue($reference->isMap());
            $this->assertSame('accounts', $reference->map);
            $this->assertSame('518100', $reference->key);
            $this->assertNull($reference->ref);
            $this->assertSame(['map' => 'accounts', 'key' => '518100'], $reference->toArray());
            $this->assertSame('accounts:518100', $reference->describe());
        }
        $this->assertSame(str_repeat('k', 100), ValueReference::parse(['map' => 'accounts', 'key' => str_repeat('k', 100)])?->key);
    }

    public function testOtherShapesAreRefused(): void
    {
        foreach ([
            'holé id' => [['ref' => 42], "'ref' in the form '@key'"],
            'id textem' => [['ref' => '42'], "'ref' in the form '@key'"],
            'jen zavináč' => [['ref' => '@'], "'ref' in the form '@key'"],
            'prázdný ref' => [['ref' => ''], "'ref' in the form '@key'"],
            'ref null' => [['ref' => null], "'ref' in the form '@key'"],
            'chybí key' => [['map' => 'accounts'], 'an array value must be a reference'],
            'chybí map' => [['key' => '518100'], 'an array value must be a reference'],
            'prázdný key' => [['map' => 'accounts', 'key' => ''], "'key' of 1–100 characters"],
            'číselný key' => [['map' => 'accounts', 'key' => 518100], "'key' of 1–100 characters"],
            'key nad 100 znaků' => [['map' => 'accounts', 'key' => str_repeat('k', 101)], "'key' of 1–100 characters"],
            'prázdná mapa' => [['map' => '', 'key' => '518100'], "'map' to be the id of a map"],
            'mapa není identifikátor' => [['map' => 'bank-accounts', 'key' => '518100'], "'map' to be the id of a map"],
            'mapa není text' => [['map' => 7, 'key' => '518100'], "'map' to be the id of a map"],
            'oba tvary' => [['ref' => '@221100', 'map' => 'accounts', 'key' => '221100'], 'an array value must be a reference'],
            'neznámý klíč' => [['ref' => '@221100', 'table' => 'x'], 'an array value must be a reference'],
            'jiný objekt' => [['id' => 42], 'an array value must be a reference'],
            'seznam' => [['@221100'], 'an array value must be a reference'],
            'prázdné pole' => [[], 'an array value must be a reference'],
        ] as $case => [$value, $message]) {
            try {
                ValueReference::parse($value);
                $this->fail("value should be refused: {$case}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage(), $case);
            }
        }
    }
}
