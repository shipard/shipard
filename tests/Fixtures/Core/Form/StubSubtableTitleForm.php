<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Core\Form;

use Shipard\Core\Form\FormTab;

/**
 * Rodičovský form, jehož renderer sub-tabulky hlásí sloupec názvu řádku
 * (`title_column`, #209 D174): tab `items` existující sloupec `name`,
 * tab `ordered` id, které mezi sloupci není — endpoint ho má zahodit.
 */
class StubSubtableTitleForm extends StubSubtableParentForm
{
    public function renderSubtable(FormTab $tab, array $rows, array $parentData): array
    {
        $rendered = parent::renderSubtable($tab, $rows, $parentData);
        $rendered['title_column'] = $tab->id === 'items' ? 'name' : 'nope';

        return $rendered;
    }
}
