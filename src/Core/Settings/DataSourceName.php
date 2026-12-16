<?php
declare(strict_types=1);

namespace Shipard\Core\Settings;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;

/**
 * Název zdroje dat pro člověka: nastavení `app.name`, jinak `name`
 * z `main.json`. Stejný název čte pozvaný v e-mailu pozvánky i na stránkách
 * kolem přihlášení (`token-info`, potvrzení připojení účtu — #44 D17, D18).
 */
final class DataSourceName
{
	public static function of(DataSourceConfig $config, DataSourceConnection $db): string
	{
		$appName = (new SettingsStore($db))->get('app.name');

		return is_string($appName) && trim($appName) !== '' ? $appName : $config->getName();
	}
}
