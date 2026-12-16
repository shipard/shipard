<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy\Ui;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Hosting\Legacy\LegacySystems;
use Shipard\Module\Hosting\Legacy\Ui\LegacyDataSourcesViewer;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryLegacyDb;
use Shipard\Tests\Unit\Module\Hosting\Core\HostingConfig;

/** Viewer starých zdrojů dat (#191 D22) — stav klíče bez jeho hodnoty, texty z katalogu. */
class LegacyDataSourcesViewerTest extends TestCase
{
    use HostingConfig;

    private const string SECRET = 'shpd_mr_' . 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private InMemoryLegacyDb $db;

    protected function setUp(): void
    {
        $this->db = InMemoryLegacyDb::create();
    }

    private function viewer(string $language = 'cs'): LegacyDataSourcesViewer
    {
        $viewer = new LegacyDataSourcesViewer($this->db, 'hosting_legacy_data_sources');
        $viewer->setConfig($this->hostingConfig($language, [
            LegacySystems::CFG_ITEM => self::repoJsonc('modules/hosting/legacy/config/systems.jsonc', $language),
            'hosting.legacy.viewerDetailLabels' => self::repoJsonc('modules/hosting/legacy/config/viewerDetailLabels.jsonc', $language),
        ]));
        $viewer->setLanguage($language);
        return $viewer;
    }

    public function testRowShowsSystemIdsAndKeyState(): void
    {
        $viewer = $this->viewer();
        $base = ['id' => 1, 'system' => 'oldShipard', 'source_id' => '111', 'name' => 'Example', 'web_id' => 'firma', 'docState' => 40];

        $none = $viewer->renderRow($base + ['has_key' => 0, 'mail_key_deployed_at' => null]);
        $this->assertSame('Example', $none['t1']);
        $this->assertSame([
            ['text' => 'Starý Shipard', 'class' => 'muted'],
            ['text' => '111', 'class' => 'muted'],
            ['text' => 'firma', 'class' => 'muted'],
            ['text' => 'bez poštovního klíče', 'class' => 'muted'],
        ], $none['t2']);

        $pending = $viewer->renderRow($base + ['has_key' => 1, 'mail_key_deployed_at' => null]);
        $this->assertSame(['text' => 'poštovní klíč nenasazený', 'class' => 'warning'], $pending['t2'][3]);

        $deployed = $this->viewer('en')->renderRow(['web_id' => null, 'has_key' => 1, 'mail_key_deployed_at' => '2026-12-13 10:00:00', 'docState' => 10] + $base);
        $this->assertSame(['text' => 'mail key deployed', 'class' => 'success'], $deployed['t2'][2]);
        $this->assertSame('Old Shipard', $deployed['t2'][0]['text']);
        $this->assertCount(3, $deployed['t2'], 'Koncept nemá štítek stavu');
    }

    public function testDetailNeverCarriesTheKeyValue(): void
    {
        $id = $this->db->addLegacy([
            'source_id' => '111', 'name' => 'Example', 'web_id' => 'firma', 'aliases' => 'firma-old,777',
            'url_app' => 'https://firma.example.com', 'source_server' => 'srv3', 'admin_name' => 'Jana Example', 'admin_email' => 'jana@example.com',
            'mail_token' => self::SECRET, 'mail_key_deployed_at' => '2026-12-13 10:00:00',
        ]);

        $detail = $this->viewer()->renderDetail($id);

        $json = (string) json_encode($detail, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString(self::SECRET, $json);
        $this->assertStringNotContainsString('mail_token', $json);
        $groups = $detail['tabs'][0]['content']['groups'];
        $this->assertSame(['Identifikace', 'Umístění', 'Správce ve starém systému', 'Poštovní klíč'], array_column($groups, 'title'));
        $this->assertSame(['Starý Shipard', '111', 'firma', 'firma-old, 777'], array_column($groups[0]['items'], 'value'));
        $this->assertSame(['poštovní klíč nasazený', '13.12.2026 10:00'], array_column($groups[3]['items'], 'value'));
    }

    public function testFiltersOfferSystems(): void
    {
        $filters = $this->viewer()->getFilters();

        $this->assertSame(['system'], array_column($filters, 'id'));
        $this->assertSame([['value' => 'oldShipard', 'label' => 'Starý Shipard']], $filters[0]['options']);
    }
}
