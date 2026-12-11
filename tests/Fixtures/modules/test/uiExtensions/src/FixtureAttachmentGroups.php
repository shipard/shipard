<?php

declare(strict_types=1);

namespace Shipard\Module\Test\UiExtensions;

use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Viewer\Detail\AttachmentGroupProvider;

/**
 * Fixture (#202 U7): skupina příloh před vlastními přílohami záznamu —
 * jedna s přílohou, jedna prázdná (služba ji vynechá) — a vlastní příloha
 * 102, která se neukazuje. Záznam 404 se poskytovatele netýká.
 */
class FixtureAttachmentGroups implements AttachmentGroupProvider
{
    public function groups(string $table, int $recordId, ModuleExtensionContext $context): array
    {
        if ($recordId === 404) {
            return [];
        }
        return [
            [
                'kind' => 'mail',
                'message_ndx' => $recordId + 100,
                'received_at' => $table . '/' . $context->language,
                'attachments' => [['id' => 5, 'name' => 'scan.pdf', 'mime_type' => 'application/pdf', 'file_size' => 1]],
            ],
            ['kind' => 'mail', 'message_ndx' => $recordId + 200, 'attachments' => []],
        ];
    }

    public function excludedAttachmentIds(string $table, int $recordId, ModuleExtensionContext $context): array
    {
        return $recordId === 404 ? [] : [102];
    }
}
