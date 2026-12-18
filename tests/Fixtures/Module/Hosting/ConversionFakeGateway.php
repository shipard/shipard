<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Module\Hosting;

use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyRegistry;
use Shipard\Module\Hosting\Core\HostingDataSourceDocument;
use Shipard\Module\Hosting\Legacy\Conversion\OpenConversion;
use Shipard\Module\Hosting\Legacy\LegacyDataSourceDocument;
use Shipard\Module\Hosting\Legacy\LegacySystems;

/**
 * Gateway nad in-memory tabulkami: uložení projde `validate()`
 * a `beforeSave()` skutečných dokumentů (pravidla požadavku, sekce
 * `conversion`, registr adresních klíčů) a zapíše se do řádku.
 */
class ConversionFakeGateway extends TableGateway
{
    public ?string $failWith = null;
    private string $fakeTable;
    private InMemoryConversionDb $memory;
    private \Dibi\Connection $dibi;

    public static function create(string $table, InMemoryConversionDb $db, \Dibi\Connection $dibi): self
    {
        $instance = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $instance->fakeTable = $table;
        $instance->memory = $db;
        $instance->dibi = $dibi;
        return $instance;
    }

    public function saveDocument(array $inputData): DocumentResult
    {
        if ($this->failWith !== null) {
            return DocumentResult::error($this->failWith);
        }
        $cipher = DsSecretCipher::fromKey(str_repeat('k', 32));
        $registry = new AddressKeyRegistry($this->memory);

        if ($this->fakeTable === OpenConversion::TARGET_TABLE) {
            $document = new HostingDataSourceDocument();
            $document->setDb($this->dibi);
            $document->setSecretCipher($cipher);
            $document->setAddressKeyRegistry($registry);
            $validation = $document->validate($inputData);
            if (!$validation->isValid()) {
                return DocumentResult::validationFailed($validation);
            }
            $document->beforeSave($inputData);
            $id = $this->memory->addDataSource($inputData + ['provision_error' => null]);
            return DocumentResult::ok($this->memory->dataSources[$id]);
        }

        $id = (int) $inputData['id'];
        $original = $this->memory->legacy[$id];
        $document = new LegacyDataSourceDocument();
        $document->setSecretCipher($cipher);
        $document->setAddressKeyRegistry($registry);
        $document->setSystems(LegacySystems::of(['testSystem' => ['name' => 'Test']]));
        $validation = $document->validate($inputData);
        if (!$validation->isValid()) {
            return DocumentResult::validationFailed($validation);
        }
        $document->beforeSave($inputData, $original);
        $this->memory->legacy[$id] = array_merge($original, $inputData);
        return DocumentResult::ok($this->memory->legacy[$id]);
    }
}
