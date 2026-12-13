<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Module\Hosting\Core\MailRouter\MailLookupSource;

/**
 * Zdroj záznamů lookupu `legacyDataSources` (#191 D24, D30): řádek systému
 * s `mail: legacy` ve stavu V pořádku s nasazeným klíčem dá každému svému
 * adresnímu klíči záznam `{api_url, api_token, target: "legacy"}`.
 * Nedešifrovatelný klíč jednoho řádku = řádek se vynechá a zaloguje, ne
 * výjimka zdroje. Systém bez pošty do lookupu nejde.
 */
final class LegacyMailLookupSource implements MailLookupSource
{
    public function id(): string
    {
        return LegacyKeys::OWNER;
    }

    public function entries(DataSourceConnection $db, DsSecretCipher $cipher, ?ConfigRuntime $config): array
    {
        $systems = LegacySystems::fromConfig($config)->withMail();
        if ($systems === []) {
            return [];
        }
        $rows = $db->fetchAll(
            'SELECT `id`, `system`, `source_id`, `web_id`, `aliases`, `url_app`, `mail_token`'
            . ' FROM `' . LegacyKeys::TABLE . '`'
            . ' WHERE `system` IN %in AND `docState` = 40 AND `mail_token` IS NOT NULL AND `mail_key_deployed_at` IS NOT NULL'
            . ' ORDER BY `id` ASC',
            $systems,
        );
        $entries = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            try {
                $token = $cipher->decrypt((string) $row['mail_token']);
            } catch (\Throwable $e) {
                ErrorLogger::warn('hosting legacy lookup: poštovní klíč nejde dešifrovat — řádek vynechán', [
                    'row' => (int) $row['id'],
                    'error' => $e->getMessage(),
                ]);
                continue;
            }
            $entry = [
                'api_url' => (string) $row['url_app'],
                'api_token' => $token,
                'target' => LegacySystems::MAIL_LEGACY,
            ];
            foreach (LegacyKeys::keysOf($row) as $key) {
                $entries[$key['key']] = $entry;
            }
        }
        return $entries;
    }
}
