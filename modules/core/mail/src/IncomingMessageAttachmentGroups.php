<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Mail;

use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Viewer\Detail\AttachmentGroupProvider;

/**
 * Přílohy došlé zprávy pro panel náhledu ve formuláři (`attachmentGroups`
 * pro `core_mail_incoming_messages`, #202 U7): původní .eml zprávy
 * (`raw_source_attachment`) mezi přílohy nepatří — stejně jako v detailu
 * zprávy a ve feedu. Vlastní skupiny zpráva nemá; přílohy vzniklé
 * předzpracováním jsou její běžné přílohy.
 *
 * Detail Došlé pošty kreslí přílohy v obsahu (`detailAttachments:
 * "content"`) a službu skupin nevolá — poskytovatel se uplatní ve formuláři.
 */
final class IncomingMessageAttachmentGroups implements AttachmentGroupProvider
{
    public function groups(string $table, int $recordId, ModuleExtensionContext $context): array
    {
        return [];
    }

    public function excludedAttachmentIds(string $table, int $recordId, ModuleExtensionContext $context): array
    {
        $rawId = $context->db->fetchSingle(
            'SELECT `raw_source_attachment` FROM `core_mail_incoming_messages` WHERE `id` = %i',
            $recordId,
        );

        return $rawId !== null && (int) $rawId > 0 ? [(int) $rawId] : [];
    }
}
