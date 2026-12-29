<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\RecordAction;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\RecordAction\RecordActionField;

/**
 * Pole dialogu akce záznamu (#172 D13): tvar pro frontend podle typu,
 * validace deklarace a převod dat.
 */
class RecordActionFieldTest extends TestCase
{
    public function testEveryTypeHasAFactory(): void
    {
        $fields = [
            RecordActionField::text('a', 'A'),
            RecordActionField::textarea('b', 'B'),
            RecordActionField::password('c', 'C'),
            RecordActionField::number('d', 'D'),
            RecordActionField::date('e', 'E'),
            RecordActionField::datetime('f', 'F'),
            RecordActionField::checkbox('g', 'G'),
            RecordActionField::select('h', 'H', [['value' => 'x', 'label' => 'X']]),
            RecordActionField::file('i', 'I', 1024),
            RecordActionField::lookup('k', 'K', 'test_targets'),
            RecordActionField::notice('j', 'J'),
        ];

        $this->assertSame(RecordActionField::TYPES, array_map(static fn (RecordActionField $f): string => $f->type, $fields));
    }

    public function testTextFieldShape(): void
    {
        $this->assertSame(
            ['id' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => false],
            RecordActionField::text('title', 'Title')->toArray(),
        );
        $this->assertSame(
            ['id' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true, 'default' => 'Main', 'hint' => 'Shown'],
            RecordActionField::text('title', 'Title', true, 'Main', 'Shown')->toArray(),
        );
    }

    public function testTypeSpecificKeys(): void
    {
        $this->assertSame(
            ['id' => 'copies', 'type' => 'number', 'label' => 'Copies', 'required' => false, 'default' => 1, 'min' => 0, 'max' => 5.5, 'step' => 0.5],
            RecordActionField::number('copies', 'Copies', default: 1, min: 0, max: 5.5, step: 0.5)->toArray(),
            'nulová mez není „bez meze“',
        );
        $this->assertSame(
            ['id' => 'paidAt', 'type' => 'datetime', 'label' => 'Paid at', 'required' => true, 'default' => 'now'],
            RecordActionField::datetime('paidAt', 'Paid at', true, RecordActionField::NOW)->toArray(),
        );
        $this->assertSame(
            ['id' => 'day', 'type' => 'date', 'label' => 'Day', 'required' => false, 'default' => '2026-11-25'],
            RecordActionField::date('day', 'Day', default: '2026-11-25')->toArray(),
        );
        $this->assertSame(
            ['id' => 'notify', 'type' => 'checkbox', 'label' => 'Notify', 'required' => false, 'default' => false],
            RecordActionField::checkbox('notify', 'Notify')->toArray(),
        );
        $this->assertSame(
            [
                'id' => 'mode', 'type' => 'select', 'label' => 'Mode', 'required' => true, 'default' => 2,
                'options' => [['value' => 'test', 'label' => 'Test'], ['value' => 2, 'label' => 'Production']],
            ],
            RecordActionField::select('mode', 'Mode', [
                ['value' => 'test', 'label' => 'Test', 'extra' => 'dropped'],
                ['value' => 2, 'label' => 'Production'],
            ], true, 2)->toArray(),
        );
        $this->assertSame(
            ['id' => 'cert', 'type' => 'file', 'label' => 'Certificate', 'required' => true, 'accept' => '.p12', 'maxBytes' => 2048],
            RecordActionField::file('cert', 'Certificate', 2048, '.p12', true)->toArray(),
        );
    }

    public function testNoticeHasTextAndNoValue(): void
    {
        $notice = RecordActionField::notice('info', 'Replaces the current certificate.');

        $this->assertSame(['id' => 'info', 'type' => 'notice', 'text' => 'Replaces the current certificate.'], $notice->toArray());
        $this->assertFalse($notice->hasValue());
        $this->assertTrue(RecordActionField::text('a', 'A')->hasValue());
        $this->assertTrue(RecordActionField::file('f', 'F', 1)->hasValue());
    }

    public function testPasswordNeverHasDefault(): void
    {
        $this->assertArrayNotHasKey('default', RecordActionField::password('password', 'Password')->toArray());
    }

    public function testFileSizeCeiling(): void
    {
        $this->assertSame(10 * 1024 * 1024, RecordActionField::MAX_FILE_BYTES);
        $this->assertSame(
            RecordActionField::MAX_FILE_BYTES,
            RecordActionField::file('f', 'F', RecordActionField::MAX_FILE_BYTES)->maxBytes,
        );
    }

    public function testPlacementAndStateKeys(): void
    {
        $options = [['value' => 'a', 'label' => 'A'], ['value' => 2, 'label' => 'B']];
        $field = RecordActionField::select('mode', 'Mode', $options)
            ->inGroup('Sources')
            ->indented()
            ->withMeta('12')
            ->segmented()
            ->disabledWith('2', 'Needed by documents');

        $this->assertSame([
            'id' => 'mode',
            'type' => 'select',
            'label' => 'Mode',
            'required' => false,
            'options' => $options,
            'group' => 'Sources',
            'indent' => true,
            'meta' => '12',
            'display' => 'segmented',
            'disabled' => true,
            'value' => 2,
            'disabledReason' => 'Needed by documents',
        ], $field->toArray());
    }

    public function testRadioRowsCarryTheDescriptionOfAnOption(): void
    {
        $field = RecordActionField::select('resolution', 'Resolution', [
            ['value' => 'rename', 'label' => 'Another code', 'description' => 'The record gets a new code.'],
            ['value' => 'skip', 'label' => 'Do not convert'],
        ], required: true, default: 'rename')->radio();

        $this->assertSame([
            'id' => 'resolution',
            'type' => 'select',
            'label' => 'Resolution',
            'required' => true,
            'default' => 'rename',
            'options' => [
                ['value' => 'rename', 'label' => 'Another code', 'description' => 'The record gets a new code.'],
                ['value' => 'skip', 'label' => 'Do not convert'],
            ],
            'display' => 'radio',
        ], $field->toArray());
        // Počet voleb řádky neomezují — na rozdíl od přepínače.
        $many = array_map(static fn (int $i): array => ['value' => $i, 'label' => "L{$i}"], range(1, 6));
        $this->assertSame('radio', RecordActionField::select('a', 'A', $many)->radio()->toArray()['display']);
    }

    public function testFluentMethodsReturnANewField(): void
    {
        $plain = RecordActionField::checkbox('persons', 'Persons');
        $disabled = $plain->disabledWith(true);

        $this->assertFalse($plain->disabled);
        $this->assertArrayNotHasKey('disabled', $plain->toArray());
        $this->assertSame(['disabled' => true, 'value' => true], array_slice($disabled->toArray(), -2, 2, true));
    }

    public function testDisabledFieldCarriesEvenAnEmptyValue(): void
    {
        $field = RecordActionField::text('note', 'Note')->disabledWith(null);

        $this->assertArrayHasKey('value', $field->toArray());
        $this->assertNull($field->toArray()['value']);
    }

    public function testNoticeCarriesItsPlacement(): void
    {
        $this->assertSame(
            ['id' => 'n', 'type' => 'notice', 'text' => 'Text', 'group' => 'Period', 'indent' => true],
            RecordActionField::notice('n', 'Text')->inGroup('Period')->indented()->toArray(),
        );
    }

    /** @param callable(): RecordActionField $build */
    #[DataProvider('invalid')]
    public function testDeclarationOutsideContractThrows(callable $build, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $build();
    }

    /** @return array<string, array{callable(): RecordActionField, string}> */
    public static function invalid(): array
    {
        $option = ['value' => 'x', 'label' => 'X'];

        return [
            'prázdná skupina' => [static fn () => RecordActionField::text('a', 'A')->inGroup(' '), 'group must not be empty'],
            'prázdný text vpravo' => [static fn () => RecordActionField::text('a', 'A')->withMeta(''), 'meta must not be empty'],
            'prázdný důvod zákazu' => [
                static fn () => RecordActionField::text('a', 'A')->disabledWith('x', ' '),
                'disabledReason must not be empty',
            ],
            'zakázané heslo' => [
                static fn () => RecordActionField::password('a', 'A')->disabledWith('x'),
                "type 'password' cannot be disabled",
            ],
            'zakázaný checkbox bez hodnoty' => [
                static fn () => RecordActionField::checkbox('a', 'A')->disabledWith(null),
                'must be a boolean',
            ],
            'zakázaný select mimo nabídku' => [
                static fn () => RecordActionField::select('a', 'A', [$option])->disabledWith('y'),
                'is not one of the options',
            ],
            'přepínač z textu' => [static fn () => RecordActionField::text('a', 'A')->segmented(), 'only a select can be segmented'],
            'řádky voleb z textu' => [static fn () => RecordActionField::text('a', 'A')->radio(), 'only a select can be shown as radio rows'],
            'prázdný popis volby' => [
                static fn () => RecordActionField::select('a', 'A', [['value' => 'x', 'label' => 'X', 'description' => ' ']]),
                'options[0].description must be a non-empty string',
            ],
            'přepínač s pěti volbami' => [
                static fn () => RecordActionField::select('a', 'A', array_map(
                    static fn (int $i): array => ['value' => $i, 'label' => "L{$i}"],
                    range(1, 5),
                ))->segmented(),
                'at most 4 options',
            ],
            'id s tečkou' => [static fn () => RecordActionField::text('a.b', 'A'), "id 'a.b' must match"],
            'id velkým písmenem' => [static fn () => RecordActionField::text('Name', 'A'), "id 'Name' must match"],
            'prázdné id' => [static fn () => RecordActionField::text('', 'A'), 'must match'],
            'prázdný popisek' => [static fn () => RecordActionField::text('a', ' '), "'a' needs a label"],
            'prázdná nápověda' => [static fn () => RecordActionField::text('a', 'A', hint: ''), 'hint must not be empty'],
            'prázdný text hlášky' => [static fn () => RecordActionField::notice('a', ''), "'a' needs a label"],
            'min nad max' => [static fn () => RecordActionField::number('a', 'A', min: 5, max: 1), 'min is greater than max'],
            'nulový krok' => [static fn () => RecordActionField::number('a', 'A', step: 0), 'step must be positive'],
            'datum mimo tvar' => [static fn () => RecordActionField::date('a', 'A', default: '25.11.2026'), "must be YYYY-MM-DD or 'now'"],
            'neexistující datum' => [static fn () => RecordActionField::date('a', 'A', default: '2026-02-30'), "must be YYYY-MM-DD or 'now'"],
            'čas mimo tvar' => [static fn () => RecordActionField::datetime('a', 'A', default: '2026-11-25'), "must be YYYY-MM-DDTHH:MM or 'now'"],
            'prázdná nabídka' => [static fn () => RecordActionField::select('a', 'A', []), 'options must be a non-empty list'],
            'nabídka není seznam' => [
                static fn () => RecordActionField::select('a', 'A', ['x' => $option]),
                'options must be a non-empty list',
            ],
            'položka bez popisku' => [
                static fn () => RecordActionField::select('a', 'A', [['value' => 'x']]),
                'options[0] must be {value: string|int, label: string}',
            ],
            'hodnota položky bool' => [
                static fn () => RecordActionField::select('a', 'A', [['value' => true, 'label' => 'Yes']]),
                'options[0] must be',
            ],
            'hodnota dvakrát' => [
                static fn () => RecordActionField::select('a', 'A', [$option, ['value' => 'x', 'label' => 'Again']]),
                "option 'x' is listed twice",
            ],
            'číslo a text téže hodnoty' => [
                static fn () => RecordActionField::select('a', 'A', [['value' => 2, 'label' => 'Two'], ['value' => '2', 'label' => 'Also two']]),
                "option '2' is listed twice",
            ],
            'výchozí mimo nabídku' => [
                static fn () => RecordActionField::select('a', 'A', [$option], default: 'y'),
                'default is not one of the options',
            ],
            'soubor bez limitu' => [static fn () => RecordActionField::file('a', 'A', 0), 'maxBytes must be between 1 and 10485760'],
            'soubor nad strop' => [
                static fn () => RecordActionField::file('a', 'A', RecordActionField::MAX_FILE_BYTES + 1),
                'maxBytes must be between 1 and 10485760',
            ],
            'prázdný accept' => [static fn () => RecordActionField::file('a', 'A', 1, ' '), 'accept must not be empty'],
        ];
    }

    public function testOptionValueKeepsDeclaredType(): void
    {
        $field = RecordActionField::select('mode', 'Mode', [
            ['value' => 'test', 'label' => 'Test'],
            ['value' => 2, 'label' => 'Production'],
        ]);

        $this->assertSame('test', $field->optionValue('test'));
        $this->assertSame(2, $field->optionValue('2'), 'z JSON může přijít text');
        $this->assertSame(2, $field->optionValue(2));
        $this->assertNull($field->optionValue('other'));
        $this->assertNull(RecordActionField::text('a', 'A')->optionValue('x'));
    }

    public function testParseDate(): void
    {
        $this->assertSame('2026-11-25 00:00:00', RecordActionField::parseDate('2026-11-25')?->format('Y-m-d H:i:s'));
        $this->assertNull(RecordActionField::parseDate('2026-02-30'));
        $this->assertNull(RecordActionField::parseDate('25.11.2026'));
        $this->assertNull(RecordActionField::parseDate('2026-11-25T10:00'));
        $this->assertNull(RecordActionField::parseDate(''));
    }

    public function testParseDateTime(): void
    {
        $this->assertSame('2026-11-25 14:30:00', RecordActionField::parseDateTime('2026-11-25T14:30')?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-25 14:30:45', RecordActionField::parseDateTime('2026-11-25T14:30:45')?->format('Y-m-d H:i:s'));
        $this->assertSame(
            date_default_timezone_get(),
            RecordActionField::parseDateTime('2026-11-25T14:30')?->getTimezone()->getName(),
            'místní čas serveru',
        );
        $this->assertNull(RecordActionField::parseDateTime('2026-11-25'));
        $this->assertNull(RecordActionField::parseDateTime('2026-11-25T25:00'));
        $this->assertNull(RecordActionField::parseDateTime('2026-11-25 14:30'));
        $this->assertNull(RecordActionField::parseDateTime('now'));
    }

    public function testLookupFieldCarriesTheLookupAndItsFilter(): void
    {
        $field = RecordActionField::lookup('account', 'Account', 'economy_accounting_accounts', ['account_level' => 4], required: true);

        $this->assertSame([
            'id' => 'account',
            'type' => 'lookup',
            'label' => 'Account',
            'required' => true,
            'lookup' => ['table' => 'economy_accounting_accounts', 'filter' => ['account_level' => 4]],
        ], $field->toArray());
        $this->assertTrue($field->hasValue());
    }

    public function testLookupDefaultGoesWithItsResolvedRecord(): void
    {
        $resolved = ['primary' => '518100', 'secondary' => 'Služby'];
        $field = RecordActionField::lookup('account', 'Account', 'accounts', default: 7, resolved: $resolved)->toArray();

        $this->assertSame(7, $field['default']);
        $this->assertSame($resolved, $field['resolved']);
        $this->assertSame(['table' => 'accounts'], $field['lookup']);
        $this->assertArrayNotHasKey(
            'resolved',
            RecordActionField::lookup('account', 'Account', 'accounts', resolved: $resolved)->toArray(),
            'bez výchozí hodnoty není co popisovat',
        );
    }

    public function testLookupRefusesWhatIsNotATableAFilterOrAnId(): void
    {
        foreach ([
            static fn () => RecordActionField::lookup('a', 'A', 'accounts; DROP'),
            static fn () => RecordActionField::lookup('a', 'A', 'accounts', ['level' => [4]]),
            static fn () => RecordActionField::lookup('a', 'A', 'accounts', default: 0),
            static fn () => RecordActionField::lookup('a', 'A', 'accounts', default: 7, resolved: ['name' => 'x']),
            static fn () => RecordActionField::lookup('a', 'A', 'accounts')->disabledWith('7'),
        ] as $idx => $make) {
            try {
                $make();
                $this->fail("case {$idx} should be refused");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(7, RecordActionField::lookup('a', 'A', 'accounts')->disabledWith(7)->toArray()['value']);
    }
}
