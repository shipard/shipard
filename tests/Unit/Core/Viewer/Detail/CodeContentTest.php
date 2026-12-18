<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Viewer\Detail;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Viewer\Detail\CodeContent;
use Shipard\Core\Viewer\Detail\DetailContent;

/**
 * Blok obsahu `code` (#191 D41): strojový výpis s volitelným tlačítkem
 * Kopírovat — `copy` je nepovinný boolean, jiná hodnota porušuje kontrakt.
 */
class CodeContentTest extends TestCase
{
    public function testBlockCarriesCopyOnlyWhenAsked(): void
    {
        $this->assertSame(['type' => 'code', 'text' => 'ls -la'], CodeContent::block('ls -la'));
        $this->assertSame(['type' => 'code', 'text' => 'ls -la', 'copy' => true], CodeContent::block('ls -la', true));
        $this->assertSame([], DetailContent::unsharedTypes(CodeContent::block('ls', true)));
    }

    public function testTextIsKeptByteForByte(): void
    {
        $text = "cd /x && printf '%s\\n' \"a  b\"\n  second line\n";
        $this->assertSame($text, CodeContent::block($text, true)['text']);
    }

    /** @return array<string, array{array<mixed>, list<string>}> */
    public static function blocks(): array
    {
        return [
            'plain' => [['type' => 'code', 'text' => 'x'], []],
            'copy true' => [['type' => 'code', 'text' => 'x', 'copy' => true], []],
            'copy false' => [['type' => 'code', 'text' => 'x', 'copy' => false], []],
            'empty text' => [['type' => 'code', 'text' => ''], []],
            'copy as string' => [['type' => 'code', 'text' => 'x', 'copy' => 'true'], ['code.copy must be a boolean']],
            'copy as int' => [['type' => 'code', 'text' => 'x', 'copy' => 1], ['code.copy must be a boolean']],
            'copy null' => [['type' => 'code', 'text' => 'x', 'copy' => null], ['code.copy must be a boolean']],
            'without text' => [['type' => 'code'], []],
        ];
    }

    /**
     * @param array<mixed> $block
     * @param list<string> $problems
     */
    #[DataProvider('blocks')]
    public function testProblems(array $block, array $problems): void
    {
        $this->assertSame($problems, CodeContent::problems($block));
        $this->assertSame($problems, DetailContent::blockProblems($block));
    }

    public function testProblemsAreFoundInNestedComposites(): void
    {
        $content = ['type' => 'composite', 'blocks' => [
            ['type' => 'heading', 'text' => 'Commands'],
            CodeContent::block('ok', true),
            ['type' => 'composite', 'blocks' => [['type' => 'code', 'text' => 'x', 'copy' => 'yes']]],
        ]];

        $this->assertSame(['code.copy must be a boolean'], DetailContent::blockProblems($content));
    }

    public function testOtherTypesMayCarryACopyKey(): void
    {
        // Klíč `copy` je součást kontraktu jen bloku `code`.
        $this->assertSame([], DetailContent::blockProblems(['type' => 'text', 'text' => 'x', 'copy' => 'whatever']));
    }
}
