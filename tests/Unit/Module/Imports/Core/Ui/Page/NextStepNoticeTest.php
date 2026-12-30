<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Ui\Page;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Feed\FeedTexts;
use Shipard\Module\Imports\Core\Areas\AreaFocus;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\EntryNoun;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Overview\NextStep;
use Shipard\Module\Imports\Core\Ui\Page\NextStepNotice;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Hláška „Další krok“ po dokončení převodu (#225 D9): účetní položky bez
 * účtu převod nedokončeným nedělají — hláška jen řekne, kolik jich zbývá.
 */
class NextStepNoticeTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function done(int $itemsWithoutAccount, string $language = 'en'): array
    {
        $catalog = $language === 'en' ? null : ConfigRuntimeFactory::fromItems(['imports.core.pageTexts' => [
            'next.done.title' => ['text' => 'Převod je hotový'],
            'next.done.text' => ['text' => 'Každá převáděná oblast je označená jako hotová.'],
            'next.done.itemAccounts' => ['text' => 'Zbývá doplnit účet u {count, plural, one {# účetní položky} few {# účetních položek} other {# účetních položek}}. Můžeš to udělat kdykoli.'],
        ]]);
        // Stav převodu hotová hláška nečte.
        $status = (new \ReflectionClass(ConversionStatus::class))->newInstanceWithoutConstructor();
        return (new NextStepNotice(new FeedTexts($catalog, 'imports.core.pageTexts', $language), PageFixture::telling()))
            ->of(NextStep::Done, $status, null, false, false, 'testSystem', $itemsWithoutAccount);
    }

    public function testDoneConversionSaysHowManyItemAccountsAreLeft(): void
    {
        $this->assertSame('Every area that is converted is marked as done.', self::done(0)['text']);
        $this->assertSame(
            'Every area that is converted is marked as done. The account is left to fill in for 1 accounting item. You can do it any time.',
            self::done(1)['text'],
        );
        $this->assertSame(
            'Každá převáděná oblast je označená jako hotová. Zbývá doplnit účet u 3 účetních položek. Můžeš to udělat kdykoli.',
            self::done(3, 'cs')['text'],
        );
        // Tón ani titulek se nemění — převod je hotový i s položkami bez účtu.
        $this->assertSame([self::done(0)['tone'], self::done(0)['title']], [self::done(7)['tone'], self::done(7)['title']]);
    }

    /** @return array<string, mixed> */
    private static function focused(NextStep $step, AreaFocus $focus): array
    {
        $status = (new \ReflectionClass(ConversionStatus::class))->newInstanceWithoutConstructor();
        return (new NextStepNotice(PageFixture::texts(), PageFixture::telling()))->of($step, $status, $focus, false, false, 'testSystem');
    }

    /**
     * #225 D19: oblast, které bez zápisů zbývají nálezy, hláška neposílá na
     * Převést — říká, kolik položek převést nejde a kde je důvod; vedle
     * konfliktu zmíní i ostatní nálezy.
     */
    public function testFindingsThatCannotBeConvertedAreNotAdvisedToConvert(): void
    {
        $findings = self::focused(NextStep::ShowFindings, new AreaFocus('Items', 'items', 'Items', AreaState::Findings, 7, findings: 3, otherFindings: 3));
        $this->assertSame('Next step: Items — Items: see what cannot be converted (3)', $findings['title']);
        $this->assertSame('warning', $findings['tone']);
        $this->assertStringContainsString('Convert has nothing more to write in the area', $findings['text']);
        $this->assertStringNotContainsString('Run the action Convert', $findings['text']);

        $locked = self::focused(NextStep::ShowFindingsLocked, new AreaFocus('Items', 'items', 'Items', AreaState::LockedToConvert, 7, findings: 2, otherFindings: 2));
        $this->assertSame('Next step: Items — Items: see what cannot be converted (2)', $locked['title']);
        $this->assertStringContainsString('Run the action Unlock', $locked['text']);

        $conflicts = static fn (int $other): string => self::focused(
            NextStep::ResolveConflicts,
            new AreaFocus('Items', 'items', 'Items', AreaState::Conflict, 7, conflicts: 1, otherFindings: $other),
        )['text'];
        $this->assertStringEndsWith('Others cannot be converted (2) — the button next to it shows why.', $conflicts(2));
        $this->assertStringEndsWith('not converting is always possible.', $conflicts(0));
    }

    /** #225 D21: Další krok jmenuje, co se rozhoduje — jménem z plánu oblasti, bez něj „hodnoty“. */
    public function testNextStepNamesWhatIsDecided(): void
    {
        $noun = new EntryNoun('{count, plural, one {# account} other {# accounts}}');
        $focus = static fn (?EntryNoun $noun): AreaFocus => new AreaFocus(
            'Chart',
            'accounts',
            'Accounts',
            AreaState::ToDecide,
            7,
            toDecide: 14,
            targetMissing: 1,
            proposals: 3,
            toChoose: 14,
            entryNoun: $noun,
        );

        $decide = self::focused(NextStep::DecideArea, $focus($noun));
        $this->assertSame('Next step: Chart — Accounts: decide 14 accounts', $decide['title']);
        $this->assertStringNotContainsString('entries of the map', strtolower($decide['text']));
        $this->assertSame('Next step: Chart — Accounts: decide 14 values', self::focused(NextStep::DecideArea, $focus(null))['title']);

        $choose = self::focused(NextStep::ChooseEntries, $focus($noun));
        $this->assertSame('Next step: Chart — Accounts: 14 accounts without a proposal', $choose['title']);
        $this->assertStringStartsWith('Shipard has no proposal for them.', $choose['text']);

        $this->assertStringStartsWith('Shipard has a proposal for 3 accounts.', self::focused(NextStep::ApproveProposals, $focus($noun))['text']);
        $this->assertSame(
            'Next step: Chart — Accounts: the target of 1 account does not exist',
            self::focused(NextStep::TargetMissing, $focus($noun))['title'],
        );
    }
}
