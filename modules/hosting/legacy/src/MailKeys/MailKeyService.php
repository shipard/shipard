<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\MailKeys;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyShape;
use Shipard\Module\Hosting\Legacy\LegacyKeys;
use Shipard\Module\Hosting\Legacy\LegacySystems;

/**
 * Poštovní klíče starých zdrojů dat (#191 D23, D25; docs/hosting.md §5.3c →
 * Poštovní klíče) — veškerá logika příkazu `hosting-legacy-mail-keys`,
 * jen pro systémy s `mail`. Zápis vždy cestou dokumentu (šifrování
 * a vynulování potvrzení dělá {@see \Shipard\Module\Hosting\Legacy\LegacyDataSourceDocument}).
 *
 * Výsledky nesou jen `sourceId`, systém a hashe — hodnota klíče nikdy.
 */
final class MailKeyService
{
    public const string HASHES_FORMAT = 'shpd.hosting.mailKeyHashes.v1';
    public const string RECEIPT_FORMAT = 'shpd.hosting.mailKeyReceipt.v1';

    public const string REASON_CONCEPT = 'concept';
    public const string REASON_NO_KEY = 'noKey';
    public const string REASON_NOT_DEPLOYED = 'notDeployed';

    /** @var \Closure(): string */
    private \Closure $keyGenerator;

    /** @param (\Closure(): string)|null $keyGenerator generátor klíče (test podstrčí deterministický) */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly TableGateway $gateway,
        private readonly DsSecretCipher $cipher,
        private readonly LegacySystems $systems,
        ?\Closure $keyGenerator = null,
    ) {
        $this->keyGenerator = $keyGenerator ?? static fn (): string => MailKeyHash::generate();
    }

    /**
     * `generate [--system]` — řádkům V pořádku bez klíče vyrobí klíč a uloží
     * ho šifrovaně. Klíč se nikam nevrací.
     *
     * @return array{generated: list<string>} sourceId řádků s novým klíčem
     * @throws \RuntimeException neznámý systém nebo systém bez pošty; selhání uložení
     */
    public function generate(?string $system = null): array
    {
        $systems = $this->mailSystems($system);
        $rows = $this->db->fetchAll(
            'SELECT `id`, `system`, `source_id` FROM `' . LegacyKeys::TABLE . '`'
            . ' WHERE `system` IN %in AND `docState` = 40 AND `mail_token` IS NULL ORDER BY `id`',
            $systems,
        );
        $generated = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $result = $this->gateway->saveDocument(['id' => (int) $row['id'], 'mail_token' => ($this->keyGenerator)()]);
            if (!$result->isSuccess()) {
                throw new \RuntimeException(sprintf(
                    'Saving the mail key of %s/%s failed: %s',
                    $row['system'],
                    $row['source_id'],
                    $result->getErrorMessage() ?? 'validation failed',
                ));
            }
            $generated[] = (string) $row['source_id'];
        }
        return ['generated' => $generated];
    }

    /**
     * `export [--system] [--all]` — soubor hashů pro servery starého systému:
     * klíče řádků V pořádku, které ještě nejsou nasazené (s `--all` všech).
     *
     * @return array{format: string, system: string, createdAt: string, keys: list<array{sourceId: string, keyHash: string}>}
     * @throws \RuntimeException víc systémů s poštou bez `--system`; nedešifrovatelný klíč
     */
    public function export(?string $system, bool $all, \DateTimeImmutable $now): array
    {
        $systems = $this->mailSystems($system);
        if (count($systems) !== 1) {
            throw new \RuntimeException('More than one system with mail — choose one with --system (' . implode(', ', $systems) . ').');
        }
        $rows = $this->db->fetchAll(
            'SELECT `id`, `source_id`, `mail_token` FROM `' . LegacyKeys::TABLE . '`'
            . ' WHERE `system` = %s AND `docState` = 40 AND `mail_token` IS NOT NULL'
            . ($all ? '' : ' AND `mail_key_deployed_at` IS NULL')
            . ' ORDER BY `id`',
            $systems[0],
        );
        $keys = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $keys[] = [
                'sourceId' => (string) $row['source_id'],
                'keyHash' => MailKeyHash::of($this->decrypt($row)),
            ];
        }
        return [
            'format' => self::HASHES_FORMAT,
            'system' => $systems[0],
            'createdAt' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'keys' => $keys,
        ];
    }

    /**
     * `confirm <potvrzení>` — nastaví `mail_key_deployed_at` řádkům, u kterých
     * hash v potvrzení sedí s aktuálním klíčem. Nesouhlas a neznámé
     * `sourceId` vrací ve výsledku.
     *
     * @param mixed $receipt dekódovaný JSON potvrzení
     * @return array{system: string, server: string, confirmed: list<string>, alreadyConfirmed: list<string>,
     *               mismatched: list<string>, unknown: list<string>, notHere: int, errors: list<string>}
     */
    public function confirm(mixed $receipt, \DateTimeImmutable $now): array
    {
        $out = ['system' => '', 'server' => '', 'confirmed' => [], 'alreadyConfirmed' => [], 'mismatched' => [], 'unknown' => [], 'notHere' => 0, 'errors' => []];
        if (!is_array($receipt) || array_is_list($receipt)) {
            $out['errors'][] = 'The receipt is not a JSON object.';
            return $out;
        }
        if (($receipt['format'] ?? null) !== self::RECEIPT_FORMAT) {
            $out['errors'][] = 'Expected format "' . self::RECEIPT_FORMAT . '".';
        }
        $system = $receipt['system'] ?? null;
        if (!is_string($system) || $this->systems->mailOf($system) === null) {
            $out['errors'][] = 'Unknown system or a system without mail.';
            $system = is_string($system) ? $system : '';
        }
        $out['system'] = $system;
        $out['server'] = is_string($receipt['server'] ?? null) ? $receipt['server'] : '';
        $out['notHere'] = is_int($receipt['notHere'] ?? null) ? $receipt['notHere'] : 0;
        $deployed = $receipt['deployed'] ?? null;
        if (!is_array($deployed) || !array_is_list($deployed)) {
            $out['errors'][] = 'Expected a list in "deployed".';
        }
        if ($out['errors'] !== []) {
            return $out;
        }

        $items = [];
        foreach ($deployed as $index => $item) {
            $sourceId = is_array($item) ? ($item['sourceId'] ?? null) : null;
            $hash = is_array($item) ? ($item['keyHash'] ?? null) : null;
            $result = is_array($item) ? ($item['result'] ?? null) : null;
            if (!is_string($sourceId) || trim($sourceId) === '' || !is_string($hash) || !MailKeyHash::isHash($hash)
                || !in_array($result, ['written', 'unchanged'], true)) {
                $out['errors'][] = "deployed.{$index}: expected sourceId, keyHash (sha256:<hex>) and result written | unchanged.";
                continue;
            }
            $items[AddressKeyShape::normalize($sourceId)] = ['sourceId' => trim($sourceId), 'hash' => $hash];
        }
        if ($out['errors'] !== [] || $items === []) {
            return $out;
        }

        $rows = $this->db->fetchAll(
            'SELECT `id`, `source_id`, `mail_token`, `mail_key_deployed_at` FROM `' . LegacyKeys::TABLE . '`'
            . ' WHERE `system` = %s AND `source_id` IN %in AND `docState` <> 90 ORDER BY `id`',
            $system,
            array_column($items, 'sourceId'),
        );
        $found = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $key = AddressKeyShape::normalize((string) $row['source_id']);
            $item = $items[$key] ?? null;
            if ($item === null) {
                continue;
            }
            $found[$key] = true;
            if ($row['mail_token'] === null || !MailKeyHash::matches($this->decrypt($row), $item['hash'])) {
                $out['mismatched'][] = $item['sourceId'];
                continue;
            }
            if ($row['mail_key_deployed_at'] !== null) {
                $out['alreadyConfirmed'][] = $item['sourceId'];
                continue;
            }
            $result = $this->gateway->saveDocument([
                'id' => (int) $row['id'],
                'mail_key_deployed_at' => $now->format('Y-m-d H:i:s'),
            ]);
            if (!$result->isSuccess()) {
                throw new \RuntimeException(sprintf('Saving the confirmation of %s failed: %s', $item['sourceId'], $result->getErrorMessage() ?? 'validation failed'));
            }
            $out['confirmed'][] = $item['sourceId'];
        }
        foreach ($items as $key => $item) {
            if (!isset($found[$key])) {
                $out['unknown'][] = $item['sourceId'];
            }
        }
        return $out;
    }

    /**
     * `status` — počty po stavech a řádky systémů s poštou mimo archiv a koš,
     * jejichž poštu by router odmítl (D25): Koncept, bez klíče, klíč
     * nenasazený.
     *
     * @return array{counts: array{ready: int, concept: int, noKey: int, notDeployed: int},
     *               blocking: list<array{system: string, sourceId: string, reason: string}>}
     */
    public function status(): array
    {
        $counts = ['ready' => 0, 'concept' => 0, 'noKey' => 0, 'notDeployed' => 0];
        $blocking = [];
        $systems = $this->systems->withMail();
        if ($systems === []) {
            return ['counts' => $counts, 'blocking' => []];
        }
        $rows = $this->db->fetchAll(
            'SELECT `system`, `source_id`, `docState`, (`mail_token` IS NOT NULL) AS `has_key`, `mail_key_deployed_at`'
            . ' FROM `' . LegacyKeys::TABLE . '`'
            . ' WHERE `system` IN %in AND `docState` NOT IN %in ORDER BY `system`, `source_id`',
            $systems,
            [80, 90],
        );
        foreach ($rows as $row) {
            $row = (array) $row;
            $reason = null;
            if ((int) $row['docState'] !== 40) {
                $reason = self::REASON_CONCEPT;
                $counts['concept']++;
            } elseif (!(bool) $row['has_key']) {
                $reason = self::REASON_NO_KEY;
                $counts['noKey']++;
            } elseif ($row['mail_key_deployed_at'] === null) {
                $reason = self::REASON_NOT_DEPLOYED;
                $counts['notDeployed']++;
            } else {
                $counts['ready']++;
            }
            if ($reason !== null) {
                $blocking[] = ['system' => (string) $row['system'], 'sourceId' => (string) $row['source_id'], 'reason' => $reason];
            }
        }
        return ['counts' => $counts, 'blocking' => $blocking];
    }

    /**
     * Systémy s poštou — zadaný, nebo všechny.
     *
     * @return list<string>
     */
    private function mailSystems(?string $system): array
    {
        if ($system !== null && $system !== '') {
            if ($this->systems->mailOf($system) === null) {
                throw new \RuntimeException("System '{$system}' is unknown or has no mail (cfgItem " . LegacySystems::CFG_ITEM . ').');
            }
            return [$system];
        }
        $systems = $this->systems->withMail();
        if ($systems === []) {
            throw new \RuntimeException('No system with mail is configured (cfgItem ' . LegacySystems::CFG_ITEM . ').');
        }
        return $systems;
    }

    /** @param array<string, mixed> $row */
    private function decrypt(array $row): string
    {
        try {
            return $this->cipher->decrypt((string) $row['mail_token']);
        } catch (\Throwable $e) {
            throw new \RuntimeException(sprintf('The mail key of %s cannot be decrypted: %s', $row['source_id'], $e->getMessage()), 0, $e);
        }
    }
}
