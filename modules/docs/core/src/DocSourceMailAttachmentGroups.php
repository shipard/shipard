<?php

declare(strict_types=1);

namespace Shipard\Module\Docs\Core;

use Shipard\Core\I18n\DisplayDate;
use Shipard\Core\Mail\IncomingMessageCode;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Viewer\Detail\AttachmentGroupProvider;
use Shipard\Core\Viewer\Detail\RecordAttachments;

/**
 * Přílohy zdrojových zpráv došlé pošty u dokladu (`attachmentGroups` pro
 * `docs_core_heads`, #202 U7) — skupiny `mail` před vlastními přílohami
 * dokladu, v detailu i v panelu náhledu editačního formuláře. Přijatá
 * faktura z pošty tak má PDF vedle údajů na obou místech.
 *
 * Kód byl do #202 háčkem `DocsHeadsViewer::detailAttachmentGroups()`.
 * Zdroj dat bez došlé pošty tabulku zpráv nemá — dotaz selže a jádro
 * poskytovatele přeskočí (izolace D19), vlastní přílohy dokladu se ukážou.
 */
final class DocSourceMailAttachmentGroups implements AttachmentGroupProvider
{
    /** `tableId` tabulky `core_mail_incoming_messages` — přílohy zprávy visí na něm. */
    private const int MESSAGES_TABLE_ID = 303;

    private const string MESSAGES_VIEWER = 'core.mail.incoming';

    /**
     * Přílohy zdrojových zpráv seskupené per zpráva. Skupiny bez obsahových
     * příloh se vynechávají. Původní .eml (`raw_source_attachment`) je
     * vyloučen — patří zprávě zvlášť a není to obsahová příloha.
     *
     * `message_code_short` = krátký tvar kódu pro nadpis skupiny
     * (tasks/mail-source-message-link.md D9); plný `message_id` zůstává
     * pro tooltip.
     *
     * @return list<array{kind: string, sourceViewerId: string, message_id: string, message_code_short: string, received_at: ?string, message_ndx: int, attachments: list<array{id: int, name: string, mime_type: string, file_size: int}>}>
     */
    public function groups(string $table, int $recordId, ModuleExtensionContext $context): array
    {
        $groups = [];
        foreach ($this->sourceMessages($recordId, $context) as $msg) {
            $rawId = $msg['raw_source_attachment'] !== null ? (int) $msg['raw_source_attachment'] : null;

            $sql = 'SELECT `id`, `name`, `file_name`, `file_size`, `mime_type`'
                . ' FROM `core_attachments_files`'
                . ' WHERE `table_id` = %i AND `record_id` = %i AND `is_deleted` = 0';
            $params = [self::MESSAGES_TABLE_ID, (int) $msg['id']];
            if ($rawId !== null) {
                $sql .= ' AND `id` != %i';
                $params[] = $rawId;
            }
            $sql .= ' ORDER BY `att_order` ASC, `name` ASC';

            $files = $context->db->fetchAll($sql, ...$params);
            if ($files === []) {
                continue;
            }

            $messageCode = (string) $msg['message_id'];
            $groups[] = [
                'kind'               => 'mail',
                'sourceViewerId'     => self::MESSAGES_VIEWER,
                'message_id'         => $messageCode,
                'message_code_short' => IncomingMessageCode::short($messageCode),
                'received_at'        => DisplayDate::date($msg['received_at'] ?? null, $context->language),
                'message_ndx'        => (int) $msg['id'],
                'attachments'        => array_map([RecordAttachments::class, 'item'], $files),
            ];
        }

        return $groups;
    }

    /** Vlastní přílohy dokladu se ukazují všechny. */
    public function excludedAttachmentIds(string $table, int $recordId, ModuleExtensionContext $context): array
    {
        return [];
    }

    /**
     * Zprávy došlé pošty, ze kterých doklad vznikl. Primární cesta je
     * FK `heads.source_message` (AI apply flow, D6 z mail-message-centric);
     * doplněná o reverzní vazbu `message.target_table_id + target_row`
     * (importy old_shipard, které FK na heads nemají). Koš (90) vynechán.
     *
     * @return list<array{id: int, message_id: string, received_at: ?string, raw_source_attachment: ?int}>
     */
    private function sourceMessages(int $docId, ModuleExtensionContext $context): array
    {
        $sourceMessage = (int) ($context->db->fetchSingle(
            'SELECT `source_message` FROM `docs_core_heads` WHERE `id` = %i',
            $docId,
        ) ?? 0);

        return $context->db->fetchAll(
            'SELECT `id`, `message_id`, `received_at`, `raw_source_attachment`'
            . ' FROM `core_mail_incoming_messages`'
            . ' WHERE ((`target_table_id` = %s AND `target_row` = %i) OR `id` = %i)'
            . ' AND `docState` != %i'
            . ' ORDER BY `received_at` ASC, `id` ASC',
            'docs_core_heads', $docId, $sourceMessage, 90,
        );
    }
}
