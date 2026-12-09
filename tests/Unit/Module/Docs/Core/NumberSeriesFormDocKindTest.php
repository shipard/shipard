<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\FormElement;
use Shipard\Module\Docs\Core\NumberSeriesForm;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/** Režim a výchozí druh dokladu ve formuláři číselné řady (#197 D7, U1, U5). */
class NumberSeriesFormDocKindTest extends TestCase
{
    use DocKindsDbTrait;

    private function form(): NumberSeriesForm
    {
        $form = new NumberSeriesForm('docs_core_number_series');
        $form->setDb($this->kindsDb());
        $form->setConfig(ConfigRuntimeFactory::fromItems([
            'docs.core.docTypes' => [
                'invno' => ['name' => 'Faktura vydaná'],
                'invni' => ['name' => 'Faktura přijatá'],
            ],
            'docs.core.docKindModes' => [
                'none'   => ['name' => 'Bez druhu'],
                'fixed'  => ['name' => 'Pevný druh'],
                'choose' => ['name' => 'Uživatel vybírá'],
            ],
        ]));
        return $form;
    }

    private function find(FormDefinition $def, string $column): ?FormElement
    {
        foreach ($def->tabs as $tab) {
            foreach ($tab->sections as $section) {
                foreach ($section->columns as $col) {
                    foreach ($col->elements as $el) {
                        if ($el->column === $column) {
                            return $el;
                        }
                    }
                }
            }
        }
        return null;
    }

    public function testModeOffersThreeModesAndReloads(): void
    {
        $def = $this->form()->buildFormDefinition(['id' => 1, 'doc_type' => 'invno', 'doc_kind_mode' => 'choose'], false);
        $mode = $this->find($def, 'doc_kind_mode');

        $this->assertNotNull($mode);
        $this->assertSame(['none', 'fixed', 'choose'], array_column($mode->options, 'value'));
        $this->assertSame('reload', $mode->triggers);
    }

    public function testKindOffersLiveKindsOfTheSeriesType(): void
    {
        $def = $this->form()->buildFormDefinition(['id' => 1, 'doc_type' => 'invno', 'doc_kind_mode' => 'choose'], false);
        $kind = $this->find($def, 'doc_kind');

        $this->assertSame([14, 11], array_column($kind->options, 'value'));
        $this->assertFalse($kind->hidden);
        $this->assertFalse($kind->required);
    }

    public function testArchivedKindOfTheSeriesStaysInTheOffer(): void
    {
        $def = $this->form()->buildFormDefinition(
            ['id' => 1, 'doc_type' => 'invno', 'doc_kind_mode' => 'fixed', 'doc_kind' => 12],
            false,
        );
        $kind = $this->find($def, 'doc_kind');

        $this->assertSame([14, 11, 12], array_column($kind->options, 'value'));
        $this->assertTrue($kind->required, 'pevný druh je povinný');
    }

    public function testKindIsHiddenInModeWithoutKinds(): void
    {
        $def = $this->form()->buildFormDefinition(['id' => 1, 'doc_type' => 'invno', 'doc_kind_mode' => 'none'], false);

        $this->assertTrue($this->find($def, 'doc_kind')->hidden);
    }

    /** U3: druh patří jednomu typu — změna typu řady druh jiného typu vynuluje. */
    public function testChangeOfSeriesTypeClearsKindOfAnotherType(): void
    {
        $data = ['id' => 1, 'doc_type' => 'invni', 'doc_kind_mode' => 'choose', 'doc_kind' => 11];
        $this->assertNull($this->form()->recalculate('doc_type', $data)->data['doc_kind']);

        $data = ['id' => 1, 'doc_type' => 'invni', 'doc_kind_mode' => 'choose', 'doc_kind' => 21];
        $this->assertSame(21, $this->form()->recalculate('doc_type', $data)->data['doc_kind'], 'druh nového typu zůstává');
    }
}
