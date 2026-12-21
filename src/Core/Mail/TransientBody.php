<?php

declare(strict_types=1);

namespace Shipard\Core\Mail;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Jednorázový obsah zprávy ve frontě (#220 D5, D9): tělo zprávy s odkazem,
 * který platí jednou (pozvánka, obnova hesla), fronta po odeslání neuchovává
 * — v databázi a jejích kopiích by jinak ležel čitelný vstup do účtu,
 * i když token sám je uložený jen jako hash.
 *
 * Zprávu označuje {@see OutboundMessage::$transientBody}, řádek fronty
 * sloupec `transient_body`. Při přechodu do `sent` (i přesměrováno
 * a zachyceno pojistkou) fronta tělo nahradí pevným textem a HTML smaže.
 * Zpráva, která se neodeslala, tělo drží — další pokus ho potřebuje.
 *
 * Tady je pravidlo jednou: co se do řádku zapíše ({@see removal()})
 * a úklid řádků z doby před příznakem ({@see purgeLegacy()}).
 */
final class TransientBody
{
    /** Co zůstane v `body_text` odeslané zprávy. */
    public const REMOVED_TEXT = '[one-time link removed after sending]';

    /**
     * Začátek `origin_ref` zpráv s jednorázovým odkazem z doby před
     * příznakem: `auth:invite:…`, `auth:password_reset:…`.
     */
    public const LEGACY_ORIGIN_PREFIX = 'auth:';

    private const TABLE = 'core_mail_outbox';

    private function __construct()
    {
    }

    /**
     * Sloupce těla odeslané zprávy s jednorázovým obsahem — zapisují se
     * ve stejném UPDATE jako stav `sent`.
     *
     * @return array{body_text: string, body_html: null}
     */
    public static function removal(): array
    {
        return ['body_text' => self::REMOVED_TEXT, 'body_html' => null];
    }

    /** Nese řádek fronty jednorázový obsah? Řádek bez sloupce (před `ds-upgrade`) ne. */
    public static function isSet(array $outboxRow): bool
    {
        return (bool) ($outboxRow['transient_body'] ?? false);
    }

    /**
     * Úklid řádků zařazených před příznakem (běží s `ds-upgrade`): odeslané
     * zprávy s `origin_ref` `auth:…` přijdou o tělo stejným pravidlem jako
     * nově odeslané, neodeslané dostanou příznak, aby o tělo přišly, až
     * odejdou. Druhý běh nic nemění.
     *
     * @return array{purged: int, flagged: int} počet odeslaných zpráv
     *         zbavených těla a neodeslaných zpráv označených příznakem
     */
    public static function purgeLegacy(DataSourceConnection $db): array
    {
        $db->execute(
            'UPDATE ' . self::TABLE . ' SET body_text = %s, body_html = NULL, transient_body = 1'
            . " WHERE origin_ref LIKE %like~ AND state = 'sent'"
            . ' AND (body_html IS NOT NULL OR body_text IS NULL OR body_text <> %s)',
            self::REMOVED_TEXT,
            self::LEGACY_ORIGIN_PREFIX,
            self::REMOVED_TEXT,
        );
        $purged = $db->getAffectedRows();

        $db->execute(
            'UPDATE ' . self::TABLE . ' SET transient_body = 1'
            . " WHERE origin_ref LIKE %like~ AND state <> 'sent' AND transient_body = 0",
            self::LEGACY_ORIGIN_PREFIX,
        );

        return ['purged' => $purged, 'flagged' => $db->getAffectedRows()];
    }
}
