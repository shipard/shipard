<?php

declare(strict_types=1);

namespace Shipard\Core\Viewer\Detail;

use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Module\ModuleUiExtensions;

/**
 * Skupiny příloh záznamu — jeden zdroj pro detail (`TableViewer`,
 * `detail.attachments.groups`) i pro panel náhledu v editačním formuláři
 * (`FormController::attachmentPreview()`), #202 D165, U7.
 *
 * Pořadí: skupiny poskytovatelů `attachmentGroups` v pořadí registru
 * (`order` → id modulu → deklarace), pak skupina `record` s vlastními
 * přílohami záznamu (`RecordAttachments`) bez těch, které některý
 * poskytovatel vyloučil. Prázdné skupiny se nevracejí.
 *
 * Výsledek poskytovatele se kontroluje proti kontraktu (skupina má `kind`
 * a seznam příloh s `id`); porušení je selhání poskytovatele jako výjimka —
 * zaloguje se a poskytovatel se přeskočí celý, skupiny i vyloučená id
 * (`ModuleUiExtensions::call()`). Zbytek se ukáže.
 *
 * Tabulku a její definici nese kontext; bez definice tabulky (`tableDef`)
 * se vlastní přílohy nenačítají — není podle čeho. Stejně tak ve zdroji
 * dat bez tabulky příloh (`$recordAttachments` = false, např. hosting bez
 * `core.attachments`) — volající to ví z definic tabulek.
 */
final class RecordAttachmentSection
{
    public function __construct(
        private readonly ModuleUiExtensions $extensions,
        private readonly ModuleExtensionContext $context,
        private readonly bool $recordAttachments = true,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forRecord(int $recordId): array
    {
        if ($recordId <= 0) {
            return [];
        }

        $table = $this->context->table;
        $context = $this->context;

        $groups = [];
        $excluded = [];
        foreach ($this->extensions->for(ModuleUiExtensions::ATTACHMENT_GROUPS, $table) as $extension) {
            $part = $this->extensions->call(
                $extension,
                static fn (AttachmentGroupProvider $provider): array => [
                    'groups' => self::checkedGroups($provider->groups($table, $recordId, $context)),
                    'excluded' => self::checkedIds($provider->excludedAttachmentIds($table, $recordId, $context)),
                ],
            );
            if ($part === null) {
                continue;
            }
            $groups = [...$groups, ...$part['groups']];
            $excluded += array_fill_keys($part['excluded'], true);
        }

        $tableId = $this->context->tableDef?->tableId;
        if ($tableId !== null && $this->recordAttachments) {
            $attachments = (new RecordAttachments($this->context->db))->forRecord($tableId, $recordId);
            if ($excluded !== []) {
                $attachments = array_values(array_filter(
                    $attachments,
                    static fn (array $attachment): bool => !isset($excluded[$attachment['id']]),
                ));
            }
            if ($attachments !== []) {
                $groups[] = ['kind' => 'record', 'attachments' => $attachments];
            }
        }

        return $groups;
    }

    /**
     * @param array<mixed> $groups
     * @return list<array<string, mixed>> jen skupiny s přílohami
     */
    private static function checkedGroups(array $groups): array
    {
        if (!array_is_list($groups)) {
            throw new \UnexpectedValueException('groups() must return a list of groups');
        }

        $checked = [];
        foreach ($groups as $idx => $group) {
            $where = "groups()[{$idx}]";
            if (!is_array($group)) {
                throw new \UnexpectedValueException("{$where} must be an array");
            }
            $kind = $group['kind'] ?? null;
            if (!is_string($kind) || $kind === '') {
                throw new \UnexpectedValueException("{$where}.kind must be a non-empty string");
            }
            $attachments = $group['attachments'] ?? null;
            if (!is_array($attachments) || !array_is_list($attachments)) {
                throw new \UnexpectedValueException("{$where}.attachments must be a list");
            }
            foreach ($attachments as $attIdx => $attachment) {
                if (!is_array($attachment) || !is_int($attachment['id'] ?? null)) {
                    throw new \UnexpectedValueException("{$where}.attachments[{$attIdx}] must be an attachment with an integer id");
                }
            }
            if ($attachments !== []) {
                $checked[] = $group;
            }
        }
        return $checked;
    }

    /**
     * @param array<mixed> $ids
     * @return list<int>
     */
    private static function checkedIds(array $ids): array
    {
        if (!array_is_list($ids)) {
            throw new \UnexpectedValueException('excludedAttachmentIds() must return a list of ids');
        }
        foreach ($ids as $idx => $id) {
            if (!is_int($id)) {
                throw new \UnexpectedValueException("excludedAttachmentIds()[{$idx}] must be an integer");
            }
        }
        return $ids;
    }
}
