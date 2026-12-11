<?php

declare(strict_types=1);

namespace Shipard\Module\Test\UiExtensions;

use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Viewer\Detail\AttachmentGroupProvider;

/** Fixture (#202 U7): druhý poskytovatel — pořadí skupin podle registru, vyloučená id se sčítají. */
class SecondAttachmentGroups implements AttachmentGroupProvider
{
    public function groups(string $table, int $recordId, ModuleExtensionContext $context): array
    {
        return [[
            'kind' => 'source',
            'attachments' => [['id' => 6, 'name' => 'source.xml', 'mime_type' => 'text/xml', 'file_size' => 2]],
        ]];
    }

    public function excludedAttachmentIds(string $table, int $recordId, ModuleExtensionContext $context): array
    {
        return [103];
    }
}
