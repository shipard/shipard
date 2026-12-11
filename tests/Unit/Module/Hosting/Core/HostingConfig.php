<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core;

use PHPUnit\Framework\MockObject\MockObject;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Utils\JsoncParser;

/**
 * Konfigurace hostingu pro testy upozornění a viewerů — cfgItemy z JSONC
 * v repozitáři lokalizované do daného jazyka.
 */
trait HostingConfig
{
    protected static function repoJsonc(string $repoPath, string $language = 'cs'): array
    {
        return ConfigLocalizer::localize(JsoncParser::parseFile(dirname(__DIR__, 5) . '/' . $repoPath), $language);
    }

    /** @param array<string, mixed> $override */
    protected function hostingConfig(string $language = 'cs', array $override = []): ConfigRuntime&MockObject
    {
        $module = 'modules/hosting/core/config/';
        $items = $override + [
            'hosting.core.texts' => self::repoJsonc($module . 'texts.jsonc', $language),
            'hosting.core.viewerDetailLabels' => self::repoJsonc($module . 'viewerDetailLabels.jsonc', $language),
            'hosting.core.dsLifecycle' => self::repoJsonc($module . 'dsLifecycle.jsonc', $language),
            'hosting.core.routerVerdicts' => self::repoJsonc($module . 'routerVerdicts.jsonc', $language),
            'core.system.viewerDetailLabels' => self::repoJsonc('modules/core/system/config/viewerDetailLabels.jsonc', $language),
            'core.system.docStatesArchive' => self::repoJsonc('modules/core/system/config/docStatesArchive.jsonc', $language),
        ];
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(static fn (string $id): mixed => $items[$id] ?? null);
        return $config;
    }
}
