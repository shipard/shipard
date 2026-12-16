<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy;

use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Document\ValidationResult;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyRegistry;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyShape;
use Shipard\Module\Hosting\Core\AddressKeys\KeyCollision;

/**
 * Dokument starého zdroje dat (#191 D22–D31, docs/hosting.md §5.3c →
 * Doplněk `hosting.legacy`).
 *
 * - `system` známý z číselníku a `source_id` ve tvaru `[A-Za-z0-9-]{1,40}`;
 *   u existujícího řádku se oba nemění (`IMMUTABLE`).
 * - `url_app` povinné `https://`, `web_id` normalizované s pravidly registru
 *   jen u nového nebo změněného, aliasy normalizované bez duplicit a bez
 *   hodnot shodných se `source_id` / `web_id`.
 * - Kolize adresních klíčů hlásí registr (`DUPLICATE` / `RESERVED` na poli
 *   podle druhu klíče); unikátní index registru je poslední autorita.
 *   Obnova z koše s obsazeným klíčem skončí chybou `_form` `key_taken`.
 * - `mail_token` se šifruje; **nový klíč vynuluje `mail_key_deployed_at`**
 *   (hodnotu nastavuje jen `hosting-legacy-mail-keys confirm`).
 * - `afterPersist()`: koš klíče uvolní, jinak je srovná s řádkem
 *   (`replace`); tvrdé smazání uvolní.
 */
class LegacyDataSourceDocument extends Document
{
    private const int TRASH = 90;

    private ?DsSecretCipher $cipher = null;
    private ?AddressKeyRegistry $addressKeys = null;
    private ?LegacySystems $systems = null;

    public function setSecretCipher(DsSecretCipher $cipher): void
    {
        $this->cipher = $cipher;
    }

    /** Registr nad spojením dokumentu (stejná transakce); test ho podstrčí. */
    public function setAddressKeyRegistry(AddressKeyRegistry $registry): void
    {
        $this->addressKeys = $registry;
    }

    public function setSystems(LegacySystems $systems): void
    {
        $this->systems = $systems;
    }

    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();
        $isNew = empty($data['id']);
        $original = !$isNew ? $this->storedRow((int) $data['id']) : null;
        $systems = $this->systems();

        // system — povinný u nového, u existujícího neměnný.
        if ($isNew) {
            $system = trim((string) ($data['system'] ?? ''));
            if ($system === '') {
                $result->addError('system', 'Systém je povinný.', 'REQUIRED');
            } elseif (!$systems->has($system)) {
                $result->addError('system', 'Neznámý systém.', 'INVALID');
            }
        } elseif (array_key_exists('system', $data) && $original !== null
            && (string) $data['system'] !== (string) ($original['system'] ?? '')) {
            $result->addError('system', 'Systém se po založení nemění.', 'IMMUTABLE');
        }

        // source_id — povinné ve tvaru, u existujícího neměnné.
        if ($isNew || array_key_exists('source_id', $data)) {
            $sourceId = trim((string) ($data['source_id'] ?? ''));
            if (array_key_exists('source_id', $data)) {
                $data['source_id'] = $sourceId;
            }
            if ($sourceId === '') {
                $result->addError('source_id', 'ID ve zdrojovém systému je povinné.', 'REQUIRED');
            } elseif (AddressKeyShape::check(AddressKeyShape::KIND_SOURCE_ID, AddressKeyShape::normalize($sourceId)) !== null) {
                $result->addError('source_id', 'ID ve zdrojovém systému: písmena, číslice a pomlčka, nejvýš 40 znaků.', 'INVALID');
            } elseif (!$isNew && $original !== null && $sourceId !== (string) ($original['source_id'] ?? '')) {
                $result->addError('source_id', 'ID ve zdrojovém systému se po založení nemění.', 'IMMUTABLE');
            }
        }

        if ($isNew || array_key_exists('name', $data)) {
            if (trim((string) ($data['name'] ?? '')) === '') {
                $result->addError('name', 'Název je povinný.', 'REQUIRED');
            }
        }

        if ($isNew || array_key_exists('url_app', $data)) {
            $url = trim((string) ($data['url_app'] ?? ''));
            if ($url === '') {
                $result->addError('url_app', 'URL aplikace je povinná.', 'REQUIRED');
            } elseif (!self::isHttpsUrl($url)) {
                $result->addError('url_app', 'URL aplikace musí být https:// adresa.', 'INVALID');
            }
        }

        if (!empty($data['admin_email']) && filter_var((string) $data['admin_email'], FILTER_VALIDATE_EMAIL) === false) {
            $result->addError('admin_email', 'E-mail správce není platná adresa.', 'INVALID');
        }

        // web_id — normalizace a pravidla jen u nového nebo změněného.
        if (array_key_exists('web_id', $data)) {
            $webId = AddressKeyShape::normalize((string) ($data['web_id'] ?? ''));
            $data['web_id'] = $webId === '' ? null : $webId;
            $changed = $isNew || ($original !== null && AddressKeyShape::normalize((string) ($original['web_id'] ?? '')) !== $webId);
            if ($webId !== '' && $changed) {
                $ruleError = AddressKeyShape::checkWebId($webId);
                if ($ruleError === 'format') {
                    $result->addError('web_id', 'Web ID musí mít 3–50 znaků: malá písmena a–z, číslice a pomlčka; nesmí začínat ani končit pomlčkou ani být jen z číslic.', 'INVALID');
                } elseif ($ruleError === 'reserved') {
                    $result->addError('web_id', 'Tento identifikátor je rezervovaný.', 'RESERVED');
                }
            }
        }

        // aliasy — normalizované, bez duplicit, platného tvaru.
        if (array_key_exists('aliases', $data)) {
            $aliases = LegacyKeys::parseAliases($data['aliases'] ?? '');
            $invalid = LegacyKeys::invalidAliases($aliases);
            if ($invalid !== []) {
                $result->addError('aliases', 'Alias „' . $invalid[0] . '“: malá písmena, číslice a pomlčka, nejvýš 40 znaků.', 'INVALID');
            }
            $own = array_filter([
                AddressKeyShape::normalize((string) ($data['source_id'] ?? $original['source_id'] ?? '')),
                AddressKeyShape::normalize((string) (array_key_exists('web_id', $data) ? ($data['web_id'] ?? '') : ($original['web_id'] ?? ''))),
            ]);
            $aliases = array_values(array_diff($aliases, $own));
            $formatted = LegacyKeys::formatAliases($aliases);
            if ($formatted !== null && mb_strlen($formatted) > 250) {
                $result->addError('aliases', 'Aliasy: nejvýš 250 znaků.', 'TOO_LONG');
            }
            $data['aliases'] = $formatted;
        }

        if (!$result->isValid()) {
            return $result;
        }

        // Kolize adresních klíčů přes registr (#191 D29) — jen u řádku, který
        // bude mimo koš; řádek v koši klíče nedrží.
        $targetState = (int) ($data['docState'] ?? $original['docState'] ?? 10);
        if ($targetState === self::TRASH) {
            return $result;
        }
        $keys = LegacyKeys::keysOf(array_merge($original ?? [], $data));
        if ($keys === []) {
            return $result;
        }
        $collisions = $this->addressKeys()?->collisions(LegacyKeys::OWNER, $isNew ? 0 : (int) $data['id'], array_column($keys, 'key')) ?? [];
        if ($collisions === []) {
            return $result;
        }
        $restoring = $original !== null && (int) ($original['docState'] ?? 0) === self::TRASH;
        if ($restoring) {
            $result->addError(
                ValidationError::FIELD_FORM,
                'Záznam nejde obnovit: identifikátor „' . $collisions[0]->key . '“ mezitím obsadil jiný záznam.',
                'key_taken',
            );
            return $result;
        }
        $kindOf = array_column($keys, 'kind', 'key');
        $reported = [];
        foreach ($collisions as $collision) {
            $column = LegacyKeys::columnOf((string) ($kindOf[$collision->key] ?? ''));
            if (isset($reported[$column])) {
                continue;
            }
            $reported[$column] = true;
            $result->addError($column, $this->collisionMessage($collision), $collision->isReserved() ? 'RESERVED' : 'DUPLICATE');
        }
        return $result;
    }

    public function beforeSave(array &$data, ?array $originalData = null): void
    {
        $this->trackStateChange($data, $originalData);

        $now = date('Y-m-d H:i:s');
        $isNew = empty($data['id']);

        if (array_key_exists('web_id', $data) && is_string($data['web_id'])) {
            $webId = AddressKeyShape::normalize($data['web_id']);
            $data['web_id'] = $webId === '' ? null : $webId;
        }
        if (array_key_exists('aliases', $data) && $data['aliases'] !== null) {
            $data['aliases'] = LegacyKeys::formatAliases(LegacyKeys::parseAliases($data['aliases']));
        }

        if (array_key_exists('mail_token', $data)) {
            $value = $data['mail_token'];
            if ($value === null || $value === '') {
                unset($data['mail_token']);
            } elseif ($originalData !== null && ($originalData['mail_token'] ?? null) === $value) {
                // Přechod stavu nese celý uložený řádek: nezměněný šifrovaný
                // klíč zůstává, jak je — bez druhého šifrování a bez ztráty
                // potvrzení nasazení.
            } else {
                $data['mail_token'] = $this->secretCipher()->encrypt((string) $value);
                // Nový klíč = starý systém ho ještě nezná (D25).
                $data['mail_key_deployed_at'] = null;
            }
        }

        if ($isNew && empty($data['created'])) {
            $data['created'] = $now;
        }
        $data['modified'] = $now;
    }

    /**
     * Adresní klíče řádku v registru (#191 D29) — v transakci uložení, podle
     * uloženého řádku (uložení z formuláře nese jen část sloupců).
     */
    public function afterPersist(array $data): void
    {
        $registry = $this->addressKeys();
        if ($registry === null || empty($data['id'])) {
            return;
        }
        $id = (int) $data['id'];
        $row = $this->storedRow($id);
        if ($row === null) {
            return;
        }
        if ((int) ($row['docState'] ?? 0) === self::TRASH) {
            $registry->release(LegacyKeys::OWNER, $id);
            return;
        }
        $registry->replace(LegacyKeys::OWNER, $id, LegacyKeys::keysOf($row));
    }

    public function afterDelete(array $data): void
    {
        if (!empty($data['id'])) {
            $this->addressKeys()?->release(LegacyKeys::OWNER, (int) $data['id']);
        }
    }

    /**
     * Adresa aplikace starého systému: jen `https://` s hostitelem — sem
     * router pošle poštu i s klíčem (sdílí dokument a import).
     */
    public static function isHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && trim((string) ($parts['host'] ?? '')) !== ''
            && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private function collisionMessage(KeyCollision $collision): string
    {
        if ($collision->isReserved()) {
            return 'Identifikátor „' . $collision->key . '“ je rezervovaný.';
        }
        return 'Identifikátor „' . $collision->key . '“ je už obsazený.';
    }

    private function systems(): LegacySystems
    {
        return $this->systems ??= LegacySystems::fromConfig($this->config);
    }

    private function secretCipher(): DsSecretCipher
    {
        if ($this->cipher !== null) {
            return $this->cipher;
        }
        if ($this->dsConfig === null) {
            throw new \RuntimeException('LegacyDataSourceDocument: DsSecretCipher nebo DataSourceConfig je potřeba k šifrování mail_token');
        }
        return $this->cipher = DsSecretCipher::forConfig($this->dsConfig);
    }

    private function addressKeys(): ?AddressKeyRegistry
    {
        if ($this->addressKeys === null && $this->db !== null) {
            $this->addressKeys = AddressKeyRegistry::forDibi($this->db);
        }
        return $this->addressKeys;
    }

    /**
     * Uložený řádek pro klíče a neměnné sloupce.
     *
     * @return array<string, mixed>|null
     */
    private function storedRow(int $id): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $rows = $this->db->fetchAll(
            'SELECT `system`, `source_id`, `web_id`, `aliases`, `docState` FROM `' . LegacyKeys::TABLE . '` WHERE `id` = %i',
            $id,
        );
        $row = $rows[0] ?? null;
        if ($row === null) {
            return null;
        }
        return $row instanceof \Dibi\Row ? $row->toArray() : (array) $row;
    }
}
