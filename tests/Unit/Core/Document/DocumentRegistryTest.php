<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Document;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Document\DefaultDocument;
use Shipard\Core\Document\Document;
use Shipard\Core\Document\DocumentRegistry;

// Fixture stubs
class PersonDocument extends Document {}
class IssuedInvoiceDocument extends Document {}
class ReceivedInvoiceDocument extends Document {}
class GenericDocDocument extends Document {}

class DocumentRegistryTest extends TestCase
{
    public function testSingleClassForTable(): void
    {
        $registry = new DocumentRegistry([
            ['table' => 'base_persons_persons', 'class' => PersonDocument::class],
        ]);

        $doc = $registry->getDocument('base_persons_persons');
        $this->assertInstanceOf(PersonDocument::class, $doc);
    }

    public function testTypeColumnReturnsCorrectClass(): void
    {
        $registry = new DocumentRegistry([
            [
                'table' => 'economy_docs_heads',
                'typeColumn' => 'doc_type',
                'classes' => [
                    'inv_issued' => IssuedInvoiceDocument::class,
                    'inv_received' => ReceivedInvoiceDocument::class,
                ],
                'defaultClass' => GenericDocDocument::class,
            ],
        ]);

        $doc = $registry->getDocument('economy_docs_heads', ['doc_type' => 'inv_issued']);
        $this->assertInstanceOf(IssuedInvoiceDocument::class, $doc);

        $doc = $registry->getDocument('economy_docs_heads', ['doc_type' => 'inv_received']);
        $this->assertInstanceOf(ReceivedInvoiceDocument::class, $doc);
    }

    public function testUnknownTypeValueFallsBackToDefaultClass(): void
    {
        $registry = new DocumentRegistry([
            [
                'table' => 'economy_docs_heads',
                'typeColumn' => 'doc_type',
                'classes' => [
                    'inv_issued' => IssuedInvoiceDocument::class,
                ],
                'defaultClass' => GenericDocDocument::class,
            ],
        ]);

        $doc = $registry->getDocument('economy_docs_heads', ['doc_type' => 'unknown_type']);
        $this->assertInstanceOf(GenericDocDocument::class, $doc);
    }

    public function testUnknownTypeValueWithoutDefaultClassReturnsDefaultDocument(): void
    {
        $registry = new DocumentRegistry([
            [
                'table' => 'economy_docs_heads',
                'typeColumn' => 'doc_type',
                'classes' => [
                    'inv_issued' => IssuedInvoiceDocument::class,
                ],
            ],
        ]);

        $doc = $registry->getDocument('economy_docs_heads', ['doc_type' => 'unknown_type']);
        $this->assertInstanceOf(DefaultDocument::class, $doc);
    }

    public function testUnregisteredTableReturnsDefaultDocument(): void
    {
        $registry = new DocumentRegistry([]);

        $doc = $registry->getDocument('some_unknown_table');
        $this->assertInstanceOf(DefaultDocument::class, $doc);
    }

    public function testMissingTypeColumnValueReturnsDefaultClass(): void
    {
        $registry = new DocumentRegistry([
            [
                'table' => 'economy_docs_heads',
                'typeColumn' => 'doc_type',
                'classes' => [
                    'inv_issued' => IssuedInvoiceDocument::class,
                ],
                'defaultClass' => GenericDocDocument::class,
            ],
        ]);

        $doc = $registry->getDocument('economy_docs_heads', []);
        $this->assertInstanceOf(GenericDocDocument::class, $doc);
    }

    // --- typeColumn() / documentClass() (#200) -------------------------------

    private function mixedRegistry(): DocumentRegistry
    {
        return new DocumentRegistry([
            ['table' => 'base_persons_persons', 'class' => PersonDocument::class],
            [
                'table' => 'economy_docs_heads',
                'typeColumn' => 'doc_type',
                'classes' => ['inv_issued' => IssuedInvoiceDocument::class],
                'defaultClass' => GenericDocDocument::class,
            ],
            [
                'table' => 'typed_without_default',
                'typeColumn' => 'kind',
                'classes' => ['a' => PersonDocument::class],
            ],
        ]);
    }

    public function testTypeColumnOnlyForPolymorphicRegistration(): void
    {
        $registry = $this->mixedRegistry();

        $this->assertSame('doc_type', $registry->typeColumn('economy_docs_heads'));
        $this->assertNull($registry->typeColumn('base_persons_persons'));
        $this->assertNull($registry->typeColumn('some_unknown_table'));
    }

    public function testDocumentClassForPolymorphicRegistration(): void
    {
        $registry = $this->mixedRegistry();

        $this->assertSame(
            IssuedInvoiceDocument::class,
            $registry->documentClass('economy_docs_heads', ['doc_type' => 'inv_issued']),
        );
        $this->assertSame(
            GenericDocDocument::class,
            $registry->documentClass('economy_docs_heads', ['doc_type' => 'unknown']),
        );
        $this->assertSame(GenericDocDocument::class, $registry->documentClass('economy_docs_heads'));
        // Hodnota, která typem být nemůže, nespadne — dopadne na výchozí třídu.
        $this->assertSame(
            GenericDocDocument::class,
            $registry->documentClass('economy_docs_heads', ['doc_type' => ['inv_issued']]),
        );
        $this->assertSame(
            GenericDocDocument::class,
            $registry->documentClass('economy_docs_heads', ['doc_type' => null]),
        );
    }

    public function testDocumentClassWithoutDefaultClassFallsBackToDefaultDocument(): void
    {
        $registry = $this->mixedRegistry();

        $this->assertSame(PersonDocument::class, $registry->documentClass('typed_without_default', ['kind' => 'a']));
        $this->assertSame(DefaultDocument::class, $registry->documentClass('typed_without_default', ['kind' => 'b']));
    }

    public function testDocumentClassForSingleClassAndUnregisteredTable(): void
    {
        $registry = $this->mixedRegistry();

        // Registrace `{table, class}` typ v datech nečte.
        $this->assertSame(
            PersonDocument::class,
            $registry->documentClass('base_persons_persons', ['doc_type' => 'inv_issued']),
        );
        $this->assertSame(DefaultDocument::class, $registry->documentClass('some_unknown_table'));
    }

    public function testGetDocumentInstantiatesDocumentClass(): void
    {
        $registry = $this->mixedRegistry();

        foreach ([
            ['economy_docs_heads', ['doc_type' => 'inv_issued']],
            ['economy_docs_heads', []],
            ['base_persons_persons', []],
            ['some_unknown_table', []],
        ] as [$table, $data]) {
            $this->assertSame(
                $registry->documentClass($table, $data),
                $registry->getDocument($table, $data)::class,
            );
        }
    }
}
