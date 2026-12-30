<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Maps;

use PHPUnit\Framework\TestCase;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Maps\EntryUsage;

/**
 * Kdo hodnotu mapy používá (#225 D22): položky převáděných oblastí
 * (`need_count`) a doklady (`stats.count`, jen když se převádí oblast
 * záznamů, která na oblast mapy odkazuje) — a věta, co Nepřevádět udělá.
 */
class EntryUsageTest extends TestCase
{
    private const PLAN_FILE = __DIR__ . '/../../../../../../modules/imports/core/config/conversionPlan.jsonc';

    private static function plan(): ConversionPlan
    {
        return ConversionPlan::fromArray(ConfigLocalizer::localize(JsoncParser::parseFile(self::PLAN_FILE), 'en'));
    }

    /** @param array<string, mixed> $entry */
    private static function usage(array $entry, string $area = 'accounts', AreaMode $documents = AreaMode::Source): EntryUsage
    {
        $plan = self::plan();
        return EntryUsage::of($entry, $plan->area($area), $plan, ['documents' => $documents]);
    }

    public function testItemsComeFromTheNeedCountAndRecordsFromTheStats(): void
    {
        $used = self::usage(['need' => 2, 'need_count' => 3, 'stats' => ['count' => 120, 'countTotal' => 400]]);
        $this->assertSame([3, 120, false], [$used->items, $used->records, $used->soft]);
        $this->assertTrue($used->isUsed());

        // Statistika uložená jako JSON (holý řádek tabulky, jak ho dostává akce).
        $this->assertSame(120, self::usage(['need' => 2, 'stats' => '{"count":120}'])->records);
        // Bez použití v období a bez odkazů hodnotu nikdo nepoužívá.
        $unused = self::usage(['need' => 0, 'need_count' => null, 'stats' => ['count' => 0, 'countTotal' => 9]]);
        $this->assertFalse($unused->isUsed());
        $this->assertNull($unused->sentence(null, '343100', ask: true));
    }

    public function testDocumentsCountOnlyWhenTheRecordsAreaIsConvertedAndRefersToTheArea(): void
    {
        $entry = ['need' => 1, 'need_count' => 2, 'stats' => ['count' => 50]];
        // Doklady se nepřevádějí: na hodnotu žádný doklad nečeká.
        foreach ([AreaMode::Skip, AreaMode::Undecided] as $mode) {
            $usage = self::usage($entry, documents: $mode);
            $this->assertSame([2, 0, true], [$usage->items, $usage->records, $usage->soft], $mode->value);
        }
        // Oblast, na kterou Doklady neodkazují, použití v dokladech nepočítá.
        $plan = self::plan();
        $referenced = $plan->area('documents')?->references ?? [];
        $this->assertContains('accounts', $referenced);
        foreach ($plan->areas() as $area) {
            if ($area->fromSource && !$area->isRecords() && !$area->isSettings() && !in_array($area->id, $referenced, true)) {
                $this->assertSame(0, self::usage(['need' => 2, 'stats' => ['count' => 7]], $area->id)->records, $area->id);
                return;
            }
        }
        $this->fail('The plan has no map area that documents do not refer to.');
    }

    public function testSentenceSaysWhoUsesTheValueAndWhatHappensToThem(): void
    {
        $say = static fn (array $entry, bool $ask = true, AreaMode $documents = AreaMode::Source): ?string
            => self::usage($entry, documents: $documents)->sentence(null, '343100 VAT', $ask);

        $this->assertSame(
            'The value 343100 VAT is used by other converted records (3) and by documents (120×). They are not converted without it. Really not convert it?',
            $say(['need' => 2, 'need_count' => 3, 'stats' => ['count' => 120]]),
        );
        // Nulová část se vynechá.
        $this->assertSame(
            'The value 343100 VAT is used by documents (120×). They are not converted without it. Really not convert it?',
            $say(['need' => 2, 'need_count' => 0, 'stats' => ['count' => 120]]),
        );
        $this->assertSame(
            'The value 343100 VAT is used by other converted records (3). They are not converted without it.',
            $say(['need' => 2, 'need_count' => 3, 'stats' => []], false),
        );
        // Odkaz, který smí zůstat prázdný: odkazující záznamy se převedou bez hodnoty.
        $this->assertSame(
            'The value 343100 VAT is used by other converted records (3). They are converted without it. Really not convert it?',
            $say(['need' => 1, 'need_count' => 3, 'stats' => ['count' => 120]], true, AreaMode::Skip),
        );
    }
}
