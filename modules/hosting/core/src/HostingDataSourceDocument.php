<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core;

use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Document\ValidationResult;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Core\Server\ConversionRequest;
use Shipard\Core\Server\ConversionRequestException;
use Shipard\Core\Utils\IdGenerator;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyRegistry;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyShape;
use Shipard\Module\Hosting\Core\AddressKeys\DataSourcesKeyOwner;
use Shipard\Module\Hosting\Core\AddressKeys\ReservedNames;

/**
 * Document třída pro `hosting_core_data_sources`.
 *
 * Zodpovědnosti navíc proti DefaultDocument:
 *
 * 1. Šifrování `oidc_client_secret` a `mail_token`
 *    přes DsSecretCipher
 *    v `beforeSave()` (vzor AIBackendDocument, viz docs/operations/secrets.md):
 *      - sloupec chybí v $data      → UPDATE ho nezahrne
 *      - null nebo ''               → unset (placeholder submit beze změny)
 *      - hodnota                    → encrypt; cipher injektuje CLI přes
 *                                     setSecretCipher(), HTTP save path se
 *                                     odvodí lazy z dsConfig — never
 *                                     silently write plaintext
 *
 * 2. Požadavek na nový DS (D3): insert s `lifecycle = request` vygeneruje
 *    prázdné `ds_id` (formát IdGeneratoru, unikátnost proti evidenci),
 *    `oidc_client_secret` a z `web_id` + settingu `hosting.baseDomain`
 *    odvodí `url_app` + `oidc_redirect_uri`. Validace vyžaduje web_id,
 *    server, install_module a owner (aktivní uživatel hostingu — U1).
 *
 * 3. Adresní klíče (#191 D29, docs/hosting.md §5.3c): řádek drží `ds_id`
 *    a vyplněný `web_id` v registru `hosting_core_address_keys` jako
 *    vlastník `dataSources`. Obsazenost hlídá validace přes registr
 *    (hezká chyba `DUPLICATE` / `RESERVED` na poli), zápis dělá
 *    `afterPersist()` v transakci uložení (`replace`; koš = `release`),
 *    unikátní index registru je poslední autorita (`KeyTakenException`
 *    → domainError). Obnova z koše s obsazeným klíčem skončí chybou
 *    `_form` `key_taken`. Přechody stavů proto jdou přes dokument
 *    (`stateTransitionsRunDocumentHooks`).
 *
 * 4. Sekce `conversion` (#191 D36, docs/hosting.md §5.3d): tvar ověřuje
 *    {@see ConversionRequest} (`conversion_invalid` s cestou nálezu), nést
 *    ji smí jen nový požadavek (`conversion_requires_request`) a u uloženého
 *    řádku se nemění (`conversion_immutable`). Ukládá se kanonický JSON.
 *    Jádro hostingu sekci nevykládá — jen ji předá agentovi ve frontě.
 */
class HostingDataSourceDocument extends Document
{
    /**
     * Formát web_id (hosting-08 D3): 3–50 znaků, a–z, 0–9, pomlčka; nesmí
     * začínat ani končit pomlčkou. Bez podtržítka — z web_id se odvozuje
     * subdoména (DNS/certifikáty).
     */
    public const WEB_ID_PATTERN = '/^[a-z0-9][a-z0-9-]{1,48}[a-z0-9]$/';

    /**
     * Rezervované hodnoty web_id — od #191 D29 je zdroj pravdy
     * {@see ReservedNames::WEB_IDS} (registr adresních klíčů); konstanta
     * zůstává pro čtenáře zvenčí.
     */
    public const RESERVED_WEB_IDS = ReservedNames::WEB_IDS;

    private ?DsSecretCipher $cipher = null;
    private ?AddressKeyRegistry $addressKeys = null;

    public static function normalizeWebId(string $webId): string
    {
        return AddressKeyShape::normalize($webId);
    }

    /**
     * Formát + rezervace web_id bez databáze — pravidla pro každého, bere je
     * validace dokumentu (formulář administrace, import, hosting-sync);
     * drží je {@see AddressKeyShape::checkWebId()}. Očekává normalizovanou
     * hodnotu.
     *
     * @return null|'format'|'reserved'
     */
    public static function checkWebIdRules(string $webId): ?string
    {
        return AddressKeyShape::checkWebId($webId);
    }

    /**
     * Pravidla web_id pro samoobsluhu portálu (`check-web-id`,
     * `create-datasource`) — navíc rezervované předpony `new-` a `old-`,
     * které smí použít jen správce hostingu (#191 D9, D18);
     * {@see AddressKeyShape::checkSelfServiceWebId()}.
     *
     * @return null|'format'|'reserved'
     */
    public static function checkSelfServiceWebIdRules(string $webId): ?string
    {
        return AddressKeyShape::checkSelfServiceWebId($webId);
    }

    /** Registr nad spojením dokumentu (stejná transakce); test ho podstrčí. */
    public function setAddressKeyRegistry(AddressKeyRegistry $registry): void
    {
        $this->addressKeys = $registry;
    }

    public function setSecretCipher(DsSecretCipher $cipher): void
    {
        $this->cipher = $cipher;
    }

    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();

        $isNew = empty($data['id']);
        $original = !$isNew ? $this->originalKeysRow((int) $data['id']) : null;

        // web_id (D3): normalizace + formát/blocklist/obsazenost — na rozdíl
        // od request bloku níže běží i pro adminské editace, ale jen u nového
        // řádku nebo při ZMĚNĚ hodnoty. Editace se zachovaným web_id projde
        // vždy, i kdyby hodnota dnešním pravidlům nevyhovovala (historické
        // řádky, např. `home` z doby před blocklistem).
        if (isset($data['web_id']) && is_string($data['web_id'])) {
            $data['web_id'] = self::normalizeWebId($data['web_id']);
            $webId = $data['web_id'];

            $changed = $isNew || ($original !== null && (string) ($original['web_id'] ?? '') !== $webId);

            if ($webId !== '' && $changed) {
                $ruleError = self::checkWebIdRules($webId);
                if ($ruleError === 'format') {
                    $result->addError(
                        'web_id',
                        'Web ID musí mít 3–50 znaků: malá písmena a–z, číslice a pomlčka; nesmí začínat ani končit pomlčkou ani být jen z číslic.',
                        'INVALID',
                    );
                } elseif ($ruleError === 'reserved') {
                    $result->addError('web_id', 'Tento identifikátor je rezervovaný.', 'RESERVED');
                } else {
                    // Hezká hláška z registru (#191 D29); unikátní index
                    // registru zůstává poslední autoritou (souběh).
                    $collision = $this->addressKeys()?->collisions(
                        DataSourcesKeyOwner::ID,
                        $isNew ? 0 : (int) $data['id'],
                        [$webId],
                    )[0] ?? null;
                    if ($collision !== null) {
                        $collision->isReserved()
                            ? $result->addError('web_id', 'Tento identifikátor je rezervovaný.', 'RESERVED')
                            : $result->addError('web_id', 'Tento identifikátor je už obsazený.', 'DUPLICATE');
                    }
                }
            }
        }

        // Obnova z koše (#191 D29): klíče řádku se v koši uvolnily a jiný
        // záznam je mohl obsadit — obnova je získává znovu, nebo skončí.
        if ($original !== null
            && (int) ($original['docState'] ?? 0) === 90
            && array_key_exists('docState', $data)
            && (int) $data['docState'] !== 90
        ) {
            $keys = DataSourcesKeyOwner::keysOf([
                'ds_id' => $data['ds_id'] ?? $original['ds_id'] ?? null,
                'web_id' => $data['web_id'] ?? $original['web_id'] ?? null,
            ]);
            $collisions = $this->addressKeys()?->collisions(DataSourcesKeyOwner::ID, (int) $data['id'], array_column($keys, 'key')) ?? [];
            if ($collisions !== []) {
                $result->addError(
                    ValidationError::FIELD_FORM,
                    'Záznam nejde obnovit: identifikátor „' . $collisions[0]->key . '“ mezitím obsadil jiný záznam.',
                    'key_taken',
                );
            }
        }

        if (array_key_exists('conversion', $data)) {
            $this->validateConversion($data, $isNew, $original, $result);
        }

        if (!$isNew || (string) ($data['lifecycle'] ?? '') !== 'request') {
            return $result;
        }

        $required = [
            'name'           => 'Název',
            'web_id'         => 'Web ID',
            'install_module' => 'Install modul',
            'language'       => 'Jazyk',
            'country'        => 'Země',
        ];
        foreach ($required as $column => $label) {
            if (trim((string) ($data[$column] ?? '')) === '') {
                $result->addError($column, "{$label} je pro požadavek povinný.", 'REQUIRED');
            }
        }
        if (empty($data['server'])) {
            $result->addError('server', 'Server je pro požadavek povinný.', 'REQUIRED');
        }

        if (empty($data['owner'])) {
            $result->addError('owner', 'Vlastník je pro požadavek povinný.', 'REQUIRED');
        } elseif ($this->db !== null) {
            $owner = $this->db->fetchSingle(
                'SELECT id FROM core_system_users WHERE id = %i AND is_active = 1',
                (int) $data['owner'],
            );
            if ($owner === null || $owner === false) {
                $result->addError('owner', 'Vlastník musí být existující aktivní uživatel.', 'INVALID');
            }
        }

        // beforeSave odvozuje url_app z web_id + hosting.baseDomain — bez
        // settingu by request vznikl s nesmyslnou URL.
        if (trim((string) ($data['url_app'] ?? '')) === '' && $this->settingValue('hosting.baseDomain') === null) {
            $result->addError(
                ValidationError::FIELD_FORM,
                'Nastavení hosting.baseDomain není vyplněné — bez něj nelze odvodit URL aplikace.',
                'MISSING_BASE_DOMAIN',
            );
        }

        return $result;
    }

    /**
     * Sekce `conversion` (#191 D36): platný tvar, jen u nového požadavku,
     * u uloženého řádku beze změny. Platnou hodnotu nahradí kanonickým JSON.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $original uložený řádek (klíče a `conversion`)
     */
    private function validateConversion(array &$data, bool $isNew, ?array $original, ValidationResult $result): void
    {
        $value = $data['conversion'];
        if ($value === '' || $value === []) {
            $value = null;
        }

        $request = null;
        if ($value !== null) {
            try {
                $request = ConversionRequest::fromStored($value);
            } catch (ConversionRequestException $e) {
                $result->addError(
                    ValidationError::FIELD_FORM,
                    'Sekce převodu požadavku není platná: ' . $e->getMessage() . '.',
                    'conversion_invalid',
                );
                return;
            }
        }

        if ($isNew) {
            if ($request !== null && (string) ($data['lifecycle'] ?? '') !== 'request') {
                $result->addError(
                    ValidationError::FIELD_FORM,
                    'Sekci převodu smí nést jen nový požadavek na zdroj dat.',
                    'conversion_requires_request',
                );
                return;
            }
        } else {
            $stored = null;
            $storedRaw = $original['conversion'] ?? null;
            if ($storedRaw !== null && $storedRaw !== '') {
                try {
                    $stored = ConversionRequest::fromStored($storedRaw);
                } catch (ConversionRequestException) {
                    // Uložená hodnota mimo tvar: beze změny projde jen tatáž.
                    if ($storedRaw === $value) {
                        return;
                    }
                }
            }
            $same = $request === null ? $stored === null && ($storedRaw === null || $storedRaw === '')
                : ($stored !== null && $request->equals($stored));
            if (!$same) {
                $result->addError(
                    ValidationError::FIELD_FORM,
                    'Sekce převodu se u existujícího zdroje dat nemění.',
                    'conversion_immutable',
                );
                return;
            }
        }

        $data['conversion'] = $request?->toJson();
    }

    public function beforeSave(array &$data, ?array $originalData = null): void
    {
        $this->trackStateChange($data, $originalData);

        $now = date('Y-m-d H:i:s');
        $isNew = empty($data['id']);

        // Normalizace web_id i zde (defenzivně pro přímá volání hooků mimo
        // gateway) — musí předejít prepareRequest, které z web_id odvozuje
        // url_app.
        if (isset($data['web_id']) && is_string($data['web_id'])) {
            $data['web_id'] = self::normalizeWebId($data['web_id']);
        }

        // Příprava požadavku: nový řádek ve stavu request, NEBO přechod
        // existujícího řádku do request s prázdným ds_id (= řádek založený
        // omylem v jiném stavu; adoptované DS mají ds_id vždy vyplněné).
        $wantsRequest = (string) ($data['lifecycle'] ?? '') === 'request';
        $dsIdEmpty = (string) ($data['ds_id'] ?? ($originalData['ds_id'] ?? '')) === '';
        if ($wantsRequest && ($isNew || $dsIdEmpty)) {
            $this->prepareRequest($data);
        }

        // Sekce převodu jde do sloupce jako kanonický JSON (validate ji už
        // převedl; pole sem dojde jen z přímého volání hooků mimo gateway).
        if (array_key_exists('conversion', $data) && is_array($data['conversion'])) {
            $data['conversion'] = $data['conversion'] === []
                ? null
                : ConversionRequest::fromArray($data['conversion'])->toJson();
        }

        foreach (['oidc_client_secret', 'mail_token'] as $secretColumn) {
            if (array_key_exists($secretColumn, $data)) {
                $value = $data[$secretColumn];
                if ($value === null || $value === '') {
                    unset($data[$secretColumn]);
                } elseif ($originalData !== null && ($originalData[$secretColumn] ?? null) === $value) {
                    // Přechod stavu přes dokument (`stateTransitionsRunDocumentHooks`)
                    // nese celý uložený řádek: nezměněná šifrovaná hodnota se
                    // nešifruje znovu.
                } else {
                    $data[$secretColumn] = $this->secretCipher()->encrypt((string) $value);
                }
            }
        }

        if ($isNew && empty($data['created'])) {
            $data['created'] = $now;
        }
        $data['modified'] = $now;
    }

    /**
     * Adresní klíče řádku v registru (#191 D29) — v transakci uložení.
     * Čte uložený řádek (uložení z formuláře nese jen část sloupců): koš
     * klíče uvolní, jinak je srovná se stavem řádku. Obsazený klíč, který
     * validace nezachytila, je `KeyTakenException` → domainError.
     */
    public function afterPersist(array $data): void
    {
        $registry = $this->addressKeys();
        if ($registry === null || empty($data['id'])) {
            return;
        }
        $id = (int) $data['id'];
        $row = $this->originalKeysRow($id);
        if ($row === null) {
            return;
        }
        if ((int) ($row['docState'] ?? 0) === 90) {
            $registry->release(DataSourcesKeyOwner::ID, $id);
            return;
        }
        $registry->replace(DataSourcesKeyOwner::ID, $id, DataSourcesKeyOwner::keysOf($row));
    }

    /** Tvrdé smazání řádku uvolní jeho klíče. */
    public function afterDelete(array $data): void
    {
        if (!empty($data['id'])) {
            $this->addressKeys()?->release(DataSourcesKeyOwner::ID, (int) $data['id']);
        }
    }

    /**
     * Doplní generovaná pole nového požadavku (D3) — respektuje předvyplněné
     * hodnoty, generuje jen prázdné.
     */
    private function prepareRequest(array &$data): void
    {
        if (trim((string) ($data['ds_id'] ?? '')) === '') {
            $data['ds_id'] = $this->generateUniqueDsId();
        }

        if (($data['oidc_client_secret'] ?? '') === '' || $data['oidc_client_secret'] === null) {
            // Stejný formát jako hosting-oidc-client --generate (43 znaků).
            $data['oidc_client_secret'] = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        }

        if (trim((string) ($data['url_app'] ?? '')) === '') {
            $baseDomain = trim((string) ($this->settingValue('hosting.baseDomain') ?? ''));
            if ($baseDomain === '') {
                // validate() to hlásí uživateli; sem se lze dostat jen mimo
                // standardní save flow.
                throw new \RuntimeException(
                    'HostingDataSourceDocument: hosting.baseDomain setting is required to derive url_app.',
                );
            }
            $data['url_app'] = 'https://' . trim((string) ($data['web_id'] ?? '')) . '.' . $baseDomain;
        }

        if (trim((string) ($data['oidc_redirect_uri'] ?? '')) === '') {
            $data['oidc_redirect_uri'] = rtrim((string) $data['url_app'], '/') . '/api/v1/_auth/oidc/callback';
        }
    }

    /** Volné `ds_id`: mimo tabulku DS (unq_ds_id) i mimo registr klíčů (#191 D29). */
    private function generateUniqueDsId(): string
    {
        do {
            $id = IdGenerator::randomId();
            $existing = $this->db?->fetchSingle(
                'SELECT id FROM hosting_core_data_sources WHERE ds_id = %s',
                $id,
            );
            $taken = ($existing !== null && $existing !== false)
                || ($this->addressKeys()?->collisions(DataSourcesKeyOwner::ID, 0, [$id]) ?? []) !== [];
        } while ($taken);

        return $id;
    }

    private function addressKeys(): ?AddressKeyRegistry
    {
        if ($this->addressKeys === null && $this->db !== null) {
            $this->addressKeys = AddressKeyRegistry::forDibi($this->db);
        }
        return $this->addressKeys;
    }

    /**
     * Uložený řádek pro práci s klíči a sekcí převodu — `ds_id`, `web_id`,
     * `docState`, `conversion`.
     *
     * @return array<string, mixed>|null
     */
    private function originalKeysRow(int $id): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $rows = $this->db->fetchAll(
            'SELECT ds_id, web_id, docState, conversion FROM hosting_core_data_sources WHERE id = %i',
            $id,
        );
        $row = $rows[0] ?? null;
        if ($row === null) {
            return null;
        }
        return $row instanceof \Dibi\Row ? $row->toArray() : (array) $row;
    }

    /**
     * Cipher z CLI injektáže, jinak lazy z dsConfig (HTTP save path —
     * TableGateway injektuje dsConfig, ne cipher).
     */
    private function secretCipher(): DsSecretCipher
    {
        if ($this->cipher !== null) {
            return $this->cipher;
        }
        if ($this->dsConfig !== null) {
            $this->cipher = DsSecretCipher::forConfig($this->dsConfig);
            return $this->cipher;
        }
        throw new \RuntimeException(
            'HostingDataSourceDocument: cannot save an encrypted column '
            . 'without DsSecretCipher. Call setSecretCipher() before saving.',
        );
    }

    /** Hodnota settings klíče přes dibi — Document nemá DataSourceConnection. */
    private function settingValue(string $key): mixed
    {
        if ($this->db === null) {
            return null;
        }
        $raw = $this->db->fetchSingle(
            'SELECT `value` FROM `core_system_settings` WHERE `key` = %s',
            $key,
        );
        return is_string($raw) ? json_decode($raw, true) : null;
    }
}
