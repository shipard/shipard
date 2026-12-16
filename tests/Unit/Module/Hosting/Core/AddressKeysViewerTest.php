<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Hosting\Core\AddressKeysViewer;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryAddressKeyDb;

/** Viewer registru adresních klíčů (#191 D29) — jen ke čtení, popisky z cfgItem. */
class AddressKeysViewerTest extends TestCase
{
    use HostingConfig;

    private InMemoryAddressKeyDb $db;

    protected function setUp(): void
    {
        $this->db = InMemoryAddressKeyDb::create();
    }

    private function viewer(string $language = 'cs'): AddressKeysViewer
    {
        $viewer = new AddressKeysViewer($this->db, 'hosting_core_address_keys');
        $viewer->setConfig($this->hostingConfig($language, [
            'hosting.core.addressKeyKinds' => self::repoJsonc('modules/hosting/core/config/addressKeyKinds.jsonc', $language),
            'hosting.core.addressKeyOwners' => [
                'dataSources' => ['class' => 'Shipard\\Module\\Hosting\\Core\\AddressKeys\\DataSourcesKeyOwner'],
                'reserved' => ['class' => 'Shipard\\Module\\Hosting\\Core\\AddressKeys\\ReservedKeyOwner'],
            ],
        ]));
        $viewer->setLanguage($language);
        return $viewer;
    }

    public function testRowShowsKindAndOwnerRow(): void
    {
        $row = $this->viewer()->renderRow(['id' => 5, 'key' => 'firma', 'kind' => 'webId', 'owner' => 'dataSources', 'owner_id' => 7]);

        $this->assertSame('firma', $row['t1']);
        $this->assertSame([['text' => 'Web ID', 'class' => 'muted'], ['text' => 'dataSources, řádek 7', 'class' => 'muted']], $row['t2']);
        $this->assertNull($row['stateStyle']);

        $reserved = $this->viewer('en')->renderRow(['id' => 1, 'key' => 'www', 'kind' => 'reserved', 'owner' => 'reserved', 'owner_id' => 0]);
        $this->assertSame([['text' => 'Reserved name', 'class' => 'muted'], ['text' => 'reserved', 'class' => 'muted']], $reserved['t2']);
    }

    public function testViewerIsReadOnly(): void
    {
        $this->assertSame([], $this->viewer()->getToolbarActions(null));
        $this->assertSame([], $this->viewer()->getToolbarActions(['id' => 1]));
    }

    public function testFiltersOfferKindsAndOwners(): void
    {
        $filters = $this->viewer()->getFilters();

        $this->assertSame(['kind', 'owner'], array_column($filters, 'id'));
        $this->assertSame(['dsId', 'webId', 'sourceId', 'alias', 'reserved'], array_column($filters[0]['options'], 'value'));
        $this->assertSame(['dataSources', 'reserved'], array_column($filters[1]['options'], 'value'));
    }
}
