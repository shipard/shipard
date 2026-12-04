<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core\Numbering;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Docs\Core\Numbering\DocNumberFormula;

/**
 * Číslo dokladu ze vzorce řady (#110 D17, #185 D111) — výpočet sdílený
 * přidělením čísla a převodem dokladů.
 */
final class DocNumberFormulaTest extends TestCase
{
    public function testNumberFollowsThePatternOfTheSeries(): void
    {
        $this->assertSame('12310007', DocNumberFormula::number('%D%y%C%4', '1', '1', '2023', 7));
        $this->assertSame('60240012', DocNumberFormula::number('%D%y%C%4', '', '60', '2024', 12));
        $this->assertSame('FV-2023/0007', DocNumberFormula::number('FV-%Y/%4', '9', '1', '2023', 7));
    }

    public function testAnotherCodeYearOrSequenceGivesAnotherNumber(): void
    {
        $number = DocNumberFormula::number('%D%y%C%4', '1', '1', '2023', 7);
        $this->assertNotSame($number, DocNumberFormula::number('%D%y%C%4', '2', '1', '2023', 7));
        $this->assertNotSame($number, DocNumberFormula::number('%D%y%C%4', '1', '2', '2023', 7));
        $this->assertNotSame($number, DocNumberFormula::number('%D%y%C%4', '1', '1', '2024', 7));
        $this->assertNotSame($number, DocNumberFormula::number('%D%y%C%4', '1', '1', '2023', 8));
    }

    public function testYearLabelIsAskedOnlyByAPatternWithTheYear(): void
    {
        $asked = 0;
        $label = static function () use (&$asked): string {
            $asked++;
            return '2023';
        };
        $this->assertSame('F10007', DocNumberFormula::number('F%C%4', '1', '1', $label, 7));
        $this->assertSame(0, $asked);
        $this->assertSame('F230007', DocNumberFormula::number('F%y%4', '1', '1', $label, 7));
        $this->assertSame(1, $asked);
    }

    public function testDocIdCodeComesFromTheDocumentTypes(): void
    {
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(
            static fn (string $key): mixed => $key === 'docs.core.docTypes' ? ['invno' => ['doc_id_code' => 1], 'cmnbkp' => ['doc_id_code' => '60'], 'bare' => []] : null,
        );
        $this->assertSame('1', DocNumberFormula::docIdCode($config, 'invno'));
        $this->assertSame('60', DocNumberFormula::docIdCode($config, 'cmnbkp'));
        $this->assertSame('', DocNumberFormula::docIdCode($config, 'bare'));
        $this->assertSame('', DocNumberFormula::docIdCode($config, 'unknown'));
        $this->assertSame('', DocNumberFormula::docIdCode($config, ''));
        $this->assertSame('', DocNumberFormula::docIdCode(null, 'invno'));
    }

    public function testYearLabelWithoutAFiscalYearIsTheYearOfTheAccountingDate(): void
    {
        $this->assertSame('2023', DocNumberFormula::yearLabel(null, null, '2023-02-14'));
        $this->assertSame('2023', DocNumberFormula::yearLabel(null, 5, '2023-02-14'));
        $this->assertSame(date('Y'), DocNumberFormula::yearLabel(null, null, ''));
    }
}
