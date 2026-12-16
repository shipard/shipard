<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\MailRouter;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Security\DsSecretCipher;

/**
 * Zdroj záznamů lookupu mail-routeru (#191 D30, docs/hosting.md §5.3c):
 * modul dodá do `GET /_hosting/mail/lookup` záznamy zdrojů dat, které
 * hosting sám nevede (doplněk se starými zdroji dat). Deklaruje se polem
 * `hostingMailLookupSources` v `module.jsonc` (`{id, class}` → cfgItem
 * `hosting.core.mailLookupSources`); třída bez argumentů konstruktoru.
 *
 * Vlastní zdroje dat skládá controller sám a mají přednost: klíč, který
 * už lookup má, se ze zdroje vynechá a zaloguje. Výjimka zdroje je chyba
 * celého lookupu (503) — router jede dál na posledním platném lookupu.
 * Nedešifrovatelný klíč jednoho řádku zdroj vynechá a zaloguje sám, bez
 * hodnoty klíče.
 */
interface MailLookupSource
{
    /** Id zdroje — shodné s deklarací. */
    public function id(): string;

    /**
     * Záznamy lookupu: adresní klíč → cíl doručení. `target` je hodnota
     * z kontraktu routeru (`legacy`; chybějící = `shpd`, viz §5.3).
     *
     * @return array<string, array{api_url: string, api_token: string, target: string}>
     */
    public function entries(DataSourceConnection $db, DsSecretCipher $cipher, ?ConfigRuntime $config): array;
}
