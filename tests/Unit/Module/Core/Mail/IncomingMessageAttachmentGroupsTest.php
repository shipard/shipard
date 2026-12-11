<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Mail;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Module\Core\Mail\IncomingMessageAttachmentGroups;

/**
 * Přílohy došlé zprávy v panelu náhledu formuláře (#202 U7): původní .eml
 * mezi ně nepatří, vlastní skupiny zpráva nemá.
 */
class IncomingMessageAttachmentGroupsTest extends TestCase
{
    private function context(mixed $rawId): ModuleExtensionContext
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchSingle')->willReturn($rawId);
        $db->expects($this->never())->method('fetchAll');

        return new ModuleExtensionContext('core_mail_incoming_messages', $db);
    }

    public function testRawSourceAttachmentIsExcluded(): void
    {
        $provider = new IncomingMessageAttachmentGroups();

        $this->assertSame([900], $provider->excludedAttachmentIds('core_mail_incoming_messages', 11, $this->context(900)));
        // Dibi vrací číslo i jako řetězec.
        $this->assertSame([900], $provider->excludedAttachmentIds('core_mail_incoming_messages', 11, $this->context('900')));
    }

    public function testMessageWithoutRawSourceExcludesNothing(): void
    {
        $provider = new IncomingMessageAttachmentGroups();

        $this->assertSame([], $provider->excludedAttachmentIds('core_mail_incoming_messages', 11, $this->context(null)));
        $this->assertSame([], $provider->excludedAttachmentIds('core_mail_incoming_messages', 11, $this->context(0)));
    }

    public function testMessageHasNoOwnGroups(): void
    {
        $this->assertSame(
            [],
            (new IncomingMessageAttachmentGroups())->groups('core_mail_incoming_messages', 11, $this->context(900)),
        );
    }
}
