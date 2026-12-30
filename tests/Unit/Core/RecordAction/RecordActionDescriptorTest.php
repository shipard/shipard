<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\RecordAction;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\RecordAction\RecordActionConfirm;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionDialog;
use Shipard\Core\RecordAction\RecordActionField;
use Shipard\Core\RecordAction\RecordActionFile;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;

/**
 * Datové třídy akce záznamu (#172 D12–D14): popis akce, dialog, výsledek,
 * chyba vstupu a vstup. Tvar hlídá konstruktor — popis mimo kontrakt je
 * výjimka z `describe()`.
 */
class RecordActionDescriptorTest extends TestCase
{
    public function testMinimalDescriptor(): void
    {
        $descriptor = new RecordActionDescriptor('Verify connection');

        $this->assertSame(
            ['label' => 'Verify connection', 'variant' => 'secondary', 'confirm' => null, 'dialog' => null],
            $descriptor->toArray(),
        );
        $this->assertSame([], $descriptor->fields());
    }

    public function testDescriptorWithIconAndConfirm(): void
    {
        $descriptor = new RecordActionDescriptor('Delete', RecordActionDescriptor::DANGER, 'trash', 'Really?');

        $this->assertSame(
            ['label' => 'Delete', 'variant' => 'danger', 'icon' => 'trash', 'confirm' => 'Really?', 'dialog' => null],
            $descriptor->toArray(),
        );
    }

    public function testDescriptorWithDialog(): void
    {
        $password = RecordActionField::password('password', 'Password', required: true);
        $descriptor = new RecordActionDescriptor(
            'Upload',
            RecordActionDescriptor::PRIMARY,
            dialog: new RecordActionDialog('Upload certificate', [$password], 'Intro', 'Send'),
        );

        $this->assertSame([$password], $descriptor->fields());
        $this->assertSame([
            'label' => 'Upload',
            'variant' => 'primary',
            'confirm' => null,
            'dialog' => [
                'title' => 'Upload certificate',
                'intro' => 'Intro',
                'submitLabel' => 'Send',
                'fields' => [['id' => 'password', 'type' => 'password', 'label' => 'Password', 'required' => true]],
            ],
        ], $descriptor->toArray());
    }

    public function testDialogWithoutFieldsIsAllowed(): void
    {
        $this->assertSame(
            ['title' => 'Sure?', 'intro' => null, 'submitLabel' => null, 'fields' => []],
            (new RecordActionDialog('Sure?'))->toArray(),
        );
    }

    public function testWideDialogWithSideContent(): void
    {
        $side = [['type' => 'text', 'text' => 'What happens']];
        $dialog = new RecordActionDialog('T', size: RecordActionDialog::SIZE_WIDE, side: $side);

        $this->assertSame(
            ['title' => 'T', 'intro' => null, 'submitLabel' => null, 'fields' => [], 'size' => 'wide', 'side' => $side],
            $dialog->toArray(),
        );
    }

    public function testLiveFlagIsOnTheDialog(): void
    {
        $descriptor = new RecordActionDescriptor('A', dialog: new RecordActionDialog('T'));

        $this->assertArrayNotHasKey('live', $descriptor->toArray()['dialog']);
        $this->assertTrue($descriptor->toArray(true)['dialog']['live']);
    }

    public function testDeferredDescriptionIsOnlyForTheLiveDialog(): void
    {
        $dialog = new RecordActionDialog('T', deferred: true);

        // Popis při otevření umí jen živý dialog — běžnému by ho nikdo nedodal.
        $this->assertArrayNotHasKey('deferred', $dialog->toArray());
        $this->assertSame(['live' => true, 'deferred' => true], array_slice($dialog->toArray(true), -2, null, true));
        $this->assertArrayNotHasKey('deferred', (new RecordActionDialog('T'))->toArray(true));
    }

    public function testSubmitDisabledIsOnTheDialog(): void
    {
        $this->assertArrayNotHasKey('submitDisabled', (new RecordActionDialog('T'))->toArray(true));
        $this->assertTrue((new RecordActionDialog('T', submitDisabled: true))->toArray()['submitDisabled']);
        $this->assertTrue((new RecordActionDialog('T', submitDisabled: true))->toArray(true)['submitDisabled']);
    }

    public function testConfirmBeforeSubmitIsOnTheDialog(): void
    {
        $this->assertArrayNotHasKey('confirm', (new RecordActionDialog('T'))->toArray(true));

        $confirm = new RecordActionConfirm('confirm_ab12', 'The change discards something', 'It cannot be undone.', ['Decisions are dropped.'], 'Save');
        $expected = [
            'name' => 'confirm_ab12',
            'title' => 'The change discards something',
            'text' => 'It cannot be undone.',
            'items' => ['Decisions are dropped.'],
            'submitLabel' => 'Save',
        ];
        $this->assertSame($expected, (new RecordActionDialog('T', confirm: $confirm))->toArray()['confirm']);
        $this->assertSame($expected, (new RecordActionDialog('T', confirm: $confirm))->toArray(true)['confirm'], 'živý dialog ho nese s každým popisem');

        $this->assertSame(
            ['name' => 'sure', 'title' => 'Sure?', 'text' => 'Really.', 'items' => [], 'submitLabel' => null],
            (new RecordActionConfirm('sure', 'Sure?', 'Really.'))->toArray(),
        );
    }

    public function testLiveActionNeedsADialog(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        (new RecordActionDescriptor('A'))->toArray(true);
    }

    public function testFieldsOfAGroupFollowOneAnother(): void
    {
        $field = static fn (string $id, ?string $group): RecordActionField => $group === null
            ? RecordActionField::text($id, 'L')
            : RecordActionField::text($id, 'L')->inGroup($group);

        $dialog = new RecordActionDialog('T', [$field('a', 'One'), $field('b', 'One'), $field('c', null), $field('d', 'Two')]);
        $this->assertCount(4, $dialog->fields);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("fields of the group 'One' must follow one another");
        new RecordActionDialog('T', [$field('a', 'One'), $field('b', 'Two'), $field('c', 'One')]);
    }

    /** @param callable(): mixed $build */
    #[DataProvider('invalid')]
    public function testShapeOutsideContractThrows(callable $build, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $build();
    }

    /** @return array<string, array{callable(): mixed, string}> */
    public static function invalid(): array
    {
        $field = static fn (): RecordActionField => RecordActionField::text('name', 'Name');

        return [
            'prázdný popisek' => [static fn () => new RecordActionDescriptor(' '), 'needs a label'],
            'neznámá varianta' => [static fn () => new RecordActionDescriptor('A', 'success'), "variant 'success'"],
            'prázdná ikona' => [static fn () => new RecordActionDescriptor('A', icon: ''), 'icon must not be empty'],
            'prázdné potvrzení' => [static fn () => new RecordActionDescriptor('A', confirm: ''), 'confirm must not be empty'],
            'potvrzení i dialog' => [
                static fn () => new RecordActionDescriptor('A', confirm: 'Sure?', dialog: new RecordActionDialog('T')),
                'cannot also have a confirm text',
            ],
            'dialog bez titulku' => [static fn () => new RecordActionDialog(''), 'needs a title'],
            'dialog s prázdným úvodem' => [static fn () => new RecordActionDialog('T', [], ''), 'intro must not be empty'],
            'dialog s prázdným tlačítkem' => [static fn () => new RecordActionDialog('T', [], null, ' '), 'submitLabel must not be empty'],
            'pole není pole dialogu' => [
                static fn () => new RecordActionDialog('T', [['id' => 'name']]),
                'fields[0] must be a RecordActionField',
            ],
            'pole není seznam' => [
                static fn () => new RecordActionDialog('T', ['name' => $field()]),
                'fields must be a list',
            ],
            'id pole dvakrát' => [
                static fn () => new RecordActionDialog('T', [$field(), $field()]),
                "field id 'name' is used twice",
            ],
            'neznámá velikost dialogu' => [static fn () => new RecordActionDialog('T', size: 'huge'), "size 'huge'"],
            'obsah vedle polí mimo sdílené typy' => [
                static fn () => new RecordActionDialog('T', side: [['type' => 'html', 'html' => '<b>x</b>']]),
                "dialog side[0] uses type 'html'",
            ],
            'odkaz obsahu vedle polí na jinou akci než náhled' => [
                static fn () => new RecordActionDialog('T', side: [[
                    'type' => 'table', 'columns' => [['id' => 'name', 'label' => 'Name', 'link' => true]],
                    'rows' => [['name' => 'A', '_action' => ['kind' => 'open_viewer', 'target' => ['viewerId' => 'x.y']]]],
                ]]),
                'rows[0]._action must be an open_detail action',
            ],
            'náhled z obsahu vedle polí bez záznamu' => [
                static fn () => new RecordActionDialog('T', side: [['type' => 'composite', 'blocks' => [[
                    'type' => 'table', 'columns' => [['id' => 'name', 'label' => 'Name', 'link' => true]],
                    'rows' => [['name' => 'A', '_action' => ['kind' => 'open_detail', 'target' => ['viewerId' => 'x.y']]]],
                ]]]]),
                'rows[0]._action needs a target {viewerId, recordId}',
            ],
            'obsah vedle polí s akcemi' => [
                static fn () => new RecordActionDialog('T', side: [['type' => 'actions', 'actions' => []]]),
                'does not start another action',
            ],
            'potvrzení dialogu bez titulku' => [static fn () => new RecordActionConfirm('sure', ' ', 'Text'), 'confirm needs a title'],
            'potvrzení dialogu bez textu i řádků' => [static fn () => new RecordActionConfirm('sure', 'Sure?'), 'needs a text or items'],
            'potvrzení dialogu s prázdným textem' => [static fn () => new RecordActionConfirm('sure', 'Sure?', ' '), 'text must not be empty'],
            'potvrzení dialogu s prázdným řádkem' => [
                static fn () => new RecordActionConfirm('sure', 'Sure?', items: ['One', '']),
                'items[1] must be a non-empty text',
            ],
            'potvrzení dialogu s prázdným tlačítkem' => [
                static fn () => new RecordActionConfirm('sure', 'Sure?', 'Text', submitLabel: ''),
                'submitLabel must not be empty',
            ],
            'jméno potvrzení mimo tvar id pole' => [static fn () => new RecordActionConfirm('Sure me', 'Sure?', 'Text'), "name 'Sure me' is not valid"],
            'jméno potvrzení shodné s polem' => [
                static fn () => new RecordActionDialog('T', [$field()], confirm: new RecordActionConfirm('name', 'Sure?', 'Text')),
                "confirm name 'name' is also a field id",
            ],
            'výsledek bez zprávy' => [static fn () => new RecordActionResult(''), 'needs a message'],
            'výsledek s neznámou úrovní' => [static fn () => new RecordActionResult('Done', 'error'), "level 'error'"],
            'chyba vstupu bez chyb' => [static fn () => new RecordActionValidationException([]), 'at least one error'],
            'chyba vstupu s prázdným textem' => [
                static fn () => new RecordActionValidationException(['password' => '']),
                'must be {field: message}',
            ],
        ];
    }

    public function testResultLevels(): void
    {
        $this->assertSame(['message' => 'Done', 'level' => 'success'], RecordActionResult::success('Done')->toArray());
        $this->assertSame(['message' => 'Note', 'level' => 'info'], RecordActionResult::info('Note')->toArray());
        $this->assertSame(['message' => 'Hm', 'level' => 'warning'], RecordActionResult::warning('Hm')->toArray());
        $this->assertSame('success', (new RecordActionResult('Done'))->level);
    }

    public function testValidationExceptionCarriesFieldErrors(): void
    {
        $this->assertSame(
            ['password' => 'Wrong password'],
            RecordActionValidationException::field('password', 'Wrong password')->fieldErrors(),
        );
        $this->assertSame(['_form' => 'Cannot store'], RecordActionValidationException::form('Cannot store')->fieldErrors());
        $this->assertSame(
            ['a' => 'A', 'b' => 'B'],
            (new RecordActionValidationException(['a' => 'A', 'b' => 'B']))->fieldErrors(),
        );
    }

    public function testInputGivesTypedValuesAndFiles(): void
    {
        $paidAt = new \DateTimeImmutable('2026-11-25 14:30');
        $file = new RecordActionFile('/tmp/php123', 'cert.p12', 2048, 'application/x-pkcs12');
        $input = new RecordActionInput(
            ['title' => 'Main', 'note' => null, 'notify' => true, 'copies' => 2, 'paidAt' => $paidAt],
            ['certificate' => $file],
        );

        $this->assertSame('Main', $input->string('title'));
        $this->assertNull($input->string('note'));
        $this->assertNull($input->string('copies'), 'číslo není text');
        $this->assertSame(2, $input->value('copies'));
        $this->assertNull($input->value('unknown'));
        $this->assertTrue($input->bool('notify'));
        $this->assertFalse($input->bool('unknown'));
        $this->assertSame($paidAt, $input->dateTime('paidAt'));
        $this->assertNull($input->dateTime('title'));
        $this->assertSame($file, $input->file('certificate'));
        $this->assertNull($input->file('title'));
        $this->assertSame(['title', 'note', 'notify', 'copies', 'paidAt'], array_keys($input->values()));
    }

    public function testInputKnowsWhatWasConfirmed(): void
    {
        $this->assertFalse((new RecordActionInput(['drop' => true]))->confirmed('confirm_ab12'), 'bez potvrzení');

        $input = new RecordActionInput(['drop' => true], [], 'confirm_ab12');
        $this->assertTrue($input->confirmed('confirm_ab12'));
        $this->assertFalse($input->confirmed('confirm_cd34'), 'jiný otisk = jiné potvrzení');
        $this->assertArrayNotHasKey('confirm_ab12', $input->values(), 'potvrzení není hodnota pole');
    }

    public function testInputDumpDoesNotShowValues(): void
    {
        $input = new RecordActionInput(
            ['password' => 'hunter2-secret'],
            ['certificate' => new RecordActionFile('/tmp/php123', 'private-name.p12', 1, 'application/octet-stream')],
        );

        $dump = print_r($input, true);

        $this->assertStringNotContainsString('hunter2-secret', $dump);
        $this->assertStringNotContainsString('private-name', $dump);
        $this->assertStringContainsString('password', $dump);
        $this->assertStringContainsString('certificate', $dump);
    }
}
