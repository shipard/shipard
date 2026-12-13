<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Module\Hosting;

use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Module\Hosting\Legacy\LegacyDataSourceDocument;

/**
 * Gateway nad in-memory tabulkou: uložení projde `beforeSave()` skutečného
 * dokumentu (šifrování klíče, vynulování potvrzení) a zapíše se do řádku.
 * Validaci ani registr nevolá — to kryje LegacyDataSourceDocumentTest.
 */
class LegacyFakeGateway extends TableGateway
{
    /** @var list<array<string, mixed>> */
    public array $saved = [];
    public ?string $failWith = null;
    private InMemoryLegacyDb $legacyDb;
    private DsSecretCipher $cipher;

    public static function create(InMemoryLegacyDb $db, DsSecretCipher $cipher): self
    {
        $instance = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $instance->legacyDb = $db;
        $instance->cipher = $cipher;
        return $instance;
    }

    public function saveDocument(array $inputData): DocumentResult
    {
        $this->saved[] = $inputData;
        if ($this->failWith !== null) {
            return DocumentResult::error($this->failWith);
        }
        $id = (int) $inputData['id'];
        $original = $this->legacyDb->legacy[$id] ?? null;
        if ($original === null) {
            return DocumentResult::error('row not found');
        }
        $document = new LegacyDataSourceDocument();
        $document->setSecretCipher($this->cipher);
        $document->beforeSave($inputData, $original);
        $this->legacyDb->legacy[$id] = array_merge($original, $inputData);
        return DocumentResult::ok($this->legacyDb->legacy[$id]);
    }
}
