<?php

declare(strict_types=1);

namespace Shipard\Module\Test\UiExtensions;

use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Viewer\Detail\AttachmentGroupProvider;

/**
 * Fixture (#202 U7): výsledek mimo kontrakt — druh skupiny říká id
 * záznamu: 1 = skupina bez `kind`, 2 = přílohy nejsou seznam, 3 = příloha
 * bez číselného id, 4 = vyloučené id řetězcem, jinak skupiny nejsou seznam.
 */
class BadAttachmentGroups implements AttachmentGroupProvider
{
    public function groups(string $table, int $recordId, ModuleExtensionContext $context): array
    {
        $attachment = ['id' => 7, 'name' => 'bad.pdf', 'mime_type' => 'application/pdf', 'file_size' => 1];
        return match ($recordId) {
            1 => [['attachments' => [$attachment]]],
            2 => [['kind' => 'mail', 'attachments' => ['first' => $attachment]]],
            3 => [['kind' => 'mail', 'attachments' => [['id' => '7'] + $attachment]]],
            4 => [['kind' => 'mail', 'attachments' => [$attachment]]],
            default => ['group' => ['kind' => 'mail', 'attachments' => [$attachment]]],
        };
    }

    public function excludedAttachmentIds(string $table, int $recordId, ModuleExtensionContext $context): array
    {
        return $recordId === 4 ? ['101'] : [];
    }
}
