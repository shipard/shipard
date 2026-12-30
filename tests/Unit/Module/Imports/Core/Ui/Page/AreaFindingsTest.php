<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Ui\Page;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Feed\FeedTexts;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Preview\PreviewKinds;
use Shipard\Module\Imports\Core\Areas\Standard\StandardMissing;
use Shipard\Module\Imports\Core\Areas\Standard\StandardPlan;
use Shipard\Module\Imports\Core\Areas\UnresolvedReference;
use Shipard\Module\Imports\Core\Connector\ValueReference;
use Shipard\Module\Imports\Core\Ui\Page\AreaFindings;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Věty řádku oblasti o tom, co nejde převést (#225 D19): konflikty vedle
 * zápisů, jediný nález s důvodem, víc nálezů počtem — a osoby se nejmenují.
 */
class AreaFindingsTest extends TestCase
{
    private static function plan(): ConversionPlan
    {
        return ConversionPlan::fromArray(['steps' => [
            ['id' => 'codebooks', 'name' => 'Codebooks', 'areas' => [
                ['id' => 'units', 'name' => 'Units', 'table' => 'core_units'],
                ['id' => 'centers', 'name' => 'Centers', 'table' => 'economy_codebooks_cost_centers', 'references' => ['units']],
            ]],
            ['id' => 'persons', 'name' => 'Persons', 'areas' => [
                ['id' => 'persons', 'name' => 'Persons', 'table' => 'base_persons_persons', 'preview' => ['kind' => PreviewKinds::PERSONS]],
            ]],
        ]]);
    }

    private static function findings(string $language = 'en'): AreaFindings
    {
        $catalog = $language === 'en' ? null : ConfigRuntimeFactory::fromItems(['imports.core.pageTexts' => [
            'item.findings' => ['text' => '{count, plural, one {# položka nejde převést} few {# položky nejdou převést} other {# položek nejde převést}}.'],
        ]]);
        return new AreaFindings(new FeedTexts($catalog, 'imports.core.pageTexts', $language), null, [], self::plan());
    }

    private static function unresolved(string $area, string $reason, ?string $label): AreaDiffItem
    {
        return new AreaDiffItem(AreaDiffGroup::Unresolved, 'K1', 'Copy A4', entryId: 11, unresolved: [
            new UnresolvedReference('unit', ValueReference::parse(['map' => $area, 'key' => 'str']), $reason, 'core_units', area: $area, label: $label),
        ]);
    }

    public function testConflictsAreToldNextToTheWritesOnly(): void
    {
        $findings = self::findings();

        // Je co zapsat: štítek konflikt neříká, věta ano.
        $writes = PageFixture::area('centers', AreaState::ToConvert, groups: ['create' => 3, 'conflict' => 2]);
        $this->assertSame('Conflicts to resolve: 2 — Convert will not change them.', $findings->sentence($writes));
        // Oblast, která na konfliktu stojí, ho má na štítku; hotová a bez konfliktu nic.
        $this->assertNull($findings->sentence(PageFixture::area('centers', AreaState::Conflict, groups: ['conflict' => 2])));
        $this->assertNull($findings->conflicts(PageFixture::area('centers', AreaState::LockedToConvert, groups: ['create' => 3, 'conflict' => 2])));
        $this->assertNull($findings->sentence(PageFixture::area('centers', AreaState::ToConvert, groups: ['create' => 3])));
        $this->assertNull($findings->sentence(PageFixture::area('centers', AreaState::Ready, groups: ['unchanged' => 3])));
        // Konflikt jiného důvodu konfliktem k vyřešení není — je to položka, která nejde převést.
        $keyChanged = PageFixture::area('centers', AreaState::ToConvert, groups: ['create' => 3, 'conflict' => 1], reasons: ['conflict' => AreaDiffItem::REASON_KEY_CHANGED]);
        $this->assertNull($findings->conflicts($keyChanged));
        $this->assertNull($findings->sentence($keyChanged), 'dokud je co zapsat, nálezy říká jen počet');
        $stuck = PageFixture::area('centers', AreaState::Findings, groups: ['conflict' => 1], reasons: ['conflict' => AreaDiffItem::REASON_KEY_CHANGED]);
        $this->assertStringStartsWith('1 entry cannot be converted: conflict 0 — ', (string) $findings->sentence($stuck));
    }

    public function testSingleFindingSaysItsReasonAndMoreAreCounted(): void
    {
        $findings = self::findings();

        // Blokace: důvod od konektoru, tečka jen jedna.
        $blocked = PageFixture::area('centers', AreaState::Findings, groups: ['blocked' => 1, 'unchanged' => 4], reasons: ['blocked' => 'The kind has no type.']);
        $this->assertSame('1 entry cannot be converted: blocked 0 — The kind has no type.', $findings->sentence($blocked));

        // Nevyřešený odkaz jmenuje popisek odkazované hodnoty a její oblast, ne klíč.
        $reference = PageFixture::area('centers', AreaState::Findings, plan: new AreaDiff([
            self::unresolved('units', UnresolvedReference::NOT_CONVERTED, 'Page'),
        ]));
        $this->assertSame('1 entry cannot be converted: Copy A4 — Unit: Page is not converted according to the map Units.', $findings->sentence($reference));
        // Bez popisku zůstává klíč.
        $bare = PageFixture::area('centers', AreaState::Findings, plan: new AreaDiff([self::unresolved('units', UnresolvedReference::UNDECIDED, null)]));
        $this->assertStringContainsString('str waits for a decision in the map Units', (string) $findings->sentence($bare));

        // Víc nálezů: jen počet — i vedle konfliktu, na kterém oblast stojí.
        $more = PageFixture::area('centers', AreaState::Findings, groups: ['blocked' => 2, 'unresolved' => 1]);
        $this->assertSame('3 entries cannot be converted.', $findings->sentence($more));
        $this->assertSame('3 položky nejdou převést.', self::findings('cs')->sentence($more));
        $both = PageFixture::area('centers', AreaState::Conflict, groups: ['conflict' => 1, 'blocked' => 2]);
        $this->assertSame('2 entries cannot be converted.', $findings->sentence($both));
        // Je-li co zapsat, řekne věta jen konflikty; hotová oblast větu nemá.
        $mixed = PageFixture::area('centers', AreaState::ToConvert, groups: ['create' => 1, 'conflict' => 1, 'blocked' => 2]);
        $this->assertSame('Conflicts to resolve: 1 — Convert will not change them.', $findings->sentence($mixed));
        $this->assertNull($findings->sentence(PageFixture::area('centers', AreaState::LockedToConvert, groups: ['blocked' => 2])));
        // Položka bez cíle se rozhoduje znovu — mezi tyhle nálezy nepatří.
        $this->assertNull($findings->sentence(PageFixture::area('centers', AreaState::ToDecide, groups: ['targetMissing' => 2])));
    }

    public function testPersonsAreNeverNamed(): void
    {
        $findings = self::findings();

        // Oblast osob: důvod ano, jméno položky ne.
        $person = PageFixture::area('persons', AreaState::Findings, groups: ['blocked' => 1], reasons: ['blocked' => 'No country.'], preview: PreviewKinds::PERSONS);
        $this->assertSame('1 entry cannot be converted: No country.', $findings->sentence($person));
        $this->assertTrue(AreaFindings::isPersonal($person->area));
        $this->assertFalse(AreaFindings::isPersonal(PageFixture::area('centers', AreaState::Ready)->area));

        // Odkaz na osobu: důvod by ji jmenoval — zůstane počet.
        $toPerson = PageFixture::area('centers', AreaState::Findings, plan: new AreaDiff([
            self::unresolved('persons', UnresolvedReference::NOT_CONVERTED, 'Jan Novák'),
        ]));
        $this->assertSame('1 entry cannot be converted.', $findings->sentence($toPerson));
    }

    public function testDefaultsThatCannotBeFilledSayWhy(): void
    {
        $blocked = new StandardPlan(['accountChart' => StandardMissing::blocked(StandardMissing::BLOCKED_NO_CHART_KIND)]);
        $area = PageFixture::area('centers', AreaState::Findings, AreaMode::Standard, groups: ['unchanged' => 2], standard: $blocked);

        $this->assertSame(1, $area->stuckFindings());
        $this->assertStringStartsWith('Cannot be converted: ', (string) self::findings()->sentence($area));
        $this->assertStringEndsNotWith('..', (string) self::findings()->sentence($area));
    }
}
