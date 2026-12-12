<?php

declare(strict_types=1);

namespace Shipard\Module\Test\UiExtensions;

use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Viewer\Detail\AttachmentGroupProvider;

/** Fixture (#202 U7, D19): poskytovatel, který spadne — jeho skupiny ani vyloučená id neplatí. */
class ThrowingAttachmentGroups implements AttachmentGroupProvider
{
    public function groups(string $table, int $recordId, ModuleExtensionContext $context): array
    {
        return [[
            'kind' => 'never',
            'attachments' => [['id' => 9, 'name' => 'never.pdf', 'mime_type' => 'application/pdf', 'file_size' => 1]],
        ]];
    }

    public function excludedAttachmentIds(string $table, int $recordId, ModuleExtensionContext $context): array
    {
        throw new \RuntimeException('attachment provider broke');
    }
}
