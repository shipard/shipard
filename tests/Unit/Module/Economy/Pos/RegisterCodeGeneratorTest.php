<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Pos\RegisterCodeGenerator;
use Shipard\Tests\Fixtures\Core\Database\RecordCodeDb;

/** Kód kasy z názvu (#224 U1). */
class RegisterCodeGeneratorTest extends TestCase
{
    use RecordCodeDb;

    public function testCodeIsSlugOfTheName(): void
    {
        $this->assertSame('prodejna', RegisterCodeGenerator::compose('Prodejna', []));
        $this->assertSame('kasa-u-vychodu', RegisterCodeGenerator::compose('  Kasa   u východu! ', []));
    }

    public function testTakenCodeGetsSuffix(): void
    {
        $taken = ['prodejna' => true, 'prodejna-2' => true];
        $this->assertSame('prodejna-3', RegisterCodeGenerator::compose('Prodejna', $taken));
    }

    public function testNameWithoutUsableCharacterFallsBack(): void
    {
        $this->assertSame('register', RegisterCodeGenerator::compose('—', []));
        $this->assertSame('register-2', RegisterCodeGenerator::compose('!!!', ['register' => true]));
    }

    public function testLongNameIsCutToColumnLength(): void
    {
        $code = RegisterCodeGenerator::compose(str_repeat('abc ', 30), []);
        $this->assertLessThanOrEqual(RegisterCodeGenerator::MAX_LENGTH, strlen($code));
    }

    public function testGenerateSkipsCodesOfOtherRegistersIncludingTrash(): void
    {
        $store = new \ArrayObject(['rows' => [
            ['id' => 1, 'name' => 'Bar', 'code' => 'Bar', 'docState' => 90],
            ['id' => 2, 'name' => 'Bar', 'code' => null, 'docState' => 40],
        ]]);
        $generator = new RegisterCodeGenerator($this->recordCodeDb($store, 'cash_desk'));

        $this->assertSame('bar-2', $generator->generate(['name' => 'Bar']));
        // Vlastní kód existující kasy obsazený není.
        $this->assertSame('bar', $generator->generate(['id' => 1, 'name' => 'Bar']));
        $this->assertSame(['id' => 1, 'name' => 'Bar', 'deleted' => true], $generator->holder('BAR', 2));
        // Kód obsazený nad rámec databáze (souběžný zápis při doplnění).
        $this->assertSame('bar-3', $generator->generate(['name' => 'Bar'], ['bar-2' => true]));
    }
}
