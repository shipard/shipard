<?php

declare(strict_types=1);

namespace Shipard\Core\Viewer\Detail;

use Shipard\Core\Module\ModuleExtensionContext;

/**
 * Skupiny příloh záznamu z modulu (`attachmentGroups` v `module.jsonc`,
 * #202 U7) — bod rozšíření pro přílohy, které k záznamu patří, ale nejsou
 * jeho vlastní (přílohy zdrojové zprávy došlé pošty u dokladu), a pro
 * vlastní přílohy, které se v náhledu ani v sekci Přílohy neukazují
 * (původní .eml došlé zprávy).
 *
 * Skládá je `RecordAttachmentSection` — jedna služba pro detail záznamu
 * i pro panel náhledu v editačním formuláři, takže obě místa ukazují tytéž
 * přílohy.
 *
 * Třída vzniká bez argumentů konstruktoru; co potřebuje, dostane
 * v kontextu. Registrace je per tabulka: jestli se záznamu týká, rozhoduje
 * poskytovatel sám a vrátí prázdný seznam.
 *
 * Výjimka i výsledek mimo kontrakt znamená zalogování a přeskočení
 * poskytovatele — skupiny ostatních a vlastní přílohy záznamu se ukážou
 * (D19, `ModuleUiExtensions::call()`).
 */
interface AttachmentGroupProvider
{
    /**
     * Skupiny před vlastními přílohami záznamu, v pořadí, ve kterém se mají
     * kreslit. Tvar skupiny viz docs/frontend.md → `detail.attachments`:
     * `kind` (neprázdný, např. `mail`), `attachments` (položky jako
     * `RecordAttachments::item()`) a údaje nadpisu podle druhu. Skupinu bez
     * příloh služba vynechá.
     *
     * @return list<array<string, mixed>>
     */
    public function groups(string $table, int $recordId, ModuleExtensionContext $context): array;

    /**
     * Id vlastních příloh záznamu (`core_attachments_files.id`), které do
     * skupiny `record` nepatří.
     *
     * @return list<int>
     */
    public function excludedAttachmentIds(string $table, int $recordId, ModuleExtensionContext $context): array;
}
