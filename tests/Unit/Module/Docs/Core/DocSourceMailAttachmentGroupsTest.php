<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Module\Docs\Core\DocSourceMailAttachmentGroups;

/**
 * Přílohy zdrojových zpráv došlé pošty u dokladu (#202 U7) — poskytovatel
 * `attachmentGroups` pro `docs_core_heads`: skupina `mail` na zprávu, bez
 * původního .eml, zpráva bez obsahových příloh skupinu nemá.
 */
class DocSourceMailAttachmentGroupsTest extends TestCase
{
    /** @var list<array{sql: string, params: array<int, mixed>}> */
    private array $queries = [];

    /**
     * @param list<array<string, mixed>> $messages řádky zpráv
     * @param array<int, list<array<string, mixed>>> $filesByMessage id zprávy → řádky příloh
     */
    private function context(array $messages, array $filesByMessage, ?int $sourceMessage = null, string $language = 'cs'): ModuleExtensionContext
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchSingle')->willReturn($sourceMessage);
        $db->method('fetchAll')->willReturnCallback(function (string $sql, mixed ...$params) use ($messages, $filesByMessage): array {
            $this->queries[] = ['sql' => $sql, 'params' => $params];
            if (str_contains($sql, 'core_mail_incoming_messages')) {
                return $messages;
            }
            return $filesByMessage[$params[1]] ?? [];
        });

        return new ModuleExtensionContext('docs_core_heads', $db, null, null, $language);
    }

    private function message(int $id, string $code, ?int $rawId = null): array
    {
        return ['id' => $id, 'message_id' => $code, 'received_at' => '2026-03-05 10:11:12', 'raw_source_attachment' => $rawId];
    }

    private function file(int $id, string $name, string $mime = 'application/pdf'): array
    {
        return ['id' => $id, 'name' => $name, 'file_name' => $name, 'file_size' => 100, 'mime_type' => $mime];
    }

    public function testGroupPerMessageWithItsAttachments(): void
    {
        $context = $this->context(
            [$this->message(11, 'MSG-2026-000011'), $this->message(12, 'MSG-2026-000012')],
            [11 => [$this->file(501, 'faktura.pdf')], 12 => [$this->file(502, 'priloha.png', 'image/png')]],
            sourceMessage: 11,
        );

        $groups = (new DocSourceMailAttachmentGroups())->groups('docs_core_heads', 7, $context);

        $this->assertCount(2, $groups);
        $this->assertSame('mail', $groups[0]['kind']);
        $this->assertSame('core.mail.incoming', $groups[0]['sourceViewerId']);
        $this->assertSame('MSG-2026-000011', $groups[0]['message_id']);
        $this->assertNotSame('', $groups[0]['message_code_short']);
        $this->assertSame('05.03.2026', $groups[0]['received_at'], 'datum v jazyce kontextu');
        $this->assertSame(11, $groups[0]['message_ndx']);
        $this->assertSame(
            [['id' => 501, 'name' => 'faktura.pdf', 'mime_type' => 'application/pdf', 'file_size' => 100]],
            $groups[0]['attachments'],
        );
        $this->assertSame(12, $groups[1]['message_ndx']);

        // Zprávy: vazba zprávy na doklad nebo FK dokladu na zprávu, bez koše.
        $this->assertSame(['docs_core_heads', 7, 11, 90], $this->queries[0]['params']);
    }

    public function testDateFollowsContextLanguage(): void
    {
        $context = $this->context([$this->message(11, 'MSG-1')], [11 => [$this->file(501, 'a.pdf')]], language: 'en');

        $groups = (new DocSourceMailAttachmentGroups())->groups('docs_core_heads', 7, $context);

        $this->assertSame('2026-03-05', $groups[0]['received_at']);
    }

    public function testRawSourceIsLeftOutOfTheQuery(): void
    {
        $context = $this->context([$this->message(11, 'MSG-1', rawId: 900)], [11 => [$this->file(501, 'a.pdf')]]);

        (new DocSourceMailAttachmentGroups())->groups('docs_core_heads', 7, $context);

        $this->assertStringContainsString('`id` != %i', $this->queries[1]['sql']);
        $this->assertSame([303, 11, 900], $this->queries[1]['params']);
    }

    public function testMessageWithoutContentAttachmentsHasNoGroup(): void
    {
        $context = $this->context(
            [$this->message(11, 'MSG-1'), $this->message(12, 'MSG-2')],
            [12 => [$this->file(502, 'b.pdf')]],
        );

        $groups = (new DocSourceMailAttachmentGroups())->groups('docs_core_heads', 7, $context);

        $this->assertSame([12], array_column($groups, 'message_ndx'));
    }

    public function testDocumentWithoutSourceMessagesHasNoGroups(): void
    {
        $context = $this->context([], []);

        $this->assertSame([], (new DocSourceMailAttachmentGroups())->groups('docs_core_heads', 7, $context));
        $this->assertSame(['docs_core_heads', 7, 0, 90], $this->queries[0]['params'], 'doklad bez FK se ptá s id zprávy 0');
    }

    public function testOwnAttachmentsAreNeverExcluded(): void
    {
        $context = $this->context([], []);

        $this->assertSame([], (new DocSourceMailAttachmentGroups())->excludedAttachmentIds('docs_core_heads', 7, $context));
        $this->assertSame([], $this->queries);
    }
}
