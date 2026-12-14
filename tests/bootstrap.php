<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Time\DataSourceTimeZone;

// Testy běží výslovně v UTC (#179 D3) — výsledek nesmí záviset na php.ini
// stroje. Test, který zónu mění, ji v tearDown() vrátí.
DataSourceTimeZone::server();

ModuleClassLoader::register(
    new ModulePathResolver([dirname(__DIR__) . '/modules']),
);
