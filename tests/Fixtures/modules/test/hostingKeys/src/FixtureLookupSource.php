<?php

declare(strict_types=1);

namespace Shipard\Module\Test\HostingKeys;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Module\Hosting\Core\MailRouter\MailLookupSource;

/** Fixture: zdroj záznamů lookupu s pevnými záznamy; `$fail` = výjimka zdroje. */
class FixtureLookupSource implements MailLookupSource
{
    /** @var array<string, array{api_url: string, api_token: string, target: string}> */
    public static array $entries = [];
    public static bool $fail = false;

    public function id(): string
    {
        return 'fixture';
    }

    public function entries(DataSourceConnection $db, DsSecretCipher $cipher, ?ConfigRuntime $config): array
    {
        if (self::$fail) {
            throw new \RuntimeException('fixture lookup source failed');
        }
        return self::$entries;
    }
}
