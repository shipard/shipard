<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\MailOutbound;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleKind;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleResolver;

/**
 * Deklarace modulu odchozí pošty, na kterých tiše stojí běh: modul nesmí
 * táhnout agendu pošty ani přílohy (hosting ho má bez nich), fronta musí
 * být první úloha slotu `minute` a jména z doby `core.mail` se nemění.
 */
class MailOutboundModuleDefinitionTest extends TestCase
{
    private const TABLES = ['core_mail_senders', 'core_mail_outbox', 'core_mail_outbox_log'];

    private static function modulesPath(): string
    {
        return dirname(__DIR__, 5) . '/modules';
    }

    private static function module(string $path): ModuleDefinition
    {
        return ModuleLoader::loadModule(self::modulesPath() . '/' . $path);
    }

    /** @return array<string, ModuleDefinition> id → modul, rozvinuté závislosti instalačního modulu */
    private static function resolved(string $installModule): array
    {
        $errors = [];
        $resolved = ModuleResolver::resolve(
            ModuleLoader::loadAllModules(new ModulePathResolver([self::modulesPath()])),
            [$installModule],
            $errors,
        );
        self::assertSame([], $errors);

        $byId = [];
        foreach ($resolved as $module) {
            $byId[$module->id] = $module;
        }
        return $byId;
    }

    public function testModuleIsCoreAndDependsOnSystemOnly(): void
    {
        $module = self::module('core/mailOutbound');

        $this->assertSame('core.mailOutbound', $module->id);
        $this->assertSame(ModuleKind::Core, $module->kind);
        $this->assertSame(['core.system'], $module->dependencies);
    }

    public function testModuleOwnsTablesCommandsAndTheQueueJob(): void
    {
        $module = self::module('core/mailOutbound');

        $this->assertSame(self::TABLES, $module->tables);
        $this->assertSame(['core_mail_senders'], $module->keepOnReset);
        $this->assertCount(3, $module->commands);
        foreach ($module->commands as $class) {
            $this->assertStringStartsWith('Shipard\\Module\\Core\\MailOutbound\\Command\\', $class);
            $this->assertTrue(class_exists($class), $class);
        }

        $this->assertCount(1, $module->cronJobs);
        $this->assertSame('mail-outbox-run', $module->cronJobs[0]['command']);
        $this->assertSame('minute', $module->cronJobs[0]['slot']);
        $this->assertLessThan(
            ModuleDefinition::CRON_JOB_DEFAULT_ORDER,
            $module->cronJobs[0]['order'],
            'fronta běží před úlohami analýzy pošty',
        );
    }

    public function testNamesFromTheMailModuleAreKept(): void
    {
        $module = self::module('core/mailOutbound');

        $this->assertSame(['core.mail.senders'], array_column($module->viewers, 'id'));
        $this->assertSame(['core.mail.outbox_health'], array_column($module->alertChecks, 'id'));
        $this->assertContains('core.mail.safetyActions', array_column($module->config, 'id'));
        $this->assertSame(['mailOutbound'], array_column($module->settingsPages, 'id'));
        $this->assertSame('mail.defaultFrom', $module->settingsPages[0]['fields'][0]['id']);
    }

    public function testMailModuleNoLongerDeclaresOutboundMail(): void
    {
        $mail = self::module('core/mail');

        $this->assertContains('core.mailOutbound', $mail->dependencies);
        $this->assertSame([], array_values(array_intersect(self::TABLES, $mail->tables)));
        $this->assertNotContains('core.mail.senders', array_column($mail->viewers, 'id'));
        $this->assertNotContains('core.mail.outbox_health', array_column($mail->alertChecks, 'id'));
        $this->assertNotContains('mail-outbox-run', array_column($mail->cronJobs, 'command'));
        foreach ($mail->commands as $class) {
            $this->assertStringNotContainsString('MailOutbox', $class);
            $this->assertStringNotContainsString('MailSendTest', $class);
        }
    }

    public function testHostingDataSourceHasOutboundMailWithoutTheMailAgenda(): void
    {
        $modules = self::resolved('install.hosting');

        $this->assertArrayHasKey('core.mailOutbound', $modules);
        foreach (['core.mail', 'base.persons', 'core.attachments', 'core.ai'] as $absent) {
            $this->assertArrayNotHasKey($absent, $modules, "hosting nemá {$absent}");
        }

        $tables = [];
        foreach ($modules as $module) {
            $tables = array_merge($tables, $module->tables);
        }
        foreach (self::TABLES as $table) {
            $this->assertContains($table, $tables);
        }
    }

    public function testHostingSettingsOfferOutboundMailInADeclaredSubsection(): void
    {
        $modules = self::resolved('install.hosting');

        $items = $modules['core.mailOutbound']->settingsItems;
        $this->assertCount(4, $items);

        // Podsekci musí znát instalační modul hostingu, jinak položky
        // v Nastavení nemají kam padnout.
        $sections = \Shipard\Core\Utils\JsoncParser::parseFile(
            self::modulesPath() . '/install/hosting/config/settingsSections.jsonc',
        );
        $encoded = json_encode($sections, JSON_THROW_ON_ERROR);
        foreach ($items as $item) {
            $this->assertSame('other', $item['section']);
            $this->assertSame('other.mail', $item['subsection']);
        }
        $this->assertStringContainsString('"other.mail"', $encoded);
    }

    public function testBaseInstallStillHasOutboundMail(): void
    {
        $modules = self::resolved('install.base');

        $this->assertArrayHasKey('core.mailOutbound', $modules);
        $this->assertArrayHasKey('core.mail', $modules);
    }
}
