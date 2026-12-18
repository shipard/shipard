<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy\Ui;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Core\Viewer\Detail\DetailContent;
use Shipard\Module\Hosting\Legacy\Conversion\ConnectionCommands;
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

    /** @param (callable(array<string, mixed>): array<string, mixed>)|null $systems úprava číselníku systémů */
    private function viewer(string $language = 'cs', ?callable $systems = null): LegacyDataSourcesViewer
    {
        $catalog = self::repoJsonc('modules/hosting/legacy/config/systems.jsonc', $language);
        $viewer = new LegacyDataSourcesViewer($this->db, 'hosting_legacy_data_sources');
        $viewer->setConfig($this->hostingConfig($language, [
            LegacySystems::CFG_ITEM => $systems === null ? $catalog : $systems($catalog),
            'hosting.legacy.viewerDetailLabels' => self::repoJsonc('modules/hosting/legacy/config/viewerDetailLabels.jsonc', $language),
            'hosting.core.dsLifecycle' => self::repoJsonc('modules/hosting/core/config/dsLifecycle.jsonc', $language),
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

    // --- otevřený převod (#191 D38) ---

    /** @return array{int, int} id starého zdroje dat a id nového řádku hostingu */
    private function converting(array $target = []): array
    {
        $targetId = $this->db->addDataSource($target + [
            'ds_id' => 'bbbb-bbbb-bbbb-bbbb', 'name' => 'Example (new)', 'web_id' => 'new-firma',
            'lifecycle' => 'request', 'provision_error' => null,
        ]);
        $id = $this->db->addLegacy([
            'source_id' => '111', 'name' => 'Example', 'web_id' => 'firma',
            'conversion_ds' => $targetId, 'conversion_started_at' => '2026-12-18 09:30:00',
        ]);
        return [$id, $targetId];
    }

    public function testRowWithAnOpenConversionHasTheBadge(): void
    {
        [$id] = $this->converting();
        $plain = $this->db->addLegacy(['source_id' => '222', 'name' => 'Other']);
        // Vazba na řádek v koši převod neotevírá.
        $trashed = $this->db->addDataSource(['ds_id' => 'cccc-cccc-cccc-cccc', 'name' => 'Gone', 'docState' => 90]);
        $stale = $this->db->addLegacy(['source_id' => '333', 'name' => 'Stale', 'conversion_ds' => $trashed]);

        $viewer = $this->viewer();
        $rows = [];
        foreach ($viewer->selectRows(null, [], 1) as $row) {
            $rows[(int) $row['id']] = array_column($viewer->renderRow($row)['t2'], 'text');
        }

        $this->assertContains('převádí se', $rows[$id]);
        $this->assertNotContains('převádí se', $rows[$plain]);
        $this->assertNotContains('převádí se', $rows[$stale]);
    }

    public function testDetailOfAnOpenConversionShowsTheNewDataSource(): void
    {
        [$id, $targetId] = $this->converting(['lifecycle' => 'failed', 'provision_error' => 'ds-module enable failed (exit 1)']);

        // Popisky sloupců jdou z lokalizované definice tabulky.
        $viewer = $this->viewer();
        $viewer->setTables(['hosting_legacy_data_sources' => TableDefinition::fromArray(ConfigLocalizer::localize(
            JsoncParser::parseFile(dirname(__DIR__, 6) . '/modules/hosting/legacy/tables/hosting_legacy_data_sources.jsonc'),
            'cs',
        ) + ['name' => 'hosting_legacy_data_sources'])]);
        $detail = $viewer->renderDetail($id);

        $groups = $detail['tabs'][0]['content']['groups'];
        $group = $groups[array_search('Převod', array_column($groups, 'title'), true)];
        $this->assertSame([
            ['label' => 'Nový zdroj dat', 'value' => 'Example (new)'],
            ['label' => 'ID zdroje dat', 'value' => 'bbbb-bbbb-bbbb-bbbb'],
            ['label' => 'Web ID nového zdroje dat', 'value' => 'new-firma'],
            ['label' => 'Založení', 'value' => 'Selhalo'],
            ['label' => 'Chyba založení', 'value' => 'ds-module enable failed (exit 1)'],
            ['label' => 'Převod zahájen', 'value' => '18.12.2026 09:30'],
        ], $group['items']);

        $actions = array_values(array_filter(
            $detail['actions'] ?? [],
            static fn (array $a): bool => ($a['kind'] ?? '') === 'open_detail',
        ));
        $this->assertCount(1, $actions);
        $this->assertSame('Otevřít nový zdroj dat', $actions[0]['label']);
        $this->assertSame(['viewerId' => 'hosting.core.dataSources', 'recordId' => $targetId], $actions[0]['target']);
    }

    public function testDetailAfterTheNewRowIsTrashedHasNoConversion(): void
    {
        [$id, $targetId] = $this->converting();
        $this->db->dataSources[$targetId]['docState'] = 90;

        $detail = $this->viewer()->renderDetail($id);

        $this->assertNotContains('Převod', array_column($detail['tabs'][0]['content']['groups'], 'title'));
        $this->assertSame([], array_values(array_filter(
            $detail['actions'] ?? [],
            static fn (array $a): bool => ($a['kind'] ?? '') === 'open_detail',
        )));
    }

    /**
     * Převod připravený k propojení: starý zdroj dat se zdrojovým serverem,
     * nový zdroj dat na serveru s adresou a se sekcí `conversion`.
     *
     * @param array<string, mixed> $legacy
     * @param array<string, mixed> $target
     * @return int id starého zdroje dat
     */
    private function connectable(array $legacy = [], array $target = [], ?string $fqdn = 'new-1.example.test'): int
    {
        if ($fqdn !== null) {
            $this->db->servers[] = ['id' => 7, 'fqdn' => $fqdn];
        }
        $targetId = $this->db->addDataSource($target + [
            'ds_id' => 'abcd-efgh-ijkl-mnop', 'name' => 'Example (new)', 'web_id' => 'new-firma',
            'lifecycle' => 'active', 'provision_error' => null, 'server' => 7,
            'conversion' => json_encode(['source' => 'oldShipard-111', 'transport' => 'sshGateway', 'settings' => ['remote' => 'old-1.example.test'], 'modules' => ['imports.core']]),
        ]);
        return $this->db->addLegacy($legacy + [
            'source_id' => '111', 'name' => 'Example', 'source_server' => 'old-1.example.test',
            'conversion_ds' => $targetId, 'conversion_started_at' => '2026-12-18 09:30:00',
        ]);
    }

    /** @return array<string, mixed>|null */
    private function connectionTab(array $detail): ?array
    {
        foreach ($detail['tabs'] as $tab) {
            if ($tab['id'] === 'connection') {
                return $tab;
            }
        }
        return null;
    }

    public function testDetailOfAnOpenConversionHasTheConnectionTab(): void
    {
        $detail = $this->viewer()->renderDetail($this->connectable());

        $tab = $this->connectionTab($detail);
        $this->assertNotNull($tab);
        $this->assertSame('Propojení', $tab['label']);
        $this->assertSame('composite', $tab['content']['type']);
        $this->assertSame([], DetailContent::blockProblems($tab['content']));

        $blocks = $tab['content']['blocks'];
        $this->assertSame(
            ['heading', 'hint', 'code', 'heading', 'hint', 'code', 'heading', 'hint', 'code'],
            array_column($blocks, 'type'),
        );
        $this->assertSame(
            ['Propojení serverů — jednou za dvojici serverů', 'Starý Shipard', 'Nový Shipard'],
            [$blocks[0]['text'], $blocks[3]['text'], $blocks[6]['text']],
        );
        // U propojení serverů nápověda říká, že výstup je příkaz pro druhý server.
        $this->assertStringContainsString('new-1.example.test', $blocks[1]['text']);
        $this->assertStringContainsString('Výstupem je příkaz pro starý server', $blocks[1]['text']);
        $this->assertStringContainsString('old-1.example.test', $blocks[4]['text']);

        // Bloky nesou přesně to, co složí ConnectionCommands, a jdou kopírovat.
        $gateway = LegacySystems::fromConfig($this->hostingConfig('cs', [
            LegacySystems::CFG_ITEM => self::repoJsonc('modules/hosting/legacy/config/systems.jsonc', 'cs'),
        ]))->conversionOf('oldShipard')?->gateway;
        $this->assertNotNull($gateway);
        $commands = ConnectionCommands::compose(
            $gateway, 'new-1.example.test', 'abcd-efgh-ijkl-mnop', 'old-1.example.test', '111', 'oldShipard-111',
        );
        $this->assertTrue($commands->isComplete());
        $this->assertSame(
            [
                ['type' => 'code', 'text' => $commands->servers, 'copy' => true],
                ['type' => 'code', 'text' => $commands->source, 'copy' => true],
                ['type' => 'code', 'text' => $commands->target, 'copy' => true],
            ],
            [$blocks[2], $blocks[5], $blocks[8]],
        );
    }

    public function testConnectionTabIsInEnglishToo(): void
    {
        $tab = $this->connectionTab($this->viewer('en')->renderDetail($this->connectable()));

        $this->assertSame('Connection', $tab['label']);
        $this->assertSame('Old Shipard', $tab['content']['blocks'][3]['text']);
    }

    public function testDetailWithoutAnOpenConversionHasNoConnectionTab(): void
    {
        $plain = $this->db->addLegacy(['source_id' => '222', 'name' => 'Other', 'source_server' => 'old-1.example.test']);
        $this->assertNull($this->connectionTab($this->viewer()->renderDetail($plain)));

        // Nový zdroj dat v koši převod neotevírá.
        $id = $this->connectable();
        $this->db->dataSources[(int) $this->db->legacy[$id]['conversion_ds']]['docState'] = 90;
        $this->assertNull($this->connectionTab($this->viewer()->renderDetail($id)));
    }

    public function testSystemWithoutGatewayHasNoConnectionTab(): void
    {
        $viewer = $this->viewer('cs', static function (array $catalog): array {
            unset($catalog['oldShipard']['conversion']['gateway']);
            return $catalog;
        });

        $this->assertNull($this->connectionTab($viewer->renderDetail($this->connectable())));
    }

    public function testInvalidValueShowsANoticeInsteadOfCommands(): void
    {
        $id = $this->connectable(['source_server' => 'old-1.example.test; rm -rf /']);

        $content = $this->connectionTab($this->viewer()->renderDetail($id))['content'];

        $this->assertSame('notice', $content['type']);
        $this->assertSame('warning', $content['tone']);
        $this->assertSame('Příkazy pro propojení nejde složit', $content['title']);
        $this->assertSame(
            ['Zdrojový server chybí nebo není platné jméno hostitele — oprav ho u tohoto starého zdroje dat.'],
            $content['items'],
        );
        $this->assertStringNotContainsString('rm -rf', json_encode($content, JSON_UNESCAPED_UNICODE));
    }

    public function testMissingSourceServerAndForeignRequestAreBothNamed(): void
    {
        $id = $this->connectable(
            ['source_server' => null],
            ['conversion' => json_encode(['source' => 'oldShipard-999', 'transport' => 'sshGateway', 'modules' => ['imports.core']])],
        );

        $content = $this->connectionTab($this->viewer()->renderDetail($id))['content'];

        $this->assertSame('notice', $content['type']);
        $this->assertSame([
            'Zdrojový server chybí nebo není platné jméno hostitele — oprav ho u tohoto starého zdroje dat.',
            'Požadavek nového zdroje dat nenese zdroj převodu tohoto zdroje dat.',
        ], $content['items']);
    }

    public function testNewDataSourceWithoutTheConversionSectionShowsANotice(): void
    {
        $id = $this->connectable([], ['conversion' => null]);

        $content = $this->connectionTab($this->viewer()->renderDetail($id))['content'];

        $this->assertSame(['Požadavek nového zdroje dat nenese zdroj převodu tohoto zdroje dat.'], $content['items']);
    }

    /** @return array<string, array{?string}> */
    public static function serversWithoutAddress(): array
    {
        return ['no server row' => [null], 'empty fqdn' => ['']];
    }

    #[DataProvider('serversWithoutAddress')]
    public function testServerWithoutFqdnShowsANotice(?string $fqdn): void
    {
        $content = $this->connectionTab($this->viewer()->renderDetail($this->connectable([], [], $fqdn)))['content'];

        $this->assertSame('notice', $content['type']);
        $this->assertSame(
            ['Server nového zdroje dat nemá adresu (FQDN) — doplň ji u serveru v hostingu.'],
            $content['items'],
        );
    }

    public function testServerFqdnOutsideTheShapeShowsANotice(): void
    {
        $content = $this->connectionTab($this->viewer()->renderDetail($this->connectable([], [], 'new 1.example.test')))['content'];

        $this->assertSame(
            ['Adresa (FQDN) serveru nového zdroje dat není platné jméno hostitele — oprav ji u serveru v hostingu.'],
            $content['items'],
        );
    }

    /** Fallback v PHP je znak po znaku holé `name` katalogu. */
    public function testConnectionTextsFallBackToTheCatalogEnglish(): void
    {
        $viewer = new LegacyDataSourcesViewer($this->db, 'hosting_legacy_data_sources');
        $viewer->setConfig($this->hostingConfig('en', [
            LegacySystems::CFG_ITEM => self::repoJsonc('modules/hosting/legacy/config/systems.jsonc', 'en'),
        ]));
        $viewer->setLanguage('en');
        $withCatalog = $this->viewer('en');

        $ok = $this->connectable();
        $this->assertSame($withCatalog->renderDetail($ok)['tabs'][1], $viewer->renderDetail($ok)['tabs'][1]);

        $this->db->legacy[$ok]['source_server'] = null;
        $this->db->dataSources[(int) $this->db->legacy[$ok]['conversion_ds']]['ds_id'] = '';
        $this->db->dataSources[(int) $this->db->legacy[$ok]['conversion_ds']]['conversion'] = null;
        $this->assertSame($withCatalog->renderDetail($ok)['tabs'][1], $viewer->renderDetail($ok)['tabs'][1]);

        $this->db->servers = [];
        $this->assertSame($withCatalog->renderDetail($ok)['tabs'][1], $viewer->renderDetail($ok)['tabs'][1]);
    }

    public function testFiltersOfferSystems(): void
    {
        $filters = $this->viewer()->getFilters();

        $this->assertSame(['system'], array_column($filters, 'id'));
        $this->assertSame([['value' => 'oldShipard', 'label' => 'Starý Shipard']], $filters[0]['options']);
    }
}
