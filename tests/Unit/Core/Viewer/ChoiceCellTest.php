<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Viewer;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleUiExtensions;
use Shipard\Core\Viewer\ChoiceCell;
use Shipard\Core\Viewer\Detail\DetailContent;

/**
 * Buňka s výběrem (#225 D9): tvar, kontrola kontraktu a pravidlo, kdo
 * výběr dostane.
 */
class ChoiceCellTest extends TestCase
{
    private const string ACTION = 'test.uiExtensions.choose';
    private const string TABLE = 'test_rows';

    /** @return array{choice: array<string, mixed>} */
    private function cell(?int $value = null, ?array $resolved = null): array
    {
        return ChoiceCell::cell(
            self::ACTION,
            self::TABLE,
            15,
            'target',
            ['table' => 'test_targets', 'filter' => ['level' => 4], 'prefer' => ['prefix' => '518']],
            $value,
            $resolved,
            'Choose',
        );
    }

    private function extensions(bool $admin = false): ModuleUiExtensions
    {
        return ModuleUiExtensions::fromModules([ModuleDefinition::fromArray([
            'id' => 'test.uiExtensions',
            'name' => 'addon',
            'recordActions' => [
                ['id' => 'choose', 'table' => self::TABLE, 'class' => 'Shipard\\Module\\Test\\UiExtensions\\FixtureChoiceAction', 'admin' => $admin],
            ],
        ])]);
    }

    public function testCellHasTheContractShape(): void
    {
        $this->assertSame(['choice' => [
            'action' => ['id' => self::ACTION, 'target' => ['table' => self::TABLE, 'recordId' => 15]],
            'field' => 'target',
            'lookup' => ['table' => 'test_targets', 'filter' => ['level' => 4], 'prefer' => ['prefix' => '518']],
            'value' => null,
            'resolved' => null,
            'placeholder' => 'Choose',
        ]], $this->cell());
    }

    public function testResolvedGoesOnlyWithAValue(): void
    {
        $this->assertNull($this->cell(null, ['primary' => '518100'])['choice']['resolved']);
        $this->assertSame(['primary' => '518100'], $this->cell(7, ['primary' => '518100'])['choice']['resolved']);
    }

    public function testValidCellHasNoProblems(): void
    {
        $this->assertSame([], ChoiceCell::problems($this->cell(7, ['primary' => '518100', 'secondary' => 'Služby'])));
    }

    public function testChoiceWithoutActionFieldOrLookupIsAProblem(): void
    {
        $cell = $this->cell();

        $noAction = $cell;
        unset($noAction['choice']['action']);
        $this->assertSame(['choice needs an action with an id'], ChoiceCell::problems($noAction));

        $noTarget = $cell;
        unset($noTarget['choice']['action']['target']);
        $this->assertSame(['choice action needs a target {table, recordId}'], ChoiceCell::problems($noTarget));

        $noField = $cell;
        $noField['choice']['field'] = '';
        $this->assertSame(['choice needs the id of the action field'], ChoiceCell::problems($noField));

        $noLookup = $cell;
        $noLookup['choice']['lookup'] = ['filter' => []];
        $this->assertSame(['choice needs a lookup with a table'], ChoiceCell::problems($noLookup));
    }

    public function testFilterAndValueShapesAreChecked(): void
    {
        $cell = $this->cell();
        $cell['choice']['lookup']['prefer'] = ['prefix' => ['518']];
        $cell['choice']['value'] = '7';
        $cell['choice']['resolved'] = 'x';

        $this->assertSame([
            'choice lookup.prefer.prefix must be a scalar',
            'choice value must be a positive record id or null',
            'choice resolved must be {primary, secondary?} or null',
        ], ChoiceCell::problems($cell));
    }

    public function testCellRefusesAnInvalidChoice(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ChoiceCell::cell(self::ACTION, self::TABLE, 0, 'target', ['table' => 'test_targets']);
    }

    public function testProblemsInNameTheCell(): void
    {
        $broken = ['choice' => ['field' => 'target']];
        $problems = ChoiceCell::problemsIn(['name' => 'Row', 'target' => $broken, 'tags' => [['text' => 'A']]], 'cells');

        $this->assertSame('cells.target: choice needs an action with an id', $problems[0]);
        $this->assertCount(2, $problems);
    }

    public function testTableBlockWithABrokenChoiceIsAContentProblem(): void
    {
        $block = ['type' => 'table', 'columns' => [['id' => 'name', 'label' => 'Name']], 'rows' => [
            ['name' => 'Row', 'target' => $this->cell()],
            ['name' => 'Row', 'target' => ['choice' => []]],
        ]];

        $problems = DetailContent::blockProblems(['type' => 'composite', 'blocks' => [$block]]);
        $this->assertStringStartsWith('table rows[1].target: ', $problems[0]);

        $block['rows'] = [$block['rows'][0]];
        $this->assertSame([], DetailContent::blockProblems($block));
    }

    public function testOfferedToTheUserWhoMayRunTheAction(): void
    {
        $this->assertTrue(ChoiceCell::offered($this->extensions(), self::TABLE, self::ACTION, false, false));
    }

    public function testNotOfferedInAReadOnlyDataSource(): void
    {
        $this->assertFalse(ChoiceCell::offered($this->extensions(), self::TABLE, self::ACTION, true, true));
    }

    public function testNotOfferedWithoutTheAction(): void
    {
        $this->assertFalse(ChoiceCell::offered(null, self::TABLE, self::ACTION, true, false));
        $this->assertFalse(ChoiceCell::offered($this->extensions(), self::TABLE, 'test.uiExtensions.other', true, false));
        $this->assertFalse(ChoiceCell::offered($this->extensions(), 'other_table', self::ACTION, true, false));
    }

    public function testAdminActionIsOfferedOnlyToAdmins(): void
    {
        $this->assertFalse(ChoiceCell::offered($this->extensions(admin: true), self::TABLE, self::ACTION, false, false));
        $this->assertTrue(ChoiceCell::offered($this->extensions(admin: true), self::TABLE, self::ACTION, true, false));
    }
}
