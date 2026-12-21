<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Mail;

use Shipard\Core\Mail\TransientBody;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Úklid fronty odchozí pošty při `ds-upgrade` nad skutečnou databází
 * (#220 D9): odeslané zprávy `auth:…` přijdou o tělo, neodeslané dostanou
 * příznak, ostatní zprávy zůstávají a druhý běh nic nemění.
 *
 * Celý test běží v transakci, kterou `onTearDown` vrátí. Spustitelné
 * s `SHIPARD_INTEGRATION_DS_PATH=/opt/shipard/data-sources/<id>` nad
 * zdrojem po `ds-upgrade` (sloupec `transient_body`).
 */
class TransientBodyPurgeTest extends IntegrationTestCase
{
    private const TABLE = 'core_mail_outbox';
    private const LINK = 'https://firma.example/app/?auth_action=invite&token=shpd_pt_it';

    protected function setUp(): void
    {
        parent::setUp();

        if (!isset($this->tables[self::TABLE])) {
            $this->markTestSkipped('DS nemá modul core.mailOutbound.');
        }
        if (!isset($this->db->getTableColumns(self::TABLE)['transient_body'])) {
            $this->markTestSkipped('DS nemá sloupec transient_body — spusť ds-upgrade.');
        }

        // Vše od této chvíle vrátí rollback v onTearDown.
        $this->db->begin();
    }

    protected function onTearDown(): void
    {
        $this->db->rollback();
    }

    /** @param array<string, mixed> $row */
    private function outboxRow(string $originRef, string $state, array $row = []): int
    {
        return $this->db->insertRow(self::TABLE, $row + [
            'created'       => '2026-12-01 10:00:00',
            'origin_module' => 'core.system',
            'origin_ref'    => $originRef,
            'email_from'    => 'noreply@firma.example',
            'email_to'      => 'novy@firma.example',
            'subject'       => 'IT-TRANSIENT',
            'body_text'     => 'Odkaz: ' . self::LINK,
            'body_html'     => '<a href="' . self::LINK . '">Přijmout</a>',
            'priority'      => 0,
            'state'         => $state,
            'attempt_count' => $state === 'pending' ? 0 : 1,
            'next_attempt'  => '2026-12-01 10:00:00',
        ]);
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        return $this->db->fetchRow(
            'SELECT [body_text], [body_html], [transient_body] FROM [core_mail_outbox] WHERE [id] = %i',
            $id,
        );
    }

    public function testPurgesSentAuthMailAndMarksTheUnsent(): void
    {
        // Výchozí stav zdroje dat: co tu z dřívějška leží, uklidí první běh.
        TransientBody::purgeLegacy($this->db);

        $invite  = $this->outboxRow('auth:invite:7', 'sent');
        $reset   = $this->outboxRow('auth:password_reset:7', 'sent', ['body_html' => null]);
        $pending = $this->outboxRow('auth:invite:8', 'pending');
        $failed  = $this->outboxRow('auth:password_reset:8', 'failed');
        $other   = $this->outboxRow('sentMessage:7', 'sent');
        $noRef   = $this->outboxRow('send-test', 'sent');

        $this->assertSame(['purged' => 2, 'flagged' => 2], TransientBody::purgeLegacy($this->db));

        foreach ([$invite, $reset] as $id) {
            $row = $this->row($id);
            $this->assertSame(TransientBody::REMOVED_TEXT, $row['body_text']);
            $this->assertNull($row['body_html']);
            $this->assertSame(1, (int) $row['transient_body']);
        }

        // Neodeslaná zpráva tělo drží — další pokus ho potřebuje — a o tělo
        // přijde, až odejde.
        foreach ([$pending, $failed] as $id) {
            $row = $this->row($id);
            $this->assertStringContainsString(self::LINK, (string) $row['body_text']);
            $this->assertNotNull($row['body_html']);
            $this->assertSame(1, (int) $row['transient_body']);
        }

        // Zprávy jiného původu se úklid netýká.
        foreach ([$other, $noRef] as $id) {
            $row = $this->row($id);
            $this->assertStringContainsString(self::LINK, (string) $row['body_text']);
            $this->assertNotNull($row['body_html']);
            $this->assertSame(0, (int) $row['transient_body']);
        }

        // Druhý běh (každý další ds-upgrade) nic nemění.
        $this->assertSame(['purged' => 0, 'flagged' => 0], TransientBody::purgeLegacy($this->db));
    }
}
